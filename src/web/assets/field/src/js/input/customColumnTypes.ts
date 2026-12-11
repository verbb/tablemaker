import type { DropdownOption } from './options.js';

/** What a custom cell editor knows about the cell it edits. */
export interface TableMakerCellContext {
    /** The cell's current value, as the PHP column type's `getEditorValue()` returned it. */
    value: unknown;
    rowId: string;
    column: {
        id: string;
        heading: string;
        type: string;
        options: DropdownOption[];
    };
    disabled: boolean;
    /** Write a new value for the cell. It's submitted with the rest of the table. */
    setValue: (value: unknown) => void;
}

/** A JavaScript cell editor for a column type whose PHP class uses the `custom` input type. */
export interface TableMakerColumnTypeDefinition {
    /** The column type's handle, matching its PHP class's `handle()`. */
    handle: string;
    /** Build the editor for one cell. */
    render: (context: TableMakerCellContext) => HTMLElement;
    /**
     * Show a value that changed outside the editor, such as after undo or a type
     * change. Without it, the cell is rendered again.
     */
    update?: (element: HTMLElement, context: TableMakerCellContext) => void;
    /** Clean up when the cell is removed. */
    destroy?: (element: HTMLElement) => void;
}

interface ColumnTypeQueue {
    push: (...definitions: TableMakerColumnTypeDefinition[]) => number;
}

declare global {
    interface Window {
        TableMakerColumnTypes?: TableMakerColumnTypeDefinition[] | ColumnTypeQueue;
    }
}

const definitions = new Map<string, TableMakerColumnTypeDefinition>();
const listeners = new Set<() => void>();

const isDefinition = (definition: unknown): definition is TableMakerColumnTypeDefinition => {
    const candidate = definition as Partial<TableMakerColumnTypeDefinition> | null;

    return Boolean(candidate)
        && typeof candidate?.handle === 'string'
        && candidate.handle !== ''
        && typeof candidate.render === 'function';
};

export const registerColumnType = (definition: TableMakerColumnTypeDefinition): void => {
    if (!isDefinition(definition)) {
        console.error('Table Maker column types need a `handle` and a `render()` function.', definition);
        return;
    }

    definitions.set(definition.handle, definition);
    // Inputs mounted before the definition arrived swap in the real editor.
    listeners.forEach((listener) => listener());
};

export const getColumnTypeDefinition = (handle: string): TableMakerColumnTypeDefinition | null => {
    return definitions.get(handle) ?? null;
};

/** Subscribe to registrations. Returns the unsubscribe function. */
export const onColumnTypeRegistered = (listener: () => void): (() => void) => {
    listeners.add(listener);

    return () => listeners.delete(listener);
};

/**
 * Accept definitions through `window.TableMakerColumnTypes.push()`, whichever loads
 * first. A module's asset bundle is a classic script, so it usually runs before
 * Table Maker's deferred module and pushes onto a plain array.
 */
export const installColumnTypeQueue = (target: Window = window): void => {
    const existing = target.TableMakerColumnTypes;

    if (existing && !Array.isArray(existing)) {
        return;
    }

    target.TableMakerColumnTypes = {
        push: (...pushed: TableMakerColumnTypeDefinition[]): number => {
            pushed.forEach(registerColumnType);

            return definitions.size;
        },
    };

    (existing ?? []).forEach(registerColumnType);
};
