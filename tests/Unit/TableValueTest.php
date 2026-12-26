<?php

declare(strict_types=1);

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use craft\elements\Entry;
use Twig\Markup;
use craft\elements\GlobalSet;
use craft\fieldlayoutelements\CustomField;
use craft\fields\data\MultiOptionsFieldData;
use craft\fields\data\SingleOptionFieldData;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\web\View;
use verbb\tablemaker\fields\TableMakerField;
use verbb\tablemaker\helpers\TableValue;
use verbb\tablemaker\models\DualAccessMap;
use verbb\tablemaker\models\RejectedTableData;
use verbb\tablemaker\models\TableMakerData;

describe('DualAccessMap', function() {
    it('appends after deletion without replacing an existing row', function() {
        $value = TableValue::normalize([
            'columns' => [['heading' => 'Plan', 'type' => 'singleline']],
            'rows' => [['First']],
        ], true);
        $value->rows[] = ['col0' => 'Second'];
        $value->rows[] = ['col0' => 'Third'];
        unset($value->rows[0]);
        $value->rows[] = ['col0' => 'Fourth'];
        expect(array_column($value->rowsArray(), 'col0'))->toBe(['Second', 'Third', 'Fourth']);
        expect(array_column(TableValue::normalize($value->toStorage())->rowsArray(), 'col0'))->toBe(['Second', 'Third', 'Fourth']);
    });

    it('preserves constructor identities before enabling positional updates', function() {
        $items = [2 => 'A', 0 => 'B', 1 => 'C'];
        $map = new DualAccessMap($items);
        expect($map->all())->toBe($items);
        $map[0] = 'Updated A';
        expect($map->all())->toBe([2 => 'Updated A', 0 => 'B', 1 => 'C']);
        expect((new DualAccessMap(['col0' => 'A', 0 => 'B']))->all())->toBe(['col0' => 'A', 0 => 'B']);
    });

    it('applies nested edits to column metadata and appended rows', function() {
        $value = TableValue::normalize([
            'columns' => [['heading' => 'Plan', 'type' => 'singleline']],
            'rows' => [['Original']],
        ], true);
        $value->columns[0]['heading'] = 'Renamed';
        $value->rows[] = ['col0' => 'Appended'];
        $value->rows[1]['col0'] = 'Changed';
        expect($value->columns['col0']['heading'])->toBe('Renamed');
        expect($value->rowsArray()['item1']['col0'])->toBe('Changed');
        expect((string)$value->table)->toContain('Renamed')->toContain('Changed');
        expect($value->rows['missing'])->toBeNull();
        expect(count($value->rows))->toBe(2);
        $rows = $value->rowsArray();
        $columns = $value->columnsArray();
        $rows['item1']['col0'] = 'Detached';
        $columns['col0']['heading'] = 'Detached';
        expect($value->rows[1]['col0'])->toBe('Changed');
        expect($value->columns[0]['heading'])->toBe('Renamed');
    });

    it('keeps copied row values independent of the source table', function() {
        $original = new TableMakerData(['col0' => ['heading' => 'Plan']], ['row0' => ['col0' => 'Original']]);
        $copy = new TableMakerData($original->columns, $original->rows);
        $copy->rows['row0']['col0'] = 'Copy';
        expect($original->rows['row0']['col0'])->toBe('Original');
        expect($copy->rows['row0']['col0'])->toBe('Copy');
    });

    it('wraps reordered numeric table arrays without overwriting rows or cells', function() {
        $columns = [2 => ['heading' => 'A'], 0 => ['heading' => 'B']];
        $rows = [4 => [2 => 'First A', 0 => 'First B'], 0 => [2 => 'Second A', 0 => 'Second B']];
        $value = new TableMakerData($columns, $rows);
        expect($value->columnsArray())->toBe($columns);
        expect($value->rowsArray())->toBe($rows);
        $copied = new TableMakerData($value->columns, $value->rows);
        expect($copied->rowsArray())->toBe($rows);
    });

    it('exposes named and positional access to the same entry', function() {
        $map = new DualAccessMap([
            'col0' => ['heading' => 'Plan', 'align' => 'right'],
            'col1' => ['heading' => 'Price', 'align' => 'left'],
        ]);

        expect($map[0]['heading'])->toBe('Plan');
        expect($map['col0']['heading'])->toBe('Plan');
        expect($map[1]['align'])->toBe('left');
        expect($map['col1']['align'])->toBe('left');
    });

    it('foreach yields each entry once under its named key', function() {
        $map = new DualAccessMap([
            'col0' => 'a',
            'col1' => 'b',
        ]);

        $keys = [];
        foreach ($map as $key => $value) {
            $keys[] = $key;
        }

        expect($keys)->toBe(['col0', 'col1']);
        expect(count($map))->toBe(2);
    });

    it('jsonSerialize returns named keys only', function() {
        $map = new DualAccessMap(['col0' => 'x', 'col1' => 'y']);

        expect(json_encode($map))->toBe('{"col0":"x","col1":"y"}');
    });

    it('unsetting a positional index reindexes remaining order', function() {
        $map = new DualAccessMap([
            'col0' => 'a',
            'col1' => 'b',
            'col2' => 'c',
        ]);

        unset($map[1]);

        expect($map[0])->toBe('a');
        expect($map[1])->toBe('c');
        expect(isset($map['col1']))->toBeFalse();
    });
});

describe('TableValue normalize + storage', function() {
    it('rejects impossible ISO calendar dates without rolling to another day', function(string $input) {
        expect(TableValue::normalizeCell('date', $input, true))->toBeNull();
    })->with(['2026-02-31', '2026-02-29', '2100-02-29', '2026-00-10', '2026-13-01', '0000-01-01']);

    it('preserves valid leap days and legacy ISO date values', function() {
        expect(TableValue::normalizeCell('date', '2024-02-29', true))->toBe('2024-02-29');
        expect(TableValue::normalizeCell('date', '2000-02-29T19:05:00+10:00', true))->toBe('2000-02-29');
        expect(TableValue::normalizeCell('date', '0099-01-01', true))->toBe('0099-01-01');
    });

    it('preserves numeric precision across storage and editor JSON', function(mixed $input, mixed $expected) {
        $value = TableValue::normalize([
            'columns' => [['heading' => 'Number', 'type' => 'number']],
            'rows' => [[$input]],
        ], true);
        expect($value->rows['row0']['col0'])->toBe($expected);
        $reloaded = TableValue::normalize($value->toStorage());
        expect($reloaded->rows['row0']['col0'])->toBe($expected);
        $field = new TableMakerField(['name' => 'Numbers', 'handle' => 'numbers']);
        $serializer = new ReflectionMethod($field, 'serializeEditorValue');
        $json = $serializer->invoke($field, $reloaded->columnsArray(), $reloaded->rowsArray(), '');
        expect(json_decode($json, true)['rows']['row0']['col0'])->toBe($expected);
    })->with([
        'large integer string' => ['9007199254740993', '9007199254740993'],
        'existing large integer' => [9007199254740993, '9007199254740993'],
        'negative large integer' => [-9007199254740993, '-9007199254740993'],
        'precise decimal' => ['0.1234567890123456789', '0.1234567890123456789'],
        'exponent' => ['1.234567890123456789e20', '1.234567890123456789e20'],
        'numeric whitespace and plus' => [' +1.25 ', '1.25'],
        'trailing decimal point' => ['1.e2', '1e2'],
        'native zero' => [0, 0],
        'native decimal' => [9.5, 9.5],
    ]);

    it('rejects invalid and nonfinite number cells', function(mixed $value) {
        expect(TableValue::validateCell('number', $value, $error))->toBeFalse();
        expect($error)->not->toBeEmpty();
    })->with(['text' => ['not a number'], 'overflow' => ['1e309'], 'infinity' => [INF], 'nan' => [NAN]]);

    it('keeps columns and rows taken from another table', function(Closure $build) {
        $link = '<p><a href="#entry:1:url">Read</a></p>';
        $source = TableValue::normalize([
            'columns' => [['heading' => 'Plan', 'type' => 'singleline'], ['heading' => 'More', 'type' => 'richtext']],
            'rows' => [['Basic', $link], ['Pro', $link], ['Team', $link]],
        ], true);
        $expected = $source->rowsArray();
        unset($expected['row1']);

        $value = TableValue::normalize($build($source) + ['caption' => 'New']);

        expect($value->columnsArray())->toBe($source->columnsArray())
            ->and($value->rowsArray())->toBe($expected)
            ->and($value->caption)->toBe('New');
    })->with([
        'row objects' => [fn($table) => ['columns' => $table->columnsArray(), 'rows' => array_filter(iterator_to_array($table->rows), fn($row) => $row['col0'] !== 'Pro')]],
        'both collections' => [function($table) {
            unset($table->rows['row1']);

            return ['columns' => $table->columns, 'rows' => $table->rows];
        }],
        'the columns only' => [fn($table) => ['columns' => $table->columns, 'rows' => array_filter($table->rowsArray(), fn($row) => $row['col0'] !== 'Pro')]],
        'a Laravel collection' => [fn($table) => ['columns' => collect($table->columns), 'rows' => collect($table->rows)->filter(fn($row) => $row['col0'] !== 'Pro')]],
        'a filtered iterator' => [fn($table) => ['columns' => $table->columnsArray(), 'rows' => new CallbackFilterIterator($table->rows->getIterator(), fn($row) => $row['col0'] !== 'Pro')]],
        'a row and an array' => [fn($table) => ['columns' => $table->columnsArray(), 'rows' => ['row0' => $table->rows['row0'], 'row2' => $table->rowsArray()['row2']]]],
    ]);

    it('accepts collections assigned to a table', function() {
        $table = TableValue::normalize([
            'columns' => [['heading' => 'Plan', 'type' => 'singleline']],
            'rows' => [['Basic'], ['Pro'], ['Team']],
        ], true);
        $columns = $table->columnsArray();
        $columns['col0']['heading'] = 'Tier';

        $table['columns'] = collect($columns);
        $table['rows'] = collect($table->rows)->filter(fn($row) => $row['col0'] !== 'Pro');

        expect($table->columnsArray())->toBe($columns)
            ->and($table->rowsArray())->toBe(['row0' => ['col0' => 'Basic'], 'row2' => ['col0' => 'Team']]);

        $table['rows'] = array_map(fn($row) => collect($row), $table->rowsArray());
        expect($table->rowsArray())->toBe(['row0' => ['col0' => 'Basic'], 'row2' => ['col0' => 'Team']]);
    });

    it('compares tables, rows and columns by their content', function() {
        $build = function(string $last = 'Team', ?int $siteId = 1) {
            $data = TableValue::normalize([
                'columns' => [['heading' => 'Plan', 'type' => 'singleline']],
                'rows' => [['Basic'], ['Pro'], [$last]],
            ], true);
            $data->siteId = $siteId;

            return $data;
        };

        expect($build() == $build())->toBeTrue()
            ->and($build() == $build('Agency'))->toBeFalse()
            ->and($build()->rows == $build()->rows)->toBeTrue()
            ->and($build()->rows['row0'] == $build()->rows['row0'])->toBeTrue()
            ->and($build()->rows['row0'] == $build()->rows['row1'])->toBeFalse()
            ->and(in_array($build(), [$build('Agency'), $build()]))->toBeTrue()
            ->and(unserialize(serialize($build())) == $build())->toBeTrue();
    });

    it('compares and links tables cached by earlier versions', function() {
        // A table serialized by 5.3.0, whose row holds the table itself.
        $cached = unserialize(str_replace('~', "\0", 'O:38:"verbb\tablemaker\models\TableMakerData":5:{s:7:"columns";O:37:"verbb\tablemaker\models\DualAccessMap":2:{s:44:"~verbb\tablemaker\models\DualAccessMap~items";a:1:{s:4:"col0";a:5:{s:7:"heading";s:4:"Plan";s:4:"type";s:10:"singleline";s:5:"width";s:0:"";s:5:"align";s:0:"";s:7:"options";a:0:{}}}s:44:"~verbb\tablemaker\models\DualAccessMap~order";a:1:{i:0;s:4:"col0";}}s:4:"rows";O:37:"verbb\tablemaker\models\DualAccessMap":2:{s:44:"~verbb\tablemaker\models\DualAccessMap~items";a:1:{s:4:"row0";O:32:"verbb\tablemaker\models\TableRow":3:{s:44:"~verbb\tablemaker\models\DualAccessMap~items";a:1:{s:4:"col0";s:5:"Basic";}s:44:"~verbb\tablemaker\models\DualAccessMap~order";a:1:{i:0;s:4:"col0";}s:40:"~verbb\tablemaker\models\TableRow~_table";r:1;}}s:44:"~verbb\tablemaker\models\DualAccessMap~order";a:1:{i:0;s:4:"row0";}}s:7:"caption";s:0:"";s:6:"siteId";i:1;s:8:"colspans";a:0:{}}'));
        $current = TableValue::normalize([
            'columns' => [['heading' => 'Plan', 'type' => 'singleline']],
            'rows' => [['Basic']],
        ], true);
        $current->siteId = 1;

        expect($cached == $current)->toBeTrue()
            ->and((new ReflectionProperty($cached->rows['row0'], '_siteId'))->getValue($cached->rows['row0']))->toBe(1);
    });

    it('keeps rows in step with their table, but not with a copy of it', function() {
        $data = TableValue::normalize([
            'columns' => [['heading' => 'Plan', 'type' => 'singleline']],
            'rows' => [['Basic']],
        ], true);
        $row = $data->rows['row0'];
        $read = function(string $property) use ($row) {
            return (new ReflectionProperty($row, $property))->getValue($row);
        };

        $copy = clone $data;
        $copy->siteId = 5;
        $copy['columns'] = [];
        expect($data->siteId)->toBeNull()
            ->and($data->columnsArray())->toHaveCount(1);

        // The site is set after the table is built, and columns can be replaced.
        $data->siteId = 2;
        $data['columns'] = ['col0' => ['heading' => 'Tier', 'type' => 'richtext']];
        expect($read('_siteId'))->toBe(2)
            ->and($read('_columns')->all()['col0']['heading'])->toBe('Tier')
            ->and($copy->siteId)->toBe(5);

        // Rows can outlast the table they came from.
        unset($data);
        expect($read('_siteId'))->toBe(2)
            ->and($row['col0'])->toBe('Basic');
    });

    it('reserves existing named identities before repairing inserted keys', function() {
        $data = TableValue::normalize([
            'columns' => [
                'col_new' => ['heading' => 'Inserted', 'type' => 'singleline'],
                'col0' => ['heading' => 'Original', 'type' => 'singleline'],
                'col1' => ['heading' => 'Another', 'type' => 'singleline'],
            ],
            'rows' => [
                'row_new' => ['col_new' => 'New'],
                'row0' => ['col0' => 'Original A', 'col1' => 'Original B'],
                'row1' => ['col0' => 'Original C', 'col1' => 'Original D'],
            ],
        ], true);
        expect(array_keys($data->columnsArray()))->toBe(['col2', 'col0', 'col1']);
        expect(array_keys($data->rowsArray()))->toBe(['row2', 'row0', 'row1']);
        expect($data->rows['row0']['col0'])->toBe('Original A');
        expect(TableValue::normalize($data->toStorage())->rows['row1']['col1'])->toBe('Original D');
    });

    it('preserves original cell positions when invalid column definitions are skipped', function(mixed $omitted) {
        $data = TableValue::normalize([
            'columns' => [$omitted, ['heading' => 'Price', 'type' => 'singleline']],
            'rows' => [['Omitted cell', 'Correct price']],
        ], true);
        expect($data->rowsArray())->toBe(['row0' => ['col1' => 'Correct price']]);
    })->with(['null column' => [null], 'empty column' => [[]]]);

    it('preserves literal shortcodes in legacy cells and subsequent saves', function() {
        $cells = [':smile:', '\\:smile\\:', ':smile:smile:', '😄', '\\folder\\file', '__MB4_DL__text__MB4_DR__'];
        $data = TableValue::normalize([
            'columns' => [['heading' => 'Literal', 'type' => 'select', 'options' => array_map(
                static fn(string $cell) => ['label' => $cell, 'value' => $cell], $cells,
            )]],
            'rows' => array_map(static fn(string $cell) => [$cell], $cells),
        ]);
        for ($save = 0; $save < 3; $save++) {
            expect(array_column($data->rowsArray(), 'col0'))->toBe($cells);
            expect(array_column($data->columns['col0']['options'], 'value'))->toBe($cells);
            $data = TableValue::normalize($data->toStorage());
        }
    });

    it('stores slashes and Unicode as written, so Craft’s Find and Replace can match them', function() {
        $db = Craft::$app->getDb();
        $supportsMb4 = $db->getSupportsMb4();
        $db->setSupportsMb4(true);

        try {
            $cells = ['https://old.example/pricing', 'Café – €9', '東京 🎉'];
            $data = TableValue::normalize([
                'columns' => [['heading' => 'Text', 'type' => 'singleline']],
                'rows' => array_map(static fn(string $cell) => [$cell], $cells),
            ], true);
            $stored = $data->toStorage();

            expect(array_column($stored['rows'], 'col0'))->toBe(array_map(static fn(string $cell) => '"' . $cell . '"', $cells));
            expect(array_column(TableValue::normalize($stored)->rowsArray(), 'col0'))->toBe($cells);

            // Cells saved before the change hold escaped slashes and characters.
            $stored['rows'] = array_map(static fn(string $cell) => ['col0' => json_encode($cell)], $cells);
            expect(array_column(TableValue::normalize($stored)->rowsArray(), 'col0'))->toBe($cells);
        } finally {
            $db->setSupportsMb4($supportsMb4);
        }
    });

    it('stores new literal text without shortcode or backslash collisions', function(bool $mb4) {
        $db = Craft::$app->getDb();
        $supportsMb4 = $db->getSupportsMb4();
        $db->setSupportsMb4($mb4);
        $cells = [':smile:', '\\:smile\\:', ':smile:smile:', 'https://a.example/b', '😄', '𠀀', '"quoted"', '\\folder\\file'];
        $data = TableValue::normalize([
            'columns' => [['heading' => 'Text', 'type' => 'singleline']],
            'rows' => array_map(static fn(string $cell) => [$cell], $cells),
        ], true);
        try {
            for ($save = 0; $save < 3; $save++) {
                $stored = $data->toStorage();
                foreach ($stored['rows'] as $row) {
                    // Four-byte characters can't be stored as they are without mb4 support.
                    expect($mb4 || !preg_match('/[^\x00-\x7f]/', $row['col0']))->toBeTrue();
                    expect($row['col0'])->not->toContain('\/');
                }
                $data = TableValue::normalize($stored);
                expect(array_column($data->rowsArray(), 'col0'))->toBe($cells);
            }
        } finally {
            $db->setSupportsMb4($supportsMb4);
        }
    })->with(['with mb4 support' => [true], 'without mb4 support' => [false]]);

    it('does not decode storage markers supplied as editor input', function() {
        $data = TableValue::normalize([
            'cellEncoding' => 'json-v1',
            'columns' => ['col0' => ['heading' => 'Text', 'type' => 'singleline']],
            'rows' => ['row0' => ['col0' => '"quoted"']],
        ], true);
        expect($data->rows['row0']['col0'])->toBe('"quoted"');
    });

    it('continues decoding unmarked canonical beta values', function() {
        $data = TableValue::normalize([
            'columns' => ['col0' => ['heading' => 'Text', 'type' => 'singleline']],
            'rows' => ['row0' => ['col0' => '\\:smile\\:'], 'row1' => ['col0' => ':smile:']],
        ]);
        expect(array_column($data->rowsArray(), 'col0'))->toBe([':smile:', '😄']);
    });

    it('keeps all entries when stored ordering metadata is incomplete or malformed', function() {
        $value = TableValue::normalize([
            'columns' => [
                'col0' => ['heading' => 'First', 'type' => 'singleline'],
                'col1' => ['heading' => 'Second', 'type' => 'singleline'],
            ],
            'columnOrder' => ['missing', 'col1', 'col1', ['invalid']],
            'rows' => ['row0' => ['col0' => 'A', 'col1' => 'B']],
            'rowOrder' => 'invalid',
        ]);
        expect(array_keys($value->columnsArray()))->toBe(['col1', 'col0']);
        expect($value->rowsArray())->toBe(['row0' => ['col1' => 'B', 'col0' => 'A']]);
    });

    it('normalizes Unicode line breaks while preserving multiline whitespace', function() {
        $text = " First\r\nSecond\rThird\u{0085}Fourth\u{2028}Fifth\u{2029}Last ";
        $normalized = " First\nSecond\nThird\nFourth\nFifth\nLast ";
        expect(TableValue::normalizeCell('multiline', $text, true))->toBe($normalized);
        expect(TableValue::normalizeCell('singleline', $text, true))->toBe(trim($normalized));
    });

    it('keeps date and time wall values stable across site time zones', function(string $timeZone) {
        $original = Craft::$app->getTimeZone();
        Craft::$app->setTimeZone($timeZone);
        try {
            $value = TableValue::normalize([
                'columns' => [['heading' => 'Date', 'type' => 'date'], ['heading' => 'Time', 'type' => 'time']],
                'rows' => [
                    ['2026-09-16', '19:05'],
                    ['2026-09-16T00:00:00+10:00', '2026-09-16T19:05:00+10:00'],
                    ['2011-12-30', '2026-03-08T02:30:00'],
                ],
            ], true);
            $expected = [
                'row0' => ['col0' => '2026-09-16', 'col1' => '19:05'],
                'row1' => ['col0' => '2026-09-16', 'col1' => '19:05'],
                'row2' => ['col0' => '2011-12-30', 'col1' => '02:30'],
            ];
            expect($value->rowsArray())->toBe($expected);
            expect(TableValue::normalize($value->toStorage())->rowsArray())->toBe($expected);
        } finally {
            Craft::$app->setTimeZone($original);
        }
    })->with(['UTC', 'Australia/Melbourne', 'America/New_York', 'Pacific/Apia']);

    it('saves the option value of objects given to dropdown cells', function(mixed $value, string $expected) {
        $data = TableValue::normalize([
            'columns' => [['heading' => 'Size', 'type' => 'select', 'options' => [['label' => 'Large', 'value' => 'lg']]]],
            'rows' => [[$value]],
        ]);

        expect($data->rows['row0']['col0'])->toBe($expected)
            ->and(TableValue::normalize($data->toStorage())->rows['row0']['col0'])->toBe($expected);
    })->with([
        'a Dropdown field' => [new SingleOptionFieldData('Large', 'lg', true, true), 'lg'],
        'a Dropdown field with nothing selected' => [new SingleOptionFieldData(null, null, true, false), ''],
        'captured Twig text' => [new Markup('lg', 'UTF-8'), 'lg'],
        'another object' => [new MultiOptionsFieldData([]), ''],
    ]);

    it('saves the option value of objects given to number cells', function(?string $value, ?string $expected) {
        $data = TableValue::normalize([
            'columns' => [['heading' => 'Seats', 'type' => 'number']],
            'rows' => [[new SingleOptionFieldData($value, $value, true, true)]],
        ]);

        expect($data->rows['row0']['col0'])->toBe($expected)
            ->and(TableValue::normalize($data->toStorage())->rows['row0']['col0'])->toBe($expected);
    })->with(['a number' => ['5', '5'], 'nothing selected' => [null, null]]);

    it('preserves literal dropdown values that resemble emoji shortcodes', function() {
        $value = TableValue::normalize([
            'columns' => [['heading' => 'Reaction', 'type' => 'select', 'options' => [['label' => 'Smile', 'value' => ':smile:']]]],
            'rows' => [[':smile:']],
        ], true);
        $reloaded = TableValue::normalize($value->toStorage());
        expect($reloaded->rows['row0']['col0'])->toBe(':smile:');
        expect($reloaded->rows['row0']['col0'])->toBe($reloaded->columns['col0']['options'][0]['value']);
    });

    it('preserves cells when normalizing temporary or historical column keys', function() {
        $value = TableValue::normalize([
            'columns' => [
                'col_temp9' => ['heading' => 'Plan', 'type' => 'singleline'],
                'colcol1' => ['heading' => 'Price', 'type' => 'singleline'],
                'col0' => ['heading' => 'Notes', 'type' => 'singleline'],
            ],
            'rows' => ['row_temp9' => ['col_temp9' => 'Basic', 'colcol1' => '$9', 'col0' => 'Keep me']],
        ]);

        expect($value->rowsArray())->toBe([
            'row0' => ['col1' => 'Basic', 'col2' => '$9', 'col0' => 'Keep me'],
        ]);
        expect(TableValue::normalize($value->toStorage())->rowsArray())->toBe($value->rowsArray());
    });

    it('upgrades legacy positional columns/rows and discards bare table HTML', function() {
        $data = TableValue::normalize([
            'columns' => [
                ['heading' => 'Plan', 'type' => 'singleline', 'align' => 'right'],
            ],
            'rows' => [
                ['Basic'],
            ],
            'table' => '<table><tr><td>stale</td></tr></table>',
            'caption' => '  Pricing  ',
        ]);

        expect($data)->not->toBeNull();
        expect($data->columns['col0']['heading'])->toBe('Plan');
        expect($data->rows['row0']['col0'])->toBe('Basic');
        expect($data->caption)->toBe('Pricing');

        $storage = $data->toStorage();
        expect($storage)->not->toHaveKey('table');
        expect($storage['caption'])->toBe('Pricing');
    });

    it('round-trips storage after cell mutation', function() {
        $data = TableValue::normalize([
            'columns' => [['heading' => 'A', 'type' => 'singleline']],
            'rows' => [['One']],
        ]);

        $data->rows['row0']['col0'] = 'Changed';
        $again = TableValue::normalize($data->toStorage());

        expect($again->rowsArray())->toBe(['row0' => ['col0' => 'Changed']]);
    });

    it('keeps Twig positional column access working (COMPAT)', function() {
        $data = TableValue::normalize([
            'columns' => [['heading' => 'Plan', 'type' => 'singleline', 'align' => 'right']],
            'rows' => [['Basic']],
        ]);

        $twig = new Environment(new ArrayLoader([
            'old' => '{% for row in value.rows %}{% for cell in row %}{% set col = value.columns[loop.index0] %}{{ col.align }}:{{ cell }}{% endfor %}{% endfor %}',
        ]), ['strict_variables' => true]);

        expect($twig->render('old', ['value' => $data]))->toBe('right:Basic');
    });

    it('rebuilds HTML after mutation so previews are not stale', function() {
        $data = TableValue::normalize([
            'columns' => [['heading' => 'A', 'type' => 'singleline']],
            'rows' => [['One']],
        ]);

        $first = (string)$data->getTable();
        $data->rows['row0']['col0'] = 'Two';
        $second = (string)$data->getTable();

        expect($first)->not->toBe($second);
        expect($second)->toContain('Two');
    });

    it('HTML-encodes caption content', function() {
        $html = TableValue::renderHtml(
            ['col0' => ['heading' => 'A', 'type' => 'singleline', 'width' => '']],
            ['row0' => ['col0' => 'x']],
            [],
            '<script>alert(1)</script>',
        );

        expect($html)->toContain('<caption>');
        expect($html)->not->toContain('<script>alert(1)</script>');
        expect($html)->toContain('&lt;script&gt;');
    });

    it('encodes headings and every rendered cell while preserving table semantics', function() {
        $html = TableValue::renderHtml(
            [
                'col0' => ['heading' => '<img src=x onerror=alert(1)>', 'type' => 'heading'],
                'col1' => ['heading' => 'Notes', 'type' => 'multiline'],
            ],
            [
                'row0' => [
                    'col0' => '<script>alert(1)</script>',
                    'col1' => "First<br>\nSecond",
                ],
            ],
        );

        expect($html)->not->toContain('<script>')
            ->and($html)->not->toContain('<img')
            ->and($html)->toContain('<th scope="row">&lt;script&gt;alert(1)&lt;/script&gt;</th>')
            ->and($html)->toContain('First&lt;br&gt;<br>')
            ->and($html)->toContain('Second');
    });

    it('preserves new-tab links through storage and rendering while rejecting other targets', function() {
        $data = TableValue::normalize([
            'columns' => [['heading' => 'Links', 'type' => 'richtext']],
            'rows' => [[
                '<p><a href="https://example.com" target="_blank">New tab</a> '
                . '<a href="/same">Same tab</a> <a href="/named" target="unsafe" rel="opener" onclick="alert(1)">Named</a></p>',
            ]],
        ], true);
        $cell = $data->rows['row0']['col0'];
        $roundTrip = TableValue::normalize($data->toStorage());

        expect($cell)->toContain('target="_blank"')
            ->and($cell)->toMatch('/rel="(?:noopener noreferrer|noreferrer noopener)"/')
            ->and($cell)->toContain('<a href="/same">Same tab</a>')
            ->and($cell)->not->toContain('target="unsafe"', 'rel="opener"', 'onclick')
            ->and($roundTrip->rows['row0']['col0'])->toBe($cell)
            ->and((string)$roundTrip->getTable())->toContain($cell);
    });

    it('sanitizes and renders rich-text cells as a limited HTML vocabulary', function() {
        $data = TableValue::normalize([
            'columns' => [['heading' => 'Description', 'type' => 'richtext']],
            'rows' => [[
                '<p><strong>Bold</strong> <em>copy</em> <a href="javascript:alert(1)" onclick="alert(1)">link</a></p>'
                . '<ul><li>Item</li></ul><img src=x onerror=alert(1)><script>alert(1)</script>',
            ]],
        ], true);

        $cell = $data->rows['row0']['col0'];
        $html = (string)$data->getTable();

        expect($cell)->toContain('<strong>Bold</strong>')
            ->and($cell)->toContain('<ul><li>Item</li></ul>')
            ->and($cell)->not->toContain('javascript:')
            ->and($cell)->not->toContain('onclick')
            ->and($cell)->not->toContain('<img')
            ->and($cell)->not->toContain('<script')
            ->and($html)->toContain('<td><p><strong>Bold</strong>')
            ->and($html)->not->toContain('&lt;strong&gt;');

        $roundTrip = TableValue::normalize($data->toStorage());
        expect($roundTrip->rows['row0']['col0'])->toBe($cell)
            ->and(TableValue::searchKeywords($roundTrip->columnsArray(), $roundTrip->rowsArray()))
            ->toContain('Bold copy link')->not->toContain('<strong>');
    });

    it('rejects invalid typed cells', function() {
        expect(TableValue::validateCell('email', 'not-an-email'))->toBeFalse();
        expect(TableValue::validateCell('email', 'user@example.com'))->toBeTrue();
        expect(TableValue::validateCell('url', 'not a url'))->toBeFalse();
        expect(TableValue::validateCell('url', 'https://example.com'))->toBeTrue();
    });

    it('constrains unknown column types via allowlists', function() {
        $columns = [
            'col0' => ['heading' => 'A', 'type' => 'not-a-type', 'align' => 'centre'],
            'col1' => ['heading' => 'B', 'type' => 'number', 'align' => 'right'],
        ];

        $constrained = TableValue::constrainColumnTypes($columns, ['singleline', 'number']);

        expect($constrained['col0']['type'])->toBe('singleline');
        expect($constrained['col1']['type'])->toBe('number');
        expect(TableValue::normalizeType(''))->toBe('singleline');
        expect(TableValue::normalizeAlignment('centre'))->toBe('');
        expect(TableValue::normalizeAlignment('right'))->toBe('right');
    });

    it('grandfathers only matching stable columns outside column type allowlists', function() {
        $columns = [
            'col0' => ['heading' => 'Existing', 'type' => 'heading'],
            'col1' => ['heading' => 'Changed', 'type' => 'select', 'options' => [['label' => 'Pro', 'value' => 'pro']]],
            'col2' => ['heading' => 'New', 'type' => 'heading'],
        ];
        $existing = [
            'col0' => ['heading' => 'Existing', 'type' => 'heading'],
            'col1' => ['heading' => 'Changed', 'type' => 'heading'],
        ];

        $constrained = TableValue::constrainColumnTypes($columns, ['singleline'], $existing);
        $keyed = TableValue::normalize(['columns' => ['col0' => $columns['col0']]], true, ['singleline'], $existing);
        $positional = TableValue::normalize(['columns' => [$columns['col0']]], true, ['singleline'], $existing);

        expect(array_column($constrained, 'type'))->toBe(['heading', 'singleline', 'singleline'])
            ->and($constrained['col1'])->not->toHaveKey('options')
            ->and($keyed->columns['col0']['type'])->toBe('heading')
            ->and($positional->columns['col0']['type'])->toBe('singleline');
    });
});

describe('Table Maker Craft lifecycle', function() {
    it('disables optional column layout controls by default', function() {
        $field = new TableMakerField();

        expect($field->enableWidthColumn)->toBeFalse()
            ->and($field->enableAlignmentColumn)->toBeFalse();
    });

    it('normalizes Edit columns button positions', function() {
        expect(TableMakerField::normalizeEditColumnsPosition('fieldHeader'))->toBe('fieldHeader')
            ->and(TableMakerField::normalizeEditColumnsPosition('tableHeader'))->toBe('tableHeader')
            ->and(TableMakerField::normalizeEditColumnsPosition('unsupported'))->toBe('auto');
    });

    it('normalizes rich text editing modes', function() {
        expect(TableMakerField::normalizeRichTextEditingMode('inline'))->toBe('inline')
            ->and(TableMakerField::normalizeRichTextEditingMode('modal'))->toBe('modal')
            ->and(TableMakerField::normalizeRichTextEditingMode('unsupported'))->toBe('modal');
    });

    it('normalizes rich text element link settings without conflating none with all', function() {
        expect(TableMakerField::normalizeRichTextLinkTypesSetting(null))->toBe('*')
            ->and(TableMakerField::normalizeRichTextLinkTypesSetting(['entry', 'category', 'asset']))->toBe('*')
            ->and(TableMakerField::normalizeRichTextLinkTypesSetting(['entry', 'unsupported']))->toBe(['entry'])
            ->and(TableMakerField::normalizeRichTextLinkTypesSetting([]))->toBe([])
            ->and(TableMakerField::normalizeRichTextLinkTypesSetting(''))->toBe([]);
    });

    it('normalizes the rich text toolbar into known items in toolbar order', function() {
        expect(TableMakerField::normalizeRichTextToolbarSetting(null))->toBe(TableMakerField::RICH_TEXT_TOOLBAR_DEFAULT)
            ->and(TableMakerField::normalizeRichTextToolbarSetting(''))->toBe([])
            ->and(TableMakerField::normalizeRichTextToolbarSetting('code'))->toBe(['code'])
            ->and(TableMakerField::normalizeRichTextToolbarSetting(['numberedList', 'unsupported', 'code', 'bold']))
                ->toBe(['bold', 'code', 'numberedList'])
            ->and(TableMakerField::normalizeRichTextToolbarSetting(123))->toBe(TableMakerField::RICH_TEXT_TOOLBAR_DEFAULT)
            ->and((new TableMakerField())->richTextToolbar)->toBe(TableMakerField::RICH_TEXT_TOOLBAR_DEFAULT);
    });

    it('keeps the HTML produced by every rich text toolbar option', function() {
        $html = '<p><u>Under</u> <s>Struck</s> H<sub>2</sub>O x<sup>2</sup> <code>$value</code></p>';
        $data = TableValue::normalize([
            'columns' => [['heading' => 'Formula', 'type' => 'richtext']],
            'rows' => [[$html . '<pre>block</pre>']],
        ], true);

        expect($data->rows['row0']['col0'])->toBe($html . 'block')
            ->and((string)$data->getTable())->toContain('<td>' . $html);
    });

    it('carries the owning site alongside raw rich text references', function() {
        $field = new TableMakerField(['name' => 'Links', 'handle' => 'links']);
        $owner = new GlobalSet(['siteId' => 42]);
        $value = $field->normalizeValue([
            'columns' => [['heading' => 'Copy', 'type' => 'richtext']],
            'rows' => [['<p><a href="https://example.test#entry:123@42">Entry</a></p>']],
        ], $owner);

        // Stored content keeps the marker; reading a missing element falls back to its saved URL.
        expect($value->siteId)->toBe(42)
            ->and($value->rowsArray()['row0']['col0'])->toContain('#entry:123@42')
            ->and($value->rows['row0']['col0'])->toBe('<p><a href="https://example.test">Entry</a></p>');
    });

    it('requires CKEditor 5 for rich text editing', function() {
        $method = new ReflectionMethod(TableMakerField::class, '_isSupportedCkeditorVersion');

        expect($method->invoke(null, '4.11.1'))->toBeFalse()
            ->and($method->invoke(null, '5.0.0'))->toBeTrue()
            ->and($method->invoke(null, '5.8.0'))->toBeTrue();
    });

    it('passes the Edit columns button position to the field input', function() {
        Tests\Support\CpRequestContext::activate('entries');
        $field = new TableMakerField([
            'name' => 'Positioned table',
            'handle' => 'positionedTable',
            'editColumnsPosition' => 'tableHeader',
        ]);

        $html = $field->getInputHtml(null, null);

        expect($html)->toContain('&quot;editColumnsPosition&quot;:&quot;tableHeader&quot;');
    });

    it('encodes the initial editor value the way the browser does', function() {
        Tests\Support\CpRequestContext::activate('entries');
        $field = new TableMakerField(['name' => 'Separators', 'handle' => 'separators']);
        $text = "Soft\u{2028}break\u{2029}/ é";
        $html = $field->getInputHtml(TableValue::normalize([
            'columns' => [['heading' => $text, 'type' => 'singleline']],
            'rows' => [],
        ]), null);

        // A different spelling of the same value makes Craft save a draft as soon as the entry opens.
        preg_match('/class="table-maker-field"[^>]*value="([^"]*)"/', $html, $matches);
        expect(html_entity_decode($matches[1] ?? ''))->toContain('"heading":"' . $text . '"');
    });

    it('sanitises rich text the same way each time, whatever else is sanitised in between', function() {
        $html = '<h2>Title</h2><p class="lead">Some <b>bold</b> <script>x</script><a href="https://example.test" target="_blank" rel="nofollow">link</a></p>';
        $expected = craft\helpers\HtmlPurifier::process($html, [
            'HTML.Allowed' => 'p,br,strong,b,em,i,u,s,sub,sup,code,a[href|title|target|rel],ul,ol,li',
            'Attr.AllowedFrameTargets' => ['_blank'],
            'Attr.AllowedRel' => ['noopener', 'noreferrer'],
            'HTML.TargetNoopener' => true,
            'HTML.TargetNoreferrer' => true,
        ]);

        expect(TableValue::sanitizeRichText($html))->toBe($expected);
        craft\helpers\HtmlPurifier::process($html, ['HTML.Allowed' => 'h2']);
        expect(TableValue::sanitizeRichText('<ul><li>One</ul>'))->toBe('<ul><li>One</li></ul>')
            ->and(TableValue::sanitizeRichText($html))->toBe($expected);
    });

    it('sends the translations the field input uses to the browser', function() {
        Tests\Support\CpRequestContext::activate('entries');
        $view = Craft::$app->getView();
        $language = Craft::$app->language;
        $translate = static function(yii\i18n\MissingTranslationEvent $event): void {
            $event->translatedMessage = 'de:' . $event->message;
        };
        $source = Craft::$app->getI18n()->getMessageSource('tablemaker');
        $source->on(yii\i18n\MessageSource::EVENT_MISSING_TRANSLATION, $translate);

        try {
            Craft::$app->language = 'de';
            $view->startJsBuffer();
            (new TableMakerField(['name' => 'Translated', 'handle' => 'translated']))->getInputHtml(null, null);
            $js = (string)$view->clearJsBuffer(false);
        } finally {
            $source->off(yii\i18n\MessageSource::EVENT_MISSING_TRANSLATION, $translate);
            Craft::$app->language = $language;
        }

        // Every message the scripts look up has to be in the plugin's own list.
        $scripts = '';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/web/assets/field/src/js', FilesystemIterator::SKIP_DOTS)) as $file) {
            $scripts .= str_ends_with($file->getPathname(), '.test.ts') ? '' : file_get_contents($file->getPathname());
        }
        preg_match_all("/Craft\\.t\\(\\s*'tablemaker',\\s*'([^']+)'/", $scripts, $matches);

        expect($matches[1])->not->toBeEmpty();
        foreach (array_unique($matches[1]) as $message) {
            expect($js)->toContain(craft\helpers\Json::encode($message) . '] = ' . craft\helpers\Json::encode('de:' . $message));
        }
    });

    it('connects the field name, instructions and errors to the table', function() {
        Tests\Support\CpRequestContext::activate('entries');
        $field = new TableMakerField([
            'name' => 'Described table',
            'handle' => 'describedTable',
            'describedBy' => 'describedTable-errors describedTable-instructions',
        ]);

        expect($field->getInputHtml(null, null))
            ->toContain('id="describedTable"')
            ->toContain('role="group"')
            ->toContain('aria-labelledby="describedTable-label"')
            ->toContain('aria-describedby="describedTable-errors describedTable-instructions"');

        $field->describedBy = null;

        expect($field->getInputHtml(null, null))->not->toContain('aria-describedby');
    });

    it('passes the rich text editing mode to the field input', function() {
        Tests\Support\CpRequestContext::activate('entries');
        $field = new TableMakerField([
            'name' => 'Inline rich table',
            'handle' => 'inlineRichTable',
            'richTextEditingMode' => 'inline',
        ]);

        $html = $field->getInputHtml(null, null);

        expect($html)->toContain('&quot;richTextEditingMode&quot;:&quot;inline&quot;');
    });

    it('passes the language of the text to the field input', function(string $language, string $expected) {
        Tests\Support\CpRequestContext::activate('entries');
        $field = new TableMakerField(['name' => 'Site table', 'handle' => 'siteTable']);
        $site = Craft::$app->getSites()->getPrimarySite();
        $original = $site->getLanguage(false);
        $site->setLanguage($language);

        try {
            $html = $field->getInputHtml(null, new craft\elements\Entry(['siteId' => $site->id]));
        } finally {
            $site->setLanguage($original);
        }

        expect($html)->toContain('&quot;content&quot;:&quot;' . $expected . '&quot;');
    })->with([
        'left to right' => ['fr-CA', 'fr-CA'],
        'right to left' => ['he', 'he'],
        // CKEditor doesn't recognise `ar-SA` as right to left.
        'right to left with a region' => ['ar-SA', 'ar'],
        'left to right, but not to CKEditor' => ['ku', 'ku-Latn'],
    ]);

    it('passes the rich text toolbar to the field input', function() {
        Tests\Support\CpRequestContext::activate('entries');
        $field = new TableMakerField([
            'name' => 'Code rich table',
            'handle' => 'codeRichTable',
            'richTextToolbar' => ['code', 'bold'],
        ]);

        $html = $field->getInputHtml(null, null);

        expect($html)->toContain('&quot;richTextToolbar&quot;:[&quot;bold&quot;,&quot;code&quot;]');
    });

    it('preserves the rich text toolbar through the settings form while CKEditor is unavailable', function() {
        Tests\Support\CpRequestContext::activate('settings/fields');
        $field = new TableMakerField([
            'name' => 'Code rich table',
            'handle' => 'codeRichTable',
            'richTextToolbar' => ['code'],
        ]);

        $html = $field->getSettingsHtml();

        expect($html)->toMatch('/<input type="hidden" name="[^"]*richTextToolbar" value="">/')
            ->and($html)->toMatch('/<input type="hidden" name="[^"]*richTextToolbar\[\]" value="code">/')
            ->and($html)->not->toContain('value="bold"');
    });

    it('preserves the rich text link types through the settings form while CKEditor is unavailable', function() {
        Tests\Support\CpRequestContext::activate('settings/fields');
        $field = new TableMakerField([
            'name' => 'Linked rich table',
            'handle' => 'linkedRichTable',
            'richTextLinkTypes' => ['entry'],
        ]);

        $html = $field->getSettingsHtml();

        expect($html)->toMatch('/<input type="hidden" name="[^"]*richTextLinkTypes" value="">/')
            ->and($html)->toMatch('/<input type="hidden" name="[^"]*richTextLinkTypes\[\]" value="entry">/')
            ->and($html)->not->toContain('value="category"');
    });

    it('keeps rich text labelled but unavailable when CKEditor is not enabled', function() {
        $settingOptions = array_column(TableMakerField::allColumnTypeSettingOptions(), null, 'value');

        expect(TableMakerField::allColumnTypeLabels())->toHaveKey('richtext')
            ->and(TableMakerField::allColumnTypeOptions())->not->toHaveKey('richtext')
            ->and($settingOptions['richtext']['disabled'])->toBeTrue()
            ->and(TableMakerField::normalizeAllowedColumnTypesSetting(['richtext']))->toBe(['richtext']);
    });

    it('preserves unavailable optional types through the field settings form', function() {
        Tests\Support\CpRequestContext::activate('settings/fields');
        $field = new TableMakerField([
            'name' => 'Rich table',
            'handle' => 'richTable',
            'allowedColumnTypes' => ['richtext'],
        ]);

        $html = $field->getSettingsHtml();

        expect($html)->toContain('value="richtext"')
            ->and($html)->toContain('disabled')
            ->and($html)->toContain('name="allowedColumnTypes[]"');
    });

    it('saves settings posted from the namespaced field settings form while CKEditor is unavailable', function() {
        Tests\Support\CpRequestContext::activate('settings/fields');
        $field = new TableMakerField([
            'name' => 'Code rich table',
            'handle' => 'codeRichTable',
            'richTextToolbar' => ['code'],
            'allowedColumnTypes' => ['richtext'],
        ]);
        $typeId = Html::id(TableMakerField::class);

        // Render through Craft's own wrapper, which namespaces the settings under `types[...]`.
        $html = Craft::$app->getView()->renderTemplate('settings/fields/_type-settings.twig', [
            'field' => $field,
            'namespace' => 'types[' . $typeId . ']',
        ], View::TEMPLATE_MODE_CP);

        $pairs = [];
        preg_match_all('/<input\b[^>]*>/', $html, $inputs);

        foreach ($inputs[0] as $input) {
            $attributes = Html::parseTagAttributes($input);

            if (($attributes['type'] ?? null) === 'hidden' && isset($attributes['name'])) {
                $pairs[] = rawurlencode($attributes['name']) . '=' . rawurlencode((string)($attributes['value'] ?? ''));
            }
        }

        parse_str(implode('&', $pairs), $post);
        $settings = $post['types'][$typeId];

        $saved = Craft::$app->getFields()->createField([
            'type' => TableMakerField::class,
            'name' => 'Code rich table',
            'handle' => 'codeRichTable',
            'settings' => $settings,
        ]);

        expect(array_keys($post))->toBe(['types'])
            ->and($settings)->not->toHaveKey('types')
            ->and($saved)->toBeInstanceOf(TableMakerField::class)
            ->and($saved->richTextToolbar)->toBe(['code'])
            ->and($saved->allowedColumnTypes)->toBe(['richtext']);
    });

    it('gives number cells the same editor values as the browser', function() {
        $values = [true, false, '1,234.50', '$45', '12', ' 1.5e3 ', '1e999', '', null];
        $number = TableValue::columnType('number');

        expect(array_map($number->getEditorValue(...), $values))
            ->toBe(['1', '', '1,234.50', '$45', '12', ' 1.5e3 ', '1e999', '', '']);
    });

    it('gives a leftover tick the same editor value as the browser', function(string $type, array $expected) {
        expect(array_map(TableValue::columnType($type)->getEditorValue(...), [true, false]))->toBe($expected);
    })->with([
        ['singleline', ['1', '']],
        ['multiline', ['1', '']],
        ['heading', ['1', '']],
        ['email', ['1', '']],
        ['checkbox', [true, false]],
        ['lightswitch', [true, false]],
        ['select', [true, false]],
    ]);

    it('saves ticks and numbers with spaces around them in a Number column', function() {
        $number = TableValue::columnType('number');
        $values = array_map($number->normalizeValue(...), [true, false, "\u{00A0}7\u{2009}", ' 1.5 ', "\u{00A0}", '1,234.50', "1\u{00A0}234"]);

        expect($values)->toBe(['1', null, '7', '1.5', null, '1,234.50', "1\u{00A0}234"]);
    });

    it('keeps submitted column types when the only allowed type is unavailable', function() {
        $field = new TableMakerField(['name' => 'Rich table', 'handle' => 'richTable', 'allowedColumnTypes' => ['richtext']]);
        $payload = [
            'columns' => [
                'col0' => ['heading' => 'Plan', 'type' => 'singleline'],
                'col1' => ['heading' => 'Term', 'type' => 'select', 'options' => [['label' => 'Monthly', 'value' => 'monthly']]],
            ],
            'rows' => ['row0' => ['col0' => 'Up to <10 seats & more', 'col1' => 'monthly']],
        ];

        // CKEditor isn't installed here, so the editor offers every other type.
        expect($field->getAllowedColumnTypeOptions())->toHaveKeys(['singleline', 'select']);

        $value = $field->normalizeValueFromRequest(json_encode($payload, JSON_THROW_ON_ERROR), null);
        expect(array_column($value->columnsArray(), 'type'))->toBe(['singleline', 'select'])
            ->and($value->columnsArray()['col1']['options'])->toHaveCount(1)
            ->and($value->rowsArray()['row0']['col0'])->toBe('Up to <10 seats & more');
    });

    it('reads dates typed in 5.0 the same way whoever saves them', function(string $language, array $typed, array $expected) {
        $cell = fn(string $type, string $text, ?string $locale) => array_filter([$type => $text, 'locale' => $locale, 'timezone' => 'Australia/Sydney']);
        $stored = TableValue::withDateLocales(Json::encode([
            'columns' => [['heading' => 'Date', 'type' => 'date'], ['heading' => 'Time', 'type' => 'time'], ['heading' => 'Text', 'type' => 'singleline']],
            'rows' => array_map(fn(array $row) => [$cell('date', $row[0], $row[2] ?? null), $cell('time', $row[1], $row[2] ?? null), 'Kept'], $typed),
        ]), $language);
        $rows = TableValue::normalize($stored)->rowsArray();

        expect(array_map(array_values(...), array_values($rows)))
            ->toBe(array_map(fn(array $row) => [...$row, 'Kept'], $expected));
    })->with([
        'French site' => ['fr', [['05/09/2026', '19:05']], [['2026-09-05', '19:05']]],
        'US site' => ['en-US', [['9/5/2026', '7:05 PM']], [['2026-09-05', '19:05']]],
        'Danish site' => ['da', [['05.09.2026', '19.05']], [['2026-09-05', '19:05']]],
        'locale on another row' => ['fr', [['9/5/2026', '7:05 PM'], ['9/6/2026', '7:05 PM', 'en-US']], [['2026-09-05', '19:05'], ['2026-09-06', '19:05']]],
        'US dates on a French site' => ['fr', [['9/5/2026', '7:05 PM'], ['9/16/2026', '7:05 PM']], [['2026-09-05', '19:05'], ['2026-09-16', '19:05']]],
        'French dates on a US site' => ['en-US', [['05/09/2026', '19:05'], ['16/09/2026', '19:05']], [['2026-09-05', '19:05'], ['2026-09-16', '19:05']]],
        'German dates on a Swedish site' => ['sv', [['05.09.2026', '19:05']], [['2026-09-05', '19:05']]],
        'a time without AM or PM on a US site' => ['en-US', [['9/5/2026', '7:05 PM'], ['9/6/2026', '9:05']], [['2026-09-05', '19:05'], ['2026-09-06', '09:05']]],
        'Australian times on a Spanish site' => ['es', [['5/9/2026', '7:05 pm']], [['2026-09-05', '19:05']]],
    ]);

    it('reads dates stored by 5.0 in the language of the entry\'s site', function() {
        $locale = Craft::$app->getFormattingLocale();
        Craft::$app->set('formattingLocale', Craft::$app->getI18n()->getLocaleById('fr'));

        try {
            $entry = new Entry(['siteId' => Craft::$app->getSites()->getPrimarySite()->id]);
            $value = (new TableMakerField(['handle' => 'schedule']))->normalizeValue([
                'columns' => [['heading' => 'Date', 'type' => 'date']],
                'rows' => [[['date' => '9/5/2026', 'timezone' => 'America/Los_Angeles']]],
            ], $entry);

            expect($value->rowsArray()['row0']['col0'])->toBe('2026-09-05');
        } finally {
            Craft::$app->set('formattingLocale', $locale);
        }
    });

    it('rejects oversized request shapes before canonical expansion', function() {
        $field = new TableMakerField(['name' => 'Bounded table', 'handle' => 'boundedTable']);
        $column = ['heading' => 'Value', 'type' => 'singleline'];
        $cases = [
            [
                [
                    'columns' => array_fill(0, TableMakerField::MAX_REQUEST_COLUMNS + 1, $column),
                    'rows' => [],
                    '__tableMakerErrors' => [],
                ],
                'Table must have at most 100 columns.',
            ],
            [
                ['columns' => [$column], 'rows' => array_fill(0, TableMakerField::MAX_REQUEST_ROWS + 1, [])],
                'Table must have at most 1000 rows.',
            ],
            [
                ['columns' => array_fill(0, 51, $column), 'rows' => array_fill(0, 981, [])],
                'Table must have at most 50000 cells.',
            ],
            [
                ['columns' => [$column], 'rows' => [[]], 'columnOrder' => array_fill(0, TableMakerField::MAX_REQUEST_COLUMNS + 1, 'col0')],
                'Table must have at most 100 columns.',
            ],
        ];

        foreach ($cases as [$payload, $message]) {
            $value = $field->normalizeValueFromRequest(json_encode($payload, JSON_THROW_ON_ERROR), null);
            expect($value)->toBeInstanceOf(RejectedTableData::class)
                ->and($value->validationErrors())->toContain($message)
                ->and($field->serializeValue($value, null))->toHaveKey('__tableMakerErrors');
        }

        $stored = $field->normalizeValue([
            'columns' => array_fill(0, TableMakerField::MAX_REQUEST_COLUMNS + 1, $column),
            'rows' => [],
        ], null);
        expect($stored->columns)->toHaveCount(TableMakerField::MAX_REQUEST_COLUMNS + 1);
    });

    it('submits required padding through Craft delta updates', function(string $setting) {
        Tests\Support\CpRequestContext::activate('settings/fields');
        $view = Craft::$app->getView();
        $namespace = $view->getNamespace();
        $active = $view->getIsDeltaRegistrationActive();
        $field = new TableMakerField(['name' => 'Required padding', 'handle' => 'padding' . bin2hex(random_bytes(4)), $setting => 2]);
        try {
            $view->setNamespace('fields[nested]');
            $view->setIsDeltaRegistrationActive(true);
            $field->getInputHtml(TableValue::normalize([
                'columns' => [['heading' => 'Value', 'type' => 'singleline']],
                'rows' => [['Stored']],
            ]), null);
            expect($view->getModifiedDeltaNames())->toContain('fields[nested][' . $field->handle . ']');
        } finally {
            $view->setNamespace($namespace);
            $view->setIsDeltaRegistrationActive($active);
        }
    })->with(['minRows', 'minColumns']);

    it('applies dropdown defaults only to rows added for the minimum', function() {
        Tests\Support\CpRequestContext::activate('settings/fields');
        $field = new TableMakerField(['name' => 'Minimum rows', 'handle' => 'minimumRows', 'minRows' => 2]);
        $value = TableValue::normalize([
            'columns' => [
                ['heading' => 'Preferred', 'type' => 'select', 'options' => [
                    ['label' => 'First', 'value' => 'first'], ['label' => 'Preferred', 'value' => 'pro', 'default' => true],
                ]],
                ['heading' => 'First', 'type' => 'select', 'options' => [['label' => 'First', 'value' => 'first']]],
                ['heading' => 'Enabled', 'type' => 'checkbox'],
            ],
            'rows' => [['', '', false]],
        ], true);
        $html = $field->getInputHtml($value, null);
        preg_match('/data-settings="([^"]+)"/', $html, $matches);
        $settings = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        expect($settings['rows']['row0'])->toBe(['col0' => '', 'col1' => '', 'col2' => false]);
        expect($settings['rows']['row1'])->toBe(['col0' => 'pro', 'col1' => 'first', 'col2' => false]);
        expect(count($value->rowsArray()))->toBe(1);
    });

    it('rejects a maximum column count that the editor cannot satisfy', function() {
        $field = new TableMakerField(['name' => 'Bounded table', 'handle' => 'boundedTable', 'maxColumns' => 0]);
        expect($field->validate())->toBeFalse();
        expect($field->getErrors('maxColumns'))->not->toBeEmpty();
        $field->maxColumns = 1;
        $field->maxRows = 0;
        expect($field->validate())->toBeTrue();
    });

    it('constrains column type allowlists without a persisted baseline', function() {
        $field = new TableMakerField(['name' => 'Restricted', 'handle' => 'restricted', 'allowedColumnTypes' => ['checkbox']]);
        $input = [
            'columns' => [
                ['heading' => 'Text', 'type' => 'singleline'],
                ['heading' => 'Choice', 'type' => 'select', 'options' => [['label' => 'Plan', 'value' => 'plan']]],
            ],
            'rows' => [['Keep this text', 'plan']],
        ];
        $stored = $field->normalizeValue($input, null);
        $requested = $field->normalizeValueFromRequest($input, null);
        expect(array_column($stored->columnsArray(), 'type'))->toBe(['singleline', 'select'])
            ->and($stored->columns[1]['options'][0]['value'])->toBe('plan')
            ->and(array_column($requested->columnsArray(), 'type'))->toBe(['checkbox', 'checkbox'])
            ->and($requested->columns[1])->not->toHaveKey('options')
            ->and($requested->rowsArray())->toBe(['row0' => ['col0' => false, 'col1' => false]]);
        expect(array_keys($field->getAllowedColumnTypeOptions()))->toBe(['checkbox']);
    });

    it('renders allowed types for initial and minimum columns', function() {
        Tests\Support\CpRequestContext::activate('settings/fields');
        $field = new TableMakerField([
            'name' => 'Numbers', 'handle' => 'numbers', 'allowedColumnTypes' => ['number'], 'minColumns' => 2,
        ]);
        $html = $field->getInputHtml(null, null);
        preg_match('/data-settings="([^"]+)"/', $html, $matches);
        $settings = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        expect(array_column($settings['columns'], 'type'))->toBe(['number', 'number']);
    });

    it('preserves layout metadata when its editor controls are hidden', function(bool $width, bool $alignment) {
        $field = new TableMakerField([
            'name' => 'Hidden layout', 'handle' => 'hiddenLayout',
            'enableWidthColumn' => $width, 'enableAlignmentColumn' => $alignment,
        ]);
        $value = TableValue::normalize([
            'columns' => [['heading' => 'Plan', 'type' => 'singleline', 'width' => '37%', 'align' => 'right']],
            'rows' => [['Keep text']],
        ]);
        $method = new ReflectionMethod($field, 'serializeEditorValue');
        $payload = $method->invoke($field, $value->columnsArray(), $value->rowsArray(), '');
        $submitted = $field->normalizeValueFromRequest($payload, null);
        expect($submitted->columns[0]['width'])->toBe('37%');
        expect($submitted->columns[0]['align'])->toBe('right');
        expect((string)$submitted->getTable())->toContain('width="37%"')->toContain('text-align: right');
    })->with([[false, false], [true, false], [false, true]]);

    it('keeps a blank alignment when another part of the table is edited', function(bool $alignment) {
        $field = new TableMakerField([
            'name' => 'Blank alignment', 'handle' => 'blankAlignment', 'enableAlignmentColumn' => $alignment,
        ]);
        $value = TableValue::normalize([
            'columns' => [['heading' => 'Plan', 'type' => 'singleline'], ['heading' => 'Price', 'type' => 'singleline', 'align' => 'right']],
            'rows' => [['Before', '10']],
        ]);
        $method = new ReflectionMethod($field, 'serializeEditorValue');
        $payload = $method->invoke($field, $value->columnsArray(), $value->rowsArray(), '');
        $submitted = $field->normalizeValueFromRequest(str_replace('Before', 'After', $payload), null);

        expect($submitted->columns[0]['align'])->toBe('');
        expect($submitted->columns[1]['align'])->toBe('right');
        expect((string)$submitted->getTable())->toContain('<td>After</td>')->toContain('text-align: right;">10</td>');
    })->with([false, true]);

    it('keeps legacy float spelling identical in the editor settings and hidden baseline', function() {
        Tests\Support\CpRequestContext::activate('content/entries');
        $field = new TableMakerField(['name' => 'Numbers', 'handle' => 'numbers']);
        $value = TableValue::normalize([
            'columns' => [['heading' => 'Number', 'type' => 'number']],
            'rows' => [[0.00001], [1.0e20], [1.0e-7], [-0.0], [1.2345678901234567]],
        ]);
        $html = $field->getInputHtml($value, null);
        $document = new DOMDocument();
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $settings = json_decode($xpath->query('//*[@data-settings]')->item(0)->getAttribute('data-settings'), true);
        $baseline = json_decode($xpath->query('//input[contains(@class, "table-maker-field")]')->item(0)->getAttribute('value'), true);
        $expected = ['1.0e-5', '1.0e+20', '1.0e-7', '-0', '1.2345678901234567'];
        expect(array_column($settings['rows'], 'col0'))->toBe($expected);
        expect(array_column($baseline['rows'], 'col0'))->toBe($expected);
        expect($value->rows[0]['col0'])->toBe(0.00001);
    });

    it('keeps empty editor maps stable for browser change tracking', function() {
        $field = new TableMakerField(['name' => 'Empty fixture', 'handle' => 'emptyFixture']);
        $method = new ReflectionMethod($field, 'serializeEditorValue');

        expect($method->invoke($field, [], [], ''))->toBe('{"columns":{},"rows":{}}');
        expect($method->invoke($field, ['col0' => ['heading' => '', 'type' => 'singleline']], [], ''))
            ->toBe('{"columns":{"col0":{"heading":"","type":"singleline","width":"","align":""}},"rows":{}}');
    });

    it('exposes ordered, scalar rows through the actual GraphQL field resolver', function() {
        $field = new TableMakerField([
            'name' => 'GraphQL fixture',
            'handle' => 'tableGql' . bin2hex(random_bytes(4)),
        ]);
        $value = TableValue::normalize([
            'columns' => [
                'col2' => ['heading' => 'Published', 'type' => 'date'],
                'col0' => ['heading' => 'Enabled', 'type' => 'lightswitch'],
                'col1' => ['heading' => 'Notes', 'type' => 'singleline'],
            ],
            'rows' => [
                'row4' => ['col2' => '2026-09-13', 'col0' => true, 'col1' => ['invalid']],
            ],
        ]);
        $gqlType = $field->getContentGqlType();
        $rowsField = $gqlType->getField('rows');
        $resolve = $rowsField->resolveFn;

        expect($resolve)->not->toBeNull()
            ->and($resolve($value))->toBe([['2026-09-13', '1', '']]);
    });

    it('renders the same initial payload as the browser serializer', function() {
        $field = new TableMakerField([
            'name' => 'Table payload fixture',
            'handle' => 'tablePayloadFixture',
        ]);
        $value = TableValue::normalize([
            'columns' => [
                'col0' => [
                    'heading' => 'Plan',
                    'type' => 'singleline',
                    'width' => '',
                    'align' => 'left',
                    'options' => [],
                ],
            ],
            'rows' => ['row0' => ['col0' => 'Basic']],
        ]);

        $method = new ReflectionMethod($field, 'serializeEditorValue');
        $payload = $method->invoke(
            $field,
            $value->columnsArray(),
            $value->rowsArray(),
            $value->caption,
        );
        expect($payload)->toBe('{"columns":{"col0":{"heading":"Plan","type":"singleline","width":"","align":"left"}},"rows":{"row0":{"col0":"Basic"}}}');
    });

    it('renders select defaults in the same shape as the browser serializer', function() {
        $field = new TableMakerField([
            'name' => 'Select payload fixture',
            'handle' => 'selectPayloadFixture',
        ]);
        $value = TableValue::normalize([
            'columns' => [
                'col0' => [
                    'heading' => 'Plan',
                    'type' => 'select',
                    'options' => [
                        ['label' => 'Basic', 'value' => 'basic'],
                        ['label' => 'Pro', 'value' => 'pro', 'default' => true],
                    ],
                ],
            ],
            'rows' => ['row0' => ['col0' => 'basic']],
        ]);

        $method = new ReflectionMethod($field, 'serializeEditorValue');
        $payload = $method->invoke(
            $field,
            $value->columnsArray(),
            $value->rowsArray(),
            $value->caption,
        );

        expect($payload)->toContain('"options":[{"label":"Basic","value":"basic","default":false},{"label":"Pro","value":"pro","default":true}]');
    });

    it('persists canonical data through a real field layout and element reload', function() {
        $suffix = bin2hex(random_bytes(4));
        $field = new TableMakerField([
            'name' => 'Table lifecycle fixture',
            'handle' => 'tableLifecycle' . $suffix,
            'enableCaption' => true,
        ]);
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

        $layout = new FieldLayout([
            'uid' => StringHelper::UUID(),
            'type' => GlobalSet::class,
        ]);
        $layout->setTabs([new FieldLayoutTab([
            'layout' => $layout,
            'name' => 'Content',
            'elements' => [new CustomField($field)],
        ])]);
        expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();
        $set = new GlobalSet([
            'name' => 'Table lifecycle fixture',
            'handle' => 'tableLifecycle' . $suffix,
            'fieldLayoutId' => $layout->id,
        ]);
        $set->setFieldLayout($layout);

        try {
            expect(Craft::$app->getGlobals()->saveSet($set))->toBeTrue();
            $set->setFieldValue($field->handle, [
                'columns' => [['heading' => 'Plan', 'type' => 'singleline']],
                'rows' => [[' Starter ']],
                'caption' => ' Pricing ',
                'table' => '<table><td>stale</td></table>',
            ]);
            expect(Craft::$app->getElements()->saveElement($set))->toBeTrue();

            $reloaded = Craft::$app->getGlobals()->getSetById($set->id);
            expect($reloaded)->not->toBe($set);
            $value = $reloaded->getFieldValue($field->handle);

            expect($value->columnsArray())->toBe([
                'col0' => [
                    'heading' => 'Plan',
                    'type' => 'singleline',
                    'width' => '',
                    'align' => '',
                    'options' => [],
                ],
            ])->and($value->rowsArray())->toBe(['row0' => ['col0' => 'Starter']])
                ->and($value->caption)->toBe('Pricing')
                ->and($value->toStorage())->not->toHaveKey('table');
        } finally {
            if ($set->id) {
                Craft::$app->getGlobals()->deleteSet($set);
            }
            Craft::$app->getFields()->deleteField($field);
        }
    });
});

describe('Composer constraint', function() {
    it('requires Craft 5.6 or newer', function() {
        $composer = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);
        $cms = $composer['require']['craftcms/cms'] ?? '';

        expect($cms)->toMatch('/\^?5\.(6|[7-9]|\d{2,})/');
    });
});
