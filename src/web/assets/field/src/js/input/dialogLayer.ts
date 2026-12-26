/** The element with keyboard focus, including one inside a component's shadow root. */
const focusedElement = (): HTMLElement | null => {
    let element = document.activeElement;

    while (element?.shadowRoot?.activeElement) {
        element = element.shadowRoot.activeElement;
    }

    return element instanceof HTMLElement ? element : null;
};

/**
 * Add an open `pk-dialog` to the page as Craft's top layer, and return a function that takes it away again.
 *
 * Craft sends Escape to its top layer, which would otherwise be the slideout or Preview behind the dialog. Taking an
 * open dialog out of the page doesn't move focus back, so that happens here as well.
 */
export const showDialog = (dialog: HTMLElement): (() => void) => {
    let opener: HTMLElement | null = null;

    // A row menu moves focus back to its button straight after the action that opened this dialog.
    queueMicrotask(() => {
        opener = focusedElement();
    });

    Garnish.uiLayerManager.addLayer(dialog);
    document.body.appendChild(dialog);

    return () => {
        // Slideouts and modals remove whichever layer is on top when they close. If that was this one, theirs is left.
        if (Garnish.uiLayerManager.getLayerIndex(dialog)) {
            Garnish.uiLayerManager.removeLayer(dialog);
        } else if (Garnish.uiLayerManager.layer > 0) {
            Garnish.uiLayerManager.removeLayer();
        }

        dialog.remove();

        if (opener?.isConnected) {
            opener.focus({ preventScroll: true });
        }
    };
};

/**
 * Close a table's open row menu on Escape before Craft sees the key, so a slideout behind it stays open.
 */
export const containRowMenuEscape = (container: HTMLElement): void => {
    container.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }

        // A date picker has already closed its calendar, but lets the key carry on to Craft.
        if (event.defaultPrevented) {
            event.stopPropagation();
            return;
        }

        const menu = event.composedPath().find((target): target is HTMLElement & { open: boolean } => {
            return target instanceof HTMLElement && target.localName === 'pk-dropdown-menu';
        });

        if (!menu?.open) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        menu.open = false;
        menu.querySelector<HTMLElement>('[slot="trigger"]')?.focus({ preventScroll: true });
    });
};
