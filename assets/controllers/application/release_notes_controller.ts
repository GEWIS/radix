import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
export default class extends Controller<HTMLElement> {
    static values = { markUrl: String, csrf: String, autoMark: Boolean };

    declare readonly markUrlValue: string;
    declare readonly csrfValue: string;
    declare readonly autoMarkValue: boolean;

    private marked = false;

    private wasShown = false;

    connect(): void {
        if (this.autoMarkValue) {
            void this.markSeen();

            return;
        }

        if ('' === this.markUrlValue || !this.element.classList.contains('modal')) {
            return;
        }

        this.element.addEventListener('shown.bs.modal', this.onShown);
        this.element.addEventListener('hidden.bs.modal', this.onHidden);
        window.bootstrap.Modal.getOrCreateInstance(this.element).show();
    }

    disconnect(): void {
        this.element.removeEventListener('shown.bs.modal', this.onShown);
        this.element.removeEventListener('hidden.bs.modal', this.onHidden);
    }

    private readonly onShown = (): void => {
        this.wasShown = true;
    };

    private readonly onHidden = (): void => {
        if (this.wasShown) {
            void this.markSeen();
        }
    };

    private async markSeen(): Promise<void> {
        if (this.marked) {
            return;
        }

        this.marked = true;

        try {
            const response = await fetch(this.markUrlValue, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: new URLSearchParams({ _csrf_token: this.csrfValue }),
            });

            if (!response.ok) {
                this.marked = false;
            }
        } catch {
            this.marked = false;
        }
    }
}
