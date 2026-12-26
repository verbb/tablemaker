import '../css/tablemaker.css';

import type { PkEditableTable } from '@verbb/plugin-kit-web/components/editable-table/pk-editable-table.js';
import { allDefined } from '@verbb/plugin-kit-web/plugin-kit';

import { TABLEMAKER_PK_COMPONENTS } from './tablemakerPkComponents.js';
import { TableMakerInput } from './input/TableMakerInput';
import { installColumnTypeQueue, registerColumnType } from './input/customColumnTypes.js';

const INPUT_SELECTOR = '[data-tablemaker-auto-mount]';

const mounted = new WeakSet<Element>();

const mount = (root: Element): void => {
    if (!(root instanceof HTMLElement) || mounted.has(root)) {
        return;
    }

    new TableMakerInput(root).init();
    mounted.add(root);
};

const mountAll = (scope: ParentNode = document): void => {
    if (scope instanceof HTMLElement && scope.matches(INPUT_SELECTOR)) {
        mount(scope);
    }

    scope.querySelectorAll(INPUT_SELECTOR).forEach(mount);
};

/**
 * Moving an input, such as in a Matrix block, disconnects its table, and the
 * table only prepares row dragging again when reordering is switched on.
 */
const restoreRowDragging = (scope: HTMLElement): void => {
    const roots = [scope, ...scope.querySelectorAll<HTMLElement>(INPUT_SELECTOR)].filter((root) => mounted.has(root));

    roots.forEach((root) => {
        const table = root.querySelector<PkEditableTable>('pk-editable-table.tm-content-table');

        if (table?.allowReorder) {
            table.allowReorder = false;
            table.allowReorder = true;
        }
    });
};

const startObserver = (): void => {
    const observer = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            mutation.addedNodes.forEach((node) => {
                if (node.nodeType === Node.ELEMENT_NODE) {
                    restoreRowDragging(node as HTMLElement);
                    mountAll(node as HTMLElement);
                }
            });
        });
    });

    observer.observe(document.body, { childList: true, subtree: true });
};

Craft.TableMaker = Craft.TableMaker || {};
Craft.TableMaker.mountAll = mountAll;
Craft.TableMaker.registerColumnType = registerColumnType;

// Take definitions queued before this module loaded, before any input mounts.
installColumnTypeQueue();
Craft.TableMaker.startAutoMountObserver = (): void => {
    if (Craft.TableMaker.__autoMountObserverStarted) {
        return;
    }

    Craft.TableMaker.__autoMountObserverStarted = true;
    startObserver();
};

const pkMatch = (tag: string): boolean => tag.startsWith('pk-');

const bootstrap = async (): Promise<void> => {
    await allDefined({ match: pkMatch, additionalElements: [...TABLEMAKER_PK_COMPONENTS] });

    Craft.TableMaker.mountAll();
    Craft.TableMaker.startAutoMountObserver();
};

void bootstrap();
