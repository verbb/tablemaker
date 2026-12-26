<?php

declare(strict_types=1);

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use craft\helpers\Json;
use verbb\tablemaker\fields\TableMakerField;
use verbb\tablemaker\helpers\TableValue;
use verbb\tablemaker\models\TableMakerData;

function colspanFixture(array $colspans = []): array
{
    $value = [
        'columns' => [
            'col0' => ['heading' => 'Plan', 'type' => 'heading'],
            'col1' => ['heading' => 'Price', 'type' => 'singleline'],
            'col2' => ['heading' => 'Active', 'type' => 'lightswitch'],
            'col3' => ['heading' => 'Notes', 'type' => 'singleline'],
        ],
        'rows' => [
            'row0' => ['col0' => 'Basic', 'col1' => '$10', 'col2' => true, 'col3' => 'Monthly'],
            'row1' => ['col0' => 'Pro', 'col1' => 'Contact us', 'col2' => true, 'col3' => 'Hidden'],
        ],
    ];

    if ($colspans !== []) {
        $value['colspans'] = $colspans;
    }

    return $value;
}

describe('Colspan storage', function() {
    it('keeps the stored shape of tables without spans', function() {
        $storage = TableValue::normalize(colspanFixture(), true)->toStorage();

        expect($storage)->not->toHaveKey('colspans')
            ->and(Json::encode($storage))->toBe(Json::encode(TableValue::toStorage(
                TableValue::normalize(colspanFixture(), true)->columnsArray(),
                TableValue::normalize(colspanFixture(), true)->rowsArray(),
            )))
            ->and(array_keys($storage))->toBe(['columns', 'rows', 'columnOrder', 'rowOrder', 'cellEncoding']);
        expect(TableValue::normalize(['columns' => [], 'rows' => [], 'colspans' => []])->toStorage())->not->toHaveKey('colspans');
    });

    it('clamps, validates and orders spans and clears covered cells', function() {
        $value = TableValue::normalize(colspanFixture([
            'row1' => ['col3' => 2, 'col1' => '9', 'col2' => 2],
            'row0' => ['col0' => 1, 'col3' => 3, 'missing' => 2],
            'row9' => ['col0' => 2],
        ]), true);

        // row1: col1 spans to the row end (clamped from 9), so the col2/col3 spans
        // start inside it and are dropped. row0: the last column can't span.
        expect($value->colspans)->toBe(['row1' => ['col1' => 3]])
            ->and($value->rowsArray()['row1'])->toBe(['col0' => 'Pro', 'col1' => 'Contact us', 'col2' => false, 'col3' => null])
            ->and($value->rowsArray()['row0']['col3'])->toBe('Monthly');

        $storage = $value->toStorage();
        expect($storage['colspans'])->toBe(['row1' => ['col1' => 3]])
            ->and(array_keys($storage))->toBe(['columns', 'rows', 'columnOrder', 'rowOrder', 'cellEncoding', 'colspans'])
            ->and(TableValue::normalize($storage)->colspans)->toBe(['row1' => ['col1' => 3]]);
    });

    it('ignores spans that are not whole numbers', function(mixed $span) {
        expect(TableValue::normalize(colspanFixture(['row0' => ['col0' => $span]]), true)->colspans)->toBe([]);
    })->with([[1.5], ['two'], [true], [['2']], [null], [-2], ['']]);

    it('needs at least two columns to span', function() {
        $value = TableValue::normalize([
            'columns' => [['heading' => 'Only', 'type' => 'singleline']],
            'rows' => [['One']],
            'colspans' => [['2']],
        ], true);

        expect($value->colspans)->toBe([]);
    });

    it('maps positional spans through omitted columns and renamed rows', function() {
        $value = TableValue::normalize([
            'columns' => [[], ['heading' => 'A', 'type' => 'singleline'], [], ['heading' => 'B', 'type' => 'singleline'], ['heading' => 'C', 'type' => 'singleline']],
            'rows' => [['x', 'One', 'x', 'Two', 'Three'], ['x', 'Four', 'x', 'Five', 'Six']],
            'colspans' => [[0, 0, 0, 2, 0], [0, 3, 0, 0, 0]],
        ], true);

        // Skipped definitions keep their positions, so the columns are col1, col3 and col4.
        expect($value->colspans)->toBe(['row0' => ['col3' => 2], 'row1' => ['col1' => 3]])
            ->and($value->rowsArray())->toBe([
                'row0' => ['col1' => 'One', 'col3' => 'Two', 'col4' => null],
                'row1' => ['col1' => 'Four', 'col3' => null, 'col4' => null],
            ]);
    });

    it('drops stale spans when PHP callers change columns or rows', function() {
        $value = TableValue::normalize(colspanFixture(['row0' => ['col1' => 2], 'row1' => ['col0' => 4]]), true);
        unset($value->columns['col3'], $value->rows['row0']);

        expect($value->toStorage()['colspans'])->toBe(['row1' => ['col0' => 3]])
            ->and($value->colspan('row1', 'col2'))->toBe(0)
            ->and((string)$value->table)->toContain('<th scope="row" colspan="3">Pro</th></tr>');
    });

    it('keeps text in columns that a span didn’t cover when PHP callers change the columns', function(Closure $change, array $spans, array $cells) {
        $value = TableValue::normalize(colspanFixture(['row1' => ['col1' => 2]]), true);
        $stored = $change($value);
        $saved = TableValue::normalize($stored instanceof TableMakerData ? $stored->toStorage() : $stored);

        expect($saved->colspans)->toBe($spans)
            ->and($saved->rowsArray()['row1'])->toBe($cells);
    })->with([
        'a covered column removed' => [function($value) {
            unset($value->columns['col2']);

            return $value;
        }, [], ['col0' => 'Pro', 'col1' => 'Contact us', 'col3' => 'Hidden']],
        'a covered column removed from a stored value' => [function($value) {
            $stored = $value->toStorage();
            unset($stored['columns']['col2']);

            return $stored;
        }, [], ['col0' => 'Pro', 'col1' => 'Contact us', 'col3' => 'Hidden']],
        'a column moved into the span' => [function($value) {
            $columns = $value->columnsArray();
            $value['columns'] = ['col0' => $columns['col0'], 'col1' => $columns['col1'], 'col3' => $columns['col3'], 'col2' => $columns['col2']];

            return $value;
        }, [], ['col0' => 'Pro', 'col1' => 'Contact us', 'col3' => 'Hidden', 'col2' => false]],
        'a column removed before the span' => [function($value) {
            unset($value->columns['col0']);

            return $value;
        }, ['row1' => ['col1' => 2]], ['col1' => 'Contact us', 'col2' => false, 'col3' => 'Hidden']],
        'spans set for the new columns' => [function($value) {
            unset($value->columns['col2']);
            $value->colspans = ['row1' => ['col0' => 2]];

            return $value;
        }, ['row1' => ['col0' => 2]], ['col0' => 'Pro', 'col1' => null, 'col3' => 'Hidden']],
        'a span changed in another row first' => [function($value) {
            $value->colspans['row0'] = ['col0' => 2];
            unset($value->columns['col2']);

            return $value;
        }, ['row0' => ['col0' => 2]], ['col0' => 'Pro', 'col1' => 'Contact us', 'col3' => 'Hidden']],
        'a span changed in another row afterwards' => [function($value) {
            unset($value->columns['col2']);
            $value->colspans['row0'] = ['col0' => 2];

            return $value;
        }, ['row0' => ['col0' => 2]], ['col0' => 'Pro', 'col1' => 'Contact us', 'col3' => 'Hidden']],
        'spans set before the columns change' => [function($value) {
            $value['colspans'] = ['row0' => ['col0' => 2]] + $value['colspans'];
            unset($value->columns['col2']);

            return $value;
        }, ['row0' => ['col0' => 2]], ['col0' => 'Pro', 'col1' => 'Contact us', 'col3' => 'Hidden']],
        'the same spans set for the new columns' => [function($value) {
            unset($value->columns['col2']);
            $value['colspans'] = ['row1' => ['col1' => 2]];

            return $value;
        }, ['row1' => ['col1' => 2]], ['col0' => 'Pro', 'col1' => 'Contact us', 'col3' => null]],
    ]);

    it('carries spans through copied values', function() {
        $value = TableValue::normalize(colspanFixture(['row0' => ['col1' => 2]]), true);
        $copy = TableValue::normalize($value->toStorage());

        expect($copy->colspans)->toBe(['row0' => ['col1' => 2]]);
    });
});

describe('Colspan output', function() {
    it('renders colspan attributes and skips covered cells', function() {
        $value = TableValue::normalize(colspanFixture(['row0' => ['col0' => 2], 'row1' => ['col1' => 3]]), true);
        $html = (string)$value->getTable();

        expect($html)->toContain('<thead><tr><th align="left" style="text-align: left;">Plan</th><th align="left" style="text-align: left;">Price</th>')
            ->and(substr_count($html, '<th align='))->toBe(4)
            ->and($html)->toContain('<tr><th scope="row" colspan="2">Basic</th><td>1</td><td>Monthly</td></tr>')
            ->and($html)->toContain('<tr><th scope="row">Pro</th><td colspan="3">Contact us</td></tr>');
    });

    it('includes spans when a whole value is looped over or output as JSON', function() {
        $plain = TableValue::normalize(colspanFixture(), true);
        $merged = TableValue::normalize(colspanFixture(['row1' => ['col1' => 3]]), true);

        expect(Json::decode(Json::encode($merged))['colspans'] ?? null)->toBe(['row1' => ['col1' => 3]])
            ->and($merged)->toHaveCount(count(iterator_to_array($merged)))
            ->and(array_keys(iterator_to_array($plain)))->toBe(['columns', 'rows', 'caption', 'table'])
            ->and($plain)->toHaveCount(4);
    });

    it('renders tables without spans exactly as before', function() {
        $html = (string)TableValue::normalize(colspanFixture(), true)->getTable();

        expect($html)->not->toContain('colspan')
            ->and($html)->toContain('<tr><th scope="row">Basic</th><td>$10</td><td>1</td><td>Monthly</td></tr>');
    });

    it('exposes named and positional spans to Twig row loops', function() {
        $value = TableValue::normalize(colspanFixture(['row1' => ['col1' => 2]]), true);
        $twig = new Environment(new ArrayLoader([
            'named' => '{% for rowId, row in value.rows %}{% for colId, cell in row %}{% set span = value.colspan(rowId, colId) %}{% if span %}[{{ cell }}{% if span > 1 %}:{{ span }}{% endif %}]{% endif %}{% endfor %}|{% endfor %}',
            'positional' => '{% for row in value.rows %}{% set r = loop.index0 %}{% for cell in row %}{{ value.colspan(r, loop.index0) }}{% endfor %}|{% endfor %}',
            'map' => '{{ value.colspans | json_encode | raw }}',
        ]), ['strict_variables' => true]);

        expect($twig->render('named', ['value' => $value]))->toBe('[Basic][$10][1][Monthly]|[Pro][Contact us:2][Hidden]|')
            ->and($twig->render('positional', ['value' => $value]))->toBe('1111|1201|')
            ->and($twig->render('map', ['value' => $value]))->toBe('{"row1":{"col1":2}}')
            ->and($value->colspan('missing', 'col0'))->toBe(1)
            ->and($value->colspan(1, 'col2'))->toBe(0);
    });

    it('exposes spans aligned with rows through the GraphQL resolver', function() {
        $field = new TableMakerField(['name' => 'Colspan GraphQL', 'handle' => 'colspanGql' . bin2hex(random_bytes(4))]);
        $value = TableValue::normalize(colspanFixture(['row1' => ['col0' => 2]]), true);
        $type = $field->getContentGqlType();

        expect(($type->getField('colspans')->resolveFn)($value))->toBe([[1, 1, 1, 1], [2, 0, 1, 1]])
            ->and(($type->getField('rows')->resolveFn)($value))->toBe([['Basic', '$10', '1', 'Monthly'], ['Pro', null, '1', 'Hidden']])
            ->and(($type->getField('colspans')->resolveFn)(TableValue::normalize(colspanFixture(), true)))->toBe([[1, 1, 1, 1], [1, 1, 1, 1]]);

        $input = $field->getContentGqlMutationArgumentType();
        expect($input->getField('colspans')->getType()->toString())->toBe('[[Int]]');
    });
});

describe('Colspan field input', function() {
    it('disables merging by default', function() {
        expect((new TableMakerField())->enableMergedCells)->toBeFalse();
    });

    it('serializes spans in the same shape as the browser serializer', function() {
        $field = new TableMakerField(['name' => 'Colspan payload', 'handle' => 'colspanPayload']);
        $value = TableValue::normalize([
            'columns' => [
                'col0' => ['heading' => 'A', 'type' => 'singleline'],
                'col1' => ['heading' => 'B', 'type' => 'checkbox'],
                'col2' => ['heading' => 'C', 'type' => 'singleline'],
            ],
            'rows' => ['row0' => ['col0' => 'Wide', 'col1' => true, 'col2' => 'Covered'], 'row1' => ['col0' => 'x', 'col1' => false, 'col2' => 'y']],
            'colspans' => ['row0' => ['col0' => 3]],
            'caption' => 'Plans',
        ], true);

        $method = new ReflectionMethod($field, 'serializeEditorValue');
        $payload = $method->invoke($field, $value->columnsArray(), $value->rowsArray(), $value->caption, $value->colspans);

        expect($payload)->toBe('{"columns":{"col0":{"heading":"A","type":"singleline","width":"","align":""},"col1":{"heading":"B","type":"checkbox","width":"","align":""},"col2":{"heading":"C","type":"singleline","width":"","align":""}},"rows":{"row0":{"col0":"Wide","col1":false,"col2":""},"row1":{"col0":"x","col1":false,"col2":"y"}},"colspans":{"row0":{"col0":3}},"caption":"Plans"}');
    });

    it('passes spans and the merge setting to the field input', function() {
        Tests\Support\CpRequestContext::activate('entries');
        $field = new TableMakerField([
            'name' => 'Merged table',
            'handle' => 'mergedTable',
            'enableMergedCells' => true,
        ]);

        $html = $field->getInputHtml(TableValue::normalize(colspanFixture(['row0' => ['col1' => 2]]), true), null);

        expect($html)->toContain('&quot;colspans&quot;:{&quot;row0&quot;:{&quot;col1&quot;:2}}')
            ->and($html)->toContain('&quot;enableMergedCells&quot;:true');
    });
});
