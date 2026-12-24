import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
export default class extends Controller<HTMLElement> {
    static values = { open: { type: Boolean, default: false } };

    declare openValue: boolean;

    connect(): void {
        this.element.addEventListener('hide.bs.modal', this._onHide);

        if (!this.openValue) {
            return;
        }

        // Clear the flag so a Turbo snapshot of this page does not reopen the modal on back navigation.
        this.openValue = false;

        if (undefined === window.bootstrap) {
            return;
        }

        window.bootstrap.Modal.getOrCreateInstance(this.element).show();
    }

    disconnect(): void {
        this.element.removeEventListener('hide.bs.modal', this._onHide);
    }

    private readonly _onHide = (): void => {
        this._resetForm();
    };

    private _resetForm(): void {
        const form = this.element.querySelector<HTMLFormElement>('form');
        if (null === form) {
            return;
        }

        form.querySelectorAll<HTMLElement>('.invalid-feedback').forEach((element): void => element.remove());
        form.querySelectorAll<HTMLElement>('.is-invalid').forEach((element): void => element.classList.remove('is-invalid'));
        form.querySelectorAll<HTMLElement>('[aria-invalid]').forEach((element): void => element.removeAttribute('aria-invalid'));

        form.querySelectorAll<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>('input, textarea, select').forEach((field): void => {
            if (field instanceof HTMLSelectElement) {
                field.selectedIndex = 0;

                return;
            }

            if (
                field instanceof HTMLInputElement
                && ['hidden', 'checkbox', 'radio', 'submit', 'button', 'reset', 'file'].includes(field.type)
            ) {
                return;
            }

            field.value = '';
            if (field instanceof HTMLInputElement) {
                field.removeAttribute('value');
            } else {
                field.textContent = '';
            }
        });
    }
}
