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
 * 💥 Go2My.Link — What a visitor gets when a request cannot be finished (#292)
 * ============================================================================
 *
 * Two answers, for every site:
 *   - 500: something broke while handling the request;
 *   - 503: the database cannot be reached, so try again shortly.
 *
 * A web page, for the API a JSON (or XML) body, or for the timed-jobs address
 * a short line of plain text. None of them contains error details; those are only for a signed-in global administrator (#319),
 * and error_handler.php prints them itself.
 *
 * Also holds the "output guard": page_init.php starts one buffer around the
 * whole request, so that a half-built page can be thrown away and replaced.
 *
 * The page is one self-contained document: no shared header or footer, no
 * script and no files from other sites, so that it still works when the thing
 * that broke is one of those, and under each site's content security policy.
 *
 * This file must not need the database, and must never throw.
 *
 * Dependencies: none required. Uses __(), getLocale() and the API response
 * builders when they are loaded.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch Hardening (#292)
 *
 * 📖 References:
 *     - Output buffering: https://www.php.net/manual/en/book.outcontrol.php
 *     - Retry-After:      https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Retry-After
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
$g2mlGuardScriptPath = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

/** Seconds a visitor or program is asked to wait after a 503. */
const G2ML_UNAVAILABLE_RETRY_SECONDS = 120;

// ============================================================================
// 🧺 The output guard
// ============================================================================

/**
 * Start holding back everything the request prints.
 *
 * @return void
 */
function g2ml_startOutputGuard(): void
{
    if (isset($GLOBALS['_g2ml_output_guard_level']))
    {
        return;
    }

    $level = ob_get_level();

    if (ob_start())
    {
        $GLOBALS['_g2ml_output_guard_level'] = $level;
    }
}

/**
 * Send what has been held back and stop holding it. Call this just before
 * streaming a file, so the whole file is not kept in memory first.
 *
 * @return void
 */
function g2ml_stopOutputGuard(): void
{
    if (!isset($GLOBALS['_g2ml_output_guard_level']))
    {
        return;
    }

    while (ob_get_level() > $GLOBALS['_g2ml_output_guard_level'])
    {
        if (!@ob_end_flush())
        {
            break;
        }
    }

    unset($GLOBALS['_g2ml_output_guard_level']);
}

/**
 * Throw away everything printed but not yet sent. Does nothing when there is
 * no guard (command-line scripts, or after a file has started streaming).
 *
 * @return void
 */
function g2ml_discardOutput(): void
{
    if (!isset($GLOBALS['_g2ml_output_guard_level']))
    {
        return;
    }

    // Every buffer goes, including one the server's own settings opened:
    // anything in it is part of the same unfinished answer.
    while (ob_get_level() > 0)
    {
        if (!@ob_end_clean())
        {
            break;
        }
    }
}

// ============================================================================
// 🌍 Words
// ============================================================================

/**
 * The translated text for $key, or $english when there is none. A key name is
 * never returned.
 *
 * With $useDatabase false, only translations already held in memory are used,
 * so nothing tries to connect to a database that is known to be unreachable.
 *
 * @param  string $key
 * @param  string $english
 * @param  bool   $useDatabase
 * @return string
 */
function g2ml_errorPageText(string $key, string $english, bool $useDatabase): string
{
    try
    {
        $translated = null;

        if ($useDatabase)
        {
            if (function_exists('__'))
            {
                $translated = __($key);
            }
        }
        else
        {
            $locale     = (string) ($GLOBALS['_g2ml_locale'] ?? 'en-GB');
            $translated = $GLOBALS['_g2ml_translations'][$locale][$key] ?? null;
        }

        if (is_string($translated) && $translated !== '' && $translated !== $key)
        {
            return $translated;
        }
    }
    catch (\Throwable $e)
    {
        // The English text below is used.
    }

    return $english;
}

// ============================================================================
// 📮 Choosing and sending the answer
// ============================================================================

/**
 * Which kind of answer this request expects.
 *
 * An entry point that does not answer with web pages says what it is by
 * defining G2ML_ERROR_FORMAT before it loads page_init.php: 'api-v1',
 * 'api-create', 'api-consent' or 'text'.
 *
 * @return string  'page', 'api-v1', 'api-flat' or 'text'
 */
function g2ml_failureResponseKind(): string
{
    $format = '';

    if (defined('G2ML_ERROR_FORMAT'))
    {
        $format = (string) constant('G2ML_ERROR_FORMAT');
    }

    if ($format === 'api-v1' || $format === 'text')
    {
        return $format;
    }

    if ($format === 'api-create')
    {
        // The home page form, sent without JavaScript, wants a page.
        $isAjax = (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest');
        $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');

        if (function_exists('g2ml_apiCreateWantsStructured') && !g2ml_apiCreateWantsStructured($isAjax, $_GET, $accept))
        {
            return 'page';
        }

        return 'api-flat';
    }

    if ($format === 'api-consent')
    {
        // The cookie banner's plain form wants a page.
        if (stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false)
        {
            return 'page';
        }

        return 'api-flat';
    }

    return 'page';
}

/**
 * Throw away the half-built answer and send a 500 or 503 in its place. Does
 * nothing if part of the answer has already been sent. The caller ends the
 * request.
 *
 * @param  int  $status       500 or 503.
 * @param  bool $useDatabase  False when the database is known to be unreachable.
 * @param  array|null $words  For maintenance mode (#383 W5): 'title', 'message' and 'retryAfter' in place of the usual 503's.
 * @return void
 */
function g2ml_sendFailureResponse(int $status, bool $useDatabase = true, ?array $words = null): void
{
    g2ml_discardOutput();

    if (headers_sent())
    {
        return;
    }

    if ($status !== 503)
    {
        $status = 500;
    }
    elseif ($words === null) // A 503 with no words of its own is a database fault.
    {
        $useDatabase = false;
    }

    http_response_code($status);

    // Headers the unfinished request may have set, which would make a browser
    // treat this answer as a redirect or save it as a download.
    header_remove('Location');
    header_remove('Content-Disposition');
    header_remove('Content-Length');

    header('Cache-Control: no-store, private');

    if ($status === 503)
    {
        $retryAfter = G2ML_UNAVAILABLE_RETRY_SECONDS; // The usual wait.

        if ($words !== null) // Maintenance says how long.
        {
            $retryAfter = (int) $words['retryAfter']; // Its wait.
        }

        header('Retry-After: ' . $retryAfter);
    }

    $kind = g2ml_failureResponseKind();

    if ($kind === 'page')
    {
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Robots-Tag: noindex, nofollow');
        echo g2ml_buildFailurePage($status, $useDatabase, $words);
        return;
    }

    if ($kind === 'text')
    {
        header('Content-Type: text/plain; charset=UTF-8');

        if ($status === 503)
        {
            echo 'Service Unavailable';
        }
        else
        {
            echo 'Internal Server Error';
        }

        return;
    }

    if ($kind === 'api-v1')
    {
        // These two /api/v1 messages are in English.
        if ($status === 503)
        {
            $message = 'The service is temporarily unavailable. Please try again shortly.';
        }
        else
        {
            $message = 'An unexpected error occurred.';
        }

        if ($words !== null) // Maintenance.
        {
            $message = 'The service is in maintenance, so changes are refused. Reading still works. Please try again later.';
        }

        // The stable name (#360). Written out: api_response.php may not be loaded.
        $errorCode = 'internal_error';

        if ($status === 503) // The service cannot answer just now.
        {
            $errorCode = 'service_unavailable'; // Its name.
        }

        if ($words !== null) // Maintenance.
        {
            $errorCode = 'maintenance'; // Its name.
        }

        $body = [
            'status' => 'error',
            'error'  => ['code' => $status, 'message' => $message, 'field' => null, 'error_code' => $errorCode],
        ];
    }
    else
    {
        // The site's own scripts show this message to visitors.
        if ($status === 503)
        {
            $message = g2ml_errorPageText('errorpage.503_message', 'We cannot reach part of our system just now. Please try again in a few minutes.', $useDatabase);
        }
        else
        {
            $message = g2ml_errorPageText('errorpage.500_message', 'We could not finish this request. If you were saving something, check whether it was saved before you try again.', $useDatabase);
        }

        if ($words !== null) // Maintenance.
        {
            $message = (string) $words['message']; // Its sentence.
        }

        $body = ['success' => false, 'error' => $message];
    }

    $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');

    if (function_exists('g2ml_apiWantsXml') && function_exists('g2ml_buildApiXmlDocument') && g2ml_apiWantsXml($_GET, $accept))
    {
        header('Content-Type: application/xml; charset=UTF-8');
        echo g2ml_buildApiXmlDocument($body);
        return;
    }

    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($body);
}

/**
 * The visitor's chosen display settings for a failure page (#354, D-078).
 * Reads only what is already in memory: no database and no settings, which may
 * be the fault.
 *
 * @return array{scheme: string, contrast: string, colours: string, motion: string}
 */
function g2ml_errorPageDisplay(): array
{
    // Nothing chosen: follow the device. Written out here because the display
    // functions may not be loaded when the failure is early.
    $device = ['scheme' => 'auto', 'contrast' => 'auto', 'colours' => 'standard', 'motion' => 'auto'];

    // Without the display functions, or on a site that follows the device.
    if (!function_exists('g2ml_displayParse') || g2ml_displayFollowsDeviceOnly())
    {
        return $device; // Follow the device.
    }

    // The places a choice can be, in the order they count.
    $found = [];

    // The account's value, copied into the session.
    if (isset($_SESSION['user_display_prefs']))
    {
        $found[] = g2ml_displayParse($_SESSION['user_display_prefs']); // First.
    }

    // The cookie, which exists only after optional cookies were accepted.
    $found[] = g2ml_displayCookieSettings();

    // The choice held for this visit.
    if (isset($_SESSION['g2ml_display']))
    {
        $found[] = g2ml_displayParse($_SESSION['g2ml_display']); // Last.
    }

    // Take the first good one.
    foreach ($found as $settings)
    {
        // A place holding a good value.
        if ($settings !== null)
        {
            return $settings; // All four settings.
        }
    }

    // Nothing chosen.
    return $device;
}

/**
 * The 500 or 503 web page.
 *
 * Light or dark, high contrast, colour-blind friendly colours and reduced
 * motion follow the visitor's saved choice (account, display cookie or session,
 * without asking the database), and otherwise the device's own setting.
 * g2my.link and lnks.page always follow the device.
 *
 * @param  int  $status       500 or 503.
 * @param  bool $useDatabase  False when the database is known to be unreachable.
 * @param  array|null $words  'title' and 'message' to show instead (maintenance, #383 W5).
 * @return string             A complete HTML document.
 */
function g2ml_buildFailurePage(int $status, bool $useDatabase, ?array $words = null): string
{
    if ($status === 503)
    {
        $title   = g2ml_errorPageText('errorpage.503_title', 'Service temporarily unavailable', $useDatabase);
        $message = g2ml_errorPageText('errorpage.503_message', 'We cannot reach part of our system just now. Please try again in a few minutes.', $useDatabase);
    }
    else
    {
        $title   = g2ml_errorPageText('errorpage.500_title', 'Something went wrong', $useDatabase);
        $message = g2ml_errorPageText('errorpage.500_message', 'We could not finish this request. If you were saving something, check whether it was saved before you try again.', $useDatabase);
    }

    if ($words !== null) // Maintenance brings its own.
    {
        $title   = (string) $words['title']; // Heading.
        $message = (string) $words['message']; // Sentence.
    }

    $retry = g2ml_errorPageText('errorpage.retry', 'Try again', $useDatabase);
    $home  = g2ml_errorPageText('errorpage.home', 'Go to the home page', $useDatabase);

    // The short-link and LinksPage sites send people to the main site; the
    // main site and the dashboard have a home page of their own.
    $homeAddress = '/';

    if (defined('G2ML_COMPONENT') && (constant('G2ML_COMPONENT') === 'B' || constant('G2ML_COMPONENT') === 'C'))
    {
        $homeAddress = 'https://go2my.link/';
    }

    $locale    = (string) ($GLOBALS['_g2ml_locale'] ?? 'en-GB');
    $direction = (string) ($GLOBALS['_g2ml_text_direction'] ?? 'ltr');

    // The saved choices (#354).
    $display = g2ml_errorPageDisplay();

    // Only real choices are printed; anything else is left to the device. Every
    // value comes from a fixed list.
    $themeAttribute = '';

    // An explicit light or dark.
    if ($display['scheme'] !== 'auto')
    {
        $themeAttribute .= ' data-bs-theme="' . $display['scheme'] . '"'; // 'light' or 'dark'.
    }

    // High contrast was chosen.
    if ($display['contrast'] === 'more')
    {
        $themeAttribute .= ' data-g2ml-contrast="more"'; // Contrast.
    }

    // Colour-blind friendly colours were chosen.
    if ($display['colours'] === 'cvd')
    {
        $themeAttribute .= ' data-g2ml-palette="cvd"'; // Colours.
    }

    // Reduced movement was chosen.
    if ($display['motion'] === 'reduce')
    {
        $themeAttribute .= ' data-g2ml-motion="reduce"'; // Movement.
    }

    $escape = static function (string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };

    $darkColours = '--g2ml-error-background: #121416; --g2ml-error-text: #e9ecef; '
        . '--g2ml-error-muted: #ced4da; --g2ml-error-link: #90caf9;';

    // High contrast: text at least 7 to 1, edges and the ring at least 4.5 to 1.
    $strongLight = '--g2ml-error-background: #ffffff; --g2ml-error-text: #000000; --g2ml-error-muted: #000000; '
        . '--g2ml-error-link: #0a3d7a; --g2ml-error-button: #0a3d7a; --g2ml-error-button-text: #ffffff; --g2ml-error-ring: #5b0099;';
    $strongDark = '--g2ml-error-background: #000000; --g2ml-error-text: #ffffff; --g2ml-error-muted: #ffffff; '
        . '--g2ml-error-link: #9ecbff; --g2ml-error-button: #9ecbff; --g2ml-error-button-text: #000000; --g2ml-error-ring: #ffd54f;';

    // The high-contrast rules for one selector of the page element.
    $strongRules = static function (string $root) use ($strongLight, $strongDark): string
    {
        return $root . ' { ' . $strongLight . ' }' . "\n" // Light.
            . '@media (prefers-color-scheme: dark) { ' . $root . ':not([data-bs-theme="light"]) { ' . $strongDark . ' } }' . "\n" // The device asks for dark.
            . $root . '[data-bs-theme="dark"] { ' . $strongDark . ' }' . "\n" // Dark was chosen.
            . $root . ' a:focus-visible { outline-width: 5px; }' . "\n"; // A thicker ring.
    };

    // No movement.
    $still = ' * { animation: none !important; transition: none !important; scroll-behavior: auto !important; }';

    return '<!DOCTYPE html>' . "\n"
        . '<html lang="' . $escape($locale) . '" dir="' . $escape($direction) . '"' . $themeAttribute . '>' . "\n"
        . '<head>' . "\n"
        . '<meta charset="UTF-8">' . "\n"
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">' . "\n"
        . '<meta name="robots" content="noindex, nofollow">' . "\n"
        . '<meta name="color-scheme" content="light dark">' . "\n"
        . '<meta name="description" content="' . $escape($message) . '">' . "\n"
        . '<title>' . $escape($title) . ' — Go2My.Link</title>' . "\n"
        . '<link rel="icon" href="/favicon.ico">' . "\n"
        . '<style type="text/css">' . "\n"
        . ':root { --g2ml-error-background: #f8f9fa; --g2ml-error-text: #212529; --g2ml-error-muted: #495057; '
        . '--g2ml-error-link: #0d47a1; --g2ml-error-button: #1565c0; --g2ml-error-button-text: #ffffff; color-scheme: light; }' . "\n"
        . '@media (prefers-color-scheme: dark) { :root:not([data-bs-theme="light"]) { ' . $darkColours . ' color-scheme: dark; } }' . "\n"
        . ':root[data-bs-theme="dark"] { ' . $darkColours . ' color-scheme: dark; }' . "\n"
        . 'body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; '
        . 'background: var(--g2ml-error-background); color: var(--g2ml-error-text); '
        . 'font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.5; overflow-wrap: anywhere; }' . "\n"
        . 'main { box-sizing: border-box; width: 100%; max-width: 32rem; padding: 2rem 1.25rem; text-align: center; }' . "\n"
        . 'h1 { font-size: 1.75rem; margin: 0 0 1rem; }' . "\n"
        . 'p { color: var(--g2ml-error-muted); margin: 0 0 1.5rem; }' . "\n"
        . 'a { display: inline-block; margin: 0.25rem 0.5rem; padding: 0.6rem 1.4rem; border-radius: 0.5rem; color: var(--g2ml-error-link); }' . "\n"
        . 'a.g2ml-error-primary { background: var(--g2ml-error-button); color: var(--g2ml-error-button-text); text-decoration: none; font-weight: 600; }' . "\n"
        . 'a:focus-visible { outline: 3px solid var(--g2ml-error-ring, var(--g2ml-error-link)); outline-offset: 3px; }' . "\n"
        . $strongRules(':root[data-g2ml-contrast="more"]') // Chosen on the Display page.
        . '@media (prefers-contrast: more) {' . "\n" . $strongRules(':root') . '}' . "\n" // The device asks.
        . ':root[data-g2ml-palette="cvd"] a:not(.g2ml-error-primary) { text-decoration: underline; }' . "\n" // Not colour alone.
        . ':root[data-g2ml-motion="reduce"]' . $still . "\n" // Chosen on the Display page.
        . '@media (prefers-reduced-motion: reduce) {' . $still . ' }' . "\n" // The device asks.
        . '@media (forced-colors: active) { a.g2ml-error-primary { border: 2px solid LinkText; } a:focus-visible { outline-color: Highlight; } }' . "\n" // Windows high-contrast: the button keeps an edge.
        . '</style>' . "\n"
        . '</head>' . "\n"
        . '<body>' . "\n"
        . '<main>' . "\n"
        . '<h1>' . $escape($title) . '</h1>' . "\n"
        . '<p>' . $escape($message) . '</p>' . "\n"
        . '<a class="g2ml-error-primary" href="">' . $escape($retry) . '</a>' . "\n"
        . '<a href="' . $escape($homeAddress) . '">' . $escape($home) . '</a>' . "\n"
        . '</main>' . "\n"
        . '</body>' . "\n"
        . '</html>' . "\n";
}
