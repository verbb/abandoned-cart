import type { PkCombobox, PkComboboxAsyncOption } from '@verbb/plugin-kit-web/components/combobox.js';
import type { PkDialog } from '@verbb/plugin-kit-web/components/dialog.js';
import { errorMessage, t, type CraftSlideout } from './craft.js';

type EmailData = {
    id: number | null;
    sequenceId: number;
    position: number;
    delayMinutes: number;
    subject: string;
    previewText: string | null;
    heading: string | null;
    message: string | null;
    buttonLabel: string | null;
    discountCode: string | null;
    emailTemplateId: number | null;
};

type StartPreset = { label: string; group?: string; subject?: string; previewText?: string; heading?: string; message?: string; buttonLabel?: string; discountCode?: string; delayMinutes?: number };

type EditorConfig = {
    sequenceId: number;
    isFallback: boolean;
    maxEmails: number;
    testEmail: string | null;
    tokens: Record<string, string>;
    starts: Record<string, StartPreset>;
    templates: { id: number; name: string; isDefault: boolean }[];
    abandonedAfter: string;
    discountCodes: { code: string; discount: string; enabled: boolean }[];
};

type Cart = { id: number; label: string };

async function searchCarts(query: string, signal: AbortSignal): Promise<PkComboboxAsyncOption[]> {
    try {
        const response = await Craft.sendActionRequest<{ carts: Cart[] }>('GET', 'abandoned-cart/sequences/search-carts', { params: { search: query }, signal });

        return response.data.carts.map(cart => ({ value: String(cart.id), label: cart.label }));
    } catch (error) {
        // Axios rejects an aborted request with its own CanceledError, but the combobox only ignores an AbortError. It
        // aborts the search in flight whenever the list closes, which would otherwise log an error.
        throw signal.aborted ? new DOMException('Aborted', 'AbortError') : error;
    }
}

/**
 * Turns a combobox into a real-cart picker that searches the store's incomplete carts as the user types, by the
 * customer's email or the order number. A fixed list could only hold the most recently changed carts, so on a busy
 * store the cart someone wants to try was rarely in it. The combobox aborts earlier searches still in flight (through
 * the signal) and ignores their responses.
 */
function cartPicker(picker: PkCombobox): PkCombobox {
    picker.async = true;
    picker.fetchOptions = searchCarts;
    picker.withClear = true;
    picker.startTypingMessage = t('Type an email or order number to find a cart.');
    picker.loadingMessage = t('Searching…');

    return picker;
}

/**
 * Stops the combobox showing the last listed option's label for a value that isn't in its list, or one emptied from here.
 * Going back into the box and leaving it would then make that old label the value again. Listing the new value would fix
 * the label too, but what's typed is matched to the list in any letter case, so its spelling couldn't be changed after.
 *
 * This is a workaround, because Plugin Kit's combobox keeps the label in a private field. The square brackets let us reach
 * it, and the type check fails if it's renamed. Remove this once the combobox forgets the label itself.
 */
function forgetLastLabel(picker: PkCombobox): void {
    picker['selectedOptionMeta'] = null;
    picker.requestUpdate();
}

function el<K extends keyof HTMLElementTagNameMap>(tag: K, attributes: Record<string, string> = {}, ...children: (Node | string)[]): HTMLElementTagNameMap[K] {
    const node = document.createElement(tag);

    for (const [name, value] of Object.entries(attributes)) {
        node.setAttribute(name, value);
    }

    node.append(...children);

    return node;
}

function field(label: string, input: HTMLElement, instructions?: string, warning?: string): HTMLElement {
    const id = input.id || `ac-${Math.random().toString(36).slice(2)}`;
    input.id = id;

    // The same markup as a Craft field warning, so it picks up Craft's own styling.
    const warningNode = warning
        ? [el('p', { class: 'warning has-icon' },
            el('span', { class: 'icon', 'aria-hidden': 'true' }),
            el('span', { class: 'visually-hidden' }, t('Warning:')),
            el('span', {}, warning),
        )]
        : [];

    return el('div', { class: 'field' },
        el('div', { class: 'heading' }, el('label', { for: id }, label)),
        ...(instructions ? [el('div', { class: 'instructions' }, el('p', {}, instructions))] : []),
        el('div', { class: 'input ltr' }, input),
        ...warningNode,
    );
}

function splitDelay(minutes: number): { value: number; unit: string } {
    if (minutes > 0 && minutes % 1440 === 0) return { value: minutes / 1440, unit: 'days' };
    if (minutes > 0 && minutes % 60 === 0) return { value: minutes / 60, unit: 'hours' };

    return { value: minutes, unit: minutes ? 'minutes' : 'hours' };
}

class EmailPanel {
    private slideout: CraftSlideout | null = null;
    private form!: HTMLFormElement;
    private iframe!: HTMLIFrameElement;
    private inboxSubject!: HTMLElement;
    private inboxPreview!: HTMLElement;
    private cartPicker!: PkCombobox;
    private status!: HTMLElement;
    private previewTimer = 0;
    private lastFocused: HTMLInputElement | HTMLTextAreaElement | null = null;
    private discountPicker: PkCombobox | null = null;
    private saveButton: HTMLButtonElement | null = null;
    private saving = false;

    constructor(private config: EditorConfig, private email: EmailData) {}

    open(): void {
        const isNew = !this.email.id;
        const panel = el('div', { class: 'ac-panel' });
        const title = isNew
            ? t('New Email · Email {position}', { position: this.email.position })
            : t('Email {position} · {subject}', { position: this.email.position, subject: this.email.subject });

        panel.append(el('header', { class: 'ac-panel__head' }, el('h2', {}, title)));

        this.form = el('form', { class: 'ac-panel__form', novalidate: '' });
        this.buildForm(isNew);

        // Left empty, the preview uses a sample cart.
        this.cartPicker = cartPicker(el('pk-combobox', { class: 'ac-cart-picker', 'aria-label': t('Preview cart'), placeholder: t('A sample cart') }));
        this.cartPicker.addEventListener('pk-change', () => this.schedulePreview(0));

        this.inboxSubject = el('strong', {});
        this.inboxPreview = el('span', { class: 'light' });
        this.iframe = el('iframe', { class: 'ac-preview__frame', title: t('Email preview'), sandbox: 'allow-same-origin' });
        this.status = el('p', { class: 'ac-preview__status light', 'aria-live': 'polite' });

        const preview = el('div', { class: 'ac-panel__preview' },
            el('div', { class: 'ac-inline' }, el('span', { class: 'light' }, t('Previewing with')), this.cartPicker),
            el('div', { class: 'ac-preview' },
                el('div', { class: 'ac-preview__inbox' }, this.inboxSubject, this.inboxPreview),
                this.iframe,
            ),
            this.status,
        );

        panel.append(el('div', { class: 'ac-panel__body' }, this.form, preview));
        panel.append(this.buildFooter(isNew));

        this.slideout = new Craft.Slideout(panel, { containerAttributes: { class: 'ac-slideout' }, closeOnShadeClick: true });

        // Craft's disclosure menu needs its trigger and menu in the page, so it starts once the slideout is open.
        const menuTrigger = panel.querySelector<HTMLElement>('[data-disclosure-trigger]');
        if (menuTrigger) new Garnish.DisclosureMenu(menuTrigger);

        this.slideout.on('close', () => window.setTimeout(() => this.slideout?.destroy(), 300));
        this.schedulePreview(0);
    }

    private buildForm(isNew: boolean): void {
        const data = this.email;

        if (isNew) {
            const start = el('select', {});
            // Each preset's emails are grouped under its name.
            const groups = new Map<string, HTMLOptGroupElement>();
            for (const [key, preset] of Object.entries(this.config.starts)) {
                const option = el('option', { value: key }, preset.label);

                if (!preset.group) {
                    start.append(option);
                    continue;
                }

                if (!groups.has(preset.group)) {
                    const group = el('optgroup', { label: preset.group });
                    groups.set(preset.group, group);
                    start.append(group);
                }

                groups.get(preset.group)!.append(option);
            }
            start.value = 'blank';
            start.addEventListener('change', () => this.applyStart(this.config.starts[start.value]));
            this.form.append(field(t('Start From'), el('div', { class: 'select' }, start), t('Fills in the fields below. Change anything you like.')));
        }

        const delay = splitDelay(data.delayMinutes);
        const delayValue = el('input', { type: 'number', class: 'text', min: '0', size: '6', name: 'delay[value]', value: String(delay.value) });
        const delayUnit = el('select', { name: 'delay[unit]' },
            el('option', { value: 'minutes' }, t('minutes')),
            el('option', { value: 'hours' }, t('hours')),
            el('option', { value: 'days' }, t('days')),
        );
        delayUnit.value = delay.unit;
        this.form.append(field(t('Send'), el('div', { class: 'ac-inline' }, delayValue, el('div', { class: 'select' }, delayUnit),
            el('span', { class: 'light' }, data.position === 1 ? t('after the cart is abandoned ({time} without changes)', { time: this.config.abandonedAfter }) : t('after the previous email')))));

        const text = (name: keyof EmailData, label: string, instructions?: string, multiline = false) => {
            const input = multiline
                ? el('textarea', { class: 'text fullwidth', name, rows: '6' })
                : el('input', { type: 'text', class: 'text fullwidth', name });
            input.value = String(data[name] ?? '');
            input.addEventListener('focus', () => { this.lastFocused = input; });
            this.form.append(field(label, input, instructions));

            return input;
        };

        text('subject', t('Subject'));
        text('previewText', t('Preview Text'), t('Shown after the subject in most inboxes.'));
        text('heading', t('Heading'));
        text('message', t('Message'), t('Blank lines start a new paragraph.'), true);

        const tokens = el('div', { class: 'ac-tokens' }, el('span', { class: 'light' }, t('Insert:')));
        for (const [token, label] of Object.entries(this.config.tokens)) {
            const button = el('button', { type: 'button', class: 'ac-chip ac-chip--button' }, label);
            button.addEventListener('mousedown', event => event.preventDefault());
            button.addEventListener('click', () => this.insertToken(`{${token}}`));
            tokens.append(button);
        }
        this.form.append(tokens);

        text('buttonLabel', t('Button Label'));
        this.form.append(this.buildDiscountPicker(String(data.discountCode ?? '')));

        const template = el('select', { name: 'emailTemplateId' }, el('option', { value: '' }, t('Default template')));
        for (const option of this.config.templates) template.append(el('option', { value: String(option.id) }, option.name + (option.isDefault ? ` (${t('default')})` : '')));
        template.value = data.emailTemplateId ? String(data.emailTemplateId) : '';
        this.form.append(field(t('Email Template'), el('div', { class: 'select' }, template), t('Manage templates in Settings → Email Templates.')));

        this.form.addEventListener('input', () => this.schedulePreview());
        this.form.addEventListener('change', () => this.schedulePreview());
        this.form.addEventListener('submit', event => { event.preventDefault(); void this.save(); });
    }

    /**
     * Commerce coupon codes to choose from, each with its discount's name. A code that isn't listed, such as one
     * from another plugin, can still be typed. `values()` reads the code from the picker itself.
     */
    private buildDiscountPicker(current: string): HTMLElement {
        const picker = document.createElement('pk-combobox') as PkCombobox;
        picker.allowCustomValue = true;
        picker.withClear = true;
        picker.width = 'full';
        picker.placeholder = t('No discount');
        picker.emptyMessage = t('No matching codes. Press Enter to use what you typed.');
        picker.setAttribute('aria-label', t('Discount Code'));

        const codes = [...this.config.discountCodes];

        if (current && !codes.some(item => item.code === current)) {
            codes.unshift({ code: current, discount: t('Not found in Commerce'), enabled: false });
        }

        for (const item of codes) {
            const option = document.createElement('pk-option');
            option.setAttribute('value', item.code);
            option.setAttribute('label', item.code);
            option.append(
                el('span', { class: 'code' }, item.code),
                ' ',
                el('span', { class: 'light' }, item.enabled ? `· ${item.discount}` : `· ${item.discount} (${t('disabled')})`),
            );
            picker.append(option);
        }

        picker.value = current;
        picker.addEventListener('pk-change', () => {
            forgetLastLabel(picker);
            this.schedulePreview();
        });
        this.discountPicker = picker;

        return field(
            t('Discount Code'),
            el('div', {}, picker),
            t('A Commerce coupon code to apply when the customer returns.'),
            t('Discounts work best in the last email, so customers who’d buy anyway don’t learn to wait for one.'),
        );
    }

    /** Craft's slideout footer: Send Test, Close, and Save with Delete in its menu. */
    private buildFooter(isNew: boolean): HTMLElement {
        const test = el('button', { type: 'button', class: 'btn' }, t('Send Test'));
        test.addEventListener('click', () => void this.openTestDialog());

        const note = el('span', { class: 'light ac-panel__note' }, isNew
            ? t('Carts already in this sequence keep their emails. New carts get this one.')
            : t('Saved wording changes also apply to carts already waiting for this email. Timing changes apply to carts that enter from now on.'));
        const close = el('button', { type: 'button', class: 'btn' }, t('Close'));
        close.addEventListener('click', () => this.slideout?.close());
        // Craft's button markup: its `loading` class hides the `.label` child and shows the `.spinner` child.
        const save = el('button', { type: 'button', class: 'btn submit' },
            el('div', { class: 'label' }, isNew ? t('Add Email') : t('Save')),
            el('div', { class: 'spinner spinner-absolute' }, el('span', { class: 'visually-hidden' }, Craft.t('app', 'Loading'))),
        );
        save.addEventListener('click', () => void this.save());
        this.saveButton = save;

        const footer = el('footer', { class: 'ac-panel__foot' }, note, test, close);

        if (isNew) {
            footer.append(save);

            return footer;
        }

        const menuId = `ac-email-menu-${this.email.id}`;
        const remove = el('button', { type: 'button', class: 'menu-item error' }, t('Delete'));
        remove.addEventListener('click', () => void this.remove());
        footer.append(el('div', { class: 'btngroup' },
            save,
            el('button', { type: 'button', class: 'btn submit menubtn', 'aria-label': t('More actions'), 'aria-controls': menuId, 'data-disclosure-trigger': '' }),
            el('div', { id: menuId, class: 'menu menu--disclosure', 'data-align': 'right' }, el('ul', {}, el('li', {}, remove))),
        ));

        return footer;
    }

    /** A dialog for the test address, with room to show why a send failed. */
    private async openTestDialog(): Promise<void> {
        const dialog = document.createElement('pk-dialog') as PkDialog;
        dialog.label = t('Send a Test');

        const input = el('input', { type: 'email', class: 'text fullwidth', autocomplete: 'email', required: '', value: this.config.testEmail ?? '' });
        const error = el('p', { class: 'error ac-test-error', role: 'alert' });
        error.hidden = true;
        const form = el('form', { novalidate: '' },
            field(t('Send To'), input, t('The email is sent as it is now, including changes you haven’t saved, using the cart you’re previewing with.')),
            error,
        );

        const cancel = el('button', { type: 'button', class: 'btn', slot: 'footer' }, t('Cancel'));
        const send = el('button', { type: 'button', class: 'btn submit', slot: 'footer' }, t('Send'));
        cancel.addEventListener('click', () => void dialog.hide());
        send.addEventListener('click', () => form.requestSubmit());

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            error.hidden = true;

            if (!input.value.trim() || !input.checkValidity()) {
                error.textContent = t('Enter a valid email address.');
                error.hidden = false;
                input.focus();

                return;
            }

            send.classList.add('loading');
            send.disabled = true;
            try {
                const response = await Craft.sendActionRequest('POST', 'abandoned-cart/emails/send-test', { data: { ...this.values(), to: input.value.trim() } });
                Craft.cp.displaySuccess(response.data.message);
                void dialog.hide();
            } catch (failure) {
                error.textContent = errorMessage(failure) ?? t('The test couldn’t be sent.');
                error.hidden = false;
            } finally {
                send.classList.remove('loading');
                send.disabled = false;
            }
        });

        dialog.append(form, cancel, send);
        dialog.addEventListener('pk-after-hide', () => {
            Garnish.uiLayerManager.removeLayer(dialog);
            dialog.remove();
        });
        document.body.append(dialog);

        // The dialog gets its own Garnish layer, like Craft's own modals, so Escape doesn't also reach the slideout
        // underneath and close the email panel with its unsaved changes.
        Garnish.uiLayerManager.addLayer(dialog);
        await dialog.updateComplete;
        await dialog.show();
        input.focus();
        input.select();
    }

    private applyStart(preset: StartPreset): void {
        for (const name of ['subject', 'previewText', 'heading', 'message', 'buttonLabel'] as const) {
            const input = this.form.elements.namedItem(name) as HTMLInputElement | null;
            if (input) input.value = String(preset[name] ?? '');
        }
        if (this.discountPicker) {
            this.discountPicker.value = String(preset.discountCode ?? '');
            forgetLastLabel(this.discountPicker);
        }
        this.schedulePreview(0);
    }

    private insertToken(token: string): void {
        const input = this.lastFocused ?? this.form.elements.namedItem('message') as HTMLTextAreaElement;
        const start = input.selectionStart ?? input.value.length;
        const end = input.selectionEnd ?? start;
        input.setRangeText(token, start, end, 'end');
        input.focus();
        this.schedulePreview();
    }

    private values(): Record<string, unknown> {
        const data = new FormData(this.form);
        const values: Record<string, unknown> = {
            id: this.email.id,
            sequenceId: this.email.sequenceId,
            position: this.email.position,
            orderId: this.cartPicker?.value || null,
            delay: { value: data.get('delay[value]'), unit: data.get('delay[unit]') },
            // Read from the picker, not copied over on `pk-change`. A click outside the open list (such as on Save)
            // makes the typed code the picker's value straight away, but `pk-change` only follows once the list's
            // closing animation ends, after the click has already saved.
            discountCode: this.discountPicker?.value ?? '',
        };

        for (const name of ['subject', 'previewText', 'heading', 'message', 'buttonLabel', 'emailTemplateId']) {
            values[name] = data.get(name) ?? '';
        }

        return values;
    }

    private schedulePreview(delay = 350): void {
        window.clearTimeout(this.previewTimer);
        this.previewTimer = window.setTimeout(() => void this.preview(), delay);
    }

    private async preview(): Promise<void> {
        try {
            const response = await Craft.sendActionRequest<{ subject: string; previewText: string; html: string }>('POST', 'abandoned-cart/emails/preview', { data: this.values() });
            this.inboxSubject.textContent = response.data.subject || t('(no subject)');
            this.inboxPreview.textContent = response.data.previewText;
            this.iframe.srcdoc = response.data.html;
            this.status.textContent = '';
        } catch (error) {
            this.status.textContent = errorMessage(error) ?? t('The preview couldn’t be rendered.');
        }
    }

    /**
     * A second click while the save is running would post the same email again, and for a new email that adds a
     * duplicate. So the button is disabled until the request fails, and stays disabled while the page reloads. If
     * the merchant cancels the reload at the browser's leave-page prompt, the email is already saved and the button
     * stays disabled, so it can't add the email again.
     */
    private async save(): Promise<void> {
        if (this.saving) {
            return;
        }

        this.setSaving(true);
        try {
            const response = await Craft.sendActionRequest('POST', 'abandoned-cart/emails/save', { data: this.values() });
            Craft.cp.displaySuccess(response.data.message);
            location.reload();
        } catch (error) {
            Craft.cp.displayError(errorMessage(error) ?? t('Couldn’t save email.'));
            this.setSaving(false);

            // Disabling the focused button dropped focus to the page, so give it back unless the user moved on.
            if (document.activeElement === document.body) this.saveButton?.focus();
        }
    }

    private setSaving(saving: boolean): void {
        this.saving = saving;
        this.saveButton?.classList.toggle('loading', saving);
        if (this.saveButton) this.saveButton.disabled = saving;
    }

    private async remove(): Promise<void> {
        if (!confirm(t('Delete this email? Carts already in the sequence won’t get it.'))) {
            return;
        }

        try {
            await Craft.sendActionRequest('POST', 'abandoned-cart/emails/delete', { data: { id: this.email.id } });
            location.reload();
        } catch (error) {
            Craft.cp.displayError(errorMessage(error));
        }
    }
}

function mountAudiences(): void {
    const input = document.querySelector<HTMLInputElement>('[data-ac-audience-input]');
    const cards = document.querySelectorAll<HTMLButtonElement>('[data-ac-audience]');

    cards.forEach(card => card.addEventListener('click', () => {
        const type = card.dataset.acAudience!;
        if (input) input.value = type;
        cards.forEach(other => other.setAttribute('aria-checked', String(other === card)));
        document.querySelectorAll<HTMLElement>('[data-ac-audience-detail]').forEach((detail) => {
            detail.hidden = detail.dataset.acAudienceDetail !== type;
            detail.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>('input, select, textarea').forEach((field) => {
                field.disabled = Boolean(detail.hidden);
            });
        });
    }));

    // Only the chosen audience's fields are saved, so a hidden panel can't leak settings into another audience.
    input?.form?.addEventListener('submit', () => {
        document.querySelectorAll<HTMLElement>('[data-ac-audience-detail]').forEach((detail) => {
            detail.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>('input, select, textarea').forEach((field) => {
                field.disabled = Boolean(detail.hidden);
            });
        });
    });

    const operator = document.querySelector<HTMLSelectElement>('select[name="audienceSettings[operator]"]');
    operator?.addEventListener('change', () => {
        const between = document.querySelector<HTMLElement>('[data-ac-between]');
        if (between) between.hidden = operator.value !== 'between';
    });
}

function mountCartTester(): void {
    const tester = document.querySelector<HTMLElement>('[data-ac-cart-tester]');
    const picker = tester?.querySelector<PkCombobox>('[data-ac-cart-select]');
    const result = tester?.querySelector<HTMLElement>('[data-ac-cart-result]');

    if (!tester || !picker || !result) {
        return;
    }

    cartPicker(picker).addEventListener('pk-change', async () => {
        if (!picker.value) {
            result.textContent = '';
            return;
        }

        try {
            const response = await Craft.sendActionRequest<{ matches: boolean }>('GET', 'abandoned-cart/sequences/test-cart', { params: { sequenceId: tester.dataset.acCartTester, orderId: picker.value } });
            result.replaceChildren(
                el('pk-status-label', { status: response.data.matches ? 'active' : 'inactive' }, response.data.matches ? t('Matches') : t('No match')),
                ' ',
                response.data.message ?? '',
            );
        } catch (error) {
            result.textContent = errorMessage(error) ?? '';
        }
    });
}

export function mountSequenceEditor(): void {
    const root = document.querySelector<HTMLElement>('[data-ac-sequence-editor]');

    if (!root) {
        return;
    }

    const config = JSON.parse(root.dataset.acSequenceEditor ?? '{}') as EditorConfig;

    mountAudiences();
    mountCartTester();

    document.querySelectorAll<HTMLButtonElement>('[data-ac-edit-email]').forEach(button => button.addEventListener('click', async () => {
        try {
            const response = await Craft.sendActionRequest<{ email: EmailData }>('GET', 'abandoned-cart/emails/get', { params: { id: button.dataset.acEditEmail } });
            new EmailPanel(config, response.data.email).open();
        } catch (error) {
            Craft.cp.displayError(errorMessage(error));
        }
    }));

    document.querySelectorAll<HTMLButtonElement>('[data-ac-add-email]').forEach(button => button.addEventListener('click', () => {
        const position = Number(button.dataset.acAddEmail);
        // New emails start empty; Start From offers the built-in wording.
        const start = config.starts.blank;

        new EmailPanel(config, {
            id: null,
            sequenceId: config.sequenceId,
            position,
            delayMinutes: position > 1 ? 1440 : 0,
            subject: start.subject ?? '',
            previewText: start.previewText ?? '',
            heading: start.heading ?? '',
            message: start.message ?? '',
            buttonLabel: start.buttonLabel ?? '',
            discountCode: null,
            emailTemplateId: null,
        }).open();
    }));
}
