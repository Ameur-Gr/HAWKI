<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ env('APP_NAME') }}</title>

    <link rel="icon" href="{{ asset('favicon.ico') }}">

    <x-css-layers />

    <link rel="stylesheet" href="{{ asset('css/style.css') }}">
    <link rel="stylesheet" href="{{ asset('css/login_style.css') }}">
    <link rel="stylesheet" href="{{ asset('css/settings_style.css') }}">
    <link rel="stylesheet" href="{{ asset('css/blablador_login.css') }}">

    <x-early-frontend-bridge />

    <script src="{{ asset('js/functions.js') }}"></script>
    <script src="{{ asset('js/settings_functions.js') }}"></script>
    <script src="{{ asset('js/announcements.js') }}"></script>

    @vite('resources/js/app.ts')

    {{-- Keep HAWKI's original settings component and initialization. --}}
    <x-settings-panel />

    <script>
        InitializePreDomSettings(false);
        UpdateSettingsLanguage();
    </script>
</head>

<body class="blablador-login-body">

<div id="blabladorLoginPage" class="blablador-login-page">

    <main class="blablador-main">
        <div class="blablador-login-content">

            <header class="blablador-intro">
                <img
                    src="{{ asset('img/blablador-icon.svg') }}"
                    alt="Blablador"
                    class="blablador-logo"
                >

                <h1 id="blablador-welcome-heading">
                    {{ __('Welcome to Blablador') }}
                </h1>
            </header>

            @php
                $oidcLoginAvailable = strtoupper(
                    (string) config('authentication.method', env('AUTHENTICATION_METHOD', 'LDAP'))
                ) === 'OIDC'
                    && filled(config('oidc.idp_url', env('OIDC_IDP')));

                $oidcProviderName = $oidcLoginAvailable
                    ? trim((string) config('oidc.provider_name'))
                    : '';
            @endphp

            <section
                class="loginPanel blablador-auth-panel"
                aria-label="{{ __('Sign in') }}"
                data-oidc-login-available="{{ $oidcLoginAvailable ? 'true' : 'false' }}"
                data-oidc-provider="{{ $oidcProviderName }}"
            >
                {!! $authForms !!}
            </section>

        </div>
    </main>

    <footer class="blablador-footer">

        <button
            class="blablador-settings-button"
            type="button"
            onclick="toggleSettingsPanel(true)"
            aria-label="{{ __('Settings') }}"
            title="{{ __('Settings') }}"
        >
            <x-icon name="settings-icon" aria-hidden="true" />
        </button>

        <a
            href="/dataprotection"
            target="_blank"
            rel="noopener noreferrer"
            class="btn-text"
        >
            {{ __('DataProtection') }}
        </a>

        <span class="blablador-footer-separator" aria-hidden="true">·</span>

        <a
            href="{{ env('IMPRINT_LOCATION') }}"
            target="_blank"
            rel="noopener noreferrer"
            class="btn-text"
        >
            {{ __('Impressum') }}
        </a>

    </footer>

</div>

@include('partials.overlay')

<script>
    /*
     * Update the existing authentication button using the configured OIDC
     * provider. This does not replace or intercept HAWKI's login behavior.
     */
    (function setOidcSignInButtonLabel() {
        const panel = document.querySelector('.blablador-auth-panel');

        if (!panel || panel.dataset.oidcLoginAvailable !== 'true') {
            return;
        }

        const provider = (panel.dataset.oidcProvider || '').trim();

        if (!provider) {
            return;
        }

        const candidates = Array.from(
            panel.querySelectorAll(
                'button, input[type="submit"], input[type="button"], a.btn, [role="button"], .btn'
            )
        );

        const authLabelPattern =
            /sign\s*in|log\s*in|login|oidc|open\s*id|authenticate/i;

        const action = candidates.find((element) => {
            const currentLabel = element instanceof HTMLInputElement
                ? element.value
                : (element.innerText || element.textContent || '');

            return authLabelPattern.test(currentLabel);
        }) || candidates.find((element) => {
            return element.matches(
                'button[type="submit"], input[type="submit"], a.btn, [role="button"]'
            );
        }) || candidates[0];

        if (!action) {
            console.warn(
                'OIDC is configured, but no authentication button was found to relabel.'
            );
            return;
        }

        const label = `Sign in with ${provider}`;

        if (action instanceof HTMLInputElement) {
            action.value = label;
            action.setAttribute('aria-label', label);
            return;
        }

        // Change the label while preserving any icon inside the button.
        const walker = document.createTreeWalker(
            action,
            NodeFilter.SHOW_TEXT
        );

        const textNodes = [];
        let node;

        while ((node = walker.nextNode())) {
            if (node.textContent.trim()) {
                textNodes.push(node);
            }
        }

        const labelNode = textNodes.find((textNode) => {
            return authLabelPattern.test(textNode.textContent);
        });

        if (labelNode) {
            labelNode.textContent = label;
        } else {
            action.textContent = label;
        }

        action.setAttribute('aria-label', label);
    })();

    /*
     * Synchronize Blablador's page colors with HAWKI's theme.
     * The native settings panel remains responsible for changing
     * the selected language and theme.
     */
    (function () {
        const page = document.getElementById('blabladorLoginPage');

        if (!page) {
            return;
        }

        let selectedInSettings = null;
        let lastAppliedTheme = null;
        let refreshTimer = null;

        function normalizeTheme(value) {
            if (value == null) {
                return null;
            }

            const valueString = String(value).trim().toLowerCase();

            if (
                /^(dark|dark-mode|darkmode|theme-dark|night|dunkel)$/.test(valueString)
            ) {
                return 'dark';
            }

            if (
                /^(light|light-mode|lightmode|theme-light|hell)$/.test(valueString)
            ) {
                return 'light';
            }

            return null;
        }

        function themeFromElement(element) {
            if (!element) {
                return null;
            }

            const attributes = [
                'data-theme',
                'data-bs-theme',
                'data-color-scheme',
                'data-mode',
                'data-theme-mode',
                'data-appearance'
            ];

            for (const attribute of attributes) {
                const theme = normalizeTheme(element.getAttribute(attribute));

                if (theme) {
                    return theme;
                }
            }

            if (element.classList) {
                for (const className of element.classList) {
                    const theme = normalizeTheme(className);

                    if (theme) {
                        return theme;
                    }
                }
            }

            return null;
        }

        function themeFromDocument() {
            return (
                themeFromElement(document.documentElement) ||
                themeFromElement(document.body)
            );
        }

        function inspectObject(value, depth = 0) {
            if (depth > 5 || value == null) {
                return null;
            }

            if (typeof value !== 'object') {
                return null;
            }

            for (const [key, entry] of Object.entries(value)) {
                if (
                    /^(theme|appearance|color.?scheme|dark.?mode|darkmode)$/i.test(key)
                ) {
                    const normalized = normalizeTheme(entry);

                    if (normalized) {
                        return normalized;
                    }

                    if (typeof entry === 'boolean' && /dark/i.test(key)) {
                        return entry ? 'dark' : 'light';
                    }
                }

                if (entry && typeof entry === 'object') {
                    const nested = inspectObject(entry, depth + 1);

                    if (nested) {
                        return nested;
                    }
                }
            }

            return null;
        }

        function themeFromStorage() {
            try {
                for (let index = 0; index < localStorage.length; index++) {
                    const key = localStorage.key(index);

                    if (!key) {
                        continue;
                    }

                    const value = localStorage.getItem(key);

                    if (
                        /^(theme|appearance|color.?scheme|dark.?mode)$/i.test(key)
                    ) {
                        const directTheme = normalizeTheme(value);

                        if (directTheme) {
                            return directTheme;
                        }
                    }

                    if (value) {
                        try {
                            const parsed = JSON.parse(value);
                            const nestedTheme = inspectObject(parsed);

                            if (nestedTheme) {
                                return nestedTheme;
                            }
                        } catch (error) {
                            // Ignore non-JSON values.
                        }
                    }
                }
            } catch (error) {
                // Storage may be unavailable in restricted browser contexts.
            }

            return null;
        }

        function themeFromComputedStyles() {
            const rootStyle = getComputedStyle(document.documentElement);
            const bodyStyle = getComputedStyle(document.body);

            for (const value of [
                rootStyle.colorScheme,
                bodyStyle.colorScheme
            ]) {
                if (value && value.includes('dark')) {
                    return 'dark';
                }

                if (value && value.includes('light')) {
                    return 'light';
                }
            }

            return null;
        }

        function applyTheme(theme) {
            if (theme !== 'dark' && theme !== 'light') {
                return;
            }

            if (theme === lastAppliedTheme) {
                return;
            }

            lastAppliedTheme = theme;
            page.dataset.blabladorTheme = theme;
        }

        function syncTheme() {
            const theme =
                selectedInSettings ||
                themeFromDocument() ||
                themeFromStorage() ||
                themeFromComputedStyles() ||
                (
                    window.matchMedia &&
                    window.matchMedia('(prefers-color-scheme: dark)').matches
                        ? 'dark'
                        : 'light'
                );

            applyTheme(theme);
        }

        function scheduleThemeSync() {
            clearTimeout(refreshTimer);

            [0, 100, 300, 600].forEach(delay => {
                setTimeout(syncTheme, delay);
            });
        }

        /*
         * When the user selects Dark or Light inside the existing
         * settings panel, apply the same selection to Blablador's page.
         */
        function handleSettingsSelection(event) {
            const target = event.target;

            if (!(target instanceof Element)) {
                scheduleThemeSync();
                return;
            }

            const control = target.closest(
                'button, label, input, select, [role="radio"], [role="switch"], [role="option"]'
            );

            if (!control) {
                scheduleThemeSync();
                return;
            }

            const parentText = [];
            let parent = control;

            for (let i = 0; i < 5 && parent; i++, parent = parent.parentElement) {
                const identifier =
                    (parent.id || '') + ' ' +
                    (typeof parent.className === 'string' ? parent.className : '');

                if (/setting|appearance|theme/i.test(identifier)) {
                    parentText.push(identifier);
                    break;
                }
            }

            const label = [
                control.textContent,
                control.getAttribute('aria-label'),
                control.getAttribute('title'),
                control.value,
                control.getAttribute('data-theme'),
                control.getAttribute('data-value'),
                control.closest('label')?.textContent
            ].filter(Boolean).join(' ').toLowerCase();

            const isThemeSetting =
                parentText.length > 0 ||
                /theme|appearance|color scheme/i.test(label);

            if (isThemeSetting) {
                if (/\bdark\b|\bdunkel\b|\bnight\b/.test(label)) {
                    selectedInSettings = 'dark';
                    applyTheme('dark');
                } else if (/\blight\b|\bhell\b/.test(label)) {
                    selectedInSettings = 'light';
                    applyTheme('light');
                }
            }

            scheduleThemeSync();
        }

        syncTheme();

        const observer = new MutationObserver(scheduleThemeSync);

        observer.observe(document.documentElement, {
            attributes: true,
            attributeFilter: [
                'class',
                'style',
                'data-theme',
                'data-bs-theme',
                'data-color-scheme',
                'data-mode',
                'data-theme-mode',
                'data-appearance'
            ]
        });

        observer.observe(document.body, {
            attributes: true,
            attributeFilter: [
                'class',
                'style',
                'data-theme',
                'data-bs-theme',
                'data-color-scheme',
                'data-mode',
                'data-theme-mode',
                'data-appearance'
            ],
            subtree: true
        });

        document.addEventListener('click', handleSettingsSelection, true);
        document.addEventListener('change', handleSettingsSelection, true);
        window.addEventListener('storage', scheduleThemeSync);

        if (window.matchMedia) {
            window.matchMedia('(prefers-color-scheme: dark)')
                .addEventListener?.('change', scheduleThemeSync);
        }
    })();

    window.waitUntilReady(() => {
        setTimeout(() => {
            if (@json($activeOverlay)) {
                setOverlay(false, true);
            }
        }, 100);
    });

    function onLoginKeydown(event) {
        if (event.key !== 'Enter') {
            return;
        }

        const username = document.getElementById('account');

        if (!username || !username.value) {
            return;
        }

        const password = document.getElementById('password');

        if (!password) {
            return;
        }

        if (document.activeElement !== password) {
            password.focus();
            return;
        }

        if (username.value && password.value) {
            submitLogin();
        }
    }

    async function submitLogin() {
        try {
            const formData = new FormData();

            const account = document.getElementById('account');
            const password = document.getElementById('password');
            const loginForm = document.getElementById('hawkiLoginForm');

            if (!account || !password || !loginForm) {
                console.error('The expected HAWKI login fields were not found.');
                return;
            }

            formData.append('account', account.value);
            formData.append('password', password.value);

            const csrfInput = loginForm.querySelector('input[name="_token"]');

            if (!csrfInput) {
                console.error('The HAWKI CSRF token was not found.');
                return;
            }

            const response = await fetch('/req/login', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfInput.value,
                    'Accept': 'application/json'
                },
                body: formData
            });

            if (!response.ok) {
                throw new Error('Login request failed: ' + response.status);
            }

            const data = await response.json();

            if (data.success) {
                await setOverlay(true, true);
                window.location.href = data.redirectUri;
            } else {
                const message = document.getElementById('login-message');

                if (message) {
                    message.textContent = 'Login Failed!';
                }
            }
        } catch (error) {
            console.error(error);
        }
    }

    /**
     * @deprecated Use submitLogin() instead.
     */
    async function LoginLDAP() {
        await submitLogin();
    }
</script>

</body>
</html>