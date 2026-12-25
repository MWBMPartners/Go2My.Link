<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🖥️ Go2My.Link — What the Updates screen does (#384, U8)
 * ============================================================================
 *
 * Piece U8 of the update plan (docs/plans/2026-12-01-install-upgrade-and-updater.md,
 * decisions D-103, D-123 to D-129, D-139). U5 finds out whether a newer
 * release exists, U6 prepares it and U7 swaps the site's folders. This file is
 * the safe door to them for the dashboard's Updates screen
 * (Go2My.Link/_admin/public_html/pages/staff/updates/index.php):
 *
 *   - the route marker (_auth_keys/.update-mode), which says whether this copy
 *     is updated by the GitHub upload (the normal route) or by the install
 *     button, so that the upload never overwrites a copy that updates itself;
 *   - whether the install button may be used at all (it is OFF until switched
 *     on, D-124);
 *   - the password typed again for every action, with a lock after wrong tries;
 *   - "Check now", "Prepare", "Install" and "Roll back", each a thin wrapper
 *     that fixes the things a web request must never choose;
 *   - the log (_logs/upgrade.log) and the e-mails to the global administrators.
 *
 * WHAT A REQUEST CAN NEVER CHOOSE. The install and rollback wrappers pass U7
 * the real page prober (g2ml_updateHttpProbe), this copy's own key pages and
 * NO options at all. U7's options ('rename', 'afterStep') exist only so the
 * tests can cut the power part-way; the wrappers' last parameters are for
 * those tests and the Updates page never passes them. Nothing here reads
 * $_GET, $_POST or $_REQUEST.
 *
 * NO SECRET IS EVER WRITTEN DOWN. The escape hatch's one-time code is returned
 * to the caller once and is not logged, e-mailed or kept. Every text that came
 * from a release (file names, messages) is cleaned first
 * (g2ml_updateAdminCleanText()): control characters, line breaks and long runs
 * of hexadecimal digits are removed, so a name cannot add a false log line or
 * carry a code, and every page escapes it again for HTML.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #384 (U8)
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_sources.php'; // U5: the daily check.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_stage.php'; // U6: preparing a release.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_switch.php'; // U7: the swap and the rollback.

/** The log file, in the copy's _logs folder. */
const G2ML_UPDATE_ADMIN_LOG_FILE = 'upgrade.log';

/** The log is moved aside and started again when it passes this size (1 MB). */
const G2ML_UPDATE_ADMIN_LOG_MAX_BYTES = 1048576;

/** The route marker's name, in _auth_keys. */
const G2ML_UPDATE_ADMIN_ROUTE_FILE = '.update-mode';

/** The marker's value for the normal route: the GitHub upload. */
const G2ML_UPDATE_ADMIN_ROUTE_UPLOAD = 'github-upload';

/** The marker's value for a copy that updates itself with the install button. */
const G2ML_UPDATE_ADMIN_ROUTE_BUTTON = 'install-button';

/** The setting that must be switched on before the install button works. Off unless set. */
const G2ML_UPDATE_ADMIN_SETTING = 'updates.install_button';

/** Seconds that must pass between two "Check now" presses. */
const G2ML_UPDATE_ADMIN_CHECK_GAP = 300;

/** The private file that counts wrong passwords, in _auth_keys. */
const G2ML_UPDATE_ADMIN_REAUTH_FILE = '.update_reauth';

/** Wrong passwords allowed before the screen refuses every action for a while. */
const G2ML_UPDATE_ADMIN_REAUTH_MAX = 5;

/** Seconds the screen refuses every action after too many wrong passwords. */
const G2ML_UPDATE_ADMIN_REAUTH_LOCK = 900;

/** The largest count file that is read, in bytes. Beyond it nobody's password is checked. */
const G2ML_UPDATE_ADMIN_REAUTH_FILE_MAX_BYTES = 2097152;

/** The longest text taken from a release into a log line, a page or an e-mail. */
const G2ML_UPDATE_ADMIN_TEXT_MAX = 240;

// ============================================================================
// 🧼 Text that came from a release
// ============================================================================

/**
 * Make text from a release safe to write in a log line, an e-mail or a page:
 * valid UTF-8, no control characters or line breaks, no long run of
 * hexadecimal digits (a code or a fingerprint), and a limited length. It is
 * still escaped for HTML where it is printed.
 *
 * @param  string $text
 * @param  int    $max   The most characters kept.
 * @return string
 */
function g2ml_updateAdminCleanText(string $text, int $max = G2ML_UPDATE_ADMIN_TEXT_MAX): string
{
    if (preg_match('//u', $text) !== 1) // Not valid UTF-8.
    {
        $text = (string) preg_replace('/[^\x20-\x7E]/', '?', $text); // Keep plain ASCII only.
    }

    $cleaned = preg_replace('/[\p{C}\p{Zl}\p{Zp}]/u', '?', $text); // Control characters and line breaks become a question mark.

    if (!is_string($cleaned)) // The replacement failed.
    {
        return ''; // Nothing is safer than something odd.
    }

    $hidden = preg_replace('/[0-9a-fA-F]{32,}/', '[hidden]', $cleaned); // A code or fingerprint is never written down.

    if (!is_string($hidden)) // The replacement failed.
    {
        return ''; // Nothing is safer than something odd.
    }

    if (function_exists('mb_substr')) // Cut by characters, not bytes.
    {
        return mb_substr($hidden, 0, $max, 'UTF-8'); // Shortened.
    }

    return substr($hidden, 0, $max); // Shortened by bytes.
}

/**
 * Clean a list of names (file names from a release) for showing.
 *
 * @param  array $names
 * @param  int   $limit  The most names kept.
 * @return array<int, string>
 */
function g2ml_updateAdminCleanNames(array $names, int $limit = 20): array
{
    $clean = array(); // The names kept.

    foreach ($names as $name) // Each name.
    {
        if (count($clean) >= $limit) // Enough.
        {
            break; // Stop.
        }

        if (is_string($name)) // Only text.
        {
            $clean[] = g2ml_updateAdminCleanText($name, 120); // Cleaned.
        }
    }

    return $clean; // The names.
}

// ============================================================================
// 📜 The log file
// ============================================================================

/**
 * Where the log is.
 *
 * @param  string $copyRoot
 * @return string
 */
function g2ml_updateAdminLogPath(string $copyRoot): string
{
    return rtrim($copyRoot, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '_logs' . DIRECTORY_SEPARATOR . G2ML_UPDATE_ADMIN_LOG_FILE; // In the copy's _logs folder.
}

/**
 * Add one line to _logs/upgrade.log. It works when the database does not.
 * Nothing secret is written: the text is cleaned, and the one-time code of
 * the escape hatch is never passed here.
 *
 * @param  string   $copyRoot
 * @param  string   $event    A short word, for example 'installed'.
 * @param  string   $text     Plain words.
 * @param  int      $userUID  The administrator who did it (0 when none).
 * @param  int|null $now      The time (the clock when null).
 * @return bool     False when the line could not be written.
 */
function g2ml_updateAdminLog(string $copyRoot, string $event, string $text, int $userUID = 0, ?int $now = null): bool
{
    if ($now === null) // The clock.
    {
        $now = time(); // Now.
    }

    $folder = rtrim($copyRoot, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '_logs'; // The folder.
    $file   = g2ml_updateAdminLogPath($copyRoot); // The file.

    if (is_link($folder) || is_link($file)) // Never write through a link.
    {
        return false; // Refused.
    }

    if (!is_dir($folder) && !@mkdir($folder, 0750, true) && !is_dir($folder)) // No folder and none could be made.
    {
        return false; // Not written.
    }

    clearstatcache(true, $file); // Ask the disk.

    if (is_file($file) && (int) @filesize($file) > G2ML_UPDATE_ADMIN_LOG_MAX_BYTES) // Too big.
    {
        @rename($file, $file . '.1'); // The old lines are kept once.
    }

    $eventName = (string) preg_replace('/[^a-z0-9-]/', '', strtolower($event)); // A plain word.
    $line      = gmdate('Y-m-d H:i:s', $now) . ' UTC | ' . $eventName . ' | user ' . $userUID . ' | ' . g2ml_updateAdminCleanText($text) . "\n"; // One line, always.

    return (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) !== false); // Added.
}

// ============================================================================
// 🚦 The route marker and the install switch
// ============================================================================

/**
 * Where the route marker is.
 *
 * @param  string $copyRoot
 * @return string
 */
function g2ml_updateAdminRoutePath(string $copyRoot): string
{
    return rtrim($copyRoot, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . G2ML_UPDATE_ADMIN_ROUTE_FILE; // In the private folder.
}

/**
 * Read the route marker. A missing file means the GitHub upload, the normal
 * route. A file that says anything else, or cannot be read, is "unknown": the
 * upload script refuses an unknown marker, and so does the install button.
 *
 * @param  string $copyRoot
 * @return string  'github-upload', 'install-button' or 'unknown'.
 */
function g2ml_updateAdminRouteRead(string $copyRoot): string
{
    $file = g2ml_updateAdminRoutePath($copyRoot); // The marker.

    if (is_link($file)) // A link.
    {
        return 'unknown'; // Not trusted.
    }

    if (!file_exists($file)) // None.
    {
        return G2ML_UPDATE_ADMIN_ROUTE_UPLOAD; // The normal route.
    }

    if (!is_file($file) || !is_readable($file) || (int) @filesize($file) > 64) // Odd.
    {
        return 'unknown'; // Not trusted.
    }

    $text = trim((string) @file_get_contents($file)); // What it says.

    if ($text === G2ML_UPDATE_ADMIN_ROUTE_UPLOAD || $text === G2ML_UPDATE_ADMIN_ROUTE_BUTTON) // A known route.
    {
        return $text; // That one.
    }

    return 'unknown'; // Not trusted.
}

/**
 * Write the route marker (or remove it, for the normal route).
 *
 * @param  string $copyRoot
 * @param  string $route  'github-upload' or 'install-button'.
 * @return bool
 */
function g2ml_updateAdminRouteWrite(string $copyRoot, string $route): bool
{
    $file = g2ml_updateAdminRoutePath($copyRoot); // The marker.

    if (is_link($file) || is_dir($file)) // Never write through a link.
    {
        return false; // Refused.
    }

    if ($route === G2ML_UPDATE_ADMIN_ROUTE_UPLOAD) // Back to the normal route.
    {
        if (file_exists($file) && !@unlink($file)) // Could not remove it.
        {
            return false; // Not changed.
        }

        return true; // Normal again.
    }

    if ($route !== G2ML_UPDATE_ADMIN_ROUTE_BUTTON) // Not a route.
    {
        return false; // Refused.
    }

    $folder = dirname($file); // _auth_keys.

    if (!is_dir($folder) || !is_writable($folder)) // Nowhere to write it.
    {
        return false; // Not written.
    }

    return (@file_put_contents($file, $route . "\n", LOCK_EX) !== false); // Written.
}

/**
 * Whether the install button may be used on this copy, and if not, why.
 * Three things must all be true: the setting is on (it starts OFF), this
 * copy's route marker says install-button, and signatures can be checked.
 *
 * @param  string $copyRoot
 * @param  mixed  $setting  The setting's value (true when on).
 * @param  bool   $sodium   Whether signatures can be checked here.
 * @return array{allowed: bool, reason: string, route: string}  reason is '', 'setting-off', 'route-upload', 'route-unknown' or 'sodium'.
 */
function g2ml_updateAdminInstallState(string $copyRoot, mixed $setting, bool $sodium): array
{
    $route  = g2ml_updateAdminRouteRead($copyRoot); // This copy's route.
    $reason = ''; // Allowed unless one of these says otherwise.

    if ($setting !== true) // Only a real "on" counts.
    {
        $reason = 'setting-off'; // The safe default.
    }
    elseif ($route === G2ML_UPDATE_ADMIN_ROUTE_UPLOAD) // This copy takes the GitHub upload.
    {
        $reason = 'route-upload'; // Off for this copy.
    }
    elseif ($route !== G2ML_UPDATE_ADMIN_ROUTE_BUTTON) // A marker nobody can read.
    {
        $reason = 'route-unknown'; // When unsure, off.
    }
    elseif (!$sodium) // No way to check a signature.
    {
        $reason = 'sodium'; // Only signed releases are ever installed.
    }

    return array('allowed' => ($reason === ''), 'reason' => $reason, 'route' => $route); // The answer.
}

/**
 * Whether the install button's setting is on, read from the site's settings.
 *
 * @return bool  True only when the setting is on.
 */
function g2ml_updateAdminSettingIsOn(): bool
{
    if (!function_exists('getSetting')) // No settings code (a test).
    {
        return false; // Off.
    }

    $value = getSetting(G2ML_UPDATE_ADMIN_SETTING, false); // As the settings code reads it.

    if ($value === true || $value === 1 || $value === '1' || $value === 'true') // Every way a saved "on" can be read back.
    {
        return true; // On.
    }

    return false; // Anything else (including empty, 0, 'yes', 'on') is off: when unsure, off.
}

/**
 * Turn the install button on or off for THIS copy. On: the setting is saved
 * (on live it goes into the live settings; a test copy keeps its own value
 * unless it follows live's, #158) and this copy's marker is written, so the
 * upload stops overwriting it. Off: only this copy's marker goes back to the
 * upload. The setting is left alone, so another copy is not switched off.
 *
 * @param  string        $copyRoot
 * @param  bool          $on
 * @param  callable|null $saveSetting  (string $id, bool $value): bool — setSetting() when null.
 * @return array  A result.
 */
function g2ml_updateAdminSetRoute(string $copyRoot, bool $on, ?callable $saveSetting = null): array
{
    if (!$on) // Switching off.
    {
        if (!g2ml_updateAdminRouteWrite($copyRoot, G2ML_UPDATE_ADMIN_ROUTE_UPLOAD)) // Not done.
        {
            return g2ml_updateRefusal('route-write', 'The note that says how this copy is updated could not be changed, so nothing was changed.'); // Refused.
        }

        return g2ml_updateResult(true, '', 'This copy is updated by the GitHub upload again.'); // Done.
    }

    if (!g2ml_updateAdminRouteWrite($copyRoot, G2ML_UPDATE_ADMIN_ROUTE_BUTTON)) // Marker first, so the upload stops before the button works.
    {
        return g2ml_updateRefusal('route-write', 'The note that says how this copy is updated could not be written (the private folder _auth_keys is missing or cannot be written to), so nothing was changed.'); // Refused.
    }

    if ($saveSetting === null) // The site's own.
    {
        if (!function_exists('setSetting')) // No settings code.
        {
            $saveSetting = function (string $id, bool $value): bool // Cannot save.
            {
                return false; // Not saved.
            };
        }
        else
        {
            $saveSetting = function (string $id, bool $value): bool // The site's own.
            {
                return setSetting($id, $value, 'System'); // Saved.
            };
        }
    }

    if (!$saveSetting(G2ML_UPDATE_ADMIN_SETTING, true)) // The switch did not save.
    {
        g2ml_updateAdminRouteWrite($copyRoot, G2ML_UPDATE_ADMIN_ROUTE_UPLOAD); // The marker goes back, so nothing is half switched on.
        return g2ml_updateRefusal('setting-write', 'The setting could not be saved, so the install button was not switched on.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'The install button is on for this copy. The GitHub upload now refuses to overwrite it.'); // Done.
}

// ============================================================================
// 🔑 The password, typed again
// ============================================================================

/**
 * The count of wrong passwords, per account. The file holds numbers and times
 * only, never a password.
 *
 * The keys are account numbers. PHP turns a key such as "12" into the whole
 * number 12, so a key is a whole number (or text if it was not a number).
 *
 * A file that is there but cannot be read (a link, too large, no permission) is
 * not the same as no file: taking it for empty would unlock everybody.
 *
 * @param  string $copyRoot
 * @return array<int|string, array{fails: int, until: int, last: int}>|null  Null when it cannot be read.
 */
function g2ml_updateAdminReauthRead(string $copyRoot): ?array
{
    $file = rtrim($copyRoot, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . G2ML_UPDATE_ADMIN_REAUTH_FILE; // The file.
    $kept = array(); // What is kept.

    clearstatcache(true, $file); // Its size now, not as remembered.

    if (is_link($file)) // Planted: not ours to read.
    {
        return null; // Not known.
    }

    if (!is_file($file)) // Nothing counted yet.
    {
        return $kept; // Nothing.
    }

    if ((int) @filesize($file) > G2ML_UPDATE_ADMIN_REAUTH_FILE_MAX_BYTES) // Too large to read.
    {
        return null; // Not known.
    }

    $text = @file_get_contents($file); // Read.

    if ($text === false) // Not allowed, or gone wrong.
    {
        return null; // Not known.
    }

    $decoded = json_decode($text, true); // As values.

    if (!is_array($decoded)) // Not JSON.
    {
        return $kept; // Nothing.
    }

    foreach ($decoded as $key => $row) // Each account.
    {
        if (is_array($row) && isset($row['fails'], $row['until']) && is_int($row['fails']) && is_int($row['until'])) // A good row.
        {
            $last = 0; // When the last wrong password was typed (0 when not recorded).

            if (isset($row['last']) && is_int($row['last'])) // Recorded.
            {
                $last = $row['last']; // Kept.
            }

            $kept[(string) $key] = array('fails' => $row['fails'], 'until' => $row['until'], 'last' => $last); // Kept.
        }
    }

    return $kept; // The counts.
}

/**
 * Write the counts. A row whose lock has ended and whose last wrong password
 * is G2ML_UPDATE_ADMIN_REAUTH_LOCK seconds old or more counts for nothing, so
 * it is left out. That keeps the file small.
 *
 * @param  string $copyRoot
 * @param  array  $counts
 * @param  int    $now
 * @return bool
 */
function g2ml_updateAdminReauthWrite(string $copyRoot, array $counts, int $now): bool
{
    $file = rtrim($copyRoot, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . G2ML_UPDATE_ADMIN_REAUTH_FILE; // The file.

    if (is_link($file) || is_dir($file)) // Never write through a link.
    {
        return false; // Refused.
    }

    foreach ($counts as $key => $row) // Each account.
    {
        if ($row['until'] <= $now && ($now - $row['last']) >= G2ML_UPDATE_ADMIN_REAUTH_LOCK) // No lock, and no recent slip.
        {
            unset($counts[$key]); // Left out.
        }
    }

    $json = json_encode($counts, JSON_UNESCAPED_SLASHES); // As text.

    if (!is_string($json)) // Could not be made.
    {
        return false; // Refused.
    }

    if (@file_put_contents($file, $json, LOCK_EX) === false) // Not written.
    {
        return false; // Refused.
    }

    @chmod($file, 0600); // Private.

    return true; // Written.
}

/**
 * Refuse because wrong passwords cannot be counted, and say so once in the
 * server log: otherwise nobody would know why every password is refused.
 *
 * @param  string $what  What could not be done, in plain words.
 * @return array{ok: bool, reason: string, wait: int}
 */
function g2ml_updateAdminReauthUnavailable(string $what): array
{
    g2ml_serverLog('[Go2My.Link] ERROR: the count of wrong passwords ' . $what . ' (_auth_keys/' . G2ML_UPDATE_ADMIN_REAUTH_FILE . '), so the password was not accepted.'); // One line.

    return array('ok' => false, 'reason' => 'unavailable', 'wait' => 0); // Refused.
}

/**
 * Check a password typed again. After G2ML_UPDATE_ADMIN_REAUTH_MAX wrong ones
 * the account is refused for G2ML_UPDATE_ADMIN_REAUTH_LOCK seconds, whatever
 * is typed, so a stolen sign-in cannot be used to guess the password. When the
 * counts cannot be written, the password is not looked at and the answer is
 * "no" (when unsure, change nothing).
 *
 * @param  string $copyRoot
 * @param  int    $userUID     The signed-in account.
 * @param  string $typed       What was typed.
 * @param  string $storedHash  The account's password hash.
 * @param  int    $now
 * @return array{ok: bool, reason: string, wait: int}  reason is '', 'empty', 'wrong', 'locked' or 'unavailable'.
 */
function g2ml_updateAdminReauth(string $copyRoot, int $userUID, #[\SensitiveParameter] string $typed, string $storedHash, int $now): array
{
    $lockFile = rtrim($copyRoot, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . G2ML_UPDATE_ADMIN_REAUTH_FILE . '.lock'; // Keeps two requests from counting at once.

    if (is_link($lockFile) || is_dir($lockFile)) // Never open through a link.
    {
        return g2ml_updateAdminReauthUnavailable('cannot be locked'); // Refused.
    }

    $handle = @fopen($lockFile, 'c'); // Open, or create it.

    if ($handle === false) // Could not be opened.
    {
        return g2ml_updateAdminReauthUnavailable('cannot be locked'); // When unsure, refuse.
    }

    if (!flock($handle, LOCK_EX)) // Wait for any other request to finish counting.
    {
        fclose($handle); // Let go.
        return g2ml_updateAdminReauthUnavailable('cannot be locked'); // Refused.
    }

    @chmod($lockFile, 0600); // Private.

    $answer = g2ml_updateAdminReauthCounted($copyRoot, $userUID, $typed, $storedHash, $now); // Read, check and write while holding the lock.

    flock($handle, LOCK_UN); // Release.
    fclose($handle); // Close.

    return $answer; // The result.
}

/**
 * The work of g2ml_updateAdminReauth(), done while its lock is held. Wrong
 * passwords older than G2ML_UPDATE_ADMIN_REAUTH_LOCK seconds are forgotten, so
 * a few slips over several days never add up to a lock.
 *
 * @param  string $copyRoot
 * @param  int    $userUID
 * @param  string $typed
 * @param  string $storedHash
 * @param  int    $now
 * @return array{ok: bool, reason: string, wait: int}
 */
function g2ml_updateAdminReauthCounted(string $copyRoot, int $userUID, #[\SensitiveParameter] string $typed, string $storedHash, int $now): array
{
    $counts = g2ml_updateAdminReauthRead($copyRoot); // What is counted.

    if ($counts === null) // Somebody may be locked, and it cannot be told who.
    {
        return g2ml_updateAdminReauthUnavailable('cannot be read'); // Refused.
    }

    $key    = (string) $userUID; // This account.
    $row    = array('fails' => 0, 'until' => 0, 'last' => 0); // Nothing yet.

    if (isset($counts[$key])) // Counted before.
    {
        $row = $counts[$key]; // What it was.
    }

    if ($row['until'] <= $now && $row['last'] > 0 && ($now - $row['last']) >= G2ML_UPDATE_ADMIN_REAUTH_LOCK) // Old slips.
    {
        $row['fails'] = 0; // Forgotten: only the last 15 minutes count.
    }

    if ($row['until'] > $now) // Locked.
    {
        return array('ok' => false, 'reason' => 'locked', 'wait' => $row['until'] - $now); // Refused without looking at the password.
    }

    if ($typed === '') // Nothing typed.
    {
        return array('ok' => false, 'reason' => 'empty', 'wait' => 0); // Refused, and not counted.
    }

    // Before the password is looked at: prove the count can be kept, by writing
    // it back as it is. Otherwise wrong guesses would go uncounted while the
    // right one was still accepted (#463).
    if (!g2ml_updateAdminReauthWrite($copyRoot, $counts, $now)) // It cannot be written.
    {
        return g2ml_updateAdminReauthUnavailable('cannot be written'); // Nothing is checked.
    }

    if ($storedHash !== '' && function_exists('g2ml_verifyPassword') && g2ml_verifyPassword($typed, $storedHash)) // Right.
    {
        if (isset($counts[$key])) // There was a count.
        {
            unset($counts[$key]); // Forgotten.

            if (!g2ml_updateAdminReauthWrite($copyRoot, $counts, $now)) // The password is right, so it still counts.
            {
                g2ml_serverLog('[Go2My.Link] ERROR: the count of wrong passwords cannot be written (_auth_keys/' . G2ML_UPDATE_ADMIN_REAUTH_FILE . '), so an earlier count was not cleared.'); // One line.
            }
        }

        return array('ok' => true, 'reason' => '', 'wait' => 0); // Proved.
    }

    $fails = $row['fails']; // Wrong ones so far.

    if ($row['until'] > 0) // A lock that has run out starts the count again.
    {
        $fails = 0; // Fresh.
    }

    $fails  = $fails + 1; // This one.
    $locked = 0; // Not locked yet.

    if ($fails >= G2ML_UPDATE_ADMIN_REAUTH_MAX) // Enough.
    {
        $locked = $now + G2ML_UPDATE_ADMIN_REAUTH_LOCK; // Locked.
    }

    $counts[$key] = array('fails' => $fails, 'until' => $locked, 'last' => $now); // Counted.

    if (!g2ml_updateAdminReauthWrite($copyRoot, $counts, $now)) // Not counted.
    {
        return g2ml_updateAdminReauthUnavailable('cannot be written'); // Never let a wrong password go uncounted.
    }

    return array('ok' => false, 'reason' => 'wrong', 'wait' => 0); // Wrong.
}

/**
 * g2ml_updateAdminReauth() with the account's hash read from the database.
 *
 * @param  string $copyRoot
 * @param  int    $userUID
 * @param  string $typed
 * @param  int    $now
 * @return array  As g2ml_updateAdminReauth().
 */
function g2ml_updateAdminReauthFromDatabase(string $copyRoot, int $userUID, #[\SensitiveParameter] string $typed, int $now): array
{
    $hash = ''; // None until read.

    if (function_exists('dbSelectOne')) // The database code is loaded.
    {
        $row = dbSelectOne('SELECT `passwordHash` FROM `tblUsers` WHERE `userUID` = ? LIMIT 1', 'i', array($userUID)); // The account.

        if (is_array($row) && isset($row['passwordHash']) && is_string($row['passwordHash'])) // Found.
        {
            $hash = $row['passwordHash']; // Its hash.
        }
    }

    return g2ml_updateAdminReauth($copyRoot, $userUID, $typed, $hash, $now); // Checked.
}

// ============================================================================
// 🔎 Check now, and what the daily check found
// ============================================================================

/**
 * Check for a newer release now, outside the daily timetable. At most once in
 * G2ML_UPDATE_ADMIN_CHECK_GAP seconds, so the button cannot be used to hammer
 * GitHub.
 *
 * @param  string        $copyRoot
 * @param  int           $now
 * @param  callable|null $fetcher  Tests only; the real one when null.
 * @param  array|null    $context  Tests only; this copy's own facts when null.
 * @return array  A result. data['answer'] is the answer kept (or null).
 */
function g2ml_updateAdminCheckNow(string $copyRoot, int $now, ?callable $fetcher = null, ?array $context = null): array
{
    $memory = g2ml_updateReadMemory($copyRoot); // What is kept.

    if ($memory['checkedAt'] > 0 && $memory['checkedAt'] <= $now && ($now - $memory['checkedAt']) < G2ML_UPDATE_ADMIN_CHECK_GAP) // Too soon.
    {
        $wait = G2ML_UPDATE_ADMIN_CHECK_GAP - ($now - $memory['checkedAt']); // Seconds to wait.

        return g2ml_updateResult(false, 'too-soon', 'The last check was a moment ago. Try again in ' . $wait . ' seconds.', array('wait' => $wait, 'answer' => $memory['result'])); // Refused.
    }

    $memory['nextAt'] = 0; // Due now.

    if (!g2ml_updateWriteMemory($copyRoot, $memory)) // The private file cannot be written.
    {
        return g2ml_updateResult(false, 'not-run', 'The answer cannot be kept (the private folder _auth_keys cannot be written to), so no check was made.', array('answer' => $memory['result'])); // Refused.
    }

    if (!g2ml_updateRunDailyCheck($copyRoot, $now, $fetcher, $context)) // Not run.
    {
        return g2ml_updateResult(false, 'not-run', 'The check did not run. It may be switched off in the credentials file, or its private file cannot be written.', array('answer' => g2ml_updateLastAnswer($copyRoot))); // Refused.
    }

    return g2ml_updateResult(true, '', 'The check ran.', array('answer' => g2ml_updateLastAnswer($copyRoot))); // Done.
}

/**
 * What the screen says about the newest release the daily check found, judged
 * by the one shared rule (g2ml_releaseMayBeOffered()) against what this copy
 * runs now.
 *
 * @param  string $copyRoot
 * @param  array  $context  Facts about this copy.
 * @return array{state: string, answer: array|null, checkedAt: int, reason: string}  state is 'never' (no check yet), 'none', 'found', 'refused' or 'failed'.
 */
function g2ml_updateAdminOffer(string $copyRoot, array $context): array
{
    $memory = g2ml_updateReadMemory($copyRoot); // What is kept.
    $answer = $memory['result']; // The last answer.
    $offer  = array('state' => 'never', 'answer' => null, 'checkedAt' => $memory['checkedAt'], 'reason' => ''); // No check yet.

    if (!is_array($answer)) // None kept.
    {
        return $offer; // Never.
    }

    $offer['answer'] = $answer; // Kept for the page.

    if ($answer['status'] === 'none') // Nothing newer.
    {
        $offer['state'] = 'none'; // None.
        return $offer; // Said.
    }

    if ($answer['status'] !== 'found') // Could not tell.
    {
        $offer['state'] = 'failed'; // Failed.
        return $offer; // Said.
    }

    $reason = g2ml_releaseMayBeOffered((string) $context['copyChannel'], (string) $answer['version'], $answer['build'], (string) $context['currentVersion'], $context['currentBuild']); // The one shared rule.

    if ($reason !== '') // Not for this copy now.
    {
        $offer['state']  = 'refused'; // Not offered.
        $offer['reason'] = $reason; // Why.
        return $offer; // Said.
    }

    $offer['state'] = 'found'; // Offered.

    return $offer; // Said.
}

// ============================================================================
// 📦 Prepare, install and roll back
// ============================================================================

/**
 * Prepare the release the daily check found (U6): download, unpack and
 * self-test it. The live site is not changed. A big download may take more
 * than one press: the answer is then 'download-incomplete'.
 *
 * @param  string        $copyRoot
 * @param  array         $context
 * @param  callable|null $fetcher      Tests only (manifest and signature).
 * @param  callable|null $fileFetcher  Tests only (the archive).
 * @return array  A result (U6's, or a refusal).
 */
function g2ml_updateAdminPrepare(string $copyRoot, array $context, ?callable $fetcher = null, ?callable $fileFetcher = null): array
{
    $offer = g2ml_updateAdminOffer($copyRoot, $context); // What the daily check found.

    if ($offer['state'] !== 'found' || !is_array($offer['answer'])) // Nothing to prepare.
    {
        return g2ml_updateRefusal('no-offer', 'There is no newer release to prepare. Use "Check now" first.'); // Refused.
    }

    if ($fetcher === null) // The real one.
    {
        $fetcher = 'g2ml_updateHttpFetch'; // By name.
    }

    if ($fileFetcher === null) // The real one.
    {
        $fileFetcher = 'g2ml_updateHttpDownload'; // By name.
    }

    return g2ml_updateStageRelease($offer['answer'], $copyRoot, $context, $fetcher, $fileFetcher); // U6's whole job.
}

/**
 * Install the prepared release (U7), only when the install button is allowed
 * on this copy. The prober and the pages come from here, never from a request.
 *
 * @param  string        $copyRoot
 * @param  array         $context
 * @param  bool          $settingOn  The install setting (g2ml_updateAdminSettingIsOn()).
 * @param  callable|null $prober     Tests only; the real page prober when null.
 * @param  array         $testOptions  Tests only: U7's 'rename' and 'afterStep'.
 * @return array  A result (U7's, or a refusal).
 */
function g2ml_updateAdminInstall(string $copyRoot, array $context, bool $settingOn, ?callable $prober = null, array $testOptions = array()): array
{
    $state = g2ml_updateAdminInstallState($copyRoot, $settingOn, (bool) $context['sodium']); // May the button work here?

    if (!$state['allowed']) // Off.
    {
        return g2ml_updateRefusal('install-off', 'The install button is off on this copy (' . $state['reason'] . '), so nothing was changed.'); // Refused.
    }

    if ($prober === null) // The real one.
    {
        $prober = 'g2ml_updateHttpProbe'; // By name.
    }

    return g2ml_updateSwitchToStaged($copyRoot, $context, $prober, g2ml_updateKeyPageUrls((string) $context['copyChannel']), $testOptions); // U7.
}

/**
 * Put the kept previous release back (U7). Files only; the database is never
 * rolled back. Allowed whenever there is a kept release, even if the install
 * button has since been switched off, because going back is the safe action.
 *
 * @param  string        $copyRoot
 * @param  array         $context
 * @param  callable|null $prober       Tests only.
 * @param  array         $testOptions  Tests only.
 * @return array  A result.
 */
function g2ml_updateAdminRollback(string $copyRoot, array $context, ?callable $prober = null, array $testOptions = array()): array
{
    if ($prober === null) // The real one.
    {
        $prober = 'g2ml_updateHttpProbe'; // By name.
    }

    return g2ml_updateRollback($copyRoot, $context, $prober, g2ml_updateKeyPageUrls((string) $context['copyChannel']), $testOptions); // U7.
}

/**
 * Delete a journal that U7 set aside, once a person has checked the folders.
 * Only a name U7 itself gave, and listed by U7, is accepted; the lock is
 * taken so that no install runs at the same moment.
 *
 * @param  string $copyRoot
 * @param  string $name  For example switch-damaged-20261215-101500-ab12.json.
 * @return array  A result.
 */
function g2ml_updateAdminDeleteJournal(string $copyRoot, string $name): array
{
    $paths = g2ml_switchPaths($copyRoot); // The places.

    if (!in_array($name, g2ml_switchDamagedJournals($paths), true)) // Not one U7 set aside.
    {
        return g2ml_updateRefusal('journal-unknown', 'That is not a journal the updater set aside, so nothing was deleted.'); // Refused.
    }

    $lock = g2ml_switchLockTake($paths); // No install at the same moment.

    if ($lock['handle'] === null) // Busy, or no work folder.
    {
        return g2ml_updateRefusal('busy', 'Another request is working on the updater\'s files. Try again in a few minutes.'); // Refused.
    }

    try // The lock is let go however this ends.
    {
        $file = $paths['work'] . DIRECTORY_SEPARATOR . $name; // Where it is.

        if (is_link($file) || !is_file($file)) // Not an ordinary file.
        {
            return g2ml_updateRefusal('journal-unknown', 'That journal is not an ordinary file, so nothing was deleted.'); // Refused.
        }

        if (!@unlink($file)) // Not deleted.
        {
            return g2ml_updateRefusal('journal-delete', 'The journal could not be deleted.'); // Refused.
        }
    }
    finally
    {
        g2ml_switchLockRelease($lock['handle']); // Let go.
    }

    return g2ml_updateResult(true, '', 'The journal was deleted. New updates may start again.'); // Done.
}

// ============================================================================
// 📧 Telling the global administrators
// ============================================================================

/**
 * The kinds of e-mail, and the words of each (English here; the same sentences
 * are in seed 131 so they can be translated).
 *
 * @return array<string, array<string, string>>  Kind => key => English.
 */
function g2ml_updateAdminEmailWords(): array
{
    return array( // Each kind.
        'prepared' => array(
            'updates.email_subject_prepared' => 'Go2My.Link ({copy} copy): a new release was prepared',
            'updates.email_heading_prepared' => 'A new release was prepared',
            'updates.email_line_prepared'    => 'On the {copy} copy, a global administrator prepared version {version} (build {build}). Nothing on that copy has changed yet.',
        ),
        'installed' => array(
            'updates.email_subject_installed' => 'Go2My.Link ({copy} copy): a new release was installed',
            'updates.email_heading_installed' => 'A new release was installed',
            'updates.email_line_installed'    => 'On the {copy} copy, a global administrator installed version {version} (build {build}) with the install button. The database has not been changed: its steps wait in the setup wizard.',
        ),
        'rolled-back' => array(
            'updates.email_subject_rolled_back' => 'Go2My.Link ({copy} copy): the site went back to the earlier version',
            'updates.email_heading_rolled_back' => 'The site went back to the earlier version',
            'updates.email_line_rolled_back'    => 'On the {copy} copy, a global administrator put version {version} (build {build}) back. The database was not changed.',
        ),
        'failed' => array(
            'updates.email_subject_failed' => 'Go2My.Link ({copy} copy): an update did not work',
            'updates.email_heading_failed' => 'An update did not work',
            'updates.email_line_failed'    => 'On the {copy} copy, the update screen tried to {action} and it did not work. The copy was left as it was, or put back. The reason given was: {reason}',
        ),
    ); // The words.
}

/**
 * The subject and template data of one e-mail. Nothing secret is ever in it.
 *
 * @param  string $kind   'prepared', 'installed', 'rolled-back' or 'failed'.
 * @param  array  $facts  'version', 'build', 'action', 'reason' and 'copy' (live, alpha, beta or release-candidate), all optional.
 * @return array{subject: string, data: array}|null  Null for an unknown kind.
 */
function g2ml_updateAdminEmailParts(string $kind, array $facts): ?array
{
    $all = g2ml_updateAdminEmailWords(); // Every kind.

    if (!isset($all[$kind])) // Unknown.
    {
        return null; // None.
    }

    $keys    = array_keys($all[$kind]); // Subject, heading, line.
    $replace = array('version' => '', 'build' => '', 'action' => '', 'reason' => '', 'copy' => ''); // What fills the gaps.

    foreach ($replace as $name => $empty) // Each gap.
    {
        if (isset($facts[$name]) && (is_string($facts[$name]) || is_int($facts[$name]))) // Given as text or number.
        {
            $replace[$name] = g2ml_updateAdminCleanText((string) $facts[$name], 160); // Cleaned.
        }
    }

    $words = array(); // The three sentences.

    foreach ($keys as $key) // Each.
    {
        $english = $all[$kind][$key]; // The English.
        $text    = $english; // Translated when it can be.

        if (function_exists('__')) // Translations are loaded.
        {
            $translated = __($key); // Ask for it.

            if ($translated !== $key && $translated !== '') // A real translation (the lookup always gives text).
            {
                $text = $translated; // Used.
            }
        }

        foreach ($replace as $name => $value) // Fill the gaps.
        {
            $text = str_replace('{' . $name . '}', $value, $text); // One gap.
        }

        $words[] = $text; // Kept.
    }

    $button = 'Open the Updates screen'; // The link's words.

    if (function_exists('__')) // Translations are loaded.
    {
        $translated = __('updates.email_button'); // Ask for it.

        if ($translated !== 'updates.email_button' && $translated !== '') // A real translation (the lookup always gives text).
        {
            $button = $translated; // Used.
        }
    }

    return array( // The e-mail.
        'subject' => $words[0], // The subject line.
        'data'    => array('mailHeading' => $words[1], 'mailLines' => array($words[2]), 'mailButton' => $button), // For the template.
    ); // The e-mail.
}

/**
 * E-mail every active global administrator. A failed send never stops the
 * work and is not raised as an error.
 *
 * @param  string        $kind        As g2ml_updateAdminEmailParts().
 * @param  array         $facts
 * @param  array|null    $recipients  Tests only: the addresses. The database is asked when null.
 * @param  callable|null $sender      Tests only: (string $to, string $subject, string $template, array $data): bool.
 * @return array{sent: int, failed: int}
 */
function g2ml_updateAdminNotify(string $kind, array $facts, ?array $recipients = null, ?callable $sender = null): array
{
    $count = array('sent' => 0, 'failed' => 0); // Nothing yet.

    if (!isset($facts['copy']) || !is_string($facts['copy']) || $facts['copy'] === '') // The caller did not say which copy.
    {
        $facts['copy'] = g2ml_updateAdminCopyName(); // This one.
    }

    $parts = g2ml_updateAdminEmailParts($kind, $facts); // The words.

    if ($parts === null) // Unknown kind.
    {
        return $count; // Nothing sent.
    }

    if ($recipients === null) // Ask the database.
    {
        $recipients = array(); // None yet.

        if (function_exists('dbSelect') && function_exists('g2ml_effectiveRoleSQL')) // The database code is loaded.
        {
            $rows = dbSelect('SELECT `u`.`email` FROM `tblUsers` AS `u` WHERE ' . g2ml_effectiveRoleSQL('u') . " = 'GlobalAdmin' AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 ORDER BY `u`.`userUID` LIMIT 20", '', array()); // Active, unsuspended global administrators (20 at the most).

            if (is_array($rows)) // The query worked.
            {
                foreach ($rows as $row) // Each.
                {
                    if (isset($row['email']) && is_string($row['email'])) // An address.
                    {
                        $recipients[] = $row['email']; // Kept.
                    }
                }
            }
        }
    }

    if ($sender === null) // The real one.
    {
        if (!function_exists('g2ml_sendEmail')) // No mail code.
        {
            return $count; // Nothing sent.
        }

        $sender = function (string $to, string $subject, string $template, array $data): bool // The site's mailer.
        {
            return g2ml_sendEmail($to, $subject, $template, $data); // Sent.
        };
    }

    foreach ($recipients as $address) // One e-mail each, so no address is shown to the others.
    {
        $worked = false; // Until it goes.

        try // A mail fault never stops an update.
        {
            $worked = $sender((string) $address, $parts['subject'], 'update_event', $parts['data']); // Sent.
        }
        catch (Throwable $problem) // Anything at all.
        {
            $worked = false; // Not sent.
        }

        if ($worked) // Accepted.
        {
            $count['sent'] = $count['sent'] + 1; // One more.
        }
        else
        {
            $count['failed'] = $count['failed'] + 1; // One more.
        }
    }

    return $count; // What happened.
}

/**
 * Record what happened in the log file and, for the main events, e-mail the
 * global administrators. The activity log is written by the page.
 *
 * @param  string $copyRoot
 * @param  string $event    'checked', 'prepared', 'prepare-failed', 'installed', 'install-failed', 'rolled-back', 'rollback-failed', 'route-on', 'route-off', 'journal-deleted' or 'refused'.
 * @param  int    $userUID
 * @param  array  $facts    'version', 'build', 'reason', 'text' and 'copy' (optional).
 * @param  bool   $email    Whether the administrators are e-mailed.
 * @param  bool   $afterPage  When true, the e-mail is kept until the dashboard's front controller has sent the page (g2ml_sendPendingUpdateNotices()), so the escape hatch code is on the screen before any mail delay.
 * @return void
 */
function g2ml_updateAdminReport(string $copyRoot, string $event, int $userUID, array $facts, bool $email = true, bool $afterPage = false): void
{
    $text = ''; // The log line's words.

    foreach (array('version', 'build', 'reason', 'text') as $name) // The facts worth a line.
    {
        if (isset($facts[$name]) && (is_string($facts[$name]) || is_int($facts[$name])) && (string) $facts[$name] !== '') // Given.
        {
            $text = $text . $name . '=' . g2ml_updateAdminCleanText((string) $facts[$name], 160) . ' '; // Added.
        }
    }

    g2ml_updateAdminLog($copyRoot, $event, trim($text), $userUID); // The log file.

    if (!$email) // Not for this event.
    {
        return; // Done.
    }

    $kind = ''; // The e-mail's kind.

    if ($event === 'prepared' || $event === 'installed' || $event === 'rolled-back') // The good ones.
    {
        $kind = $event; // Same name.
    }
    elseif ($event === 'prepare-failed' || $event === 'install-failed' || $event === 'rollback-failed') // The failures.
    {
        $kind = 'failed'; // One kind.
        $facts['action'] = str_replace('-failed', '', $event); // What was tried.
    }

    if ($kind === '') // Not an event that is e-mailed.
    {
        return; // Done.
    }

    if ($afterPage) // The page goes first.
    {
        // Kept for the front controller's last step. NOT register_shutdown_function():
        // such a function runs after the database connection has been closed, so the
        // addresses could not be read and nothing was ever sent (#460).
        $GLOBALS['_g2ml_update_mail'] = array('kind' => $kind, 'facts' => $facts); // Sent by g2ml_sendPendingUpdateNotices().

        return; // Queued.
    }

    g2ml_updateAdminNotify($kind, $facts); // Sent.
}

/**
 * Send the e-mail g2ml_updateAdminReport() kept for after the page, if any. The
 * dashboard's front controller calls this as its last step, while the database
 * connection is still open (#460).
 *
 * @return void
 */
function g2ml_sendPendingUpdateNotices(): void
{
    if (!isset($GLOBALS['_g2ml_update_mail'])) // Nothing waiting.
    {
        return; // Done.
    }

    $waiting = $GLOBALS['_g2ml_update_mail']; // Taken once.
    unset($GLOBALS['_g2ml_update_mail']); // Never sent twice.
    ignore_user_abort(true); // Send it even if the person leaves.

    if (session_status() === PHP_SESSION_ACTIVE) // The next click need not wait.
    {
        session_write_close(); // Saved and let go.
    }

    while (ob_get_level() > 0 && @ob_end_flush()) // Send every buffer on its way to the browser.
    {
        continue; // Until none is left.
    }

    flush(); // Push it out.

    // The two functions that let the browser go now (PHP-FPM and LiteSpeed).
    if (function_exists('fastcgi_finish_request')) // PHP-FPM.
    {
        fastcgi_finish_request(); // Done with the browser.
    }
    elseif (function_exists('litespeed_finish_request')) // LiteSpeed.
    {
        litespeed_finish_request(); // Done with the browser.
    }

    try // A mail or database fault must not add an error to the finished page.
    {
        g2ml_updateAdminNotify($waiting['kind'], $waiting['facts']); // Sent.
    }
    catch (Throwable $problem) // Anything at all.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: the e-mail about an update could not be sent: ' . $problem->getMessage()); // Written down.
    }
}

/**
 * Which copy this is, in the words an e-mail uses: live, alpha, beta or
 * release-candidate.
 *
 * @return string
 */
function g2ml_updateAdminCopyName(): string
{
    if (function_exists('g2ml_testCopyName')) // The test-copy code is loaded.
    {
        $name = g2ml_testCopyName(); // Null on live.

        if (is_string($name) && $name !== '') // A test copy.
        {
            return g2ml_updateAdminCleanText($name, 40); // Its name.
        }
    }

    return 'live'; // The live copy, or nothing says otherwise.
}

// ============================================================================
// 🪟 The answer after an install or a rollback
// ============================================================================

/**
 * The card shown after an install or a rollback worked, as escaped HTML. It
 * uses only text and values passed in, and code that was loaded before the
 * swap, because the site's own files have just been replaced. The escape
 * hatch's address and one-time code are printed here, once: nothing keeps them.
 *
 * @param  string $kind      'installed' or 'rolled-back'.
 * @param  array  $data      What U7 answered ('hatch' and 'handOver' after an install).
 * @param  string $message   U7's words, already cleaned.
 * @param  array  $words     The plain words (the page reads them before the swap).
 * @param  string $adminBase The dashboard's address with no slash at the end.
 * @return string  Escaped HTML.
 */
function g2ml_updateAdminDoneHtml(string $kind, array $data, string $message, array $words, string $adminBase): string
{
    $heading = (string) $words['installed_heading']; // After an install.

    if ($kind === 'rolled-back') // After a rollback.
    {
        $heading = (string) $words['rolled_heading']; // The other heading.
    }

    $setupPath = '/setup/'; // The setup wizard, on the dashboard's address.

    if (isset($data['handOver']['setupPath']) && is_string($data['handOver']['setupPath']) && preg_match('#^/[a-z/]*$#D', $data['handOver']['setupPath']) === 1) // U7 named a plain path.
    {
        $setupPath = $data['handOver']['setupPath']; // Used.
    }

    $escape = function (string $text): string // Every printed value goes through this.
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); // Escaped.
    };

    $html = '<section class="card shadow-sm mb-4" aria-labelledby="updates-done-heading"><div class="card-body">'; // The card.
    $html = $html . '<h2 id="updates-done-heading" class="h5">' . $escape($heading) . '</h2>'; // Its heading.
    $html = $html . '<p>' . $escape($message) . '</p>'; // The version now in place.
    $html = $html . '<p>' . $escape((string) $words['database']) . '</p>'; // The database was not changed.

    if (isset($data['hatch']['code'], $data['hatch']['urlPath'], $data['hatch']['expires'])) // An install made an escape hatch.
    {
        $expires = gmdate('Y-m-d H:i', (int) $data['hatch']['expires']); // When it stops working.

        $html = $html . '<div class="border rounded p-3 mb-3" role="group" aria-labelledby="updates-hatch-heading">'; // The box.
        $html = $html . '<h3 id="updates-hatch-heading" class="h6">' . $escape((string) $words['hatch_heading']) . '</h3>'; // Its heading.
        $html = $html . '<p>' . $escape((string) $words['hatch_intro']) . '</p>'; // What it is and that it is shown once.
        $html = $html . '<dl class="row mb-2">'; // The two values.
        $html = $html . '<dt class="col-sm-4">' . $escape((string) $words['hatch_address']) . '</dt>'; // The label.
        $html = $html . '<dd class="col-sm-8"><code>' . $escape($adminBase . (string) $data['hatch']['urlPath']) . '</code></dd>'; // The address.
        $html = $html . '<dt class="col-sm-4">' . $escape((string) $words['hatch_code']) . '</dt>'; // The label.
        $html = $html . '<dd class="col-sm-8"><code>' . $escape((string) $data['hatch']['code']) . '</code></dd>'; // The code, shown once.
        $html = $html . '</dl>'; // End of the values.
        $html = $html . '<p class="small mb-0">' . $escape(str_replace('{time}', $expires, (string) $words['hatch_expires'])) . '</p>'; // When it stops.
        $html = $html . '</div>'; // End of the box.
        $html = $html . '<p class="small">' . $escape((string) $words['previous']) . '</p>'; // The earlier version is kept.
    }

    $html = $html . '<p class="mb-0"><a class="btn btn-primary me-2" href="' . $escape($setupPath) . '">' . $escape((string) $words['wizard']) . '</a>'; // To the wizard.
    $html = $html . '<a class="btn btn-outline-secondary" href="/staff/updates">' . $escape((string) $words['back']) . '</a></p>'; // Back to this screen.
    $html = $html . '</div></section>'; // End of the card.

    return $html; // The card.
}
