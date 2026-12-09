import { Controller } from '@hotwired/stimulus';

/**
 * A permalink can point at a comment inside a collapsed earlier discussion. Opening the page or following the link
 * would otherwise leave the comment hidden, so the panel that contains the target is opened here.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    connect(): void {
        this.openFromHash();
        window.addEventListener('hashchange', this.openFromHash);
    }

    disconnect(): void {
        window.removeEventListener('hashchange', this.openFromHash);
    }

    private readonly openFromHash = (): void => {
        let id: string;
        try {
            id = decodeURIComponent(window.location.hash.slice(1));
        } catch {
            // A hash with a malformed percent-escape is not a comment id.
            return;
        }
        if ('' === id) {
            return;
        }

        const comment = document.getElementById(id);
        let collapse = comment?.closest('.collapse') ?? null;

        while (collapse) {
            collapse.classList.add('show');
            const toggle = document.querySelector(`[data-bs-target="#${collapse.id}"]`);
            toggle?.classList.remove('collapsed');
            toggle?.setAttribute('aria-expanded', 'true');
            collapse = collapse.parentElement?.closest('.collapse') ?? null;
        }
    };
}
