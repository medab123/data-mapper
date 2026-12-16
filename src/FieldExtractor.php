<?php

declare(strict_types=1);

namespace Medox\DataMapper;

use Medox\DataMapper\ColumnMatchers\RelaxedColumnMatcher;
use Medox\DataMapper\Contracts\ColumnMatcherInterface;

final class FieldExtractor
{
    /**
     * The character that stands for a column's number in a numbered field name.
     *
     * {@see self::extractNumberedValues()} for what it means and why it is anchored
     * to digits rather than matching any suffix.
     */
    private const string NUMBER_WILDCARD = '*';

    /**
     * The matcher decides which key of a row a configured field name means.
     *
     * Defaulted so `new FieldExtractor` keeps working; the container injects
     * whatever `data-mapper.column_matcher` names.
     */
    public function __construct(
        private readonly ColumnMatcherInterface $columnMatcher = new RelaxedColumnMatcher,
    ) {}

    /**
     * Extract value from data using dot notation for nested fields
     */
    public function extractValue(array $data, string $fieldPath): mixed
    {
        // Handle direct field access
        if (! str_contains($fieldPath, '.')) {
            $key = $this->columnMatcher->matchKey($data, $fieldPath);

            return $key === null ? null : $data[$key];
        }

        // Handle nested field access with dot notation. Every segment is matched
        // the same way, so a nested object's casing is forgiven too.
        $keys = explode('.', $fieldPath);
        $value = $data;

        foreach ($keys as $key) {
            $matched = is_array($value) ? $this->columnMatcher->matchKey($value, $key) : null;

            if ($matched === null) {
                return null;
            }

            $value = $value[$matched];
        }

        return $value;
    }

    /**
     * Extract values from array using wildcard notation
     */
    public function extractArrayValues(array $data, string $fieldPath): array
    {
        // No wildcard: single value extraction.
        if (! str_contains($fieldPath, '.*.')) {
            $value = $this->extractValue($data, $fieldPath);

            return $value === null ? [] : [$value];
        }

        // Split on the FIRST wildcard only and recurse on the remainder, so
        // multi-level paths like "items.*.variants.*.sku" are supported.
        $pos = strpos($fieldPath, '.*.');
        $arrayKey = substr($fieldPath, 0, $pos);
        $rest = substr($fieldPath, $pos + 3);

        $arrayData = $this->extractValue($data, $arrayKey);

        $values = [];
        if (is_array($arrayData)) {
            foreach ($arrayData as $item) {
                if (! is_array($item)) {
                    continue;
                }

                if (str_contains($rest, '.*.')) {
                    foreach ($this->extractArrayValues($item, $rest) as $nested) {
                        $values[] = $nested;
                    }
                } else {
                    $value = $this->extractValue($item, $rest);
                    if ($value !== null) {
                        $values[] = $value;
                    }
                }
            }
        }

        return $values;
    }

    /**
     * One list from the columns a source spread across a numbered set of them.
     *
     * `image*` means "image followed by a number": `image0 … image8`. The `*` may
     * sit anywhere in the name, so the shapes feeds actually ship are all sayable —
     * `Photo*` for `Photo1 … Photo25`, `Image_*_URL` for `Image_1_URL … Image_5_URL`.
     * A dotted prefix still addresses a nested object: `photos.image*`.
     *
     * It stands for DIGITS and not for any suffix, which is the whole reason it is
     * usable on a real feed: a plain prefix match on `image` would also collect
     * `imagecaption`, `imagecount` and `imagemodifieddate` — none of them a photo —
     * and a gallery built from those fails while every stage reports success.
     *
     * Ordered by that number rather than by the order the row happens to carry its
     * keys in, because for the shape this exists to read — a gallery, one column per
     * photo — the number IS the order, and the first value is the one a listing
     * shows. Row order agrees right up until a feed reaches `image10`, which arrives
     * between `image1` and `image2`.
     *
     * Columns present but empty are dropped, so a vehicle with three photos in a
     * nine-column feed yields three values and not three followed by six blanks.
     *
     * Case is forgiven, nothing else is: `Image0` answers `image*`. The relaxed
     * matcher's other allowances (surrounding whitespace, a byte-order mark) are its
     * own, reached through an exact key that a pattern does not have.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<mixed>
     */
    public function extractNumberedValues(array $data, string $fieldPath): array
    {
        [$parentPath, $segment] = self::splitLastSegment($fieldPath);

        $pattern = self::numberedPattern($segment);

        if ($pattern === null) {
            return [];
        }

        $row = $parentPath === null ? $data : $this->extractValue($data, $parentPath);

        if (! is_array($row)) {
            return [];
        }

        $numbered = [];

        foreach ($row as $key => $value) {
            if (! is_string($key) || $value === null || $value === '') {
                continue;
            }

            if (preg_match($pattern, $key, $matches) === 1) {
                $numbered[] = ['number' => (int) $matches[1], 'value' => $value];
            }
        }

        usort($numbered, static fn (array $a, array $b): int => $a['number'] <=> $b['number']);

        return array_column($numbered, 'value');
    }

    /**
     * Extract value with wildcard support for DataMapper
     */
    public function extractValueForMapping(array $data, string $fieldPath): mixed
    {
        // Handle a template over several columns like "{Location}{Stock #}". A column
        // whose own name is spelled that way still wins.
        $composite = CompositeField::parse($fieldPath);

        if ($composite !== null && $this->columnMatcher->matchKey($data, $fieldPath) === null) {
            return $composite->compose(fn (string $field): mixed => $this->extractValue($data, $field));
        }

        // Handle wildcard notation like "images.*.url"
        if (str_contains($fieldPath, '.*.')) {
            $values = $this->extractArrayValues($data, $fieldPath);

            // Return null if no values found, otherwise return the array
            return empty($values) ? null : $values;
        }

        // Handle numbered notation like "image*". Null when nothing matched, which
        // is what makes `required` on such a rule mean "the row carried at least
        // one of these columns" rather than "a column named image* exists".
        if (self::isNumberedField($fieldPath)) {
            $values = $this->extractNumberedValues($data, $fieldPath);

            return $values === [] ? null : $values;
        }

        // Handle direct field access
        return $this->extractValue($data, $fieldPath);
    }

    /**
     * Check if a field exists in the data
     */
    public function hasField(array $data, string $fieldPath): bool
    {
        return $this->extractValue($data, $fieldPath) !== null;
    }

    /**
     * Whether a path's last segment names a numbered set of columns.
     */
    private static function isNumberedField(string $fieldPath): bool
    {
        [, $segment] = self::splitLastSegment($fieldPath);

        return self::numberedPattern($segment) !== null;
    }

    /**
     * The pattern a numbered segment's columns match, capturing the number.
     *
     * Null for a segment that names no numbered set, which every field name written
     * before this existed does: they carry no `*` at all. A bare `*` is null too —
     * it is the tail of the older `items.*.sku` notation, which is read before this
     * one and must keep meaning what it meant.
     */
    private static function numberedPattern(string $segment): ?string
    {
        if (substr_count($segment, self::NUMBER_WILDCARD) !== 1) {
            return null;
        }

        [$before, $after] = explode(self::NUMBER_WILDCARD, $segment, 2);

        if ($before === '' && $after === '') {
            return null;
        }

        return '/^'.preg_quote($before, '/').'(\d+)'.preg_quote($after, '/').'$/i';
    }

    /**
     * A dotted path split into the object it addresses and the field within it.
     *
     * @return array{0: string|null, 1: string}
     */
    private static function splitLastSegment(string $fieldPath): array
    {
        $pos = strrpos($fieldPath, '.');

        return $pos === false
            ? [null, $fieldPath]
            : [substr($fieldPath, 0, $pos), substr($fieldPath, $pos + 1)];
    }
}
