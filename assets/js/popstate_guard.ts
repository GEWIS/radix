type PopStateGuard = (event: PopStateEvent) => boolean;

const guards = new Set<PopStateGuard>();

// Captured before stimulus_bootstrap.js starts Turbo, because Turbo's History.start() replaces window.history.state
// on load and would overwrite any { pid } state before Stimulus controllers connect.
let initialPid: number | null = null !== window.history.state && 'number' === typeof window.history.state.pid
    ? window.history.state.pid
    : null;

// Registered before stimulus_bootstrap.js starts Turbo, so same-page guards run before Turbo's window popstate
// listener (listeners on window execute in registration order).
window.addEventListener('popstate', (event: PopStateEvent): void => {
    for (const guard of guards) {
        if (guard(event)) {
            event.stopImmediatePropagation();

            return;
        }
    }
});

/**
 * Returns the photo id from the initial history entry once, if the page was reloaded with a viewer-pushed entry.
 */
export function consumeInitialPid(): number | null {
    const pid = initialPid;
    initialPid = null;

    return pid;
}

/**
 * Registers a popstate guard that runs before Turbo's history listener. Returning true stops Turbo from treating
 * the popstate as a page restore visit.
 */
export function registerPopStateGuard(guard: PopStateGuard): () => void {
    guards.add(guard);

    return (): void => {
        guards.delete(guard);
    };
}
