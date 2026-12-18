/*
 * Wrapped in a function so this file can run more than once in the same document. Turbo Drive re-executes the body
 * scripts of every page it renders, and the top-level `let` declarations this started with threw a redeclaration
 * error on the second run, which stopped the file before it bound anything.
 *
 * Running again is also what makes it correct: the queries below resolve against the body that was just rendered.
 */
(() => {
    // Important elements
    let privacy_widget = document.querySelector('.privacy-widget');
    let privacy_widget_button = document.querySelector('.privacy-widget > .widget-button');
    let privacy_widget_dismiss = document.querySelector('.privacy-widget > .widget-popout > .widget-dismiss > button');
    let privacy_widget_checkbox = document.querySelector('.privacy-widget > .widget-popout input[name=opt-out]');

    // Statuses
    let status_disabled = document.getElementById('opt-out-status-true');
    let status_disabled_dnt = document.getElementById('opt-out-status-disabled');
    let status_enabled = document.getElementById('opt-out-status-false');
    let status_unavailable = document.getElementById('opt-out-status-unavailable');

    // A layout that does not include the widget leaves every lookup above null, and each handler assumes otherwise.
    if (
        null === privacy_widget
        || null === privacy_widget_button
        || null === privacy_widget_dismiss
        || null === privacy_widget_checkbox
    ) {
        return;
    }

    const showStatus = (status) => {
        for (const element of [status_enabled, status_disabled, status_disabled_dnt, status_unavailable]) {
            element.hidden = element !== status;
        }
    };

    // The last state Matomo confirmed. render() is the only writer of the widget's DOM: the checkbox and every
    // status label derive from this one object, so the widget never shows a state Matomo has not confirmed.
    let lastState = { tracked: false, dnt: false, available: false };

    const render = (state) => {
        lastState = state;
        privacy_widget_checkbox.checked = state.tracked;
        privacy_widget_checkbox.disabled = state.dnt || !state.available;

        if (!state.available) {
            showStatus(status_unavailable);
        } else if (state.tracked) {
            showStatus(status_enabled);
        } else if (state.dnt) {
            showStatus(status_disabled_dnt);
        } else {
            showStatus(status_disabled);
        }
    };

    // JSONP handler.
    const trackingRequest = (action) => {
        // action is expected to be one of; `isTracked`, `doIgnore`, or `doTrack`.
        let url = matomoDomain + '/index.php?module=API&format=json&method=AnalyticsOptOut.';
        let prefix = '__jsonp_tracking';
        let target = document.head || document.getElementsByTagName('head')[0];
        let timeout = 1000;
        let timer;
        let script;
        let promise;

        // Create a somewhat unique identifier for the script tag (to prevent caching and potential collisions).
        let id = prefix + Date.now();

        // Function to clean up data after the Promise is resolved or rejected.
        let clean = () => {
            if (script && script.parentNode) {
                script.parentNode.removeChild(script);
            }

            // If callback is present remove it.
            if (window[id]) {
                delete window[id];
            }

            if (timer) {
                clearTimeout(timer);
            }
        };

        promise = new Promise((resolve, reject) => {
            // Make sure the request can time out.
            timer = setTimeout(() => {
                clean();
                reject(new Error('Request timed out.'));
            }, timeout);

            // Set callback.
            window[id] = (data) => {
                clean();
                resolve(data);
            };

            url += action + '&callback=' + id;

            script = document.createElement('script');
            script.src = url;
            script.onerror = () => {
                clean();
                reject(new Error('Unknown error occurred during request.'));
            };

            target.parentNode.insertBefore(script, target);
        });

        return promise;
    }

    const setTrackingState = (state) => {
        return trackingRequest(state ? 'doTrack' : 'doIgnore');
    };

    // The only request that decides what the widget shows. doTrack and doIgnore return only whether the write
    // succeeded, so the state after a toggle is read back here rather than assumed.
    const sync = () => trackingRequest('isTracked').then((data) => {
        render({ tracked: data.isTracked, dnt: data.isDoNotTrackPresent, available: true });
    }).catch((error) => {
        console.log(error);
        render({ ...lastState, available: false });
    });

    // Register all events.
    privacy_widget_button.addEventListener('click', () => {
        if (privacy_widget.classList.contains('closed')) {
            sync();

            privacy_widget.classList.replace('closed', 'open');
        }
    }, false);

    // One toggle request at a time, so responses cannot arrive out of order.
    let pending = false;

    privacy_widget_checkbox.addEventListener('change', (event) => {
        // The browser has already flipped the checkbox; roll it back to the last confirmed state, which stays on
        // screen until Matomo confirms the new one.
        const desired = event.currentTarget.checked;
        event.currentTarget.checked = lastState.tracked;

        if (pending) {
            return;
        }

        pending = true;
        setTrackingState(desired).then((data) => {
            if ("success" !== data.result) {
                return Promise.reject(new Error('Could not change the matomo_ignore cookie.'));
            }

            return sync();
        }).catch((error) => {
            console.log(error);
            render({ ...lastState, available: false });
        }).finally(() => {
            pending = false;
        });
    })

    privacy_widget_dismiss.addEventListener('click', () => {
        document.cookie = "privacyWidgetDismissed=1; Domain=" + window.location.hostname
            + "; Path=/; Max-Age=31536000; SameSite=Lax; Secure";
        privacy_widget.classList.replace('open', 'closed');
    }, false);

    // A restore from the browser cache does not re-run this file, and the DNT setting or the opt-out cookie can
    // change while the tab is away; a widget that is open on restore resyncs.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && privacy_widget.classList.contains('open')) {
            sync();
        }
    }, false);

    // Check if user has dismissed the privacy widget. If not, show it.
    if (!document.cookie.split('; ').find(row => row.startsWith('privacyWidgetDismissed'))) {
        sync();

        privacy_widget.classList.replace('closed', 'open');
    }
})()
