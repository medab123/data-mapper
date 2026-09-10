<?php

declare(strict_types=1);

namespace Medox\DataMapper\Tests\Unit;

use Medox\DataMapper\DataMapperService;
use Medox\DataMapper\DTO\MappingConfigurationData;
use Medox\DataMapper\DTO\MappingRuleData;
use Medox\DataMapper\FieldExtractor;
use Medox\DataMapper\Tests\TestCase;
use Medox\DataMapper\ValueTransformer;
use Spatie\LaravelData\DataCollection;

/**
 * `image*` — one list from the columns a source spread across a numbered set.
 */
class NumberedColumnsTest extends TestCase
{
    private function extractor(): FieldExtractor
    {
        return new FieldExtractor;
    }

    public function test_numbered_columns_collect_into_one_ordered_list(): void
    {
        $row = [
            'image0' => 'a.jpg',
            'image1' => 'b.jpg',
            'image2' => 'c.jpg',
        ];

        $this->assertSame(
            ['a.jpg', 'b.jpg', 'c.jpg'],
            $this->extractor()->extractValueForMapping($row, 'image*')
        );
    }

    public function test_the_number_orders_the_list_not_the_row(): void
    {
        // A feed that reaches ten photos carries image10 right after image1.
        $row = [
            'image1' => 'b.jpg',
            'image10' => 'k.jpg',
            'image2' => 'c.jpg',
            'image0' => 'a.jpg',
        ];

        $this->assertSame(
            ['a.jpg', 'b.jpg', 'c.jpg', 'k.jpg'],
            $this->extractor()->extractValueForMapping($row, 'image*')
        );
    }

    public function test_only_a_number_completes_the_name(): void
    {
        // The reason this is anchored to digits: none of these are photos.
        $row = [
            'image0' => 'a.jpg',
            'image1' => 'b.jpg',
            'imagecaption' => 'Front three-quarter',
            'imagecount' => '2',
            'imagemodifieddate' => '2026-09-10',
            'mainimage' => 'main.jpg',
        ];

        $this->assertSame(
            ['a.jpg', 'b.jpg'],
            $this->extractor()->extractValueForMapping($row, 'image*')
        );
    }

    public function test_columns_present_but_empty_are_dropped(): void
    {
        // Three photos in a nine-column feed: XML leaves nulls, CSV leaves blanks.
        $row = [
            'image0' => 'a.jpg',
            'image1' => 'b.jpg',
            'image2' => 'c.jpg',
            'image3' => null,
            'image4' => '',
            'image5' => null,
        ];

        $this->assertSame(
            ['a.jpg', 'b.jpg', 'c.jpg'],
            $this->extractor()->extractValueForMapping($row, 'image*')
        );
    }

    public function test_the_wildcard_may_sit_inside_the_name(): void
    {
        $row = [
            'Image_1_URL' => 'a.jpg',
            'Image_2_URL' => 'b.jpg',
            'Image_Count' => '2',
        ];

        $this->assertSame(
            ['a.jpg', 'b.jpg'],
            $this->extractor()->extractValueForMapping($row, 'Image_*_URL')
        );
    }

    public function test_a_dotted_prefix_addresses_a_nested_object(): void
    {
        $row = [
            'photos' => [
                'image0' => 'a.jpg',
                'image1' => 'b.jpg',
            ],
        ];

        $this->assertSame(
            ['a.jpg', 'b.jpg'],
            $this->extractor()->extractValueForMapping($row, 'photos.image*')
        );
    }

    public function test_case_is_forgiven(): void
    {
        $row = ['Image0' => 'a.jpg', 'IMAGE1' => 'b.jpg'];

        $this->assertSame(
            ['a.jpg', 'b.jpg'],
            $this->extractor()->extractValueForMapping($row, 'image*')
        );
    }

    public function test_a_row_carrying_none_of_them_extracts_null(): void
    {
        $row = ['vin' => '1FTFW1ET5DFC10312'];

        $this->assertNull($this->extractor()->extractValueForMapping($row, 'image*'));
        $this->assertSame([], $this->extractor()->extractNumberedValues($row, 'image*'));
    }

    public function test_required_means_the_row_carried_at_least_one(): void
    {
        $rules = new DataCollection(MappingRuleData::class, [
            new MappingRuleData(sourceField: 'image*', targetField: 'images', isRequired: true),
        ]);

        $config = new MappingConfigurationData(
            data: [['image0' => 'a.jpg'], ['imagecaption' => 'no photos here']],
            mappingRules: $rules,
            headers: [],
        );

        $result = $this->service()->map($config);

        $this->assertCount(1, $result->mappedData);
        $this->assertSame(['a.jpg'], $result->mappedData[0]['images']);
        $this->assertNotEmpty($result->errors);
    }

    public function test_a_mapped_row_carries_the_list_under_one_target(): void
    {
        $rules = new DataCollection(MappingRuleData::class, [
            new MappingRuleData(sourceField: 'vin', targetField: 'vin'),
            new MappingRuleData(sourceField: 'image*', targetField: 'images'),
        ]);

        $config = new MappingConfigurationData(
            data: [[
                'vin' => '1FTFW1ET5DFC10312',
                'image0' => 'a.jpg',
                'image1' => 'b.jpg',
                'image2' => '',
            ]],
            mappingRules: $rules,
            headers: [],
        );

        $result = $this->service()->map($config);

        $this->assertSame('1FTFW1ET5DFC10312', $result->mappedData[0]['vin']);
        $this->assertSame(['a.jpg', 'b.jpg'], $result->mappedData[0]['images']);
        $this->assertSame([], $result->errors);
    }

    public function test_the_older_wildcard_notation_is_untouched(): void
    {
        $extractor = $this->extractor();

        $nested = ['images' => [['url' => 'a.jpg'], ['url' => 'b.jpg']]];

        $this->assertSame(['a.jpg', 'b.jpg'], $extractor->extractValueForMapping($nested, 'images.*.url'));

        // A bare "*" tail is the older notation's, and names no numbered set.
        $this->assertNull($extractor->extractValueForMapping(['items' => ['a', 'b']], 'items.*'));
    }

    public function test_a_field_name_without_the_wildcard_reads_one_column(): void
    {
        $row = ['images' => 'a.jpg,b.jpg', 'image0' => 'ignored.jpg'];

        $this->assertSame('a.jpg,b.jpg', $this->extractor()->extractValueForMapping($row, 'images'));
    }

    private function service(): DataMapperService
    {
        return new DataMapperService(new ValueTransformer, new FieldExtractor);
    }
}
