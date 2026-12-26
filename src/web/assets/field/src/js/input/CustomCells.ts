import {
    getCustomCellSlotName,
    type PkEditableTableRow,
} from '@verbb/plugin-kit-web/components/editable-table/pk-editable-table.js';

import { columnTypeHasOptions, isCustomCellType } from './columnTypeMap.js';
import {
    getColumnTypeDefinition,
    onColumnTypeRegistered,
    type TableMakerCellContext,
    type TableMakerColumnTypeDefinition,
} from './customColumnTypes.js';
import { normalizeCellForEditor } from './shared.js';
import type { ColumnDefinition } from './types.js';

interface CustomCell {
    wrapper: HTMLElement;
    element: HTMLElement | null;
    /** Whether the definition rendered `element`, rather than the read-only fallback. */
    rendered: boolean;
    definition: TableMakerColumnTypeDefinition | null;
    columnKey: string;
    valueKey: string;
    disabled: boolean;
}

interface SyncState {
    table: HTMLElement;
    columns: ColumnDefinition[];
    rows: PkEditableTableRow[];
    disabled: boolean;
    isCovered: (rowId: string, columnId: string) => boolean;
}

/** Far more passes than editors need to settle, but few enough not to hang the page. */
const MAX_SYNC_PASSES = 10;

/** Compare cell values by content, so a rebuilt row object doesn't re-render its editor. */
const valueKey = (value: unknown): string => {
    try {
        return JSON.stringify(value) ?? '';
    } catch {
        return String(value);
    }
};

const previewText = (value: unknown): string => {
    if (value == null || value === '') {
        return '';
    }

    return typeof value === 'object' ? valueKey(value) : String(value);
};

/**
 * Projects JavaScript cell editors into `pk-editable-table` custom-cell slots.
 *
 * Cells are reconciled by slot name instead of rebuilt on every table change, so
 * an editor keeps its focus and state while the author types into it. Columns of
 * unregistered types, or of types whose editor hasn't loaded, show their value
 * read-only so it's submitted unchanged.
 */
export class CustomCells {
    private readonly cells = new Map<string, CustomCell>();
    private readonly onChange: (rowId: string, columnId: string, value: unknown) => void;
    private state: SyncState | null = null;
    private syncing = false;
    private syncAgain = false;
    private unsubscribe: (() => void) | null = null;

    constructor(onChange: (rowId: string, columnId: string, value: unknown) => void) {
        this.onChange = onChange;
        this.unsubscribe = onColumnTypeRegistered(() => this.refresh());
    }

    sync(
        table: HTMLElement,
        columns: ColumnDefinition[],
        rows: PkEditableTableRow[],
        disabled: boolean,
        isCovered: (rowId: string, columnId: string) => boolean = () => false,
    ): void {
        this.state = { table, columns, rows, disabled, isCovered };

        // An editor that sets a value while it renders changes the table, which
        // syncs again. Finish this pass first, so its cell isn't built twice.
        if (this.syncing) {
            this.syncAgain = true;
            return;
        }

        this.syncing = true;
        let passes = 0;

        try {
            do {
                this.syncAgain = false;
                this.syncCells(this.state);
                passes += 1;
            } while (this.syncAgain && passes < MAX_SYNC_PASSES);

            if (this.syncAgain) {
                console.error('Table Maker stopped updating custom cells because an editor changes its value each time it renders.');
            }
        } finally {
            this.syncing = false;
        }
    }

    private syncCells({ table, columns, rows, disabled, isCovered }: SyncState): void {
        const wanted = new Set<string>();

        for (const column of columns) {
            if (!isCustomCellType(column.type)) {
                continue;
            }

            const definition = getColumnTypeDefinition(column.type);
            const columnKey = valueKey([column.type, column.heading, column.options]);

            for (const row of rows) {
                const rowId = String(row._id ?? '');

                if (isCovered(rowId, column._id)) {
                    continue;
                }

                const slot = getCustomCellSlotName(rowId, column._id);
                const value = row[column._id];
                const existing = this.cells.get(slot);
                wanted.add(slot);

                if (existing
                    && existing.definition === definition
                    && existing.columnKey === columnKey
                    && existing.disabled === disabled
                    && existing.wrapper.parentElement === table) {
                    if (existing.valueKey !== valueKey(value)) {
                        existing.valueKey = valueKey(value);
                        const context = this.context(slot, rowId, column, value, disabled);

                        if (definition?.update && existing.element && existing.rendered) {
                            definition.update(existing.element, context);
                        } else {
                            this.render(existing, context);
                        }
                    }

                    continue;
                }

                if (existing) {
                    this.remove(slot, existing);
                }

                const wrapper = document.createElement('div');
                wrapper.className = 'tm-custom-cell';
                wrapper.slot = slot;

                const cell: CustomCell = {
                    wrapper,
                    element: null,
                    rendered: false,
                    definition,
                    columnKey,
                    valueKey: valueKey(value),
                    disabled,
                };

                this.cells.set(slot, cell);
                this.render(cell, this.context(slot, rowId, column, value, disabled));
                table.appendChild(wrapper);
            }
        }

        for (const [slot, cell] of this.cells) {
            if (!wanted.has(slot)) {
                this.remove(slot, cell);
            }
        }
    }

    private refresh(): void {
        const state = this.state;

        if (!state) {
            return;
        }

        // The field was removed, such as when its slideout closed.
        if (!state.table.isConnected) {
            this.unsubscribe?.();
            this.unsubscribe = null;
            return;
        }

        this.sync(state.table, state.columns, state.rows, state.disabled, state.isCovered);
    }

    private context(
        slot: string,
        rowId: string,
        column: ColumnDefinition,
        value: unknown,
        disabled: boolean,
    ): TableMakerCellContext {
        return {
            value,
            rowId,
            column: {
                id: column._id,
                heading: column.heading,
                type: column.type,
                options: columnTypeHasOptions(column.type) ? column.options : [],
            },
            disabled,
            setValue: (next: unknown): void => {
                const cell = this.cells.get(slot);

                // Record the value the table will hand back, so the change it
                // triggers doesn't re-render the editor that made it.
                if (cell) {
                    cell.valueKey = valueKey(normalizeCellForEditor(column.type, next));
                }

                this.onChange(rowId, column._id, next);
            },
        };
    }

    private render(cell: CustomCell, context: TableMakerCellContext): void {
        this.destroyElement(cell);

        let element: HTMLElement | null = null;

        if (cell.definition) {
            try {
                element = cell.definition.render(context);
            } catch (error) {
                console.error(`Table Maker couldn’t render a “${context.column.type}” cell.`, error);
            }
        }

        cell.rendered = element !== null;
        cell.element = element ?? this.unavailableCell(context.value);
        cell.wrapper.replaceChildren(cell.element);
    }

    private unavailableCell(value: unknown): HTMLElement {
        const preview = document.createElement('div');
        preview.className = 'tm-custom-cell-unavailable';
        preview.textContent = previewText(value);
        preview.title = Craft.t('tablemaker', 'This column type isn’t available, so its cells can’t be edited.');

        return preview;
    }

    private remove(slot: string, cell: CustomCell): void {
        this.destroyElement(cell);
        cell.wrapper.remove();
        this.cells.delete(slot);
    }

    private destroyElement(cell: CustomCell): void {
        if (cell.element && cell.rendered && cell.definition?.destroy) {
            try {
                cell.definition.destroy(cell.element);
            } catch (error) {
                console.error(error);
            }
        }

        cell.element = null;
        cell.rendered = false;
    }
}
