import { Controller } from '@hotwired/stimulus';

/**
 * The sidebar panel is capped to the space below the navbar: at the top of the page the navbar occupies part of the
 * viewport, and once the page is scrolled the navbar is out of view and the panel fills the viewport. The cap follows
 * the navbar's measured bottom edge, because its height depends on its content and on the width of the page, and a
 * fixed cap either puts part of the menu below the fold or leaves the pinned panel short.
 */
export default class extends Controller<HTMLElement> {
    private readonly update = (): void => {
        const navbar = document.querySelector('nav.navbar');
        if (!(navbar instanceof HTMLElement)) {
            return;
        }

        const bottom = Math.max(0, Math.round(navbar.getBoundingClientRect().bottom));
        this.element.style.setProperty(
            '--sidebar-panel-max-height',
            `calc(100vh - var(--sticky-offset) - ${bottom}px)`,
        );
    };

    connect(): void {
        window.addEventListener('scroll', this.update, { passive: true });
        window.addEventListener('resize', this.update);
        this.update();
    }

    disconnect(): void {
        window.removeEventListener('scroll', this.update);
        window.removeEventListener('resize', this.update);
    }
}