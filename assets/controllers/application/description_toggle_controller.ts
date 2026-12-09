import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['content', 'button'];
    static values = { more: String, less: String };

    declare readonly hasContentTarget: boolean;
    declare readonly contentTarget: HTMLElement;
    declare readonly hasButtonTarget: boolean;
    declare readonly buttonTarget: HTMLElement;

    declare readonly moreValue: string;
    declare readonly lessValue: string;

    private resizeObserver: ResizeObserver | null = null;

    connect(): void {
        if (!this.hasContentTarget || !this.hasButtonTarget) {
            return;
        }

        // Wait for layout so clientHeight/scrollHeight are accurate, then reveal the button only when clamped.
        // Content inside a closed collapse measures 0 x 0, so the observer reveals the button once the panel opens.
        const reveal = (): void => {
            if (this.contentTarget.scrollHeight > this.contentTarget.clientHeight + 1) {
                this.buttonTarget.classList.remove('d-none');
            }
        };

        requestAnimationFrame(reveal);
        this.resizeObserver = new ResizeObserver(reveal);
        this.resizeObserver.observe(this.contentTarget);
    }

    disconnect(): void {
        this.resizeObserver?.disconnect();
        this.resizeObserver = null;
    }

    toggle(): void {
        const expanded = this.contentTarget.classList.toggle('expanded');
        this.buttonTarget.textContent = expanded ? this.lessValue : this.moreValue;
    }
}
