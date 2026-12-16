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
 * 🍪 Go2My.Link — What the sites keep in a visitor's browser (#349)
 * ============================================================================
 *
 * ONE list of every cookie and browser store this code sets. The Cookie Policy
 * and the Privacy Policy print their tables from it, and
 * tests/unit/browser_storage_test.php fails when code sets something the list
 * does not have, or the list names something no code sets.
 *
 * When you add, change or remove a cookie or browser store, change this list in
 * the same piece of work, add the words to a new seed file, and update
 * docs/privacy/data-inventory.md section 4. The wording needs legal review.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #349
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// The real paths are compared, not just the file names (#198).
$g2mlGuardScriptPath = ''; // The script being run, when the server says.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The server named it.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Its path.
}

if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // Opened directly.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing else.
}
unset($g2mlGuardScriptPath); // Tidy up.

// The files that own the cookie names.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php'; // The sign-in cookie's name.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'cookie_consent.php'; // The cookie-answer cookie's name.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'display.php'; // The display cookie's name.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'adult_content.php'; // The age-check cookie's name.

/**
 * Every cookie and browser store the code sets.
 *
 * Each entry has:
 *   'name'     the name the browser shows, on the copy asked about;
 *   'kind'     'cookie' or 'cache' (a service worker's stored files);
 *   'category' 'essential', 'functional' or 'offline';
 *   'public'   false for entries the public policies leave out (see 'note');
 *   'set_by'   the code that sends it: "file under web/|call" => how often.
 *              The test compares this with the code. Cache entries use
 *              'file' (the service worker) instead;
 *   'purpose', 'duration', 'scope', 'condition'
 *              [translation key, English], shown on the public pages.
 *
 * @param  string $environment       From g2ml_getEnvironment().
 * @param  int    $consentDays       How long a cookie answer is remembered.
 * @param  int    $signInDays        How long a "Keep me signed in" sign-in
 *                                   lasts after its last use (#368).
 * @param  int    $signInAdminHours  The same for global administrators.
 * @return array<string, array<string, mixed>>
 */
function g2ml_browserStorageList(string $environment, int $consentDays, int $signInDays = 30, int $signInAdminHours = 24): array
{
    // Two cookies share one rule about which addresses receive them.
    $sharedScope = [
        'legal.storage_scope_shared', // The key.
        'On go2my.link and admin.go2my.link, one cookie is sent to go2my.link and all its subdomains. On g2my.link, lnks.page, custom domains and test sites it belongs to that address only.',
    ];

    // Cookies that never reach another address.
    $hostScope = [
        'legal.storage_scope_host', // The key.
        'The address that set it only.',
    ];

    // The two preference cookies share one rule about when they may be set.
    $optionalWords = 'Only while optional cookies are allowed: after you accept them, or, where we have switched the cookie banner off, unless you refused them. Never when your browser sends Do Not Track or Global Privacy Control while we are set to honour those signals (our normal setting).';

    return [
        // The session cookie: web/_includes/page_init.php (Step 7) and the late start in session.php (#369).
        'session' => [
            'name'     => g2ml_sessionCookieName($environment), // Test copies add their own name.
            'kind'     => 'cookie', // A cookie.
            'category' => 'essential', // Needed for features to work (needs legal review).
            'public'   => true, // Listed on the public pages.
            'set_by'   => [
                '_includes/page_init.php|session_start' => 1, // A page or request that needs a session (#369).
                '_functions/session.php|session_start' => 1, // The late start, when the first thing needs it (#369).
                '_functions/auth.php|session_start' => 1, // After signing out, to hold the display choice.
                '_functions/session.php|setcookie(session_name())' => 1, // Deletes it at sign-out.
                '_includes/api_docs_display.php|session_start' => 1, // The two API documentation pages read it; sends no cookie.
            ],
            'purpose'  => [
                'legal.storage_session_purpose_v2', // The key (the older one is left unused, #369).
                'Holds a random number that links your browser to information kept on our server: your sign-in, security tokens for forms, your language, and a display choice (one made while optional cookies are not allowed, your account\'s saved choice while you are signed in, or the one carried on after you sign out).',
            ],
            'duration' => [
                'legal.storage_session_duration', // The key.
                'Until you close your browser. Signing out deletes it, and a new one is set straight away.',
            ],
            'scope'    => $sharedScope, // Shared on the live main site.
            'condition' => [
                'legal.storage_session_condition_v2', // The key (the older one is left unused, #369).
                'On go2my.link: only when a page has a form, when you sign in, or when you choose a language or a display setting while optional cookies are not allowed. On our other sites (g2my.link and lnks.page) and on the dashboard: whenever they handle a page or request, including opening a short link or a LinksPage. The cookie choice does not switch it off.',
            ],
        ],
        // The "Keep me signed in" cookie: g2ml_signInCookieSend() (#368, D-100).
        'signin' => [
            'name'     => g2ml_signInCookieName($environment), // Test copies add their own name.
            'kind'     => 'cookie', // A cookie.
            'category' => 'essential', // Asked for by the person, to stay signed in (needs legal review).
            'public'   => true, // Listed on the public pages.
            'set_by'   => ['_functions/session.php|setcookie($cookieName)' => 1], // Sets, renews and deletes it.
            'purpose'  => [
                'legal.storage_signin_purpose', // The key.
                'Keeps you signed in on this browser after you close it, when you tick "Keep me signed in". It holds a random code that matches a record of your sign-in on our server, not your name, email address or password.',
            ],
            'duration' => [
                'legal.storage_signin_duration', // The key.
                'Until you sign out, or until you have not used the site for {days} days ({hours} hours for global administrators). Using the site renews it, at most once a day. Signing out deletes it.',
                ['days' => $signInDays, 'hours' => $signInAdminHours], // The administrator's figures.
            ],
            'scope'    => $sharedScope, // Shared on the live main site, like the session cookie.
            'condition' => [
                'legal.storage_signin_condition', // The key.
                'Only when you tick "Keep me signed in" as you sign in. Never set otherwise. The cookie choice does not switch it off.',
            ],
        ],
        // The cookie answer: g2ml_applyConsentChoice().
        'consent' => [
            'name'     => g2ml_consentCookieName($environment), // Test copies add their own name.
            'kind'     => 'cookie', // A cookie.
            'category' => 'essential', // Needed to remember the answer (needs legal review).
            'public'   => true, // Listed on the public pages.
            'set_by'   => ['_functions/cookie_consent.php|setcookie($name)' => 1], // When a choice is made.
            'purpose'  => [
                'legal.storage_consent_purpose', // The key.
                'Remembers your yes or no for functional, analytics and marketing cookies, and the policy version you answered.',
            ],
            'duration' => [
                'legal.storage_consent_duration', // The key.
                '{days} days from when you choose. You are asked again sooner if we change the policy version.',
                ['days' => $consentDays], // The administrator's figure.
            ],
            'scope'    => $sharedScope, // Shared on the live main site.
            'condition' => [
                'legal.storage_consent_condition', // The key.
                'When you answer the cookie banner or save your cookie preferences.',
            ],
        ],
        // The age check: g2ml_ageGateSetConfirmedCookie().
        'agegate' => [
            'name'     => G2ML_AGEGATE_COOKIE_NAME, // The same on every copy.
            'kind'     => 'cookie', // A cookie.
            'category' => 'essential', // Needed to show the page asked for (needs legal review).
            'public'   => true, // Listed on the public pages.
            'set_by'   => ['_functions/adult_content.php|setcookie(G2ML_AGEGATE_COOKIE_NAME)' => 1], // After confirming.
            'purpose'  => [
                'legal.storage_agegate_purpose', // The key.
                'Remembers that you confirmed your age, so age-restricted LinksPages at that address open without asking again. It holds a signed expiry time, not your date of birth.',
            ],
            'duration' => [
                'legal.storage_agegate_duration', // The key.
                '24 hours.',
            ],
            'scope'    => $hostScope, // lnks.page or the owner's own domain.
            'condition' => [
                'legal.storage_agegate_condition', // The key.
                'Only when you confirm your age on a LinksPage that asks. The cookie choice does not switch it off.',
            ],
        ],
        // The display choice: g2ml_displaySendCookie().
        'display' => [
            'name'     => g2ml_displayCookieName($environment), // Test copies add their own name.
            'kind'     => 'cookie', // A cookie.
            'category' => 'functional', // Optional.
            'public'   => true, // Listed on the public pages.
            'set_by'   => ['_functions/display.php|setcookie($name)' => 1], // Sets and deletes it.
            'purpose'  => [
                'legal.storage_display_purpose', // The key.
                'Remembers your display choice: colour scheme, contrast, colours and movement. If optional cookies are not allowed, the choice is held on our server and used until you close your browser. If you save a choice while signed in, it is also stored on your account, whatever your cookie choice.',
            ],
            'duration' => [
                'legal.storage_display_duration', // The key.
                '365 days from when it was last set. Deleted if you refuse optional cookies.',
            ],
            'scope'    => $sharedScope, // g2my.link and lnks.page keep no choice.
            'condition' => [
                'legal.storage_display_condition', // The key.
                $optionalWords . ' Set when you save a display choice, accept optional cookies after choosing, or sign out. g2my.link and lnks.page do not set it.',
            ],
        ],
        // The language: g2ml_sendLocaleCookie().
        'locale' => [
            'name'     => 'g2ml_locale', // The same on every copy.
            'kind'     => 'cookie', // A cookie.
            'category' => 'functional', // Optional.
            'public'   => true, // Listed on the public pages.
            'set_by'   => [
                '_functions/i18n.php|setcookie(\'g2ml_locale\')' => 1, // Sets it.
                '_functions/cookie_consent.php|setcookie($name)' => 1, // Deletes it when refused.
            ],
            'purpose'  => [
                'legal.storage_locale_purpose', // The key.
                'Remembers your language.',
            ],
            'duration' => [
                'legal.storage_locale_duration', // The key.
                '30 days from your latest visit to a page. Deleted if you refuse optional cookies.',
            ],
            'scope'    => $hostScope, // No shared domain.
            'condition' => [
                'legal.storage_locale_condition', // The key.
                $optionalWords,
            ],
        ],
        // Not public: only people allowed into a test copy ever receive it, and
        // the live site never sets it (#357, D-091).
        'test_pass' => [
            'name'     => 'G2ML_TEST_PASS_ALPHA', // Also _BETA and _RC: one per test copy.
            'kind'     => 'cookie', // A cookie.
            'category' => 'essential', // Needed to use a test copy.
            'public'   => false, // Test copies only.
            'set_by'   => ['_functions/test_gate.php|setcookie($name)' => 2], // Gives and removes it.
            'note'     => 'Test copies only; never set on the live site.', // Why it is left out.
        ],

        // The main site's stored files: web/Go2My.Link/public_html/sw.js.
        'cache_main' => [
            'name'     => 'go2mylink-v5', // CACHE_NAME in the service worker.
            'kind'     => 'cache', // Stored files.
            'category' => 'offline', // Not covered by the cookie choice.
            'public'   => true, // Listed on the public pages.
            'file'     => 'Go2My.Link/public_html/sw.js', // The service worker.
            'purpose'  => [
                'legal.storage_cache_purpose', // The key.
                'Copies of a few of our own files (an offline page, a style sheet, a script, icons and the app description file), so an offline page can be shown. Pages you visit are not stored.',
            ],
            'duration' => [
                'legal.storage_cache_duration', // The key.
                'Until a newer version replaces it or you clear the site\'s data in your browser.',
            ],
            'scope'    => $hostScope, // Browser storage is per address.
            'condition' => [
                'legal.storage_cache_main_condition', // The key.
                'When you open a page on the main website in a browser that supports service workers. The cookie choice does not switch it off.',
            ],
        ],
        // The dashboard's stored files: web/Go2My.Link/_admin/public_html/sw.js.
        'cache_admin' => [
            'name'     => 'go2mylink-admin-v5', // CACHE_NAME in the service worker.
            'kind'     => 'cache', // Stored files.
            'category' => 'offline', // Not covered by the cookie choice.
            'public'   => true, // Listed on the public pages.
            'file'     => 'Go2My.Link/_admin/public_html/sw.js', // The service worker.
            'purpose'  => [
                'legal.storage_cache_purpose', // The key.
                'Copies of a few of our own files (an offline page, a style sheet, a script, icons and the app description file), so an offline page can be shown. Pages you visit are not stored.',
            ],
            'duration' => [
                'legal.storage_cache_duration', // The key.
                'Until a newer version replaces it or you clear the site\'s data in your browser.',
            ],
            'scope'    => $hostScope, // Browser storage is per address.
            'condition' => [
                'legal.storage_cache_admin_condition', // The key.
                'When you open a page on the dashboard in a browser that supports service workers. The cookie choice does not switch it off.',
            ],
        ],
        // Not public: no page registers this service worker, so no browser is
        // asked to store it by the current code.
        'cache_linkspage' => [
            'name'     => 'lnkspage-v3', // CACHE_NAME in the service worker.
            'kind'     => 'cache', // Stored files.
            'category' => 'offline', // Not covered by the cookie choice.
            'public'   => false, // Nothing registers it.
            'file'     => 'Lnks.page/public_html/sw.js', // The service worker.
            'note'     => 'No page registers this service worker.', // Why it is left out.
        ],
        // Not public: only the person installing, upgrading or repairing the site
        // receives it, on admin.go2my.link/setup/ (#383).
        'setup_wizard' => [
            'name'     => 'g2ml_setup', // The setup wizard's own session (G2ML_WIZARD_COOKIE).
            'kind'     => 'cookie', // A cookie.
            'category' => 'essential', // Needed to use the wizard.
            'public'   => false, // Never sent to visitors; only to the wizard's own folder.
            'set_by'   => ['_functions/setup/wizard_access.php|session_start' => 1], // g2ml_wizardSessionStart().
            'note'     => 'Setup wizard only.', // Why it is left out.
        ],
        // Not public: only the person bringing the old data across receives it,
        // on admin.go2my.link/setup/ (#383, #389).
        'setup_old_source' => [
            'name'     => 'g2ml_old_source_key', // G2ML_OLD_SOURCE_COOKIE_NAME.
            'kind'     => 'cookie', // A cookie.
            'category' => 'essential', // Needed to use the old-data stage.
            'public'   => false, // Never sent to visitors; only to the wizard's own folder.
            'set_by'   => ['_functions/setup/old_stage.php|setcookie(G2ML_OLD_SOURCE_COOKIE_NAME)' => 2], // Sets and removes it.
            'note'     => 'Setup wizard only.', // Why it is left out.
        ],
    ];
}

/**
 * The list for the running copy and its settings.
 *
 * @return array<string, array<string, mixed>>
 */
function g2ml_currentBrowserStorageList(): array
{
    // Without environment detection use the live names.
    $environment = 'production';

    // Ask which copy is running when that can be known.
    if (function_exists('g2ml_getEnvironment'))
    {
        $environment = g2ml_getEnvironment(); // The running copy.
    }

    // One year unless the setting says otherwise.
    $consentDays = 365;

    // Read the administrator's figure when there are settings.
    if (function_exists('getSetting'))
    {
        $consentDays = (int) getSetting('compliance.consent_expiry_days', 365); // The same setting the cookie uses.
    }

    // The sign-in lengths, from the settings when they are loaded (#368).
    $signInDays       = 30; // The starting value.
    $signInAdminHours = 24; // The starting value.

    // Read and checked the same way the sign-in itself reads them.
    if (function_exists('getSetting') && function_exists('g2ml_signInDaysFrom'))
    {
        $signInDays       = g2ml_signInDaysFrom(getSetting('security.signin_lifetime_days', 30)); // Everyone else.
        $signInAdminHours = g2ml_signInAdminHoursFrom(getSetting('security.signin_lifetime_admin_hours', 24)); // Global administrators.
    }

    // Build the list.
    return g2ml_browserStorageList($environment, $consentDays, $signInDays, $signInAdminHours);
}

/**
 * One translated, escaped piece of an entry.
 *
 * @param  array<int, mixed> $words  [key, English, optional replacements].
 * @return string                    Safe to print in a page.
 */
function g2ml_browserStorageWords(array $words): string
{
    // Most sentences have nothing to fill in.
    $replacements = [];

    // Some carry a number.
    if (isset($words[2]))
    {
        $replacements = $words[2]; // What to fill in.
    }

    // Translate, then escape.
    return g2ml_sanitiseOutput(g2ml_words($words[0], $words[1], $replacements));
}

/**
 * Print a table of the public entries in the given categories.
 *
 * @param  array<int, string> $categories  'essential', 'functional', 'offline'.
 * @return void
 */
function g2ml_browserStorageTable(array $categories): void
{
    // The column headings: [key, English].
    $headings = [
        ['legal.cookies_col_name', 'Name'], // What the browser shows.
        ['legal.cookies_col_purpose', 'Purpose'], // Why.
        ['legal.cookies_col_duration', 'Duration'], // How long.
        ['legal.storage_col_scope', 'Where it applies'], // Which addresses.
        ['legal.storage_col_condition', 'When it is set'], // Under what conditions.
    ];

    // The word for each category: [key, English].
    $categoryWords = [
        'essential'  => ['legal.privacy_s11_essential', 'Essential'], // Needed.
        'functional' => ['legal.privacy_s11_functional', 'Functional'], // Optional.
        'offline'    => ['legal.storage_type_offline', 'Stored files (service worker cache)'], // Not a cookie.
    ];

    // Open the table.
    echo '<div class="table-responsive"><table class="table table-bordered table-striped table-sm">';
    echo '<thead class="table-dark"><tr>'; // The heading row.

    // One heading cell each.
    foreach ($headings as $heading)
    {
        echo '<th scope="col">' . g2ml_browserStorageWords($heading) . '</th>'; // The heading.
    }

    echo '</tr></thead><tbody>'; // The rows follow.

    // One row for each entry asked for.
    foreach (g2ml_currentBrowserStorageList() as $entry)
    {
        // Leave out private entries and other categories.
        if ($entry['public'] !== true || !in_array($entry['category'], $categories, true))
        {
            continue; // Next entry.
        }

        echo '<tr><td><code>' . g2ml_sanitiseOutput($entry['name']) . '</code>'; // The name.
        echo '<br><small>' . g2ml_browserStorageWords($categoryWords[$entry['category']]) . '</small></td>'; // The category.

        // The four sentences, in the order of the headings.
        foreach (['purpose', 'duration', 'scope', 'condition'] as $part)
        {
            echo '<td>' . g2ml_browserStorageWords($entry[$part]) . '</td>'; // One cell.
        }

        echo '</tr>'; // End of the row.
    }

    echo '</tbody></table></div>'; // Close the table.
}
