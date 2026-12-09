import { Controller } from '@hotwired/stimulus';
import type { ActionEvent } from '@hotwired/stimulus';

declare global {
    interface Window {
        bootstrap: {
            Modal: {
                getOrCreateInstance(element: Element): {
                    show(relatedTarget?: Element): void;
                    hide(): void;
                };
            };
        };
    }
}

/** What a picture is placed into: both description editors record when they were last focused and insert an image. */
interface ImageHostEditor {
    readonly focusedAt: number;
    insertImage(url: string): void;
}

/**
 * The image browser behind the description editor's toolbar button: what the content contains, and where a new
 * image is uploaded. The page and career editors differ only in the editor outlet pictures are placed in, so a
 * subclass declares that outlet and nothing else.
 *
 * An upload is not finished when the file has arrived; a worker renders the sizes the website serves and publishes
 * that over Mercure, and each message re-renders the listing, so a waiting thumbnail becomes placeable. This
 * controller is on the modal rather than in the live component, so a re-render neither closes the dialog nor drops
 * the connection.
 *
 * A description is written in two languages side by side, so a picture is placed in the editor that was focused last.
 */
export default abstract class ContentImageBrowserController extends Controller<HTMLElement> {
    static targets = ['input', 'error'];
    static values = {
        hubUrl: String,
        uploadUrl: String,
        uploadToken: String,
        owner: { type: Number, default: 0 },
        flow: { type: String, default: '' },
    };

    declare readonly inputTarget: HTMLInputElement;
    declare readonly hasErrorTarget: boolean;
    declare readonly errorTarget: HTMLElement;

    declare readonly hubUrlValue: string;
    declare readonly uploadUrlValue: string;
    declare readonly uploadTokenValue: string;
    declare readonly ownerValue: number;
    declare readonly flowValue: string;

    private source: EventSource | null = null;

    /** The editors of this page, one per language; the subclass supplies them from its outlets. */
    protected abstract get editors(): ImageHostEditor[];

    connect(): void {
        if ('' === this.hubUrlValue) {
            return;
        }

        this.source = new EventSource(this.hubUrlValue, { withCredentials: true });
        this.source.onmessage = (): void => this.changed();
    }

    disconnect(): void {
        this.source?.close();
        this.source = null;
    }

    open(): void {
        this.hideError();
        this.modal().show();
    }

    /**
     * The two dialogs are opened one at a time rather than both at once: Bootstrap applies the same stacking to
     * every modal, and the one closed first removes the body's scroll handling. The button is passed to `show()` as
     * the related target, which is what confirm_modal_controller.ts uses to pick the question and the action.
     */
    confirm(event: Event): void {
        const trigger = event.currentTarget as HTMLElement;
        const dialog = document.getElementById('confirm-modal');

        if (null === dialog) {
            return;
        }

        this.element.addEventListener(
            'hidden.bs.modal',
            () => {
                // Registered only when the confirm dialog is shown: registered earlier, a confirm dialog
                // dismissed without confirming would reopen this one.
                dialog.addEventListener('hidden.bs.modal', () => this.open(), { once: true });
                window.bootstrap.Modal.getOrCreateInstance(dialog).show(trigger);
            },
            { once: true },
        );

        this.modal().hide();
    }

    browse(): void {
        this.inputTarget.click();
    }

    picked(): void {
        const file = this.inputTarget.files?.item(0) ?? null;
        if (null === file) {
            return;
        }

        void this.upload(file);
    }

    dragOver(event: DragEvent): void {
        event.preventDefault();
        this.element.classList.add('upload-dragover');
    }

    dragLeave(): void {
        this.element.classList.remove('upload-dragover');
    }

    dropped(event: DragEvent): void {
        event.preventDefault();
        this.element.classList.remove('upload-dragover');

        const file = event.dataTransfer?.files.item(0) ?? null;
        if (null === file) {
            return;
        }

        void this.upload(file);
    }

    insert(event: ActionEvent): void {
        const url = String(event.params.url ?? '');
        if ('' === url) {
            return;
        }

        this.editor()?.insertImage(url);
        this.modal().hide();
    }

    private async upload(file: File): Promise<void> {
        this.hideError();

        const body = new FormData();
        body.append('image', file);
        body.append('_csrf_token', this.uploadTokenValue);
        // The owner is filed under the company or page it belongs to, or under the run of the flow while that owner
        // is still being created; an endpoint that takes the owner from the signed-in user ignores these fields.
        if (0 !== this.ownerValue) {
            body.append('owner', String(this.ownerValue));
        }
        if ('' !== this.flowValue) {
            body.append('flow', this.flowValue);
        }

        try {
            const response = await fetch(this.uploadUrlValue, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { 'Sec-Fetch-Site': 'same-origin' },
            });

            const stored = (await response.json()) as { url?: string; error?: string };
            if (!response.ok || 'string' !== typeof stored.url) {
                this.showError(stored.error ?? '');

                return;
            }
        } catch {
            this.showError('');

            return;
        } finally {
            // Cleared so that picking the same file again after a failure still counts as a change.
            this.inputTarget.value = '';
        }

        this.changed();
    }

    private modal(): { show(relatedTarget?: Element): void; hide(): void } {
        return window.bootstrap.Modal.getOrCreateInstance(this.element);
    }

    private changed(): void {
        this.dispatch('changed');
    }

    private editor(): ImageHostEditor | null {
        return this.editors.reduce<ImageHostEditor | null>(
            (chosen, editor) => (null === chosen || editor.focusedAt > chosen.focusedAt ? editor : chosen),
            null,
        );
    }

    private showError(message: string): void {
        if (!this.hasErrorTarget) {
            return;
        }

        // The element contains the default message, which stays when the server sends none.
        if ('' !== message) {
            this.errorTarget.textContent = message;
        }

        this.errorTarget.classList.remove('d-none');
    }

    private hideError(): void {
        if (!this.hasErrorTarget) {
            return;
        }

        this.errorTarget.classList.add('d-none');
    }
}
