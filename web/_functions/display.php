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
 * 🎨 Go2My.Link — Display Choices (#354, D-077, D-078)
 * ============================================================================
 *
 * Four independent settings, stored together as one short value such as
 * "dark.more.cvd.reduce":
 *
 *   scheme    auto | light | dark      colour scheme
 *   contrast  auto | more              contrast
 *   colours   standard | cvd           colours (cvd = colour-blind friendly)
 *   motion    auto | reduce            movement on screen
 *
 * "auto" (and "standard") mean: follow the device. The older one-word values
 * "light", "dark" and "auto" are still read.
 *
 * Where a choice is read from, first one found wins:
 *   1. the account of a signed-in person (tblUsers.displayPrefs);
 *   2. the g2ml_theme cookie, only when optional cookies are allowed;
 *   3. the necessary session, which ends when the browser closes;
 *   4. nothing: the device decides.
 *
 * g2my.link and lnks.page always follow the device.
 *
 * Dependencies: none are required. cookie_consent.php, db_query.php and
 * session.php are used when they are loaded.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch Hardening (#354)
 *
 * 📖 References:
 *     - Bootstrap colour modes: https://getbootstrap.com/docs/5.3/customize/color-modes/
 *     - setcookie():            https://www.php.net/manual/en/function.setcookie.php
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// The full paths are compared, so a different file with the same name does not
// set it off (#198). realpath('') returns the current folder, hence the check.
$g2mlGuardScriptPath = ''; // No script name known yet.

// The web server names the script being run.
if (isset($_SERVER['SCRIPT_FILENAME']))
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // As text.
}

// Was this file itself asked for?
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link'); // Send the person to the main site.
    exit; // Stop here.
}
unset($g2mlGuardScriptPath); // Only needed for the check.

// Whether the contrast and colour controls are offered. True because style.css
// styles [data-g2ml-contrast="more"] and [data-g2ml-palette="cvd"]; a test
// keeps the two in step.
if (!defined('G2ML_DISPLAY_EXTRAS_STYLED'))
{
    define('G2ML_DISPLAY_EXTRAS_STYLED', true); // The styles exist.
}

/**
 * The four settings and the values each may take. The first value of each is
 * its default.
 *
 * @return array<string, array<int, string>>
 */
function g2ml_displayOptions(): array
{
    // The order here is the order inside the stored value.
    return [
        'scheme'   => ['auto', 'light', 'dark'], // Colour scheme.
        'contrast' => ['auto', 'more'],          // Contrast.
        'colours'  => ['standard', 'cvd'],       // Colours.
        'motion'   => ['auto', 'reduce'],        // Movement.
    ];
}

/**
 * The settings that follow the device.
 *
 * @return array<string, string>
 */
function g2ml_displayDefaults(): array
{
    // The answer being built.
    $defaults = [];

    // Each setting's first value is its default.
    foreach (g2ml_displayOptions() as $setting => $values)
    {
        $defaults[$setting] = $values[0]; // The default.
    }

    // All four.
    return $defaults;
}

/**
 * Read a stored value.
 *
 * @param  mixed $value  A cookie, session or database value.
 * @return array<string, string>|null  The four settings, or null when the value
 *                                     is not one this site wrote.
 */
function g2ml_displayParse(mixed $value): ?array
{
    // Only text can be a stored value (a list can arrive in a cookie).
    if (!is_string($value))
    {
        return null; // Not a value.
    }

    // The settings and what each allows.
    $options = g2ml_displayOptions();

    // The older one-word value named the colour scheme only.
    if (in_array($value, $options['scheme'], true))
    {
        $settings           = g2ml_displayDefaults(); // Everything else follows the device.
        $settings['scheme'] = $value;                 // The chosen scheme.

        // Hand back the settings with the chosen scheme.
        return $settings;
    }

    // The current shape has four parts joined by dots.
    $parts = explode('.', $value);

    // Any other number of parts is not ours.
    if (count($parts) !== count($options))
    {
        return null; // Not a value.
    }

    // The answer being built.
    $settings = [];

    // Which part is being checked.
    $index = 0;

    // Each part must be one of its setting's values.
    foreach ($options as $setting => $values)
    {
        // An unknown word spoils the whole value.
        if (!in_array($parts[$index], $values, true))
        {
            return null; // Not a value.
        }

        $settings[$setting] = $parts[$index]; // A good part.
        $index++; // On to the next part.
    }

    // All four were good.
    return $settings;
}

/**
 * Write settings as the stored value. A missing or unknown setting is written
 * as its default.
 *
 * @param  array $settings  Setting name => value.
 * @return string           For example "dark.auto.standard.reduce".
 */
function g2ml_displayEncode(array $settings): string
{
    // The parts of the value, in order.
    $parts = [];

    // Go through the settings in their fixed order.
    foreach (g2ml_displayOptions() as $setting => $values)
    {
        $part = $values[0]; // The default unless a good value was given.

        // A given value is used only when it is allowed.
        if (isset($settings[$setting]) && in_array($settings[$setting], $values, true))
        {
            $part = $settings[$setting]; // The given value.
        }

        $parts[] = $part; // Add it.
    }

    // Joined with dots.
    return implode('.', $parts);
}

/**
 * Whether this site takes no notice of stored choices (g2my.link, lnks.page).
 *
 * @return bool
 */
function g2ml_displayFollowsDeviceOnly(): bool
{
    // Without a component there is no site to speak of.
    if (!defined('G2ML_COMPONENT'))
    {
        return false; // Choices are read.
    }

    // B is the short-link site, C is the LinksPage site.
    return in_array((string) constant('G2ML_COMPONENT'), ['B', 'C'], true);
}

/**
 * The display cookie's name. Test copies use their own, as the consent cookie
 * does, because the live site's cookie is shared with its subdomains.
 *
 * @param  string $environment  From g2ml_getEnvironment().
 * @return string
 */
function g2ml_displayCookieName(string $environment): string
{
    // A test copy (alpha, beta, release candidate).
    if (function_exists('g2ml_isTestEnvironment') && g2ml_isTestEnvironment($environment))
    {
        return 'g2ml_theme_' . $environment; // Its own name.
    }

    // The live site and a local machine (the name used before #354).
    return 'g2ml_theme';
}

/**
 * The display cookie's name for the running request.
 *
 * @return string
 */
function g2ml_currentDisplayCookieName(): string
{
    // Without environment detection use the plain name.
    $environment = 'production';

    // Ask which copy is running when that can be known.
    if (function_exists('g2ml_getEnvironment'))
    {
        $environment = g2ml_getEnvironment(); // The running copy.
    }

    // Work the name out.
    return g2ml_displayCookieName($environment);
}

/**
 * The domain the display cookie is shared across: the one the sign-in and
 * consent cookies use, or '' for this host only.
 *
 * @return string
 */
function g2ml_displayCookieDomain(): string
{
    // The parts needed to work it out may not be loaded (a unit test, say).
    if (!function_exists('g2ml_sessionCookieDomain') || !function_exists('g2ml_getEnvironment') || !defined('G2ML_COMPONENT_DOMAIN'))
    {
        return ''; // This host only.
    }

    // On the live site go2my.link and its dashboard share it.
    return g2ml_sessionCookieDomain(g2ml_getEnvironment(), (string) constant('G2ML_COMPONENT_DOMAIN'));
}

/**
 * Every copy of the display cookie the browser sent, in the order sent. There
 * can be two: the old one for this host only (written by the former theme
 * script) and the shared one.
 *
 * @return array<int, string>
 */
function g2ml_displayCookieCopies(): array
{
    // Without the raw header there is nothing to count.
    if (!isset($_SERVER['HTTP_COOKIE']) || !is_string($_SERVER['HTTP_COOKIE']))
    {
        return []; // None found.
    }

    // The cookie's name on this copy.
    $name = g2ml_currentDisplayCookieName();

    // The values found.
    $copies = [];

    // The header holds "name=value" pairs separated by semicolons.
    foreach (explode(';', $_SERVER['HTTP_COOKIE']) as $pair)
    {
        $halves = explode('=', trim($pair), 2); // Name, then value.

        // Keep the values sent under our name.
        if (count($halves) === 2 && $halves[0] === $name)
        {
            $copies[] = rawurldecode($halves[1]); // One copy.
        }
    }

    // None, one or two.
    return $copies;
}

/**
 * The settings in the display cookie, whether or not cookies are allowed.
 *
 * @return array<string, string>|null
 */
function g2ml_displayCookieSettings(): ?array
{
    // The cookie's name on this copy.
    $name = g2ml_currentDisplayCookieName();

    // No cookie was sent (or it has been removed during this request).
    if (!isset($_COOKIE[$name]))
    {
        return null; // Nothing.
    }

    // PHP keeps the first copy of a name.
    $value = $_COOKIE[$name];

    // The browser may have sent two copies.
    $copies = g2ml_displayCookieCopies();

    // The newer, shared copy is listed after the older one.
    if (count($copies) > 1)
    {
        $value = $copies[count($copies) - 1]; // Use the last.
    }

    // Check it before use.
    return g2ml_displayParse($value);
}

/**
 * Whether optional cookies may be stored in this browser.
 *
 * @return bool
 */
function g2ml_displayCookiesAllowed(): bool
{
    // Without the permission rule nothing optional is allowed.
    if (!function_exists('g2ml_isCookieAllowed'))
    {
        return false; // Refused.
    }

    // The display cookie belongs to the "functional" category.
    return g2ml_isCookieAllowed('functional');
}

/**
 * The settings to show for this request, and where they came from.
 *
 * @return array{settings: array<string, string>, source: string}
 *         source is 'account', 'cookie', 'session' or 'device'.
 */
function g2ml_displayChoice(): array
{
    // Nothing chosen: follow the device.
    $device = ['settings' => g2ml_displayDefaults(), 'source' => 'device'];

    // Two sites always follow the device.
    if (g2ml_displayFollowsDeviceOnly())
    {
        return $device; // The device decides.
    }

    // 1. The account of a signed-in person.
    if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0 && isset($_SESSION['user_display_prefs']))
    {
        $settings = g2ml_displayParse($_SESSION['user_display_prefs']); // Check it.

        // A good value wins.
        if ($settings !== null)
        {
            return ['settings' => $settings, 'source' => 'account'];
        }
    }

    // 2. The cookie, only when optional cookies are allowed.
    if (g2ml_displayCookiesAllowed())
    {
        $settings = g2ml_displayCookieSettings(); // What it holds.

        // A good value wins.
        if ($settings !== null)
        {
            return ['settings' => $settings, 'source' => 'cookie'];
        }
    }

    // 3. The session.
    if (isset($_SESSION['g2ml_display']))
    {
        $settings = g2ml_displayParse($_SESSION['g2ml_display']); // Check it.

        // A good value wins.
        if ($settings !== null)
        {
            return ['settings' => $settings, 'source' => 'session'];
        }
    }

    // 4. The device.
    return $device;
}

/**
 * Whether anything about this visitor's display choice is held, in which case
 * the page must not be stored for other people.
 *
 * @return bool
 */
function g2ml_displayHasPersonalChoice(): bool
{
    // Two sites never show a personal choice.
    if (g2ml_displayFollowsDeviceOnly())
    {
        return false; // Nothing personal.
    }

    // An account value or a session value.
    if (isset($_SESSION['user_display_prefs']) || isset($_SESSION['g2ml_display']))
    {
        return true; // Personal.
    }

    // A cookie, even one about to be moved into the session.
    return g2ml_displayCookieSettings() !== null;
}

/**
 * The attributes the <html> element carries for these settings. "auto" colour
 * scheme is printed as light; the small script in the page head changes it to
 * dark when the device asks, and a stylesheet does the same without scripts.
 *
 * @param  array<string, string> $settings  From g2ml_displayChoice().
 * @return string                           Attributes, starting with a space.
 */
function g2ml_displayHtmlAttributes(array $settings): string
{
    // Make sure all four are present and allowed.
    $clean = g2ml_displayParse(g2ml_displayEncode($settings));

    // What Bootstrap is told to draw before any script runs.
    $theme = 'light';

    // Only an explicit dark choice is drawn dark by the server.
    if ($clean['scheme'] === 'dark')
    {
        $theme = 'dark'; // Dark.
    }

    // Every value comes from the fixed lists, so none needs escaping.
    return ' data-bs-theme="' . $theme . '"'
        . ' data-g2ml-theme-pref="' . $clean['scheme'] . '"'
        . ' data-g2ml-contrast="' . $clean['contrast'] . '"'
        . ' data-g2ml-palette="' . $clean['colours'] . '"'
        . ' data-g2ml-motion="' . $clean['motion'] . '"';
}

/**
 * Send one Set-Cookie header for the display cookie.
 *
 * @param  string $value    The value, '' to delete.
 * @param  int    $expires  When the browser forgets it (Unix time).
 * @param  string $domain   '' for this host only.
 * @param  string $name     '' for the display cookie's name on this copy.
 * @return void
 */
function g2ml_displaySendCookie(string $value, int $expires, string $domain, string $name = ''): void
{
    // A cookie can only be sent before the page itself has gone out.
    if (headers_sent())
    {
        return; // Too late.
    }

    // HTTPS only unless this copy's rule says otherwise.
    $secure = true;

    // The same rule as the consent cookie.
    if (function_exists('g2ml_consentCookieSecure'))
    {
        $secure = g2ml_consentCookieSecure(); // HTTPS only, except on a local copy.
    }

    // Usually the display cookie's own name.
    if ($name === '')
    {
        $name = g2ml_currentDisplayCookieName(); // This copy's name.
    }

    // Send it.
    setcookie($name, $value, [
        'expires'  => $expires, // End of life.
        'path'     => '/',      // Every page of the site.
        'domain'   => $domain,  // Shared, or this host only.
        'secure'   => $secure,  // HTTPS only.
        'httponly' => true,     // No script needs to read it.
        'samesite' => 'Lax',    // Not sent with other sites' background requests.
    ]);
}

/**
 * Remember a value in the cookie for a year.
 *
 * @param  string $value  An encoded value.
 * @return void
 */
function g2ml_displayCookieSet(string $value): void
{
    // The rest of this request must see the new value.
    $_COOKIE[g2ml_currentDisplayCookieName()] = $value;

    // The old copies in the raw header no longer describe the browser.
    unset($_SERVER['HTTP_COOKIE']);

    // Where the cookie is shared.
    $domain = g2ml_displayCookieDomain();

    // With a shared cookie, delete the old one kept for this host only.
    if ($domain !== '')
    {
        g2ml_displaySendCookie('', time() - 86400, ''); // A past date deletes it.
    }

    // One year.
    g2ml_displaySendCookie($value, time() + (86400 * 365), $domain);
}

/**
 * Delete the cookie, shared copy and this-host copy.
 *
 * @return void
 */
function g2ml_displayCookieDelete(): void
{
    // The rest of this request must not see it.
    unset($_COOKIE[g2ml_currentDisplayCookieName()]);

    // Where the cookie is shared.
    $domain = g2ml_displayCookieDomain();

    // The shared copy first.
    if ($domain !== '')
    {
        g2ml_displaySendCookie('', time() - 86400, $domain); // A past date deletes it.
    }

    // The copy for this host only goes too.
    g2ml_displaySendCookie('', time() - 86400, '');
}

/**
 * On an ordinary page: when the browser sent both the old this-host cookie and
 * the shared one, delete the old one.
 *
 * @return void
 */
function g2ml_displayTidyCookies(): void
{
    // Only a shared cookie can have an older twin.
    if (g2ml_displayCookieDomain() === '')
    {
        return; // Nothing to tidy.
    }

    // Two copies, and cookies still allowed.
    if (count(g2ml_displayCookieCopies()) > 1 && g2ml_displayCookiesAllowed())
    {
        g2ml_displaySendCookie('', time() - 86400, ''); // Delete the old one.
    }
}

/**
 * Optional cookies have just been accepted: copy a choice held for the visit
 * into the cookie.
 *
 * @return void
 */
function g2ml_displayConsentAccepted(): void
{
    // Two sites keep no choice.
    if (g2ml_displayFollowsDeviceOnly())
    {
        return; // Nothing to copy.
    }

    // The choice held in the session, if any.
    $settings = null;

    // Read it when there is one.
    if (isset($_SESSION['g2ml_display']))
    {
        $settings = g2ml_displayParse($_SESSION['g2ml_display']); // Check it.
    }

    // The session's choice becomes the cookie's.
    if ($settings !== null)
    {
        g2ml_displayCookieSet(g2ml_displayEncode($settings)); // Keep it for a year.
        unset($_SESSION['g2ml_display']); // The cookie holds it now.

        // The session choice has been moved to the cookie, so stop here.
        return;
    }

    // No session choice: an existing cookie is rewritten as the shared one.
    $settings = g2ml_displayCookieSettings();

    // Only a good value is rewritten.
    if ($settings !== null)
    {
        g2ml_displayCookieSet(g2ml_displayEncode($settings)); // Rewrite it.
    }
}

/**
 * Optional cookies are not allowed: move the cookie's choice into the session
 * and delete the cookie.
 *
 * @param  bool $onlyIfSent  true on an ordinary page: act only when the request
 *                           carried the cookie, and keep a session choice that
 *                           is already there. false when the visitor has just
 *                           refused: the cookie's choice replaces it, and the
 *                           deletion is always sent.
 * @return void
 */
function g2ml_displayConsentRefused(bool $onlyIfSent = true): void
{
    // The cookie's name on this copy.
    $name = g2ml_currentDisplayCookieName();

    // A test copy has its own name, but the former theme script wrote the plain
    // one for that host; a refusal removes it too. Only the this-host cookie is
    // deleted, so the live site's shared cookie is left alone.
    if ($name !== 'g2ml_theme' && (!$onlyIfSent || isset($_COOKIE['g2ml_theme'])))
    {
        g2ml_displaySendCookie('', time() - 86400, '', 'g2ml_theme'); // A past date deletes it.
        unset($_COOKIE['g2ml_theme']); // The rest of this request does not see it.
    }

    // An ordinary page without the cookie has nothing to do.
    if ($onlyIfSent && !isset($_COOKIE[$name]))
    {
        return; // Nothing sent.
    }

    // What the cookie holds.
    $settings = g2ml_displayCookieSettings();

    // Keep it for the visit, on the sites that use choices.
    if ($settings !== null && !g2ml_displayFollowsDeviceOnly())
    {
        // After an explicit refusal, or when the session holds nothing yet.
        if (!$onlyIfSent || !isset($_SESSION['g2ml_display']))
        {
            if (function_exists('g2ml_sessionStartNow')) // The session functions are loaded.
            {
                g2ml_sessionStartNow(); // The choice is held in the session: start it if it was put off (#369).
            }

            $_SESSION['g2ml_display'] = g2ml_displayEncode($settings); // Held until the browser closes.
        }
    }

    // Remove the cookie.
    g2ml_displayCookieDelete();
}

/**
 * Copy the account's display choice from a tblUsers row into the session. A row
 * without the column (a database not yet upgraded) leaves nothing behind.
 *
 * @param  array<string, mixed> $row  A row of tblUsers.
 * @return void
 */
function g2ml_displayAccountRemember(array $row): void
{
    // The stored value, checked.
    $settings = null;

    // The column may be missing or empty.
    if (isset($row['displayPrefs']))
    {
        $settings = g2ml_displayParse($row['displayPrefs']); // Check it.
    }

    // Nothing usable: forget any earlier copy.
    if ($settings === null)
    {
        unset($_SESSION['user_display_prefs']); // No account choice.

        // Nothing more to do when there was no choice.
        return;
    }

    // Remember it. It lives in the session, so start one if it was put off (#369).
    if (function_exists('g2ml_sessionStartNow')) // The session functions are loaded.
    {
        g2ml_sessionStartNow(); // Started now, if it was put off.
    }

    // The account's choice is kept in the session.
    $_SESSION['user_display_prefs'] = g2ml_displayEncode($settings);
}

/**
 * The value stored on an account.
 *
 * SELECT * is used on purpose: naming the column would make the query fail on a
 * database that has not had migration 054.
 *
 * @param  int $userUID  The account.
 * @return string|null   Null when nothing usable is stored.
 */
function g2ml_displayAccountStored(int $userUID): ?string
{
    // Without the query helper nothing can be read.
    if (!function_exists('dbSelectOne'))
    {
        return null; // Unknown.
    }

    // A prepared statement.
    $row = dbSelectOne('SELECT * FROM `tblUsers` WHERE `userUID` = ? LIMIT 1', 'i', [$userUID]);

    // No row, no column, or nothing stored.
    if (!is_array($row) || !isset($row['displayPrefs']))
    {
        return null; // Nothing.
    }

    // Check it.
    $settings = g2ml_displayParse($row['displayPrefs']);

    // Not a value this site wrote.
    if ($settings === null)
    {
        return null; // Nothing usable.
    }

    // In the current shape.
    return g2ml_displayEncode($settings);
}

/**
 * Whether the database has the column for the account's choice.
 *
 * @param  mysqli $db  The connection.
 * @return bool
 */
function g2ml_displayColumnExists(mysqli $db): bool
{
    // Ask the database about its own table.
    $result = $db->query(
        "SELECT 1 FROM `information_schema`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUsers' AND `COLUMN_NAME` = 'displayPrefs'"
    );

    // A failed query counts as "no".
    if (!($result instanceof mysqli_result))
    {
        return false; // Cannot tell.
    }

    // One row means the column is there.
    return $result->num_rows > 0;
}

/**
 * After sign-out the browser keeps looking as it did while signed in. A cookie
 * that is allowed is read before the session, so it is brought up to the
 * account's choice. Without permission nothing is done here.
 *
 * @param  mixed $value  The account's choice that was being shown.
 * @return void
 */
function g2ml_displayKeepAfterSignOut(mixed $value): void
{
    // Check the value before using it.
    $settings = g2ml_displayParse($value);

    // Nothing usable, or a site that keeps no choice.
    if ($settings === null || g2ml_displayFollowsDeviceOnly())
    {
        return; // Nothing to keep.
    }

    // Only with permission for optional cookies.
    if (g2ml_displayCookiesAllowed())
    {
        g2ml_displayCookieSet(g2ml_displayEncode($settings)); // The cookie now matches.
    }
}

/**
 * Forget the account's choice when a person is signed out, keeping it in the
 * session for the rest of the visit (and in the cookie, when allowed).
 *
 * @return void
 */
function g2ml_displayAccountForget(): void
{
    // Nothing remembered.
    if (!isset($_SESSION['user_display_prefs']))
    {
        return; // Nothing to move.
    }

    // Kept for the visit.
    $_SESSION['g2ml_display'] = $_SESSION['user_display_prefs'];

    // An allowed cookie shows the same.
    g2ml_displayKeepAfterSignOut($_SESSION['user_display_prefs']);

    // No longer an account value.
    unset($_SESSION['user_display_prefs']);
}

/**
 * Save a choice made on the Display settings page.
 *
 * The browser keeps it (cookie when allowed, otherwise the session), and a
 * signed-in person's account keeps it too.
 *
 * @param  array<string, string> $settings  The four settings.
 * @return string  'account' (saved to the account), 'account_failed' (only this
 *                 browser has it), 'account_kept' (not saved, and the account's
 *                 earlier choice still applies), 'cookie' or 'session'.
 */
function g2ml_displaySave(array $settings): string
{
    // The value to keep.
    $value = g2ml_displayEncode($settings);

    // The browser's copy: a cookie when allowed.
    if (g2ml_displayCookiesAllowed())
    {
        g2ml_displayCookieSet($value); // A year.
        unset($_SESSION['g2ml_display']); // The cookie holds it.
        $result = 'cookie'; // Where it went.
    }
    else
    {
        g2ml_displayConsentRefused(); // Remove any cookie left behind.

        if (function_exists('g2ml_sessionStartNow')) // The session functions are loaded.
        {
            g2ml_sessionStartNow(); // The choice is held in the session: start it if it was put off (#369).
        }

        $_SESSION['g2ml_display'] = $value; // Until the browser closes.
        $result = 'session'; // Where it went.
    }

    // A visitor has no account.
    if (!isset($_SESSION['user_uid']) || (int) $_SESSION['user_uid'] <= 0 || !function_exists('dbUpdate'))
    {
        return $result; // Done.
    }

    // The account's copy. A prepared statement.
    $updated = dbUpdate(
        'UPDATE `tblUsers` SET `displayPrefs` = ? WHERE `userUID` = ?',
        'si',
        [$value, (int) $_SESSION['user_uid']]
    );

    // The database refused (an upgrade not yet run, or a fault).
    if ($updated === false)
    {
        // An earlier account value is read first, so it is still what is shown.
        if (isset($_SESSION['user_display_prefs']))
        {
            return 'account_kept'; // The old choice still applies.
        }

        return 'account_failed'; // Only this browser has it.
    }

    // This request and the next show the new value.
    $_SESSION['user_display_prefs'] = $value;

    // Saved to the account.
    return 'account';
}
