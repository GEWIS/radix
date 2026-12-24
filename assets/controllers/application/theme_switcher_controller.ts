import { Controller } from '@hotwired/stimulus';

declare global {
    interface Window {
        gewisTheme?: {
            preferred(): string | null;
            apply(theme: string): void;
            store(theme: string): void;
            unlocked(theme: string): boolean;
            unlock(theme: string): void;
        };
    }
}

const THEME_EVENT = 'gewis:themechange';

interface ThemeEventDetail {
    theme: string;
    resolvedTheme: string;
}

/**
 * The theme buttons in the navigation menu.
 *
 * Applying a theme is not done here: that has to happen before the first paint, so it is in `color-modes.js`, which
 * the base layout inlines in the head. This marks which button is active and records a choice when one is pressed,
 * both of which need the document body and neither of which is urgent.
 *
 * The active button is found by comparing rather than by querying for the stored value, so a theme with no button
 * (a value left in storage by an older version) leaves all buttons unpressed instead of failing on a missing element.
 * The special-theme section carries `data-theme-unlocked-section`; it stays hidden until one of the themes inside it
 * is unlocked or is the one already selected.
 */
export default class extends Controller<HTMLElement> {
    connect(): void {
        window.addEventListener(THEME_EVENT, this.onThemeChange);
        this.revealUnlocked();
        this.mark(window.gewisTheme?.preferred() ?? null);
    }

    disconnect(): void {
        window.removeEventListener(THEME_EVENT, this.onThemeChange);
    }

    select(event: Event): void {
        const theme = (event.currentTarget as HTMLElement).getAttribute('data-bs-theme-value');
        if (null === theme) {
            return;
        }

        window.gewisTheme?.store(theme);
        window.gewisTheme?.apply(theme);
        this.mark(theme);
    }

    private readonly onThemeChange = (event: Event): void => {
        this.revealUnlocked();
        this.mark((event as CustomEvent<ThemeEventDetail>).detail.theme);
    };

    private revealUnlocked(): void {
        const preferred = window.gewisTheme?.preferred() ?? null;
        let revealSpecial = false;

        this.element.querySelectorAll<HTMLElement>('[data-theme-unlocked]').forEach((button: HTMLElement): void => {
            const theme = button.getAttribute('data-theme-unlocked');
            const unlocked = null !== theme && (theme === preferred || (window.gewisTheme?.unlocked(theme) ?? false));

            button.toggleAttribute('hidden', !unlocked);
            if (unlocked) {
                revealSpecial = true;
            }
        });

        this.element.querySelectorAll<HTMLElement>('[data-theme-unlocked-section]').forEach((section: HTMLElement): void => {
            section.toggleAttribute('hidden', !revealSpecial);
        });
    }

    private mark(theme: string | null): void {
        this.element.querySelectorAll('[data-bs-theme-value]').forEach((button: Element): void => {
            const active = button.getAttribute('data-bs-theme-value') === theme;

            button.classList.toggle('active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }
}
