import type {
    PkEditableTable,
    PkEditableTableRow,
    PkEditableTableRowMenuItem,
} from '@verbb/plugin-kit-web/components/editable-table/pk-editable-table.js';

import { showDialog } from './dialogLayer.js';
import type { ColumnDefinition } from './types.js';
import { columnTypeHasOptions } from './columnTypeMap.js';
import { DropdownOptionsDialog } from './DropdownOptionsDialog.js';
import { normalizeDropdownOptions } from './options.js';
import { columnTypeChoices, columnSchemaTableColumns, createColumn, defaultColumnType } from './shared.js';
import type { TableMakerSettings } from './types.js';

export interface ColumnsSchemaDialogResult {
    columns: ColumnDefinition[];
}

/**
 * Bulk columns editor in a dialog — the classic BEFORE columns table, off-canvas.
 */
export class ColumnsSchemaDialog {
    private readonly settings: TableMakerSettings;
    private dialog: HTMLElement | null = null;
    private removeDialog: (() => void) | null = null;
    private table: PkEditableTable | null = null;
    private draftRows: PkEditableTableRow[] = [];
    private originalTypes = new Map<string, string>();
    /** Columns that had no alignment on opening. */
    private unaligned = new Set<string>();
    private resolvePromise: ((result: ColumnsSchemaDialogResult | null) => void) | null = null;

    constructor(settings: TableMakerSettings) {
        this.settings = settings;
    }

    open(columns: ColumnDefinition[]): Promise<ColumnsSchemaDialogResult | null> {
        this.close(null);

        return new Promise((resolve) => {
            this.resolvePromise = resolve;
            this.originalTypes = new Map(columns.map((column) => [column._id, column.type]));
            this.unaligned = new Set(columns.filter((column) => !column.align).map((column) => column._id));
            this.draftRows = columns.map((column) => ({
                _id: column._id,
                heading: column.heading,
                width: column.width,
                align: column.align,
                type: column.type || 'singleline',
                options: normalizeDropdownOptions(column.options),
            }));

            if (this.draftRows.length === 0) {
                const blank = createColumn(this.settings);
                this.draftRows = [{ ...blank }];
            }

            this.mount();
        });
    }

    private mount(): void {
        const dialog = document.createElement('pk-dialog');
        dialog.className = 'tm-columns-schema-dialog';
        dialog.setAttribute('label', Craft.t('tablemaker', 'Edit columns'));
        // Backdrop dismiss is intentional (Cancel). Kit light-dismiss already skips
        // closing this dialog when a nested select/menu is top of the dismiss stack.
        dialog.setAttribute('open', '');

        const body = document.createElement('div');
        body.className = 'tm-columns-schema-dialog-body';

        const hint = document.createElement('p');
        hint.className = 'tm-options-dialog-instructions';
        hint.textContent = Craft.t('tablemaker', 'Define the columns your table should have.');
        body.appendChild(hint);

        const table = document.createElement('pk-editable-table') as PkEditableTable;
        table.columns = columnSchemaTableColumns(this.settings);
        table.rows = this.draftRows;
        table.modifyColumn = (row, name, column) => {
            if (name === 'type') {
                return { options: columnTypeChoices(this.settings, String(row.type || 'singleline')) };
            }

            // A blank alignment leaves the column to the site's styles. Only offer it where it's already used.
            if (name === 'align' && this.unaligned.has(String(row._id))) {
                return { options: [{ value: '', label: Craft.t('app', 'Default') }, ...(column.options ?? [])] };
            }

            return null;
        };
        table.allowReorder = true;
        table.addRowLabel = Craft.t('tablemaker', 'Add a column');
        table.newRowDefaults = {
            heading: '',
            width: '',
            align: 'left',
            type: defaultColumnType(this.settings),
            options: [],
        };
        this.applyColumnBounds(table);
        table.getRowMenuItems = (row) => this.rowMenuItems(row);
        table.addEventListener('pk-change', ((event: CustomEvent<{ rows: PkEditableTableRow[] }>) => {
            const next = this.normalizeDraft(event.detail?.rows ?? []);

            // Confirm before dropping a column — cell data for that col is removed on Done (#58).
            if (next.length < this.draftRows.length) {
                const removed = this.draftRows.find(
                    (row) => !next.some((item) => String(item._id) === String(row._id)),
                );
                const heading = String(removed?.heading || '').trim()
                    || Craft.t('tablemaker', 'Untitled column');
                const message = Craft.t(
                    'tablemaker',
                    'Delete column “{heading}”? Cell values in this column will be removed.',
                    { heading },
                );

                if (!window.confirm(message)) {
                    table.rows = this.draftRows;
                    this.applyColumnBounds(table);
                    return;
                }
            }

            this.draftRows = next;
            this.applyColumnBounds(table);
            table.rows = this.draftRows;
        }) as EventListener);
        table.addEventListener('pk-row-menu-select', ((event: CustomEvent<{
            action?: string;
            row?: PkEditableTableRow;
        }>) => {
            if (event.detail?.action === 'edit-options' && event.detail.row) {
                void this.editOptions(event.detail.row);
            }
        }) as EventListener);

        body.appendChild(table);
        this.table = table;
        dialog.appendChild(body);

        const cancel = document.createElement('pk-button');
        cancel.setAttribute('slot', 'footer');
        cancel.setAttribute('type', 'button');
        cancel.textContent = Craft.t('app', 'Cancel');
        cancel.addEventListener('click', () => this.close(null));
        dialog.appendChild(cancel);

        const done = document.createElement('pk-button');
        done.setAttribute('slot', 'footer');
        done.setAttribute('type', 'button');
        done.setAttribute('variant', 'primary');
        done.textContent = Craft.t('app', 'Done');
        done.addEventListener('click', () => {
            const minColumns = this.settings.minColumns ?? 0;
            if (this.draftRows.length < minColumns) {
                window.alert(Craft.t('tablemaker', 'Table must have at least {count} columns.', {
                    count: String(minColumns),
                }));
                return;
            }

            this.close({ columns: this.toDefinitions(this.draftRows) });
        });
        dialog.appendChild(done);

        // Menus / selects inside the panel also fire bubbled `pk-open-change`.
        // Only tear down when *this* dialog closes — not a nested overlay.
        dialog.addEventListener('pk-open-change', ((event: CustomEvent<{ open?: boolean }>) => {
            if (event.target !== dialog || event.detail?.open !== false || !this.resolvePromise) {
                return;
            }

            this.close(null);
        }) as EventListener);

        this.removeDialog = showDialog(dialog);
        this.dialog = dialog;
    }

    /** Toggle add/delete from field min/max column settings (#38). */
    private applyColumnBounds(table: PkEditableTable): void {
        const count = this.draftRows.length;
        const minColumns = this.settings.minColumns ?? 0;
        const maxColumns = this.settings.maxColumns;
        const floor = Math.max(minColumns, 1);

        // Kit enforces the cap mid-paste; allowAdd still gates the Add button / insert menu.
        table.maxRows = maxColumns ?? null;
        table.allowAdd = maxColumns == null || count < maxColumns;
        table.allowDelete = count > floor;
    }

    private rowMenuItems(row: PkEditableTableRow): PkEditableTableRowMenuItem[] | null {
        if (!columnTypeHasOptions(String(row.type))) {
            return null;
        }

        return [{
            label: Craft.t('tablemaker', 'Edit options'),
            action: 'edit-options',
            icon: 'gear',
        }];
    }

    private async editOptions(row: PkEditableTableRow): Promise<void> {
        const dialog = new DropdownOptionsDialog();
        const result = await dialog.open(String(row.heading || ''), row.options);

        if (!result) {
            return;
        }

        this.draftRows = this.draftRows.map((item) => {
            if (String(item._id) !== String(row._id)) {
                return item;
            }

            return { ...item, options: result.options };
        });

        if (this.table) {
            this.table.rows = this.draftRows;
        }
    }

    private normalizeDraft(rows: PkEditableTableRow[]): PkEditableTableRow[] {
        const allowedTypes = Object.keys(this.settings.typeOptions || {});
        const previousTypes = new Map(this.draftRows.map((row) => [String(row._id), row.type]));
        return rows.map((row) => {
            const id = String(row._id);
            let type = String(row.type || 'singleline');
            // Clipboard import can write raw select values. Only grandfather the
            // type this column had on opening, never a newly pasted choice.
            if (allowedTypes.length > 0 && !allowedTypes.includes(type) && this.originalTypes.get(id) !== type) {
                type = String(previousTypes.get(id) || defaultColumnType(this.settings));
            }

            return {
                ...row,
                heading: row.heading ?? '',
                width: row.width ?? '',
                align: row.align || (this.unaligned.has(id) ? '' : 'left'),
                type,
                // Kept for types without options, in case the type is changed back.
                options: normalizeDropdownOptions(row.options),
            };
        });
    }

    private toDefinitions(rows: PkEditableTableRow[]): ColumnDefinition[] {
        const normalized = this.normalizeDraft(rows);

        if (normalized.length === 0) {
            return [createColumn(this.settings)];
        }

        return normalized.map((row) => ({
            _id: String(row._id || nextFallbackId()),
            heading: String(row.heading ?? ''),
            width: String(row.width ?? ''),
            align: String(row.align),
            type: String(row.type || 'singleline'),
            options: normalizeDropdownOptions(row.options),
        }));
    }

    private close(result: ColumnsSchemaDialogResult | null): void {
        const resolve = this.resolvePromise;
        this.resolvePromise = null;

        if (this.dialog) {
            this.removeDialog?.();
            this.removeDialog = null;
            this.dialog = null;
        }

        this.table = null;
        this.draftRows = [];
        this.originalTypes.clear();
        this.unaligned.clear();

        if (resolve) {
            resolve(result);
        }
    }
}

const nextFallbackId = (): string => {
    return `col_${Date.now().toString(36)}`;
};
