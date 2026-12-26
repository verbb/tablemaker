import { afterEach, describe, expect, it, vi } from 'vitest';
import { getCustomCellSlotName } from '@verbb/plugin-kit-web/components/editable-table/pk-editable-table.js';

import { columnTypeHasOptions, craftTypeToPk, registerServerColumnTypes } from './columnTypeMap.js';
import { CustomCells } from './CustomCells.js';
import {
    getColumnTypeDefinition,
    installColumnTypeQueue,
    registerColumnType,
    type TableMakerCellContext,
} from './customColumnTypes.js';
import {
    contentNewRowDefaults,
    contentSchemaColumns,
    seedColumns,
    seedContentRows,
    serializeValueBlob,
} from './shared.js';
import type { ColumnDefinition } from './types.js';

/** Just enough of an element for the custom-cell controller, without a DOM runtime. */
class FakeElement {
    className = '';
    slot = '';
    title = '';
    textContent = '';
    parentElement: FakeElement | null = null;
    children: FakeElement[] = [];
    isConnected = true;

    appendChild(child: FakeElement): FakeElement {
        child.remove();
        child.parentElement = this;
        this.children.push(child);
        return child;
    }

    replaceChildren(...children: FakeElement[]): void {
        this.children.forEach((child) => { child.parentElement = null; });
        this.children = [];
        children.forEach((child) => this.appendChild(child));
    }

    remove(): void {
        if (this.parentElement) {
            this.parentElement.children = this.parentElement.children.filter((child) => child !== this);
            this.parentElement = null;
        }
    }
}

const column = (id: string, type: string, extra: Partial<ColumnDefinition> = {}): ColumnDefinition => ({
    _id: id, heading: id, width: '', align: 'left', type, options: [], ...extra,
});

const stubDom = (): void => {
    vi.stubGlobal('document', { createElement: () => new FakeElement() });
    vi.stubGlobal('Craft', { t: (_category: string, message: string) => message });
};

describe('custom column types', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('registers definitions queued before and after Table Maker loads', () => {
        const render = () => new FakeElement() as unknown as HTMLElement;
        const target = { TableMakerColumnTypes: [{ handle: 'queued-early', render }] } as unknown as Window;
        const error = vi.spyOn(console, 'error').mockImplementation(() => undefined);

        installColumnTypeQueue(target);
        target.TableMakerColumnTypes?.push({ handle: 'queued-late', render });
        target.TableMakerColumnTypes?.push({ handle: '' } as never);

        expect(getColumnTypeDefinition('queued-early')?.render).toBe(render);
        expect(getColumnTypeDefinition('queued-late')?.render).toBe(render);
        expect(error).toHaveBeenCalledOnce();

        // A second install keeps the live queue rather than replacing it.
        const queue = target.TableMakerColumnTypes;
        installColumnTypeQueue(target);
        expect(target.TableMakerColumnTypes).toBe(queue);
        error.mockRestore();
    });

    it('configures cells from the server registry and keeps unregistered types read-only', () => {
        registerServerColumnTypes({
            rating: { input: 'custom', defaultValue: 3 },
            percent: { input: 'number' },
            tags: { input: 'custom', hasOptions: true },
        });

        const columns = [
            column('col0', 'rating'),
            column('col1', 'percent'),
            column('col2', 'tags', { options: [{ label: 'New', value: 'new', default: true }] }),
            column('col3', 'retired'),
        ];
        const schema = contentSchemaColumns(columns);

        expect(schema.map((item) => item.type)).toEqual(['custom', 'number', 'custom', 'custom']);
        expect(schema[2].options).toEqual([{ label: 'New', value: 'new' }]);
        expect(contentNewRowDefaults(columns)).toEqual({ col0: 3, col1: '', col2: 'new', col3: '' });
        // A type with options can set its own default, which wins over the first option.
        registerServerColumnTypes({ chips: { input: 'custom', hasOptions: true, defaultValue: [] } });
        expect(contentNewRowDefaults([
            column('col0', 'chips', { options: [{ label: 'New', value: 'new', default: true }] }),
        ])).toEqual({ col0: [] });
        registerServerColumnTypes({
            rating: { input: 'custom', defaultValue: 3 },
            percent: { input: 'number' },
            tags: { input: 'custom', hasOptions: true },
        });
        expect(columnTypeHasOptions('tags')).toBe(true);
        expect(craftTypeToPk('singleline')).toBe('text');
        expect(craftTypeToPk('heading')).toBe('text');
    });

    it('round-trips structured values for custom and unregistered columns', () => {
        registerServerColumnTypes({ rating: { input: 'custom', defaultValue: 3 } });

        const settings = {
            name: 'custom',
            columns: {
                col0: { heading: 'Rating', type: 'rating' },
                col1: { heading: 'Legacy', type: 'retired' },
                col2: { heading: 'Text', type: 'singleline' },
            },
            rows: { row0: { col0: { stars: 4 }, col1: ['a', 'b'], col2: { stray: true } } },
        };
        const columns = seedColumns(settings);
        const payload = JSON.parse(serializeValueBlob(columns, seedContentRows(settings, columns), settings));

        expect(payload.rows.row0).toEqual({ col0: { stars: 4 }, col1: ['a', 'b'], col2: '' });
    });

    it('submits the saved options of an unregistered type', () => {
        const options = [{ label: 'Open', value: 'open', default: true }];
        const settings = {
            name: 'custom',
            columns: {
                col0: { heading: 'Status', type: 'retired', options },
                col1: { heading: 'Legacy', type: 'retired' },
                col2: { heading: 'Text', type: 'singleline', options },
            },
            rows: { row0: { col0: 'open' } },
        };
        const columns = seedColumns(settings);
        const payload = JSON.parse(serializeValueBlob(columns, seedContentRows(settings, columns), settings));

        expect(payload.columns.col0.options).toEqual(options);
        expect(payload.columns.col1).not.toHaveProperty('options');
        expect(payload.columns.col2).not.toHaveProperty('options');
    });

    it('gives an editor options only when its type uses them', () => {
        stubDom();
        registerServerColumnTypes({ plain: { input: 'custom' }, choices: { input: 'custom', hasOptions: true } });

        const render = vi.fn((_context: TableMakerCellContext) => new FakeElement() as unknown as HTMLElement);
        registerColumnType({ handle: 'plain', render });
        registerColumnType({ handle: 'choices', render });

        // Both columns were dropdowns before their type was changed.
        const options = [{ label: 'New', value: 'new' }];
        const columns = [column('col0', 'plain', { options }), column('col1', 'choices', { options })];
        new CustomCells(vi.fn()).sync(
            new FakeElement() as unknown as HTMLElement, columns, [{ _id: 'row0', col0: '', col1: '' }], false,
        );

        expect(render.mock.calls.map(([context]) => context.column.options)).toEqual([[], options]);
    });

    it('keeps editors mounted while they write values, and updates them for outside changes', () => {
        stubDom();
        registerServerColumnTypes({ counter: { input: 'custom', defaultValue: 0 } });

        const render = vi.fn((context: TableMakerCellContext) => {
            const element = new FakeElement();
            element.textContent = String(context.value);
            return element as unknown as HTMLElement;
        });
        const update = vi.fn((element: HTMLElement, context: TableMakerCellContext) => {
            element.textContent = String(context.value);
        });
        const destroy = vi.fn();
        registerColumnType({ handle: 'counter', render, update, destroy });

        const table = new FakeElement();
        const columns = [column('col0', 'counter'), column('col1', 'singleline')];
        let rows = [{ _id: 'row0', col0: 1, col1: 'A' }, { _id: 'row1', col0: 2, col1: 'B' }];
        const cells = new CustomCells((rowId, columnId, value) => {
            // The table hands back rebuilt rows after a write, like pk-change.
            rows = rows.map((row) => row._id === rowId ? { ...row, [columnId]: value } : { ...row });
            cells.sync(table as unknown as HTMLElement, columns, rows, false);
        });

        cells.sync(table as unknown as HTMLElement, columns, rows, false);
        expect(render).toHaveBeenCalledTimes(2);
        expect(table.children.map((wrapper) => wrapper.slot)).toHaveLength(2);
        expect(render.mock.calls[0][0].column).toMatchObject({ id: 'col0', type: 'counter' });

        render.mock.calls[0][0].setValue(5);
        expect(rows[0].col0).toBe(5);
        expect(render).toHaveBeenCalledTimes(2);
        expect(update).not.toHaveBeenCalled();

        rows = [{ ...rows[0], col0: 9 }, rows[1]];
        cells.sync(table as unknown as HTMLElement, columns, rows, false);
        expect(update).toHaveBeenCalledOnce();
        expect(table.children[0].children[0].textContent).toBe('9');

        cells.sync(table as unknown as HTMLElement, columns, [rows[0]], false);
        expect(destroy).toHaveBeenCalledOnce();
        expect(table.children).toHaveLength(1);

        // Disabling the field renders the editors again with the new state.
        cells.sync(table as unknown as HTMLElement, columns, [rows[0]], true);
        expect(render).toHaveBeenCalledTimes(3);
        expect(render.mock.calls[2][0].disabled).toBe(true);
    });

    it('leaves covered cells to the merged placeholder', () => {
        stubDom();
        registerServerColumnTypes({ covered: { input: 'custom' } });

        const destroy = vi.fn();
        registerColumnType({
            handle: 'covered',
            render: () => new FakeElement() as unknown as HTMLElement,
            destroy,
        });

        const table = new FakeElement();
        const columns = [column('col0', 'covered'), column('col1', 'covered')];
        const rows = [{ _id: 'row0', col0: 'A', col1: 'B' }];
        const cells = new CustomCells(vi.fn());
        const slots = () => table.children.map((wrapper) => wrapper.slot).sort();
        const both = [getCustomCellSlotName('row0', 'col0'), getCustomCellSlotName('row0', 'col1')].sort();

        cells.sync(table as unknown as HTMLElement, columns, rows, false);
        expect(slots()).toEqual(both);

        // Merging removes the covered editor, and unmerging brings it back.
        cells.sync(table as unknown as HTMLElement, columns, rows, false, (_rowId, columnId) => columnId === 'col1');
        expect(slots()).toEqual([getCustomCellSlotName('row0', 'col0')]);
        expect(destroy).toHaveBeenCalledOnce();

        cells.sync(table as unknown as HTMLElement, columns, rows, false);
        expect(slots()).toEqual(both);
    });

    it('builds one editor for each cell when editors set a value while rendering', () => {
        stubDom();
        registerServerColumnTypes({ prefill: { input: 'custom' } });

        const render = vi.fn((context: TableMakerCellContext) => {
            const element = new FakeElement();
            // A new object each time, like an editor that saves all its inputs at once.
            const value = { text: `${context.rowId} default` };
            element.textContent = value.text;
            context.setValue(value);

            return element as unknown as HTMLElement;
        });
        const update = vi.fn();
        const destroy = vi.fn();

        const table = new FakeElement();
        const columns = [column('col0', 'prefill')];
        let rows: { _id: string; col0: unknown }[] = [{ _id: 'row0', col0: '' }, { _id: 'row1', col0: '' }, { _id: 'row2', col0: '' }];
        const cells = new CustomCells((rowId, columnId, value) => {
            rows = rows.map((row) => row._id === rowId ? { ...row, [columnId]: value } : { ...row });
            cells.sync(table as unknown as HTMLElement, columns, rows, false);
        });

        // Existing rows get the editor when it registers, and a new row when it's added.
        cells.sync(table as unknown as HTMLElement, columns, rows, false);
        registerColumnType({ handle: 'prefill', render, update, destroy });
        rows = [...rows, { _id: 'row3', col0: '' }];
        cells.sync(table as unknown as HTMLElement, columns, rows, false);

        expect(render).toHaveBeenCalledTimes(4);
        expect(table.children.map((wrapper) => wrapper.slot)).toEqual(rows.map((row) => getCustomCellSlotName(row._id, 'col0')));
        expect(table.children.map((wrapper) => wrapper.children[0].textContent)).toEqual(['row0 default', 'row1 default', 'row2 default', 'row3 default']);
        expect(rows.map((row) => row.col0)).toEqual(rows.map((row) => ({ text: `${row._id} default` })));
        // The editors already show what they set.
        expect(update).not.toHaveBeenCalled();
        expect(destroy).not.toHaveBeenCalled();

        cells.sync(table as unknown as HTMLElement, columns, [], false);
        expect(destroy).toHaveBeenCalledTimes(4);
        expect(table.children).toHaveLength(0);
    });

    it('stops when an editor changes its value each time it renders', () => {
        stubDom();
        registerServerColumnTypes({ growing: { input: 'custom' } });
        const error = vi.spyOn(console, 'error').mockImplementation(() => undefined);

        const render = vi.fn((context: TableMakerCellContext) => {
            const items = Array.isArray(context.value) ? [...context.value] : [];

            // Give up eventually, so a missing limit fails the test instead of hanging it.
            if (render.mock.calls.length < 100) {
                context.setValue(items);
                items.push('added after saving');
            }

            return new FakeElement() as unknown as HTMLElement;
        });
        registerColumnType({ handle: 'growing', render });

        const table = new FakeElement();
        const columns = [column('col0', 'growing')];
        let rows: { _id: string; col0: unknown }[] = [{ _id: 'row0', col0: '' }];
        const cells = new CustomCells((rowId, columnId, value) => {
            rows = rows.map((row) => row._id === rowId ? { ...row, [columnId]: value } : { ...row });
            cells.sync(table as unknown as HTMLElement, columns, rows, false);
        });

        cells.sync(table as unknown as HTMLElement, columns, rows, false);
        expect(render.mock.calls.length).toBeLessThan(100);
        expect(table.children).toHaveLength(1);
        expect(error).toHaveBeenCalledOnce();

        // Later changes still reach the table.
        rows = [...rows, { _id: 'row1', col0: '' }];
        cells.sync(table as unknown as HTMLElement, columns, rows, false);
        expect(table.children).toHaveLength(2);
        error.mockRestore();
    });

    it('shows unregistered values read-only until their editor is registered', () => {
        stubDom();
        registerServerColumnTypes({ late: { input: 'custom' } });

        const table = new FakeElement();
        const columns = [column('col0', 'late'), column('col1', 'retired')];
        const rows = [{ _id: 'row0', col0: 'Saved', col1: { kept: true } }];
        const onChange = vi.fn();
        const cells = new CustomCells(onChange);

        cells.sync(table as unknown as HTMLElement, columns, rows, false);
        const previews = table.children.map((wrapper) => wrapper.children[0]);
        expect(previews.map((preview) => preview.className)).toEqual(['tm-custom-cell-unavailable', 'tm-custom-cell-unavailable']);
        expect(previews.map((preview) => preview.textContent)).toEqual(['Saved', '{"kept":true}']);

        const render = vi.fn(() => new FakeElement() as unknown as HTMLElement);
        registerColumnType({ handle: 'late', render });

        expect(render).toHaveBeenCalledOnce();
        // Slot names place each cell, so the replacement's DOM position doesn't matter.
        const bySlot = Object.fromEntries(table.children.map((wrapper) => [wrapper.slot, wrapper.children[0].className]));
        expect(bySlot).toEqual({
            [getCustomCellSlotName('row0', 'col0')]: '',
            [getCustomCellSlotName('row0', 'col1')]: 'tm-custom-cell-unavailable',
        });
        expect(table.children).toHaveLength(2);
        expect(onChange).not.toHaveBeenCalled();
    });
});
