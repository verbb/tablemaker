import { afterEach, describe, expect, it, vi } from 'vitest';

import { ColumnsSchemaDialog } from './ColumnsSchemaDialog.js';
import {
    attachCkeditorUiToDialog,
    limitRichTextFormats,
    closeCkeditorTooltipsFirst,
    loadCraftCkeditor,
    pasteWithoutNestedEntries,
    richTextEditorConfig,
    richTextToolbarItems,
    trackRichTextValue,
    showCkeditorDialogsAbove,
    showCraftMenusAbove,
    showCkeditorTooltipsAbove,
} from './RichTextCellDialog.js';
import { defaultSelectValue, fillPastedOptionValues, normalizeDropdownOptions } from './options.js';
import {
    ensurePrefixedKey,
    isNumberInputValue,
    parseTypedNumber,
    seedColumns,
    normalizeCellForEditor,
    reconstructContentRows,
    seedContentRows,
    columnTypeChoices,
    contentSchemaColumns,
    craftFirstDayOfWeek,
    ignoreRestoredState,
    normalizeDateForEditor,
    normalizeTimeForEditor,
    serializeValueBlob,
} from './shared.js';

describe('table editor normalization', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('fills the values of options pasted as labels', () => {
        const previous = [
            { label: '', value: '' },
            { label: 'Choose…', value: '' },
            { label: 'Red', value: 'red' },
        ];

        expect(fillPastedOptionValues(previous, [
            { label: 'Green', value: '' },
            { label: 'Choose…', value: '' },
            { label: 'Crimson', value: 'red' },
            { label: 'Blue', value: '' },
        ])).toEqual([
            { label: 'Green', value: 'Green' },
            { label: 'Choose…', value: '' },
            { label: 'Crimson', value: 'red' },
            { label: 'Blue', value: 'Blue' },
        ]);
    });

    it('keeps text a Number column refuses, and turns ticked cells into numbers', () => {
        const values = [true, false, '1,234.50', '$45', '12', ' 1.5e3 ', '1e999', '', null];
        const columns = [{ _id: 'col0', heading: '', width: '', align: 'left', type: 'number', options: [] }];
        const rows = reconstructContentRows(columns, values.map((value, index) => ({ _id: `row${index}`, col0: value })));

        expect(rows.map((row) => row.col0)).toEqual(['1', '', '1,234.50', '$45', '12', ' 1.5e3 ', '1e999', '', '']);
    });

    it.each(['singleline', 'multiline', 'heading', 'email'])('shows a leftover tick as 1 in a %s cell, and an unticked one as blank', (type) => {
        expect([true, false].map((value) => normalizeCellForEditor(type, value))).toEqual(['1', '']);
        expect(normalizeCellForEditor('checkbox', false)).toBe(false);
        expect([true, false].map((value) => normalizeCellForEditor('select', value))).toEqual([true, false]);
    });

    it('knows which values a number input shows', () => {
        const shown = [null, '', 0, 12, -1.5, '12', '-5', '.5', '1.2E+03', '007'];
        const blank = ['1,234.50', '$45', '15%', '(45)', '+5', '5.', '-', ' 12', '12\u00a0', '1e999', 'Free', true];

        expect(shown.filter((value) => !isNumberInputValue(value))).toEqual([]);
        expect(blank.filter((value) => isNumberInputValue(value))).toEqual([]);
    });

    it('reads typed numbers in the format of the user', () => {
        const read = (values: unknown[], decimal: string, thousands: string) => values.map((value) => parseTypedNumber(value, { decimal, thousands }));

        expect(read(['1,234.50', '1,23,456', '$45', '-$1,000', '12 €', '1 000', '−5'], '.', ','))
            .toEqual(['1234.50', '123456', '45', '-1000', '12', '1000', '-5']);
        expect(read(['12,50', '1.234,50', '1.234.567', '1.234', '1.5 €', '€1.234', '−1.234'], ',', '.'))
            .toEqual(['12.50', '1234.50', '1234567', '1.234', '1.5', '€1.234', '−1.234']);
        expect(read(['1’234.50'], '.', '’')).toEqual(['1234.50']);
        expect(read(['1 234,5', '1\u202f234,5'], ',', '\u202f')).toEqual(['1234.5', '1234.5']);
    });

    it('leaves plain and unclear numbers as they were typed', () => {
        const values = ['', null, 12, '1234.50', '+5', '.5', '5.', '1e5', '007', '12,50', '0,500', '1,2345', '1,234 567', '15%', '(45)', '10-20', '-', 'abc'];

        expect(values.map((value) => parseTypedNumber(value))).toEqual(values);
    });

    it('accepts pasted dates through the host format and calendar validation', () => {
        const datepickerOptions = { dateFormat: 'dd/mm/yy' };
        vi.stubGlobal('Craft', { datepickerOptions });
        const parseDate = vi.fn((format: string, value: string) => {
            if (format === 'dd/mm/yy' && value === '01/02/2026') {
                return new Date(2026, 1, 1);
            }
            throw new Error('Invalid date');
        });
        vi.stubGlobal('jQuery', { datepicker: { parseDate } });
        expect(normalizeDateForEditor('01/02/2026')).toBe('2026-02-01');
        expect(parseDate).toHaveBeenCalledWith('dd/mm/yy', '01/02/2026', datepickerOptions);
        expect(normalizeDateForEditor('31/02/2026')).toBe('');
    });

    it('validates ISO calendar days before accepting a pasted date', () => {
        for (const value of ['2026-02-31', '2026-02-29', '2100-02-29', '2026-00-10', '2026-13-01', '0000-01-01']) {
            expect(normalizeDateForEditor(value)).toBe('');
        }
        expect(normalizeDateForEditor('2024-02-29')).toBe('2024-02-29');
        expect(normalizeDateForEditor('2000-02-29T19:05:00+10:00')).toBe('2000-02-29');
        expect(normalizeDateForEditor('0099-01-01')).toBe('0099-01-01');
    });

    it('starts calendar weeks on the day chosen in Craft', () => {
        expect(craftFirstDayOfWeek()).toBe('auto');

        for (const [firstDay, expected] of [[0, 'sun'], [1, 'mon'], ['6', 'sat'], [undefined, 'auto'], [null, 'auto'], [7, 'auto']]) {
            vi.stubGlobal('Craft', { datepickerOptions: { firstDay } });
            expect(craftFirstDayOfWeek()).toBe(expected);
        }
    });

    it('starts a restricted field with an allowed column type', () => {
        const columns = seedColumns({ name: 'numbers', columns: {}, rows: {}, typeOptions: { number: 'Number' } });
        expect(columns[0].type).toBe('number');
    });

    it('uses CKEditor custom cells only while the provider is available', () => {
        const columns = [{
            _id: 'col0', heading: 'Description', type: 'richtext', width: '', align: 'left', options: [],
        }];

        expect(contentSchemaColumns(columns, true)[0].type).toBe('custom');
        expect(contentSchemaColumns(columns, false)[0].type).toBe('textarea');
    });

    it('loads the supported Craft CKEditor modules and toolbar plugins', async () => {
        const create = vi.fn();
        const createInline = vi.fn();
        const plugin = () => undefined;
        const importer = vi.fn(async (specifier: string) => specifier === '@craftcms/ckeditor'
            ? { create, CraftLink: plugin }
            : {
                Essentials: plugin,
                Paragraph: plugin,
                PasteFromOffice: plugin,
                Bold: plugin,
                Italic: plugin,
                AutoLink: plugin,
                LinkEditing: plugin,
                List: plugin,
                InlineEditor: { create: createInline },
            });

        const runtime = await loadCraftCkeditor(undefined, importer);

        expect(importer).toHaveBeenCalledWith('@craftcms/ckeditor');
        expect(importer).toHaveBeenCalledWith('ckeditor5');
        expect(runtime.create).toBe(create);
        expect(typeof runtime.createInline).toBe('function');
        expect(runtime.plugins).toHaveLength(9);

        const source = {} as HTMLElement;
        await runtime.createInline(source, { toolbar: ['bold'] });
        expect(createInline).toHaveBeenCalledWith(source, {
            toolbar: ['bold'],
            licenseKey: 'GPL',
        });
    });

    it('loads the CKEditor plugins that keep formats whose toolbar button is off', async () => {
        const plugin = (name: string) => Object.defineProperty(() => undefined, 'name', { value: name });
        const core = Object.fromEntries([
            'Essentials', 'Paragraph', 'PasteFromOffice', 'Bold', 'Italic', 'Code', 'AutoLink', 'LinkEditing', 'List',
        ].map((name) => [name, plugin(name)]));
        const importer = vi.fn(async (specifier: string) => specifier === '@craftcms/ckeditor'
            ? { create: vi.fn(), CraftLink: plugin('CraftLink') }
            : { ...core, InlineEditor: { create: vi.fn() } });

        const runtime = await loadCraftCkeditor(['bold', 'code', 'unknown'], importer);
        expect(runtime.plugins.map((loaded) => (loaded as { name: string }).name))
            .toEqual(['Essentials', 'Paragraph', 'PasteFromOffice', 'Bold', 'Code', 'Italic', 'LinkEditing', 'CraftLink', 'List']);

        // A toolbar option whose plugin is missing from the bundle reports CKEditor
        // as unavailable, so the cell falls back to raw HTML editing.
        await expect(loadCraftCkeditor(['underline'], importer)).rejects.toThrow();
    });

    it('keeps the saved HTML of a rich text cell until its content changes', () => {
        const saved = '<ul><li>Pens</li></ul>';
        let data = '<ul><li data-list-item-id="e1">Pens</li></ul>';
        const readValue = trackRichTextValue({ getData: () => data }, saved);

        expect(readValue()).toBe(saved);
        data = '<ul><li data-list-item-id="e1">Pencils</li></ul>';
        expect(readValue()).toBe(data);
        data = '';
        expect(readValue()).toBe('');
        data = '<ul><li data-list-item-id="e1">Pens</li></ul>';
        expect(readValue()).toBe(saved);
    });

    it('stops shortcuts and pasted text adding formats whose toolbar button is off', () => {
        type Attributes = Record<string, unknown>;
        const formats: Attributes[] = [
            { bold: true, italic: true },
            { linkHref: 'https://example.com', craftTarget: '_blank', code: true },
            { listItemId: 'a', listType: 'bulleted', alignment: 'left' },
        ];
        const paste = (toolbar: string[], pasted = formats, sourceEditorId: string | null = null) => {
            const textNode = (attributes: Attributes) => ({ attributes, getAttributeKeys: () => Object.keys(attributes) });
            let nodes = pasted.map((attributes) => textNode({ ...attributes }));
            const disabled: string[] = [];
            let insert: ((event: unknown, data: unknown) => void) | undefined;
            const removeAttribute = (key: string, node: typeof nodes[number]) => {
                if (!(key in node.attributes)) {
                    return;
                }

                if (!nodes.includes(node)) {
                    throw new Error('model-position-before-root');
                }

                delete node.attributes[key];
                // CKEditor replaces neighbours that end up with the same attributes with one new node.
                nodes = nodes.reduce<typeof nodes>((merged, next) => {
                    const previous = merged.at(-1);
                    const same = previous && JSON.stringify(previous.attributes) === JSON.stringify(next.attributes);
                    return same ? [...merged.slice(0, -1), textNode({ ...next.attributes })] : [...merged, next];
                }, []);
            };
            limitRichTextFormats({
                id: 'cell',
                commands: { get: (name: string) => ({ forceDisabled: () => disabled.push(name) }) },
                plugins: { get: () => ({ on: (_name: string, callback: typeof insert) => { insert = callback; } }) },
                model: {
                    change: (callback: (writer: unknown) => void) => callback({
                        createRangeIn: () => ({ getItems: () => nodes }),
                        removeAttribute,
                    }),
                },
            } as never, toolbar);
            insert?.({}, { content: {}, sourceEditorId });

            return { disabled, keys: nodes.map(({ attributes }) => Object.keys(attributes)) };
        };

        expect(paste(['italic', 'numberedList'])).toEqual({
            disabled: ['bold', 'underline', 'strikethrough', 'subscript', 'superscript', 'code', 'link', 'bulletedList'],
            keys: [['italic'], [], ['listItemId', 'listType', 'alignment']],
        });
        expect(paste(['bold', 'link', 'code']).keys).toEqual([['bold'], ['linkHref', 'craftTarget', 'code'], ['alignment']]);
        expect(paste(['italic'], formats, 'cell').keys).toEqual(formats.map((item) => Object.keys(item)));
        // A link whose first word is bold, then plain text.
        const link = { linkHref: 'https://example.com' };
        expect(paste(['italic'], [{ bold: true, ...link }, link, {}]).keys).toEqual([[]]);
        expect(paste([
            'bold', 'italic', 'underline', 'strikethrough', 'subscript', 'superscript', 'code', 'link', 'bulletedList',
        ]).disabled).toEqual(['numberedList']);
    });

    it('builds grouped rich text toolbars from the field setting', () => {
        expect(richTextToolbarItems()).toEqual([
            'bold', 'italic', '|', 'link', '|', 'bulletedList', 'numberedList', '|', 'undo', 'redo',
        ]);
        expect(richTextToolbarItems(['numberedList', 'code', 'bold'])).toEqual([
            'bold', 'code', '|', 'numberedList', '|', 'undo', 'redo',
        ]);
        expect(richTextToolbarItems([])).toEqual(['undo', 'redo']);
    });

    it('attaches an editor that has no link balloon', () => {
        const container = {} as HTMLElement;
        const dialog = { appendChild: vi.fn() };
        const get = vi.fn(() => {
            throw new Error('plugincollection-plugin-not-loaded');
        });
        const detach = attachCkeditorUiToDialog({
            ui: { view: { body: { bodyCollectionContainer: container } } },
            plugins: { has: () => false, get },
        } as never, dialog as never);

        expect(dialog.appendChild).toHaveBeenCalledWith(container);
        expect(get).not.toHaveBeenCalled();
        expect(detach).not.toThrow();
    });

    it('keeps Escape in the link UI and cleans up modal integration listeners', () => {
        let popoverOpen = false;
        const panel = {
            isConnected: true,
            setAttribute: vi.fn(),
            matches: () => popoverOpen,
            showPopover: vi.fn(() => { popoverOpen = true; }),
            hidePopover: vi.fn(() => { popoverOpen = false; }),
        } as unknown as HTMLElement;
        const balloon = { visibleView: {} as object | null, view: { element: panel, isVisible: true }, on: vi.fn(), off: vi.fn() };
        const container = {} as HTMLElement;
        const editor = {
            ui: { view: { body: { bodyCollectionContainer: container } } },
            plugins: { has: () => true, get: () => balloon },
        } as unknown as Parameters<typeof attachCkeditorUiToDialog>[0];
        const nativeDialog = new EventTarget() as EventTarget & { open: boolean };
        nativeDialog.open = true;
        const listeners = new Map<string, EventListener>();
        const dialog = {
            appendChild: vi.fn(),
            shadowRoot: { querySelector: () => nativeDialog },
            addEventListener: vi.fn((name, handler, capture) => listeners.set(`${name}:${!!capture}`, handler)),
            removeEventListener: vi.fn(),
        } as unknown as HTMLElement;
        const cleanup = attachCkeditorUiToDialog(editor, dialog);

        // Restoring a Craft selector can put the modal above an already open
        // popover. The next link view must promote it again, not just reuse it.
        balloon.on.mock.calls[0][1]();
        expect(panel.hidePopover).toHaveBeenCalledTimes(1);
        expect(panel.showPopover).toHaveBeenCalledTimes(2);
        nativeDialog.dispatchEvent(new Event('toggle'));
        expect(panel.showPopover).toHaveBeenCalledTimes(3);
        balloon.visibleView = null;
        balloon.on.mock.calls[0][1]();
        expect(panel.showPopover).toHaveBeenCalledTimes(3);

        const pointerDismiss = new Event('pk-hide', { cancelable: true });
        Object.defineProperty(pointerDismiss, 'detail', { value: { source: 'pointer-dismiss' } });
        listeners.get('pk-hide:false')!(pointerDismiss);
        expect(pointerDismiss.defaultPrevented).toBe(true);

        const escape = new Event('keydown', { cancelable: true });
        Object.defineProperty(escape, 'key', { value: 'Escape' });
        const stopPropagation = vi.spyOn(escape, 'stopPropagation');
        listeners.get('keydown:true')!(escape);
        listeners.get('keydown:false')!(escape);
        expect(escape.defaultPrevented).toBe(true);
        expect(stopPropagation).toHaveBeenCalled();

        balloon.view.isVisible = false;
        const outerEscape = new Event('keydown', { cancelable: true });
        Object.defineProperty(outerEscape, 'key', { value: 'Escape' });
        listeners.get('keydown:true')!(outerEscape);
        expect(outerEscape.defaultPrevented).toBe(false);

        cleanup();
        expect(panel.hidePopover).toHaveBeenCalled();
        expect(balloon.off).toHaveBeenCalledWith('change:visibleView', expect.any(Function));
        expect(dialog.removeEventListener).toHaveBeenCalledTimes(3);
    });

    it('shows the CKEditor keyboard help above the rich text dialog', () => {
        let popoverOpen = false;
        const overlay = {
            isConnected: true,
            setAttribute: vi.fn(),
            matches: () => popoverOpen,
            showPopover: vi.fn(() => { popoverOpen = true; }),
            hidePopover: vi.fn(() => { popoverOpen = false; }),
        };
        const help = { isOpen: false, view: { element: overlay }, hide: vi.fn(), on: vi.fn(), off: vi.fn() };
        const editor = { plugins: { has: () => true, get: () => help } } as unknown as Parameters<typeof showCkeditorDialogsAbove>[0];
        let modal = true;
        const nativeDialog = Object.assign(new EventTarget(), { matches: () => modal });
        const dialog = new EventTarget() as unknown as HTMLElement;
        Object.defineProperty(dialog, 'shadowRoot', { value: { querySelector: () => nativeDialog } });
        const cleanup = showCkeditorDialogsAbove(editor, dialog);
        const dismiss = (source: string) => {
            const event = new Event('pk-hide', { cancelable: true });
            Object.defineProperty(event, 'detail', { value: { source } });
            dialog.dispatchEvent(event);
            return event.defaultPrevented;
        };

        nativeDialog.dispatchEvent(new Event('toggle'));
        expect(overlay.showPopover).not.toHaveBeenCalled();
        expect(dismiss('pointer-dismiss')).toBe(false);

        help.isOpen = true;
        help.on.mock.calls[0][1]();
        expect(popoverOpen).toBe(true);

        // The dialog stops being modal while a Craft modal is above it.
        modal = false;
        nativeDialog.dispatchEvent(new Event('toggle'));
        expect(popoverOpen).toBe(false);
        modal = true;
        nativeDialog.dispatchEvent(new Event('toggle'));
        expect(popoverOpen).toBe(true);

        // Pressing outside, or Escape in the text, closes the help first, not the dialog and its changes.
        expect(dismiss('pointer-dismiss')).toBe(true);
        expect(dismiss('escape')).toBe(true);
        expect(help.hide).toHaveBeenCalledTimes(2);
        expect(dismiss('close-button')).toBe(false);

        cleanup();
        expect(help.off).toHaveBeenCalledWith('change:isOpen', help.on.mock.calls[0][1]);
        expect(dismiss('pointer-dismiss')).toBe(false);
    });

    it('closes a CKEditor tooltip on Escape before the rich text dialog', () => {
        const page = new EventTarget();
        vi.stubGlobal('document', page);
        let hasTooltip = false;
        // CKEditor stops the key without cancelling it when it closes a tooltip.
        page.addEventListener('keydown', (event) => {
            if (hasTooltip) {
                event.stopPropagation();
            }
        }, true);
        const detach = closeCkeditorTooltipsFirst();
        const isCancelled = (key: string) => {
            const event = new Event('keydown', { cancelable: true });
            Object.defineProperty(event, 'key', { value: key });
            page.dispatchEvent(event);

            return event.defaultPrevented;
        };

        expect(isCancelled('Escape')).toBe(false);

        hasTooltip = true;
        expect(isCancelled('Escape')).toBe(true);
        expect(isCancelled('a')).toBe(false);

        detach();
        expect(isCancelled('Escape')).toBe(false);
    });

    it('passes languages and Craft element link options to both rich text editor modes', () => {
        const linkOptions = [{
            label: 'Entry',
            elementType: 'craft\\elements\\Entry',
            refHandle: 'entry',
            sources: ['*', 'section:news'],
            criteria: { uri: ':notempty:' },
        }];
        vi.stubGlobal('Craft', { t: (_category: string, text: string) => text });
        const richTextLanguage = { ui: 'en', content: 'ar' };
        const config = richTextEditorConfig({ elementSiteId: 2, richTextLanguage, richTextLinkOptions: linkOptions });

        expect(config).toMatchObject({
            elementSiteId: 2,
            language: richTextLanguage,
            linkOptions,
            advancedLinkFields: [{
                label: 'Open in new tab?',
                value: 'target',
                conversion: { type: 'bool', value: '_blank', model: 'craftTarget', view: 'target' },
            }],
            toolbar: { items: expect.arrayContaining(['link']) },
        });
    });

    it('leaves nested entries out of text pasted into the rich text dialog', () => {
        const on = vi.fn();
        pasteWithoutNestedEntries({ editing: { view: { focus: vi.fn(), document: { on } } } });

        const [event, callback, options] = on.mock.calls[0];
        // Craft's own handler has the normal priority, so this has to run first.
        expect([event, options]).toEqual(['clipboardInput', { priority: 'high' }]);

        const data: Record<string, string> = {
            'text/html': '<p>Before</p><craft-entry data-entry-id="12" data-site-id="1">&nbsp;</craft-entry><p>After</p>',
            'text/plain': 'The <craft-entry> tag',
        };
        const dataTransfer = { getData: (type: string) => data[type] ?? '' };
        callback({}, { dataTransfer });

        expect(dataTransfer.getData('text/html')).toBe(
            '<p>Before</p><entry data-entry-id="12" data-site-id="1">&nbsp;</entry><p>After</p>',
        );
        expect(dataTransfer.getData('text/plain')).toBe('The <craft-entry> tag');
        expect(dataTransfer.getData('text/rtf')).toBe('');
    });

    it('shows Craft menus opened from the rich text dialog above it', () => {
        const handlers: Record<string, (event: { target: unknown }) => void> = {};
        const listeners: Record<string, (event: unknown) => void> = {};
        const DisclosureMenu = {};
        vi.stubGlobal('Garnish', {
            DisclosureMenu,
            on: (_target: unknown, type: string, handler: (event: { target: unknown }) => void) => { handlers[type] = handler; },
            off: (_target: unknown, type: string) => { delete handlers[type]; },
        });

        const trigger = {};
        const dialog = {
            contains: (element: unknown) => element === trigger,
            appendChild: vi.fn(),
            addEventListener: (type: string, handler: (event: unknown) => void) => { listeners[type] = handler; },
            removeEventListener: (type: string) => { delete listeners[type]; },
        };
        const createMenu = (menuTrigger: unknown) => {
            const item = { focus: vi.fn() };
            const container = { setAttribute: vi.fn(), showPopover: vi.fn() };
            let expanded = true;
            const menu = {
                $trigger: [menuTrigger],
                $container: { 0: container, length: 1, find: () => [item] },
                setContainerPosition: vi.fn(),
                isExpanded: () => expanded,
                hide: vi.fn(() => { expanded = false; }),
            };

            return { menu, container, item };
        };
        const detach = showCraftMenusAbove(dialog as unknown as HTMLElement);

        // Menus elsewhere on the page are Craft's to show.
        const other = createMenu({});
        handlers.show({ target: other.menu });
        expect(dialog.appendChild).not.toHaveBeenCalled();
        expect(other.container.showPopover).not.toHaveBeenCalled();

        const { menu, container, item } = createMenu(trigger);
        handlers.show({ target: menu });
        expect(dialog.appendChild).toHaveBeenCalledWith(container);
        expect(container.showPopover).toHaveBeenCalledOnce();
        expect(menu.setContainerPosition).toHaveBeenCalledOnce();
        expect(item.focus).toHaveBeenCalledOnce();

        // Escape closes the menu and leaves the dialog open.
        const escape = { key: 'Escape', preventDefault: vi.fn(), stopPropagation: vi.fn() };
        listeners.keydown(escape);
        expect(menu.hide).toHaveBeenCalledOnce();
        expect(escape.preventDefault).toHaveBeenCalledOnce();
        listeners.keydown(escape);
        expect(escape.preventDefault).toHaveBeenCalledOnce();

        // Closing the dialog closes a menu that's still open.
        const { menu: reopened } = createMenu(trigger);
        handlers.show({ target: reopened });
        detach();
        expect(reopened.hide).toHaveBeenCalledOnce();
        expect(handlers).toEqual({});
        expect(listeners).toEqual({});
    });

    it('borrows the CKEditor tooltip while the rich text dialog is open', () => {
        const createContainer = () => {
            const container = { appendChild: vi.fn((child: { parentElement: unknown }) => { child.parentElement = container; }) };

            return container;
        };
        const fieldContainer = createContainer();
        const dialogContainer = createContainer();
        const element = {
            parentElement: fieldContainer as unknown,
            setAttribute: vi.fn(),
            removeAttribute: vi.fn(),
            showPopover: vi.fn(),
        };
        let update: () => void = () => undefined;
        const tooltip = {
            element,
            isVisible: false,
            on: (_event: string, callback: () => void) => { update = callback; },
            off: vi.fn(),
        };
        const show = (isVisible: boolean) => {
            tooltip.isVisible = isVisible;
            update();
        };
        let modal = true;
        const dialog = { shadowRoot: { querySelector: () => ({ matches: () => modal }) } };
        const detach = showCkeditorTooltipsAbove({
            ui: { tooltipManager: { balloonPanelView: tooltip }, view: { body: { bodyCollectionContainer: dialogContainer } } },
        } as unknown as Parameters<typeof showCkeditorTooltipsAbove>[0], dialog as unknown as HTMLElement);

        show(true);
        expect(element.parentElement).toBe(dialogContainer);
        expect(element.showPopover).toHaveBeenCalledOnce();

        // CKEditor does this for each change in the editor. Moving the tooltip again would leave it open in Safari.
        show(false);
        expect(element.removeAttribute).toHaveBeenLastCalledWith('popover');
        show(true);
        expect(element.showPopover).toHaveBeenCalledTimes(2);
        expect(dialogContainer.appendChild).toHaveBeenCalledOnce();
        show(false);

        // An editor in a Craft modal above the dialog shows its own tooltips.
        modal = false;
        show(true);
        expect(element.parentElement).toBe(fieldContainer);
        show(false);

        // The page's editors still need it after the dialog closes.
        modal = true;
        show(true);
        detach();
        expect(element.parentElement).toBe(fieldContainer);
        expect(tooltip.off).toHaveBeenCalledWith('change:isVisible', update);
    });

    it('normalizes Craft maps and honours an explicit dropdown default', () => {
        expect(normalizeDropdownOptions({ basic: 'Basic', pro: 'Pro' })).toEqual([
            { label: 'Basic', value: 'basic', default: false },
            { label: 'Pro', value: 'pro', default: false },
        ]);
        expect(defaultSelectValue([
            { label: 'Basic', value: 'basic' },
            { label: 'Pro', value: 'pro', default: true },
        ])).toBe('pro');
    });

    it('converts stored date/time shapes without leaking invalid objects', () => {
        expect(normalizeDateForEditor('2026-09-13T11:12:00+10:00')).toBe('2026-09-13');
        expect(normalizeDateForEditor('not-a-date')).toBe('');
        expect(normalizeTimeForEditor('2026-09-13T07:05:00Z')).toBe('07:05');
        expect(normalizeTimeForEditor('7:05 pm')).toBe('19:05');
        expect(normalizeTimeForEditor('12:00 AM')).toBe('00:00');
        expect(normalizeTimeForEditor('12:00 PM')).toBe('12:00');
    });

    it('reads pasted times in the user’s own format', () => {
        const read = (value: string, timeFormat: string, am = 'am', pm = 'pm') => {
            vi.stubGlobal('Craft', { timepickerOptions: { timeFormat, lang: { am, pm } } });
            return normalizeTimeForEditor(value);
        };

        // Greek, Colombian Spanish and Korean AM/PM words, as Craft provides them.
        expect(read('2:30 μ.μ.', 'g:i A', 'πμ', 'μμ')).toBe('14:30');
        expect(read('12:15 πμ', 'g:i A', 'πμ', 'μμ')).toBe('00:15');
        expect(read('2:30 PM', 'g:i A', 'πμ', 'μμ')).toBe('14:30');
        expect(read('2:30\u202fp.\u00a0m.', 'g:i A', 'a\u00a0m', 'p\u00a0m')).toBe('14:30');
        expect(read('오후 2:30', 'A g:i', '오전', '오후')).toBe('14:30');
        // Danish and Canadian French separators.
        expect(read('14.30', 'H.i')).toBe('14:30');
        expect(read('14 h 30', 'H \\h i')).toBe('14:30');
        expect(read('14:30:05', 'H.i')).toBe('14:30');
        // Unknown words only matter on a 12-hour clock.
        expect(read('2:30 μ.μ.', 'g:i A')).toBe('');
        expect(read('9:30 Uhr', 'H:i')).toBe('09:30');
        expect(read('14.30', 'H:i')).toBe('');
        // Text that carries on isn't a time, and more can follow AM or PM.
        expect(read('24.12.2026', 'H.i')).toBe('');
        expect(read('10.20.30.40', 'H.i')).toBe('');
        expect(read('14-30', 'H.i')).toBe('');
        expect(read('9:30 AM EST', 'g:i A')).toBe('09:30');
        expect(read('2:30 pm – 3:30 pm', 'g:i A')).toBe('14:30');
        expect(read('14:30\nRoom 2', 'H:i')).toBe('14:30');
        vi.unstubAllGlobals();
    });

    it('keeps canonical keys unique and fills the next available position', () => {
        const used = new Set(['col0', 'col2']);

        expect(ensurePrefixedKey('col2', 'col', used)).toBe('col1');
        expect(ensurePrefixedKey('legacy', 'col', used)).toBe('col3');
    });

    it('keeps existing named keys when new columns and rows are inserted before them', () => {
        const columns = ['col_new', 'col0', 'col1'].map((_id) => ({
            _id, heading: _id, type: 'singleline', width: '', align: 'left', options: [],
        }));
        const payload = JSON.parse(serializeValueBlob(columns, [
            { _id: 'row_new', col_new: 'New', col0: '', col1: '' },
            { _id: 'row0', col_new: '', col0: 'Original A', col1: 'Original B' },
            { _id: 'row1', col_new: '', col0: 'Original C', col1: 'Original D' },
        ], { name: 'insertions', columns: {}, rows: {} }));
        expect(Object.keys(payload.columns)).toEqual(['col2', 'col0', 'col1']);
        expect(Object.keys(payload.rows)).toEqual(['row2', 'row0', 'row1']);
        expect(payload.rows.row0.col0).toBe('Original A');
        expect(payload.rows.row1.col1).toBe('Original D');
    });

    it('serializes temporary column IDs as canonical keys without losing their cells', () => {
        const payload = JSON.parse(serializeValueBlob([
            { _id: 'col_mabc_123', heading: 'Plan', type: 'singleline', width: '', align: 'left', options: [] },
            { _id: 'col0', heading: 'Price', type: 'singleline', width: '', align: 'left', options: [] },
        ], [
            { _id: 'row_temporary9', col_mabc_123: 'Basic', col0: '$9' },
        ], { name: 'pricing', columns: {}, rows: {} }));

        expect(Object.keys(payload.columns)).toEqual(['col1', 'col0']);
        expect(payload.rows).toEqual({ row0: { col1: 'Basic', col0: '$9' } });
    });

    it('serializes the stable initial payload used by Craft change tracking', () => {
        expect(serializeValueBlob([
            {
                _id: 'col0',
                heading: 'Plan',
                type: 'singleline',
                width: '',
                align: 'left',
                options: [],
            },
        ], [
            { _id: 'row0', col0: 'Basic' },
        ], {
            name: 'tableMaker',
            columns: {},
            rows: {},
            enableWidthColumn: true,
            enableAlignmentColumn: true,
        })).toBe('{"columns":{"col0":{"heading":"Plan","type":"singleline","width":"","align":"left"}},"rows":{"row0":{"col0":"Basic"}}}');
    });

    it('keeps the rows of a table when the browser goes back to the page', () => {
        // As in Plugin Kit, whose components need a browser.
        class Control {
            rows = ['Own'];

            formStateRestoreCallback(state: string): void {
                this.restoreFormState(state);
            }

            restoreFormState(state: string): void {
                this.rows = JSON.parse(state);
            }
        }
        const [guarded, other] = [new Control(), new Control()];

        ignoreRestoredState(guarded as unknown as HTMLElement);
        guarded.formStateRestoreCallback('["Another table"]');
        other.formStateRestoreCallback('["Another table"]');

        expect(guarded.rows).toEqual(['Own']);
        expect(other.rows).toEqual(['Another table']);
    });

    it('preserves layout metadata while its editing controls are hidden', () => {
        for (const [enableWidthColumn, enableAlignmentColumn] of [[false, false], [true, false], [false, true]]) {
            const settings = {
                name: 'hiddenLayout', enableWidthColumn, enableAlignmentColumn,
                columns: { col0: { heading: 'Plan', type: 'singleline', width: '37%', align: 'right' } },
                rows: { row0: { col0: 'Before' } },
            };
            const columns = seedColumns(settings);
            const rows = seedContentRows(settings, columns);
            rows[0].col0 = 'After';
            const payload = JSON.parse(serializeValueBlob(columns, rows, settings));
            expect(payload.columns.col0.width).toBe('37%');
            expect(payload.columns.col0.align).toBe('right');
            expect(payload.rows.row0.col0).toBe('After');
        }
    });

    it.each([false, true])('keeps a blank alignment until another is chosen, with the Alignment menu shown: %s', async (enableAlignmentColumn) => {
        const settings = {
            name: 'blankAlignment', enableAlignmentColumn,
            columns: { col0: { heading: 'Plan', type: 'singleline' }, col1: { heading: 'Price', type: 'singleline', align: 'right' } },
            rows: { row0: { col0: 'Before' } },
        };
        const columns = seedColumns(settings);
        const rows = seedContentRows(settings, columns);
        rows[0].col0 = 'After';
        expect(JSON.parse(serializeValueBlob(columns, rows, settings)).columns.col0.align).toBe('');

        const dialog = new ColumnsSchemaDialog(settings);
        const state = dialog as any;
        vi.spyOn(state, 'mount').mockImplementation(() => undefined);
        void dialog.open(columns);
        const align = (changes: object[]) => state.toDefinitions(changes).map((column: { align: string }) => column.align);
        const [plan, price] = state.draftRows;
        expect(align([{ ...plan, heading: 'Name', type: 'number' }, price, { _id: 'new' }])).toEqual(['', 'right', 'left']);
        expect(align([{ ...plan, align: 'left' }, price])).toEqual(['left', 'right']);
        state.close(null);
    });

    it('rejects pasted type choices while retaining existing column types', async () => {
        const dialog = new ColumnsSchemaDialog({
            name: 'restricted', columns: {}, rows: {}, typeOptions: { singleline: 'Single-line text' },
        });
        const state = dialog as any;
        vi.spyOn(state, 'mount').mockImplementation(() => undefined);
        const pending = dialog.open([
            { _id: 'col0', heading: 'Text', width: '', align: 'left', type: 'singleline', options: [] },
            { _id: 'col1', heading: 'Choice', width: '', align: 'left', type: 'select', options: [{ label: 'Plan', value: 'plan' }] },
        ]);
        const pasted = state.normalizeDraft([
            { ...state.draftRows[0], type: 'checkbox' },
            state.draftRows[1],
            { _id: 'col_new', heading: 'New', type: 'number' },
        ]);
        expect(pasted.map((column: any) => column.type)).toEqual(['singleline', 'select', 'singleline']);
        expect(pasted[1].options[0].value).toBe('plan');
        state.close(null);
        await expect(pending).resolves.toBeNull();
    });

    it('keeps dropdown options while a column has another type', async () => {
        const dialog = new ColumnsSchemaDialog({ name: 'types', columns: {}, rows: {} });
        const state = dialog as any;
        vi.spyOn(state, 'mount').mockImplementation(() => undefined);
        const options = [{ label: 'Design', value: 'design' }, { label: 'Development', value: 'dev', default: true }];
        const pending = dialog.open([
            { _id: 'col0', heading: 'Track', width: '', align: 'left', type: 'select', options },
        ]);
        const before = state.draftRows[0].options;
        const text = state.normalizeDraft([{ ...state.draftRows[0], type: 'singleline' }]);
        const back = state.normalizeDraft([{ ...text[0], type: 'select' }]);

        expect(before).toHaveLength(2);
        expect(back[0].options).toEqual(before);
        // They aren't saved with a type that doesn't use them.
        expect(serializeValueBlob(text, [], { name: 'types', columns: {}, rows: {} })).not.toContain('design');
        state.close(null);
        await expect(pending).resolves.toBeNull();
    });

    it('keeps a stored type only among its own column choices', () => {
        const settings = {
            name: 'restricted', columns: {}, rows: {},
            typeOptions: { checkbox: 'Checkbox' },
            typeLabels: { checkbox: 'Checkbox', singleline: 'Single-line text', select: 'Dropdown' },
        };
        expect(columnTypeChoices(settings)).toEqual([{ value: 'checkbox', label: 'Checkbox' }]);
        expect(columnTypeChoices(settings, 'singleline')).toEqual([
            { value: 'checkbox', label: 'Checkbox' }, { value: 'singleline', label: 'Single-line text' },
        ]);
        expect(columnTypeChoices(settings, 'select').map((option) => option.value)).toEqual(['checkbox', 'select']);
        expect(columnTypeChoices(settings, 'checkbox')).toEqual([{ value: 'checkbox', label: 'Checkbox' }]);
    });

    it('retains exact numeric strings from the initial server form snapshot', () => {
        const numbers = ['1.0e-5', '1.0e+20', '1.0e-7', '-0', '1.2345678901234567'];
        const settings = {
            name: 'numbers',
            columns: { col0: { heading: 'Number', type: 'number' } },
            rows: Object.fromEntries(numbers.map((value, index) => [`row${index}`, { col0: value }])),
        };
        const columns = seedColumns(settings);
        const payload = JSON.parse(serializeValueBlob(columns, seedContentRows(settings, columns), settings));
        expect(Object.values(payload.rows).map((row: any) => row.col0)).toEqual(numbers);
    });

    it('serializes explicit false defaults for select options', () => {
        const payload = serializeValueBlob([{
            _id: 'col0',
            heading: 'Plan',
            type: 'select',
            width: '',
            align: 'left',
            options: [
                { label: 'Basic', value: 'basic' },
                { label: 'Pro', value: 'pro', default: true },
            ],
        }], [
            { _id: 'row0', col0: 'basic' },
        ], {
            name: 'tableMaker',
            columns: {},
            rows: {},
            enableWidthColumn: true,
            enableAlignmentColumn: true,
        });

        expect(payload).toContain('"options":[{"label":"Basic","value":"basic","default":false},{"label":"Pro","value":"pro","default":true}]');
    });
});
