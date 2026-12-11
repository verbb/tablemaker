<?php

declare(strict_types=1);

use craft\elements\Entry;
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
use verbb\tablemaker\fields\TableMakerField;

beforeEach(function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $this->tableField = new TableMakerField([
        'name' => 'Colspan table',
        'handle' => 'colspanTable' . $suffix,
        'enableMergedCells' => true,
    ]);
    expect(Craft::$app->getFields()->saveField($this->tableField))->toBeTrue();
    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([new FieldLayoutTab([
        'layout' => $layout,
        'name' => 'Content',
        'elements' => [new CustomField($this->tableField)],
    ])]);
    $this->entryType = new EntryType(['name' => 'Colspans', 'handle' => 'colspans' . $suffix, 'hasTitleField' => false, 'titleFormat' => 'Colspans']);
    $this->entryType->setFieldLayout($layout);
    expect(Craft::$app->getEntries()->saveEntryType($this->entryType))->toBeTrue();
    $this->section = new Section(['name' => 'Colspans', 'handle' => 'colspans' . $suffix, 'type' => Section::TYPE_CHANNEL]);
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
        'slug' => 'colspans',
    ]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
});

afterEach(function() {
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

it('saves spans from the control panel blob and renders them after reload', function() {
    $handle = $this->tableField->handle;
    $field = $this->entry->getFieldLayout()->getFieldByHandle($handle);
    $blob = Json::encode([
        'columns' => [
            'col0' => ['heading' => 'Plan', 'type' => 'heading'],
            'col1' => ['heading' => 'Monthly', 'type' => 'singleline'],
            'col2' => ['heading' => 'Yearly', 'type' => 'singleline'],
        ],
        'rows' => [
            'row0' => ['col0' => 'Basic', 'col1' => '$10', 'col2' => '$100'],
            'row1' => ['col0' => 'Enterprise', 'col1' => 'Contact us', 'col2' => 'stale'],
        ],
        'colspans' => ['row1' => ['col1' => 2]],
    ]);
    $this->entry->setFieldValue($handle, $field->normalizeValueFromRequest($blob, $this->entry));
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();

    $value = Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle);

    expect($value->colspans)->toBe(['row1' => ['col1' => 2]])
        ->and($value->rowsArray()['row1']['col2'])->toBeNull()
        ->and((string)$value->table)->toContain('<tr><th scope="row">Enterprise</th><td colspan="2">Contact us</td></tr>')
        ->and(Craft::$app->getView()->renderString(
            '{% for rowId, row in value.rows %}{% for colId, cell in row %}{{ value.colspan(rowId, colId) }}{% endfor %}{% endfor %}',
            ['value' => $value],
        ))->toBe('111120');
});

it('stores tables without spans in the existing shape', function() {
    $handle = $this->tableField->handle;
    $field = $this->entry->getFieldLayout()->getFieldByHandle($handle);
    $this->entry->setFieldValue($handle, [
        'columns' => [['heading' => 'Plan', 'type' => 'singleline'], ['heading' => 'Price', 'type' => 'singleline']],
        'rows' => [['Basic', '$10']],
    ]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();

    $content = Json::decode((string)(new craft\db\Query())
        ->select('content')
        ->from(craft\db\Table::ELEMENTS_SITES)
        ->where(['elementId' => $this->entry->id, 'siteId' => $this->entry->siteId])
        ->scalar());

    // MySQL's JSON type may reorder object keys, so compare without key order.
    expect($content[$field->layoutElement->uid])->toEqual([
        'columns' => [
            'col0' => ['heading' => 'Plan', 'type' => 'singleline', 'width' => '', 'align' => ''],
            'col1' => ['heading' => 'Price', 'type' => 'singleline', 'width' => '', 'align' => ''],
        ],
        'rows' => ['row0' => ['col0' => '"Basic"', 'col1' => '"$10"']],
        'columnOrder' => ['col0', 'col1'],
        'rowOrder' => ['row0'],
        'cellEncoding' => 'json-v1',
    ]);
});

it('writes and reads spans through GraphQL', function() {
    $handle = $this->tableField->handle;
    $schema = new GqlSchema([
        'name' => 'Colspans', 'uid' => StringHelper::UUID(),
        'scope' => ["sections.{$this->section->uid}:read", "sections.{$this->section->uid}:save", "sites.{$this->entry->getSite()->uid}:read"],
    ]);
    $mutation = "save_{$this->section->handle}_{$this->entryType->handle}_Entry";
    $query = 'mutation Save($id: ID!, $table: ' . $handle . '_TableMakerInput) {' . $mutation . '(id: $id, ' . $handle . ': $table) { ' . $handle . ' { rows colspans table } }}';
    $result = Craft::$app->getGql()->executeQuery($schema, $query, ['id' => (string)$this->entry->id, 'table' => [
        'columns' => [
            ['heading' => 'Plan', 'type' => 'singleline'],
            ['heading' => 'Monthly', 'type' => 'singleline'],
            ['heading' => 'Yearly', 'type' => 'singleline'],
        ],
        'rows' => [['Basic', '$10', '$100'], ['Enterprise', 'Contact us', 'ignored']],
        'colspans' => [[1, 1, 1], [1, 5, 0]],
    ]], null, true);

    expect($result)->not->toHaveKey('errors');
    $saved = $result['data'][$mutation][$handle];
    expect($saved['colspans'])->toBe([[1, 1, 1], [1, 2, 0]])
        ->and($saved['rows'])->toBe([['Basic', '$10', '$100'], ['Enterprise', 'Contact us', null]])
        ->and($saved['table'])->toContain('<td colspan="2">Contact us</td></tr>');

    $read = '{ entry(id: ' . $this->entry->id . ') { ... on ' . $this->entryType->handle . '_Entry { ' . $handle . ' { colspans } } } }';
    $result = Craft::$app->getGql()->executeQuery($schema, $read, null, null, true);
    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['entry'][$handle]['colspans'])->toBe([[1, 1, 1], [1, 2, 0]]);
});
