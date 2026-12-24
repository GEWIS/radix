/*!
 * Color mode toggler for Bootstrap's docs (https://getbootstrap.com/)
 * Copyright 2011-2023 The Bootstrap Authors
 * Licensed under the Creative Commons Attribution 3.0 Unported License.
 */

/*
 * Inlined in the head so the theme is on the document before the first paint. Only what has to happen that early is
 * here; the switcher buttons are bound by the `theme-switcher` Stimulus controller, which goes through the
 * `window.gewisTheme` API below so the storage key, the `auto` rule and the unlock state are written down once.
 *
 * A signed-in member's theme and unlocked special themes come from the server-rendered meta tags, and local storage
 * never grants a special theme the account has not unlocked. Choosing or unlocking a theme on a signed-in page updates
 * those meta tags and posts the choice to the member's settings instead of writing local storage. Turbo replaces the
 * head meta tags on navigation, so the `turbo:render` listener re-reads them instead of keeping the previous page's
 * account state in charge. The server also marks the seasonal period, so the winter replacement and the snow use the
 * same rule. During the winter period the normal day and night choices resolve to their winter variants for everyone;
 * special themes stay as selected.
 */
(() => {
    'use strict'

    const THEME_EVENT = 'gewis:themechange'
    const THEME_URL_META = 'gewis-theme-url'
    const PREFERENCE_META = 'gewis-theme-preference'
    const UNLOCKED_META = 'gewis-theme-unlocked'
    const WINTER_DAY_THEME = 'gewis-winter-day'
    const WINTER_NIGHT_THEME = 'gewis-winter-night'
    const SPECIAL_THEMES = new Set([
        'gewis-retro',
        'gewis-cyberpunk',
        'gewis-terminal',
        'gewis-latex',
        'gewis-sudosos',
        'gewis-hubble',
    ])

    const metaContent = name => document.querySelector(`meta[name="${name}"]`)?.content ?? ''
    const setMetaContent = (name, content) => {
        let meta = document.querySelector(`meta[name="${name}"]`)
        if (null === meta) {
            meta = document.createElement('meta')
            meta.setAttribute('name', name)
            document.head.append(meta)
        }
        meta.setAttribute('content', content)
    }
    // The server only renders the theme url meta tag for a signed-in member, so its presence marks account mode.
    const hasAccount = () => null !== document.querySelector(`meta[name="${THEME_URL_META}"]`)
    const accountUnlockedThemes = () => metaContent(UNLOCKED_META).split(',').filter(Boolean)
    const isSpecialTheme = theme => SPECIAL_THEMES.has(theme)
    const themeUnlockedKey = theme => `theme-unlocked-${theme}`
    const isThemeUnlocked = theme => hasAccount()
        ? accountUnlockedThemes().includes(theme)
        : localStorage.getItem(themeUnlockedKey(theme)) === '1'
    const unlockTheme = theme => {
        if (!isSpecialTheme(theme)) {
            return
        }

        if (hasAccount()) {
            const unlocked = accountUnlockedThemes()
            if (!unlocked.includes(theme)) {
                setMetaContent(UNLOCKED_META, [...unlocked, theme].join(','))
            }

            return
        }

        localStorage.setItem(themeUnlockedKey(theme), '1')
    }

    const prefersDarkScheme = () => window.matchMedia('(prefers-color-scheme: dark)').matches
    const isWinterSeason = () => '1' === document.documentElement.dataset.winterSeason

    const systemTheme = () => {
        const dark = prefersDarkScheme()
        if (isWinterSeason()) {
            return dark ? WINTER_NIGHT_THEME : WINTER_DAY_THEME
        }

        return dark ? 'gewis-night' : 'gewis-day'
    }

    const getPreferredTheme = () => {
        if (hasAccount()) {
            const accountTheme = metaContent(PREFERENCE_META)
            if ('' !== accountTheme) {
                return accountTheme
            }
        }

        const storedTheme = localStorage.getItem('theme')
        if (null === storedTheme || 'auto' === storedTheme) {
            return storedTheme ?? 'auto'
        }
        // A local preference left by a signed-out unlock must not grant a special theme the account has not unlocked.
        if (isSpecialTheme(storedTheme) && !isThemeUnlocked(storedTheme)) {
            return 'auto'
        }

        return storedTheme
    }

    const setStoredTheme = theme => {
        if (hasAccount()) {
            if (isSpecialTheme(theme)) {
                unlockTheme(theme)
            }
            setMetaContent(PREFERENCE_META, theme)
        } else {
            localStorage.setItem('theme', theme)
        }

        persistTheme(theme)
    }

    const resolveTheme = theme => {
        if (isWinterSeason()) {
            if (theme === 'auto') {
                return systemTheme()
            }
            if (theme === 'gewis-day') {
                return WINTER_DAY_THEME
            }
            if (theme === 'gewis-night') {
                return WINTER_NIGHT_THEME
            }
        }

        return theme === 'auto' ? systemTheme() : theme
    }

    const setTheme = theme => {
        const resolvedTheme = resolveTheme(theme)
        document.documentElement.setAttribute('data-bs-theme', resolvedTheme)
        // The menu buttons and follow-up behaviour update from this event, including a theme applied by the Konami
        // code or by a change in the system colour scheme.
        window.dispatchEvent(new CustomEvent(THEME_EVENT, { detail: { theme, resolvedTheme } }))
    }

    const persistTheme = theme => {
        const url = document.querySelector(`meta[name="${THEME_URL_META}"]`)?.content
        const csrf = document.querySelector('meta[name="gewis-theme-csrf"]')?.content
        if (!url || !csrf) {
            return
        }

        // A failed save leaves the theme active on this page; the server copy catches up when the member chooses again.
        fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: new URLSearchParams({ _csrf_token: csrf, theme }),
            keepalive: true,
        }).catch(() => {})
    }

    setTheme(getPreferredTheme())

    document.addEventListener('turbo:render', () => {
        setTheme(getPreferredTheme())
    })

    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
        if ('auto' === getPreferredTheme()) {
            setTheme('auto')
        }
    })

    window.gewisTheme = {
        preferred: getPreferredTheme,
        apply: setTheme,
        store: setStoredTheme,
        unlocked: isThemeUnlocked,
        unlock: unlockTheme,
    }
})()
