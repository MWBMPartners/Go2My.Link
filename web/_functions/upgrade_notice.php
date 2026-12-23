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
 * 🔔 Go2My.Link — Saying that database upgrade steps are waiting (#383, W9)
 * ============================================================================
 *
 * After new files are uploaded, some database changes may be waiting. They
 * never run by themselves, not even the ones that only add things
 * (docs/decisions/D-129-add-only-changes-wait-for-an-administrator.md). This
 * file only SAYS that they are waiting, in two places:
 *
 *   - a banner on the dashboard, shown to global administrators;
 *   - one row a day in the error log for each copy of the site.
 *
 * The answer comes from the same plan the setup wizard shows
 * (setup/plan_engine.php), so the two agree. Making the plan only reads.
 *
 * The daily check keeps a small private file, web/_auth_keys/.upgrade_check,
 * so that almost every request does no more than read it. A new upload changes
 * what the file should say, so the check then runs again the same day.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #383 (W9)
 * ============================================================================
 */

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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php'; // Which copy this is.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().

/** The name of the daily check's private file, in web/_auth_keys. */
const G2ML_UPGRADE_CHECK_FILE = '.upgrade_check';

/**
 * How many database steps this copy could run or record now. It only reads.
 *
 * The count is the one the wizard's upgrade screen works from: steps already
 * applied are left out, and so are steps this copy may not run (a test copy
 * leaves those to the live site).
 *
 * @param  mysqli $db          The site's open database connection (utf8mb4).
 * @param  string $copyRoot    The copy's top folder.
 * @param  string $environment The environment (g2ml_getEnvironment()).
 * @return int|null            The number, or null when it could not be told.
 */
function g2ml_upgradeNoticeCount(mysqli $db, string $copyRoot, string $environment): ?int
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'plan_engine.php'; // Loaded only when a count is wanted.

    $options = array('maintenanceConfirmed' => true); // Count pause-needing steps as ordinary ones, as the wizard's screen does.

    if (g2ml_isTestEnvironment($environment)) // A test copy, perhaps known only by its address.
    {
        $options['copyChannel'] = $environment; // The engine then holds to the add-only rule.
    }

    try
    {
        // The plan engine changes several settings of the connection it is given
        // (#399). This is the page's own connection, so every one is noted first
        // and put back: otherwise later text could be stored in the database's
        // default character set, losing emoji and non-Latin letters.
        $before = null; // The connection's own settings.
        $read   = $db->query(
            'SELECT @@SESSION.character_set_client AS `client`, @@SESSION.character_set_connection AS `connection`, '
            . '@@SESSION.character_set_results AS `results`, @@SESSION.collation_connection AS `collation`, '
            . '@@SESSION.time_zone AS `zone`, @@SESSION.foreign_key_checks AS `checks`, @@SESSION.sql_mode AS `mode`'
        ); // Read them.

        if ($read instanceof mysqli_result) // Answered.
        {
            $before = $read->fetch_assoc(); // The one row.
            $read->free(); // Done with it.
        }

        if (!is_array($before)) // They could not be put back, so do not change them.
        {
            return null; // Cannot tell.
        }

        try
        {
            $plan = g2ml_planBuild($db, $copyRoot, 'upgrade', $options); // Reads only.
        }
        finally
        {
            $restore = $db->prepare(
                'SET SESSION character_set_client = ?, character_set_connection = ?, character_set_results = ?, '
                . 'collation_connection = ?, time_zone = ?, foreign_key_checks = ?, sql_mode = ?'
            ); // Put the page's settings back; the collation comes after its character set.

            if ($restore !== false) // Ready.
            {
                $checks = (int) $before['checks']; // This one is a number.
                $restore->bind_param('sssssis', $before['client'], $before['connection'], $before['results'], $before['collation'], $before['zone'], $checks, $before['mode']); // The noted values.
                $restore->execute(); // Set them.
                $restore->close(); // Done.
            }
        }
    }
    catch (\Throwable $problem) // A notice must never break a page.
    {
        g2ml_serverLog('[Go2My.Link] WARNING: the check for waiting upgrade steps failed: ' . $problem->getMessage()); // Said in the server's log.

        return null; // Cannot tell.
    }

    if ($plan['ok'] !== true) // Refused (for example an install not finished) or unreadable.
    {
        return null; // Cannot tell.
    }

    $count = 0; // None so far.

    foreach ($plan['items'] as $item) // Each step.
    {
        if ($item['infoOnly'] === true) // Run by a person on purpose, never by the wizard.
        {
            continue; // Not counted.
        }

        if (in_array($item['action'], array('skip', 'report-changed', 'waits-for-live', 'blocked'), true)) // Nothing to do on this copy.
        {
            continue; // Not counted.
        }

        $count = $count + 1; // One waiting.
    }

    return $count; // The number.
}

/**
 * The banner's HTML for a number of waiting steps. Empty when none wait.
 *
 * Each sentence has its English here too, because the seed that holds the
 * words (130) may itself be one of the waiting steps.
 *
 * @param  int $count How many steps wait.
 * @return string     Escaped HTML.
 */
function g2ml_upgradeNoticeHtml(int $count): string
{
    if ($count < 1) // Nothing waits.
    {
        return ''; // No banner.
    }

    $words = array( // Key => the English shown when no translation is stored.
        'upgrade_notice.title' => 'Database upgrade steps are waiting',
        'upgrade_notice.body'  => 'Steps waiting: {count}. Some new features and words may be missing until they have run. Nothing runs by itself.',
        'upgrade_notice.link'  => 'Open the setup wizard',
    );

    foreach ($words as $key => $english) // Each sentence.
    {
        if (function_exists('__')) // Translations are loaded.
        {
            $translated = __($key); // Ask for it.

            if ($translated !== $key && $translated !== '') // A real translation.
            {
                $words[$key] = $translated; // Use it.
            }
        }

        $words[$key] = htmlspecialchars(str_replace('{count}', (string) $count, $words[$key]), ENT_QUOTES, 'UTF-8'); // Fill the number and make it safe.
    }

    return '<section class="container mt-3" aria-labelledby="g2ml-upgrade-notice">' // A named region.
        . '<div class="alert alert-warning mb-0" role="status">' // Bootstrap's warning colours; a polite status, not an interruption.
        . '<p class="fw-bold mb-1" id="g2ml-upgrade-notice">' . $words['upgrade_notice.title'] . '</p>' // Its name (not a heading, so the page's h1 stays first).
        . '<p class="mb-1">' . $words['upgrade_notice.body'] . '</p>' // What it means.
        . '<p class="mb-0"><a class="alert-link" href="/setup/">' . $words['upgrade_notice.link'] . '</a></p>' // Where to go.
        . '</div></section>'; // The end.
}

/**
 * The banner for the person looking at the dashboard now: only a signed-in
 * global administrator sees it, and only while steps wait.
 *
 * @return string Escaped HTML, or ''.
 */
function g2ml_upgradeNoticeBanner(): string
{
    if (!function_exists('getCurrentUser') || !function_exists('hasMinimumRole') || !function_exists('getDB') || !defined('G2ML_ROOT')) // Not the running application.
    {
        return ''; // No banner.
    }

    $user = getCurrentUser(); // Who is signed in.

    if ($user === null || !hasMinimumRole((string) $user['role'], 'GlobalAdmin')) // Nobody, or not a global administrator.
    {
        return ''; // No banner.
    }

    $db = getDB(); // The site's connection.

    if ($db === null) // No database.
    {
        return ''; // No banner.
    }

    $count = g2ml_upgradeNoticeCount($db, G2ML_ROOT, g2ml_getEnvironment()); // Ask the plan.

    if ($count === null) // Cannot tell.
    {
        return ''; // Say nothing rather than guess.
    }

    return g2ml_upgradeNoticeHtml($count); // The banner, if any.
}

/**
 * What the daily check's file should say now: today's date and a mark of the
 * code that is here, so that an upload on the same day is checked again.
 *
 * @param  string $copyRoot The copy's top folder.
 * @param  int    $now      The time, as Unix seconds.
 * @return string
 */
function g2ml_upgradeCheckStamp(string $copyRoot, int $now): string
{
    $parts = array(); // What identifies the code.

    foreach (array('_sql' . DIRECTORY_SEPARATOR . 'steps.json', '.g2ml-build') as $name) // The list of steps and the upload's own note.
    {
        $path = $copyRoot . DIRECTORY_SEPARATOR . $name; // Where it is.

        if (is_file($path)) // Present.
        {
            $parts[] = filesize($path) . ':' . filemtime($path); // Its size and time.
        }
    }

    return gmdate('Y-m-d', $now) . ' ' . hash('sha256', implode('|', $parts)); // One line.
}

/**
 * Whether the daily check still has to run. It only looks at files, so a
 * request can ask this before it connects to the database.
 *
 * @param  string $copyRoot The copy's top folder.
 * @param  int    $now      The time, as Unix seconds.
 * @return bool             False when it has run, or could not be noted.
 */
function g2ml_upgradeCheckIsDue(string $copyRoot, int $now): bool
{
    $folder = $copyRoot . DIRECTORY_SEPARATOR . '_auth_keys'; // The private folder.

    if (!is_dir($folder)) // Nowhere to note it.
    {
        return false; // Not due.
    }

    $file = $folder . DIRECTORY_SEPARATOR . G2ML_UPGRADE_CHECK_FILE; // The note.

    if (is_file($file) && @file_get_contents($file) === g2ml_upgradeCheckStamp($copyRoot, $now)) // Checked already.
    {
        return false; // Not due.
    }

    if (!is_writable($folder) || (is_file($file) && !is_writable($file))) // It could not be noted.
    {
        return false; // Not due, or every request would repeat the work.
    }

    return true; // Due.
}

/**
 * Write one error-log row a day while upgrade steps are waiting, for each copy.
 *
 * Called on each main-site and dashboard request (page_init.php). Almost every
 * call ends after reading the private file. The file is written BEFORE the plan
 * is made, so only one request does the work, and if it cannot be written the
 * work is not done at all (otherwise every request would repeat it).
 *
 * @param  mysqli|null $db          The site's connection.
 * @param  string      $copyRoot    The copy's top folder.
 * @param  string      $environment The environment.
 * @param  int         $now         The time, as Unix seconds.
 * @return bool                     True when a row was written.
 */
function g2ml_upgradeReportWaiting(?mysqli $db, string $copyRoot, string $environment, int $now): bool
{
    if ($db === null || !g2ml_upgradeCheckIsDue($copyRoot, $now)) // Nothing to check with, or nothing to do.
    {
        return false; // Not done.
    }

    $file  = $copyRoot . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . G2ML_UPGRADE_CHECK_FILE; // The note.
    $stamp = g2ml_upgradeCheckStamp($copyRoot, $now); // What it should say.

    if (@file_put_contents($file, $stamp, LOCK_EX) === false) // Note it first.
    {
        return false; // Not done.
    }

    $count = g2ml_upgradeNoticeCount($db, $copyRoot, $environment); // Ask the plan.

    if ($count === null || $count < 1) // Nothing to report.
    {
        return false; // No row.
    }

    $channel = g2ml_copyChannel($copyRoot); // Which copy, by its folder and marker.

    if (g2ml_isTestEnvironment($environment)) // A test copy known by its address.
    {
        $channel = $environment; // Name it.
    }

    $title  = 'Database upgrade steps are waiting (copy: ' . $channel . ')'; // One title for each copy.
    $recent = dbSelectOne(
        'SELECT `errorUID` FROM `tblErrorLog` WHERE `createdAt` >= ? AND `errorTitle` = ? LIMIT 1',
        'ss',
        array(gmdate('Y-m-d', $now) . ' 00:00:00', $title)
    ); // Said today already? The database session runs in UTC.

    if ($recent !== null) // A row, or the log could not be read.
    {
        return false; // No second row.
    }

    g2ml_logError(
        'warning',
        null,
        $title,
        'Steps waiting: ' . $count . '. They do not run by themselves. A global administrator runs them in the setup wizard at /setup/ on the dashboard.'
    ); // The day's row.

    return true; // Written.
}
