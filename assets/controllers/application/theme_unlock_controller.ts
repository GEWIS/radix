import { Controller } from '@hotwired/stimulus';

const KONAMI_SEQUENCE = [
    'ArrowUp',
    'ArrowUp',
    'ArrowDown',
    'ArrowDown',
    'ArrowLeft',
    'ArrowRight',
    'ArrowLeft',
    'ArrowRight',
    'b',
    'a',
];
const CYBERPUNK_SEQUENCE = ['1', '3', '3', '7'];
const LATEX_SEQUENCE = ['3', '1', '4', '1', '5', '9'];
const SUDOSOS_SEQUENCE = ['s', 'u', 'd', 'o'];
const HUBBLE_SEQUENCE = ['q', 'u', 'a', 'c', 'k'];
const RETRO_CLICK_COUNT = 5;
const RETRO_CLICK_WINDOW_MS = 4000;

const TERMINAL_THEME = 'gewis-terminal';
const RETRO_THEME = 'gewis-retro';
const CYBERPUNK_THEME = 'gewis-cyberpunk';
const LATEX_THEME = 'gewis-latex';
const SUDOSOS_THEME = 'gewis-sudosos';
const HUBBLE_THEME = 'gewis-hubble';

const KEY_TRIGGERS = [
    { theme: TERMINAL_THEME, sequence: KONAMI_SEQUENCE },
    { theme: CYBERPUNK_THEME, sequence: CYBERPUNK_SEQUENCE },
    { theme: LATEX_THEME, sequence: LATEX_SEQUENCE },
    { theme: SUDOSOS_THEME, sequence: SUDOSOS_SEQUENCE },
    { theme: HUBBLE_THEME, sequence: HUBBLE_SEQUENCE },
] as const;

/**
 * The hidden special themes and their separate desktop triggers:
 * - Terminal: Konami code.
 * - Cyberpunk: type 1337 outside a form field.
 * - LaTeX: type 314159 outside a form field.
 * - SudoSOS: type sudo outside a form field.
 * - Hubble: type quack outside a form field.
 * - Retro PC: click the large footer GEWIS logo five times within four seconds.
 *
 * Keyboard triggers listen on the window, ignore typing fields and modifier combinations, and unlock only their own
 * theme. The footer logo is hidden on small screens, so the click trigger is naturally desktop-only.
 */
export default class extends Controller<HTMLElement> {
    static values = {
        terminalMessage: String,
        retroMessage: String,
        cyberpunkMessage: String,
        latexMessage: String,
        sudososMessage: String,
        hubbleMessage: String,
    };

    declare readonly terminalMessageValue: string;
    declare readonly retroMessageValue: string;
    declare readonly cyberpunkMessageValue: string;
    declare readonly latexMessageValue: string;
    declare readonly sudososMessageValue: string;
    declare readonly hubbleMessageValue: string;

    private readonly keyPositions = KEY_TRIGGERS.map(() => 0);
    private retroClicks: number[] = [];

    connect(): void {
        window.addEventListener('keydown', this.onKeyDown);
    }

    disconnect(): void {
        window.removeEventListener('keydown', this.onKeyDown);
    }

    retroClick(): void {
        const now = Date.now();
        this.retroClicks = this.retroClicks.filter((clickedAt) => now - clickedAt <= RETRO_CLICK_WINDOW_MS);
        this.retroClicks.push(now);

        if (this.retroClicks.length >= RETRO_CLICK_COUNT) {
            this.retroClicks = [];
            this.unlockTheme(RETRO_THEME, this.retroMessageValue);
        }
    }

    private readonly onKeyDown = (event: KeyboardEvent): void => {
        if (event.repeat || event.ctrlKey || event.metaKey || event.altKey || this.isTyping(event.target)) {
            return;
        }

        const key = 1 === event.key.length ? event.key.toLowerCase() : event.key;

        KEY_TRIGGERS.forEach((trigger, index): void => {
            this.keyPositions[index] = this.advance(trigger.sequence, this.keyPositions[index], key);

            if (trigger.sequence.length === this.keyPositions[index]) {
                this.keyPositions[index] = 0;
                this.unlockTheme(trigger.theme, this.messageFor(trigger.theme));
            }
        });
    };

    private advance(sequence: readonly string[], position: number, key: string): number {
        if (sequence[position] === key) {
            return position + 1;
        }

        // A wrong key that is also the start of the sequence begins a fresh attempt.
        return sequence[0] === key ? 1 : 0;
    }

    private isTyping(target: EventTarget | null): boolean {
        if (!(target instanceof HTMLElement)) {
            return false;
        }

        return target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName);
    }

    private messageFor(theme: string): string {
        switch (theme) {
            case TERMINAL_THEME:
                return this.terminalMessageValue;
            case RETRO_THEME:
                return this.retroMessageValue;
            case CYBERPUNK_THEME:
                return this.cyberpunkMessageValue;
            case LATEX_THEME:
                return this.latexMessageValue;
            case SUDOSOS_THEME:
                return this.sudososMessageValue;
            case HUBBLE_THEME:
                return this.hubbleMessageValue;
            default:
                return '';
        }
    }

    private unlockTheme(theme: string, message: string): void {
        window.gewisTheme?.unlock(theme);
        window.gewisTheme?.store(theme);
        window.gewisTheme?.apply(theme);
        this.announce(message);
    }

    private announce(message: string): void {
        if ('' === message || undefined === window.bootstrap) {
            return;
        }

        const container = document.getElementById('flash-toast-container');
        if (null === container) {
            return;
        }

        const toast = document.createElement('div');
        toast.className = 'toast fade';
        toast.setAttribute('role', 'status');
        toast.setAttribute('aria-live', 'polite');
        toast.setAttribute('aria-atomic', 'true');

        const body = document.createElement('div');
        body.className = 'toast-body';
        body.textContent = message;
        toast.append(body);

        container.append(toast);
        toast.addEventListener('hidden.bs.toast', (): void => toast.remove());
        window.bootstrap.Toast.getOrCreateInstance(toast).show();
    }
}
