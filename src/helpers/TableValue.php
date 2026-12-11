<?php
namespace verbb\tablemaker\helpers;

use verbb\tablemaker\fields\TableMakerField;
use verbb\tablemaker\models\TableMakerData;

use Craft;
use craft\fields\data\ColorData;
use craft\helpers\DateTimeHelper;
use craft\helpers\Html;
use craft\helpers\HtmlPurifier;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\validators\ColorValidator;
use craft\validators\UrlValidator;

use yii\validators\EmailValidator;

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

        $columnKeys = [];
        $submittedColumns = $value['columns'] ?? [];
        $columns = self::canonicalizeColumns(self::_restoreOrder($submittedColumns, $value['columnOrder'] ?? null), $columnKeys);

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
        $rows = self::canonicalizeRows(self::_restoreOrder($value['rows'] ?? [], $value['rowOrder'] ?? null), $columns, $fromRequest || $legacy || $jsonEncoded, $columnKeys, $jsonEncoded, $rowKeys);
        $caption = self::normalizeCaption($value['caption'] ?? '');

        // Spans follow the submitted row/column keys, so keyed CP values and
        // positional GraphQL lists both resolve to the canonical IDs (#63).
        $colspans = self::normalizeColspans($value['colspans'] ?? null, $columns, $rows, $columnKeys, $rowKeys);
        $rows = self::clearCoveredCells($columns, $rows, $colspans);

        return new TableMakerData($columns, $rows, $caption, $colspans);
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

            if ($type === 'select') {
                $next['options'] = self::normalizeOptions($column['options'] ?? []);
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

                $type = self::normalizeType($column['type'] ?? 'singleline');
                $align = self::normalizeAlignment($column['align'] ?? '');
                $alignAttr = $align !== ''
                    ? ' align="' . $align . '" style="text-align: ' . $align . ';"'
                    : '';
                $spanAttr = $span > 1 ? ' colspan="' . $span . '"' : '';
                $cellHtml = self::renderCellHtml($type, $row[$colId] ?? null, $siteId);

                // Craft Table “Row heading” parity — body cell as <th scope="row"> (#6).
                if ($type === 'heading') {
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

    public static function normalizeAlignment(mixed $align): string
    {
        $align = strtolower((string)$align);

        return in_array($align, ['left', 'center', 'right'], true) ? $align : '';
    }

    /**
     * Coerce a cell for in-memory / CP use. Display-only transforms (nl2br) stay
     * in renderCellHtml — not here — so saved content is not mutated.
     */
    public static function normalizeCell(string $type, mixed $value, bool $fromRequest = false): mixed
    {
        $type = self::normalizeType($type);

        if (is_array($value) && !in_array($type, ['date', 'time'], true)) {
            // Drifted date/time picker payloads on non-date columns, etc.
            return in_array($type, ['checkbox', 'lightswitch'], true) ? false : '';
        }

        switch ($type) {
            case 'checkbox':
            case 'lightswitch':
                return $value === true || $value === 1 || $value === '1' || $value === 'true';

            case 'color':
                if ($value instanceof ColorData) {
                    return (string)$value;
                }

                if (!$value || $value === '#') {
                    return null;
                }

                $value = strtolower((string)$value);

                if ($value[0] !== '#') {
                    $value = '#' . $value;
                }

                if (strlen($value) === 4) {
                    $value = '#' . $value[1] . $value[1] . $value[2] . $value[2] . $value[3] . $value[3];
                }

                return (string)(new ColorData($value));

            case 'date':
            case 'time':
                if ($value === null || $value === '') {
                    return null;
                }

                if ($type === 'date' && is_string($value)
                    && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($value), $parts)
                    && !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
                    return null;
                }

                if ($type === 'time' && is_string($value)
                    && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($value))) {
                    // A time-only cell has no date to resolve through a DST transition.
                    return trim($value);
                }

                // Canonical CP/storage forms match pk-date-picker (Y-m-d) and
                // pk-time-picker (H:i). Full ISO8601 from older saves is accepted
                // on read so column edits no longer wipe or NaN-corrupt cells (#54).
                // These are wall values, not instants; converting time zones before
                // dropping the zone changes legacy values and drifts on every save.
                // Parse unzoned values in UTC so skipped local dates/hours cannot roll over.
                $dateTime = DateTimeHelper::toDateTime($value, false, false);

                if (!$dateTime) {
                    return null;
                }

                return $type === 'date'
                    ? $dateTime->format('Y-m-d')
                    : $dateTime->format('H:i');

            case 'number':
                if ($value === null || $value === '') {
                    return null;
                }

                if (is_string($value)) {
                    $value = trim($value);

                    if ($value === '') {
                        return null;
                    }

                    // Keep exact digits across PHP, JSON and the browser. Native
                    // number inputs omit a leading plus and a trailing decimal point.
                    if (is_numeric($value)) {
                        $value = ltrim($value, '+');
                        $value = preg_replace('/\.(?=[eE]|$)/', '', $value) ?? $value;
                    }

                    return $value;
                }

                if ((is_int($value) && ($value > 9007199254740991 || $value < -9007199254740991))
                    || (is_float($value) && !is_finite($value))) {
                    return (string)$value;
                }

                return $value;

            case 'select':
                // Dropdown values are escaped on storage too; decode without trimming
                // so the saved value still matches the option's exact identifier.
                return is_string($value) && !$fromRequest
                    ? StringHelper::unescapeShortcodes(StringHelper::shortcodesToEmoji($value))
                    : $value;

            case 'heading':
            case 'singleline':
            case 'multiline':
            case 'email':
            case 'url':
                if ($value === null) {
                    return null;
                }

                $value = (string)$value;

                if (!$fromRequest) {
                    $value = StringHelper::unescapeShortcodes(StringHelper::shortcodesToEmoji($value));
                }

                // StringHelper::convertLineBreaks requires Craft 5.9; retain the
                // same Unicode normalization on the supported Craft 5.6 baseline.
                $value = preg_replace('/\R/u', "\n", $value) ?? $value;

                return $type === 'multiline' ? $value : trim($value);

            case 'richtext':
                if ($value === null) {
                    return null;
                }

                return self::sanitizeRichText((string)$value);
        }

        return $value;
    }

    public static function serializeCell(string $type, mixed $value): mixed
    {
        $type = self::normalizeType($type);
        $value = self::normalizeCell($type, $value, true);

        // Explicit JSON string encoding preserves literal shortcodes/backslashes
        // and every Unicode character, including on databases without mb4 support.
        return is_string($value) ? Json::encode($value, 0) : $value;
    }

    public static function validateCell(string $type, mixed $value, ?string &$error = null): bool
    {
        $type = self::normalizeType($type);
        $value = self::normalizeCell($type, $value, true);

        if ($value === null || $value === '') {
            return true;
        }

        switch ($type) {
            case 'number':
                if (!is_numeric($value) || !is_finite((float)$value)) {
                    $error = Craft::t('tablemaker', 'Number cells must contain a finite number.');

                    return false;
                }

                return true;
            case 'color':
                if ($value instanceof ColorData) {
                    $value = $value->getHex();
                }

                $validator = new ColorValidator();

                break;
            case 'url':
                $validator = new UrlValidator();

                break;
            case 'email':
                $validator = new EmailValidator();

                break;
            default:
                return true;
        }

        $validator->message = str_replace('{attribute}', '{value}', (string)$validator->message);

        return $validator->validate($value, $error);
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
                $cell = $row[$colId] ?? null;

                if (is_scalar($cell) && (string)$cell !== '' && !is_bool($cell)) {
                    $text = self::_stringifyCell($cell);
                    $parts[] = self::normalizeType($column['type'] ?? 'singleline') === 'richtext'
                        ? trim(Html::decode(strip_tags($text)))
                        : $text;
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
        $colIds = array_keys($columns);
        $out = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $line = [];

            foreach ($colIds as $colId) {
                $type = self::normalizeType($columns[$colId]['type'] ?? 'singleline');
                $cell = $row[$colId] ?? null;

                if (in_array($type, ['date', 'time'], true)) {
                    if ($cell instanceof \DateTimeInterface) {
                        $cell = $type === 'date' ? $cell->format('Y-m-d') : $cell->format('H:i');
                    } elseif ($cell !== null && $cell !== '') {
                        // Already canonical Y-m-d / H:i (or legacy ISO) — keep as string.
                        $cell = (string)$cell;
                    } else {
                        $cell = null;
                    }
                } elseif (is_bool($cell)) {
                    $cell = $cell ? '1' : '';
                } elseif (is_array($cell)) {
                    $cell = '';
                } elseif ($cell !== null) {
                    $cell = self::_stringifyCell($cell);
                }

                $line[] = $cell;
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

                if ($fallback !== 'select') {
                    unset($column['options']);
                }

                $columns[$colId] = $column;
            }
        }

        return $columns;
    }

    private static function _stringifyCell(mixed $value): string
    {
        // PHP's display precision can truncate native decimals that storage
        // preserves. Use the same round-trippable spelling as JSON persistence.
        return is_float($value) && is_finite($value) ? Json::encode($value) : (string)$value;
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

            if ($type === 'select') {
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
    private static function canonicalizeRows(mixed $rows, array $columns, bool $fromRequest, array $columnKeys, bool $jsonEncoded = false, array &$rowKeys = []): array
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

    private static function renderCellHtml(string $type, mixed $value, ?int $siteId = null): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (is_array($value)) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        $string = self::_stringifyCell($value);

        if ($type === 'multiline') {
            // Encode first so nl2br only injects safe <br> tags.
            return nl2br(Html::encode($string), false);
        }

        if ($type === 'richtext') {
            $html = self::sanitizeRichText($string);
            $html = self::_resolveRichTextLinkRefs($html, $siteId);
            $html = Craft::$app->getElements()->parseRefs($html, $siteId);

            // Reference attributes are dynamic content, so enforce the same
            // rich-text policy after Craft has inserted their current values.
            $html = self::sanitizeRichText($html);

            return $html;
        }

        return Html::encode($string);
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

    /**
     * CraftLink's URL fragments are not ref tags. Convert them only for output
     * so saved cells keep their stable IDs after URI changes.
     */
    private static function _resolveRichTextLinkRefs(string $html, ?int $defaultSiteId): string
    {
        $resolved = [];
        $refHandles = array_map(fn(string $refHandle) => preg_quote($refHandle, '/'), array_keys(TableMakerField::richTextLinkElementTypes()));

        if ($refHandles === []) {
            return $html;
        }

        // Purification has normalized attribute quotes. Match anchor attributes
        // only, leaving reference-like text in prose and code samples untouched.
        return preg_replace_callback(
            '/(<a\b[^>]*?\shref=")([^"?#{}]*)(\?[^"#{}]*)?(#[^"#{}]*)?(?:#|%23)(' . implode('|', $refHandles) . '):(\d+)(?:@(\d+))?(?::url)?"/',
            function(array $matches) use ($defaultSiteId, &$resolved): string {
                [, $prefix, $url, $query, $fragment, $type, $id, $siteId] = array_pad($matches, 8, '');
                $ref = '{' . $type . ':' . $id . ($siteId !== '' ? '@' . $siteId : '') . ':url}';
                $currentUrl = $resolved[$ref] ??= Craft::$app->getElements()->parseRefs($ref, $defaultSiteId);

                // Deleted elements retain their last saved URL without the editor marker.
                if ($currentUrl === $ref) {
                    return $prefix . $url . $query . $fragment . '"';
                }

                // Keep custom suffixes, but let the element own its current route
                // parameters (e.g. ?p=news/updated) and any intrinsic fragment.
                if ($query !== '') {
                    $currentQuery = parse_url($currentUrl, PHP_URL_QUERY);
                    $currentUrl = UrlHelper::urlWithParams($currentUrl, Html::decode(ltrim($query, '?')));

                    if ($currentQuery) {
                        $currentUrl = UrlHelper::urlWithParams($currentUrl, $currentQuery);
                    }
                }

                if ($fragment !== '' && !parse_url($currentUrl, PHP_URL_FRAGMENT)) {
                    $currentUrl .= Html::decode($fragment);
                }

                return $prefix . Html::encode($currentUrl) . '"';
            },
            $html,
        );
    }

    /** Keep the cell contract as HTML text while enforcing the vocabulary of Table Maker's toolbar options. */
    private static function sanitizeRichText(string $value): string
    {
        return HtmlPurifier::process($value, [
            'HTML.Allowed' => self::RICH_TEXT_ALLOWED_HTML,
            'Attr.AllowedFrameTargets' => ['_blank'],
            'Attr.AllowedRel' => ['noopener', 'noreferrer'],
            'HTML.TargetNoopener' => true,
            'HTML.TargetNoreferrer' => true,
        ]);
    }
}
