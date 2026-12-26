import type { PkEditableTable } from '@verbb/plugin-kit-web/components/editable-table/pk-editable-table.js';

let styles: CSSStyleSheet | null = null;

/**
 * Firefox reads a custom cell's `height: 100%` as the row's minimum height, so
 * taller content is drawn over the next row. Let the content set the height,
 * and keep it at the top of a row that another cell has made taller.
 */
export const growRowsToContent = async(table: PkEditableTable): Promise<void> => {
    if (!CSS.supports('-moz-appearance', 'none')) {
        return;
    }

    await table.updateComplete;

    if (!table.shadowRoot) {
        return;
    }

    if (!styles) {
        styles = new CSSStyleSheet();
        styles.replaceSync(`
            .cell-slot { height: auto; }
            tbody td:has(> .cell-slot) { vertical-align: top; }
        `);
    }

    table.shadowRoot.adoptedStyleSheets = [...table.shadowRoot.adoptedStyleSheets, styles];
};
