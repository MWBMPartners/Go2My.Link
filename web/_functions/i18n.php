<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🌍 Go2My.Link — Internationalisation (i18n) Functions
 * ============================================================================
 *
 * Translation system using dot-notation keys stored in tblTranslations.
 * Provides __() for simple translations and _n() for pluralisation.
 *
 * Translations are cached per-locale in memory after first load.
 * Falls back to the default locale (en-GB) if a translation is missing.
 *
 * Dependencies: db_query.php (dbSelect()), settings.php (getSetting())
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.3.0
 * @since      Phase 2
 *
 * 📖 References:
 *     - tblTranslations schema: web/_sql/schema/035_translations.sql
 *     - tblLanguages schema: web/_sql/schema/035_translations.sql
 *     - BCP 47 locale codes: https://www.rfc-editor.org/info/bcp47
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_copy.php'; // A test copy's own values (#158).

// ============================================================================
// 💾 Translation Cache & State
// ============================================================================

// Current active locale code (BCP 47, e.g., 'en-GB', 'es', 'ar')
$GLOBALS['_g2ml_locale'] = 'en-GB';

// Default/fallback locale
$GLOBALS['_g2ml_default_locale'] = 'en-GB';

// Text direction for current locale ('ltr' or 'rtl')
$GLOBALS['_g2ml_text_direction'] = 'ltr';

// Translation cache: ['en-GB' => ['key' => 'value', ...], ...]
$GLOBALS['_g2ml_translations'] = [];

// Loaded locale flags: ['en-GB' => true, ...]
$GLOBALS['_g2ml_translations_loaded'] = [];

// Language metadata cache: ['en-GB' => ['name' => ..., 'direction' => ...], ...]
$GLOBALS['_g2ml_languages'] = [];

// ============================================================================
// 🌐 Locale Detection & Management
// ============================================================================

/**
 * Detect and set the user's preferred locale.
 *
 * Priority order:
 *   1. URL query parameter (?lang=es)
 *   2. Session value
 *   3. Cookie value
 *   4. Accept-Language header
 *   5. Default locale from settings
 *
 * @return string  The resolved locale code
 *
 * 📖 Reference: https://www.php.net/manual/en/function.locale-accept-from-http.php
 */
function detectLocale(): string
{
    // Load available languages if not cached
    if (empty($GLOBALS['_g2ml_languages']))
    {
        _g2ml_loadLanguages();
    }

    // No locale chosen yet; each source below is tried in order until one gives a locale that is available.
    $locale = null;

    // 1. Check URL parameter
    // Supports both full locale codes (?lang=en-GB) and base language codes (?lang=en)
    if (isset($_GET['lang']) && is_string($_GET['lang']))
    {
        $requested = g2ml_sanitiseInput($_GET['lang']);
        $resolved  = _g2ml_resolveLocale($requested);

        // Use the requested language only when it matches an active locale.
        if ($resolved !== null)
        {
            $locale = $resolved;
        }
    }

    // 2. Check session
    if ($locale === null && isset($_SESSION['locale']) && is_string($_SESSION['locale']))
    {
        $resolved = _g2ml_resolveLocale($_SESSION['locale']);

        // Use the session's locale only when it matches an active locale.
        if ($resolved !== null)
        {
            $locale = $resolved;
        }
    }

    // Whether this visitor lets the site remember preferences (#345).
    $mayRemember = (function_exists('g2ml_isCookieAllowed') && g2ml_isCookieAllowed('functional'));

    // 3. Check cookie (only a remembered choice the visitor allows)
    if ($locale === null && $mayRemember && isset($_COOKIE['g2ml_locale']) && is_string($_COOKIE['g2ml_locale']))
    {
        $resolved = _g2ml_resolveLocale($_COOKIE['g2ml_locale']);

        // Use the cookie's locale only when it matches an active locale.
        if ($resolved !== null)
        {
            $locale = $resolved;
        }
    }

    // 4. Check Accept-Language header
    // 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Accept-Language
    if ($locale === null && !empty($_SERVER['HTTP_ACCEPT_LANGUAGE']))
    {
        $locale = _g2ml_parseAcceptLanguage($_SERVER['HTTP_ACCEPT_LANGUAGE']);
    }

    // 5. Fall back to default
    if ($locale === null)
    {
        if (function_exists('getSetting')) {
            $locale = getSetting('site.default_locale', 'en-GB');
        } else {
            $locale = 'en-GB';
        }
    }

    // Make this locale the current one (it also stores it in the session and cookie when allowed).
    g2ml_setLocale($locale);

    return $locale;
}

/**
 * Set the active locale.
 *
 * Updates the global locale, session, and cookie. Also sets the text direction.
 *
 * @param  string $locale  BCP 47 locale code (e.g., 'en-GB', 'es', 'ar')
 * @return void
 */
function g2ml_setLocale(string $locale): void
{
    if (empty($GLOBALS['_g2ml_languages']))
    {
        _g2ml_loadLanguages();
    }

    // Resolve the locale using language-family fallback
    // e.g., 'en' → 'en-GB', 'pt' → 'pt-BR', 'en-US' (inactive) → 'en-GB'
    $resolved = _g2ml_resolveLocale($locale);
    if (isset($resolved)) // The locale matched an active language.
    {
        $locale = $resolved; // Use the match.
    }
    else // No match.
    {
        $locale = $GLOBALS['_g2ml_default_locale']; // Use the site's default locale.
    }

    // Remember the resolved locale for the rest of this request.
    $GLOBALS['_g2ml_locale'] = $locale;

    // Set text direction from language metadata
    if (isset($GLOBALS['_g2ml_languages'][$locale]))
    {
        $GLOBALS['_g2ml_text_direction'] = $GLOBALS['_g2ml_languages'][$locale]['direction'];
    }

    // A session is started only for a language the visitor chose themselves
    // that nothing else would remember (#369).
    if (session_status() !== PHP_SESSION_ACTIVE && g2ml_localeChoiceNeedsSession($locale) && function_exists('g2ml_sessionStartNow'))
    {
        g2ml_sessionStartNow(); // Started now, if it was put off.
    }

    // Persist to session
    if (session_status() === PHP_SESSION_ACTIVE)
    {
        $_SESSION['locale'] = $locale;
    }

    // Persist to a cookie, when the visitor allows it
    g2ml_sendLocaleCookie($locale);
}

/**
 * The language the visitor's own browser would give, with no choice made on the
 * site: the browser's language setting, or the site's default.
 *
 * @return string  A locale code.
 */
function g2ml_localeBrowserDefault(): string
{
    // The browser's own language setting, when it sent one.
    if (!empty($_SERVER['HTTP_ACCEPT_LANGUAGE']) && is_string($_SERVER['HTTP_ACCEPT_LANGUAGE']))
    {
        $fromBrowser = _g2ml_parseAcceptLanguage($_SERVER['HTTP_ACCEPT_LANGUAGE']);

        // It named a language the site has.
        if ($fromBrowser !== null)
        {
            return $fromBrowser; // That one.
        }
    }

    // The site's default.
    if (function_exists('getSetting'))
    {
        return (string) getSetting('site.default_locale', 'en-GB');
    }

    return 'en-GB';
}

/**
 * Whether a chosen language is worth a session (#369). True only when ALL of
 * these hold: the address carried a language choice (?lang=) that gave this
 * locale, the language cookie is not allowed (so nothing else would remember
 * the choice), and the choice differs from what the browser's own setting
 * would give anyway. Otherwise the next page already gets the same language
 * without one.
 *
 * @param  string $locale  The locale now chosen.
 * @return bool
 */
function g2ml_localeChoiceNeedsSession(string $locale): bool
{
    // No choice in the address.
    if (!isset($_GET['lang']) || !is_string($_GET['lang']))
    {
        return false;
    }

    // The choice must be what was settled on.
    $resolved = _g2ml_resolveLocale(g2ml_sanitiseInput($_GET['lang']));

    // Nothing matched, or it is not the language chosen.
    if ($resolved === null || $resolved !== $locale)
    {
        return false;
    }

    // An allowed language cookie remembers it already.
    if (function_exists('g2ml_isCookieAllowed') && g2ml_isCookieAllowed('functional'))
    {
        return false;
    }

    // The same as the browser's own setting: nothing is lost.
    return $locale !== g2ml_localeBrowserDefault();
}

/**
 * Remember the language in the g2ml_locale cookie for 30 days. This is an
 * optional cookie: nothing is sent unless the visitor has allowed it (#345,
 * D-061). The session still keeps the language for the current visit.
 *
 * @param  string $locale  A locale code that has already been checked.
 * @return void
 */
function g2ml_sendLocaleCookie(string $locale): void
{
    // Without the permission check nothing optional is set.
    if (!function_exists('g2ml_isCookieAllowed') || !g2ml_isCookieAllowed('functional'))
    {
        return; // Send nothing.
    }

    // 📖 Reference: https://www.php.net/manual/en/function.setcookie.php
    if (!headers_sent())
    {
        setcookie('g2ml_locale', $locale, [
            'expires'  => time() + (86400 * 30), // 30 days from now.
            'path'     => '/',                   // Every page of the site.
            'secure'   => true,                  // HTTPS only.
            'httponly' => false,                 // Readable by JS for language switcher.
            'samesite' => 'Lax',                 // Not sent with other sites' background requests.
        ]);
    }
}

/**
 * Get the current active locale code.
 *
 * @return string  BCP 47 locale code
 */
function getLocale(): string
{
    return $GLOBALS['_g2ml_locale'];
}

/**
 * Get the current text direction.
 *
 * @return string  'ltr' or 'rtl'
 */
function getTextDirection(): string
{
    return $GLOBALS['_g2ml_text_direction'];
}

/**
 * Get all active languages (for language switcher UI).
 *
 * @return array  Array of language metadata indexed by locale code
 */
function getActiveLanguages(): array
{
    if (empty($GLOBALS['_g2ml_languages']))
    {
        _g2ml_loadLanguages();
    }

    return $GLOBALS['_g2ml_languages'];
}

// ============================================================================
// 📖 Translation Functions
// ============================================================================

/**
 * Translate a key to the current locale.
 *
 * Supports {placeholder} syntax: __('greeting', ['name' => 'Jane']) will
 * replace {name} with "Jane" in the translated string.
 *
 * Falls back to the default locale if the key is not found in the current
 * locale. Returns the key itself if no translation exists in any locale.
 *
 * @param  string $key          Dot-notation translation key (e.g., 'nav.login', 'error.404.message')
 * @param  array  $replacements Key-value pairs for {placeholder} replacement
 * @param  string|null $locale  Override locale (null = use current)
 * @return string               Translated string (or the key if not found)
 *
 * Usage example:
 *   echo __('nav.login');               // "Log In"
 *   echo __('welcome', ['name' => $user]); // "Welcome, Jane!"
 */
function __(string $key, array $replacements = [], ?string $locale = null): string
{
    if (!isset($locale)) // The caller gave no locale.
    {
        $locale = $GLOBALS['_g2ml_locale']; // Use the current locale.
    }

    // Ensure translations are loaded for this locale
    _g2ml_loadTranslations($locale);

    // Look up the key in the current locale
    if (isset($GLOBALS['_g2ml_translations'][$locale][$key])) // This locale has the key.
    {
        $value = $GLOBALS['_g2ml_translations'][$locale][$key]; // Use its text.
    }
    else // Not found in this locale.
    {
        $value = null; // Try the fallbacks below.
    }

    // Fall back to a sibling locale in the same language family
    // e.g., if 'en-US' has no translation for this key, try 'en-GB'
    // This ensures regional variants share translations within a language family
    // before falling all the way back to the site default locale
    if ($value === null)
    {
        $baseLanguage = strtolower(explode('-', $locale)[0]);

        if (isset($GLOBALS['_g2ml_languages'])) // The language list has been loaded.
        {
            $knownLanguages = $GLOBALS['_g2ml_languages']; // Use it.
        }
        else // Not loaded.
        {
            $knownLanguages = []; // No siblings to try.
        }

        foreach (array_keys($knownLanguages) as $sibling)
        {
            // Skip the locale we already checked
            if ($sibling === $locale)
            {
                continue;
            }

            // The base language of the sibling locale, for example 'en' from 'en-US'.
            $siblingBase = strtolower(explode('-', $sibling)[0]);

            if ($siblingBase === $baseLanguage)
            {
                _g2ml_loadTranslations($sibling);
                if (isset($GLOBALS['_g2ml_translations'][$sibling][$key])) // The sibling locale has the key.
                {
                    $value = $GLOBALS['_g2ml_translations'][$sibling][$key]; // Use its text.
                }
                else // Not found there either.
                {
                    $value = null; // Keep looking.
                }

                // Stop at the first sibling locale that has the text.
                if ($value !== null)
                {
                    break;
                }
            }
        }
    }

    // Fall back to default locale if still not found
    if ($value === null && $locale !== $GLOBALS['_g2ml_default_locale'])
    {
        _g2ml_loadTranslations($GLOBALS['_g2ml_default_locale']);
        if (isset($GLOBALS['_g2ml_translations'][$GLOBALS['_g2ml_default_locale']][$key])) // The default locale has the key.
        {
            $value = $GLOBALS['_g2ml_translations'][$GLOBALS['_g2ml_default_locale']][$key]; // Use its text.
        }
        else // Not found in the default locale.
        {
            $value = null; // No text yet; the key itself is returned below.
        }
    }

    // Return the key itself as a last resort (makes missing translations visible)
    if ($value === null)
    {
        $value = $key;
    }

    // Apply placeholder replacements
    if (!empty($replacements))
    {
        foreach ($replacements as $placeholder => $replacement)
        {
            $value = str_replace('{' . $placeholder . '}', (string) $replacement, $value);
        }
    }

    return $value;
}

/**
 * Translate with pluralisation support.
 *
 * Expects translations stored with a pipe separator for singular|plural forms:
 *   "1 item|{count} items"
 *
 * @param  string $key          Translation key
 * @param  int    $count        The count to determine singular/plural
 * @param  array  $replacements Additional placeholder replacements
 * @param  string|null $locale  Override locale
 * @return string               Translated string with correct plural form
 *
 * Usage example:
 *   echo _n('link.count', 1);  // "1 link"
 *   echo _n('link.count', 5);  // "5 links"
 */
function _n(string $key, int $count, array $replacements = [], ?string $locale = null): string
{
    // Add count to replacements automatically
    $replacements['count'] = $count;

    // Translate the key first; the pipe-separated forms are picked afterwards.
    $translated = __($key, $replacements, $locale);

    // Check for pipe-separated singular|plural forms
    if (strpos($translated, '|') !== false)
    {
        $forms = explode('|', $translated);

        // explode() always returns a non-empty list, so offset 0 is
        // guaranteed to exist here — no separate isset() check is needed.
        if ($count === 1)
        {
            $translated = trim($forms[0]);
        }
        elseif (isset($forms[1]))
        {
            $translated = trim($forms[1]);
        }

        // Re-apply replacements after selecting the form
        foreach ($replacements as $placeholder => $replacement)
        {
            $translated = str_replace('{' . $placeholder . '}', (string) $replacement, $translated);
        }
    }

    return $translated;
}

/**
 * Translate and HTML-encode the result (safe for output).
 *
 * @param  string $key          Translation key
 * @param  array  $replacements Placeholder replacements
 * @return string               HTML-safe translated string
 */
function _e(string $key, array $replacements = []): string
{
    return htmlspecialchars(__($key, $replacements), ENT_QUOTES, 'UTF-8');
}

// ============================================================================
// 🔧 Internal Helpers
// ============================================================================

/**
 * Load all translations for a locale into the cache.
 *
 * @param  string $locale  The locale code to load
 * @return void
 */
function _g2ml_loadTranslations(string $locale): void
{
    if (isset($GLOBALS['_g2ml_translations_loaded'][$locale]))
    {
        return; // Already loaded
    }

    // Read this locale's translations from the database.
    $rows = dbSelect(
        "SELECT translationKey, translationValue
         FROM tblTranslations
         WHERE localeCode = ?",
        's',
        [$locale]
    );

    // The query failed: treat the locale as loaded with no translations, so it is not asked for again.
    if ($rows === false)
    {
        $GLOBALS['_g2ml_translations'][$locale] = [];
        $GLOBALS['_g2ml_translations_loaded'][$locale] = true;
        return;
    }

    // Build a key-to-text list from the rows.
    $translations = [];

    // Copy each row into the list.
    foreach ($rows as $row)
    {
        $translations[$row['translationKey']] = $row['translationValue'];
    }

    $translations = g2ml_testCopyOverlayWording($locale, $translations); // A test copy's own words (#158).

    // Keep the list for this request and mark the locale as loaded.
    $GLOBALS['_g2ml_translations'][$locale] = $translations;
    $GLOBALS['_g2ml_translations_loaded'][$locale] = true;
}

/**
 * Load active languages from tblLanguages into cache.
 *
 * @return void
 */
function _g2ml_loadLanguages(): void
{
    $rows = dbSelect(
        "SELECT localeCode, languageName, nativeName, direction, isDefault
         FROM tblLanguages
         WHERE isActive = 1
         ORDER BY sortOrder ASC",
        '',
        []
    );

    if ($rows === false)
    {
        // Minimal fallback if DB is unavailable
        $GLOBALS['_g2ml_languages'] = [
            'en-GB' => [
                'name'       => 'English (UK)',
                'nativeName' => 'English',
                'direction'  => 'ltr',
                'isDefault'  => true,
            ],
        ];
        return;
    }

    // Build the list of active languages.
    $languages = [];

    // Copy each active language into the list, remembering the default one.
    foreach ($rows as $row)
    {
        $languages[$row['localeCode']] = [
            'name'       => $row['languageName'],
            'nativeName' => $row['nativeName'],
            'direction'  => $row['direction'],
            'isDefault'  => (bool) $row['isDefault'],
        ];

        // The default language sets the site's default locale.
        if ((bool) $row['isDefault'])
        {
            $GLOBALS['_g2ml_default_locale'] = $row['localeCode'];
        }
    }

    // Keep the list for this request.
    $GLOBALS['_g2ml_languages'] = $languages;
}

/**
 * Check if a locale code is valid (exists and is active).
 *
 * @param  string $locale  The locale code to check
 * @return bool            True if the locale exists and is active
 */
function _g2ml_isValidLocale(string $locale): bool
{
    return isset($GLOBALS['_g2ml_languages'][$locale]);
}

/**
 * Resolve a requested locale to the best available active locale.
 *
 * Uses a three-step resolution strategy:
 *   1. Exact match — 'en-GB' matches 'en-GB' directly
 *   2. Base language → regional — 'en' resolves to the first active 'en-*' variant (e.g., 'en-GB')
 *   3. Regional → sibling — 'en-US' (inactive) resolves to the first active 'en-*' variant (e.g., 'en-GB')
 *
 * This allows users to request a base language code (e.g., ?lang=en, ?lang=pt)
 * and receive the best available regional variant, and ensures that inactive
 * regional variants gracefully fall back within their language family before
 * falling back to the site default.
 *
 * @param  string $requested  The requested locale code (e.g., 'en', 'en-US', 'pt', 'zh-CN')
 * @return string|null        The best matching active locale code, or null if no match
 *
 * 📖 Reference: https://www.rfc-editor.org/info/bcp47
 */
function _g2ml_resolveLocale(string $requested): ?string
{
    // 1. Exact match — requested locale is active
    if (_g2ml_isValidLocale($requested))
    {
        return $requested;
    }

    // Extract the base language subtag (e.g., 'en' from 'en-GB', 'zh' from 'zh-CN')
    // 📖 Reference: https://www.php.net/manual/en/function.explode.php
    $baseLanguage = strtolower(explode('-', $requested)[0]);

    // 2 & 3. Find the first active locale in the same language family
    // Prefers the default locale if it shares the same base language, otherwise
    // takes the first match by sort order (as loaded from tblLanguages.sortOrder)
    $familyMatch = null;

    // Look through the active locales for one in the same language family.
    foreach (array_keys($GLOBALS['_g2ml_languages']) as $available)
    {
        $availableBase = strtolower(explode('-', $available)[0]);

        if ($availableBase === $baseLanguage)
        {
            // If this family member is the site default, prefer it immediately
            if ($available === $GLOBALS['_g2ml_default_locale'])
            {
                return $available;
            }

            // Otherwise, keep the first family match (by sort order)
            if ($familyMatch === null)
            {
                $familyMatch = $available;
            }
        }
    }

    return $familyMatch;
}

/**
 * Parse the Accept-Language header and find the best matching active locale.
 *
 * Uses _g2ml_resolveLocale() for each candidate to support base language
 * and language-family fallback resolution.
 *
 * @param  string $header  The Accept-Language header value
 * @return string|null     Best matching locale code, or null if no match
 *
 * 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Accept-Language
 */
function _g2ml_parseAcceptLanguage(string $header): ?string
{
    // Parse into locale => quality pairs
    // 📖 Reference: https://www.php.net/manual/en/function.preg-match-all.php
    $locales = [];

    // Pick every language tag, with its optional quality value, out of the header.
    if (preg_match_all('/([a-zA-Z]{1,8}(?:-[a-zA-Z]{1,8})*)(?:\s*;\s*q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?/', $header, $matches))
    {
        for ($i = 0; $i < count($matches[1]); $i++)
        {
            $locale  = $matches[1][$i];
            if (isset($matches[2][$i]) && $matches[2][$i] !== '') {
                $quality = (float) $matches[2][$i];
            } else {
                $quality = 1.0;
            }
            $locales[$locale] = $quality;
        }
    }

    // Sort by quality (highest first)
    arsort($locales);

    // Find the first matching active locale using the resolution strategy
    foreach ($locales as $requested => $quality)
    {
        $resolved = _g2ml_resolveLocale($requested);

        // Return the first requested language that matches an active locale.
        if ($resolved !== null)
        {
            return $resolved;
        }
    }

    return null;
}
