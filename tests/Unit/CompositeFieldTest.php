<?php

declare(strict_types=1);

namespace Medox\DataMapper\Tests\Unit;

use Medox\DataMapper\DataMapperService;
use Medox\DataMapper\DTO\DataMappingResultData;
use Medox\DataMapper\DTO\MappingConfigurationData;
use Medox\DataMapper\DTO\MappingRuleData;
use Medox\DataMapper\FieldExtractor;
use Medox\DataMapper\Tests\TestCase;
use Medox\DataMapper\ValueTransformer;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\DataCollection;

/**
 * `{Location}{Stock #}` — one text value from several columns.
 */
class CompositeFieldTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $row
     */
    #[DataProvider('templates')]
    public function test_a_template_combines_columns(array $row, string $template, ?string $expected): void
    {
        $this->assertSame($expected, (new FieldExtractor)->extractValueForMapping($row, $template));
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string|null}>
     */
    public static function templates(): array
    {
        return [
            'no separator' => [['Location' => 'W', 'Stock #' => '5485'], '{Location}{Stock #}', 'W5485'],
            'separator' => [['a' => 'Ford', 'b' => 'Focus'], '{a}-{b}', 'Ford-Focus'],
            'blank first drops the separator' => [['a' => '', 'b' => 'Focus'], '{a}-{b}', 'Focus'],
            'blank last drops the separator' => [['a' => 'Ford', 'b' => ' '], '{a}-{b}', 'Ford'],
            'blank middle keeps one separator' => [['a' => '1', 'b' => null, 'c' => '3'], '{a}/{b}-{c}', '1-3'],
            'missing column is blank' => [['b' => 'Focus'], '{a} {b}', 'Focus'],
            'prefix and suffix' => [['a' => '7'], 'W{a}-X', 'W7-X'],
            'all blank is null, not the fixed text' => [['a' => '', 'b' => null], 'W{a}-{b}', null],
            'values are trimmed' => [['a' => ' W ', 'b' => ' 1 '], '{a}{b}', 'W1'],
            'zero is a value' => [['a' => '0', 'b' => 0], '{a}{b}', '00'],
            'column case is forgiven' => [['LOCATION' => 'W', 'Stock' => '1'], '{location}{stock}', 'W1'],
            'nested path' => [['lot' => ['code' => 'W'], 'n' => 12], '{lot.code}{n}', 'W12'],
            'a column spelled like the template wins' => [['{a}{b}' => 'own', 'a' => '1', 'b' => '2'], '{a}{b}', 'own'],
            'an unclosed brace is a plain column name' => [['a' => '1', 'b' => '2'], '{a}{b', null],
            'empty braces are a plain column name' => [['a' => '1'], '{}{a}', null],
        ];
    }

    public function test_indexed_rows_combine_the_same_way(): void
    {
        $result = $this->map(
            [['W', '5485'], ['', '5486'], ['', '']],
            new MappingRuleData(sourceField: '{Location}-{Stock #}', targetField: 'stock_id', defaultValue: 'none'),
            ['Location', 'Stock #'],
        );

        $this->assertSame(
            [['stock_id' => 'W-5485'], ['stock_id' => '5486'], ['stock_id' => 'none']],
            $result->mappedData
        );
    }

    public function test_value_mapping_and_transformer_run_on_the_combined_text(): void
    {
        $result = $this->map(
            [['a' => 'w', 'b' => '1'], ['a' => 'x', 'b' => '2']],
            new MappingRuleData(
                sourceField: '{a}{b}',
                targetField: 'code',
                transformation: 'upper',
                valueMapping: [['from' => 'w1', 'to' => 'west']],
            ),
        );

        $this->assertSame([['code' => 'WEST'], ['code' => 'X2']], $result->mappedData);
    }

    public function test_required_fails_only_when_every_column_is_blank(): void
    {
        $result = $this->map(
            [['a' => '', 'b' => '1'], ['a' => '', 'b' => '']],
            new MappingRuleData(sourceField: '{a}{b}', targetField: 'code', isRequired: true),
        );

        $this->assertSame([['code' => '1']], $result->mappedData);
        $this->assertCount(1, $result->errors);
    }

    public function test_a_column_holding_a_list_fails_the_row_by_name(): void
    {
        $result = $this->map(
            [['a' => ['x', 'y'], 'b' => '1']],
            new MappingRuleData(sourceField: '{a}{b}', targetField: 'code'),
        );

        $this->assertSame([], $result->mappedData);
        $this->assertStringContainsString("Field 'a' holds several values", $result->errors[0]);
    }

    /**
     * @param  array<int, array<array-key, mixed>>  $rows
     * @param  list<string>  $headers
     */
    private function map(array $rows, MappingRuleData $rule, array $headers = []): DataMappingResultData
    {
        return (new DataMapperService(new ValueTransformer, new FieldExtractor))->map(new MappingConfigurationData(
            data: $rows,
            mappingRules: MappingRuleData::collect([$rule], DataCollection::class),
            headers: $headers,
        ));
    }
}
