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
 * 💬 Go2My.Link — Words for g2my.link's own pages (Component B, #290)
 * ============================================================================
 *
 * The explanation pages (404.php, expired.php, validating.php, 403.php and
 * 500.php) get every visible word through __(), so they can be translated.
 *
 * Calling __() directly is not enough here. __() answers with the key name
 * itself when it finds no text, which happens when the database is down (the
 * very moment the "temporarily unavailable" page is needed) or when a seed
 * file has not been applied yet. g2ml_shortlinkText() then uses the English
 * written beside the call instead, so a visitor never sees a key name.
 *
 * @package    Go2My.Link
 * @subpackage ComponentB
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 (#290)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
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

/**
 * A translated text, or the given English when there is no translation.
 *
 * Asks the translation helper first. When it is missing, or answers with
 * nothing or with the key name itself, the English text is used instead, with
 * each {name} placeholder replaced by its value.
 *
 * @param  string               $key           Translation key.
 * @param  string               $english       English used when the key has no text.
 * @param  array<string,string> $replacements  {name} placeholder values.
 * @return string  Plain text. The caller escapes it for HTML.
 */
function g2ml_shortlinkText(string $key, string $english, array $replacements = []): string
{
    // The translation helper may not be loaded (for example when the database is down).
    if (function_exists('__'))
    {
        // Ask the helper for the translated text.
        $translated = __($key, $replacements);

        // A real translation came back (not empty and not the key name), so use it.
        if ($translated !== '' && $translated !== $key)
        {
            return $translated;
        }
    }

    // No translation: fill each {name} placeholder in the English text.
    foreach ($replacements as $name => $value)
    {
        $english = str_replace('{' . $name . '}', (string) $value, $english);
    }

    // The English text, with its placeholders filled.
    return $english;
}

/**
 * The language of the page, for <html lang="...">.
 *
 * @return string  The current locale, or 'en-GB' when the locale helper is not loaded.
 */
function g2ml_shortlinkLocale(): string
{
    // The locale helper is loaded, so ask it.
    if (function_exists('getLocale'))
    {
        return getLocale();
    }

    // The helper is missing: fall back to British English.
    return 'en-GB';
}

/**
 * The reading direction of the page, for <html dir="...">.
 *
 * @return string  'ltr' or 'rtl' from the helper, or 'ltr' when it is not loaded.
 */
function g2ml_shortlinkDirection(): string
{
    // The direction helper is loaded, so ask it.
    if (function_exists('getTextDirection'))
    {
        return getTextDirection();
    }

    // The helper is missing: left to right.
    return 'ltr';
}
