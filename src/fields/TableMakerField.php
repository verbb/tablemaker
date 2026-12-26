<?php
namespace verbb\tablemaker\fields;

use verbb\tablemaker\TableMaker;
use verbb\tablemaker\columntypes\Missing;
use verbb\tablemaker\helpers\Plugin;
use verbb\tablemaker\helpers\TableValue;
use verbb\tablemaker\models\RejectedTableData;
use verbb\tablemaker\models\TableMakerData;
use verbb\tablemaker\services\ColumnTypes;

use Craft;
use craft\base\CrossSiteCopyableFieldInterface;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\events\RegisterComponentTypesEvent;
use craft\gql\GqlEntityRegistry;
use craft\helpers\Json;
use craft\models\Section;
use craft\services\ElementSources;

use yii\base\Event;
use yii\db\Schema;

use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use Throwable;

class TableMakerField extends Field implements CrossSiteCopyableFieldInterface
{
    public const MAX_REQUEST_COLUMNS = 100;
    public const MAX_REQUEST_ROWS = 1000;
    public const MAX_REQUEST_CELLS = 50000;

    public const EDIT_COLUMNS_POSITION_AUTO = 'auto';
    public const EDIT_COLUMNS_POSITION_FIELD_HEADER = 'fieldHeader';
    public const EDIT_COLUMNS_POSITION_TABLE_HEADER = 'tableHeader';
    public const RICH_TEXT_EDITING_MODE_MODAL = 'modal';
    public const RICH_TEXT_EDITING_MODE_INLINE = 'inline';
    public const RICH_TEXT_TOOLBAR_DEFAULT = ['bold', 'italic', 'link', 'bulletedList', 'numberedList'];

    /**
     * @event RegisterComponentTypesEvent The event that is triggered when registering the element types rich-text cells can link to.
     */
    public const EVENT_REGISTER_RICH_TEXT_LINK_TYPES = 'registerRichTextLinkTypes';

    /**
     * @event RegisterComponentTypesEvent The event that is triggered when registering column types.
     */
    public const EVENT_REGISTER_COLUMN_TYPES = 'registerColumnTypes';

    private const MIN_CKEDITOR_VERSION = '5.0.0';
    private const REJECTED_ERRORS_KEY = '__tableMakerErrors';

    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('tablemaker', 'Table Maker');
    }

    public static function icon(): string
    {
        return '@verbb/tablemaker/icon-mask.svg';
    }

    public static function dbType(): string
    {
        return Schema::TYPE_TEXT;
    }

    public static function phpType(): string
    {
        return TableMakerData::class . '|null';
    }

    /**
     * Canonical storage for the allowed-types setting: `*` or a list of type handles.
     */
    public static function normalizeAllowedColumnTypesSetting(mixed $value): string|array
    {
        // Keep unavailable optional types in saved field config so temporarily
        // disabling their provider does not silently rewrite the allowlist.
        $all = array_keys(self::allColumnTypeLabels());

        if ($value === null || $value === '' || $value === '*' || $value === []) {
            return '*';
        }

        if (is_string($value)) {
            $value = [$value];
        }

        if (!is_array($value)) {
            return '*';
        }

        if (in_array('*', $value, true)) {
            return '*';
        }

        $filtered = array_values(array_intersect($all, $value));

        // Registered types can disappear while their plugin is disabled. Keep
        // their handles too, rather than widening the field to every type.
        $unregistered = array_values(array_unique(array_filter(
            array_diff($value, $all),
            static fn(mixed $handle): bool => is_string($handle) && preg_match(ColumnTypes::HANDLE_PATTERN, $handle) === 1,
        )));

        if (($filtered === [] && $unregistered === []) || count($filtered) === count($all)) {
            return '*';
        }

        return [...$filtered, ...$unregistered];
    }

    /** Available Craft-style type map (handle → label), sorted by label. */
    public static function allColumnTypeOptions(): array
    {
        $columnTypes = TableMaker::$plugin->getColumnTypes()->getAllColumnTypes();

        return array_filter(
            self::allColumnTypeLabels(),
            static fn(string $handle): bool => $columnTypes[$handle]::isSelectable(),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Labels include optional types even when their provider is unavailable.
     * Existing columns can therefore retain a meaningful label and raw fallback.
     */
    public static function allColumnTypeLabels(): array
    {
        $typeOptions = array_map(
            static fn($columnType): string => $columnType::displayName(),
            TableMaker::$plugin->getColumnTypes()->getAllColumnTypes(),
        );
        asort($typeOptions);

        return $typeOptions;
    }

    /**
     * Show optional types in field settings, but prevent selecting them while
     * their provider is unavailable.
     */
    public static function allColumnTypeSettingOptions(): array
    {
        $labels = self::allColumnTypeLabels();
        $available = array_fill_keys(array_keys(self::allColumnTypeOptions()), true);

        return array_map(
            static fn(string $handle, string $label): array => [
                'label' => $label,
                'value' => $handle,
                'disabled' => !isset($available[$handle]),
            ],
            array_keys($labels),
            array_values($labels),
        );
    }

    public static function isCkeditorAvailable(): bool
    {
        if (!class_exists('craft\\ckeditor\\Plugin')) {
            return false;
        }

        $plugins = Craft::$app->getPlugins();

        if (!$plugins->isPluginInstalled('ckeditor') || !$plugins->isPluginEnabled('ckeditor')) {
            return false;
        }

        $ckeditor = $plugins->getPlugin('ckeditor');

        // CKEditor 5.0 introduced the import-map modules used by both editors.
        return $ckeditor !== null && self::_isSupportedCkeditorVersion($ckeditor->getVersion());
    }

    public static function normalizeEditColumnsPosition(mixed $value): string
    {
        return in_array($value, [
            self::EDIT_COLUMNS_POSITION_AUTO,
            self::EDIT_COLUMNS_POSITION_FIELD_HEADER,
            self::EDIT_COLUMNS_POSITION_TABLE_HEADER,
        ], true) ? $value : self::EDIT_COLUMNS_POSITION_AUTO;
    }

    public static function normalizeRichTextEditingMode(mixed $value): string
    {
        return in_array($value, [
            self::RICH_TEXT_EDITING_MODE_MODAL,
            self::RICH_TEXT_EDITING_MODE_INLINE,
        ], true) ? $value : self::RICH_TEXT_EDITING_MODE_MODAL;
    }

    /** Canonical storage for enabled Craft element link types. */
    public static function normalizeRichTextLinkTypesSetting(mixed $value): string|array
    {
        $all = array_keys(self::allRichTextLinkTypeOptions());

        // The setting did not exist before 5.1.x, so missing values inherit the
        // complete set while an explicitly empty checkbox list disables them all.
        if ($value === null || $value === '*') {
            return '*';
        }

        // An unchecked checkbox select posts an empty string.
        if ($value === '') {
            return [];
        }

        if (!is_array($value)) {
            return '*';
        }

        if (in_array('*', $value, true)) {
            return '*';
        }

        $filtered = array_values(array_intersect($all, $value));

        return count($filtered) === count($all) ? '*' : $filtered;
    }

    /**
     * Canonical storage for the rich-text toolbar: known item handles in toolbar order.
     */
    public static function normalizeRichTextToolbarSetting(mixed $value): array
    {
        // Fields saved before this setting existed keep the original toolbar.
        if ($value === null) {
            return self::RICH_TEXT_TOOLBAR_DEFAULT;
        }

        // An unchecked checkbox select posts an empty string.
        if ($value === '') {
            return [];
        }

        if (is_string($value)) {
            $value = [$value];
        }

        if (!is_array($value)) {
            return self::RICH_TEXT_TOOLBAR_DEFAULT;
        }

        return array_values(array_intersect(array_keys(self::allRichTextToolbarOptions()), $value));
    }

    /**
     * Toolbar items Table Maker can offer (handle → label), in toolbar order.
     * Each one must have matching CKEditor plugins in the field input and tags in
     * {@see TableValue}'s rich-text allowlist.
     */
    public static function allRichTextToolbarOptions(): array
    {
        return [
            'bold' => Craft::t('tablemaker', 'Bold'),
            'italic' => Craft::t('tablemaker', 'Italic'),
            'underline' => Craft::t('tablemaker', 'Underline'),
            'strikethrough' => Craft::t('tablemaker', 'Strikethrough'),
            'subscript' => Craft::t('tablemaker', 'Subscript'),
            'superscript' => Craft::t('tablemaker', 'Superscript'),
            'code' => Craft::t('tablemaker', 'Code'),
            'link' => Craft::t('tablemaker', 'Link'),
            'bulletedList' => Craft::t('tablemaker', 'Bulleted list'),
            'numberedList' => Craft::t('tablemaker', 'Numbered list'),
        ];
    }

    /** Craft element types that can be selected from CKEditor's link UI. */
    public static function allRichTextLinkTypeOptions(): array
    {
        $options = [];

        foreach (self::richTextLinkElementTypes() as $refHandle => $elementType) {
            $options[$refHandle] = $elementType::pluralDisplayName();
        }

        return $options;
    }

    /**
     * Element types rich-text cells can link to, keyed by reference handle.
     *
     * @return array<string, class-string<ElementInterface>>
     */
    public static function richTextLinkElementTypes(): array
    {
        $event = new RegisterComponentTypesEvent([
            'types' => [Entry::class, Category::class, Asset::class],
        ]);

        Event::trigger(self::class, self::EVENT_REGISTER_RICH_TEXT_LINK_TYPES, $event);

        $types = [];

        foreach ($event->types as $elementType) {
            if (!is_string($elementType) || !is_subclass_of($elementType, ElementInterface::class)) {
                continue;
            }

            // CraftLink saves `#refHandle:id` fragments that are resolved through
            // Craft reference tags, so types without a usable handle can't link.
            $refHandle = $elementType::refHandle();

            if ($refHandle !== null && preg_match('/^\w+$/', $refHandle)) {
                $types[$refHandle] ??= $elementType;
            }
        }

        return $types;
    }

    // Properties
    // =========================================================================

    public bool $enableWidthColumn = false;
    public bool $enableAlignmentColumn = false;
    public string $editColumnsPosition = self::EDIT_COLUMNS_POSITION_AUTO;
    public string $richTextEditingMode = self::RICH_TEXT_EDITING_MODE_MODAL;
    /** Craft element types offered alongside the standard URL link input. */
    public array|string|null $richTextLinkTypes = '*';
    /** Formatting buttons shown in rich-text cell editors (#84). */
    public array|string|null $richTextToolbar = self::RICH_TEXT_TOOLBAR_DEFAULT;
    public ?string $rowsAddRowLabel = null;

    /**
     * Whether editors can set a per-value table caption (#60).
     */
    public bool $enableCaption = false;

    /** CP label for the caption input when {@see $enableCaption} is on. */
    public ?string $captionLabel = null;

    /** CP instructions for the caption input when {@see $enableCaption} is on. */
    public ?string $captionInstructions = null;

    /** Placeholder for the caption input; empty by default (no placeholder shown). */
    public ?string $captionPlaceholder = null;

    /**
     * Whether editors can merge cells across columns (#63). Turning it off keeps
     * existing spans, and editors can still unmerge them.
     */
    public bool $enableMergedCells = false;

    /** Column type handles editors may use. `*` means all registered types (#53). */
    public mixed $allowedColumnTypes = '*';

    public ?int $minRows = null;
    public ?int $maxRows = null;
    public ?int $minColumns = null;
    public ?int $maxColumns = null;


    // Public Methods
    // =========================================================================

    public function __construct(array $config = [])
    {
        // Dropped when columns moved into a modal; Craft field label/instructions cover the rest.
        unset(
            $config['columnsLabel'],
            $config['columnsInstructions'],
            $config['columnsAddRowLabel'],
            $config['rowsLabel'],
            $config['rowsInstructions'],
        );

        // An empty selection is stored as an empty string.
        foreach (['richTextLinkTypes', 'richTextToolbar'] as $setting) {
            if (($config[$setting] ?? null) === '') {
                $config[$setting] = [];
            }
        }

        // Fields saved before these settings existed always showed both columns.
        if (!empty($config['id'])) {
            $config += ['enableWidthColumn' => true, 'enableAlignmentColumn' => true];
        }

        parent::__construct($config);
    }

    public function getSettings(): array
    {
        $settings = parent::getSettings();

        // Checkbox select with “All” stores `*`; legacy null/empty means the same.
        if ($this->allowedColumnTypes === null || $this->allowedColumnTypes === '' || $this->allowedColumnTypes === []) {
            $settings['allowedColumnTypes'] = '*';
        }

        // Project config drops empty arrays, which would bring the defaults back.
        foreach (['richTextLinkTypes', 'richTextToolbar'] as $setting) {
            if ($settings[$setting] === []) {
                $settings[$setting] = '';
            }
        }

        return $settings;
    }

    public function beforeSave(bool $isNew): bool
    {
        $this->allowedColumnTypes = self::normalizeAllowedColumnTypesSetting($this->allowedColumnTypes);
        $this->editColumnsPosition = self::normalizeEditColumnsPosition($this->editColumnsPosition);
        $this->richTextEditingMode = self::normalizeRichTextEditingMode($this->richTextEditingMode);
        $this->richTextLinkTypes = self::normalizeRichTextLinkTypesSetting($this->richTextLinkTypes);
        $this->richTextToolbar = self::normalizeRichTextToolbarSetting($this->richTextToolbar);

        return parent::beforeSave($isNew);
    }

    public function allowsAllColumnTypes(): bool
    {
        $allowed = $this->allowedColumnTypes;

        return $allowed === null
            || $allowed === ''
            || $allowed === '*'
            || $allowed === []
            || (is_array($allowed) && in_array('*', $allowed, true));
    }

    /** Type options for the CP schema editor after applying {@see $allowedColumnTypes}. */
    public function getAllowedColumnTypeOptions(): array
    {
        $all = self::allColumnTypeOptions();

        if ($this->allowsAllColumnTypes()) {
            return $all;
        }

        $allowed = is_array($this->allowedColumnTypes)
            ? $this->allowedColumnTypes
            : [$this->allowedColumnTypes];

        $allowed = array_values(array_intersect(array_keys($all), $allowed));

        if ($allowed === []) {
            return $all;
        }

        $filtered = [];

        foreach ($allowed as $handle) {
            $filtered[$handle] = $all[$handle];
        }

        return $filtered;
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if (is_array($value) && isset($value[self::REJECTED_ERRORS_KEY]) && is_array($value[self::REJECTED_ERRORS_KEY])) {
            $errors = $value[self::REJECTED_ERRORS_KEY];
            unset($value[self::REJECTED_ERRORS_KEY]);

            return new RejectedTableData($errors, $value === [] ? null : $this->normalizeValue($value, $element));
        }

        // Craft sets a clone of this value on duplicates, drafts and revisions. A clone shares its
        // rows and columns with the original, so give each element a table of its own.
        if ($value instanceof TableMakerData) {
            $value = $value->copy();
        }

        if ($site = $element?->siteId ? Craft::$app->getSites()->getSiteById($element->siteId, true) : null) {
            $value = TableValue::withDateLocales($value, $site->language);
        }

        $data = TableValue::normalize($value, false);

        if ($data) {
            $data->siteId = $element?->siteId;
        }

        return $data;
    }

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        if (is_string($value)) {
            $value = Json::decodeIfJson($value);
        }

        if (is_array($value) && ($errors = $this->_requestSizeErrors($value)) !== []) {
            // Hold on to the saved table, so a draft save can't replace it with nothing.
            return new RejectedTableData($errors, $this->_persistedValue($element));
        }

        $allowedColumnTypes = self::normalizeAllowedColumnTypesSetting($this->allowedColumnTypes);

        // Saved handles of unregistered types can't be chosen, so new columns
        // must not fall back to them. An empty list leaves columns unconstrained,
        // matching the editor, which then offers every available type.
        if (is_array($allowedColumnTypes)) {
            $allowedColumnTypes = array_values(array_intersect($allowedColumnTypes, array_keys(self::allColumnTypeLabels())));

            // The same goes for registered types that can't be chosen right now, such as Rich text without CKEditor.
            if (array_intersect($allowedColumnTypes, array_keys(self::allColumnTypeOptions())) === []) {
                $allowedColumnTypes = [];
            }
        }

        $existingColumns = $this->_persistedValue($element)?->columnsArray() ?? [];

        if (is_array($allowedColumnTypes) && $allowedColumnTypes !== []) {
            $existingColumns = $this->_withCopiedColumns($existingColumns, $value, $allowedColumnTypes, $element);
        }

        $data = TableValue::normalize(
            $value,
            true,
            $allowedColumnTypes === '*' ? null : $allowedColumnTypes,
            $existingColumns,
        );

        if ($data) {
            $data->siteId = $element?->siteId;
        }

        return $data;
    }

    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value instanceof RejectedTableData) {
            // Keep the errors beside the saved table. Craft doesn't submit the table again after an autosave,
            // so without them the draft could be published with the edit missing and nothing to say so.
            $saved = $value->savedData?->isEmpty() === false ? $value->savedData->toStorage() : [];

            return $saved + [self::REJECTED_ERRORS_KEY => $value->validationErrors()];
        }

        $data = TableValue::normalize($value, true);

        // Craft's “:empty:” queries only match a field with nothing stored.
        return $data === null || $data->isEmpty() ? null : $data->toStorage();
    }

    /**
     * Deep-copy via normalize → toStorage so cloned Neo/Matrix blocks get their own
     * column defs (including select `options`) instead of sharing array references.
     * Missing cell keys / empty options must not fatal on the subsequent save (#61).
     */
    public function copyValue(ElementInterface $from, ElementInterface $to): void
    {
        $data = TableValue::normalize($from->getFieldValue($this->handle), false) ?? new TableMakerData();
        $copy = TableValue::normalize($data->toStorage(), false);

        if ($copy) {
            $copy->siteId = $to->siteId;
        }

        $to->setFieldValue($this->handle, $copy);
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        $data = TableValue::normalize($value, false);

        if ($data instanceof RejectedTableData) {
            return false;
        }

        return $data === null || $data->isEmpty();
    }

    public function getElementValidationRules(): array
    {
        return ['validateTableData'];
    }

    public function validateTableData(ElementInterface $element): void
    {
        $value = $element->getFieldValue($this->handle);

        if ($value instanceof RejectedTableData) {
            foreach ($value->validationErrors() as $error) {
                $element->addError($this->handle, $error);
            }

            return;
        }

        $data = TableValue::normalize($value, true) ?? new TableMakerData();

        $columnCount = count($data->columns);
        $rowCount = count($data->rows);

        if ($this->minColumns !== null && $columnCount < $this->minColumns) {
            $element->addError($this->handle, Craft::t('tablemaker', 'Table must have at least {count} columns.', [
                'count' => $this->minColumns,
            ]));
        }

        if ($this->maxColumns !== null && $columnCount > $this->maxColumns) {
            $element->addError($this->handle, Craft::t('tablemaker', 'Table must have at most {count} columns.', [
                'count' => $this->maxColumns,
            ]));
        }

        if ($this->minRows !== null && $rowCount < $this->minRows) {
            $element->addError($this->handle, Craft::t('tablemaker', 'Table must have at least {count} rows.', [
                'count' => $this->minRows,
            ]));
        }

        if ($this->maxRows !== null && $rowCount > $this->maxRows) {
            $element->addError($this->handle, Craft::t('tablemaker', 'Table must have at most {count} rows.', [
                'count' => $this->maxRows,
            ]));
        }

        if ($data->columns->count() === 0 || $data->rows->count() === 0) {
            return;
        }

        $rows = $data->rowsArray();

        foreach ($rows as $rowId => $row) {
            foreach ($data->columnsArray() as $colId => $column) {
                $type = TableValue::normalizeType($column['type'] ?? 'singleline');
                $cell = $row[$colId] ?? '';

                if ($cell === '') {
                    // A blank cell has nothing to convert, and its type may only expect its own values.
                    $cell = TableValue::normalizeCell($type, '', true);
                } elseif (!$data->isNormalizedCell($rowId, $colId, $type, $cell)) {
                    $cell = TableValue::cleanCell($type, $cell);
                }

                $rows[$rowId][$colId] = $cell;

                if (!TableValue::validateCell($type, $cell, $error)) {
                    $element->addError($this->handle, (string)$error);
                }
            }
        }

        // The element usually holds this object already. Setting it again would mark an untouched table as changed,
        // and Craft would copy it over newer tables on the element's other sites. PHP can also change it in place.
        $changed = $data !== $value || $data->isModified();

        // Keep type-specific cleanup without changing multiline whitespace or option IDs.
        $data['rows'] = $rows;
        $data->markNormalized();

        if ($changed) {
            $element->setFieldValue($this->handle, $data);
        }
    }

    public function getSettingsHtml(): ?string
    {
        $allowedColumnTypes = self::normalizeAllowedColumnTypesSetting($this->allowedColumnTypes);
        $unavailableAllowedColumnTypes = is_array($allowedColumnTypes)
            ? array_values(array_diff($allowedColumnTypes, array_keys(self::allColumnTypeOptions())))
            : [];

        return Craft::$app->getView()->renderTemplate('tablemaker/_field/settings', [
            'field' => $this,
            'settings' => $this->getSettings(),
            'allColumnTypeOptions' => self::allColumnTypeSettingOptions(),
            'allRichTextLinkTypeOptions' => self::allRichTextLinkTypeOptions(),
            'allRichTextToolbarOptions' => self::allRichTextToolbarOptions(),
            'richTextLinkTypes' => self::normalizeRichTextLinkTypesSetting($this->richTextLinkTypes),
            'richTextToolbar' => self::normalizeRichTextToolbarSetting($this->richTextToolbar),
            'ckeditorAvailable' => self::isCkeditorAvailable(),
            'unavailableAllowedColumnTypes' => $unavailableAllowedColumnTypes,
        ]);
    }

    public function getContentGqlType(): Type|array
    {
        $typeName = $this->handle . '_TableMakerField';
        $columnTypeName = $typeName . '_column';
        $optionTypeName = $columnTypeName . '_option';

        $optionType = GqlEntityRegistry::getEntity($optionTypeName)
            ?: GqlEntityRegistry::createEntity($optionTypeName, new ObjectType([
                'name' => $optionTypeName,
                'fields' => [
                    'label' => Type::string(),
                    'value' => Type::string(),
                    'default' => [
                        'type' => Type::boolean(),
                        // Stored options only include `default` when it's on.
                        'resolve' => static fn(array $option): bool => !empty($option['default']),
                    ],
                ],
            ]));

        $columnType = GqlEntityRegistry::getEntity($columnTypeName)
            ?: GqlEntityRegistry::createEntity($columnTypeName, new ObjectType([
                'name' => $columnTypeName,
                'fields' => [
                    'type' => Type::string(),
                    'heading' => Type::string(),
                    'width' => Type::string(),
                    'align' => Type::string(),
                    'options' => Type::listOf($optionType),
                ],
            ]));

        return GqlEntityRegistry::getEntity($typeName)
            ?: GqlEntityRegistry::createEntity($typeName, new ObjectType([
                'name' => $typeName,
                'fields' => [
                    'rows' => [
                        'type' => Type::listOf(Type::listOf(Type::string())),
                        'resolve' => static function($source) {
                            $data = TableValue::normalize($source, false);

                            // Read cells through each row so rich-text links output current URLs.
                            $rows = array_map(static fn($row) => iterator_to_array($row), iterator_to_array($data->rows));

                            return TableValue::rowsForGql($data->columnsArray(), $rows);
                        },
                    ],
                    'columns' => [
                        'type' => Type::listOf($columnType),
                        'resolve' => static function($source) {
                            $data = TableValue::normalize($source, false);

                            // Positional list keeps GraphQL list semantics + Twig loop.index0 docs.
                            return array_values($data->columnsArray());
                        },
                    ],
                    'caption' => [
                        'type' => Type::string(),
                        'resolve' => static function($source) {
                            $data = TableValue::normalize($source, false);

                            return $data->caption !== '' ? $data->caption : null;
                        },
                    ],
                    'colspans' => [
                        'type' => Type::listOf(Type::listOf(Type::int())),
                        'description' => 'How many columns each cell spans, aligned with `rows`. Cells covered by an earlier cell in the row are `0`.',
                        'resolve' => static function($source) {
                            $data = TableValue::normalize($source, false);

                            return TableValue::colspansForGql($data->columnsArray(), $data->rowsArray(), $data->colspansArray());
                        },
                    ],
                    'table' => [
                        'type' => Type::string(),
                        'resolve' => static function($source) {
                            $data = TableValue::normalize($source, false);

                            return (string)$data->getTable();
                        },
                    ],
                ],
            ]));
    }

    /**
     * Mutation input mirrors the query shape: columns list + rows as [[String]] + optional caption and colspans.
     * `TableValue::normalize()` already upgrades positional lists to colN/rowN storage (#33).
     */
    public function getContentGqlMutationArgumentType(): Type|array
    {
        $typeName = $this->handle . '_TableMakerInput';
        $columnTypeName = $typeName . '_column';
        $optionTypeName = $columnTypeName . '_option';

        $optionInput = GqlEntityRegistry::getOrCreate($optionTypeName, fn() => new InputObjectType([
            'name' => $optionTypeName,
            'fields' => [
                'label' => Type::string(),
                'value' => Type::string(),
                'default' => Type::boolean(),
            ],
        ]));

        $columnInput = GqlEntityRegistry::getOrCreate($columnTypeName, fn() => new InputObjectType([
            'name' => $columnTypeName,
            'fields' => [
                'type' => Type::string(),
                'heading' => Type::string(),
                'width' => Type::string(),
                'align' => Type::string(),
                'options' => Type::listOf($optionInput),
            ],
        ]));

        return GqlEntityRegistry::getOrCreate($typeName, fn() => new InputObjectType([
            'name' => $typeName,
            'description' => sprintf('Defines the “%s” Table Maker field value.', $this->name),
            'fields' => [
                'columns' => Type::listOf($columnInput),
                // Same [[String]] contract as the query resolver — order matches columns.
                'rows' => Type::listOf(Type::listOf(Type::string())),
                'caption' => Type::string(),
                // Same shape as `rows`. Values below 2 (including covered `0` cells) are ignored.
                'colspans' => Type::listOf(Type::listOf(Type::int())),
            ],
        ]));
    }


    // Protected Methods
    // =========================================================================

    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        $data = TableValue::normalize($value, false);

        if ($data === null) {
            return '';
        }

        return TableValue::searchKeywords($data->columnsArray(), $data->rowsArray(), $data->caption);
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['minRows', 'maxRows', 'minColumns'], 'integer', 'min' => 0];
        $rules[] = [['maxColumns'], 'integer', 'min' => 1];
        $rules[] = [
            ['minRows'],
            'compare',
            'compareAttribute' => 'maxRows',
            'operator' => '<=',
            'type' => 'number',
            'when' => fn() => $this->maxRows !== null,
        ];
        $rules[] = [
            ['maxRows'],
            'compare',
            'compareAttribute' => 'minRows',
            'operator' => '>=',
            'type' => 'number',
            'when' => fn() => $this->minRows !== null,
        ];
        $rules[] = [
            ['minColumns'],
            'compare',
            'compareAttribute' => 'maxColumns',
            'operator' => '<=',
            'type' => 'number',
            'when' => fn() => $this->maxColumns !== null,
        ];
        $rules[] = [
            ['maxColumns'],
            'compare',
            'compareAttribute' => 'minColumns',
            'operator' => '>=',
            'type' => 'number',
            'when' => fn() => $this->minColumns !== null,
        ];

        return $rules;
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        $view = Craft::$app->getView();
        $ckeditorAvailable = self::isCkeditorAvailable();

        // Register Plugin Kit web components + the field app (hidden JSON blob round-trip).
        Plugin::registerFieldAssets();

        if ($ckeditorAvailable) {
            // Optional dependency: use CKEditor's supported CP bundle without making
            // it a Composer requirement for Table Maker installations.
            $view->registerAssetBundle('craft\\ckeditor\\web\\assets\\ckeditor\\CkeditorAsset');
        }

        $data = TableValue::normalize($value, false) ?? new TableMakerData();
        $data->siteId = $element?->siteId;
        $columns = $data->columnsArray();
        $rows = $data->rowsArray();
        $caption = $data->caption;
        $typeOptions = $this->getAllowedColumnTypeOptions();
        $defaultType = isset($typeOptions['singleline']) ? 'singleline' : array_key_first($typeOptions);

        // Required padding changes stored content even when editors only touch
        // another field. Include it in Craft's otherwise unchanged delta group.
        if (($this->minRows ?? 0) > count($rows) || ($this->minColumns ?? 0) > count($columns)) {
            $view->registerDeltaName($this->handle, true);
        }

        if ($columns === []) {
            $columns = [
                'col0' => [
                    'heading' => '',
                    'align' => 'left',
                    'width' => '',
                    'type' => $defaultType,
                ],
            ];
        }

        // Leave rows empty when unset — Craft Table parity (minRows unset/0 ⇒ zero rows).
        // Pad only when minRows is explicitly set above the current count.

        // Pad to minRows so the CP editor matches field settings before the first save.
        if ($this->minRows !== null && $this->minRows > count($rows)) {
            // Match the defaults used by Add a row, without replacing deliberately
            // empty cells in existing rows.
            $defaults = [];

            foreach ($columns as $columnId => $column) {
                $defaults[$columnId] = TableValue::columnType($column['type'] ?? 'singleline')->getDefaultValue($column);
            }

            $nextIndex = 0;

            while (count($rows) < $this->minRows) {
                while (array_key_exists('row' . $nextIndex, $rows)) {
                    $nextIndex++;
                }

                $rows['row' . $nextIndex] = $defaults;
                $nextIndex++;
            }
        }

        if ($this->minColumns !== null && $this->minColumns > count($columns)) {
            $nextIndex = 0;

            while (count($columns) < $this->minColumns) {
                while (array_key_exists('col' . $nextIndex, $columns)) {
                    $nextIndex++;
                }

                $columns['col' . $nextIndex] = [
                    'heading' => '',
                    'align' => 'left',
                    'width' => '',
                    'type' => $defaultType,
                ];
                $nextIndex++;
            }
        }

        // Padding only adds rows and columns at the end, so spans stay valid. Check
        // them against the editor's columns so the snapshot matches the browser.
        $colspans = TableValue::normalizeColspans($data->colspansArray(), $columns, $rows);

        // The initial form snapshot and the mounted editor must start from the
        // same values, or merely opening an element creates a provisional draft.
        $columnTypes = array_map(fn(array $column) => TableValue::columnType($column['type'] ?? 'singleline'), $columns);

        foreach ($rows as $rowId => $row) {
            foreach ($columnTypes as $columnId => $columnType) {
                $rows[$rowId][$columnId] = $columnType->getEditorValue($row[$columnId] ?? null);
            }
        }

        $this->_registerColumnTypeAssets($typeOptions, $columnTypes);

        // Keys are already colN/rowN from TableValue — do not re-prefix (avoids colcol0).
        $componentSettings = [
            'name' => $this->handle,
            'columns' => $columns,
            'rows' => $rows,
            'caption' => $caption,
            'colspans' => $colspans,
            'enableMergedCells' => $this->enableMergedCells,
            'enableCaption' => $this->enableCaption,
            'captionLabel' => $this->captionLabel
                ? Craft::t('tablemaker', $this->captionLabel)
                : Craft::t('tablemaker', 'Caption'),
            'captionInstructions' => $this->captionInstructions
                ? Craft::t('tablemaker', $this->captionInstructions)
                : '',
            'captionPlaceholder' => $this->captionPlaceholder
                ? Craft::t('tablemaker', $this->captionPlaceholder)
                : '',
            'typeOptions' => $typeOptions,
            'typeLabels' => self::allColumnTypeLabels(),
            'columnTypes' => $this->_columnTypeInputSettings(),
            'ckeditorAvailable' => $ckeditorAvailable,
            'richTextEditingMode' => self::normalizeRichTextEditingMode($this->richTextEditingMode),
            'richTextLinkOptions' => $ckeditorAvailable ? $this->_richTextLinkOptions($element) : [],
            'richTextToolbar' => self::normalizeRichTextToolbarSetting($this->richTextToolbar),
            'richTextLanguage' => [
                'ui' => $ckeditorAvailable ? \craft\ckeditor\web\assets\ckeditor\CkeditorAsset::uiLanguage() : null,
                'content' => self::_richTextContentLanguage($element),
            ],
            'elementSiteId' => $element?->siteId,
            'enableWidthColumn' => $this->enableWidthColumn,
            'enableAlignmentColumn' => $this->enableAlignmentColumn,
            'editColumnsPosition' => self::normalizeEditColumnsPosition($this->editColumnsPosition),
            'minRows' => $this->minRows,
            // Stop at the largest table a save accepts, so the editor can't build one that's refused.
            'maxRows' => min($this->maxRows ?? self::MAX_REQUEST_ROWS, self::MAX_REQUEST_ROWS),
            'minColumns' => $this->minColumns,
            'maxColumns' => min($this->maxColumns ?? self::MAX_REQUEST_COLUMNS, self::MAX_REQUEST_COLUMNS),
            'addRowLabel' => $this->rowsAddRowLabel
                ? Craft::t('tablemaker', $this->rowsAddRowLabel)
                : Craft::t('tablemaker', 'Add a row'),
        ];

        $valueBlob = $this->serializeEditorValue($columns, $rows, $caption, $colspans);

        return $view->renderTemplate('tablemaker/_field/input', [
            'id' => $this->getInputId(),
            'labelId' => $this->getLabelId(),
            'describedBy' => $this->describedBy,
            'name' => $this->handle,
            'valueBlob' => $valueBlob,
            'componentSettings' => Json::encode($componentSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }


    // Private Methods
    // =========================================================================

    /**
     * Return the persisted table, whose columns may grandfather existing types.
     * Request-populated and placeholder elements are deliberately not trusted.
     */
    private function _persistedValue(?ElementInterface $element, ?int $siteId = null): ?TableMakerData
    {
        if (!$element?->id || !$element->siteId || !$this->id) {
            return null;
        }

        try {
            $persistedElement = Craft::$app->getElements()->getElementById(
                $element->id,
                $element::class,
                $siteId ?? $element->siteId,
                ['ignorePlaceholders' => true],
            );

            if (!$persistedElement) {
                return null;
            }

            $persistedField = $persistedElement->getFieldLayout()?->getFieldByHandle($this->handle);

            if (!$persistedField || $persistedField->id !== $this->id) {
                return null;
            }

            $value = TableValue::normalize($persistedElement->getFieldValue($this->handle));

            return $value instanceof RejectedTableData ? $value->savedData : $value;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Craft's "Copy value from site" action puts another site's columns in the form.
     * Treat those as existing columns too, so types that are no longer allowed are kept.
     *
     * @param array<string, array<string, mixed>> $existingColumns
     * @param list<string> $allowedTypes
     * @return array<string, array<string, mixed>>
     */
    private function _withCopiedColumns(array $existingColumns, mixed $value, array $allowedTypes, ?ElementInterface $element): array
    {
        $submitted = $value['columns'] ?? null;

        // Columns in a list, as GraphQL sends them, have no IDs to match.
        if (!is_array($submitted) || array_is_list($submitted) || !$element?->id || !$element->siteId || !Craft::$app->getIsMultiSite()) {
            return $existingColumns;
        }

        $isKept = fn(array $column, string $id, array $columns): bool => isset($columns[$id])
            && TableValue::normalizeType($columns[$id]['type'] ?? 'singleline') === $column['type'];
        $unmatched = array_filter(
            TableValue::normalize(['columns' => $submitted], true)?->columnsArray() ?? [],
            fn(array $column, string $id): bool => !in_array($column['type'], $allowedTypes, true) && !$isKept($column, $id, $existingColumns),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($unmatched === []) {
            return $existingColumns;
        }

        foreach (Craft::$app->getSites()->getAllSiteIds() as $siteId) {
            if ($siteId === $element->siteId) {
                continue;
            }

            $siteColumns = $this->_persistedValue($element, $siteId)?->columnsArray() ?? [];

            foreach ($unmatched as $id => $column) {
                if ($isKept($column, $id, $siteColumns)) {
                    $existingColumns[$id] = $siteColumns[$id];
                    unset($unmatched[$id]);
                }
            }

            if ($unmatched === []) {
                break;
            }
        }

        return $existingColumns;
    }

    /**
     * How the control panel edits each registered type. Columns whose type isn't
     * listed are kept read-only by the field input.
     */
    private function _columnTypeInputSettings(): array
    {
        $settings = [];

        foreach (TableMaker::$plugin->getColumnTypes()->getAllColumnTypes() as $handle => $columnType) {
            $defaultValue = $columnType->getDefaultValue();

            try {
                // New cells need the editor's form of the default, as saved cells do.
                $editorDefault = $columnType->getEditorValue($defaultValue);
            } catch (Throwable) {
                // The type can't convert its own default, so send it as it is.
                $editorDefault = $defaultValue;
            }

            // A default worked out from the column's options is left for the editor to work out. Try two sets of
            // sample options to find those.
            if ($columnType->hasOptions()) {
                try {
                    foreach ([['1', '2'], ['3', '4']] as [$first, $marked]) {
                        $sample = [
                            'heading' => '',
                            'type' => $handle,
                            'width' => '',
                            'align' => '',
                            'options' => [
                                ['label' => $first, 'value' => $first],
                                ['label' => $marked, 'value' => $marked, 'default' => true],
                            ],
                        ];

                        if ($columnType->getDefaultValue($sample) !== $defaultValue) {
                            $editorDefault = '';

                            break;
                        }
                    }
                } catch (Throwable) {
                    // The type only accepts options of its own.
                    $editorDefault = '';
                }
            }

            $settings[$handle] = [
                'input' => $columnType->getInputType(),
                'hasOptions' => $columnType->hasOptions(),
                'isRowHeading' => $columnType->isRowHeading(),
                'defaultValue' => $editorDefault,
            ];
        }

        return $settings;
    }

    /**
     * Register cell editor assets for types editors can choose, plus any type an
     * existing column still uses after the field's allowed types changed.
     */
    private function _registerColumnTypeAssets(array $typeOptions, array $columnTypes): void
    {
        $registered = [];

        foreach ([...array_keys($typeOptions), ...array_map(fn($columnType) => $columnType::handle(), $columnTypes)] as $handle) {
            if ($handle === '' || isset($registered[$handle])) {
                continue;
            }

            $registered[$handle] = true;
            $columnType = TableValue::columnType($handle);

            if ($columnType::isSelectable()) {
                $columnType->registerInputAssets();
            }
        }
    }

    private static function _isSupportedCkeditorVersion(string $version): bool
    {
        return version_compare($version, self::MIN_CKEDITOR_VERSION, '>=');
    }

    /**
     * The language of the text being edited, which also sets its direction. CKEditor only
     * knows right-to-left languages by their short codes, such as `ar` for `ar-SA`.
     */
    private static function _richTextContentLanguage(?ElementInterface $element): string
    {
        $locale = $element?->getSite()->getLocale() ?? Craft::$app->getLocale();

        if ($locale->getOrientation() === 'rtl') {
            return $locale->getLanguageID();
        }

        // CKEditor treats `ku` as right to left, but Craft's `ku` is Kurdish in Latin script.
        return $locale->id === 'ku' ? 'ku-Latn' : $locale->id;
    }

    /**
     * Build the documented CraftLink option shape without depending on a separate
     * CKEditor field instance. Sources stay permission- and URL-aware so the
     * element selector only offers valid link targets.
     */
    private function _richTextLinkOptions(?ElementInterface $element): array
    {
        $elementTypes = self::richTextLinkElementTypes();
        $setting = self::normalizeRichTextLinkTypesSetting($this->richTextLinkTypes);
        $enabled = $setting === '*' ? array_keys($elementTypes) : $setting;
        $options = [];

        if (in_array('entry', $enabled, true)) {
            $sources = $this->_richTextEntrySources($element);

            if ($sources !== []) {
                $options[] = [
                    'label' => Entry::displayName(),
                    'elementType' => Entry::class,
                    'refHandle' => Entry::refHandle(),
                    'sources' => $sources,
                    'criteria' => ['uri' => ':notempty:'],
                ];
            }
        }

        if (in_array('category', $enabled, true) && $element) {
            $sources = [];

            foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
                $siteSettings = $group->getSiteSettings();

                if (isset($siteSettings[$element->siteId]) && $siteSettings[$element->siteId]->hasUrls) {
                    $sources[] = "group:$group->uid";
                }
            }

            $sources = array_merge($sources, $this->_customElementSources(Category::class));

            if ($sources !== []) {
                $options[] = [
                    'label' => Category::displayName(),
                    'elementType' => Category::class,
                    'refHandle' => Category::refHandle(),
                    'sources' => array_values(array_unique($sources)),
                    'criteria' => ['uri' => ':notempty:'],
                ];
            }
        }

        if (in_array('asset', $enabled, true)) {
            $sources = [];

            foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
                if (
                    Craft::$app->getUser()->checkPermission("viewAssets:$volume->uid")
                    && $volume->getFs()->hasUrls
                ) {
                    $sources[] = "volume:$volume->uid";
                }
            }

            $sources = array_merge($sources, $this->_customElementSources(Asset::class));

            if ($sources !== []) {
                $options[] = [
                    'label' => Asset::displayName(),
                    'elementType' => Asset::class,
                    'refHandle' => Asset::refHandle(),
                    'sources' => array_values(array_unique($sources)),
                ];
            }
        }

        foreach ($elementTypes as $refHandle => $elementType) {
            if (in_array($refHandle, ['entry', 'category', 'asset'], true) || !in_array($refHandle, $enabled, true)) {
                continue;
            }

            $sources = $this->_registeredElementSources($elementType);

            if ($sources === []) {
                continue;
            }

            $option = [
                'label' => $elementType::displayName(),
                'elementType' => $elementType,
                'refHandle' => $refHandle,
                'sources' => $sources,
            ];

            if ($elementType::hasUris()) {
                $option['criteria'] = ['uri' => ':notempty:'];
            }

            $options[] = $option;
        }

        return $options;
    }

    /**
     * Element types decide which modal sources the current user can see, so
     * registered link types offer each of them.
     *
     * @param class-string<ElementInterface> $elementType
     */
    private function _registeredElementSources(string $elementType): array
    {
        $sources = [];

        foreach (Craft::$app->getElementSources()->getSources($elementType, ElementSources::CONTEXT_MODAL) as $source) {
            if (($source['type'] ?? null) !== ElementSources::TYPE_HEADING && isset($source['key'])) {
                $sources[] = $source['key'];
            }
        }

        return array_values(array_unique($sources));
    }

    private function _richTextEntrySources(?ElementInterface $element): array
    {
        $sources = [];
        $showSingles = false;
        $sites = Craft::$app->getSites()->getAllSites();

        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            if ($section->type === Section::TYPE_SINGLE) {
                $showSingles = true;

                continue;
            }

            if (!$element) {
                continue;
            }

            $siteSettings = $section->getSiteSettings();

            foreach ($sites as $site) {
                if (isset($siteSettings[$site->id]) && $siteSettings[$site->id]->hasUrls) {
                    $sources[] = "section:$section->uid";

                    break;
                }
            }
        }

        $sources = array_values(array_unique($sources));

        if ($showSingles) {
            array_unshift($sources, 'singles');
        }

        if ($sources !== []) {
            array_unshift($sources, '*');
        }

        return array_values(array_unique(array_merge(
            $sources,
            $this->_customElementSources(Entry::class),
        )));
    }

    /** @param class-string<ElementInterface> $elementType */
    private function _customElementSources(string $elementType): array
    {
        $sources = [];

        foreach (Craft::$app->getElementSources()->getSources($elementType, 'modal') as $source) {
            if (($source['type'] ?? null) === ElementSources::TYPE_CUSTOM && isset($source['key'])) {
                $sources[] = $source['key'];
            }
        }

        return $sources;
    }

    private function _requestSizeErrors(array $value): array
    {
        $columns = is_array($value['columns'] ?? null) ? $value['columns'] : [];
        $rows = is_array($value['rows'] ?? null) ? $value['rows'] : [];
        $columnOrder = is_array($value['columnOrder'] ?? null) ? $value['columnOrder'] : [];
        $rowOrder = is_array($value['rowOrder'] ?? null) ? $value['rowOrder'] : [];
        $columnCount = count($columns);
        $rowCount = count($rows);
        $errors = [];

        if ($columnCount > self::MAX_REQUEST_COLUMNS || count($columnOrder) > self::MAX_REQUEST_COLUMNS) {
            $errors[] = Craft::t('tablemaker', 'Table must have at most {count} columns.', [
                'count' => self::MAX_REQUEST_COLUMNS,
            ]);
        }

        if ($rowCount > self::MAX_REQUEST_ROWS || count($rowOrder) > self::MAX_REQUEST_ROWS) {
            $errors[] = Craft::t('tablemaker', 'Table must have at most {count} rows.', [
                'count' => self::MAX_REQUEST_ROWS,
            ]);
        }

        if ($columnCount > 0 && $rowCount > intdiv(self::MAX_REQUEST_CELLS, $columnCount)) {
            $errors[] = Craft::t('tablemaker', 'Table must have at most {count} cells.', [
                'count' => self::MAX_REQUEST_CELLS,
            ]);
        }

        if ($rowCount <= self::MAX_REQUEST_ROWS) {
            $submittedCells = 0;

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $submittedCells += count($row);

                if ($submittedCells > self::MAX_REQUEST_CELLS) {
                    $errors[] = Craft::t('tablemaker', 'Table must have at most {count} submitted cells.', [
                        'count' => self::MAX_REQUEST_CELLS,
                    ]);

                    break;
                }
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Match the browser serializer exactly. Craft snapshots form values before the
     * component upgrades; any shape/order drift here creates a provisional draft
     * merely by opening an entry.
     *
     * @param array<string, array<string, mixed>> $columns
     * @param array<string, array<string, mixed>> $rows
     */
    private function serializeEditorValue(array $columns, array $rows, string $caption, array $colspans = []): string
    {
        $editorColumns = [];

        foreach ($columns as $columnId => $column) {
            $type = TableValue::normalizeType($column['type'] ?? 'singleline');
            $editorColumn = [
                'heading' => (string)($column['heading'] ?? ''),
                'type' => $type,
            ];

            // Hidden layout controls must not discard existing column formatting. A blank alignment leaves it
            // to the site's styles, so an unrelated edit has to keep that too.
            $editorColumn['width'] = (string)($column['width'] ?? '');
            $editorColumn['align'] = TableValue::normalizeAlignment($column['align'] ?? '');

            $columnType = TableValue::columnType($type);

            if ($columnType->hasOptions() || ($columnType instanceof Missing && !empty($column['options']))) {
                $editorColumn['options'] = array_map(static fn(array $option): array => [
                    'label' => (string)($option['label'] ?? $option['value'] ?? ''),
                    'value' => (string)($option['value'] ?? $option['label'] ?? ''),
                    'default' => !empty($option['default']),
                ], array_values($column['options'] ?? []));
            }

            $editorColumns[(string)$columnId] = $editorColumn;
        }

        $editorRows = [];

        foreach ($rows as $rowId => $row) {
            $editorRow = [];

            // Rows already hold each type's editor values.
            foreach (array_keys($editorColumns) as $columnId) {
                $editorRow[$columnId] = $row[$columnId] ?? '';
            }

            $editorRows[(string)$rowId] = (object)$editorRow;
        }

        $editorPayload = [
            'columns' => (object)$editorColumns,
            'rows' => (object)$editorRows,
        ];

        if ($colspans !== []) {
            $editorPayload['colspans'] = $colspans;
        }

        $caption = trim($caption);

        if ($caption !== '') {
            $editorPayload['caption'] = $caption;
        }

        return Json::encode(
            $editorPayload,
            // `JSON.stringify()` leaves U+2028 and U+2029 unescaped, and PHP escapes them by default.
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS,
        );
    }
}
