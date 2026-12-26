// Table Maker field input (Plugin Kit v2).
//
// Option A: content `pk-editable-table` is the field. Column schema lives in a
// modal (`ColumnsSchemaDialog`) — the content grid only rebuilds when the user
// hits Done, so typing/reordering in the schema editor is cheap.
// Field name/instructions come from Craft; the column action location and add-row label are customisable.
// “Configure” can use Craft’s field heading or the table actions header.

import {
    getCustomCellSlotName,
    type PkEditableTable,
    type PkEditableTableRow,
    type PkEditableTableRowMenuItem,
} from '@verbb/plugin-kit-web/components/editable-table/pk-editable-table.js';

import type { Colspans, ColumnDefinition } from './types.js';
import { columnTypeSettings, registerServerColumnTypes } from './columnTypeMap.js';
import { CustomCells } from './CustomCells.js';
import { containRowMenuEscape } from './dialogLayer.js';
import { growRowsToContent } from './tableStyles.js';
import { pasteIntoFocusedCell } from './tablePaste.js';
import {
    clearCoveredCells,
    contentNewRowDefaults,
    contentSchemaColumns,
    craftFirstDayOfWeek,
    ignoreRestoredState,
    isCoveredCell,
    isNumberInputValue,
    normalizeColspans,
    parseJson,
    parseTypedNumber,
    reconstructContentRows,
    remapColspans,
    seedColumns,
    seedContentRows,
    serializeValueBlob,
} from './shared.js';
import type { TableMakerSettings } from './types.js';

const MERGE_CELLS_ACTION = 'tablemaker-merge-cells';
const UNMERGE_CELLS_ACTION = 'tablemaker-unmerge-cells';

declare global {
    interface Window {
        /** The user's decimal and thousands separators, which Craft adds to every control panel page. */
        d3FormatLocaleDefinition?: { decimal: string; thousands: string };
    }
}

/** CKEditor's panels, and Craft's pickers and menus with the filters and lists they open. */
const EDITOR_LAYERS = [
    '.ck-balloon-panel', '.ck-dialog', '.ck-dialog-overlay',
    '.modal', '.modal-shade', '.menu', '.slideout-container', '.slideout-shade', '.hud', '.hud-shade',
    '.selectize-dropdown', '.ui-datepicker', '.ui-timepicker-wrapper',
].join(', ');

export class TableMakerInput {
    private readonly root: HTMLElement;
    private readonly settings: TableMakerSettings;
    private readonly hiddenInput: HTMLInputElement | null;
    private schemaDialog: import('./ColumnsSchemaDialog.js').ColumnsSchemaDialog | null = null;
    private richTextDialog: import('./RichTextCellDialog.js').RichTextCellDialog | null = null;
    private mergeCellsDialog: import('./MergeCellsDialog.js').MergeCellsDialog | null = null;
    private columnsEditorOpen = false;
    private mergeCellsOpen = false;
    private richTextEditorOpen = false;
    private inlineRichTextEditor: import('./RichTextCellDialog.js').CraftCkeditorInstance | null = null;
    private readInlineRichTextValue: (() => unknown) | null = null;
    private inlineRichTextHost: HTMLElement | null = null;
    private inlineRichTextCell: { rowId: string; columnId: string } | null = null;
    private inlineRichTextForm: HTMLFormElement | null = null;
    /** The editor waiting for a press outside it to end, before it closes. */
    private inlineRichTextPress: import('./RichTextCellDialog.js').CraftCkeditorInstance | null = null;
    private inlineRichTextOpening = false;
    private inlineRichTextClosing: Promise<void> | null = null;
    private inlineRichTextSyncTimer: number | null = null;
    private richTextPreviewObserver: ResizeObserver | null = null;
    /** What each rich text button was built from. */
    private readonly richTextButtonSources = new WeakMap<Element, string>();

    private columns: ColumnDefinition[] = [];
    private contentRows: PkEditableTableRow[] = [];
    /** Cells spanning columns, keyed by content row `_id` and column `_id` (#63). */
    private colspans: Colspans = {};
    private caption = '';
    private rowsTable: PkEditableTable | null = null;
    private readonly textNumberCells = new Set<string>();
    /** Text typed into Number cells, keyed by row and column. */
    private readonly typedNumbers = new Map<string, unknown>();
    private captionInput: (HTMLElement & { value: string }) | null = null;
    private readonly customCells = new CustomCells((rowId, columnId, value) => {
        const rowIndex = this.contentRows.findIndex((row) => String(row._id) === rowId);

        if (rowIndex !== -1) {
            this.rowsTable?.setCellValue(rowIndex, columnId, value);
        }
    });

    private readonly handleInlineRichTextPointerDown = (event: PointerEvent): void => {
        const editor = this.inlineRichTextEditor;

        if (!editor || this.isInlineRichTextEventInside(event)) {
            return;
        }

        // Closing the editor changes the row's height and rebuilds the previews. Wait until the press is over,
        // so the pressed control stays under the pointer and gets its click.
        this.commitInlineRichTextValue();
        this.inlineRichTextPress = editor;

        const listeners = new AbortController();
        const release = (): void => {
            listeners.abort();

            // The click follows `pointerup`, a little later on touch screens, and may already have closed the editor.
            window.setTimeout(() => {
                if (this.inlineRichTextEditor === editor) {
                    void this.closeInlineRichTextEditor(true);
                }
            }, 100);
        };

        window.addEventListener('pointerup', release, { capture: true, signal: listeners.signal });
        window.addEventListener('pointercancel', release, { capture: true, signal: listeners.signal });
    };

    private readonly handleInlineRichTextFocusIn = (event: FocusEvent): void => {
        if (this.inlineRichTextPress !== this.inlineRichTextEditor && !this.isInlineRichTextEventInside(event)) {
            void this.closeInlineRichTextEditor(true);
        }
    };

    private readonly handleInlineRichTextSubmit = (): void => {
        void this.closeInlineRichTextEditor(true);
    };

    private readonly handleInlineRichTextKeyDown = (event: KeyboardEvent): void => {
        // Craft's save shortcut goes by key code, because the S key types another letter in layouts
        // such as Russian and Greek, and with Option on a Mac. Escape can close a slideout or Preview.
        if (((event.metaKey || event.ctrlKey) && event.keyCode === 83) || event.key === 'Escape') {
            this.commitInlineRichTextValue();
        }
    };

    private readonly handleInlineRichTextBeforeUnload = (event: BeforeUnloadEvent): void => {
        if (this.inlineRichTextSyncTimer === null) {
            return;
        }

        const value = this.hiddenInput?.value;
        this.commitInlineRichTextValue();

        // Craft may already have compared the form, so ask for its warning here if that changed anything.
        // Craft takes a form off its list once it's being saved.
        if (this.hiddenInput?.value !== value && Craft.cp?.$confirmUnloadForms?.is(this.inlineRichTextForm)) {
            event.preventDefault();
        }
    };

    private clearInlineRichTextSyncTimer(): void {
        if (this.inlineRichTextSyncTimer !== null) {
            window.clearTimeout(this.inlineRichTextSyncTimer);
            this.inlineRichTextSyncTimer = null;
        }
    }

    private readonly handleInlineRichTextChange = (): void => {
        this.clearInlineRichTextSyncTimer();

        // Keep the submitted value reasonably current without serializing the
        // entire table for every CKEditor model change.
        this.inlineRichTextSyncTimer = window.setTimeout(() => this.commitInlineRichTextValue(), 300);
    };

    private isInlineRichTextEventInside(event: Event): boolean {
        const path = event.composedPath();
        const insideEditor = this.inlineRichTextHost && path.includes(this.inlineRichTextHost);
        // These are added elsewhere in the page.
        // Pressing another field's button closes this editor before its own picker or menu opens.
        const insideLayer = path.some((target) => {
            const layer = target instanceof Element
                ? target.closest(EDITOR_LAYERS)
                : null;

            // A slideout holding this field, and the shade behind it, are the page around the editor.
            return layer !== null && !layer.contains(this.root)
                && layer !== this.root.closest('.slideout-container')?.previousElementSibling;
        });

        return Boolean(insideEditor || insideLayer);
    }

    constructor(root: HTMLElement) {
        this.root = root;
        this.hiddenInput = root.querySelector<HTMLInputElement>('input.table-maker-field');
        this.settings = parseJson<TableMakerSettings>(root.getAttribute('data-settings'), {
            name: root.getAttribute('data-name') || '',
            columns: {},
            rows: {},
        });
    }

    init(): void {
        containRowMenuEscape(this.root);
        void this.initialize();
    }

    private async initialize(): Promise<void> {
        if (this.settings.enableCaption) {
            // Caption controls are optional, so keep them out of the common field bundle.
            await Promise.all([
                import('@verbb/plugin-kit-web/components/field/pk-field.js'),
                import('@verbb/plugin-kit-web/components/input/pk-input.js'),
            ]);
            await Promise.all([
                customElements.whenDefined('pk-field'),
                customElements.whenDefined('pk-input'),
            ]);
        }

        registerServerColumnTypes(this.settings.columnTypes);
        this.columns = seedColumns(this.settings);
        this.contentRows = seedContentRows(this.settings, this.columns);
        this.colspans = normalizeColspans(this.settings.colspans, this.columnIds(), this.rowIds());
        this.caption = String(this.settings.caption ?? '').trim();
        this.render();
        this.syncValueBlob();
    }

    private render(): void {
        const mount = this.root.querySelector<HTMLElement>('[data-tablemaker-editor]');

        if (!mount) {
            return;
        }

        mount.replaceChildren();
        mount.appendChild(this.buildContentTable());
        // Caption is opt-in via field settings; keep stored value in the blob when hidden.
        if (this.settings.enableCaption) {
            mount.appendChild(this.buildCaptionField());
        }
        this.mountEditColumnsAction();
    }

    /** Per-value caption below the grid (#60) — `pk-field` + `pk-input` → `<caption>` in `.table`. */
    private buildCaptionField(): HTMLElement {
        const labelText = (this.settings.captionLabel || '').trim()
            || Craft.t('tablemaker', 'Caption');
        const instructions = (this.settings.captionInstructions || '').trim();
        const placeholder = (this.settings.captionPlaceholder || '').trim();

        const field = document.createElement('pk-field') as HTMLElement & {
            label: string;
            instructions: string;
        };
        field.className = 'tm-caption-field';
        field.label = labelText;
        if (instructions) {
            field.instructions = instructions;
        }

        // Nameless on purpose — value lives in the hidden JSON blob, not a parallel POST key.
        const input = document.createElement('pk-input') as HTMLElement & { value: string };
        input.setAttribute('width', 'full');
        input.setAttribute('aria-label', labelText);
        input.toggleAttribute('disabled', this.hiddenInput?.disabled ?? false);
        if (placeholder) {
            input.setAttribute('placeholder', placeholder);
        }
        input.value = this.caption;
        ignoreRestoredState(input);
        input.addEventListener('input', () => {
            this.caption = input.value;
            this.syncValueBlob();
        });

        field.appendChild(input);
        this.captionInput = input;

        return field;
    }

    private mountEditColumnsAction(): void {
        const field = this.root.closest('.field');
        const heading = field?.querySelector<HTMLElement>(':scope > .heading');
        const position = this.settings.editColumnsPosition || 'auto';
        const useTableHeader = position === 'tableHeader'
            || (position === 'auto' && !heading);
        const button = this.buildEditColumnsButton(useTableHeader || !heading);

        field?.querySelectorAll('.tm-edit-columns').forEach((el) => el.remove());
        heading?.classList.remove('tm-field-heading');

        if (useTableHeader || !heading) {
            void this.mountEditColumnsInTableHeader(button);
            return;
        }

        heading.classList.add('tm-field-heading');
        heading.appendChild(button);
    }

    /** Mount after the table has rendered its shadow-DOM actions column. */
    private async mountEditColumnsInTableHeader(button: HTMLElement): Promise<void> {
        const table = this.rowsTable;

        if (!table) {
            this.mountEditColumnsToolbar(button);
            return;
        }

        await table.updateComplete;

        if (this.rowsTable !== table || (!button.isConnected && !this.root.isConnected)) {
            return;
        }

        const actionsHeader = table.shadowRoot?.querySelector<HTMLElement>('th.actions');

        if (actionsHeader) {
            actionsHeader.style.textAlign = 'right';
            actionsHeader.replaceChildren(button);
            return;
        }

        this.mountEditColumnsToolbar(button);
    }

    /** Last-resort placement for hosts that render neither supported header. */
    private mountEditColumnsToolbar(button: HTMLElement): void {
        const bar = document.createElement('div');
        bar.className = 'tm-toolbar';
        bar.appendChild(button);
        this.root.querySelector('[data-tablemaker-editor]')?.prepend(bar);
    }

    private buildEditColumnsButton(compact = false): HTMLElement {
        const edit = document.createElement('pk-button');
        edit.className = 'tm-edit-columns';
        edit.setAttribute('type', 'button');
        edit.setAttribute('aria-label', Craft.t('tablemaker', 'Configure'));
        edit.toggleAttribute('disabled', this.hiddenInput?.disabled ?? false);

        if (compact) {
            edit.setAttribute('size', 'xxs');
            edit.appendChild(document.createTextNode(Craft.t('tablemaker', 'Configure')));
        } else {
            edit.setAttribute('size', 'xs');

            const gear = document.createElement('pk-icon');
            gear.setAttribute('slot', 'start');
            gear.setAttribute('icon', 'gear');
            edit.appendChild(gear);
            edit.appendChild(document.createTextNode(Craft.t('tablemaker', 'Configure')));
        }

        edit.addEventListener('click', () => {
            void this.openColumnsEditor();
        });

        return edit;
    }

    /** Pasted text such as `1,234.50` is refused on save, so show it rather than a blank number input. */
    private showsNumberAsText(rowId: string, columnId: string, value: unknown): boolean {
        const type = this.columns.find((column) => column._id === columnId)?.type;

        if (columnTypeSettings(type)?.input !== 'number') {
            return false;
        }

        const key = `${rowId}:${columnId}`;

        if (!isNumberInputValue(value)) {
            this.textNumberCells.add(key);
        }

        // Keep the same input while the text is corrected, so it doesn't lose focus.
        return this.textNumberCells.has(key);
    }

    /** A pasted value can swap the focused number input for a text input, which would drop focus. */
    private keepCellFocus(table: PkEditableTable): void {
        const focused = table.shadowRoot?.activeElement;
        const cell = focused?.closest('td');

        void table.updateComplete.then(async () => {
            const input = cell?.querySelector<HTMLElement & { updateComplete?: Promise<unknown> }>('pk-input');

            // Leave focus alone if the input is still there, or something else has taken focus.
            if (input && !focused?.isConnected && document.activeElement === document.body) {
                await input.updateComplete;
                input.focus({ preventScroll: true });
            }
        });
    }

    private buildContentTable(): PkEditableTable {
        const table = document.createElement('pk-editable-table') as PkEditableTable;
        table.className = 'tm-content-table';
        void growRowsToContent(table);
        ignoreRestoredState(table);
        table.disabled = this.hiddenInput?.disabled ?? false;
        table.columns = contentSchemaColumns(this.columns, Boolean(this.settings.ckeditorAvailable));
        table.rows = this.contentRows;
        table.allowReorder = true;
        // Kit defaults allowInsert=true; keep explicit for content editing (#20).
        table.allowInsert = true;
        pasteIntoFocusedCell(table);
        table.addRowLabel = this.settings.addRowLabel || Craft.t('tablemaker', 'Add a row');
        table.newRowDefaults = contentNewRowDefaults(this.columns);
        table.modifyColumn = (row, columnName) => {
            const rowId = String(row._id ?? '');

            // Covered cells render as an inert slotted placeholder (see mountCoveredCells).
            if (isCoveredCell(this.colspans, this.columnIds(), rowId, columnName)) {
                return { type: 'custom' };
            }

            // Browser number inputs lose text they can't read, and change when scrolled over.
            return this.isNumberColumn(columnName) || this.showsNumberAsText(rowId, columnName, row[columnName])
                ? { type: 'text' }
                : null;
        };
        table.getRowMenuItems = (row) => this.rowMenuItems(String(row._id ?? ''));
        table.addEventListener('pk-row-menu-select', ((event: CustomEvent<{ row: PkEditableTableRow; action: string }>) => {
            void this.handleRowMenuAction(String(event.detail?.row?._id ?? ''), event.detail?.action);
        }) as EventListener);
        // The table has no option for this, so set it as a date cell's calendar opens.
        // Custom cells are outside the shadow root and choose their own.
        table.addEventListener('pk-show', (event) => {
            const picker = event.composedPath()[0] as HTMLElement & { firstDayOfWeek?: string };

            if (picker.localName === 'pk-date-picker' && table.shadowRoot?.contains(picker)) {
                picker.firstDayOfWeek = craftFirstDayOfWeek();
            }
        });
        this.applyRowBounds(table);
        table.addEventListener('pk-change', ((event: CustomEvent<{ rows: PkEditableTableRow[] }>) => {
            // Content edits only — schema is applied in batches from the modal Done path.
            this.contentRows = reconstructContentRows(this.columns, event.detail?.rows ?? []);
            this.keepCellFocus(table);
            // Deleted rows take their spans with them.
            this.colspans = normalizeColspans(this.colspans, this.columnIds(), this.rowIds());
            table.rows = this.contentRows;
            this.applyRowBounds(table);
            this.mountRichTextCells(table);
            this.mountCustomCells(table);
            this.syncValueBlob();
        }) as EventListener);

        // Only sent for single edits, so numbers pasted as a block are left as they were copied.
        table.addEventListener('pk-cell-change', ((event: CustomEvent<{ row: PkEditableTableRow; columnName: string; value: unknown }>) => {
            const { row, columnName, value } = event.detail;

            if (this.isNumberColumn(columnName)) {
                this.typedNumbers.set(`${row._id}:${columnName}`, value);
                this.syncValueBlob();
            }
        }) as EventListener);

        this.rowsTable = table;
        this.mountRichTextCells(table);
        this.mountCustomCells(table);

        return table;
    }

    /** Toggle add/delete from field min/max row settings (#38). */
    private applyRowBounds(table: PkEditableTable): void {
        const count = this.contentRows.length;
        // Craft Table parity: minRows unset/0 ⇒ true empty grid is allowed.
        const floor = this.settings.minRows ?? 0;
        const maxRows = this.settings.maxRows;

        // Kit enforces the cap mid-paste; allowAdd still gates the Add button / insert menu.
        table.maxRows = maxRows ?? null;
        table.allowAdd = maxRows == null || count < maxRows;
        table.allowDelete = count > floor;
    }

    /**
     * Schema edits stay in the dialog draft until Done. Cancel leaves the content
     * table untouched — no live reconstruct while the user is still configuring.
     */
    private async openColumnsEditor(): Promise<void> {
        if (this.hiddenInput?.disabled || this.columnsEditorOpen) {
            return;
        }

        // Claim the editor before loading its modules so rapid activation cannot
        // create competing dialogs while the first import is still pending.
        this.columnsEditorOpen = true;

        try {
            if (!this.schemaDialog) {
                // Column configuration is uncommon during content editing. Load its dialog
                // implementation and component only when the author asks for it.
                const [{ ColumnsSchemaDialog }] = await Promise.all([
                    import('./ColumnsSchemaDialog.js'),
                    import('@verbb/plugin-kit-web/components/dialog/pk-dialog.js'),
                ]);
                await customElements.whenDefined('pk-dialog');
                this.schemaDialog = new ColumnsSchemaDialog(this.settings);
            }

            const result = await this.schemaDialog.open(this.columns);

            if (!result) {
                return;
            }

            const previousColumnIds = this.columnIds();
            this.columns = result.columns;
            this.colspans = remapColspans(this.colspans, previousColumnIds, this.columnIds());
            this.contentRows = clearCoveredCells(this.columns, reconstructContentRows(this.columns, this.contentRows), this.colspans);
            this.applyContentSchema();
            this.syncValueBlob();
        } finally {
            this.columnsEditorOpen = false;
        }
    }

    private applyContentSchema(): void {
        if (!this.rowsTable) {
            return;
        }

        this.rowsTable.columns = contentSchemaColumns(this.columns, Boolean(this.settings.ckeditorAvailable));
        this.rowsTable.newRowDefaults = contentNewRowDefaults(this.columns);
        this.rowsTable.rows = this.contentRows;
        this.applyRowBounds(this.rowsTable);
        this.mountRichTextCells(this.rowsTable);
        this.mountCustomCells(this.rowsTable);
    }

    /** Project editors for JavaScript-registered and unregistered column types. */
    private mountCustomCells(table: PkEditableTable): void {
        const columnIds = this.columnIds();

        this.customCells.sync(
            table,
            this.columns,
            this.contentRows,
            this.hiddenInput?.disabled ?? false,
            // A covered cell's slot holds the merged placeholder instead.
            (rowId, columnId) => isCoveredCell(this.colspans, columnIds, rowId, columnId),
        );
    }

    private isNumberColumn(columnId: string): boolean {
        // Custom types keep the browser's number input, as they may not refuse text themselves.
        return this.columns.find((item) => item._id === columnId)?.type === 'number';
    }

    /** Content rows with typed numbers read in the user's format. The cells keep showing what was typed. */
    private submittedRows(): PkEditableTableRow[] {
        if (this.typedNumbers.size === 0) {
            return this.contentRows;
        }

        const columnIds = this.columnIds().filter((columnId) => this.isNumberColumn(columnId));

        return this.contentRows.map((row) => {
            const next = { ...row };

            for (const columnId of columnIds) {
                const key = `${row._id}:${columnId}`;

                if (this.typedNumbers.has(key) && this.typedNumbers.get(key) === row[columnId]) {
                    next[columnId] = parseTypedNumber(row[columnId], window.d3FormatLocaleDefinition);
                }
            }

            return next;
        });
    }

    private columnIds(): string[] {
        return this.columns.map((column) => column._id);
    }

    private rowIds(): string[] {
        return this.contentRows.map((row) => String(row._id ?? ''));
    }

    /** Merging needs the field setting; unmerging stays available for existing spans. */
    private rowMenuItems(rowId: string): PkEditableTableRowMenuItem[] {
        if (this.columns.length < 2) {
            return [];
        }

        if (this.settings.enableMergedCells) {
            return [{ label: Craft.t('tablemaker', 'Merge cells'), action: MERGE_CELLS_ACTION, icon: 'table' }];
        }

        return this.colspans[rowId]
            ? [{ label: Craft.t('tablemaker', 'Unmerge cells'), action: UNMERGE_CELLS_ACTION, icon: 'table' }]
            : [];
    }

    private async handleRowMenuAction(rowId: string, action: string | undefined): Promise<void> {
        if (this.hiddenInput?.disabled || !this.contentRows.some((row) => String(row._id) === rowId)) {
            return;
        }

        if (action === UNMERGE_CELLS_ACTION) {
            this.applyRowColspans(rowId, {});
            return;
        }

        if (action !== MERGE_CELLS_ACTION || this.mergeCellsOpen) {
            return;
        }

        this.mergeCellsOpen = true;

        try {
            // A cell being edited inline may end up covered, so commit it first.
            await this.closeInlineRichTextEditor(true);

            if (!this.mergeCellsDialog) {
                const [{ MergeCellsDialog }] = await Promise.all([
                    import('./MergeCellsDialog.js'),
                    import('@verbb/plugin-kit-web/components/dialog/pk-dialog.js'),
                ]);
                await customElements.whenDefined('pk-dialog');
                this.mergeCellsDialog = new MergeCellsDialog();
            }

            const result = await this.mergeCellsDialog.open(this.columns, this.colspans[rowId]);

            if (result) {
                this.applyRowColspans(rowId, result);
            }
        } finally {
            this.mergeCellsOpen = false;
        }
    }

    private applyRowColspans(rowId: string, rowSpans: Record<string, number>): void {
        const next: Colspans = { ...this.colspans, [rowId]: rowSpans };
        this.colspans = normalizeColspans(next, this.columnIds(), this.rowIds());
        this.contentRows = clearCoveredCells(this.columns, this.contentRows, this.colspans);

        if (this.rowsTable) {
            // Spans are read through modifyColumn, so a new rows array re-renders every cell.
            this.rowsTable.rows = this.contentRows;
            this.mountRichTextCells(this.rowsTable);
            this.mountCustomCells(this.rowsTable);
        }

        this.syncValueBlob();
    }

    /** Fill covered cells' custom slots with a placeholder pointing back to the merged cell. */
    private mountCoveredCells(table: PkEditableTable): void {
        table.querySelectorAll('[data-tablemaker-covered-cell]').forEach((element) => element.remove());

        const columnIds = this.columnIds();

        for (const row of this.contentRows) {
            const rowId = String(row._id ?? '');

            if (!this.colspans[rowId]) {
                continue;
            }

            for (const columnId of columnIds) {
                if (!isCoveredCell(this.colspans, columnIds, rowId, columnId)) {
                    continue;
                }

                const placeholder = document.createElement('div');
                placeholder.dataset.tablemakerCoveredCell = '';
                placeholder.className = 'tm-covered-cell';
                placeholder.slot = getCustomCellSlotName(rowId, columnId);
                placeholder.textContent = Craft.t('tablemaker', 'Merged');
                table.appendChild(placeholder);
            }
        }
    }

    /** Project compact cell triggers into Plugin Kit's custom-cell slots. */
    private mountRichTextCells(table: PkEditableTable): void {
        this.mountCoveredCells(table);

        if (this.inlineRichTextEditor || this.inlineRichTextOpening) {
            return;
        }

        const outdated = new Set(table.querySelectorAll<HTMLElement>('[data-tablemaker-richtext-cell]'));
        const existing = new Map(Array.from(outdated, (element) => [element.slot, element]));
        const disabled = this.hiddenInput?.disabled ?? false;
        const richColumns = this.settings.ckeditorAvailable
            ? this.columns.filter((column) => column.type === 'richtext')
            : [];
        const columnIds = this.columnIds();

        for (const row of this.contentRows) {
            const rowId = String(row._id ?? '');

            for (const column of richColumns) {
                // A covered cell's slot holds the merged placeholder instead.
                if (isCoveredCell(this.colspans, columnIds, rowId, column._id)) {
                    continue;
                }

                const value = String(row[column._id] ?? '');
                const slot = getCustomCellSlotName(rowId, column._id);
                const buttonSource = JSON.stringify([column.heading, value, disabled]);
                const current = existing.get(slot);

                // Keep a button that hasn't changed, as it may have the focus.
                if (current && this.richTextButtonSources.get(current) === buttonSource) {
                    outdated.delete(current);
                    continue;
                }

                const preview = this.richTextPreview(value);
                const emptyLabel = Craft.t('tablemaker', 'Add rich text');
                const button = document.createElement('button');
                button.dataset.tablemakerRichtextCell = '';
                button.className = 'tm-richtext-cell';
                button.slot = slot;
                button.type = 'button';
                // Safari only focuses a clicked button that has a tabindex. Without one, the table
                // focuses its first cell instead, which can scroll the page before the click lands.
                button.tabIndex = 0;
                button.toggleAttribute('disabled', disabled);
                button.setAttribute('aria-label', column.heading.trim()
                    ? Craft.t('tablemaker', 'Edit rich text for “{heading}”', { heading: column.heading.trim() })
                    : Craft.t('tablemaker', 'Edit rich text'));

                const previewElement = document.createElement('div');
                previewElement.className = 'tm-richtext-preview';

                if (preview.text) {
                    previewElement.appendChild(preview.content);
                } else {
                    previewElement.classList.add('is-empty');
                    previewElement.textContent = emptyLabel;
                }

                button.appendChild(previewElement);
                this.observeRichTextPreview(previewElement);
                button.addEventListener('click', () => {
                    void this.editRichTextCell(rowId, column._id);
                });
                this.richTextButtonSources.set(button, buttonSource);
                table.appendChild(button);
            }
        }

        outdated.forEach((element) => {
            this.unobserveRichTextPreview(element);
            element.remove();
        });
    }

    private unobserveRichTextPreview(cell: HTMLElement): void {
        cell.querySelectorAll('.tm-richtext-preview').forEach((preview) => {
            this.richTextPreviewObserver?.unobserve(preview);
        });
    }

    /** Only fade previews whose content is actually clipped by the height limit. */
    private observeRichTextPreview(preview: HTMLElement): void {
        const updateTruncation = (): void => {
            preview.classList.toggle('is-truncated', preview.scrollHeight > preview.clientHeight + 1);
        };

        if (typeof ResizeObserver === 'undefined') {
            requestAnimationFrame(updateTruncation);
            return;
        }

        this.richTextPreviewObserver ??= new ResizeObserver((entries) => {
            for (const entry of entries) {
                const element = entry.target as HTMLElement;
                element.classList.toggle('is-truncated', element.scrollHeight > element.clientHeight + 1);
            }
        });
        this.richTextPreviewObserver.observe(preview);
    }

    /** Build a small, inert preview matching the server-side rich-text vocabulary. */
    private richTextPreview(html: string): { content: DocumentFragment; text: string } {
        const parsed = new DOMParser().parseFromString(html, 'text/html');
        const content = document.createDocumentFragment();
        // Mirrors the server's rich-text allowlist so every toolbar option previews.
        const allowedTags = new Set(['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup', 'code', 'a', 'ul', 'ol', 'li']);
        const blockedTags = new Set(['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form']);

        const appendPreviewNode = (source: Node, parent: Node): void => {
            if (source.nodeType === Node.TEXT_NODE) {
                parent.appendChild(document.createTextNode(source.textContent ?? ''));
                return;
            }

            if (source.nodeType !== Node.ELEMENT_NODE) {
                return;
            }

            const sourceElement = source as Element;
            const tag = sourceElement.localName.toLowerCase();

            if (blockedTags.has(tag)) {
                return;
            }

            if (!allowedTags.has(tag)) {
                sourceElement.childNodes.forEach((child) => appendPreviewNode(child, parent));
                return;
            }

            // A live link nested inside the cell's button would be invalid and
            // distracting, so preserve its visual treatment with an inert span.
            const previewElement = document.createElement(tag === 'a' ? 'span' : tag);
            if (tag === 'a') {
                previewElement.className = 'tm-richtext-preview-link';
            }

            sourceElement.childNodes.forEach((child) => appendPreviewNode(child, previewElement));
            parent.appendChild(previewElement);
        };

        parsed.body.childNodes.forEach((child) => appendPreviewNode(child, content));

        return {
            content,
            text: String(parsed.body.textContent ?? '').replace(/\s+/g, ' ').trim(),
        };
    }

    private async editRichTextCell(rowId: string, columnId: string): Promise<void> {
        if (this.hiddenInput?.disabled || this.richTextEditorOpen || !this.settings.ckeditorAvailable) {
            return;
        }

        if (this.settings.richTextEditingMode === 'inline') {
            await this.editRichTextCellInline(rowId, columnId);
            return;
        }

        const rowIndex = this.contentRows.findIndex((row) => String(row._id) === rowId);
        const column = this.columns.find((item) => item._id === columnId);

        if (rowIndex === -1 || !column || !this.rowsTable) {
            return;
        }

        this.richTextEditorOpen = true;

        try {
            if (!this.richTextDialog) {
                const [{ RichTextCellDialog }] = await Promise.all([
                    import('./RichTextCellDialog.js'),
                    import('@verbb/plugin-kit-web/components/dialog/pk-dialog.js'),
                ]);
                await customElements.whenDefined('pk-dialog');
                this.richTextDialog = new RichTextCellDialog(this.settings);
            }

            const value = await this.richTextDialog.open(
                column.heading.trim(),
                this.contentRows[rowIndex]?.[columnId],
            );

            if (value !== null) {
                this.rowsTable.setCellValue(rowIndex, columnId, value);
                // The change rebuilt the cell's button, which had focus.
                this.rowsTable.querySelector<HTMLElement>(`[slot="${CSS.escape(getCustomCellSlotName(rowId, columnId))}"]`)?.focus({ preventScroll: true });
            }
        } finally {
            this.richTextEditorOpen = false;
        }
    }

    private async editRichTextCellInline(rowId: string, columnId: string): Promise<void> {
        if (this.inlineRichTextOpening) {
            return;
        }

        this.inlineRichTextOpening = true;
        const opening = new AbortController();

        try {
            await this.closeInlineRichTextEditor(true);

            const rowIndex = this.contentRows.findIndex((row) => String(row._id) === rowId);
            const column = this.columns.find((item) => item._id === columnId);
            const table = this.rowsTable;

            if (rowIndex === -1 || !column || !table) {
                return;
            }

            // Rebuild previews after a previous inline editor committed; the
            // activation target is identified by row/column rather than DOM identity.
            table.rows = this.contentRows;
            this.inlineRichTextOpening = false;
            this.mountRichTextCells(table);
            this.inlineRichTextOpening = true;

            const slot = getCustomCellSlotName(rowId, columnId);
            const trigger = Array.from(table.querySelectorAll<HTMLElement>('[data-tablemaker-richtext-cell]'))
                .find((element) => element.slot === slot);

            if (!trigger) {
                return;
            }

            const source = document.createElement('div');
            source.dataset.tablemakerRichtextCell = '';
            source.className = 'tm-richtext-inline-source';
            source.slot = slot;
            const saved = this.contentRows[rowIndex]?.[columnId];
            source.innerHTML = String(saved ?? '');
            this.unobserveRichTextPreview(trigger);
            trigger.replaceWith(source);

            this.inlineRichTextHost = source;
            this.inlineRichTextCell = { rowId, columnId };
            this.watchLoadingRichTextCell(source, trigger, opening);

            const {
                limitRichTextFormats,
                loadCraftCkeditor,
                richTextEditorConfig,
                trackRichTextValue,
            } = await import('./RichTextCellDialog.js');
            const { createInline, plugins } = await loadCraftCkeditor(this.settings.richTextToolbar);

            // Destroying an editor empties its cell, which could move a control that's still being pressed.
            if (opening.signal.aborted) {
                return;
            }

            const editor = await createInline(source, {
                ...richTextEditorConfig(this.settings),
                accessibleFieldName: column.heading.trim()
                    ? Craft.t('tablemaker', 'Edit rich text for “{heading}”', { heading: column.heading.trim() })
                    : Craft.t('tablemaker', 'Edit rich text'),
                plugins,
            });

            if (this.inlineRichTextHost !== source || !source.isConnected) {
                await editor.destroy();
                return;
            }

            this.inlineRichTextEditor = editor;
            this.readInlineRichTextValue = trackRichTextValue(editor, saved);
            this.inlineRichTextForm = this.root.closest('form');
            limitRichTextFormats(editor, this.settings.richTextToolbar);
            editor.model.document.on('change:data', this.handleInlineRichTextChange);
            document.addEventListener('pointerdown', this.handleInlineRichTextPointerDown, true);
            document.addEventListener('focusin', this.handleInlineRichTextFocusIn, true);
            window.addEventListener('keydown', this.handleInlineRichTextKeyDown, true);
            window.addEventListener('beforeunload', this.handleInlineRichTextBeforeUnload);
            this.inlineRichTextForm?.addEventListener('submit', this.handleInlineRichTextSubmit, true);
            editor.editing.view.focus();
        } catch (exception) {
            console.error(exception);

            if (!opening.signal.aborted) {
                this.inlineRichTextHost?.remove();
                this.inlineRichTextHost = null;
                this.inlineRichTextCell = null;
            }
        } finally {
            // Someone who moved on may have opened another cell since.
            if (!opening.signal.aborted) {
                opening.abort();
                this.inlineRichTextOpening = false;

                if (!this.inlineRichTextEditor && this.rowsTable) {
                    this.mountRichTextCells(this.rowsTable);
                }
            }
        }
    }

    /**
     * The first editor on a page can take seconds to load. If someone moves on before it's ready, give up
     * on it, so it doesn't take the focus and put what they're typing in the cell.
     */
    private watchLoadingRichTextCell(source: HTMLElement, trigger: HTMLElement, opening: AbortController): void {
        const restorePreview = (): void => {
            const preview = trigger.firstElementChild;

            if (source.isConnected && preview instanceof HTMLElement) {
                source.replaceWith(trigger);
                this.observeRichTextPreview(preview);
            }
        };
        const leave = (event: Event): void => {
            if (this.isInlineRichTextEventInside(event)) {
                return;
            }

            opening.abort();
            this.inlineRichTextHost = null;
            this.inlineRichTextCell = null;
            this.inlineRichTextOpening = false;

            if (event.type !== 'pointerdown') {
                restorePreview();

                // Tab then carries on from this cell, as it would have before the cell was opened.
                if (event.type === 'keydown') {
                    trigger.focus({ preventScroll: true });
                }

                return;
            }

            // The preview can be shorter. Wait until the press is over, so the pressed control stays under
            // the pointer and gets its click.
            const press = new AbortController();
            const release = (): void => {
                press.abort();
                window.setTimeout(restorePreview, 100);
            };
            window.addEventListener('pointerup', release, { capture: true, signal: press.signal });
            window.addEventListener('pointercancel', release, { capture: true, signal: press.signal });
        };

        const isInTable = (event: Event): boolean => Boolean(this.rowsTable && event.composedPath().includes(this.rowsTable));
        const options = { capture: true, signal: opening.signal };
        document.addEventListener('pointerdown', leave, options);
        document.addEventListener('click', (event) => {
            // A screen reader can press another cell or button without a pointer.
            if (event.detail === 0 && isInTable(event)) {
                leave(event);
            }
        }, options);
        document.addEventListener('focusin', (event) => {
            // The table can move the focus itself while someone waits.
            if (!isInTable(event)) {
                leave(event);
            }
        }, options);
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Tab') {
                leave(event);
            }
        }, options);
    }

    /** Flush the live editor into the hidden field before Craft serializes the form. */
    private commitInlineRichTextValue(): void {
        const readValue = this.readInlineRichTextValue;
        this.clearInlineRichTextSyncTimer();

        const cell = this.inlineRichTextCell;

        if (!this.inlineRichTextEditor || !readValue || !cell) {
            return;
        }

        const rowIndex = this.contentRows.findIndex((row) => String(row._id) === cell.rowId);
        const value = readValue();

        if (rowIndex !== -1 && this.contentRows[rowIndex][cell.columnId] !== value) {
            // The table keeps its own copy of the rows, so write through it. Otherwise its
            // next change would restore the cell's previous content.
            this.rowsTable?.setCellValue(rowIndex, cell.columnId, value);
        }
    }

    /** Commit immediately so a Save click sees the value before async editor teardown. */
    private closeInlineRichTextEditor(commit: boolean): Promise<void> {
        if (this.inlineRichTextClosing) {
            return this.inlineRichTextClosing;
        }

        const editor = this.inlineRichTextEditor;
        const host = this.inlineRichTextHost;
        if (!editor) {
            return Promise.resolve();
        }

        if (commit) {
            this.commitInlineRichTextValue();
        }

        this.clearInlineRichTextSyncTimer();

        editor.model.document.off('change:data', this.handleInlineRichTextChange);
        document.removeEventListener('pointerdown', this.handleInlineRichTextPointerDown, true);
        document.removeEventListener('focusin', this.handleInlineRichTextFocusIn, true);
        window.removeEventListener('keydown', this.handleInlineRichTextKeyDown, true);
        window.removeEventListener('beforeunload', this.handleInlineRichTextBeforeUnload);
        this.inlineRichTextForm?.removeEventListener('submit', this.handleInlineRichTextSubmit, true);
        this.inlineRichTextEditor = null;
        this.readInlineRichTextValue = null;
        this.inlineRichTextHost = null;
        this.inlineRichTextCell = null;
        this.inlineRichTextForm = null;

        const closing = (async(): Promise<void> => {
            try {
                await editor.destroy();
            } finally {
                host?.remove();

                if (!this.inlineRichTextOpening && this.rowsTable) {
                    this.rowsTable.rows = this.contentRows;
                    this.mountRichTextCells(this.rowsTable);
                }
            }
        })();

        this.inlineRichTextClosing = closing;
        void closing.finally(() => {
            if (this.inlineRichTextClosing === closing) {
                this.inlineRichTextClosing = null;
            }
        });

        return closing;
    }

    private syncValueBlob(): void {
        if (!this.hiddenInput) {
            return;
        }

        this.hiddenInput.value = serializeValueBlob(
            this.columns,
            this.submittedRows(),
            this.settings,
            this.caption,
            this.colspans,
        );
    }
}
