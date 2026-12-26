import type { PkEditableTableColumnType } from '@verbb/plugin-kit-web/components/editable-table/pk-editable-table.js';

/** How the control panel edits a column type, as described by its PHP class. */
export interface ColumnTypeSettings {
    /** `pk-editable-table` cell type, or `custom` for a JavaScript cell editor. */
    input: string;
    hasOptions?: boolean;
    isRowHeading?: boolean;
    defaultValue?: unknown;
}

/**
 * Built-in types, used until the field input passes the server's registry. They
 * match the built-in PHP column type classes.
 */
const BUILT_IN_TYPES: Record<string, ColumnTypeSettings> = {
    checkbox: { input: 'checkbox', defaultValue: false },
    color: { input: 'color' },
    date: { input: 'date' },
    select: { input: 'select', hasOptions: true },
    email: { input: 'email' },
    // Row heading stays editable text in the CP; HTML output uses <th scope="row">.
    heading: { input: 'text', isRowHeading: true },
    lightswitch: { input: 'lightswitch', defaultValue: false },
    multiline: { input: 'textarea' },
    number: { input: 'number' },
    // Raw HTML textarea fallback when the optional CKEditor provider is unavailable.
    richtext: { input: 'textarea' },
    singleline: { input: 'text' },
    time: { input: 'time' },
    url: { input: 'url' },
};

// Column types are registered once per Craft request, so every field input on a
// page shares the same server settings.
const serverTypes: Record<string, ColumnTypeSettings> = {};

const PK_TO_CRAFT: Record<string, string> = {
    checkbox: 'checkbox',
    color: 'color',
    date: 'date',
    select: 'select',
    email: 'email',
    lightswitch: 'lightswitch',
    textarea: 'multiline',
    number: 'number',
    // A raw textarea cannot infer rich text; schema definitions retain this type explicitly.
    text: 'singleline',
    time: 'time',
    url: 'url',
};

export const registerServerColumnTypes = (types: Record<string, ColumnTypeSettings> | undefined): void => {
    Object.assign(serverTypes, types || {});
};

/** Settings for a registered type, or `null` when its type is no longer registered. */
export const columnTypeSettings = (type: string | undefined): ColumnTypeSettings | null => {
    const handle = type || 'singleline';

    return serverTypes[handle] ?? BUILT_IN_TYPES[handle] ?? null;
};

/**
 * Columns edited through a light-DOM cell: JavaScript-registered editors, and
 * the read-only cell that keeps values of unregistered types intact.
 */
export const isCustomCellType = (type: string | undefined): boolean => {
    const settings = columnTypeSettings(type);

    return !settings || settings.input === 'custom';
};

export const columnTypeHasOptions = (type: string | undefined): boolean => {
    return Boolean(columnTypeSettings(type)?.hasOptions);
};

/** Types whose saved options are submitted: those with options, and unregistered types that had some. */
export const columnTypeKeepsOptions = (type: string | undefined, options: unknown[]): boolean => {
    return columnTypeHasOptions(type) || (!columnTypeSettings(type) && options.length > 0);
};

export const craftTypeToPk = (type: string | undefined): PkEditableTableColumnType => {
    return isCustomCellType(type) ? 'custom' : (columnTypeSettings(type)?.input || 'text') as PkEditableTableColumnType;
};

export const pkTypeToCraft = (type: string | undefined): string => {
    return PK_TO_CRAFT[type || ''] || 'singleline';
};
