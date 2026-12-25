import { errorMessage } from './craft.js';

/**
 * A row with no figures says something about its state instead, such as "Off". The template gives it the words for the
 * other state too, and each call swaps the two. A row with figures has nothing to swap.
 */
function statusSwapper(row: Element | null): () => void {
    const status = row?.querySelector<HTMLElement>('[data-ac-switched]');

    if (!status) {
        return () => {};
    }

    const other = document.createElement('span');
    other.className = 'light';
    other.textContent = status.dataset.acSwitched ?? '';

    let shown: HTMLElement = status;
    let hidden: HTMLElement = other;

    return () => {
        shown.replaceWith(hidden);
        [shown, hidden] = [hidden, shown];
    };
}

/**
 * The Sequences list: drag to change the match order, and switch sequences on or off in place.
 */
export function mountSequenceList(): void {
    const list = document.querySelector<HTMLElement>('[data-ac-sequences]');

    if (!list) {
        return;
    }

    list.querySelectorAll<HTMLElement>('[data-ac-toggle]').forEach((container) => {
        const id = container.dataset.acToggle;
        const input = container.querySelector<HTMLInputElement>('input');
        const swapStatus = statusSwapper(container.closest('.ac-seq'));
        const isOn = (): boolean => container.classList.contains('on');
        let saved = isOn();
        let saving = false;

        // Craft's lightswitch fires a jQuery change event on its container when toggled.
        $(container).on('change', async () => {
            // One save at a time, because two at once could finish in either order. A press made during a save is picked
            // up by the loop, which stops once what's saved matches the switch.
            if (saving) {
                return;
            }

            saving = true;

            while (isOn() !== saved) {
                const enabled = isOn();

                try {
                    const response = await Craft.sendActionRequest('POST', 'abandoned-cart/sequences/toggle', { data: { id, enabled: enabled ? 1 : 0 } });
                    saved = enabled;
                    swapStatus();
                    input?.setAttribute('aria-label', enabled ? 'on' : 'off');
                    Craft.cp.displaySuccess(response.data.message);
                } catch (error) {
                    // Put the switch back first. When the connection is lost, Craft can't always show the message.
                    $(container).data('lightswitch')[saved ? 'turnOn' : 'turnOff'](true);
                    Craft.cp.displayError(errorMessage(error));
                }
            }

            saving = false;
        });
    });

    if (list.hasAttribute('data-readonly')) {
        return;
    }

    const items = Array.from(list.querySelectorAll<HTMLElement>('.ac-seq:not(.ac-seq--fallback)'));

    if (items.length < 2) {
        return;
    }

    new Garnish.DragSort(items, {
        handle: '.ac-seq__grip',
        axis: 'y',
        collapseDraggees: false,
        magnetStrength: 4,
        onSortChange: async () => {
            const ids = Array.from(list.querySelectorAll<HTMLElement>('.ac-seq:not(.ac-seq--fallback)')).map(item => item.dataset.id);

            list.querySelectorAll<HTMLElement>('.ac-seq:not(.ac-seq--fallback) .ac-seq__order').forEach((order, index) => {
                order.textContent = String(index + 1);
            });

            try {
                const response = await Craft.sendActionRequest('POST', 'abandoned-cart/sequences/reorder', { data: { ids } });
                Craft.cp.displaySuccess(response.data.message);
            } catch (error) {
                Craft.cp.displayError(errorMessage(error));
            }
        },
    });
}

/**
 * The New Sequence dialog: each preset card, and Blank Sequence, is a plain form that creates a sequence. A second
 * click while the first create is loading would post again and create a second copy, so only the first submit goes
 * through. The page is replaced either way, by the new sequence or by this list with its error.
 */
export function mountPresetPicker(): void {
    const presets = document.querySelector<HTMLElement>('.ac-presets');

    if (!presets) {
        return;
    }

    let submitting = false;
    let opensElsewhere = false;

    const setSubmitting = (value: boolean): void => {
        submitting = value;

        // Marks the cards busy, which also gives them a progress cursor.
        if (value) {
            presets.setAttribute('aria-busy', 'true');
        } else {
            presets.removeAttribute('aria-busy');
        }
    };

    // A click with a modifier key sends the form to a new tab or window, or downloads it, and this page stays as it
    // is. So it mustn't stop the cards working here. Keyboard activation fires a `click` with the modifiers too.
    presets.addEventListener('click', (event) => {
        opensElsewhere = event.shiftKey || event.metaKey || event.ctrlKey || event.altKey;
    });

    presets.addEventListener('submit', (event) => {
        const elsewhere = opensElsewhere;
        opensElsewhere = false;

        if (submitting) {
            event.preventDefault();
        } else if (!elsewhere) {
            setSubmitting(true);
        }
    });

    // Going back to a page kept in the browser's back/forward cache would otherwise leave every card doing nothing.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            setSubmitting(false);
        }
    });
}
