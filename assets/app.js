import '@gewis/splash';
import './js/matomo.js';
// Must load before stimulus_bootstrap.js starts Turbo so the popstate guard runs before Turbo's listener.
import './js/popstate_guard.ts';
import './js/prefetch.ts';
import './stimulus_bootstrap.js';
