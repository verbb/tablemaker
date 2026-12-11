<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\events\RegisterComponentTypesEvent;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use Tests\Support\RatingColumnType;
use verbb\tablemaker\TableMaker;
use verbb\tablemaker\base\ColumnType;
use verbb\tablemaker\columntypes\Missing;
use verbb\tablemaker\fields\TableMakerField;
use verbb\tablemaker\helpers\TableValue;
use yii\base\Event;

const TEST_RATING_TYPE = 'tablemaker-test-rating';

beforeEach(function() {
    AdminUser::login();
    $this->registerRating = fn(RegisterComponentTypesEvent $event) => $event->types[] = RatingColumnType::class;
    Event::on(TableMakerField::class, TableMakerField::EVENT_REGISTER_COLUMN_TYPES, $this->registerRating);
    TableMaker::$plugin->getColumnTypes()->reset();

    $suffix = bin2hex(random_bytes(4));
    $this->tableField = new TableMakerField(['name' => 'Rated table', 'handle' => 'ratedTable' . $suffix]);
    expect(Craft::$app->getFields()->saveField($this->tableField))->toBeTrue();
    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([new FieldLayoutTab([
        'layout' => $layout,
        'name' => 'Content',
        'elements' => [new CustomField($this->tableField)],
    ])]);
    $this->entryType = new EntryType(['name' => 'Rated', 'handle' => 'rated' . $suffix, 'hasTitleField' => false, 'titleFormat' => 'Rated']);
    $this->entryType->setFieldLayout($layout);
    expect(Craft::$app->getEntries()->saveEntryType($this->entryType))->toBeTrue();
    $this->section = new Section(['name' => 'Rated', 'handle' => 'rated' . $suffix, 'type' => Section::TYPE_CHANNEL]);
    $this->section->setEntryTypes([$this->entryType]);
    $this->section->setSiteSettings([new Section_SiteSettings([
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'enabledByDefault' => true,
        'hasUrls' => false,
    ])]);
    expect(Craft::$app->getEntries()->saveSection($this->section))->toBeTrue();
    $this->entry = new Entry([
        'sectionId' => $this->section->id,
        'typeId' => $this->entryType->id,
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'slug' => 'rated',
    ]);

    $this->saveRatedEntry = function(array $rating): bool {
        $this->entry->setFieldValueFromRequest($this->tableField->handle, [
            'columns' => [
                'col0' => ['heading' => 'Plan', 'type' => 'singleline'],
                'col1' => ['heading' => 'Rating', 'type' => TEST_RATING_TYPE],
            ],
            'rows' => ['row0' => ['col0' => 'Pro', 'col1' => $rating]],
        ]);

        return Craft::$app->getElements()->saveElement($this->entry);
    };
    $this->savedValue = fn() => Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($this->tableField->handle);
});

afterEach(function() {
    Event::off(TableMakerField::class, TableMakerField::EVENT_REGISTER_COLUMN_TYPES, $this->registerRating);
    TableMaker::$plugin->getColumnTypes()->reset();

    if (isset($this->section)) {
        Craft::$app->getEntries()->deleteSection($this->section);
    }
    if (isset($this->entryType)) {
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
    }
    if (isset($this->tableField)) {
        Craft::$app->getFields()->deleteField($this->tableField);
    }
    Craft::$app->getGql()->flushCaches();
});

it('registers column types alongside the built-in types', function() {
    $settingOptions = array_column(TableMakerField::allColumnTypeSettingOptions(), null, 'value');

    expect(TableMakerField::allColumnTypeLabels())->toHaveKey(TEST_RATING_TYPE)
        ->and(TableMakerField::allColumnTypeLabels()[TEST_RATING_TYPE])->toBe('Rating')
        ->and(TableMakerField::allColumnTypeOptions())->toHaveKey(TEST_RATING_TYPE)
        ->and($settingOptions[TEST_RATING_TYPE]['disabled'])->toBeFalse()
        ->and(TableValue::columnType(TEST_RATING_TYPE))->toBeInstanceOf(RatingColumnType::class)
        ->and(TableValue::columnType('single_line')->getInputType())->toBe('text');
});

it('stores, renders and searches a registered type end to end', function() {
    expect(($this->saveRatedEntry)(['stars' => '4', 'note' => ' Great value ']))->toBeTrue();

    $saved = ($this->savedValue)();
    $rating = ['stars' => 4, 'note' => 'Great value'];

    expect($saved->columns['col1']['type'])->toBe(TEST_RATING_TYPE)
        ->and($saved->rowsArray()['row0']['col1'])->toBe($rating)
        ->and($saved->rows['row0']['col1']['stars'])->toBe(4)
        ->and($saved->toStorage()['rows']['row0']['col1'])->toBe($rating)
        ->and((string)$saved->table)->toContain('<td><span title="Great value">★★★★</span></td>')
        ->and($this->tableField->getSearchKeywords($saved, $this->entry))->toContain('Great value');
});

it('validates registered types when saving', function() {
    $handle = $this->tableField->handle;

    expect(($this->saveRatedEntry)(['stars' => 9]))->toBeFalse()
        ->and($this->entry->getErrors($handle))->toContain('Ratings need between 1 and 5 stars.');
});

it('reads and writes registered types through GraphQL', function() {
    $handle = $this->tableField->handle;
    expect(($this->saveRatedEntry)(['stars' => 2]))->toBeTrue();

    $schema = new GqlSchema([
        'name' => 'Rated', 'uid' => StringHelper::UUID(),
        'scope' => ["sections.{$this->section->uid}:read", "sections.{$this->section->uid}:save", "sites.{$this->entry->getSite()->uid}:read"],
    ]);
    $mutationName = "save_{$this->section->handle}_{$this->entryType->handle}_Entry";
    $query = 'mutation Save($id: ID!, $table: ' . $handle . '_TableMakerInput) {' . $mutationName . '(id: $id, ' . $handle . ': $table) { ' . $handle . ' { rows columns { type } } }}';
    $result = Craft::$app->getGql()->executeQuery($schema, $query, ['id' => (string)$this->entry->id, 'table' => [
        'columns' => [['heading' => 'Plan', 'type' => 'singleline'], ['heading' => 'Rating', 'type' => TEST_RATING_TYPE]],
        'rows' => [['Pro', '{"stars":5,"note":"Top"}']],
    ]], null, true);

    expect($result)->not->toHaveKey('errors')
        ->and($result['data'][$mutationName][$handle]['rows'])->toBe([['Pro', '{"stars":5,"note":"Top"}']])
        ->and(array_column($result['data'][$mutationName][$handle]['columns'], 'type'))->toBe(['singleline', TEST_RATING_TYPE])
        ->and(($this->savedValue)()->rowsArray()['row0']['col1'])->toBe(['stars' => 5, 'note' => 'Top']);
});

it('passes registered types and their structured values to the field input', function() {
    expect(($this->saveRatedEntry)(['stars' => 3, 'note' => 'Fine']))->toBeTrue();
    CpRequestContext::activate('entries');
    RatingColumnType::$inputAssetRegistrations = 0;

    $html = $this->tableField->getInputHtml(($this->savedValue)(), $this->entry);
    $settings = Json::decode(html_entity_decode((string)preg_replace('/.*data-settings="([^"]*)".*/s', '$1', $html)));
    $blob = Json::decode(html_entity_decode((string)preg_replace('/.*name="' . $this->tableField->handle . '" value="([^"]*)".*/s', '$1', $html)));

    expect($settings['columnTypes'][TEST_RATING_TYPE])->toBe([
        'input' => 'custom',
        'hasOptions' => false,
        'isRowHeading' => false,
        'defaultValue' => ['stars' => 0, 'note' => ''],
    ])
        ->and($settings['columnTypes']['select']['hasOptions'])->toBeTrue()
        ->and($settings['rows']['row0']['col1'])->toBe(['stars' => 3, 'note' => 'Fine'])
        ->and($blob['rows']['row0']['col1'])->toBe(['stars' => 3, 'note' => 'Fine'])
        ->and(RatingColumnType::$inputAssetRegistrations)->toBe(1);
});

it('restricts fields to registered types', function() {
    $handle = $this->tableField->handle;
    $field = $this->entry->getFieldLayout()->getFieldByHandle($handle);
    $field->allowedColumnTypes = [TEST_RATING_TYPE];
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue()
        ->and($field->allowedColumnTypes)->toBe([TEST_RATING_TYPE])
        ->and(array_keys($field->getAllowedColumnTypeOptions()))->toBe([TEST_RATING_TYPE]);

    $this->entry->setFieldValueFromRequest($handle, [
        'columns' => ['col0' => ['heading' => 'Plan', 'type' => 'singleline']],
        'rows' => ['row0' => ['col0' => '{"stars":1}']],
    ]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();

    $saved = ($this->savedValue)();
    expect($saved->columns['col0']['type'])->toBe(TEST_RATING_TYPE)
        ->and($saved->rowsArray()['row0']['col0'])->toBe(['stars' => 1, 'note' => '']);
});

it('keeps saved cells and allowlists when a registered type disappears', function() {
    $handle = $this->tableField->handle;
    $field = $this->entry->getFieldLayout()->getFieldByHandle($handle);
    $field->allowedColumnTypes = ['singleline', TEST_RATING_TYPE];
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    expect(($this->saveRatedEntry)(['stars' => 4, 'note' => 'Kept']))->toBeTrue();
    $stored = ($this->savedValue)()->toStorage();

    Event::off(TableMakerField::class, TableMakerField::EVENT_REGISTER_COLUMN_TYPES, $this->registerRating);
    TableMaker::$plugin->getColumnTypes()->reset();
    $field = Craft::$app->getFields()->getFieldById($field->id);

    // Saved values stay as they were, and render as an empty cell. The
    // database may reorder JSON object keys, so compare structures.
    $saved = ($this->savedValue)();
    $gqlRows = TableValue::rowsForGql($saved->columnsArray(), $saved->rowsArray());
    expect(TableValue::columnType(TEST_RATING_TYPE))->toBeInstanceOf(Missing::class)
        ->and($saved->columns['col1']['type'])->toBe(TEST_RATING_TYPE)
        ->and($saved->rowsArray()['row0']['col1'])->toEqual(['stars' => 4, 'note' => 'Kept'])
        ->and($saved->toStorage())->toEqual($stored)
        ->and((string)$saved->table)->toContain('<td>Pro</td><td></td>')
        ->and($gqlRows[0][0])->toBe('Pro')
        ->and(Json::decode($gqlRows[0][1]))->toEqual(['stars' => 4, 'note' => 'Kept']);

    // Submitting the unchanged editor value saves the same cells, and new
    // columns can't fall back to the missing type.
    $entry = Entry::find()->id($this->entry->id)->status(null)->one();
    $entry->setFieldValueFromRequest($handle, Json::encode([
        'columns' => [
            'col0' => ['heading' => 'Plan', 'type' => 'singleline'],
            'col1' => ['heading' => 'Rating', 'type' => TEST_RATING_TYPE],
            'col2' => ['heading' => 'Price', 'type' => 'number'],
        ],
        'rows' => ['row0' => ['col0' => 'Pro', 'col1' => ['stars' => 4, 'note' => 'Kept'], 'col2' => '10']],
    ]));
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    $resaved = ($this->savedValue)();
    expect(array_column($resaved->columnsArray(), 'type'))->toBe(['singleline', TEST_RATING_TYPE, 'singleline'])
        ->and($resaved->rowsArray()['row0']['col1'])->toEqual(['stars' => 4, 'note' => 'Kept']);

    // The field keeps the type in its allowlist, and the editor can't change cells.
    CpRequestContext::activate('entries');
    $html = $field->getInputHtml($saved, $this->entry);
    // Rendered the way Craft's field settings screen does, so names are namespaced once.
    $settingsNamespace = 'types[' . str_replace('\\', '-', TableMakerField::class) . ']';
    $settingsHtml = Craft::$app->getView()->namespaceInputs(fn() => $field->getSettingsHtml(), $settingsNamespace);
    expect(TableMakerField::normalizeAllowedColumnTypesSetting(['singleline', TEST_RATING_TYPE, 'Not a handle']))->toBe(['singleline', TEST_RATING_TYPE])
        ->and(TableMakerField::normalizeAllowedColumnTypesSetting([TEST_RATING_TYPE]))->toBe([TEST_RATING_TYPE])
        ->and($settingsHtml)->toContain('<input type="hidden" name="' . $settingsNamespace . '[allowedColumnTypes][]" value="' . TEST_RATING_TYPE . '">')
        ->and($html)->not->toContain('&quot;' . TEST_RATING_TYPE . '&quot;:{&quot;input&quot;')
        ->and($html)->toMatch('/&quot;col1&quot;:\\{[^}]*&quot;stars&quot;:4/')
        ->and($html)->toMatch('/&quot;col1&quot;:\\{[^}]*&quot;note&quot;:&quot;Kept&quot;/');
});

it('ignores invalid column type registrations', function() {
    $badHandle = new class() extends ColumnType {
        public static function handle(): string
        {
            return 'Bad Handle';
        }
    };
    $duplicate = new class() extends ColumnType {
        public static function handle(): string
        {
            return 'singleline';
        }

        public static function displayName(): string
        {
            return 'Replacement text';
        }
    };
    $register = function(RegisterComponentTypesEvent $event) use ($badHandle, $duplicate) {
        array_push($event->types, $badHandle::class, $duplicate::class, stdClass::class, 'Not\\A\\Class');
    };
    Event::on(TableMakerField::class, TableMakerField::EVENT_REGISTER_COLUMN_TYPES, $register);
    TableMaker::$plugin->getColumnTypes()->reset();

    try {
        $labels = TableMakerField::allColumnTypeLabels();

        expect($labels)->not->toHaveKey('bad handle')
            ->and($labels['singleline'])->toBe('Single-line text')
            ->and($labels)->toHaveKey(TEST_RATING_TYPE)
            ->and(count($labels))->toBe(14);
    } finally {
        Event::off(TableMakerField::class, TableMakerField::EVENT_REGISTER_COLUMN_TYPES, $register);
    }
});
