<?php

declare(strict_types=1);

namespace Medox\DataMapper;

/**
 * A source field written as a template over several columns: `{Location}{Stock #}`.
 *
 * Each `{name}` is one column, or one dotted path, of the row. The text between two
 * of them is a separator, and is written only between two values that are both there:
 * `{Make}-{Model}` gives `Ford-Focus`, and plain `Focus` when the make is blank. Text
 * before the first placeholder or after the last is a fixed prefix or suffix, written
 * whenever at least one column had a value.
 *
 * When no column had a value the result is null, never the fixed text alone, so a
 * rule's default value and its `required` flag keep meaning what they mean for one column.
 */
final readonly class CompositeField
{
    private const string PLACEHOLDER = '/\{([^{}]+)\}/';

    /**
     * @param  list<string>  $fields  The columns, in the order they are written
     * @param  list<string>  $literals  The text around them: one more entry than $fields
     */
    private function __construct(
        public array $fields,
        private array $literals,
    ) {}

    /**
     * The template a source field spells, or null when it names a plain column.
     */
    public static function parse(string $sourceField): ?self
    {
        if (! str_contains($sourceField, '{')) {
            return null;
        }

        $parts = preg_split(self::PLACEHOLDER, $sourceField, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false || count($parts) < 3) {
            return null;
        }

        $fields = [];
        $literals = [];

        // The split alternates: literal, field, literal, field, …, literal.
        foreach ($parts as $position => $part) {
            if ($position % 2 === 0) {
                $literals[] = $part;
            } else {
                $fields[] = trim($part);
            }
        }

        // A brace left in the fixed text is a placeholder somebody did not close.
        // Read as a template it would write that brace into every row.
        if (strpbrk(implode('', $literals), '{}') !== false) {
            return null;
        }

        return new self($fields, $literals);
    }

    /**
     * The template filled in with whatever the resolver finds for each column.
     *
     * @param  callable(string): mixed  $resolve
     *
     * @throws \InvalidArgumentException when a column holds a list or an object, which has no text form
     */
    public function compose(callable $resolve): ?string
    {
        $composed = null;

        foreach ($this->fields as $position => $field) {
            $value = $resolve($field);

            if ($value !== null && ! is_scalar($value)) {
                throw new \InvalidArgumentException("Field '{$field}' holds several values and cannot be combined into text");
            }

            $text = trim((string) $value);

            if ($text === '') {
                continue;
            }

            $composed = $composed === null
                ? $this->literals[0].$text
                : $composed.$this->literals[$position].$text;
        }

        return $composed === null ? null : $composed.$this->literals[count($this->fields)];
    }
}
