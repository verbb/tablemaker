import type { Colspans, ColumnDefinition, TableColumn, TableMakerSettings } from './types.js';
import { columnTypeHasOptions, columnTypeKeepsOptions, columnTypeSettings, craftTypeToPk, isCustomCellType } from './columnTypeMap.js';
import { defaultSelectValue, normalizeDropdownOptions, toPkSelectOptions } from './options.js';
import type {
    PkEditableTableColumn,
    PkEditableTableOption,
    PkEditableTableRow,
} from '@verbb/plugin-kit-web/components/editable-table/pk-editable-table.js';

export const parseJson = <T>(raw: string | null | undefined, fallback: T): T => {
    if (!raw) {
        return fallback;
    }

    try {
        return JSON.parse(raw) as T;
    } catch {
        return fallback;
    }
};

export const isTruthyCell = (value: unknown): boolean => {
    return value === true || value === 1 || value === '1' || value === 'true';
};

/** Keep picker values canonical, including dates pasted in Craft's display format. */
export const normalizeDateForEditor = (value: unknown): string => {
    if (value == null || value === '') {
        return '';
    }

    if (value instanceof Date) {
        if (Number.isNaN(value.getTime())) {
            return '';
        }

        const year = String(value.getFullYear()).padStart(4, '0');
        const month = String(value.getMonth() + 1).padStart(2, '0');
        const day = String(value.getDate()).padStart(2, '0');

        return `${year}-${month}-${day}`;
    }

    const raw = String(value).trim();
    const match = /^(\d{4}-\d{2}-\d{2})/.exec(raw);

    if (match) {
        const [year, month, day] = match[1].split('-').map(Number);
        const date = new Date(0);
        date.setUTCFullYear(year, month - 1, day);

        return year > 0 && date.getUTCFullYear() === year
            && date.getUTCMonth() === month - 1 && date.getUTCDate() === day
            ? match[1]
            : '';
    }

    // Use the inverse of Craft.formatDate so ambiguous dates follow the user's
    // configured order and localized month names retain the host's validation.
    if (typeof Craft !== 'undefined' && Craft.datepickerOptions?.dateFormat
        && typeof jQuery !== 'undefined' && jQuery.datepicker?.parseDate) {
        try {
            return normalizeDateForEditor(jQuery.datepicker.parseDate(
                Craft.datepickerOptions.dateFormat, raw, Craft.datepickerOptions,
            ));
        } catch {
            // The host rejects incomplete dates and invalid calendar days.
        }
    }

    return '';
};

/** The user's Week Start Day in Craft, for pk-date-picker. `auto` follows the language. */
export const craftFirstDayOfWeek = (): string => {
    const day = typeof Craft === 'undefined' ? undefined : Craft.datepickerOptions?.firstDay;

    return ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'][Number(day ?? NaN)] ?? 'auto';
};

/** AM/PM words without the dots, spaces and capitals that differ between apps. */
const normalizeDayPeriod = (value: unknown): string => String(value ?? '').replace(/[\s.\u200e\u200f]/g, '').toLowerCase();

/** pk-time-picker options use `HH:MM` — accept ISO times and times in the user's own format. */
export const normalizeTimeForEditor = (value: unknown): string => {
    if (value == null || value === '') {
        return '';
    }

    if (value instanceof Date) {
        if (Number.isNaN(value.getTime())) {
            return '';
        }

        const hours = String(value.getHours()).padStart(2, '0');
        const minutes = String(value.getMinutes()).padStart(2, '0');

        return `${hours}:${minutes}`;
    }

    const raw = String(value).trim();
    const isoTime = /T(\d{2}):(\d{2})/.exec(raw);

    if (isoTime) {
        return `${isoTime[1]}:${isoTime[2]}`;
    }

    // Craft's PHP-style format, such as `g:i A`, `H.i` or `H \h i`, without its escaped letters.
    const options = typeof Craft !== 'undefined' ? Craft.timepickerOptions : undefined;
    const format = String(options?.timeFormat ?? '');
    const separator = (/[GHgh](.*?)i/.exec(format)?.[1] ?? ':').replace(/\\/g, '').trim();
    const ownSeparator = separator.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') || ':';
    const separators = `(?::|${ownSeparator})`;
    // Text such as `24.12.2026` carries on after the minutes, so it isn't a time.
    const notMore = ownSeparator === ':' ? '(?!\\d)' : `(?!(?:${ownSeparator})?\\d)`;
    const clockTime = new RegExp(
        `^(\\D*)(\\d{1,2})\\s*${separators}\\s*(\\d{2})(?:${separators}\\d{2})?${notMore}([^]*)$`, 'i',
    ).exec(raw);

    if (!clockTime) {
        return '';
    }

    const [, before, hour, minute, after] = clockTime;
    const hours = Number(hour);
    const is12Hour = /[gh]/.test(format.replace(/\\./g, ''));
    // On a 12-hour clock, more text can follow the word, as in `9:30 AM EST`.
    const firstWord = is12Hour ? after.trim().split(/[^\p{L}\p{M}.]+/u)[0] : '';
    const periods = (normalizeDayPeriod(before) ? [before] : [after, firstWord]).map((word) => normalizeDayPeriod(word));
    const isPeriod = (names: unknown[]) => periods.some((word) => word && names.some((name) => normalizeDayPeriod(name) === word));
    const isAm = isPeriod(['am', options?.lang?.am]);
    const isPm = isPeriod(['pm', options?.lang?.pm]);

    // Spreadsheet/Craft text can use a 12-hour clock; keep its meridiem before
    // converting to the canonical 24-hour value submitted by the editor.
    if (isAm || isPm) {
        if (hours < 1 || hours > 12 || Number(minute) > 59) {
            return '';
        }

        return `${String(hours % 12 + (isPm ? 12 : 0)).padStart(2, '0')}:${minute}`;
    }

    // For users with a 12-hour clock, an unknown word could mean either half of the day.
    if (normalizeDayPeriod(before) || (is12Hour && hours <= 12 && /^\p{L}/u.test(periods[0]))) {
        return '';
    }

    return `${hour.padStart(2, '0')}:${minute}`;
};

export const ensurePrefixedKey = (id: string | undefined, prefix: string, used: Set<string>, reserved = used): string => {
    if (id && id.startsWith(prefix) && /^\d+$/.test(id.slice(prefix.length)) && !used.has(id)) {
        used.add(id);
        return id;
    }

    let index = 0;

    while (used.has(`${prefix}${index}`) || reserved.has(`${prefix}${index}`)) {
        index += 1;
    }

    const key = `${prefix}${index}`;
    used.add(key);

    return key;
};

export const nextInternalId = (prefix: string): string => {
    return `${prefix}_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 7)}`;
};

export const defaultColumnType = (settings: Pick<TableMakerSettings, 'typeOptions'>): string => {
    const types = Object.keys(settings.typeOptions || {});
    return types.includes('singleline') ? 'singleline' : (types[0] || 'singleline');
};

/** Keep an existing type selectable only on its own column after choices are restricted. */
export const columnTypeChoices = (settings: TableMakerSettings, currentType?: string): PkEditableTableOption[] => {
    const choices = toPkSelectOptions(settings.typeOptions || {});
    if (currentType && !choices.some((option) => option.value === currentType)) {
        choices.push({ value: currentType, label: settings.typeLabels?.[currentType] || currentType });
    }
    return choices;
};

export const createColumn = (settings: Pick<TableMakerSettings, 'typeOptions'> = {}): ColumnDefinition => ({
    _id: nextInternalId('col'),
    heading: '',
    width: '',
    align: 'left',
    type: defaultColumnType(settings),
    options: [],
});

export const seedColumns = (settings: TableMakerSettings): ColumnDefinition[] => {
    const columns = settings.columns || {};
    const keys = Object.keys(columns);

    if (keys.length === 0) {
        return [createColumn(settings)];
    }

    return keys.map((key) => {
        const col = columns[key] || {};

        return {
            _id: key,
            heading: String(col.heading ?? ''),
            width: String(col.width ?? ''),
            align: String(col.align ?? ''),
            type: String(col.type || 'singleline'),
            options: normalizeDropdownOptions(col.options),
        };
    });
};

/** Whether a native number input can show a value. It shows anything else as blank. */
export const isNumberInputValue = (value: unknown): boolean => value == null || value === ''
    || (/^-?(\d+|\d*\.\d+)(e[+-]?\d+)?$/i.test(String(value)) && Number.isFinite(Number(value)));

/**
 * Read a typed number written in the user's format, such as `1,234.50` or `$45`.
 * Plain numbers keep their exact digits, and anything unclear is left for the
 * server to refuse.
 */
export const parseTypedNumber = (value: unknown, { decimal = '.', thousands = ',' }: { decimal?: string; thousands?: string } = {}): unknown => {
    const text = String(value ?? '').trim();
    const escape = (symbol: string): string => symbol.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const number = text
        .replace(/\u2212/g, '-')
        .replace(/^([-+]?)\p{Sc}\s*/u, '$1')
        .replace(/\s*\p{Sc}$/u, '');

    // A saved number is always shown with a point, so `1.234` can't mean 1234 in any language.
    if (/^[-+]?(\d+\.?\d*|\.\d+)(e[-+]?\d+)?$/i.test(number)) {
        // With a symbol it was typed, not saved, so `€1.234` could be either.
        const unclear = thousands === '.' && /^[-+]?[1-9]\d{0,2}\.\d{3}$/.test(number);

        return number === text || unclear ? value : number;
    }

    const group = `(${escape(thousands)}|[\\s'’])`;
    const match = number.match(new RegExp(
        `^([-+]?)(\\d+|[1-9]\\d{0,2}${group}(?:\\d{2,3}\\3)*\\d{3})(?:${escape(decimal)}(\\d+))?$`,
    ));

    if (!match) {
        return value;
    }

    return `${match[1].replace('+', '')}${match[2].replace(/\D/g, '')}${match[4] ? `.${match[4]}` : ''}`;
};

/** Mirrors the PHP column types' editor values, so the submitted blob only changes with edits. */
export const normalizeCellForEditor = (type: string | undefined, value: unknown): unknown => {
    const input = columnTypeSettings(type)?.input;

    if (input === 'checkbox' || input === 'lightswitch') {
        return isTruthyCell(value);
    }

    if (input === 'date') {
        return normalizeDateForEditor(value);
    }

    if (input === 'time') {
        return normalizeTimeForEditor(value);
    }

    // Custom cell editors can hold structured values, and unregistered types keep theirs.
    if (isCustomCellType(type)) {
        return value == null ? '' : value;
    }

    // Date/time picker payloads (objects) on the wrong column type → blank, not "[object Object]".
    if (value == null || typeof value === 'object') {
        return '';
    }

    // A column changed from Checkbox or Lightswitch holds booleans → `1` or blank, not "true" or "false".
    // Dropdowns keep them, as they match options with the values `true` and `false`.
    if (typeof value === 'boolean' && input !== 'select') {
        return value ? '1' : '';
    }

    return value;
};

export const defaultCellValue = (column: ColumnDefinition | undefined): unknown => {
    const type = column?.type || 'singleline';
    const defaultValue = columnTypeSettings(type)?.defaultValue ?? '';

    // A type's own default comes first. Without one, start with the default or first option.
    if (defaultValue === '' && columnTypeHasOptions(type)) {
        return defaultSelectValue(column?.options);
    }

    return defaultValue;
};

export const seedContentRows = (
    settings: TableMakerSettings,
    columns: ColumnDefinition[],
): PkEditableTableRow[] => {
    const rows = settings.rows || {};
    const keys = Object.keys(rows);
    const colKeys = columns.map((column) => column._id);
    const minRows = settings.minRows ?? 0;

    const buildBlank = (id: string): PkEditableTableRow => {
        const cells: Record<string, unknown> = {};
        for (const colKey of colKeys) {
            cells[colKey] = defaultCellValue(columns.find((item) => item._id === colKey));
        }

        return { _id: id, ...cells };
    };

    let seeded: PkEditableTableRow[];

    if (keys.length === 0) {
        // No stored rows ⇒ start empty; pad below only when minRows > 0.
        seeded = [];
    } else {
        seeded = keys.map((key) => {
            const source = rows[key] || {};
            const next: PkEditableTableRow = { _id: key };

            for (const colKey of colKeys) {
                const column = columns.find((item) => item._id === colKey);
                next[colKey] = normalizeCellForEditor(column?.type, source[colKey]);
            }

            return next;
        });
    }

    // Pad to minRows so new/empty values match field settings (#38).
    let padIndex = 0;
    while (seeded.length < minRows) {
        while (seeded.some((row) => String(row._id) === `row${padIndex}`)) {
            padIndex += 1;
        }
        seeded.push(buildBlank(`row${padIndex}`));
        padIndex += 1;
    }

    return seeded;
};

export const contentSchemaColumns = (
    columns: ColumnDefinition[],
    ckeditorAvailable = false,
): PkEditableTableColumn[] => {
    return columns.map((column) => {
        const next: PkEditableTableColumn = {
            name: column._id,
            label: column.heading.trim() || '\u00a0',
            type: column.type === 'richtext' && ckeditorAvailable
                ? 'custom'
                : craftTypeToPk(column.type),
        };

        if (column.width) {
            next.width = column.width;
        }

        const typeSettings = columnTypeSettings(column.type);

        if (typeSettings?.hasOptions) {
            next.options = toPkSelectOptions(column.options);
        }

        if (typeSettings?.input === 'checkbox' || typeSettings?.input === 'lightswitch') {
            next.thin = true;
        }

        // Visual weight for row-heading columns (still editable text, not kit static heading).
        if (typeSettings?.isRowHeading) {
            next.class = 'tm-row-heading';
        }

        return next;
    });
};

export const contentNewRowDefaults = (columns: ColumnDefinition[]): Record<string, unknown> => {
    const defaults: Record<string, unknown> = {};

    for (const column of columns) {
        defaults[column._id] = defaultCellValue(column);
    }

    return defaults;
};

export const reconstructContentRows = (
    columns: ColumnDefinition[],
    contentRows: PkEditableTableRow[],
): PkEditableTableRow[] => {
    const colKeys = columns.map((column) => column._id);
    const remapped = contentRows.map((row) => {
        const next: PkEditableTableRow = { _id: row._id };

        for (const colKey of colKeys) {
            const column = columns.find((item) => item._id === colKey);

            if (Object.prototype.hasOwnProperty.call(row, colKey)) {
                next[colKey] = normalizeCellForEditor(column?.type, row[colKey]);
            } else {
                next[colKey] = defaultCellValue(column);
            }
        }

        return next;
    });

    if (remapped.length > 0) {
        return remapped;
    }

    // Schema Done with no content rows — stay empty (don't force a phantom row).
    return [];
};

const parseSpan = (value: unknown): number => {
    if (typeof value === 'number') {
        return Number.isInteger(value) ? value : 0;
    }

    return typeof value === 'string' && /^\s*\d+\s*$/.test(value) ? Number(value) : 0;
};

/**
 * Resolve one row's spans for every column, matching `TableValue::rowColspans()`:
 * the span for a cell that starts one, `0` for a covered cell and `1` otherwise.
 * Spans count forward from their first column and stop at the end of the row.
 */
export const resolveRowColspans = (columnIds: string[], rowSpans: unknown): Record<string, number> => {
    const resolved: Record<string, number> = {};
    const spans = rowSpans && typeof rowSpans === 'object' ? rowSpans as Record<string, unknown> : {};
    let coveredUntil = -1;

    columnIds.forEach((columnId, index) => {
        if (index <= coveredUntil) {
            resolved[columnId] = 0;
            return;
        }

        const span = Math.min(parseSpan(spans[columnId]), columnIds.length - index);

        if (span < 2) {
            resolved[columnId] = 1;
            return;
        }

        resolved[columnId] = span;
        coveredUntil = index + span - 1;
    });

    return resolved;
};

/** Keep only valid spans of 2 or more, on rows and columns that still exist. */
export const normalizeColspans = (colspans: unknown, columnIds: string[], rowIds: string[]): Colspans => {
    const out: Colspans = {};

    if (!colspans || typeof colspans !== 'object' || columnIds.length < 2) {
        return out;
    }

    for (const rowId of rowIds) {
        const rowSpans = (colspans as Record<string, unknown>)[rowId];

        if (!rowSpans || typeof rowSpans !== 'object') {
            continue;
        }

        const kept = Object.entries(resolveRowColspans(columnIds, rowSpans))
            .filter(([, span]) => span > 1);

        if (kept.length > 0) {
            out[rowId] = Object.fromEntries(kept);
        }
    }

    return out;
};

/**
 * Carry spans across a column schema change. A span keeps its first column and
 * shrinks to the columns it already covered that still follow it, so inserting,
 * deleting or reordering columns never makes a span cover a different column.
 */
export const remapColspans = (colspans: Colspans, previousColumnIds: string[], columnIds: string[]): Colspans => {
    const remapped: Record<string, Record<string, number>> = {};

    for (const [rowId, rowSpans] of Object.entries(colspans)) {
        const resolved = resolveRowColspans(previousColumnIds, rowSpans);

        for (const [columnId, span] of Object.entries(resolved)) {
            if (span < 2) {
                continue;
            }

            const start = previousColumnIds.indexOf(columnId);
            const covered = new Set(previousColumnIds.slice(start + 1, start + span));
            const nextStart = columnIds.indexOf(columnId);

            if (nextStart === -1) {
                continue;
            }

            let nextSpan = 1;

            while (nextStart + nextSpan < columnIds.length && covered.has(columnIds[nextStart + nextSpan])) {
                nextSpan += 1;
            }

            if (nextSpan > 1) {
                remapped[rowId] = { ...remapped[rowId], [columnId]: nextSpan };
            }
        }
    }

    return normalizeColspans(remapped, columnIds, Object.keys(remapped));
};

/** Whether a cell is hidden inside an earlier cell's span. */
export const isCoveredCell = (colspans: Colspans, columnIds: string[], rowId: string, columnId: string): boolean => {
    const rowSpans = colspans[rowId];

    return Boolean(rowSpans) && resolveRowColspans(columnIds, rowSpans)[columnId] === 0;
};

const emptyCellValue = (column: ColumnDefinition): unknown => {
    return column.type === 'checkbox' || column.type === 'lightswitch' ? false : '';
};

/** Clear covered cells, matching the server, so unmerging doesn't reveal stale content. */
export const clearCoveredCells = (
    columns: ColumnDefinition[],
    contentRows: PkEditableTableRow[],
    colspans: Colspans,
): PkEditableTableRow[] => {
    const columnIds = columns.map((column) => column._id);

    return contentRows.map((row) => {
        const rowSpans = colspans[String(row._id)];

        if (!rowSpans) {
            return row;
        }

        const resolved = resolveRowColspans(columnIds, rowSpans);
        const next: PkEditableTableRow = { ...row };

        for (const column of columns) {
            if (resolved[column._id] === 0) {
                next[column._id] = emptyCellValue(column);
            }
        }

        return next;
    });
};

export const serializeValueBlob = (
    columns: ColumnDefinition[],
    contentRows: PkEditableTableRow[],
    settings: TableMakerSettings,
    caption = '',
    colspans: Colspans = {},
): string => {
    const outColumns: Record<string, TableColumn> = {};
    const usedColKeys = new Set<string>();
    // Inserted items can precede existing IDs; keep those identities available
    // until their original column/row is serialized.
    const reservedColKeys = new Set(columns.map((column) => column._id));
    const colKeyById = new Map<string, string>();

    for (const column of columns) {
        const key = ensurePrefixedKey(column._id, 'col', usedColKeys, reservedColKeys);
        colKeyById.set(column._id, key);

        const craftType = column.type || 'singleline';
        const next: TableColumn = {
            heading: column.heading,
            type: craftType,
        };

        // Preserve formatting even when the corresponding editor controls are hidden.
        next.width = column.width;
        next.align = column.align;

        const options = normalizeDropdownOptions(column.options);

        if (columnTypeKeepsOptions(craftType, options)) {
            next.options = options;
        }

        outColumns[key] = next;
    }

    const outRows: Record<string, Record<string, unknown>> = {};
    const outColspans: Colspans = {};
    const usedRowKeys = new Set<string>();
    const reservedRowKeys = new Set(contentRows.map((row) => String(row._id)));
    const columnIds = columns.map((column) => column._id);

    for (const row of contentRows) {
        const rowKey = ensurePrefixedKey(String(row._id), 'row', usedRowKeys, reservedRowKeys);
        const cells: Record<string, unknown> = {};
        const rowSpans = colspans[String(row._id)];
        const resolvedSpans = rowSpans ? resolveRowColspans(columnIds, rowSpans) : null;

        for (const column of columns) {
            const colKey = colKeyById.get(column._id) || column._id;
            const span = resolvedSpans?.[column._id] ?? 1;

            if (span > 1) {
                outColspans[rowKey] = { ...outColspans[rowKey], [colKey]: span };
            }

            // Pasted content can land in hidden cells, so clear them as the server does.
            // Otherwise never JSON-serialize leftover Date/object cells into the hidden
            // blob, except for custom cells that own structured values.
            cells[colKey] = span === 0
                ? emptyCellValue(column)
                : normalizeCellForEditor(column.type, row[column._id]);
        }

        outRows[rowKey] = cells;
    }

    const payload: Record<string, unknown> = {
        columns: outColumns,
        rows: outRows,
    };

    // Only present when used, so the blob for a table without spans is unchanged (#63).
    if (Object.keys(outColspans).length > 0) {
        payload.colspans = outColspans;
    }

    const trimmedCaption = String(caption ?? '').trim();
    if (trimmedCaption !== '') {
        payload.caption = trimmedCaption;
    }

    return JSON.stringify(payload);
};

export const columnSchemaTableColumns = (settings: TableMakerSettings): PkEditableTableColumn[] => {
    const columns: PkEditableTableColumn[] = [
        {
            name: 'heading',
            label: Craft.t('tablemaker', 'Heading'),
            type: 'text',
        },
    ];

    if (settings.enableWidthColumn) {
        columns.push({
            name: 'width',
            label: Craft.t('tablemaker', 'Width'),
            type: 'text',
            width: '70px',
        });
    }

    if (settings.enableAlignmentColumn) {
        columns.push({
            name: 'align',
            label: Craft.t('tablemaker', 'Alignment'),
            type: 'select',
            thin: true,
            options: [
                { value: 'left', label: Craft.t('tablemaker', 'Left') },
                { value: 'center', label: Craft.t('tablemaker', 'Center') },
                { value: 'right', label: Craft.t('tablemaker', 'Right') },
            ],
        });
    }

    columns.push({
        name: 'type',
        label: Craft.t('tablemaker', 'Type'),
        type: 'select',
        thin: true,
        options: columnTypeChoices(settings),
    });

    return columns;
};

/**
 * Keep a control as the field set it up when the browser goes back to the page. These controls have
 * no name, so the browser could give one the rows of another table, or of an older visit.
 */
export const ignoreRestoredState = (control: HTMLElement): void => {
    // Plugin Kit's form controls call this with what the browser saved.
    Object.assign(control, { restoreFormState: () => undefined });
};
