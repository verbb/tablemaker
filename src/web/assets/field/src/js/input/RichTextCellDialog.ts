import { showDialog } from './dialogLayer.js';
import type { RichTextLanguage, RichTextLinkOption } from './types.js';

interface CraftCkeditorPasteEvent {
    content: unknown;
    sourceEditorId?: string | null;
}

interface CraftCkeditorModelItem {
    getAttributeKeys(): Iterable<string>;
}

interface CraftCkeditorModelWriter {
    createRangeIn(content: unknown): { getItems(): Iterable<CraftCkeditorModelItem> };
    removeAttribute(key: string, item: CraftCkeditorModelItem): void;
}

interface CraftCkeditorClipboardInput {
    dataTransfer: {
        getData(type: string): string;
    };
}

export interface CraftCkeditorInstance {
    id: string;
    getData(): string;
    commands: {
        get(name: string): { forceDisabled(id: string): void } | undefined;
    };
    destroy(): Promise<unknown>;
    ui: {
        tooltipManager: {
            balloonPanelView: {
                element: HTMLElement | null;
                isVisible: boolean;
                on(event: 'change:isVisible', callback: () => void): void;
                off(event: 'change:isVisible', callback: () => void): void;
            };
        };
        view: {
            body: {
                bodyCollectionContainer?: HTMLElement;
            };
        };
    };
    plugins: {
        has(name: 'ContextualBalloon'): boolean;
        has(name: 'Dialog'): boolean;
        get(name: 'Dialog'): {
            isOpen: boolean;
            view: { element: HTMLElement | null } | null;
            hide(): void;
            on(event: 'change:isOpen', callback: () => void): void;
            off(event: 'change:isOpen', callback: () => void): void;
        };
        get(name: 'ContextualBalloon'): {
            visibleView: object | null;
            view: { element: HTMLElement; isVisible: boolean };
            on(event: 'change:visibleView', callback: () => void): void;
            off(event: 'change:visibleView', callback: () => void): void;
        };
        get(name: 'ClipboardPipeline'): {
            on(
                event: 'contentInsertion',
                callback: (event: unknown, data: CraftCkeditorPasteEvent) => void,
                options: { priority: 'high' },
            ): void;
        };
    };
    model: {
        change(callback: (writer: CraftCkeditorModelWriter) => void): void;
        document: {
            on(event: 'change:data', callback: () => void): void;
            off(event: 'change:data', callback: () => void): void;
        };
    };
    editing: {
        view: {
            focus(): void;
            document: {
                on(
                    event: 'clipboardInput',
                    callback: (event: unknown, data: CraftCkeditorClipboardInput) => void,
                    options: { priority: 'high' },
                ): void;
            };
        };
    };
}

type CraftCkeditorCreate = (
    source: HTMLElement,
    config: Record<string, unknown>,
) => Promise<CraftCkeditorInstance>;

type CraftInlineCkeditorCreate = (
    source: HTMLElement,
    config: Record<string, unknown>,
) => Promise<CraftCkeditorInstance>;

type CkeditorModule = Record<string, unknown>;
type CkeditorModuleImporter = (specifier: string) => Promise<CkeditorModule>;

export interface CraftCkeditorRuntime {
    create: CraftCkeditorCreate;
    createInline: CraftInlineCkeditorCreate;
    plugins: unknown[];
}

export interface RichTextEditorSettings {
    elementSiteId?: number | null;
    richTextLanguage?: RichTextLanguage;
    richTextLinkOptions?: RichTextLinkOption[];
    richTextToolbar?: string[];
}

/** Toolbar used when the field has no saved toolbar setting. */
export const RICH_TEXT_DEFAULT_TOOLBAR = ['bold', 'italic', 'link', 'bulletedList', 'numberedList'];

// Toolbar options in display order, grouped between separators. Each option must
// also be in the field setting's option list and the server's HTML allowlist.
const RICH_TEXT_TOOLBAR_GROUPS = [
    ['bold', 'italic', 'underline', 'strikethrough', 'subscript', 'superscript', 'code'],
    ['link'],
    ['bulletedList', 'numberedList'],
];

// CKEditor plugins each toolbar option needs. `CraftLink` comes from Craft's
// module; the others are exported by the `ckeditor5` bundle.
const RICH_TEXT_TOOLBAR_PLUGINS: Record<string, string[]> = {
    bold: ['Bold'],
    italic: ['Italic'],
    underline: ['Underline'],
    strikethrough: ['Strikethrough'],
    subscript: ['Subscript'],
    superscript: ['Superscript'],
    code: ['Code'],
    link: ['AutoLink', 'LinkEditing', 'CraftLink'],
    // `ListProperties` would offer list styles that the server's HTML allowlist removes.
    bulletedList: ['List'],
    numberedList: ['List'],
};

// The CKEditor model attributes that hold each toolbar option's formatting.
const RICH_TEXT_TOOLBAR_ATTRIBUTES: Record<string, string> = {
    bold: 'bold$',
    italic: 'italic$',
    underline: 'underline$',
    strikethrough: 'strikethrough$',
    subscript: 'subscript$',
    superscript: 'superscript$',
    code: 'code$',
    link: 'link|craftTarget$',
    bulletedList: 'list',
    numberedList: 'list',
};

/** Order the field's toolbar options into CKEditor toolbar items, ending with undo/redo. */
export const richTextToolbarItems = (selected: readonly string[] = RICH_TEXT_DEFAULT_TOOLBAR): string[] => {
    const enabled = new Set(selected);
    const items: string[] = [];

    for (const group of RICH_TEXT_TOOLBAR_GROUPS) {
        const groupItems = group.filter((item) => enabled.has(item));

        if (groupItems.length) {
            if (items.length) {
                items.push('|');
            }
            items.push(...groupItems);
        }
    }

    if (items.length) {
        items.push('|');
    }
    items.push('undo', 'redo');

    return items;
};

/** Shared safe CKEditor surface for both modal and inline rich-text cells. */
export const richTextEditorConfig = (settings: RichTextEditorSettings): Record<string, unknown> => ({
    elementSiteId: settings.elementSiteId ?? undefined,
    // Without this, CKEditor edits everything as left-to-right English.
    language: settings.richTextLanguage,
    linkOptions: settings.richTextLinkOptions ?? [],
    advancedLinkFields: [{
        label: Craft.t('app', 'Open in new tab?'),
        value: 'target',
        conversion: {
            type: 'bool',
            value: '_blank',
            model: 'craftTarget',
            view: 'target',
        },
    }],
    toolbar: {
        items: richTextToolbarItems(settings.richTextToolbar),
    },
    ui: {
        viewportOffset: { top: 44 },
        poweredBy: { position: 'outside', label: '' },
    },
});

/**
 * Show CKEditor's own dialogs, such as its keyboard help, above the cell's dialog.
 * They're positioned against the window, which doesn't work inside its panel.
 */
export const showCkeditorDialogsAbove = (
    editor: CraftCkeditorInstance,
    dialog: HTMLElement,
): (() => void) => {
    if (!editor.plugins.has('Dialog')) {
        return () => undefined;
    }

    const ckeditorDialog = editor.plugins.get('Dialog');
    const nativeDialog = dialog.shadowRoot?.querySelector<HTMLDialogElement>('[part~="panel"]');
    const promote = () => {
        const overlay = ckeditorDialog.view?.element;

        if (!ckeditorDialog.isOpen || !overlay?.isConnected) {
            return;
        }

        overlay.setAttribute('popover', 'manual');

        // Show it again even if it's open, as the cell's dialog may now be above it.
        if (overlay.matches(':popover-open')) {
            overlay.hidePopover();
        }

        // The cell's dialog isn't modal while one of Craft's is above it, and this has to stay below that too.
        if (nativeDialog?.matches(':modal')) {
            overlay.showPopover();
        }
    };
    const closeFirst = (event: Event) => {
        const source = (event as CustomEvent<{ source: string }>).detail.source;

        if (['pointer-dismiss', 'escape'].includes(source) && ckeditorDialog.isOpen) {
            event.preventDefault();
            ckeditorDialog.hide();
        }
    };

    ckeditorDialog.on('change:isOpen', promote);
    nativeDialog?.addEventListener('toggle', promote);
    dialog.addEventListener('pk-hide', closeFirst);

    return () => {
        ckeditorDialog.off('change:isOpen', promote);
        nativeDialog?.removeEventListener('toggle', promote);
        dialog.removeEventListener('pk-hide', closeFirst);
    };
};

/**
 * Let Escape close CKEditor's tooltips before the dialog. CKEditor closes the tooltip and stops
 * the key without cancelling it, so the browser would then close the dialog too.
 */
export const closeCkeditorTooltipsFirst = (): (() => void) => {
    // CKEditor's listener is on the document too and was added before this one, so it has already run.
    const keepDialogOpen = (event: KeyboardEvent) => {
        if (event.key === 'Escape' && event.cancelBubble) {
            event.preventDefault();
        }
    };

    document.addEventListener('keydown', keepDialogOpen, true);

    return () => document.removeEventListener('keydown', keepDialogOpen, true);
};

/** Keep the link balloon in the top layer without changing CKEditor's document coordinates. */
export const attachCkeditorUiToDialog = (
    editor: CraftCkeditorInstance,
    dialog: HTMLElement,
): (() => void) => {
    const container = editor.ui.view.body.bodyCollectionContainer;

    if (!container) {
        return () => undefined;
    }

    // A descendant of the modal remains focusable. Promoting the balloon itself
    // avoids the dialog's clipping/scrolling and gives CKEditor a document-based
    // offset parent, including when the entry page is scrolled.
    dialog.appendChild(container);

    // Only the link plugins load the balloon.
    if (!editor.plugins.has('ContextualBalloon')) {
        return () => undefined;
    }

    const balloon = editor.plugins.get('ContextualBalloon');
    const panel = balloon.view.element;
    panel.setAttribute('popover', 'manual');
    const showBalloon = () => {
        if (!panel.isConnected) {
            return;
        }

        // Re-promote even an open popover: a restored Craft host dialog may now
        // sit above it in the top-layer stack.
        if (panel.matches(':popover-open')) {
            panel.hidePopover();
        }
        panel.showPopover();
    };
    showBalloon();
    const updateBalloon = () => {
        if (balloon.visibleView) {
            showBalloon();
        }
    };
    // Craft element selectors temporarily demote the native dialog, which also
    // hides descendant popovers. Restore the balloon when CKEditor uses it again.
    balloon.on('change:visibleView', updateBalloon);
    // Plugin Kit's host-modal interop closes/reopens the native panel without a
    // pk-open-change event. Its native toggle runs after showModal(), so the
    // restored link balloon is promoted above the dialog, not behind it.
    const nativeDialog = dialog.shadowRoot?.querySelector<HTMLDialogElement>('[part~="panel"]');
    const restoreBalloon = () => {
        if (nativeDialog?.open) {
            showBalloon();
        }
    };
    nativeDialog?.addEventListener('toggle', restoreBalloon);

    let nestedEscape = false;
    const captureEscape = (event: KeyboardEvent) => {
        nestedEscape = event.key === 'Escape' && balloon.view.isVisible;
    };
    const containEscape = (event: KeyboardEvent) => {
        if (event.key === 'Escape' && nestedEscape) {
            // Let the editor handle the key first: its editing observer ignores
            // events cancelled during capture. Then suppress outer dismissal.
            event.preventDefault();
            event.stopPropagation();
        }
    };
    const preventOuterDismissal = (event: Event) => {
        const source = (event as CustomEvent<{ source: string }>).detail.source;
        if (source === 'pointer-dismiss' && balloon.view.isVisible) {
            event.preventDefault();
        }
    };
    dialog.addEventListener('keydown', captureEscape, true);
    dialog.addEventListener('keydown', containEscape);
    dialog.addEventListener('pk-hide', preventOuterDismissal);

    return () => {
        balloon.off('change:visibleView', updateBalloon);
        nativeDialog?.removeEventListener('toggle', restoreBalloon);
        dialog.removeEventListener('keydown', captureEscape, true);
        dialog.removeEventListener('keydown', containEscape);
        dialog.removeEventListener('pk-hide', preventOuterDismissal);
        if (panel.matches(':popover-open')) {
            panel.hidePopover();
        }
    };
};

/**
 * Read a cell's value from its editor, keeping the saved HTML until the content changes.
 * CKEditor writes lists, line breaks and non-breaking spaces differently from saved HTML.
 */
export const trackRichTextValue = <T>(editor: Pick<CraftCkeditorInstance, 'getData'>, saved: T): (() => T | string) => {
    const initial = editor.getData();

    return () => {
        const value = editor.getData();

        return value === initial ? saved : value;
    };
};

/**
 * Paste the text around a nested entry copied from a CKEditor field, without the entry.
 * Craft's paste handler needs the element's form to deal with one, and the dialog is outside it.
 */
export const pasteWithoutNestedEntries = (editor: Pick<CraftCkeditorInstance, 'editing'>): void => {
    // Runs before Craft's handler, which leaves the paste to CKEditor when there's no entry in it.
    editor.editing.view.document.on('clipboardInput', (_event, { dataTransfer }) => {
        const getData = dataTransfer.getData.bind(dataTransfer);

        // Only the tag's name changes, so an attribute with a `>` in it can't leave part of the tag behind.
        // CKEditor drops tags it doesn't know and keeps what's in them.
        dataTransfer.getData = (type) => type === 'text/html'
            ? getData(type).replace(/<(\/?)craft-entry\b/gi, '<$1entry')
            : getData(type);
    }, { priority: 'high' });
};

/** The parts of Garnish's `DisclosureMenu` used to show a menu above the dialog. */
interface CraftDisclosureMenu {
    $trigger: ArrayLike<HTMLElement>;
    $container: ArrayLike<HTMLElement> & { find(selector: string): ArrayLike<HTMLElement> };
    isExpanded(): boolean;
    hide(): void;
    setContainerPosition(): void;
}

/**
 * Show Craft's menus above the dialog, such as the one on a linked entry.
 * Craft adds them to the end of the page each time they open, which is behind the dialog.
 */
export const showCraftMenusAbove = (dialog: HTMLElement): (() => void) => {
    let lastMenu: CraftDisclosureMenu | null = null;

    const promote = ({ target: menu }: { target: CraftDisclosureMenu }) => {
        const container = menu.$container[0];

        if (!dialog.contains(menu.$trigger[0])) {
            return;
        }

        // Craft hides the menu itself once it has faded out, so it can stay a popover
        // until then. Moving it back to the page the next time it opens resets that.
        dialog.appendChild(container);
        container.setAttribute('popover', 'manual');
        container.showPopover();
        menu.setContainerPosition();
        // Craft couldn't focus this while the menu was behind the dialog.
        menu.$container.find(':focusable')[0]?.focus();
        lastMenu = menu;
    };
    const closeFirst = (event: KeyboardEvent) => {
        if (event.key === 'Escape' && lastMenu?.isExpanded()) {
            event.preventDefault();
            event.stopPropagation();
            lastMenu.hide();
        }
    };

    Garnish.on(Garnish.DisclosureMenu, 'show', promote);
    dialog.addEventListener('keydown', closeFirst, true);

    return () => {
        lastMenu?.hide();
        Garnish.off(Garnish.DisclosureMenu, 'show', promote);
        dialog.removeEventListener('keydown', closeFirst, true);
    };
};

/**
 * Show CKEditor's tooltips above the dialog. The whole page shares one tooltip, which belongs
 * to the first editor on it, so it's only borrowed until the dialog closes.
 */
export const showCkeditorTooltipsAbove = (
    editor: Pick<CraftCkeditorInstance, 'ui'>,
    dialog: HTMLElement,
): (() => void) => {
    const container = editor.ui.view.body.bodyCollectionContainer;
    const tooltip = editor.ui.tooltipManager.balloonPanelView;
    const nativeDialog = dialog.shadowRoot?.querySelector<HTMLDialogElement>('[part~="panel"]');
    let owner: HTMLElement | null = null;

    const giveBack = () => {
        tooltip.element?.removeAttribute('popover');

        if (owner && tooltip.element) {
            owner.appendChild(tooltip.element);
        }
        owner = null;
    };
    // CKEditor positions the tooltip straight after this.
    const update = () => {
        const { element } = tooltip;

        element?.removeAttribute('popover');

        if (!tooltip.isVisible || !element || !container) {
            return;
        }

        // The dialog isn't modal while one of Craft's is above it, which can have editors of its own.
        if (!nativeDialog?.matches(':modal')) {
            giveBack();
            return;
        }

        // CKEditor hides and shows the tooltip again each time the editor updates. Moving it then would
        // leave it open in Safari, which doesn't report the pointer leaving an element that has moved.
        if (element.parentElement !== container) {
            owner = element.parentElement;
            container.appendChild(element);
        }
        element.setAttribute('popover', 'manual');
        element.showPopover();
    };

    tooltip.on('change:isVisible', update);

    return () => {
        tooltip.off('change:isVisible', update);
        giveBack();
    };
};

const importCkeditorModule: CkeditorModuleImporter = (specifier) => {
    return import(/* @vite-ignore */ specifier) as Promise<CkeditorModule>;
};

/**
 * Stop editors adding formats whose toolbar button is off, by shortcut or by pasting.
 * Their plugins are still loaded, so formatting that's already in the cell is kept.
 */
export const limitRichTextFormats = (
    editor: Pick<CraftCkeditorInstance, 'id' | 'commands' | 'plugins' | 'model'>,
    toolbar: readonly string[] = RICH_TEXT_DEFAULT_TOOLBAR,
): void => {
    const hidden = Object.keys(RICH_TEXT_TOOLBAR_PLUGINS).filter((item) => !toolbar.includes(item));
    hidden.forEach((item) => editor.commands.get(item)?.forceDisabled('tablemaker'));

    // Either list button allows both kinds of list to be pasted.
    const allowed = new Set(toolbar.map((item) => RICH_TEXT_TOOLBAR_ATTRIBUTES[item]));
    const patterns = hidden.map((item) => RICH_TEXT_TOOLBAR_ATTRIBUTES[item]).filter((pattern) => !allowed.has(pattern));

    if (!patterns.length) {
        return;
    }

    const hiddenAttribute = new RegExp(`^(?:${patterns.join('|')})`);
    // Runs before CKEditor gives pasted plain text the formatting around it.
    editor.plugins.get('ClipboardPipeline').on('contentInsertion', (_event, data) => {
        // Text moved within the cell keeps its formatting.
        if (data.sourceEditorId && data.sourceEditorId === editor.id) {
            return;
        }

        editor.model.change((writer) => {
            const items = () => [...writer.createRangeIn(data.content).getItems()];
            const keys = new Set(items().flatMap((item) => [...item.getAttributeKeys()]));

            // Removing an attribute can merge text nodes, so read the items again for each one.
            for (const key of keys) {
                if (hiddenAttribute.test(key)) {
                    items().forEach((item) => writer.removeAttribute(key, item));
                }
            }
        });
    }, { priority: 'high' });
};

/**
 * Resolve CKEditor through the import map registered by Craft's CKEditor plugin.
 * CKEditor drops formatting it has no plugin for, so the plugins of toolbar options
 * that are off are loaded too, when the bundle has them. `PasteFromOffice` cleans up
 * text pasted from Google Docs and Word.
 */
export const loadCraftCkeditor = async (
    toolbar: readonly string[] = RICH_TEXT_DEFAULT_TOOLBAR,
    importer: CkeditorModuleImporter = importCkeditorModule,
): Promise<CraftCkeditorRuntime> => {
    const [craftModule, coreModule] = await Promise.all([
        importer('@craftcms/ckeditor'),
        importer('ckeditor5'),
    ]);
    const create = craftModule.create;
    const InlineEditor = coreModule.InlineEditor as { create?: CraftInlineCkeditorCreate } | undefined;
    const pluginNames = new Set(['Essentials', 'Paragraph', 'PasteFromOffice']);
    toolbar.forEach((item) => RICH_TEXT_TOOLBAR_PLUGINS[item]?.forEach((name) => pluginNames.add(name)));
    const resolvePlugin = (name: string) => name === 'CraftLink' ? craftModule[name] : coreModule[name];
    const plugins = [...pluginNames].map(resolvePlugin);

    if (typeof create !== 'function' || typeof InlineEditor?.create !== 'function'
        || plugins.some((plugin) => typeof plugin !== 'function')) {
        throw new Error('CKEditor control-panel modules are unavailable.');
    }

    // `AutoLink` only creates links, so it isn't needed to keep them.
    new Set(Object.values(RICH_TEXT_TOOLBAR_PLUGINS).flat()).forEach((name) => {
        const plugin = resolvePlugin(name);

        if (!pluginNames.has(name) && name !== 'AutoLink' && typeof plugin === 'function') {
            plugins.push(plugin);
        }
    });

    return {
        create: create as CraftCkeditorCreate,
        createInline: (source, config) => InlineEditor.create!(source, {
            ...config,
            licenseKey: 'GPL',
        }),
        plugins,
    };
};

/**
 * One on-demand CKEditor surface for a rich-text cell. Keeping it outside the
 * grid avoids both cramped toolbars and an editor instance for every cell.
 */
export class RichTextCellDialog {
    private dialog: HTMLElement | null = null;
    private removeDialog: (() => void) | null = null;
    private source: HTMLTextAreaElement | null = null;
    private editor: CraftCkeditorInstance | null = null;
    private readValue: (() => string) | null = null;
    private resolvePromise: ((value: string | null) => void) | null = null;
    private mountToken = 0;
    private detachEditorUi: (() => void) | null = null;
    private detachCraftMenus: (() => void) | null = null;
    private detachTooltips: (() => void) | null = null;
    private detachTooltipEscape: (() => void) | null = null;

    constructor(private readonly settings: RichTextEditorSettings = {}) {
    }

    open(columnHeading: string, value: unknown): Promise<string | null> {
        this.close(null);

        return new Promise((resolve) => {
            this.resolvePromise = resolve;
            this.mount(columnHeading, String(value ?? ''));
        });
    }

    private mount(columnHeading: string, value: string): void {
        const token = ++this.mountToken;
        const dialog = document.createElement('pk-dialog');
        dialog.className = 'tm-richtext-dialog';
        dialog.setAttribute('label', columnHeading
            ? Craft.t('tablemaker', 'Edit rich text for “{heading}”', { heading: columnHeading })
            : Craft.t('tablemaker', 'Edit rich text'));
        dialog.setAttribute('open', '');

        const body = document.createElement('div');
        body.className = 'tm-richtext-dialog-body';
        // Pressing the scroll bar would move the focus to the dialog, and CKEditor lets go of its
        // toolbar when the editor loses the focus.
        body.addEventListener('mousedown', (event) => {
            if (event.target === body && body.contains(document.activeElement)) {
                event.preventDefault();
            }
        });

        const source = document.createElement('textarea');
        source.className = 'text fullwidth tm-richtext-source';
        source.rows = 10;
        source.value = value;
        body.appendChild(source);
        dialog.appendChild(body);

        const error = document.createElement('p');
        error.className = 'error tm-richtext-error';
        error.hidden = true;
        body.appendChild(error);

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
        done.setAttribute('disabled', '');
        done.textContent = Craft.t('app', 'Done');
        done.addEventListener('click', () => {
            this.close(this.readValue?.() ?? source.value);
        });
        dialog.appendChild(done);

        dialog.addEventListener('pk-open-change', ((event: CustomEvent<{ open?: boolean }>) => {
            if (event.target === dialog && event.detail?.open === false && this.resolvePromise) {
                this.close(null);
            }
        }) as EventListener);

        this.removeDialog = showDialog(dialog);
        this.dialog = dialog;
        this.source = source;
        this.detachCraftMenus = showCraftMenusAbove(dialog);

        void this.createEditor(source, done, error, token);
    }

    private async createEditor(
        source: HTMLTextAreaElement,
        done: HTMLElement,
        error: HTMLElement,
        token: number,
    ): Promise<void> {
        try {
            const saved = source.value;
            const { create, plugins } = await loadCraftCkeditor(this.settings.richTextToolbar);

            const editor = await create(source, {
                ...richTextEditorConfig(this.settings),
                accessibleFieldName: Craft.t('tablemaker', 'Rich text cell'),
                plugins,
            });

            if (token !== this.mountToken || !this.dialog) {
                await editor.destroy();
                return;
            }

            limitRichTextFormats(editor, this.settings.richTextToolbar);
            pasteWithoutNestedEntries(editor);
            this.detachTooltipEscape = closeCkeditorTooltipsFirst();
            const detachUi = attachCkeditorUiToDialog(editor, this.dialog);
            const detachDialogs = showCkeditorDialogsAbove(editor, this.dialog);
            this.detachEditorUi = () => {
                detachDialogs();
                detachUi();
            };
            this.detachTooltips = showCkeditorTooltipsAbove(editor, this.dialog);
            this.editor = editor;
            this.readValue = trackRichTextValue(editor, saved);
            done.removeAttribute('disabled');
            this.focusAfterDialogOpens(token, () => editor.editing.view.focus());
        } catch (exception) {
            if (token !== this.mountToken || !this.dialog) {
                return;
            }

            // Keep the value recoverable when a third-party asset fails after the
            // server reported CKEditor as enabled.
            error.textContent = Craft.t(
                'tablemaker',
                'CKEditor could not be loaded. You can edit the HTML directly instead.',
            );
            error.hidden = false;
            done.removeAttribute('disabled');
            this.focusAfterDialogOpens(token, () => source.focus());
            console.error(exception);
        }
    }

    /** The dialog focuses its own panel in the frame after it opens, which can be later than the editor is ready. */
    private focusAfterDialogOpens(token: number, focus: () => void): void {
        requestAnimationFrame(() => {
            if (token === this.mountToken) {
                focus();
            }
        });
    }

    private close(value: string | null): void {
        const resolve = this.resolvePromise;
        this.resolvePromise = null;
        this.mountToken += 1;

        this.detachCraftMenus?.();
        this.detachCraftMenus = null;

        this.detachEditorUi?.();
        this.detachEditorUi = null;
        this.detachTooltips?.();
        this.detachTooltips = null;
        this.detachTooltipEscape?.();
        this.detachTooltipEscape = null;

        if (this.editor) {
            void this.editor.destroy();
            this.editor = null;
            this.readValue = null;
        }

        if (this.dialog) {
            this.removeDialog?.();
            this.removeDialog = null;
            this.dialog = null;
        }

        this.source = null;

        if (resolve) {
            resolve(value);
        }
    }
}
