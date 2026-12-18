import { Controller } from '@hotwired/stimulus';

interface OptOutResponse {
    result?: string;
    isTracked?: boolean;
    isDoNotTrackPresent?: boolean;
}

interface WidgetState {
    tracked: boolean;
    dnt: boolean;
    available: boolean;
}

/**
 * Shows whether analytics are enabled for this visitor, and lets them opt out or back in.
 *
 * The visible state derives from one object that render() writes, and the state itself comes only from Matomo's
 * isTracked request, before and after every toggle: doTrack and doIgnore return only whether the write succeeded,
 * while whether the visitor is tracked also depends on the Do Not Track signal. The browser flips the checkbox
 * before the change event reaches this controller; the flip is rolled back, so the widget never shows a state
 * Matomo has not confirmed. A request that fails marks the status unavailable and greys the checkbox out.
 *
 * The status labels carry no ids and are not toggled one by one: render() writes a data-status attribute on the
 * root and the stylesheet shows the matching label.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller<HTMLElement> {
    static values = { matomoDomain: String };
    static targets = ['checkbox'];

    declare readonly matomoDomainValue: string;
    declare readonly checkboxTarget: HTMLInputElement;

    private lastState: WidgetState = { tracked: false, dnt: false, available: false };
    private pending = false;

    private readonly _onPageShow = (event: PageTransitionEvent): void => {
        // A restore from the browser cache does not reconnect this controller, and the DNT setting or the opt-out
        // cookie can change while the tab is away; an open widget resyncs on restore.
        if (event.persisted && this.element.classList.contains('open')) {
            this.sync();
        }
    };

    connect(): void {
        window.addEventListener('pageshow', this._onPageShow);

        // The widget can be open already when Turbo restores a snapshot of it; a visitor who has not dismissed it
        // resyncs on every connect, not only when it opens.
        if (!this.dismissed()) {
            this.sync();
            this.element.classList.replace('closed', 'open');
        }
    }

    disconnect(): void {
        window.removeEventListener('pageshow', this._onPageShow);
    }

    open(): void {
        if (this.element.classList.contains('closed')) {
            this.sync();
            this.element.classList.replace('closed', 'open');
        }
    }

    toggle(): void {
        const desired = this.checkboxTarget.checked;
        // The browser has already flipped the checkbox; roll it back to the last confirmed state, which stays on
        // screen until Matomo confirms the new one.
        this.checkboxTarget.checked = this.lastState.tracked;

        // One toggle request at a time, so responses cannot arrive out of order.
        if (this.pending) {
            return;
        }

        this.pending = true;
        this.trackingRequest(desired ? 'doTrack' : 'doIgnore').then((data) => {
            if ('success' !== data.result) {
                throw new Error('Could not change the matomo_ignore cookie.');
            }

            return this.sync();
        }).catch((error) => {
            console.log(error);
            this.render({ ...this.lastState, available: false });
        }).finally(() => {
            this.pending = false;
        });
    }

    dismiss(): void {
        document.cookie = 'privacyWidgetDismissed=1; Domain=' + window.location.hostname
            + '; Path=/; Max-Age=31536000; SameSite=Lax; Secure';
        this.element.classList.replace('open', 'closed');
    }

    private sync(): Promise<void> {
        return this.trackingRequest('isTracked').then((data) => {
            this.render({
                tracked: Boolean(data.isTracked),
                dnt: Boolean(data.isDoNotTrackPresent),
                available: true,
            });
        }).catch((error) => {
            console.log(error);
            this.render({ ...this.lastState, available: false });
        });
    }

    private render(state: WidgetState): void {
        this.lastState = state;
        this.checkboxTarget.checked = state.tracked;
        this.checkboxTarget.disabled = state.dnt || !state.available;

        let status = 'disabled';
        if (!state.available) {
            status = 'unavailable';
        } else if (state.tracked) {
            status = 'enabled';
        } else if (state.dnt) {
            status = 'dnt';
        }
        this.element.dataset.status = status;
    }

    private dismissed(): boolean {
        return document.cookie.split('; ').some((row) => row.startsWith('privacyWidgetDismissed'));
    }

    // JSONP, because the Matomo API is reached without CORS: the response calls a callback defined here.
    private trackingRequest(action: 'isTracked' | 'doTrack' | 'doIgnore'): Promise<OptOutResponse> {
        const url = `${this.matomoDomainValue}/index.php?module=API&format=json&method=AnalyticsOptOut.${action}`;
        const id = `__jsonp_tracking${Date.now()}`;
        const callbacks = window as unknown as Record<string, (data: OptOutResponse) => void>;

        return new Promise((resolve, reject) => {
            let script: HTMLScriptElement | undefined;
            let timer: number | undefined;

            const clean = (): void => {
                script?.parentNode?.removeChild(script);
                delete callbacks[id];
                clearTimeout(timer);
            };

            timer = setTimeout(() => {
                clean();
                reject(new Error('Request timed out.'));
            }, 1000);

            callbacks[id] = (data) => {
                clean();
                resolve(data);
            };

            script = document.createElement('script');
            script.src = `${url}&callback=${id}`;
            script.onerror = () => {
                clean();
                reject(new Error('Unknown error occurred during request.'));
            };

            document.head?.appendChild(script);
        });
    }
}
