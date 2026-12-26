<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\events\RegisterComponentTypesEvent;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\services\Elements;
use Tests\Support\AdminUser;
use Tests\Support\CentsColumnType;
use Tests\Support\LinkTestEntry;
use verbb\tablemaker\TableMaker;
use verbb\tablemaker\fields\TableMakerField;
use verbb\tablemaker\models\TableMakerData;
use yii\base\Event;

beforeEach(function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $this->tableField = new TableMakerField([
        'name' => 'Workflow table',
        'handle' => 'workflowTable' . $suffix,
        'enableCaption' => true,
    ]);
    expect(Craft::$app->getFields()->saveField($this->tableField))->toBeTrue();
    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([new FieldLayoutTab([
        'layout' => $layout,
        'name' => 'Content',
        'elements' => [new CustomField($this->tableField)],
    ])]);
    $this->entryType = new EntryType(['name' => 'Workflow', 'handle' => 'workflow' . $suffix, 'hasTitleField' => false, 'titleFormat' => 'Workflow']);
    $this->entryType->setFieldLayout($layout);
    expect(Craft::$app->getEntries()->saveEntryType($this->entryType))->toBeTrue();
    $this->section = new Section(['name' => 'Workflow', 'handle' => 'workflow' . $suffix, 'type' => Section::TYPE_CHANNEL]);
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
        'slug' => 'workflow',
    ]);
    $this->entry->setFieldValue($this->tableField->handle, [
        'columns' => [['heading' => 'Plan', 'type' => 'heading']],
        'rows' => [['Basic']],
        'caption' => 'Pricing',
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

it('does not mark an untouched table as changed when the element is validated', function() {
    $handle = $this->tableField->handle;
    $this->entry->setFieldValue($handle, [
        'columns' => array_map(fn(string $type) => ['heading' => $type, 'type' => $type], ['singleline', 'multiline', 'checkbox', 'date', 'number', 'select', 'richtext']),
        'rows' => [['Basic', "One\nTwo", true, '2026-09-16', '9.50', '', '<p><strong>Bold</strong></p>'], ['', '', false, null, '', '', '']],
    ]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
    $entry = Entry::find()->id($this->entry->id)->status(null)->one();
    $entry->title = 'Changed';

    expect($entry->validate())->toBeTrue()
        ->and($entry->getDirtyFields())->not->toContain($handle);
});

it('still saves a table that PHP changed in place before validating', function(Closure $change, Closure $read) {
    $handle = $this->tableField->handle;
    $load = fn() => Entry::find()->id($this->entry->id)->status(null)->one();
    $entry = $load();
    $change($entry->getFieldValue($handle));
    // Craft works out what to save before it validates, so code like this validates first.
    expect($entry->validate())->toBeTrue()
        ->and(Craft::$app->getElements()->saveElement($entry))->toBeTrue()
        ->and($read($load()->getFieldValue($handle)))->toBe('Changed');

    // Saving the same object again has nothing new to copy to other sites.
    $entry->title = 'Changed';
    expect($entry->validate())->toBeTrue()
        ->and($entry->getDirtyFields())->not->toContain($handle);
})->with([
    'cell' => [function(TableMakerData $table) { $table->rows['row0']['col0'] = 'Changed'; }, fn(TableMakerData $table) => $table->rowsArray()['row0']['col0']],
    'caption' => [function(TableMakerData $table) { $table->caption = 'Changed'; }, fn(TableMakerData $table) => $table->caption],
]);

it('persists every column type and cleared values through Craft', function() {
    $cells = [
        'checkbox' => true, 'color' => '#aabbcc', 'date' => '2026-09-16',
        'select' => 'monthly', 'email' => 'hello@example.test', 'heading' => 'Résumé ✓',
        'lightswitch' => false, 'multiline' => "One\nTwo", 'number' => 0,
        'singleline' => ':literal: 🐨', 'time' => '19:05', 'url' => 'https://example.test/plans',
    ];
    $columns = [];
    foreach (array_keys($cells) as $type) {
        $columns[] = ['heading' => $type, 'type' => $type, 'options' => [['label' => 'Monthly', 'value' => 'monthly']]];
    }
    $handle = $this->tableField->handle;
    $this->entry->setFieldValue($handle, ['columns' => $columns, 'rows' => [array_values($cells)], 'caption' => ' Pricing ']);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
    $saved = Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle);
    expect(array_values($saved->rowsArray()['row0']))->toBe(array_values($cells));
    expect((string)$saved->table)->toContain('<th scope="row">Résumé ✓</th>')->toContain('One<br>');
    expect($this->tableField->getSearchKeywords($saved, $this->entry))->toContain('Résumé ✓')->toContain('Pricing');
    $this->entry->setFieldValue($handle, ['columns' => $columns, 'rows' => [], 'caption' => '']);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
    $cleared = Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle);
    expect($cleared->rowsArray())->toBe([])->and($cleared->caption)->toBe('');
});

it('keeps rich-text settings with every option unchecked after saving', function(string $setting, mixed $default) {
    $fields = Craft::$app->getFields();
    $save = function(array $settings) use ($fields): TableMakerField {
        // Build the field as the settings form does, then read it back from the database.
        $field = $fields->createField([
            'type' => TableMakerField::class,
            'id' => $this->tableField->id,
            'uid' => $this->tableField->uid,
            'name' => $this->tableField->name,
            'handle' => $this->tableField->handle,
            'settings' => $settings,
        ]);
        expect($fields->saveField($field))->toBeTrue();
        $fields->refreshFields();

        return $fields->getFieldById($this->tableField->id);
    };
    $normalize = [TableMakerField::class, 'normalize' . ucfirst($setting) . 'Setting'];

    expect($normalize($save([$setting => ''])->$setting))->toBe([])
        ->and($normalize($save([$setting => []])->$setting))->toBe([])
        ->and($normalize($save([])->$setting))->toBe($default)
        ->and($normalize($save([$setting => null])->$setting))->toBe($default);

    // Modules and migrations can still set the property to null for the default.
    $field = $save([$setting => '']);
    expect($field->$setting)->toBe([]);
    $field->$setting = null;
    expect($normalize($field->$setting))->toBe($default);
})->with([
    'link types' => ['richTextLinkTypes', '*'],
    'toolbar' => ['richTextToolbar', TableMakerField::RICH_TEXT_TOOLBAR_DEFAULT],
]);

it('returns whether each option is a default through GraphQL', function() {
    $handle = $this->tableField->handle;
    $this->entry->setFieldValue($handle, [
        'columns' => [['heading' => 'Plan', 'type' => 'select', 'options' => [
            ['label' => 'Monthly', 'value' => 'monthly', 'default' => true],
            ['label' => 'Yearly', 'value' => 'yearly'],
        ]]],
        'rows' => [['yearly']],
    ]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();

    $schema = new GqlSchema([
        'name' => 'Option defaults',
        'uid' => craft\helpers\StringHelper::UUID(),
        'scope' => ["sections.{$this->section->uid}:read"],
    ]);
    $query = '{ entry(id: ' . $this->entry->id . ') { ... on ' . $this->entryType->handle . '_Entry { ' . $handle . ' { columns { options { value default } } } } } }';
    $result = Craft::$app->getGql()->executeQuery($schema, $query, null, null, true);
    expect($result['errors'] ?? [])->toBe([]);
    expect($result['data']['entry'][$handle]['columns'][0]['options'])->toBe([
        ['value' => 'monthly', 'default' => true],
        ['value' => 'yearly', 'default' => false],
    ]);
});

it('keeps words in separate rich-text blocks apart in search keywords', function(string $html) {
    $handle = $this->tableField->handle;
    $this->entry->setFieldValue($handle, [
        'columns' => [['heading' => 'Copy', 'type' => 'richtext']],
        'rows' => [[$html]],
    ]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
    $saved = Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle);
    $keywords = $this->tableField->getSearchKeywords($saved, $this->entry);
    expect(preg_split('/\s+/', trim($keywords)))->toBe(['Copy', 'Zebra', 'Walrus', 'Otter']);
})->with([
    'paragraphs and list items' => ['<p>Zebra</p><ul><li>Walrus</li><li>Otter</li></ul>'],
    'nested lists' => ['<ul><li>Zebra<ul><li>Walrus</li></ul></li><li>Otter</li></ul>'],
    'text before a paragraph' => ['Zebra<p>Walrus</p><p>Otter</p>'],
    'line breaks' => ['<p>Zebra<br>Walrus<br>Otter</p>'],
    'formatting within a word' => ['<p>Ze<strong>bra</strong></p><p>Walrus</p><p>Otter</p>'],
]);

it('preserves native decimal precision in public output after saving', function(float $number, string $expected) {
    $handle = $this->tableField->handle;
    $this->entry->setFieldValue($handle, [
        'columns' => [['heading' => 'Number', 'type' => 'number']],
        'rows' => [[$number]],
    ]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
    $saved = Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle);
    expect($saved->rows['row0']['col0'])->toBe($number);

    $schema = new GqlSchema([
        'name' => 'Native decimal',
        'uid' => craft\helpers\StringHelper::UUID(),
        'scope' => ["sections.{$this->section->uid}:read"],
    ]);
    $query = '{ entry(id: ' . $this->entry->id . ') { ... on ' . $this->entryType->handle . '_Entry { ' . $handle . ' { rows table } } } }';
    $result = Craft::$app->getGql()->executeQuery($schema, $query, null, null, true);
    expect($result['errors'] ?? [])->toBe([]);
    expect($result['data']['entry'][$handle]['rows'])->toBe([[$expected]]);
    expect($result['data']['entry'][$handle]['table'])->toContain('<td>' . $expected . '</td>');
    expect((string)$saved->table)->toContain('<td>' . $expected . '</td>');
    expect($this->tableField->getSearchKeywords($saved, $this->entry))->toBe('Number ' . $expected);
})->with([
    'large exact fraction' => [12345678901234.5, '12345678901234.5'],
    'fractional digits' => [0.1234567890123456, '0.1234567890123456'],
]);

it('sanitizes rich text after resolving element references', function() {
    $referencedEntry = Entry::find()->id($this->entry->id)->status(null)->one();
    $referencedEntry->title = '<img src="x" onerror="alert(1)">Current title';
    Craft::$app->getElements()->setPlaceholderElement($referencedEntry);

    $value = $this->tableField->normalizeValue([
        'columns' => [['heading' => 'Reference', 'type' => 'richtext']],
        'rows' => [['<p>{entry:' . $referencedEntry->id . ':title}</p>']],
    ], $this->entry);

    $html = (string)$value->getTable();

    expect($value->rows['row0']['col0'])->toContain('{entry:' . $referencedEntry->id . ':title}')
        ->and($html)->toContain('<p>Current title</p>')
        ->and($html)->not->toContain('<img')
        ->and($html)->not->toContain('onerror');
});

it('resolves CraftLink fragments after the linked entry URI changes', function(string $marker, bool $explicitSite, string $suffix) {
    $siteId = $this->entry->siteId;
    $settings = $this->section->getSiteSettings();
    $settings[$siteId]->hasUrls = true;
    $settings[$siteId]->uriFormat = 'news/{slug}';
    $this->section->setSiteSettings($settings);
    expect(Craft::$app->getEntries()->saveSection($this->section))->toBeTrue();
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
    $oldUrl = $this->entry->getUrl();
    $ref = $marker . 'entry:' . $this->entry->id . ($explicitSite ? '@' . $siteId : '');
    $sourceUrl = UrlHelper::urlWithParams($oldUrl, Html::decode($suffix));
    $source = '<p><a href="' . Html::encode($sourceUrl) . $ref . '" target="_blank">Read more</a></p>';
    $value = $this->tableField->normalizeValue([
        'columns' => [['heading' => 'Reference', 'type' => 'richtext']],
        'rows' => [[$source]],
    ], $this->entry);
    $stored = $value->toStorage();

    $this->entry->slug = 'updated-link';
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
    $currentUrl = $this->entry->getUrl();
    $expectedUrl = Html::encode(UrlHelper::urlWithParams($currentUrl, Html::decode($suffix)));
    expect($currentUrl)->not->toBe($oldUrl);

    // An explicit link site must win over the owning cell's site.
    $value->siteId = $explicitSite ? 999999 : $siteId;
    $html = (string)$value->getTable();
    expect($html)->toContain('href="' . $expectedUrl . '"')
        ->and($html)->toContain('target="_blank"')
        ->and($html)->not->toContain($marker . 'entry:', '{entry:')
        ->and($value->toStorage())->toBe($stored);

    // Standalone values without an owner still use Craft's default site.
    $standalone = verbb\tablemaker\helpers\TableValue::normalize($stored);
    expect((string)$standalone->getTable())->toContain('href="' . $expectedUrl . '"');
})->with([
    'explicit site' => ['#', true, ''],
    'owning site and suffix' => ['#', false, '?source=table&amp;page=2#details'],
    'encoded marker' => ['%23', true, '?source=table#details'],
]);

it('resolves Craft reference tags used as link addresses', function() {
    $siteId = $this->entry->siteId;
    $settings = $this->section->getSiteSettings();
    $settings[$siteId]->hasUrls = true;
    $settings[$siteId]->uriFormat = 'news/{slug}';
    $this->section->setSiteSettings($settings);
    expect(Craft::$app->getEntries()->saveSection($this->section))->toBeTrue()
        ->and(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();

    $german = new Entry([
        'sectionId' => $this->section->id, 'typeId' => $this->entryType->id, 'siteId' => $siteId,
        'title' => 'Straße', 'slug' => 'über-straße',
    ]);
    expect(Craft::$app->getElements()->saveElement($german))->toBeTrue();

    $id = $this->entry->id;
    $url = Html::encode($this->entry->getUrl());
    $links = [
        '{entry:' . $id . ':url}' => $url,
        '{entry:' . $id . '@' . $siteId . ':url||https://example.test/x}' => $url,
        '{entry:' . $id . ':url}?a=1#part' => $url . '?a=1#part',
        '{entry:999999999:url||https://example.test/x?a=1&amp;b=2}' => 'https://example.test/x?a=1&amp;b=2',
        '{entry:' . $this->section->handle . '/über-straße:url}' => Html::encode($german->getUrl()),
        'https://example.test/%7Bname%7D' => 'https://example.test/%7Bname%7D',
        'https://example.test/?next={entry:' . $id . ':url}' => 'https://example.test/?next=%7Bentry:' . $id . ':url%7D',
        'https://example.test/?q=%7B' . str_repeat('a', 50000) . '%7D' => 'https://example.test/?q=%7B' . str_repeat('a', 50000) . '%7D',
    ];

    foreach ($links as $href => $expected) {
        $value = $this->tableField->normalizeValue([
            'columns' => [['heading' => 'Reference', 'type' => 'richtext']],
            'rows' => [['<p><a href="' . $href . '">Link</a></p>']],
        ], $this->entry);
        $reloaded = $this->tableField->normalizeValue($value->toStorage(), $this->entry);

        expect((string)$reloaded->getTable())->toContain('href="' . $expected . '"')
            ->and($reloaded->toStorage())->toBe($value->toStorage());
    }
});

it('outputs current CraftLink URLs from rows in Twig and GraphQL', function() {
    $handle = $this->tableField->handle;
    $siteId = $this->entry->siteId;
    $settings = $this->section->getSiteSettings();
    $settings[$siteId]->hasUrls = true;
    $settings[$siteId]->uriFormat = 'news/{slug}';
    $this->section->setSiteSettings($settings);
    expect(Craft::$app->getEntries()->saveSection($this->section))->toBeTrue();
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
    $marker = '#entry:' . $this->entry->id . '@' . $siteId . ':url';
    $this->entry->setFieldValue($handle, [
        'columns' => [
            ['heading' => 'Plan', 'type' => 'singleline'],
            ['heading' => 'Details', 'type' => 'richtext'],
        ],
        'rows' => [['Basic', '<p><a href="' . Html::encode($this->entry->getUrl()) . $marker . '">Read more</a></p>']],
    ]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();

    $this->entry->slug = 'updated-rows-link';
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
    $currentHref = 'href="' . Html::encode($this->entry->getUrl()) . '"';
    $value = Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle);
    $stored = $value->toStorage();

    $twig = Craft::$app->getView()->renderString(
        '{% for row in value.rows %}{% for columnId, column in value.columns %}[{{ row[columnId] | raw }}]{% endfor %}{% for cell in row %}({{ cell | raw }}){% endfor %}{{ row[1] | raw }}{% endfor %}',
        ['value' => $value],
    );
    expect(substr_count($twig, $currentHref))->toBe(3)
        ->and($twig)->toContain('[Basic]', '(Basic)')
        ->and($twig)->not->toContain('#entry:')
        ->and($value->toStorage())->toBe($stored)
        ->and($value->rowsArray()['row0']['col1'])->toContain($marker);

    // JSON routes and scripts are given the same output, for one row, every row or the whole value.
    foreach (['value.rows[0]', 'value.rows', 'value'] as $expression) {
        $json = Craft::$app->getView()->renderString('{{ ' . $expression . ' | json_encode | raw }}', ['value' => $value]);
        expect($json)->toContain(trim((string)json_encode($currentHref), '"'))
            ->not->toContain('#entry:');
    }

    $schema = new GqlSchema([
        'name' => 'Rows links', 'uid' => craft\helpers\StringHelper::UUID(),
        'scope' => ["sections.{$this->section->uid}:read", "sites.{$this->entry->getSite()->uid}:read"],
    ]);
    $read = '{ entry(id: ' . $this->entry->id . ') { ... on ' . $this->entryType->handle . '_Entry { ' . $handle . ' { rows } } } }';
    $result = Craft::$app->getGql()->executeQuery($schema, $read, null, null, true);
    expect($result)->not->toHaveKey('errors');
    expect($result['data']['entry'][$handle]['rows'][0][0])->toBe('Basic')
        ->and($result['data']['entry'][$handle]['rows'][0][1])->toContain($currentHref)
        ->not->toContain('#entry:');
});

it('keeps the saved query of a CraftLink as it was written', function(string $query, string $expected) {
    $siteId = $this->entry->siteId;
    $settings = $this->section->getSiteSettings();
    $settings[$siteId]->hasUrls = true;
    $settings[$siteId]->uriFormat = 'news/{slug}';
    $this->section->setSiteSettings($settings);
    expect(Craft::$app->getEntries()->saveSection($this->section))->toBeTrue()
        ->and(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();

    $value = $this->tableField->normalizeValue([
        'columns' => [['heading' => 'Reference', 'type' => 'richtext']],
        'rows' => [['<p><a href="https://example.test/old' . Html::encode($query) . '#entry:' . $this->entry->id . '@' . $siteId . '">Link</a></p>']],
    ], $this->entry);
    $href = 'href="' . Html::encode($this->entry->getUrl() . (str_contains($this->entry->getUrl(), '?') ? '&' : '?') . $expected) . '"';

    expect((string)$value->getTable())->toContain($href)
        ->and($value->rows['row0']['col0'])->toContain($href);
})->with([
    'dotted name' => ['?filter.size=L', 'filter.size=L'],
    'repeated name' => ['?tag=a&tag=b', 'tag=a&tag=b'],
    'encoded space' => ['?sort%20by=x', 'sort%20by=x'],
    'fragment' => ['?a.b=1#part', 'a.b=1#part'],
]);

it('lets an element own the parameters in its current URL', function(string $url, string $query, string $expected) {
    $method = new ReflectionMethod(verbb\tablemaker\helpers\TableValue::class, '_withSavedQuery');
    expect($method->invoke(null, $url, $query))->toBe($expected);
})->with([
    'route parameter' => ['https://example.test/index.php?p=news/new', 'p=news/old&a.b=1', 'https://example.test/index.php?p=news/new&a.b=1'],
    'array parameter' => ['https://example.test/?x[]=1', 'x[]=2&x[1]=3&y=4', 'https://example.test/?x[]=1&y=4'],
    'fragment' => ['https://example.test/a#top', 'b=1', 'https://example.test/a?b=1#top'],
    'nothing to add' => ['https://example.test/a', '', 'https://example.test/a'],
]);

it('keeps ordinary links and falls back to saved URLs for missing CraftLink elements', function() {
    $source = '<p><a href="https://example.test/page#details">Anchor</a> '
        . '<a href="https://example.test/old?source=table#details#entry:999999999@1">Missing entry</a> '
        . '<a href="https://example.test/category#category:999999999">Missing category</a> '
        . '<a href="https://example.test/file.pdf%23asset:999999999">Missing asset</a></p>'
        . '<p><code>href="https://example.test/sample#entry:123"</code></p>';
    $value = $this->tableField->normalizeValue([
        'columns' => [['heading' => 'Reference', 'type' => 'richtext']],
        'rows' => [[$source]],
    ], $this->entry);

    expect((string)$value->getTable())->toContain(
        'href="https://example.test/page#details"',
        'href="https://example.test/old?source=table#details"',
        'href="https://example.test/category"',
        'href="https://example.test/file.pdf"',
        '<code>href="https://example.test/sample#entry:123"</code>',
    )->not->toContain('#entry:999999999', '#category:', '%23asset:');
});

it('converts custom column values from the request only once', function() {
    $register = fn(RegisterComponentTypesEvent $event) => $event->types[] = CentsColumnType::class;
    Event::on(TableMakerField::class, TableMakerField::EVENT_REGISTER_COLUMN_TYPES, $register);
    TableMaker::$plugin->getColumnTypes()->reset();

    try {
        $handle = $this->tableField->handle;
        $this->entry->setFieldValue($handle, $this->tableField->normalizeValueFromRequest([
            'columns' => [['heading' => 'Price', 'type' => 'tablemaker-test-cents'], ['heading' => 'Note', 'type' => 'singleline']],
            'rows' => [['9.50', ':smile:'], ['', 'No price']],
        ], $this->entry));
        expect($this->entry->getFieldValue($handle)->rows['row0']['col0'])->toBe(950);

        foreach ([1, 2] as $save) {
            expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
            $this->entry = Entry::find()->id($this->entry->id)->status(null)->one();
            $value = $this->entry->getFieldValue($handle);
            expect($value->rows['row0']['col0'])->toBe(950)
                ->and($value->rows['row0']['col1'])->toBe(':smile:')
                ->and($value->rows['row1']['col0'])->toBeNull();
            $this->entry->setFieldValue($handle, $value);
        }

        $rows = $value->rowsArray();
        $rows['row0']['col0'] = '';
        $value['rows'] = $rows;
        $this->entry->setFieldValue($handle, $value);
        $this->entry->setScenario(Entry::SCENARIO_LIVE);
        expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue()
            ->and(Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle)->rows['row0']['col0'])->toBeNull();

        // Text the type can't convert has to reach its validation as it was typed.
        $this->entry->setFieldValue($handle, $this->tableField->normalizeValueFromRequest([
            'columns' => [['heading' => 'Price', 'type' => 'tablemaker-test-cents']],
            'rows' => [['9,50']],
        ], $this->entry));
        expect(Craft::$app->getElements()->saveElement($this->entry))->toBeFalse()
            ->and($this->entry->getErrors($handle))->toBe(['“9,50” isn’t a price.']);
    } finally {
        Event::off(TableMakerField::class, TableMakerField::EVENT_REGISTER_COLUMN_TYPES, $register);
        TableMaker::$plugin->getColumnTypes()->reset();
    }
});

it('offers and resolves links to registered element types', function() {
    $register = fn(RegisterComponentTypesEvent $event) => $event->types[] = LinkTestEntry::class;
    Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, $register);
    Event::on(TableMakerField::class, TableMakerField::EVENT_REGISTER_RICH_TEXT_LINK_TYPES, $register);

    try {
        $siteId = $this->entry->siteId;
        $settings = $this->section->getSiteSettings();
        $settings[$siteId]->hasUrls = true;
        $settings[$siteId]->uriFormat = 'news/{slug}';
        $this->section->setSiteSettings($settings);
        expect(Craft::$app->getEntries()->saveSection($this->section))->toBeTrue();
        expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();

        expect(TableMakerField::allRichTextLinkTypeOptions())->toHaveKey('tablemakerLinkTest')
            ->and(TableMakerField::normalizeRichTextLinkTypesSetting(['tablemakerLinkTest', 'unsupported']))->toBe(['tablemakerLinkTest']);

        $linkOptions = (new ReflectionMethod(TableMakerField::class, '_richTextLinkOptions'))->invoke($this->tableField, $this->entry);
        $option = array_values(array_filter($linkOptions, fn(array $option) => $option['refHandle'] === 'tablemakerLinkTest'))[0] ?? null;
        expect($option)->not->toBeNull()
            ->and($option['elementType'])->toBe(LinkTestEntry::class)
            ->and($option['sources'])->not->toBeEmpty()
            ->and($option['criteria'])->toBe(['uri' => ':notempty:']);

        $value = $this->tableField->normalizeValue([
            'columns' => [['heading' => 'Reference', 'type' => 'richtext']],
            'rows' => [['<p><a href="' . Html::encode($this->entry->getUrl()) . '#tablemakerLinkTest:' . $this->entry->id . '">Read more</a></p>']],
        ], $this->entry);

        $this->entry->slug = 'registered-link';
        expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
        expect((string)$value->getTable())->toContain('href="' . Html::encode($this->entry->getUrl()) . '"')
            ->not->toContain('#tablemakerLinkTest:');
    } finally {
        Event::off(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, $register);
        Event::off(TableMakerField::class, TableMakerField::EVENT_REGISTER_RICH_TEXT_LINK_TYPES, $register);
    }

    expect(TableMakerField::allRichTextLinkTypeOptions())->not->toHaveKey('tablemakerLinkTest');
});

it('rejects invalid numbers without replacing saved table content', function(string $number) {
    $handle = $this->tableField->handle;
    $this->entry->setFieldValueFromRequest($handle, [
        'columns' => [['heading' => 'Number', 'type' => 'number']],
        'rows' => [[$number]],
    ]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeFalse();
    expect($this->entry->getErrors($handle))->not->toBeEmpty();
    expect(Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle)->rows['row0']['col0'])->toBe('Basic');
})->with(['overflow' => ['1e309'], 'text' => ['not a number']]);

it('preserves significant cell whitespace through validated saves', function(string $type, string $cell) {
    $handle = $this->tableField->handle;
    $this->entry->setFieldValueFromRequest($handle, [
        'columns' => [['heading' => 'Value', 'type' => $type, 'options' => [['label' => 'Exact', 'value' => $cell]]]],
        'rows' => [[$cell]],
    ]);
    for ($save = 0; $save < 2; $save++) {
        expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
        $this->entry = Entry::find()->id($this->entry->id)->status(null)->one();
        $saved = $this->entry->getFieldValue($handle);
        expect($saved->rows['row0']['col0'])->toBe($cell);
        if ($type === 'select') {
            expect($saved->columns['col0']['options'][0]['value'])->toBe($cell);
        }
    }
})->with([
    'multiline indentation and blank lines' => ['multiline', "\n  first\nlast  \n"],
    'exact dropdown identifier' => ['select', ' exact '],
]);

it('preserves table structure and captions on the first save without populated cells', function() {
    $entry = new Entry([
        'sectionId' => $this->section->id,
        'typeId' => $this->entryType->id,
        'siteId' => $this->entry->siteId,
        'slug' => 'empty-structure',
    ]);
    $handle = $this->tableField->handle;
    $entry->setFieldValue($handle, [
        'columns' => [['heading' => 'Available', 'type' => 'checkbox']],
        'rows' => [[false]],
        'caption' => 'Availability',
    ]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    $saved = Entry::find()->id($entry->id)->status(null)->one()->getFieldValue($handle);
    expect($saved->columns['col0']['heading'])->toBe('Available');
    expect($saved->rowsArray())->toBe(['row0' => ['col0' => false]]);
    expect($saved->caption)->toBe('Availability');
});

it('keeps the tables of several copies of one entry apart', function() {
    $entry = $this->entry;
    $handle = $this->tableField->handle;
    $elements = Craft::$app->getElements();
    $entry->setFieldValue($handle, [
        'columns' => [['heading' => 'Item', 'type' => 'singleline'], ['heading' => 'Price', 'type' => 'singleline']],
        'rows' => [['Hosting', '$100'], ['Support', '$50']],
    ]);
    expect($elements->saveElement($entry))->toBeTrue();
    $original = $entry->getFieldValue($handle)->rowsArray();

    $first = $elements->duplicateElement($entry);
    $table = $first->getFieldValue($handle);
    $table->rows['row0']['col1'] = '$1';
    $table->rows[] = ['col0' => 'Migration', 'col1' => '$900'];
    $table->columns['col0'] = ['heading' => 'Service', 'type' => 'singleline'];
    $first->setFieldValue($handle, $table);
    expect($elements->saveElement($first))->toBeTrue();

    $second = $elements->duplicateElement($entry);
    $load = fn(Entry $copy) => Entry::find()->id($copy->id)->status(null)->one()->getFieldValue($handle);

    expect($load($first)->rowsArray())->toHaveCount(3)
        ->and($load($first)->rows['row0']['col1'])->toBe('$1')
        ->and($load($first)->columns['col0']['heading'])->toBe('Service')
        ->and($load($second)->rowsArray())->toBe($original)
        ->and($load($second)->columns['col0']['heading'])->toBe('Item')
        ->and($entry->getFieldValue($handle)->rowsArray())->toBe($original);

    // Reading a field gives a copy too, but its rows still belong to the entry.
    $entry->{$handle}->rows['row1']['col1'] = '$60';
    $entry->setDirtyFields([$handle]);
    expect($elements->saveElement($entry))->toBeTrue()
        ->and($load($entry)->rows['row1']['col1'])->toBe('$60');
});

it('keeps drafts and duplicates independent of canonical table data', function() {
    $handle = $this->tableField->handle;
    $draft = Craft::$app->getDrafts()->createDraft($this->entry, AdminUser::findAdmin()->id);
    $value = $draft->getFieldValue($handle);
    $value->rows['row0']['col0'] = 'Draft plan';
    $draft->setFieldValue($handle, $value);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue();
    expect(Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle)->rows['row0']['col0'])->toBe('Basic');
    $published = Craft::$app->getDrafts()->applyDraft($draft);
    expect(Entry::find()->id($published->id)->status(null)->one()->getFieldValue($handle)->rows['row0']['col0'])->toBe('Draft plan');
    $copy = Craft::$app->getElements()->duplicateElement($published);
    $copyValue = $copy->getFieldValue($handle);
    $copyValue->rows['row0']['col0'] = 'Copy plan';
    $copy->setFieldValue($handle, $copyValue);
    expect(Craft::$app->getElements()->saveElement($copy))->toBeTrue();
    expect(Entry::find()->id($published->id)->status(null)->one()->getFieldValue($handle)->rows['row0']['col0'])->toBe('Draft plan');
    expect(Entry::find()->id($copy->id)->status(null)->one()->getFieldValue($handle)->rows['row0']['col0'])->toBe('Copy plan');
});

it('preserves reordered rows and columns through database saves', function() {
    $handle = $this->tableField->handle;
    $value = [
        'columns' => [
            'col2' => ['heading' => 'Third', 'type' => 'singleline'],
            'col0' => ['heading' => 'First', 'type' => 'singleline'],
            'col1' => ['heading' => 'Second', 'type' => 'singleline'],
        ],
        'rows' => [
            'row2' => ['col0' => 'A3', 'col1' => 'B3', 'col2' => 'C3'],
            'row0' => ['col0' => 'A1', 'col1' => 'B1', 'col2' => 'C1'],
            'row1' => ['col0' => 'A2', 'col1' => 'B2', 'col2' => 'C2'],
        ],
    ];
    $this->entry->setFieldValue($handle, $value);
    for ($save = 0; $save < 2; $save++) {
        expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue();
        $this->entry = Entry::find()->id($this->entry->id)->status(null)->one();
        $saved = $this->entry->getFieldValue($handle);
        expect(array_keys($saved->columnsArray()))->toBe(['col2', 'col0', 'col1']);
        expect(array_keys($saved->rowsArray()))->toBe(['row2', 'row0', 'row1']);
        expect(array_map('array_values', array_values($saved->rowsArray())))->toBe([
            ['C3', 'A3', 'B3'], ['C1', 'A1', 'B1'], ['C2', 'A2', 'B2'],
        ]);
    }
});

it('validates row limits and rejects invalid cells without overwriting saved content', function() {
    $handle = $this->tableField->handle;
    $this->entry->setFieldValue($handle, ['columns' => [['heading' => 'Email', 'type' => 'email']], 'rows' => [['invalid']]]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeFalse();
    expect($this->entry->getErrors($handle))->not->toBeEmpty();
    expect(Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle)->rows['row0']['col0'])->toBe('Basic');
    $this->tableField->minRows = 2;
    $this->tableField->maxRows = 3;
    $this->entry->clearErrors();
    $this->entry->setFieldValue($handle, ['columns' => [['heading' => 'Plan', 'type' => 'singleline']], 'rows' => []]);
    $this->tableField->validateTableData($this->entry);
    expect($this->entry->getErrors($handle))->toContain('Table must have at least 2 rows.');
});

it('rejects sparse oversized request tables without overwriting saved content', function() {
    $handle = $this->tableField->handle;
    $columns = array_fill(0, 51, ['heading' => 'Value', 'type' => 'singleline']);
    $rows = array_fill(0, 981, []);
    $this->entry->setFieldValueFromRequest($handle, [
        'columns' => $columns,
        'rows' => $rows,
        '__tableMakerErrors' => [],
    ]);

    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeFalse()
        ->and($this->entry->getErrors($handle))->toContain('Table must have at most 50000 cells.')
        ->and(Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle)->rows['row0']['col0'])->toBe('Basic');
});

it('keeps the saved table when a draft is saved with an oversized one', function() {
    $handle = $this->tableField->handle;
    $draft = Craft::$app->getDrafts()->createDraft($this->entry, AdminUser::login()->id, provisional: true);
    $load = fn() => Entry::find()->id($draft->id)->drafts()->provisionalDrafts()->status(null)->one();
    $oversized = [
        'columns' => [['heading' => 'Plan', 'type' => 'heading']],
        'rows' => array_fill(0, TableMakerField::MAX_REQUEST_ROWS + 1, ['Copied']),
    ];

    // Autosaves skip live validation, so the draft has to keep what it already had.
    $edited = $load();
    $edited->setFieldValueFromRequest($handle, $oversized);
    $edited->setScenario(Entry::SCENARIO_ESSENTIALS);
    expect(Craft::$app->getElements()->saveElement($edited))->toBeTrue();
    expect($load()->getFieldValue($handle)->rowsArray())->toBe(['row0' => ['col0' => 'Basic']])
        ->and($load()->getFieldValue($handle)->caption)->toBe('Pricing');

    // A second oversized autosave still has the table to keep.
    $edited = $load();
    $edited->setFieldValueFromRequest($handle, $oversized);
    $edited->setScenario(Entry::SCENARIO_ESSENTIALS);
    expect(Craft::$app->getElements()->saveElement($edited))->toBeTrue();

    // Craft doesn't post the table again when publishing. The limit is still reported, and the form shows the saved table.
    $edited = $load();
    $edited->setScenario(Entry::SCENARIO_LIVE);
    expect($edited->validate())->toBeFalse()
        ->and($edited->getErrors($handle))->toContain('Table must have at most 1000 rows.')
        ->and($edited->getFieldValue($handle)->rowsArray())->toBe(['row0' => ['col0' => 'Basic']]);

    // A table that fits clears it.
    $edited = $load();
    $edited->setFieldValueFromRequest($handle, ['columns' => $oversized['columns'], 'rows' => [['Copied']]]);
    $edited->setScenario(Entry::SCENARIO_LIVE);
    expect(Craft::$app->getElements()->saveElement($edited))->toBeTrue()
        ->and($load()->getFieldValue($handle)->rowsArray())->toBe(['row0' => ['col0' => 'Copied']]);
});

it('enforces column type allowlists on CP requests while preserving matching stored columns', function() {
    $handle = $this->tableField->handle;
    $field = $this->entry->getFieldLayout()->getFieldByHandle($handle);
    expect($field)->toBeInstanceOf(TableMakerField::class);
    $field->allowedColumnTypes = ['singleline'];
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

    $entry = Entry::find()->id($this->entry->id)->status(null)->one();
    $entry->setFieldValueFromRequest($handle, [
        'columns' => [
            'col0' => ['heading' => 'Plan', 'type' => 'heading'],
            'col1' => ['heading' => 'Tier', 'type' => 'select', 'options' => [['label' => 'Pro', 'value' => 'pro']]],
        ],
        'rows' => ['row0' => ['col0' => 'Basic', 'col1' => 'pro']],
    ]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    $entry = Entry::find()->id($this->entry->id)->status(null)->one();
    $saved = $entry->getFieldValue($handle);
    expect(array_column($saved->columnsArray(), 'type'))->toBe(['heading', 'singleline'])
        ->and($saved->columns['col1']['options'])->toBe([]);

    $entry->setFieldValueFromRequest($handle, [
        'columns' => [
            'col0' => ['heading' => 'Plan', 'type' => 'select', 'options' => [['label' => 'Basic', 'value' => 'Basic']]],
            'col1' => ['heading' => 'Tier', 'type' => 'singleline'],
        ],
        'rows' => ['row0' => ['col0' => 'Basic', 'col1' => 'pro']],
    ]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    $saved = Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle);
    expect(array_column($saved->columnsArray(), 'type'))->toBe(['singleline', 'singleline'])
        ->and($saved->columns['col0']['options'])->toBe([]);
});

it('executes GraphQL mutations and queries with actual schema permissions', function() {
    $handle = $this->tableField->handle;
    $schema = new GqlSchema([
        'name' => 'Workflow', 'uid' => craft\helpers\StringHelper::UUID(),
        'scope' => ["sections.{$this->section->uid}:read", "sections.{$this->section->uid}:save", "sites.{$this->entry->getSite()->uid}:read"],
    ]);
    $mutationName = "save_{$this->section->handle}_{$this->entryType->handle}_Entry";
    $query = 'mutation Save($id: ID!, $table: ' . $handle . '_TableMakerInput) {' . $mutationName . '(id: $id, ' . $handle . ': $table) { id ' . $handle . ' { caption rows columns { type options { label value default } } table } }}';
    $variables = ['id' => (string)$this->entry->id, 'table' => [
        'columns' => [['heading' => 'Plan', 'type' => 'select', 'options' => [['label' => 'Pro', 'value' => 'pro', 'default' => true]]]],
        'rows' => [['pro']], 'caption' => 'API pricing',
    ]];
    $result = Craft::$app->getGql()->executeQuery($schema, $query, $variables, null, true);
    expect($result)->not->toHaveKey('errors');
    expect($result['data'][$mutationName][$handle]['rows'])->toBe([['pro']]);
    expect(Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle)->caption)->toBe('API pricing');
    $read = '{ entry(id: ' . $this->entry->id . ') { ... on ' . $this->entryType->handle . '_Entry { ' . $handle . ' { rows caption table } } } }';
    $result = Craft::$app->getGql()->executeQuery($schema, $read, null, null, true);
    expect($result)->not->toHaveKey('errors');
    expect($result['data']['entry'][$handle]['rows'])->toBe([['pro']]);
    $readOnly = new GqlSchema(['name' => 'Read only', 'uid' => craft\helpers\StringHelper::UUID(), 'scope' => ["sections.{$this->section->uid}:read"]]);
    $denied = Craft::$app->getGql()->executeQuery($readOnly, $query, $variables);
    expect($denied)->toHaveKey('errors');
    expect(Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle)->caption)->toBe('API pricing');

    $oversized = Craft::$app->getGql()->executeQuery($schema, $query, [
        'id' => (string)$this->entry->id,
        'table' => [
            'columns' => array_fill(0, 51, ['heading' => 'Value', 'type' => 'singleline']),
            'rows' => array_fill(0, 981, []),
        ],
    ], null, true);
    expect($oversized)->toHaveKey('errors');
    expect(Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle)->caption)->toBe('API pricing');
});

it('enforces column type allowlists on GraphQL mutations', function() {
    $handle = $this->tableField->handle;
    $field = $this->entry->getFieldLayout()->getFieldByHandle($handle);
    expect($field)->toBeInstanceOf(TableMakerField::class);
    $field->allowedColumnTypes = ['singleline'];
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

    $schema = new GqlSchema([
        'name' => 'Restricted workflow', 'uid' => craft\helpers\StringHelper::UUID(),
        'scope' => ["sections.{$this->section->uid}:read", "sections.{$this->section->uid}:save", "sites.{$this->entry->getSite()->uid}:read"],
    ]);
    $mutationName = "save_{$this->section->handle}_{$this->entryType->handle}_Entry";
    $query = 'mutation Save($id: ID!, $table: ' . $handle . '_TableMakerInput) {' . $mutationName . '(id: $id, ' . $handle . ': $table) { ' . $handle . ' { columns { type options { value } } rows } }}';
    $variables = ['id' => (string)$this->entry->id, 'table' => [
        'columns' => [
            ['heading' => 'Replacement plan', 'type' => 'heading'],
            ['heading' => 'Tier', 'type' => 'heading'],
        ],
        'rows' => [['Basic', 'Pro']],
    ]];

    $result = Craft::$app->getGql()->executeQuery($schema, $query, $variables, null, true);

    expect($result)->not->toHaveKey('errors')
        ->and(array_column($result['data'][$mutationName][$handle]['columns'], 'type'))->toBe(['singleline', 'singleline']);
    $saved = Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle);
    expect(array_column($saved->columnsArray(), 'type'))->toBe(['singleline', 'singleline']);
});

it('keeps GraphQL cells aligned when empty columns are omitted', function() {
    $handle = $this->tableField->handle;
    $schema = new GqlSchema([
        'name' => 'Nullable columns', 'uid' => craft\helpers\StringHelper::UUID(),
        'scope' => ["sections.{$this->section->uid}:read", "sections.{$this->section->uid}:save", "sites.{$this->entry->getSite()->uid}:read"],
    ]);
    $mutation = "save_{$this->section->handle}_{$this->entryType->handle}_Entry";
    $query = 'mutation Save($id: ID!, $table: ' . $handle . '_TableMakerInput) {' . $mutation . '(id: $id, ' . $handle . ': $table) { ' . $handle . ' { rows } }}';
    $result = Craft::$app->getGql()->executeQuery($schema, $query, ['id' => (string)$this->entry->id, 'table' => [
        'columns' => [[], ['heading' => 'Price', 'type' => 'singleline'], [], ['heading' => 'Note', 'type' => 'singleline']],
        'rows' => [['Omitted first', 'Correct price', 'Omitted third', 'Correct note']],
    ]], null, true);
    expect($result)->not->toHaveKey('errors');
    expect($result['data'][$mutation][$handle]['rows'])->toBe([['Correct price', 'Correct note']]);
    $saved = Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle);
    expect(array_values($saved->rowsArray()['row0']))->toBe(['Correct price', 'Correct note']);
});

it('keeps restricted column types copied from another site', function() {
    $sites = Craft::$app->getSites();
    $primary = $sites->getPrimarySite();
    $site = new craft\models\Site([
        'groupId' => $primary->groupId,
        'name' => 'French',
        'handle' => 'french' . bin2hex(random_bytes(4)),
        'language' => 'fr',
        'hasUrls' => false,
    ]);
    expect($sites->saveSite($site))->toBeTrue();

    try {
        $handle = $this->tableField->handle;
        $this->section->setSiteSettings(array_map(fn(int $siteId) => new Section_SiteSettings([
            'siteId' => $siteId,
            'enabledByDefault' => true,
            'hasUrls' => false,
        ]), [$primary->id, $site->id]));
        expect(Craft::$app->getEntries()->saveSection($this->section))->toBeTrue();

        $table = fn(string $siteHandle): Entry => Entry::find()->id($this->entry->id)->site($siteHandle)->status(null)->one();
        // Every entry of the type shares this field.
        $field = $table($primary->handle)->getFieldLayout()->getFieldByHandle($handle);
        $field->translationMethod = TableMakerField::TRANSLATION_METHOD_SITE;
        $field->allowedColumnTypes = ['singleline', 'date'];
        $columns = [
            'col0' => ['heading' => 'Plan', 'type' => 'heading'],
            'col1' => ['heading' => 'Tier', 'type' => 'select', 'options' => [['label' => 'Red', 'value' => 'red']]],
        ];
        $source = $table($primary->handle);
        $source->setFieldValue($handle, ['columns' => $columns, 'rows' => ['row0' => ['col0' => 'Basic', 'col1' => 'red']]]);
        expect(Craft::$app->getElements()->saveElement($source))->toBeTrue();
        $target = $table($site->handle);
        $target->setFieldValue($handle, null);
        expect(Craft::$app->getElements()->saveElement($target))->toBeTrue();

        // Copy the table into the form, then submit it.
        $target = $table($site->handle);
        $field->copyCrossSiteValue($table($primary->handle), $target);
        $copy = $target->getFieldValue($handle);
        $submitted = ['columns' => $copy->columnsArray(), 'rows' => $copy->rowsArray()];
        $submitted['columns']['col2'] = ['heading' => 'New', 'type' => 'number'];
        $target = $table($site->handle);
        $target->setFieldValueFromRequest($handle, craft\helpers\Json::encode($submitted));
        $value = $target->getFieldValue($handle);

        expect(array_column($value->columnsArray(), 'type'))->toBe(['heading', 'select', 'date'])
            ->and($value->columnsArray()['col1']['options'][0]['value'])->toBe('red')
            ->and($value->rowsArray()['row0']['col0'])->toBe('Basic')
            ->and($value->rowsArray()['row0']['col1'])->toBe('red');
    } finally {
        $sites->deleteSite($site);
    }
});

it('keeps the width and alignment columns on fields saved before they were optional', function() {
    $fields = Craft::$app->getFields();
    $columns = ['enableWidthColumn' => true, 'enableAlignmentColumn' => true];
    $layout = fn(TableMakerField $field) => array_intersect_key($field->getSettings(), $columns);

    // Fields saved with the settings keep them, whichever way they're set.
    expect($layout($fields->getFieldById($this->tableField->id)))->toBe(['enableWidthColumn' => false, 'enableAlignmentColumn' => false]);

    $settings = array_diff_key($this->tableField->getSettings(), $columns);
    craft\helpers\Db::update(craft\db\Table::FIELDS, ['settings' => craft\helpers\Json::encode($settings)], ['id' => $this->tableField->id]);
    $fields->refreshFields();

    expect($layout($fields->getFieldById($this->tableField->id)))->toBe($columns)
        ->and($layout(new TableMakerField()))->toBe(['enableWidthColumn' => false, 'enableAlignmentColumn' => false]);
});

it('lets modules define the search keywords', function() {
    $value = verbb\tablemaker\helpers\TableValue::normalize(['columns' => [['heading' => 'Plan', 'type' => 'singleline']], 'rows' => [['Basic']]]);
    expect($this->tableField->getSearchKeywords($value, $this->entry))->toBe('Plan Basic');

    $define = function(craft\events\DefineFieldKeywordsEvent $event) use ($value): void {
        expect($event->value)->toBe($value);
        $event->keywords = 'walrus';
        $event->handled = true;
    };
    Event::on(TableMakerField::class, TableMakerField::EVENT_DEFINE_KEYWORDS, $define);

    try {
        expect($this->tableField->getSearchKeywords($value, $this->entry))->toBe('walrus');
    } finally {
        Event::off(TableMakerField::class, TableMakerField::EVENT_DEFINE_KEYWORDS, $define);
    }
});

it('stores nothing for an empty table, so empty queries match it', function() {
    $handle = $this->tableField->handle;
    $matches = fn(string $param): bool => Entry::find()->id($this->entry->id)->status(null)->$handle($param)->exists();
    $save = function(mixed $value) use ($handle): void {
        $entry = Entry::find()->id($this->entry->id)->status(null)->one();
        $entry->setFieldValue($handle, $value);
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    };

    foreach ([
        ['columns' => [['heading' => 'Plan', 'type' => 'singleline']], 'rows' => []],
        ['columns' => [], 'rows' => [], 'caption' => 'Plans'],
    ] as $value) {
        $save($value);
        expect($matches(':notempty:'))->toBeTrue()->and($matches(':empty:'))->toBeFalse();
    }

    $save(['columns' => [], 'rows' => []]);
    expect($matches(':empty:'))->toBeTrue()->and($matches(':notempty:'))->toBeFalse();

    $value = Entry::find()->id($this->entry->id)->status(null)->one()->getFieldValue($handle);
    expect($value)->toBeInstanceOf(verbb\tablemaker\models\TableMakerData::class)
        ->and(count($value->rows))->toBe(0);
});

it('keeps the saved URL of links whose type is no longer registered', function() {
    $source = '<p><a href="/product#product:12@1:url">One</a> <a href="/product?a=1#specs#product:12@1:url">Two</a> '
        . '<a href="/product#product:12:url">Three</a> <a href="/product#specs#product:12@1">Four</a> '
        . '<a href="/page#part:2">Five</a> <a href="/page#product:12@1:url:more">Six</a> '
        . '<a href="/search?q=%23build:12@3">Seven</a></p>';
    $expected = ['href="/product">One', 'href="/product?a=1#specs">Two', 'href="/product">Three', 'href="/product#specs">Four', 'href="/page#part:2"', 'href="/page#product:12@1:url:more"', 'href="/search?q=%23build:12@3"'];
    $value = $this->tableField->normalizeValue([
        'columns' => [['heading' => 'Reference', 'type' => 'richtext']],
        'rows' => [[$source]],
    ], $this->entry);

    expect((string)$value->getTable())->toContain(...$expected)
        ->and($value->rows['row0']['col0'])->toContain(...$expected)
        ->and($value->rowsArray()['row0']['col0'])->toContain('/product#product:12@1:url');

    // The same goes when no link types are registered at all.
    $clear = fn(RegisterComponentTypesEvent $event) => $event->types = [];
    Event::on(TableMakerField::class, TableMakerField::EVENT_REGISTER_RICH_TEXT_LINK_TYPES, $clear);

    try {
        expect((string)$value->getTable())->toContain(...$expected);
    } finally {
        Event::off(TableMakerField::class, TableMakerField::EVENT_REGISTER_RICH_TEXT_LINK_TYPES, $clear);
    }
});
