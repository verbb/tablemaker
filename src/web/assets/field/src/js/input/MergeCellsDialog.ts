import type {
    PkEditableTable,
    PkEditableTableColumn,
    PkEditableTableRow,
} from '@verbb/plugin-kit-web/components/editable-table/pk-editable-table.js';

import { showDialog } from './dialogLayer.js';
import { resolveRowColspans } from './shared.js';
import type { ColumnDefinition } from './types.js';

/** A row's spans of 2 or more, keyed by column ID. */
export type RowColspans = Record<string, number>;

/**
 * Choose how many columns each cell in one content row spans (#63).
 *
 * `pk-editable-table` has no merged-cell support, so the row menu opens this
 * dialog instead: one line per column, with covered cells shown as static text.
 */
export class MergeCellsDialog {
    private dialog: HTMLElement | null = null;
    private removeDialog: (() => void) | null = null;
    private table: PkEditableTable | null = null;
    private resolvePromise: ((result: RowColspans | null) => void) | null = null;
    private columns: ColumnDefinition[] = [];
    private spans: RowColspans = {};

    open(columns: ColumnDefinition[], rowSpans: RowColspans | undefined): Promise<RowColspans | null> {
        this.close(null);

        return new Promise((resolve) => {
            this.resolvePromise = resolve;
            this.columns = columns;
            this.spans = this.normalize(rowSpans ?? {});
            this.mount();
        });
    }

    private mount(): void {
        const dialog = document.createElement('pk-dialog');
        dialog.setAttribute('label', Craft.t('tablemaker', 'Merge Cells'));
        dialog.setAttribute('open', '');

        const body = document.createElement('div');
        body.className = 'tm-options-dialog-body';

        const instructions = document.createElement('p');
        instructions.className = 'tm-options-dialog-instructions';
        instructions.textContent = Craft.t('tablemaker', 'Choose how many columns each cell in this row spans. The content of cells covered by another cell is cleared.');
        body.appendChild(instructions);

        const table = document.createElement('pk-editable-table') as PkEditableTable;
        table.columns = this.spanColumns();
        table.rows = this.spanRows();
        table.allowAdd = false;
        table.allowDelete = false;
        table.allowReorder = false;
        table.allowInsert = false;
        table.modifyColumn = (row, columnName) => this.modifySpanColumn(row, columnName);
        table.addEventListener('pk-change', ((event: CustomEvent<{ rows: PkEditableTableRow[] }>) => {
            this.applyRows(event.detail?.rows ?? []);
            table.rows = this.spanRows();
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
        done.addEventListener('click', () => this.close({ ...this.spans }));
        dialog.appendChild(done);

        // Nested overlays (the span select) bubble the same event name.
        dialog.addEventListener('pk-open-change', ((event: CustomEvent<{ open?: boolean }>) => {
            if (event.target !== dialog || event.detail?.open !== false || !this.resolvePromise) {
                return;
            }

            this.close(null);
        }) as EventListener);

        this.removeDialog = showDialog(dialog);
        this.dialog = dialog;
    }

    private get columnIds(): string[] {
        return this.columns.map((column) => column._id);
    }

    private spanColumns(): PkEditableTableColumn[] {
        return [
            {
                name: 'column',
                label: Craft.t('tablemaker', 'Column'),
                type: 'label',
            },
            {
                name: 'span',
                label: Craft.t('tablemaker', 'Columns Spanned'),
                type: 'select',
                thin: true,
            },
        ];
    }

    /** One line per content column, with covered cells showing static text in place of a select. */
    private spanRows(): PkEditableTableRow[] {
        const resolved = resolveRowColspans(this.columnIds, this.spans);

        return this.columns.map((column, index) => ({
            _id: column._id,
            column: column.heading.trim() || Craft.t('tablemaker', 'Column {num}', { num: index + 1 }),
            span: resolved[column._id] === 0
                ? Craft.t('tablemaker', 'Merged')
                : String(resolved[column._id] ?? 1),
        }));
    }

    private modifySpanColumn(row: PkEditableTableRow, columnName: string): Partial<PkEditableTableColumn> | null {
        if (columnName !== 'span') {
            return null;
        }

        const columnId = String(row._id ?? '');
        const index = this.columnIds.indexOf(columnId);

        if (index === -1 || resolveRowColspans(this.columnIds, this.spans)[columnId] === 0) {
            return { type: 'label' };
        }

        // A span can reach the end of the row from its own column.
        const options = Array.from({ length: this.columns.length - index }, (_, offset) => String(offset + 1));

        return { options };
    }

    /** Read the edited selects, ignoring covered lines whose span text is a label. */
    private applyRows(rows: PkEditableTableRow[]): void {
        const resolved = resolveRowColspans(this.columnIds, this.spans);
        const next: RowColspans = {};

        for (const row of rows) {
            const columnId = String(row._id ?? '');

            if (resolved[columnId] === 0) {
                continue;
            }

            const span = Number.parseInt(String(row.span ?? '1'), 10);

            if (span > 1) {
                next[columnId] = span;
            }
        }

        // Widening a span drops spans that now start inside it, so narrowing it
        // again leaves the uncovered cells single.
        this.spans = this.normalize(next);
    }

    private normalize(spans: RowColspans): RowColspans {
        return Object.fromEntries(Object.entries(resolveRowColspans(this.columnIds, spans))
            .filter(([, span]) => span > 1));
    }

    private close(result: RowColspans | null): void {
        const resolve = this.resolvePromise;
        this.resolvePromise = null;

        if (this.dialog) {
            this.removeDialog?.();
            this.removeDialog = null;
            this.dialog = null;
        }

        this.table = null;

        if (resolve) {
            resolve(result);
        }
    }
}
