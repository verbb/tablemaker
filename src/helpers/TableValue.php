<?php
namespace verbb\tablemaker\helpers;

use verbb\tablemaker\TableMaker;
use verbb\tablemaker\base\ColumnTypeInterface;
use verbb\tablemaker\columntypes\Dropdown;
use verbb\tablemaker\columntypes\Missing;
use verbb\tablemaker\columntypes\SingleLineText;
use verbb\tablemaker\fields\TableMakerField;
use verbb\tablemaker\models\DualAccessMap;
use verbb\tablemaker\models\TableMakerData;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\helpers\Html;
use craft\helpers\HtmlPurifier;
use craft\helpers\Json;
use craft\helpers\StringHelper;

use HTMLPurifier as BasePurifier;
use HTMLPurifier_Config;
use DateTime;
use Illuminate\Support\Enumerable;

use Traversable;

/**
 * Canonical Table Maker value shaping: colN/rowN maps, cell coercion, safe HTML.
 *
 * Accepts legacy positional lists from older serializeValue() output and upgrades
 * them on read. Derived `table` HTML is never part of the stored shape.
 */
class TableValue
{
    // Every tag any rich-text toolbar option can produce. Fields share one policy,
    // so turning a button off only changes the editor, not what saved HTML keeps.
    private const RICH_TEXT_ALLOWED_HTML = 'p,br,strong,b,em,i,u,s,sub,sup,code,a[href|title|target|rel],ul,ol,li';

    private static ?BasePurifier $_richTextPurifier = null;

    /**
     * @return TableMakerData|null
     */
    public static function normalize(
        mixed $value,
        bool $fromRequest = false,
        ?array $allowedColumnTypes = null,
        array $existingColumns = [],
    ): ?TableMakerData {
        if ($value instanceof TableMakerData) {
            if ($allowedColumnTypes === null) {
                return $value;
            }

            $value = $value->toStorage();
        }

        if ($value === null || $value === '') {
            return new TableMakerData();
        }

        if (!is_array($value)) {
            $value = Json::decodeIfJson($value);
        }

        if (!is_array($value)) {
            return new TableMakerData();
        }

        // Legacy saves sometimes persisted the preview Markup as a string — drop it.
        unset($value['table']);

        // PHP and Twig can build a value from another table's columns and rows.
        $value['columns'] = self::unwrapItems($value['columns'] ?? null);
        $value['rows'] = self::unwrapItems($value['rows'] ?? null);

        $columnKeys = [];
        $submittedColumns = $value['columns'] ?? [];
        $orderedColumns = self::_restoreOrder($submittedColumns, $value['columnOrder'] ?? null);

        // PHP can remove a column from a stored value, which leaves it in the old order.
        if (is_array($orderedColumns) && is_array($value['columnOrder'] ?? null) && is_array($value['colspans'] ?? null)
            && array_diff(array_filter($value['columnOrder'], is_scalar(...)), array_keys($orderedColumns)) !== []) {
            $value['colspans'] = self::remapColspans($value['colspans'], array_filter($value['columnOrder'], is_scalar(...)), array_keys($orderedColumns));
        }

        $columns = self::canonicalizeColumns($orderedColumns, $columnKeys);

        if ($allowedColumnTypes !== null) {
            $columns = self::constrainColumnTypes(
                $columns,
                $allowedColumnTypes,
                self::_hasStableColumnIds($submittedColumns) ? $existingColumns : [],
            );
        }

        // The 5.0 serializer wrote positional lists with raw strings. Only the
        // unmarked keyed beta format used Craft's ambiguous shortcode encoding.
        $legacy = is_array($value['columns'] ?? null) && array_is_list($value['columns']);
        $jsonEncoded = !$fromRequest && ($value['cellEncoding'] ?? null) === 'json-v1';
        $rowKeys = [];
        $decodeShortcodes = !$fromRequest && !$legacy && !$jsonEncoded;
        $rows = self::canonicalizeRows(self::_restoreOrder($value['rows'] ?? [], $value['rowOrder'] ?? null), $columns, $fromRequest, $columnKeys, $jsonEncoded, $rowKeys, $decodeShortcodes);
        $caption = self::normalizeCaption($value['caption'] ?? '');

        // Spans follow the submitted row/column keys, so keyed CP values and
        // positional GraphQL lists both resolve to the canonical IDs (#63).
        $colspans = self::normalizeColspans($value['colspans'] ?? null, $columns, $rows, $columnKeys, $rowKeys);
        $rows = self::clearCoveredCells($columns, $rows, $colspans);

        $data = new TableMakerData($columns, $rows, $caption, $colspans);
        $data->markNormalized();

        return $data;
    }

    /**
     * Table Maker 5.0 stored dates and times as they were typed, mostly without the
     * locale they were typed in. Add one, so the day doesn't depend on who saves next.
     */
    public static function withDateLocales(mixed $value, string $language): mixed
    {
        if (is_string($value)) {
            $value = Json::decodeIfJson($value);
        }

        if (!is_array($value) || !is_array($value['rows'] ?? null) || ($value['cellEncoding'] ?? null) === 'json-v1') {
            return $value;
        }

        $cells = [];
        $known = null;

        foreach ($value['rows'] as $rowId => $row) {
            foreach (is_array($row) ? $row : [] as $colId => $cell) {
                $type = is_array($cell) ? self::normalizeType($value['columns'][$colId]['type'] ?? null) : null;

                if (!in_array($type, ['date', 'time'], true) || empty($cell['date']) && empty($cell['time'])) {
                    continue;
                }

                // The editor submitted every cell in the same format, so one locale covers the table.
                if (!empty($cell['locale'])) {
                    $known ??= $cell['locale'];
                } else {
                    $cells[$type][] = [$rowId, $colId, $cell];
                }
            }
        }

        if ($cells === []) {
            return $value;
        }

        // Pages show the text in the site's language, so use that unless it gives impossible values.
        // Times are judged on their own, so an odd one can't move every day in the table.
        foreach ($cells as $typeCells) {
            $texts = array_unique(array_column($typeCells, 2), SORT_REGULAR);
            $locale = $known ?? $language;

            // Only dates with slashes put the month first.
            $others = str_contains(implode('', array_column($texts, 'date')), '/') ? ['en-US', 'en-GB'] : ['en-GB', 'en-US'];

            foreach ($known === null ? [$language, ...$others] : [] as $candidate) {
                if (self::_isDateLocale($texts, $candidate)) {
                    $locale = $candidate;

                    break;
                }
            }

            foreach ($typeCells as [$rowId, $colId]) {
                $value['rows'][$rowId][$colId]['locale'] = $locale;
            }
        }

        return $value;
    }

    /**
     * @param array<string, array<string, mixed>> $columns
     * @param array<string, array<string, mixed>> $rows
     * @return array{columns: array<string, array<string, mixed>>, rows: array<string, array<string, mixed>>, columnOrder: list<string>, rowOrder: list<string>, cellEncoding: string, colspans?: array<string, array<string, int>>, caption?: string}
     */
    public static function toStorage(array $columns, array $rows, string $caption = '', array $colspans = []): array
    {
        $outColumns = [];
        $outRows = [];

        foreach ($columns as $colId => $column) {
            $colId = (string)$colId;
            $type = self::normalizeType($column['type'] ?? 'singleline');
            $next = [
                'heading' => (string)($column['heading'] ?? ''),
                'type' => $type,
            ];

            if (array_key_exists('width', $column)) {
                $next['width'] = (string)($column['width'] ?? '');
            }

            if (array_key_exists('align', $column)) {
                $next['align'] = self::normalizeAlignment($column['align'] ?? '');
            }

            $columnType = self::columnType($type);
            $options = self::normalizeOptions($column['options'] ?? []);

            // Keep the options of a type that's no longer registered, so they're there when it returns.
            if ($columnType->hasOptions() || ($columnType instanceof Missing && $options !== [])) {
                $next['options'] = $options;
            }

            $outColumns[$colId] = $next;
        }

        foreach ($rows as $rowId => $row) {
            if (!is_array($row)) {
                continue;
            }

            $cells = [];

            foreach (array_keys($outColumns) as $colId) {
                $type = $outColumns[$colId]['type'];
                $cells[$colId] = self::serializeCell($type, $row[$colId] ?? null);
            }

            $outRows[(string)$rowId] = $cells;
        }

        // Re-check spans against the final columns and rows, since PHP callers can
        // change either after the value was normalized. Empty cells are already
        // in their stored form, so covered cells can be cleared after serializing.
        $colspans = self::normalizeColspans($colspans, $outColumns, $outRows);
        $outRows = self::clearCoveredCells($outColumns, $outRows, $colspans);

        $out = [
            'columns' => $outColumns,
            'rows' => $outRows,
            // JSON databases can reorder object keys. Lists preserve display order
            // without changing the stable IDs used to match columns and cells.
            'columnOrder' => array_keys($outColumns),
            'rowOrder' => array_keys($outRows),
            'cellEncoding' => 'json-v1',
        ];

        // Optional like the caption, so tables without spans keep their stored shape.
        if ($colspans !== []) {
            $out['colspans'] = $colspans;
        }

        // Caption remains optional in stored values.
        $caption = self::normalizeCaption($caption);

        if ($caption !== '') {
            $out['caption'] = $caption;
        }

        return $out;
    }

    public static function normalizeCaption(mixed $caption): string
    {
        return trim((string)$caption);
    }

    /**
     * Safe HTML preview for Twig `{{ field.table }}` / `{{ field.table({ class: 'x' }) }}`.
     *
     * @param array<string, array<string, mixed>> $columns
     * @param array<string, array<string, mixed>> $rows
     * @param array<string, mixed> $attributes Attributes for the root `<table>` only (#4).
     *
     * Body cells can span columns through `$colspans` (#63). Column headings never span.
     */
    public static function renderHtml(
        array $columns,
        array $rows,
        array $attributes = [],
        string $caption = '',
        ?int $siteId = null,
        array $colspans = [],
    ): string {
        $caption = self::normalizeCaption($caption);
        $inner = '';

        if ($caption !== '') {
            $inner .= '<caption>' . Html::encode($caption) . '</caption>';
        }

        $body = '';

        foreach ($columns as $column) {
            $align = self::normalizeAlignment($column['align'] ?? 'left') ?: 'left';
            $heading = Html::encode((string)($column['heading'] ?? ''));
            $width = Html::encode((string)($column['width'] ?? ''));
            $body .= '<th align="' . $align . '" style="text-align: ' . $align . ';"'
                . ($width !== '' ? ' width="' . $width . '"' : '')
                . '>' . $heading . '</th>';
        }

        $inner .= '<thead><tr>' . $body . '</tr></thead><tbody>';
        $columnIds = array_map('strval', array_keys($columns));

        foreach ($rows as $rowId => $row) {
            if (!is_array($row)) {
                continue;
            }

            $inner .= '<tr>';
            $rowSpans = isset($colspans[$rowId]) ? self::rowColspans($columnIds, $colspans[$rowId]) : [];

            foreach ($columns as $colId => $column) {
                $span = $rowSpans[$colId] ?? 1;

                // Covered cells are part of an earlier cell's colspan.
                if ($span === 0) {
                    continue;
                }

                $columnType = self::columnType($column['type'] ?? 'singleline');
                $align = self::normalizeAlignment($column['align'] ?? '');
                $alignAttr = $align !== ''
                    ? ' align="' . $align . '" style="text-align: ' . $align . ';"'
                    : '';
                $spanAttr = $span > 1 ? ' colspan="' . $span . '"' : '';
                $cellHtml = $columnType->getCellHtml($row[$colId] ?? null, $siteId);

                // Craft Table “Row heading” parity — body cell as <th scope="row"> (#6).
                if ($columnType->isRowHeading()) {
                    $inner .= '<th scope="row"' . $spanAttr . $alignAttr . '>' . $cellHtml . '</th>';
                } else {
                    $inner .= '<td' . $spanAttr . $alignAttr . '>' . $cellHtml . '</td>';
                }
            }

            $inner .= '</tr>';
        }

        $inner .= '</tbody>';

        return Html::tag('table', $inner, $attributes);
    }

    /**
     * Normalize Twig `.table({ … })` args to an attribute bag for the root `<table>` (#4).
     *
     * @return array<string, mixed>
     */
    public static function normalizeTableAttributes(mixed $attributes): array
    {
        if ($attributes === null || $attributes === [] || !is_array($attributes)) {
            return [];
        }

        return $attributes;
    }

    public static function normalizeType(mixed $type): string
    {
        $type = strtolower(trim((string)$type));

        // Historical validateTableData default used camelCase.
        if ($type === 'single_line' || $type === 'singleline') {
            return 'singleline';
        }

        return $type !== '' ? $type : 'singleline';
    }

    /**
     * The registered type for a column's `type`, or the read-only fallback that
     * keeps cells unchanged when the type is no longer registered.
     */
    public static function columnType(mixed $type): ColumnTypeInterface
    {
        return TableMaker::$plugin->getColumnTypes()->getColumnType(self::normalizeType($type));
    }

    public static function normalizeAlignment(mixed $align): string
    {
        $align = strtolower((string)$align);

        return in_array($align, ['left', 'center', 'right'], true) ? $align : '';
    }

    /**
     * Coerce a cell for in-memory / CP use. Display-only transforms (nl2br) stay
     * in the type's cell HTML — not here — so saved content is not mutated.
     */
    public static function normalizeCell(string $type, mixed $value, bool $fromRequest = false): mixed
    {
        return self::columnType($type)->normalizeValue($value, $fromRequest);
    }

    public static function serializeCell(string $type, mixed $value): mixed
    {
        $value = self::columnType($type)->serializeValue($value);

        if (!is_string($value)) {
            return $value;
        }

        // Explicit JSON string encoding preserves literal shortcodes and backslashes.
        // Slashes and Unicode stay readable, so Craft's Find and Replace utility and
        // content queries match them. Databases without mb4 support need Unicode escaped.
        $flags = JSON_UNESCAPED_SLASHES | (Craft::$app->getDb()->getSupportsMb4() ? JSON_UNESCAPED_UNICODE : 0);

        return Json::encode($value, $flags);
    }

    /**
     * Clean up a cell held in memory, such as one set from PHP. It goes through its
     * stored form, since the type may already have converted it from the request.
     */
    public static function cleanCell(string $type, mixed $value): mixed
    {
        $columnType = self::columnType($type);

        return $columnType->normalizeValue($columnType->serializeValue($value));
    }

    /** Validate a cell held in memory. */
    public static function validateCell(string $type, mixed $value, ?string &$error = null): bool
    {
        $columnType = self::columnType($type);

        if ($value === null || $value === '') {
            return true;
        }

        return $columnType->validateValue($value, $error);
    }

    /**
     * @param array<string, array<string, mixed>> $columns
     * @param array<string, array<string, mixed>> $rows
     */
    public static function isEmpty(array $columns, array $rows): bool
    {
        if ($rows === []) {
            return true;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            foreach (array_keys($columns) as $colId) {
                $cell = $row[$colId] ?? null;

                if ($cell === null || $cell === '' || $cell === false) {
                    continue;
                }

                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, array<string, mixed>> $columns
     * @param array<string, array<string, mixed>> $rows
     */
    public static function searchKeywords(array $columns, array $rows, string $caption = ''): string
    {
        $parts = [];

        $caption = self::normalizeCaption($caption);

        if ($caption !== '') {
            $parts[] = $caption;
        }

        foreach ($columns as $column) {
            $heading = trim((string)($column['heading'] ?? ''));

            if ($heading !== '') {
                $parts[] = $heading;
            }
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            foreach ($columns as $colId => $column) {
                $text = self::columnType($column['type'] ?? 'singleline')->getSearchKeywords($row[$colId] ?? null);

                if ($text !== '') {
                    $parts[] = $text;
                }
            }
        }

        return implode(' ', $parts);
    }

    /**
     * GraphQL `[[String]]` — positional cells in column order.
     *
     * @param array<string, array<string, mixed>> $columns
     * @param array<string, array<string, mixed>> $rows
     * @return list<list<string|null>>
     */
    public static function rowsForGql(array $columns, array $rows): array
    {
        $columnTypes = array_map(fn(mixed $column) => self::columnType($column['type'] ?? 'singleline'), $columns);
        $out = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $line = [];

            foreach ($columnTypes as $colId => $columnType) {
                $line[] = $columnType->getGqlValue($row[$colId] ?? null);
            }

            $out[] = $line;
        }

        return $out;
    }

    /**
     * GraphQL `[[Int]]` aligned with {@see rowsForGql()}: each cell's colspan,
     * with `0` for cells covered by an earlier cell in the same row.
     */
    public static function colspansForGql(array $columns, array $rows, array $colspans): array
    {
        $columnIds = array_map('strval', array_keys($columns));
        $out = [];

        foreach ($rows as $rowId => $row) {
            if (!is_array($row)) {
                continue;
            }

            $out[] = array_values(self::rowColspans($columnIds, $colspans[$rowId] ?? null));
        }

        return $out;
    }

    /**
     * Canonical colspans: `rowId => [colId => span]` for spans of two or more.
     *
     * A span is anchored on its first column and counts forward in the current
     * column order. Spans are clamped to the end of the row, and spans starting
     * inside an earlier span or on unknown rows and columns are dropped.
     * `$columnKeys` and `$rowKeys` map canonical IDs to the submitted keys, which
     * lets positional (GraphQL) spans line up with renamed rows and columns.
     */
    public static function normalizeColspans(mixed $colspans, array $columns, array $rows, array $columnKeys = [], array $rowKeys = []): array
    {
        if (!is_array($colspans) || $colspans === [] || count($columns) < 2) {
            return [];
        }

        $columnIds = array_map('strval', array_keys($columns));
        $out = [];

        foreach (array_keys($rows) as $rowId) {
            $rowId = (string)$rowId;
            $rowSpans = $colspans[$rowKeys[$rowId] ?? $rowId] ?? null;

            if (!is_array($rowSpans) || $rowSpans === []) {
                continue;
            }

            $spans = array_filter(self::rowColspans($columnIds, $rowSpans, $columnKeys), static fn(int $span) => $span > 1);

            if ($spans !== []) {
                $out[$rowId] = $spans;
            }
        }

        return $out;
    }

    /**
     * Carry spans across a change of columns, like the editor's `remapColspans()`. A span
     * keeps its first column and shrinks to the columns it already covered that still
     * follow it, so it never covers a different column.
     */
    public static function remapColspans(array $colspans, array $previousColumnIds, array $columnIds): array
    {
        $previousColumnIds = array_values(array_map('strval', $previousColumnIds));
        $columnIds = array_values(array_map('strval', $columnIds));
        $previousIndexes = array_flip($previousColumnIds);
        $indexes = array_flip($columnIds);
        $out = [];

        foreach ($colspans as $rowId => $rowSpans) {
            foreach (self::rowColspans($previousColumnIds, $rowSpans) as $colId => $span) {
                if ($span < 2 || !isset($indexes[$colId])) {
                    continue;
                }

                $covered = array_slice($previousColumnIds, $previousIndexes[$colId] + 1, $span - 1);
                $next = 1;

                while (in_array($columnIds[$indexes[$colId] + $next] ?? null, $covered, true)) {
                    $next++;
                }

                if ($next > 1) {
                    $out[$rowId][$colId] = $next;
                }
            }
        }

        return $out;
    }

    /**
     * Resolve one row's spans for every column: the span for a cell that starts
     * one, `0` for a covered cell and `1` otherwise. `$columnIds` are in display order.
     */
    public static function rowColspans(array $columnIds, mixed $rowSpans, array $columnKeys = []): array
    {
        $out = array_fill_keys($columnIds, 1);

        if (!is_array($rowSpans) || $rowSpans === []) {
            return $out;
        }

        $count = count($columnIds);
        $coveredUntil = -1;

        foreach (array_values($columnIds) as $index => $colId) {
            if ($index <= $coveredUntil) {
                $out[$colId] = 0;

                continue;
            }

            $span = $rowSpans[$columnKeys[$colId] ?? $colId] ?? null;
            $span = is_int($span) || is_string($span) ? filter_var($span, FILTER_VALIDATE_INT) : false;

            if ($span === false || $span < 2) {
                continue;
            }

            $span = min($span, $count - $index);

            if ($span < 2) {
                continue;
            }

            $out[$colId] = $span;
            $coveredUntil = $index + $span - 1;
        }

        return $out;
    }

    /**
     * Empty the cells covered by a span. Their content can't be seen or edited, so
     * keeping it would only surface in templates that read `rows` directly.
     * Expects canonical spans from {@see normalizeColspans()}.
     */
    public static function clearCoveredCells(array $columns, array $rows, array $colspans): array
    {
        if ($colspans === []) {
            return $rows;
        }

        $columnIds = array_map('strval', array_keys($columns));

        foreach ($colspans as $rowId => $rowSpans) {
            if (!isset($rows[$rowId]) || !is_array($rows[$rowId])) {
                continue;
            }

            foreach (self::rowColspans($columnIds, $rowSpans) as $colId => $span) {
                if ($span === 0) {
                    $type = self::normalizeType($columns[$colId]['type'] ?? 'singleline');
                    $rows[$rowId][$colId] = in_array($type, ['checkbox', 'lightswitch'], true) ? false : null;
                }
            }
        }

        return $rows;
    }

    /**
     * Coerce column types that are not in the field’s allowlist to its first type.
     * Existing columns keep a grandfathered type only when their stable ID and
     * normalized type both match the persisted value.
     *
     * @param array<string, array<string, mixed>> $columns
     * @param list<string> $allowedTypes
     * @param array<string, array<string, mixed>> $existingColumns
     * @return array<string, array<string, mixed>>
     */
    public static function constrainColumnTypes(array $columns, array $allowedTypes, array $existingColumns = []): array
    {
        if ($allowedTypes === []) {
            return $columns;
        }

        $allowedTypes = array_values(array_map(self::normalizeType(...), $allowedTypes));
        $allowed = array_fill_keys($allowedTypes, true);
        $fallback = $allowedTypes[0];

        foreach ($columns as $colId => $column) {
            if (!is_array($column)) {
                continue;
            }

            $type = self::normalizeType($column['type'] ?? 'singleline');
            $existingType = isset($existingColumns[$colId]) && is_array($existingColumns[$colId])
                ? self::normalizeType($existingColumns[$colId]['type'] ?? 'singleline')
                : null;

            if (!isset($allowed[$type]) && $existingType !== $type) {
                $column['type'] = $fallback;

                if (!self::columnType($fallback)->hasOptions()) {
                    unset($column['options']);
                }

                $columns[$colId] = $column;
            }
        }

        return $columns;
    }

    /** Columns or rows as plain arrays, whether they came as Table Maker's own objects or any other collection. */
    public static function unwrapItems(mixed $items): mixed
    {
        $items = self::_unwrap($items);

        return is_array($items) ? array_map(self::_unwrap(...), $items) : $items;
    }

    private static function _unwrap(mixed $value): mixed
    {
        // Looping over a row returns its output values, so read what's stored instead.
        if ($value instanceof DualAccessMap || $value instanceof Enumerable) {
            return $value->all();
        }

        return $value instanceof Traversable ? iterator_to_array($value) : $value;
    }

    private static function _restoreOrder(mixed $items, mixed $order): mixed
    {
        if (!is_array($items) || !is_array($order)) {
            return $items;
        }

        $ordered = [];

        foreach ($order as $key) {
            if ((is_string($key) || is_int($key)) && array_key_exists($key, $items)) {
                $ordered[$key] = $items[$key];
            }
        }

        // Keep entries missing from partial or older ordering metadata.
        return $ordered + $items;
    }

    private static function _hasStableColumnIds(mixed $columns): bool
    {
        if (!is_array($columns) || $columns === []) {
            return false;
        }

        foreach (array_keys($columns) as $key) {
            if (!is_string($key) || preg_match('/^col\d+$/', $key) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param mixed $columns
     * @return array<string, array<string, mixed>>
     */
    private static function canonicalizeColumns(mixed $columns, array &$columnKeys): array
    {
        if (!is_array($columns) || $columns === []) {
            return [];
        }

        $out = [];
        $index = 0;
        $usedKeys = [];
        $reservedKeys = array_fill_keys(array_map('strval', array_keys($columns)), true);

        foreach ($columns as $key => $column) {
            if (!is_array($column)) {
                continue;
            }

            // Skip completely invalid legacy rows without a heading key *and* no type.
            if (!array_key_exists('heading', $column) && !array_key_exists('type', $column)) {
                continue;
            }

            $colId = self::prefixedKey($key, 'col', $index, $usedKeys, $reservedKeys);
            $type = self::normalizeType($column['type'] ?? 'singleline');

            $next = [
                'heading' => (string)($column['heading'] ?? ''),
                'type' => $type,
                'width' => (string)($column['width'] ?? ''),
                'align' => self::normalizeAlignment($column['align'] ?? ''),
                'options' => [],
            ];

            $columnType = self::columnType($type);

            if ($columnType->hasOptions() || $columnType instanceof Missing) {
                $next['options'] = self::normalizeOptions($column['options'] ?? []);
            }

            $out[$colId] = $next;
            $usedKeys[$colId] = true;
            $columnKeys[$colId] = $key;
            $index++;
        }

        return $out;
    }

    /**
     * @param mixed $rows
     * @param array<string, array<string, mixed>> $columns
     * @return array<string, array<string, mixed>>
     */
    private static function canonicalizeRows(mixed $rows, array $columns, bool $fromRequest, array $columnKeys, bool $jsonEncoded = false, array &$rowKeys = [], bool $decodeShortcodes = false): array
    {
        if (!is_array($rows) || $rows === []) {
            return [];
        }

        $colIds = array_keys($columns);
        $out = [];
        $index = 0;
        $usedKeys = [];
        $reservedKeys = array_fill_keys(array_map('strval', array_keys($rows)), true);

        foreach ($rows as $key => $row) {
            if (!is_array($row)) {
                continue;
            }

            $rowId = self::prefixedKey($key, 'row', $index, $usedKeys, $reservedKeys);

            // Positional legacy row: [cell0, cell1, …] aligned to column order.
            $positional = $row !== [] && array_is_list($row) && $colIds !== [];

            if ($positional) {
                $mapped = [];

                foreach ($colIds as $i => $colId) {
                    // Skipped definitions still occupied a position in the input
                    // list; keep the surviving column paired with its own cell.
                    $sourceKey = $columnKeys[$colId] ?? $i;
                    $mapped[$colId] = $row[is_int($sourceKey) ? $sourceKey : $i] ?? null;
                }

                $row = $mapped;
            }

            $cells = [];

            foreach ($colIds as $colId) {
                // Follow the original column key when repairing temporary or legacy IDs.
                // Looking up the renamed key first can copy a neighbouring column's cell.
                $sourceKey = $columnKeys[$colId] ?? $colId;
                $raw = !$positional && array_key_exists($sourceKey, $row)
                    ? $row[$sourceKey]
                    : ($row[$colId] ?? $row[self::stripPrefix($colId, 'col')] ?? null);

                if ($jsonEncoded && is_string($raw)) {
                    $decoded = Json::decodeIfJson($raw);
                    $raw = is_string($decoded) ? $decoded : $raw;
                }

                $type = $columns[$colId]['type'] ?? 'singleline';

                if ($decodeShortcodes && is_string($raw)) {
                    $columnType = self::columnType($type);

                    if ($columnType instanceof SingleLineText || $columnType instanceof Dropdown) {
                        $raw = StringHelper::unescapeShortcodes(StringHelper::shortcodesToEmoji($raw));
                    }
                }

                $cells[$colId] = self::normalizeCell($type, $raw, $fromRequest);
            }

            $out[$rowId] = $cells;
            $usedKeys[$rowId] = true;
            $rowKeys[$rowId] = $key;
            $index++;
        }

        return $out;
    }

    /**
     * @param array<string, true> $used
     * @param array<string, true> $reserved Existing identities later in display order.
     */
    private static function prefixedKey(string|int $key, string $prefix, int $fallbackIndex, array $used, array $reserved): string
    {
        $key = (string)$key;

        if (preg_match('/^' . preg_quote($prefix, '/') . '\d+$/', $key) === 1 && !isset($used[$key])) {
            return $key;
        }

        // Numeric list index from legacy array_values() storage.
        if (ctype_digit($key) || is_int($key)) {
            $candidate = $prefix . $key;

            if (!isset($used[$candidate]) && !isset($reserved[$candidate])) {
                return $candidate;
            }
        }

        // Already-prefixed keys that were wrongly re-prefixed historically (colcol0).
        if (str_starts_with($key, $prefix . $prefix)) {
            $stripped = substr($key, strlen($prefix));

            if (preg_match('/^' . preg_quote($prefix, '/') . '\d+$/', $stripped) === 1 && !isset($used[$stripped]) && !isset($reserved[$stripped])) {
                return $stripped;
            }
        }

        $candidate = $prefix . $fallbackIndex;

        while (isset($used[$candidate]) || isset($reserved[$candidate])) {
            $fallbackIndex++;
            $candidate = $prefix . $fallbackIndex;
        }

        return $candidate;
    }

    private static function stripPrefix(string $key, string $prefix): string
    {
        return str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key;
    }

    /**
     * @return list<array{label: string, value: string, default?: bool}>
     */
    private static function normalizeOptions(mixed $options): array
    {
        if (is_string($options)) {
            $options = Json::decodeIfJson($options);
        }

        if (!is_array($options)) {
            return [];
        }

        $out = [];

        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }

            $label = (string)($option['label'] ?? $option['value'] ?? '');
            $value = (string)($option['value'] ?? $option['label'] ?? '');

            if ($label === '' && $value === '') {
                continue;
            }

            $next = [
                'label' => $label,
                'value' => $value,
            ];

            if (!empty($option['default'])) {
                $next['default'] = true;
            }

            $out[] = $next;
        }

        return $out;
    }

    /**
     * Replace CraftLink element-link markers in a sanitised rich-text cell with
     * the elements' current URLs, for output that doesn't go through `table()`.
     */
    public static function resolveRichTextLinks(string $html, ?int $siteId = null): string
    {
        if (!str_contains($html, '#') && !str_contains($html, '%23')) {
            return $html;
        }

        $resolved = self::_resolveRichTextLinkRefs($html, $siteId);

        // Element URLs are dynamic content, so apply the rich-text policy again.
        return $resolved === $html ? $html : self::sanitizeRichText($resolved);
    }

    /** Whether a locale reads every date and time, without a month over 12 rolling into the next year. */
    private static function _isDateLocale(array $cells, string $locale): bool
    {
        foreach ($cells as $cell) {
            $isDate = DateTimeHelper::toDateTime(['locale' => $locale] + $cell, false, false);

            if (!$isDate || (DateTime::getLastErrors()['warning_count'] ?? 0) > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve Craft reference tags at the start of link addresses, such as `{entry:123:url}`.
     * Purification encodes their braces, so Craft can't find them in saved cells.
     */
    public static function resolveRichTextRefTags(string $html, ?int $siteId = null): string
    {
        if (stripos($html, '%7B') === false) {
            return $html;
        }

        return preg_replace_callback(
            '/(<a\b[^>]*?\shref=")([^"]*)"/',
            fn(array $link): string => $link[1] . preg_replace_callback(
                '/^%7B(?:[^%]|%(?!7[BD]))++%7D/i',
                function(array $matches) use ($siteId): string {
                    // The reference can hold a slug in any language. A fallback keeps its own encoding.
                    [$ref, $fallback] = preg_split('/(?=%7C)/i', substr(Html::decode($matches[0]), 3, -3), 2) + [1 => ''];
                    $tag = '{' . rawurldecode($ref) . str_ireplace(['%7C', '%3A', '%20'], ['|', ':', ' '], $fallback) . '}';
                    $resolved = Craft::$app->getElements()->parseRefs($tag, $siteId);

                    return $resolved === $tag ? $matches[0] : Html::encode($resolved);
                },
                $link[2],
            ) . '"',
            $html,
        );
    }

    /**
     * CraftLink's URL fragments are not ref tags. Convert them only for output
     * so saved cells keep their stable IDs after URI changes.
     */
    private static function _resolveRichTextLinkRefs(string $html, ?int $defaultSiteId): string
    {
        $resolved = [];
        $refHandles = array_map(fn(string $refHandle) => preg_quote($refHandle, '/'), array_keys(TableMakerField::richTextLinkElementTypes()));

        // Purification has normalized attribute quotes. Match anchor attributes
        // only, leaving reference-like text in prose and code samples untouched.
        return preg_replace_callback(
            '/(<a\b[^>]*?\shref=")([^"?#{}]*)(\?[^"#{}]*)?(#[^"#{}]*)?(?:#|%23)(?:(' . (implode('|', $refHandles) ?: '(?!)') . '):(\d+)(?:@(\d+))?(?::url)?|(?(4)|(?<=#))\w+:\d+(?:@\d+(?::url)?|:url))"/',
            function(array $matches) use ($defaultSiteId, &$resolved): string {
                [, $prefix, $url, $query, $fragment, $type, $id, $siteId] = array_pad($matches, 8, '');

                // Links whose type is no longer registered keep their saved URL too.
                if ($type === '') {
                    return $prefix . $url . $query . $fragment . '"';
                }

                $ref = '{' . $type . ':' . $id . ($siteId !== '' ? '@' . $siteId : '') . ':url}';
                $currentUrl = $resolved[$ref] ??= Craft::$app->getElements()->parseRefs($ref, $defaultSiteId);

                // Deleted elements retain their last saved URL without the editor marker.
                if ($currentUrl === $ref) {
                    return $prefix . $url . $query . $fragment . '"';
                }

                // Keep custom suffixes, but let the element own its current route
                // parameters (e.g. ?p=news/updated) and any intrinsic fragment.
                if ($query !== '') {
                    $currentUrl = self::_withSavedQuery($currentUrl, Html::decode(ltrim($query, '?')));
                }

                if ($fragment !== '' && !parse_url($currentUrl, PHP_URL_FRAGMENT)) {
                    $currentUrl .= Html::decode($fragment);
                }

                return $prefix . Html::encode($currentUrl) . '"';
            },
            $html,
        );
    }

    /**
     * Add a link's saved parameters to its element's current URL, unless the URL has its own.
     * Parsing them with PHP would rename `filter.size` and drop repeated names.
     */
    private static function _withSavedQuery(string $url, string $query): string
    {
        $name = fn(string $param): string => strtok(urldecode(explode('=', $param, 2)[0]), '[') ?: '';
        [$url, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$path, $currentQuery] = array_pad(explode('?', $url, 2), 2, '');
        $params = array_filter(explode('&', $currentQuery), fn(string $param): bool => $param !== '');
        $currentNames = array_map($name, $params);

        foreach (explode('&', $query) as $param) {
            if ($param !== '' && !in_array($name($param), $currentNames, true)) {
                $params[] = $param;
            }
        }

        return $path . ($params ? '?' . implode('&', $params) : '') . ($fragment !== null ? "#$fragment" : '');
    }

    /** Keep the cell contract as HTML text while enforcing the vocabulary of Table Maker's toolbar options. */
    public static function sanitizeRichText(string $value): string
    {
        return (self::$_richTextPurifier ??= self::_createRichTextPurifier())->purify($value);
    }

    /**
     * The same purifier as `HtmlPurifier::process()` makes. That builds its configuration on every call, which takes
     * several times longer than cleaning a cell.
     */
    private static function _createRichTextPurifier(): BasePurifier
    {
        $config = HTMLPurifier_Config::create([
            'HTML.Allowed' => self::RICH_TEXT_ALLOWED_HTML,
            'Attr.AllowedFrameTargets' => ['_blank'],
            'Attr.AllowedRel' => ['noopener', 'noreferrer'],
            'HTML.TargetNoopener' => true,
            'HTML.TargetNoreferrer' => true,
            'Cache.SerializerPath' => Craft::$app->getRuntimePath(),
            'Cache.SerializerPermissions' => 0775,
        ]);
        $config->autoFinalize = false;
        HtmlPurifier::configure($config);

        return new BasePurifier($config);
    }
}
