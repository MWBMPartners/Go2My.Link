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
 * Go2My.Link — Maintenance mode (#383, work item W5)
 * ============================================================================
 *
 * While maintenance mode is on:
 *   - short links (g2my.link) and lnks.page pages are never paused;
 *   - go2my.link shows its pages, but answers anything that would change
 *     something with 503 ("try again later") and Retry-After;
 *   - the dashboard (admin.go2my.link) shows a maintenance page;
 *   - API calls that write get 503, calls that only read carry on;
 *   - timed jobs and the occasional clean-ups skip their run;
 *   - the setup wizard (admin.go2my.link/setup/) stays open: it does not load
 *     page_init.php, so it is the way back in and has the button that ends it.
 *
 * TWO SWITCHES, EITHER ONE IS ENOUGH:
 *   1. A small private file in this copy, web/_auth_keys/.maintenance. It is
 *      read without the database.
 *   2. The settings "maintenance.enabled" and "maintenance.until" in the
 *      database. Test copies share that database and always read these from
 *      live, so they pause too.
 *
 * END TIMES (D-127): an upgrade that stops half way reopens the site after 30
 * minutes. An upgrade therefore gives an end time, and the file is never
 * believed for more than 30 minutes past the last time it was written. A hold
 * with no end time (an installation waiting for the old data, or the setting
 * switched on by hand) lasts until somebody ends it.
 *
 * Dependencies: none for the file. The settings functions use getSetting() on
 * an ordinary page, and a mysqli connection in the setup wizard.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W5)
 * ============================================================================
 */

// Direct access guard: compare the real resolved paths (#198).
$g2mlGuardScriptPath = ''; // No script path yet.

if (isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])) // The server names the script being run.
{
    $g2mlGuardScriptPath = $_SERVER['SCRIPT_FILENAME']; // Its path.
}

// https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for itself.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing.
}

unset($g2mlGuardScriptPath); // Not needed again.

require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog(): the server's log, masked (#347).

const G2ML_MAINTENANCE_FLAG          = '.maintenance';  // The file's name, in web/_auth_keys.
const G2ML_MAINTENANCE_MINUTES       = 30;              // D-127: the longest an upgrade pause lasts without news.
const G2ML_MAINTENANCE_DEFAULT_RETRY = 600;             // Seconds to ask a caller to wait when there is no end time.
const G2ML_MAINTENANCE_DEFAULT_MESSAGE = 'We are currently performing scheduled maintenance. Please check back shortly.'; // As seeded (seed 003).

// Main-site pages that change something when merely opened, so opening them is a change too.
const G2ML_MAINTENANCE_WRITING_PAGES = array('verify-email', 'invite', 'organisation-choice');

// ============================================================================
// The private file
// ============================================================================

// Kept in the wizard's session once a person says they do not want the site held closed.
const G2ML_MAINTENANCE_DECLINED_KEY = 'g2ml_setup_hold_declined'; // The session's name for it.

/**
 * Where this copy's file is.
 *
 * @param  string $copyRoot The copy's web folder.
 * @return string
 */
function g2ml_maintenanceFlagPath(string $copyRoot): string
{
    return $copyRoot . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . G2ML_MAINTENANCE_FLAG; // Beside the credentials.
}

/**
 * What the file says now.
 *
 * A file that cannot be understood is treated as "on" (when unsure, change
 * nothing), but only until 30 minutes after it was written, so it can never
 * keep the site closed for ever.
 *
 * @param  string $path The file.
 * @param  int    $now  The time (Unix seconds).
 * @return array{state: string, until: int, reason: string} state is 'off', 'on' or 'expired'; until 0 means no end time.
 */
function g2ml_maintenanceFlagState(string $path, int $now): array
{
    clearstatcache(true, $path); // Ask the disk, not PHP's memory.

    if (!file_exists($path) && !is_link($path)) // No file.
    {
        return array('state' => 'off', 'until' => 0, 'reason' => ''); // Off.
    }

    $written = @filemtime($path); // When it was last written.
    $data    = null; // Nothing read yet.

    if (!is_link($path) && is_file($path) && is_readable($path)) // A plain file we may read.
    {
        $data = json_decode((string) @file_get_contents($path), true); // Its contents.
    }

    if (is_array($data) && isset($data['until'], $data['reason']) && is_int($data['until']) && $data['until'] >= 0 && is_string($data['reason'])) // Understood.
    {
        $until  = $data['until']; // The end time asked for.
        $reason = $data['reason']; // Why.
    }
    else
    {
        if ($written === false) // Not even its age is known.
        {
            return array('state' => 'on', 'until' => 0, 'reason' => 'damaged'); // On; the wizard's button removes it.
        }

        $until  = $written + (G2ML_MAINTENANCE_MINUTES * 60); // At most 30 minutes.
        $reason = 'damaged'; // Said as it is.
    }

    if ($until > 0 && $written !== false) // It has an end time.
    {
        $until = min($until, $written + (G2ML_MAINTENANCE_MINUTES * 60)); // Never more than 30 minutes without news (D-127).
    }

    if ($until > 0 && $until <= $now) // Run out.
    {
        return array('state' => 'expired', 'until' => $until, 'reason' => $reason); // The site is open again.
    }

    return array('state' => 'on', 'until' => $until, 'reason' => $reason); // Still closed.
}

// ============================================================================
// The settings
// ============================================================================

/**
 * PURE. What the two settings say.
 *
 * @param  mixed $enabled maintenance.enabled.
 * @param  mixed $until   maintenance.until (Unix seconds; 0 or empty means no end time).
 * @param  int   $now     The time.
 * @return array{on: bool, until: int}
 */
function g2ml_maintenanceSettingState(mixed $enabled, mixed $until, int $now): array
{
    if ($enabled !== true && $enabled !== 1 && $enabled !== '1') // Not switched on.
    {
        return array('on' => false, 'until' => 0); // Off.
    }

    $end = 0; // No end time unless one is given.

    if (is_int($until) || (is_string($until) && ctype_digit($until))) // A number.
    {
        $end = (int) $until; // The end time.
    }

    if ($end > 0 && $end <= $now) // Run out.
    {
        return array('on' => false, 'until' => $end); // Open again.
    }

    return array('on' => true, 'until' => $end); // Closed.
}

/**
 * The state for the request being answered: the file and the settings together.
 *
 * @param  string $copyRoot The copy's web folder.
 * @param  int    $now      The time.
 * @return array{on: bool, until: int, unknown: bool, flag: array{state: string, until: int, reason: string}}
 *               'unknown' means the settings could not be read, so whether they say "closed" is not known.
 */
function g2ml_maintenanceCurrent(string $copyRoot, int $now): array
{
    $flag    = g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($copyRoot), $now); // The file.
    $setting = array('on' => false, 'until' => 0); // The settings, until read.
    $unknown = false; // Whether they could be read.

    if (function_exists('getSetting') && function_exists('g2ml_settingsReadNow')) // On an ordinary page.
    {
        if (g2ml_settingsReadNow()) // Read (tried twice at most).
        {
            $setting = g2ml_maintenanceSettingState(getSetting('maintenance.enabled', false), getSetting('maintenance.until', 0), $now); // What they say.
        }
        else
        {
            $unknown = true; // Not known.
        }
    }

    $fileOn = ($flag['state'] === 'on'); // The file's answer.
    $until  = 0; // No end time unless every switch that is on has one.

    if ($fileOn && $setting['on']) // Both on.
    {
        if ($flag['until'] > 0 && $setting['until'] > 0) // Both end.
        {
            $until = max($flag['until'], $setting['until']); // The later one.
        }
    }
    elseif ($fileOn) // Only the file.
    {
        $until = $flag['until']; // Its end.
    }
    elseif ($setting['on']) // Only the settings.
    {
        $until = $setting['until']; // Their end.
    }

    return array('on' => ($fileOn || $setting['on']), 'until' => $until, 'unknown' => $unknown, 'flag' => $flag); // Together.
}

/**
 * Whether background work (timed jobs, clean-ups) must be skipped now. When it
 * cannot be told, it is skipped: it runs again later and nothing is lost.
 *
 * @return bool
 */
function g2ml_maintenanceSkipsBackgroundWork(): bool
{
    if (!defined('G2ML_ROOT')) // No copy to ask about.
    {
        return false; // Not paused.
    }

    $current = g2ml_maintenanceCurrent((string) constant('G2ML_ROOT'), time()); // Now.

    return ($current['on'] || $current['unknown']); // Skipped when on, or when not known.
}

// ============================================================================
// What a request gets
// ============================================================================

/**
 * PURE. Whether the request's method asks for a change.
 *
 * @param  string $method GET, POST and so on.
 * @return bool
 */
function g2ml_maintenanceIsWrite(string $method): bool
{
    return !in_array(strtoupper($method), array('', 'GET', 'HEAD', 'OPTIONS'), true); // Anything but reading.
}

/**
 * PURE. Whether a request is turned away while maintenance is on.
 *
 * @param  string $component  'A' main site and API, 'Admin' dashboard, 'B' short links, 'C' lnks.page.
 * @param  string $method     The request's method.
 * @param  string $route      The page asked for ('' when the script is not the page router).
 * @param  bool   $cronEntry  The timed-jobs address, which decides for itself (cron.php).
 * @param  bool   $offlineOk  An entry point that needs no database (the offline pages).
 * @return bool
 */
function g2ml_maintenanceBlocks(string $component, string $method, string $route, bool $cronEntry, bool $offlineOk): bool
{
    if ($component !== 'A' && $component !== 'Admin') // Short links and lnks.page are never paused.
    {
        return false; // Carry on.
    }

    if ($cronEntry || $offlineOk) // Decides for itself, or changes nothing.
    {
        return false; // Carry on.
    }

    $page = strtolower(explode('/', trim($route, '/ '))[0]); // The first part of the address.

    if ($page === 'logout') // Signing out is always allowed.
    {
        return false; // Carry on.
    }

    if ($component === 'Admin') // The dashboard.
    {
        return true; // Shows the maintenance page.
    }

    if (g2ml_maintenanceIsWrite($method)) // A form or a writing API call.
    {
        return true; // Turned away.
    }

    return in_array($page, G2ML_MAINTENANCE_WRITING_PAGES, true); // Pages that change something when opened.
}

/**
 * PURE. How many seconds to ask a caller to wait.
 *
 * @param  int $until The end time, or 0.
 * @param  int $now   The time.
 * @return int        Between 60 and 1800.
 */
function g2ml_maintenanceRetryAfter(int $until, int $now): int
{
    if ($until <= 0) // No end time.
    {
        return G2ML_MAINTENANCE_DEFAULT_RETRY; // Ten minutes.
    }

    return max(60, min(G2ML_MAINTENANCE_MINUTES * 60, $until - $now)); // What is left, kept sensible.
}

/**
 * The sentence shown to people: the site owner's own message when they have
 * written one, otherwise the translated standard text.
 *
 * @return string
 */
function g2ml_maintenanceMessage(): string
{
    if (function_exists('getSetting')) // Settings are available.
    {
        $own = getSetting('maintenance.message', ''); // The owner's words.

        if (is_string($own) && trim($own) !== '' && $own !== G2ML_MAINTENANCE_DEFAULT_MESSAGE) // Changed from the seeded one.
        {
            return $own; // Theirs.
        }
    }

    return g2ml_maintenanceText('maintenance.message', 'We are doing some maintenance, so nothing can be changed just now. If you were sending a form, nothing was saved. Short links keep working. Please try again shortly.'); // The standard text.
}

/**
 * The translated text for a key, or the English when there is none. A key name
 * is never shown.
 *
 * @param  string $key     The translation key.
 * @param  string $english The English.
 * @return string
 */
function g2ml_maintenanceText(string $key, string $english): string
{
    if (function_exists('__')) // Translations are loaded.
    {
        $text = __($key); // Ask for it.

        if ($text !== $key && $text !== '') // A real translation.
        {
            return $text; // Use it.
        }
    }

    return $english; // The English.
}

/**
 * Turn the request away if maintenance says so. Called by page_init.php once
 * the settings and words are ready. Returns only when the request may carry on.
 *
 * @param  string $copyRoot  The copy's web folder.
 * @param  string $component The component.
 * @return void
 */
function g2ml_maintenanceEnforce(string $copyRoot, string $component): void
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') // A command run on the server, not a web request.
    {
        return; // Never paused.
    }

    $now     = time(); // The time.
    $current = g2ml_maintenanceCurrent($copyRoot, $now); // On or off.

    if ($current['flag']['state'] === 'expired' && !$current['on'] && ($component === 'A' || $component === 'Admin')) // A pause ran out.
    {
        g2ml_maintenanceReportExpiry($copyRoot); // Tell the global administrators, once.
    }

    $method = ''; // The request's method.

    if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])) // Sent.
    {
        $method = $_SERVER['REQUEST_METHOD']; // Read it.
    }

    // When the settings cannot be read, only changes are refused (when unsure, change nothing).
    if (!$current['on'] && !($current['unknown'] && g2ml_maintenanceIsWrite($method))) // Open.
    {
        return; // Carry on.
    }

    $route = ''; // The page asked for.

    if (defined('G2ML_PAGE_ROUTER') && isset($_GET['route']) && is_string($_GET['route'])) // A page router.
    {
        $route = $_GET['route']; // Read it.
    }

    if (!g2ml_maintenanceBlocks($component, $method, $route, defined('G2ML_CRON_DISPATCH'), defined('G2ML_ALLOW_NO_DATABASE'))) // Allowed through.
    {
        return; // Carry on.
    }

    g2ml_sendFailureResponse(503, true, array( // error_page.php: a page, JSON, XML or text, as the caller expects.
        'title'      => g2ml_maintenanceText('maintenance.title', 'Down for maintenance'),
        'message'    => g2ml_maintenanceMessage(),
        'retryAfter' => g2ml_maintenanceRetryAfter($current['until'], $now),
    ));
    exit; // Nothing else runs.
}

// ============================================================================
// A pause that ran out (D-127)
// ============================================================================

/**
 * E-mail the global administrators that an upgrade pause ran out. The file is
 * renamed first, so only one request ever does it. Only on the live copy.
 *
 * @param  string $copyRoot The copy's web folder.
 * @return void
 */
function g2ml_maintenanceReportExpiry(string $copyRoot): void
{
    if (!function_exists('g2ml_cleanupAllowed') || !g2ml_cleanupAllowed()) // Not the live copy.
    {
        return; // Live reports it.
    }

    $path = g2ml_maintenanceFlagPath($copyRoot); // The file.

    if (!@rename($path, $path . '.expired')) // Somebody else took it, or it cannot be moved.
    {
        return; // Not ours to report.
    }

    g2ml_serverLog('[Go2My.Link] WARNING: maintenance mode ran out after 30 minutes without news; the site is open again (D-127).'); // Recorded.

    register_shutdown_function('g2ml_maintenanceEmailExpiry'); // Sent after the visitor has their answer.
}

/**
 * Send the e-mail of g2ml_maintenanceReportExpiry().
 *
 * @return int  How many were accepted by the mail system.
 */
function g2ml_maintenanceEmailExpiry(): int
{
    if (!function_exists('g2ml_sendEmail') || !function_exists('dbSelect') || !function_exists('g2ml_effectiveRoleSQL')) // Nothing to send with.
    {
        return 0; // None.
    }

    if (function_exists('fastcgi_finish_request')) // The answer can be sent first.
    {
        fastcgi_finish_request(); // The visitor does not wait for the mail server.
    }

    // Active, unsuspended global administrators whose grant still stands (#382).
    $administrators = dbSelect(
        'SELECT `u`.`email` FROM `tblUsers` AS `u` WHERE ' . g2ml_effectiveRoleSQL('u') . " = 'GlobalAdmin' AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 ORDER BY `u`.`userUID` LIMIT 20",
        '',
        array()
    );

    if (!is_array($administrators)) // The query failed.
    {
        return 0; // None.
    }

    $data = array( // The words, the same for everyone.
        'mailHeading' => g2ml_maintenanceText('maintenance.email_heading', 'A maintenance pause ran out'),
        'mailLines'   => array(
            g2ml_maintenanceText('maintenance.email_reopened', 'An upgrade paused the site and then stopped sending news, so after 30 minutes the main site and dashboard reopened by themselves.'),
            g2ml_maintenanceText('maintenance.email_check', 'The upgrade may be only part done. Open the setup wizard and finish it.'),
        ),
        'mailButton'  => g2ml_maintenanceText('maintenance.email_button', 'Open the setup wizard'),
    );
    $subject = g2ml_maintenanceText('maintenance.email_subject', 'Go2My.Link: the site reopened by itself after maintenance'); // The subject line.
    $sent = 0; // How many went.

    foreach ($administrators as $administrator) // One each, so no address is shown to the others.
    {
        if (g2ml_sendEmail((string) $administrator['email'], $subject, 'maintenance_expired', $data)) // Accepted.
        {
            $sent = $sent + 1; // One more.
        }
    }

    return $sent; // How many.
}

// ============================================================================
// Switching it (the setup wizard)
// ============================================================================

/**
 * Save the two settings at System scope.
 *
 * @param  mysqli $db      The site's database.
 * @param  string $enabled '1' or '0'.
 * @param  int    $until   Unix seconds, or 0.
 * @return bool
 */
function g2ml_maintenanceSaveSettings(mysqli $db, string $enabled, int $until): bool
{
    $rows = array( // Setting => value and kind.
        'maintenance.enabled' => array($enabled, 'boolean'),
        'maintenance.until'   => array((string) $until, 'integer'),
    );

    try
    {
        foreach ($rows as $name => $row) // Each setting.
        {
            $statement = $db->prepare('INSERT INTO `tblSettings` (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDataType`) VALUES (?, \'System\', NULL, ?, ?) ON DUPLICATE KEY UPDATE `settingValue` = ?'); // Made or changed.

            if ($statement === false) // Not prepared.
            {
                return false; // Not saved.
            }

            $statement->bind_param('ssss', $name, $row[0], $row[1], $row[0]); // The values.

            if ($statement->execute() !== true) // Not run.
            {
                return false; // Not saved.
            }

            $statement->close(); // Done.
        }
    }
    catch (mysqli_sql_exception $fault) // Reporting mode that throws.
    {
        return false; // Not saved.
    }

    return true; // Both saved.
}

/**
 * Whether the settings table has not been made yet (an installation part way).
 *
 * @param  mysqli $db The site's database.
 * @return bool       True only when the database answered that it is not there.
 */
function g2ml_maintenanceSettingsTableMissing(mysqli $db): bool
{
    try
    {
        $result = $db->query("SHOW TABLES LIKE 'tblSettings'"); // Ask by name.
    }
    catch (mysqli_sql_exception $fault) // The database did not answer.
    {
        return false; // Not known to be missing.
    }

    return ($result instanceof mysqli_result && $result->num_rows === 0); // Answered, and not there.
}

/**
 * What the stored settings say, read straight from the database. System scope
 * wins over Default, as everywhere else.
 *
 * @param  mysqli $db  The site's database.
 * @param  int    $now The time.
 * @return array{on: bool, until: int}|null  Null when they cannot be read.
 */
function g2ml_maintenanceStoredState(mysqli $db, int $now): ?array
{
    try
    {
        $result = $db->query("SELECT `settingID`, `settingValue` FROM `tblSettings` WHERE `settingID` IN ('maintenance.enabled', 'maintenance.until') AND `settingScope` IN ('Default', 'System') AND `settingScopeRef` IS NULL ORDER BY `settingScope` ASC"); // Default first, System on top.

        if (!$result instanceof mysqli_result) // Not read.
        {
            return null; // Not known.
        }

        $values = array(); // Setting => value.

        while (($row = $result->fetch_assoc()) !== null && $row !== false) // Each row.
        {
            $values[$row['settingID']] = $row['settingValue']; // The later scope replaces the earlier.
        }
    }
    catch (mysqli_sql_exception $fault) // No table, or no connection.
    {
        return null; // Not known.
    }

    $enabled = null; // Not set.
    $until   = 0;    // No end time.

    if (isset($values['maintenance.enabled'])) // Set.
    {
        $enabled = $values['maintenance.enabled']; // Its value.
    }

    if (isset($values['maintenance.until'])) // Set.
    {
        $until = $values['maintenance.until']; // Its value.
    }

    return g2ml_maintenanceSettingState($enabled, $until, $now); // The answer.
}

/**
 * Whether the stored settings say "closed".
 *
 * @param  mysqli $db  The site's database.
 * @param  int    $now The time.
 * @return bool|null   Null when it cannot be read.
 */
function g2ml_maintenanceStoredOn(mysqli $db, int $now): ?bool
{
    $stored = g2ml_maintenanceStoredState($db, $now); // Read.

    if ($stored === null) // Not known.
    {
        return null; // Said.
    }

    return $stored['on']; // The answer.
}

// ============================================================================
// An upgrade's pause (W7c). It shares the two switches with the hold made for
// the old data and with a pause switched on by hand, so it must never shorten
// or lift one of those (#409).
// ============================================================================

/**
 * Close the site for an upgrade, or keep it closed for another 30 minutes. A
 * hold somebody else made (the old-data hold, or a setting switched on by hand
 * with no end time) already closes the site, so it is left exactly as it is.
 *
 * @param  string $copyRoot The copy's web folder.
 * @param  mysqli $db       The site's database.
 * @param  int    $now      The time.
 * @return array{ok: bool, ours: bool, until: int}  ok: the site is closed.
 *         ours: by this upgrade's pause. until: when it ends (0: no end time).
 */
function g2ml_maintenanceUpgradeStart(string $copyRoot, mysqli $db, int $now): array
{
    $flag   = g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($copyRoot), $now); // The file.
    $stored = g2ml_maintenanceStoredState($db, $now); // The settings.

    if ($stored === null) // Not readable, so what is there cannot be judged.
    {
        return array('ok' => false, 'ours' => false, 'until' => 0); // Change nothing.
    }

    if ($flag['state'] === 'on' && $flag['reason'] !== 'upgrade' && $flag['reason'] !== 'damaged') // Another hold.
    {
        return array('ok' => true, 'ours' => false, 'until' => $flag['until']); // Already closed: left alone.
    }

    if ($stored['on'] === true && $stored['until'] === 0) // Switched on by hand, or by another hold.
    {
        return array('ok' => true, 'ours' => false, 'until' => 0); // Already closed: left alone.
    }

    if (g2ml_maintenanceStart($copyRoot, $db, 'upgrade', G2ML_MAINTENANCE_MINUTES, $now) !== true) // Not closed.
    {
        return array('ok' => false, 'ours' => false, 'until' => 0); // Said.
    }

    return array('ok' => true, 'ours' => true, 'until' => $now + (G2ML_MAINTENANCE_MINUTES * 60)); // Closed.
}

/**
 * End an upgrade's pause, and nothing else.
 *
 * @param  string $copyRoot The copy's web folder.
 * @param  mysqli $db       The site's database.
 * @param  int    $now      The time.
 * @return bool             False when the upgrade's pause may still be on.
 */
function g2ml_maintenanceUpgradeEnd(string $copyRoot, mysqli $db, int $now): bool
{
    $path = g2ml_maintenanceFlagPath($copyRoot); // The file.
    $flag = g2ml_maintenanceFlagState($path, $now); // What it says.

    if ($flag['state'] === 'on' && $flag['reason'] !== 'upgrade' && $flag['reason'] !== 'damaged') // Another hold.
    {
        return true; // Not ours to lift.
    }

    $stored = g2ml_maintenanceStoredState($db, $now); // The settings.

    if ($stored !== null && $stored['on'] === true && $stored['until'] === 0) // Somebody else's, with no end time.
    {
        if ($flag['state'] !== 'off') // Only our file goes.
        {
            return @unlink($path); // Removed, or not.
        }

        return true; // Nothing of ours.
    }

    return g2ml_maintenanceEnd($copyRoot, $db); // Both switches off.
}

/**
 * Close the main site and dashboard. Call it again to renew an end time (the
 * heartbeat of an upgrade, W7c).
 *
 * @param  string      $copyRoot The copy's web folder.
 * @param  mysqli|null $db       The site's database, so test copies pause too; null before it is built.
 * @param  string      $reason   'upgrade' or 'old-import'.
 * @param  int         $minutes  How long without news before it reopens (at most 30); 0 means until somebody ends it.
 * @param  int         $now      The time.
 * @return bool                  False when a switch could not be set.
 */
function g2ml_maintenanceStart(string $copyRoot, ?mysqli $db, string $reason, int $minutes, int $now): bool
{
    $until = 0; // No end time.

    if ($minutes > 0) // With one.
    {
        $until = $now + (min($minutes, G2ML_MAINTENANCE_MINUTES) * 60); // At most 30 minutes (D-127).
    }

    $path      = g2ml_maintenanceFlagPath($copyRoot); // The file.
    $temporary = $path . '.' . bin2hex(random_bytes(6)); // Written aside first.
    $text      = json_encode(array('until' => $until, 'reason' => $reason, 'started' => $now)); // Its contents.

    if (@file_put_contents($temporary, $text) === false) // Not written.
    {
        return false; // Not closed.
    }

    @chmod($temporary, 0600); // Private.

    if (!@rename($temporary, $path)) // Not put in place.
    {
        @unlink($temporary); // Tidied.
        return false; // Not closed.
    }

    if ($db === null) // No database yet.
    {
        return true; // The file is enough.
    }

    return g2ml_maintenanceSaveSettings($db, '1', $until); // Test copies pause too.
}

/**
 * Open the main site and dashboard again: both switches off.
 *
 * @param  string      $copyRoot The copy's web folder.
 * @param  mysqli|null $db       The site's database, or null when it cannot be reached.
 * @param  bool        $settings False when there is no database set up yet, so no settings to change.
 * @return bool                  False when a switch may still be on.
 */
function g2ml_maintenanceEnd(string $copyRoot, ?mysqli $db, bool $settings = true): bool
{
    $path = g2ml_maintenanceFlagPath($copyRoot); // The file.
    $ok   = true; // Until something fails.

    foreach (array($path, $path . '.expired') as $file) // The file and any spent one.
    {
        if ((file_exists($file) || is_link($file)) && !@unlink($file)) // Could not be removed.
        {
            $ok = false; // Still there.
        }
    }

    if ($db === null) // No connection.
    {
        if ($settings === false) // No database yet, so nothing else could be switched on.
        {
            return $ok; // The file was the only switch.
        }

        return false; // The settings may still say "closed".
    }

    if (g2ml_maintenanceSaveSettings($db, '0', 0) !== true && g2ml_maintenanceSettingsTableMissing($db) !== true) // Not saved, and there is somewhere to save.
    {
        $ok = false; // May still be on.
    }

    return $ok; // Whether the site is open.
}

/**
 * End the hold made for bringing the old data across, and nothing else: a pause
 * made for any other reason stays.
 *
 * @param  string      $copyRoot The copy's web folder.
 * @param  mysqli|null $db       The site's database.
 * @return bool                  True when such a hold was ended.
 */
function g2ml_maintenanceEndImportHold(string $copyRoot, ?mysqli $db): bool
{
    $flag = g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($copyRoot), time()); // The file.

    if ($flag['state'] === 'off' || $flag['reason'] !== 'old-import') // Not this hold.
    {
        return false; // Left alone.
    }

    return g2ml_maintenanceEnd($copyRoot, $db); // Opened.
}
