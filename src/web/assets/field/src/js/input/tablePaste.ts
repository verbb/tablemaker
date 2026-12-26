import type { PkEditableTable } from '@verbb/plugin-kit-web/components/editable-table/pk-editable-table.js';

/** The table cell holding the focused control, including controls in custom cells. */
const focusedCell = (table: PkEditableTable): { control: Element; cell: Element } | null => {
    const inner = table.shadowRoot?.activeElement;
    const outer = (table.getRootNode() as Document | ShadowRoot).activeElement;
    const control = inner ?? (outer !== table && table.contains(outer) ? outer : null);
    // A custom cell's control is a child of the table, shown through a slot in its cell.
    const slotted = inner ? null : [...table.children].find((child) => child.contains(control))?.assignedSlot;
    const cell = (inner ?? slotted)?.closest('td');

    return control && cell ? { control, cell } : null;
};

const isRowsAndColumns = (event: ClipboardEvent): boolean => {
    return /[\t\r\n]/.test(event.clipboardData?.getData('text/plain').replace(/^[\r\n ]+|[\r\n ]+$/g, '') ?? '');
};

/**
 * Browsers send a paste to the text selection, which stays in a Date cell after
 * a button, dropdown or checkbox is focused. Send pasted rows and columns to the
 * focused cell instead, and never to a cell without the focus or the last press.
 */
export const pasteIntoFocusedCell = (table: PkEditableTable): void => {
    let pressedCell: HTMLTableCellElement | undefined;

    // The calendar in a Date cell has table cells of its own.
    const isTableCell = (target: EventTarget): target is HTMLTableCellElement => {
        return target instanceof HTMLTableCellElement && target.getRootNode() === table.shadowRoot;
    };

    const redirectPaste = (event: ClipboardEvent): void => {
        // `:focus-within` misses an option in a cell's open list in Chrome.
        if (!table.contains((table.getRootNode() as Document | ShadowRoot).activeElement)) {
            document.removeEventListener('paste', redirectPaste, true);
            return;
        }

        const focused = focusedCell(table);

        // Pressing beside a checkbox or row button leaves the focus in, or moves it to, another cell.
        if (!focused || (pressedCell && pressedCell !== focused.cell)) {
            return;
        }

        if (event.composedPath().includes(focused.cell) || !isRowsAndColumns(event)) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        // Firefox ignores `clipboardData` given to a new `ClipboardEvent`.
        const paste = new Event('paste', { bubbles: true, cancelable: true, composed: true });
        Object.defineProperty(paste, 'clipboardData', { value: event.clipboardData });
        focused.control.dispatchEvent(paste);
    };

    // Firefox can send the paste outside the table, so listen on the page while the table has the focus.
    table.addEventListener('focusin', () => document.addEventListener('paste', redirectPaste, true));

    table.addEventListener('paste', (event) => {
        const cell = event.composedPath().find(isTableCell);

        if (cell && cell !== pressedCell && cell !== focusedCell(table)?.cell && isRowsAndColumns(event)) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, true);

    table.addEventListener('pointerdown', (event) => {
        const path = event.composedPath();
        const cell = path.find(isTableCell);
        const isRowButton = cell?.matches('.actions') && path.slice(0, path.indexOf(cell)).some((target) => {
            return target instanceof Element && target.localName.startsWith('pk-') && !target.matches('[disabled]');
        });

        // A row button can move the focus to another row.
        pressedCell = isRowButton ? undefined : cell;
    }, true);

    // The keyboard can move the focus to another cell, and so can coming back to the table.
    table.addEventListener('keydown', (event) => {
        if (event.key === 'Tab') {
            pressedCell = undefined;
        }
    }, true);
    table.addEventListener('focusout', (event) => {
        // Switching windows has no `relatedTarget`, and comes back to the same place.
        if (event.relatedTarget instanceof Node && !table.contains(event.relatedTarget)) {
            pressedCell = undefined;
        }
    });
};
