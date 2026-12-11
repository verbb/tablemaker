import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { MergeCellsDialog } from './MergeCellsDialog.js';
import {
    clearCoveredCells,
    isCoveredCell,
    normalizeColspans,
    remapColspans,
    resolveRowColspans,
    serializeValueBlob,
} from './shared.js';
import type { ColumnDefinition } from './types.js';

const column = (id: string, type = 'singleline', heading = id): ColumnDefinition => ({
    _id: id, heading, type, width: '', align: 'left', options: [],
});

describe('column spans', () => {
    it('resolves spans, covered cells and the row end like the server', () => {
        const ids = ['col0', 'col1', 'col2', 'col3'];

        expect(resolveRowColspans(ids, { col1: '9', col2: 2, col3: 2 }))
            .toEqual({ col0: 1, col1: 3, col2: 0, col3: 0 });
        expect(resolveRowColspans(ids, { col0: 2, col3: 3 }))
            .toEqual({ col0: 2, col1: 0, col2: 1, col3: 1 });

        for (const invalid of [1.5, 'two', true, ['2'], null, -2, '', 1]) {
            expect(resolveRowColspans(ids, { col0: invalid })).toEqual({ col0: 1, col1: 1, col2: 1, col3: 1 });
        }
    });

    it('keeps only spans on existing rows and columns', () => {
        expect(normalizeColspans({
            row0: { col0: 2, missing: 3 },
            row1: { col2: 2 },
            gone: { col0: 2 },
        }, ['col0', 'col1', 'col2'], ['row0', 'row1'])).toEqual({ row0: { col0: 2 } });
        expect(normalizeColspans({ row0: { col0: 2 } }, ['col0'], ['row0'])).toEqual({});
        expect(normalizeColspans(null, ['col0', 'col1'], ['row0'])).toEqual({});
    });

    it('never lets a column change make a span cover a different column', () => {
        const spans = { row0: { col0: 3 }, row1: { col1: 2 } };
        const before = ['col0', 'col1', 'col2', 'col3'];

        // Deleting a covered column shrinks the span.
        expect(remapColspans(spans, before, ['col0', 'col2', 'col3'])).toEqual({ row0: { col0: 2 } });
        // A column inserted inside a span ends it there.
        expect(remapColspans(spans, before, ['col0', 'col1', 'colNew', 'col2', 'col3']))
            .toEqual({ row0: { col0: 2 } });
        // Moving the first column away drops spans it no longer reaches.
        expect(remapColspans(spans, before, ['col1', 'col2', 'col0', 'col3'])).toEqual({ row1: { col1: 2 } });
        // Deleting the first column removes the span.
        expect(remapColspans(spans, before, ['col1', 'col2', 'col3'])).toEqual({ row1: { col1: 2 } });
        expect(remapColspans(spans, before, before)).toEqual(spans);
    });

    it('clears covered cells without touching rows that have no spans', () => {
        const columns = [column('col0'), column('col1', 'checkbox'), column('col2'), column('col3', 'select')];
        const plain = { _id: 'row1', col0: 'a', col1: true, col2: 'b', col3: 'c' };
        const cleared = clearCoveredCells(columns, [
            { _id: 'row0', col0: 'Wide', col1: true, col2: 'Hidden', col3: 'pro' },
            plain,
        ], { row0: { col0: 4 } });

        expect(cleared[0]).toEqual({ _id: 'row0', col0: 'Wide', col1: false, col2: '', col3: '' });
        expect(cleared[1]).toBe(plain);
        expect(isCoveredCell({ row0: { col0: 4 } }, ['col0', 'col1', 'col2', 'col3'], 'row0', 'col3')).toBe(true);
        expect(isCoveredCell({ row0: { col0: 4 } }, ['col0', 'col1', 'col2', 'col3'], 'row0', 'col0')).toBe(false);
    });

    it('serializes spans in the same shape as the server snapshot', () => {
        const columns = [column('col0', 'singleline', 'A'), column('col1', 'checkbox', 'B'), column('col2', 'singleline', 'C')];
        const rows = [
            { _id: 'row0', col0: 'Wide', col1: true, col2: 'Pasted into a covered cell' },
            { _id: 'row1', col0: 'x', col1: false, col2: 'y' },
        ];

        // Matches "serializes spans in the same shape as the browser serializer" in tests/Unit/ColspanTest.php.
        expect(serializeValueBlob(columns, rows, { name: 'merged', columns: {}, rows: {} }, 'Plans', { row0: { col0: 3 } }))
            .toBe('{"columns":{"col0":{"heading":"A","type":"singleline","width":"","align":"left"},"col1":{"heading":"B","type":"checkbox","width":"","align":"left"},"col2":{"heading":"C","type":"singleline","width":"","align":"left"}},"rows":{"row0":{"col0":"Wide","col1":false,"col2":""},"row1":{"col0":"x","col1":false,"col2":"y"}},"colspans":{"row0":{"col0":3}},"caption":"Plans"}');

        // Without spans the blob is unchanged.
        expect(serializeValueBlob(columns, rows, { name: 'merged', columns: {}, rows: {} }))
            .toBe(serializeValueBlob(columns, rows, { name: 'merged', columns: {}, rows: {} }, '', {}));
        expect(serializeValueBlob(columns, rows, { name: 'merged', columns: {}, rows: {} })).not.toContain('colspans');
    });

    it('serializes spans on new rows and columns under their canonical keys', () => {
        const payload = JSON.parse(serializeValueBlob(
            [column('col_tmp'), column('col0')],
            [{ _id: 'etr_new', col_tmp: 'Wide', col0: 'Covered' }, { _id: 'row0', col_tmp: '', col0: '' }],
            { name: 'merged', columns: {}, rows: {} },
            '',
            { etr_new: { col_tmp: 2 } },
        ));

        expect(payload.colspans).toEqual({ row1: { col1: 2 } });
        expect(payload.rows.row1).toEqual({ col1: 'Wide', col0: '' });
    });
});

describe('merge cells dialog', () => {
    beforeEach(() => {
        vi.stubGlobal('Craft', {
            t: (_category: string, message: string, params: Record<string, unknown> = {}) => message.replace(/\{(\w+)\}/g, (_, key) => String(params[key] ?? '')),
        });
    });

    afterEach(() => vi.unstubAllGlobals());

    it('offers spans to the row end and shows covered cells as static text', async () => {
        const dialog = new MergeCellsDialog();
        const state = dialog as any;
        vi.spyOn(state, 'mount').mockImplementation(() => undefined);
        const pending = dialog.open([column('col0', 'singleline', 'Plan'), column('col1', 'singleline', ' '), column('col2')], { col0: 2 });

        expect(state.spanRows()).toEqual([
            { _id: 'col0', column: 'Plan', span: '2' },
            { _id: 'col1', column: 'Column 2', span: 'Merged' },
            { _id: 'col2', column: 'col2', span: '1' },
        ]);
        expect(state.modifySpanColumn({ _id: 'col0' }, 'span')).toEqual({ options: ['1', '2', '3'] });
        expect(state.modifySpanColumn({ _id: 'col1' }, 'span')).toEqual({ type: 'label' });
        expect(state.modifySpanColumn({ _id: 'col2' }, 'span')).toEqual({ options: ['1'] });
        expect(state.modifySpanColumn({ _id: 'col0' }, 'column')).toBeNull();

        state.close(null);
        await expect(pending).resolves.toBeNull();
    });

    it('drops spans that a widened cell now covers', async () => {
        const dialog = new MergeCellsDialog();
        const state = dialog as any;
        vi.spyOn(state, 'mount').mockImplementation(() => undefined);
        const pending = dialog.open([column('col0'), column('col1'), column('col2'), column('col3')], { col1: 2 });

        state.applyRows([
            { _id: 'col0', span: '3' },
            { _id: 'col1', span: '2' },
            { _id: 'col2', span: 'Merged' },
            { _id: 'col3', span: '1' },
        ]);
        expect(state.spans).toEqual({ col0: 3 });

        // Narrowing again leaves the uncovered cells single.
        state.applyRows([
            { _id: 'col0', span: '1' },
            { _id: 'col1', span: 'Merged' },
            { _id: 'col2', span: 'Merged' },
            { _id: 'col3', span: '1' },
        ]);
        expect(state.spans).toEqual({});

        state.applyRows([
            { _id: 'col0', span: '1' },
            { _id: 'col1', span: '1' },
            { _id: 'col2', span: '2' },
            { _id: 'col3', span: '1' },
        ]);
        state.close({ ...state.spans });
        await expect(pending).resolves.toEqual({ col2: 2 });
    });
});
