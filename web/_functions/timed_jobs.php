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
 * ⏰ Go2My.Link — Timed jobs: the token, the record of runs, and the staff
 *    screen's changes (#178, owner decision D-008)
 * ============================================================================
 *
 * The timed jobs (account erasure and the clean-up of old records) run when
 * something visits the secret address https://admin.go2my.link/cron with the
 * right token. D-008: a global administrator chooses what does that visiting:
 * a DreamHost Panel timer, a GitHub scheduled task, or an outside web timer.
 *
 * This file holds what the address (web/Go2My.Link/_admin/public_html/cron.php)
 * and the staff screen (pages/staff/timed-jobs/) both need:
 *
 *   - the token check. A token made on the staff screen is stored only as its
 *     SHA-256 hash (cron.dispatch_token_hash), so a copy of the database does
 *     not give the token away and the screen can show it only once. A token
 *     set by hand the older way (cron.dispatch_token, encrypted) still works
 *     until a token is made on the screen, which clears it;
 *   - the record of runs (tblScheduledJobRuns): when, started by what, which
 *     jobs, the result and counts only. It never holds personal details, so a
 *     run's record can be kept for 180 days and shown on the screen;
 *   - the changes the screen makes. Each one is written to the activity log
 *     with the staff member's account, whatever the logging setting or the
 *     staff member's tracking preference says (see activity_logger.php).
 *
 * The functions that change settings must only be called after the caller has
 * checked that the signed-in person is a GlobalAdmin. None of them checks
 * that itself.
 *
 * Dependencies: cron.php (loaded below), and when called: db_query.php,
 * settings.php, activity_logger.php, security.php (g2ml_generateToken).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @version    1.0.0
 * @since      #178
 *
 * 📖 References:
 *     - SHA-256 in PHP:  https://www.php.net/manual/en/function.hash.php
 *     - hash_equals():   https://www.php.net/manual/en/function.hash-equals.php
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

// The role that counts now, not just the stored one (#382)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php';

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'cron.php';

/**
 * The three things that can start the timed jobs (D-008), in the order the
 * staff screen lists them. Each is also the value of ?via= that its
 * instructions put on the address, so a run's record says what started it.
 */
const G2ML_TIMED_JOBS_METHODS = ['dreamhost', 'github', 'webcron'];

/**
 * The request header that carries the token. PHP reads it as
 * $_SERVER['HTTP_X_G2ML_CRON_TOKEN'] (see g2ml_cronReadPresentedToken()).
 */
const G2ML_TIMED_JOBS_TOKEN_HEADER = 'X-G2ML-Cron-Token';

/**
 * The secret address on the live site. Only the live copy, on its live
 * address, runs jobs (#158), so every method's instructions use this one.
 * It is the clean address of web/Go2My.Link/_admin/public_html/cron.php.
 */
const G2ML_TIMED_JOBS_ADDRESS = 'https://admin.go2my.link/cron';

/**
 * How long a run's record is kept, in days.
 */
const G2ML_TIMED_JOBS_KEEP_RUN_DAYS = 180;

/**
 * The period settings shown on the staff screen. Each one is shown only when
 * its row exists in tblSettings, so a setting added by another piece of work
 * appears on the screen as soon as its seed has been applied, with no change
 * here. The two gdpr.org_choice_* settings belong to #247 (D-040, D-047); their
 * limits match the ones that code applies when it reads them.
 *
 * Each entry: the smallest and largest value accepted, the value used when the
 * setting cannot be read, the unit ('hours', 'days', 'months' or 'years'), and the English label
 * and help (translation keys timed_jobs.period_<name>_label and _help, where
 * <name> is the setting name after its first dot).
 */
const G2ML_TIMED_JOBS_PERIODS = [
    'cron.stale_warning_hours' => [
        'min' => 1, 'max' => 168, 'default' => 3, 'unit' => 'hours',
        'labelKey' => 'timed_jobs.period_stale_warning_hours_label',
        'label'    => 'Warn when no run has been recorded for this many hours',
        'helpKey'  => 'timed_jobs.period_stale_warning_hours_help',
        'help'     => 'With an hourly timer, 3 allows for one or two late or missed runs. From 1 to 168 hours.',
    ],
    'gdpr.org_choice_wait_days' => [
        'min' => 1, 'max' => 365, 'default' => 30, 'unit' => 'days',
        'labelKey' => 'timed_jobs.period_org_choice_wait_days_label',
        'label'    => 'Days a person has to answer the e-mailed question about their organisation',
        'helpKey'  => 'timed_jobs.period_org_choice_wait_days_help',
        'help'     => 'When the only member of an organisation is erased, they are asked by e-mail what should happen to it. With no answer by then, its details are removed. From 1 to 365 days.',
    ],
    'gdpr.org_choice_send_retry_days' => [
        'min' => 1, 'max' => 90, 'default' => 7, 'unit' => 'days',
        'labelKey' => 'timed_jobs.period_org_choice_send_retry_days_label',
        'label'    => 'Days to keep trying to send that question when it cannot be e-mailed',
        'helpKey'  => 'timed_jobs.period_org_choice_send_retry_days_help',
        'help'     => 'After this the account is erased anyway and the question counts as unanswered. From 1 to 90 days.',
    ],
    // #346, D-062: 0 means never, which is also used when it cannot be read.
    'retention.error_log_days' => [
        'min' => 0, 'max' => G2ML_RETENTION_MAX_DAYS, 'default' => 0, 'unit' => 'days', // Limits and unit.
        'labelKey' => 'timed_jobs.period_error_log_days_label', // The label's key.
        'label'    => 'Days to keep fault records', // The label in English.
        'helpKey'  => 'timed_jobs.period_error_log_days_help', // The help's key.
        'help'     => 'The clean-up of old records deletes fault records older than this. What is deleted cannot be brought back. 0 means never. From 0 to 3650 days.', // The help in English.
    ],
    // #346, D-062: 0 means never, which is also used when it cannot be read.
    'retention.dead_invitation_days' => [
        'min' => 0, 'max' => G2ML_RETENTION_MAX_DAYS, 'default' => 0, 'unit' => 'days', // Limits and unit.
        'labelKey' => 'timed_jobs.period_dead_invitation_days_label', // The label's key.
        'label'    => 'Days to keep an invitation that was not accepted, after it expires', // The label in English.
        'helpKey'  => 'timed_jobs.period_dead_invitation_days_help', // The help's key.
        'help'     => 'The clean-up of old records deletes expired and cancelled invitations this many days after their expiry date; the date of cancelling is not recorded. Accepted ones are kept. What is deleted cannot be brought back. 0 means never. From 0 to 3650 days.', // The help in English.
    ],
    // #346, D-062: 0 means never, which is also used when it cannot be read.
    'retention.consent_record_years' => [
        'min' => 0, 'max' => G2ML_RETENTION_MAX_YEARS, 'default' => 0, 'unit' => 'years', // Limits and unit.
        'labelKey' => 'timed_jobs.period_consent_record_years_label', // The label's key.
        'label'    => 'Years to keep records of cookie choices', // The label in English.
        'helpKey'  => 'timed_jobs.period_consent_record_years_help', // The help's key.
        'help'     => 'The clean-up of old records deletes a record of a cookie choice older than this, even when it is the person\'s most recent choice. What is deleted cannot be brought back. 0 means never. From 0 to 100 years.', // The help in English.
    ],
    // #352, D-073: 0 means never, which is also used when it cannot be read.
    'retention.contact_message_months' => [ // The setting.
        'min' => 0, 'max' => G2ML_RETENTION_MAX_MONTHS, 'default' => 0, 'unit' => 'months', // Limits and unit.
        'labelKey' => 'timed_jobs.period_contact_message_months_label', // The label's key.
        'label'    => 'Months to keep saved contact form messages', // The label in English.
        'helpKey'  => 'timed_jobs.period_contact_message_months_help', // The help's key.
        'help'     => 'The clean-up of old records deletes saved contact form messages older than this, whether or not they are marked handled. The copy sent by e-mail is not affected. What is deleted cannot be brought back. 0 means never. From 0 to 1200 months.', // The help in English.
    ],
];

// The periods above after which the clean-up of old records deletes records.
const G2ML_TIMED_JOBS_DELETION_PERIODS = [
    'retention.error_log_days',       // Fault records.
    'retention.dead_invitation_days', // Invitations that were not accepted.
    'retention.consent_record_years', // Records of cookie choices.
    'retention.contact_message_months', // Saved contact form messages (#352).
];

/**
 * The HTTP status the address answers with when a run reported a problem
 * (#342). Every timer method treats it as a failure ("curl -f" does too). It
 * is 409 (the request cannot be finished as things stand) rather than a 500-
 * range number because curl's --retry repeats those, which would run the jobs
 * again straight away and could not help.
 */
const G2ML_TIMED_JOBS_PROBLEM_STATUS = 409; // Conflict.

/**
 * The setting holding when the global administrators were last e-mailed about
 * a problem (UTC), and the shortest time between two such e-mails.
 */
const G2ML_TIMED_JOBS_EMAIL_SETTING       = 'cron.problem_email_sent_at'; // Its setting name.
const G2ML_TIMED_JOBS_EMAIL_GAP_SECONDS   = 86400; // One day.

// ============================================================================
// 🗣️ Wording
// ============================================================================

/**
 * One piece of the staff screen's wording: the translation when there is one,
 * otherwise the English given. NOT escaped: escape it where it is printed.
 *
 * @param  string                $key
 * @param  string                $english
 * @param  array<string, string> $replacements  Values for {name} placeholders.
 * @return string
 */
function g2ml_timedJobsText(string $key, string $english, array $replacements = []): string
{
    if (function_exists('__'))
    {
        $translated = __($key, $replacements);

        // Use the translation when one exists; the key coming back unchanged means there is none.
        if ($translated !== $key)
        {
            return $translated;
        }
    }

    // No translation: fill the {name} placeholders in the English wording.
    foreach ($replacements as $name => $value)
    {
        $english = str_replace('{' . $name . '}', $value, $english);
    }

    return $english;
}

// ============================================================================
// 🔑 The token (PURE helpers)
// ============================================================================

/**
 * PURE — the form a token is stored in: its SHA-256 hash, 64 lower-case
 * hexadecimal characters. A token is 64 random hexadecimal characters (256
 * bits), far too many to guess, so a fast hash is enough here; a slow
 * password hash is for guessable passwords.
 *
 * @param  string $token
 * @return string
 */
function g2ml_timedJobsHashToken(string $token): string
{
    return hash('sha256', $token);
}

/**
 * PURE — whether the token a caller sent is the right one.
 *
 * When a hash has been stored (a token made on the staff screen), only it is
 * used, and a token set by hand the older way is ignored. A stored hash that
 * is not 64 hexadecimal characters refuses everyone rather than falling back.
 * Without a stored hash, the older token is checked by g2ml_cronVerifyToken(),
 * which refuses a missing one and one shorter than 32 characters.
 *
 * @param  string|null $providedToken  What the caller sent.
 * @param  mixed       $storedHash     getSetting('cron.dispatch_token_hash').
 * @param  mixed       $legacyToken    getSetting('cron.dispatch_token').
 * @return bool
 */
function g2ml_timedJobsTokenMatches(?string $providedToken, mixed $storedHash, mixed $legacyToken): bool
{
    if (is_string($storedHash) && $storedHash !== '')
    {
        if (preg_match('/^[0-9a-f]{64}$/', $storedHash) !== 1)
        {
            return false;
        }

        // A token that is missing or shorter than 32 characters can never match.
        if (!is_string($providedToken) || strlen($providedToken) < 32)
        {
            return false;
        }

        // Compare the hash of the token sent with the stored hash.
        return hash_equals($storedHash, g2ml_timedJobsHashToken($providedToken));
    }

    // No stored hash and the older token is not text: nothing can match.
    if (!is_string($legacyToken))
    {
        return false;
    }

    return g2ml_cronVerifyToken($providedToken, $legacyToken);
}

/**
 * PURE — which kind of token is in place.
 *
 * @param  mixed $storedHash   getSetting('cron.dispatch_token_hash').
 * @param  mixed $legacyToken  getSetting('cron.dispatch_token').
 * @return string              'screen' (made on the staff screen), 'legacy'
 *                             (set by hand the older way) or 'none'.
 */
function g2ml_timedJobsTokenState(mixed $storedHash, mixed $legacyToken): string
{
    if (is_string($storedHash) && $storedHash !== '')
    {
        return 'screen';
    }

    // No stored hash, but a hand-set token of at least 32 characters is in place.
    if (is_string($legacyToken) && strlen($legacyToken) >= 32)
    {
        return 'legacy';
    }

    return 'none';
}

/**
 * PURE — what started a run, from the ?via= value its instructions add to
 * the address. Anything else, or nothing, is 'unspecified'. This is only a
 * label for the record: the token is what lets a call in.
 *
 * @param  mixed $rawSource  $_GET['via'] or an equivalent test value.
 * @return string            'dreamhost', 'github', 'webcron' or 'unspecified'.
 */
function g2ml_timedJobsNormaliseSource(mixed $rawSource): string
{
    if (is_string($rawSource) && in_array($rawSource, G2ML_TIMED_JOBS_METHODS, true))
    {
        return $rawSource;
    }

    return 'unspecified';
}

// ============================================================================
// 📋 The record of runs
// ============================================================================

/**
 * PURE — the one-word result of a run, from the report g2ml_cronRunJobs()
 * returns (or a 'skipped' report when another run held the lock).
 *
 * 'error' when a job reports an error of its own (for example the account
 * recorded as carrying out erasures is not set) or failed to erase a request;
 * 'partial' when a job stopped because its time ran out; otherwise 'ok'.
 *
 * @param  array $report
 * @return string  'ok', 'partial', 'error' or 'skipped'.
 */
function g2ml_timedJobsRunResult(array $report): string
{
    if (isset($report['status'])) // The report carries a status.
    {
        $reportStatus = $report['status']; // Use it.
    }
    else // No status in the report.
    {
        $reportStatus = ''; // Counts as not skipped.
    }

    // Another run held the lock, so this one was skipped.
    if ($reportStatus === 'skipped')
    {
        return 'skipped';
    }

    if (isset($report['jobs'])) // The report lists its jobs.
    {
        $jobs = $report['jobs']; // Use that list.
    }
    else // No job list in the report.
    {
        $jobs = []; // An empty list.
    }

    // A job list that is not a list cannot be read, so the run counts as an error.
    if (!is_array($jobs))
    {
        return 'error';
    }

    // Any job with a problem makes the whole run an error.
    if (count(g2ml_timedJobsProblemJobs($report)) > 0)
    {
        return 'error'; // A problem outranks running out of time.
    }

    if (isset($report['partial']) && $report['partial'] === true) // A job stopped early.
    {
        return 'partial'; // Say so.
    }

    return 'ok'; // Nothing wrong.
}

/**
 * PURE — the names of the jobs in a run report that had a problem: an error of
 * their own, or something they failed to do. Names only, never counts or
 * request numbers.
 *
 * @param  array $report  From g2ml_cronRunJobs().
 * @return array<int, string>  For example ['deletion'].
 */
function g2ml_timedJobsProblemJobs(array $report): array
{
    // A report with no list of jobs names none.
    if (!isset($report['jobs']) || !is_array($report['jobs']))
    {
        return []; // Nothing to name.
    }

    // The names found.
    $names = [];

    // Look at each job's report.
    foreach ($report['jobs'] as $jobName => $jobReport)
    {
        // Anything that is not a report is ignored.
        if (!is_array($jobReport))
        {
            continue; // Next job.
        }

        // The job said what went wrong.
        if (isset($jobReport['error']))
        {
            $names[] = (string) $jobName; // Name it.
            continue; // Next job.
        }

        // Or it counted things it could not do.
        if (isset($jobReport['failed']) && is_int($jobReport['failed']) && $jobReport['failed'] > 0)
        {
            $names[] = (string) $jobName; // Name it.
        }
    }

    // The jobs with a problem.
    return $names;
}

// ============================================================================
// 📧 Telling the global administrators about a problem (#342)
// ============================================================================

/**
 * E-mail every active global administrator that a timed run had a problem, at
 * most once in G2ML_TIMED_JOBS_EMAIL_GAP_SECONDS. The e-mail names the jobs
 * only: no request numbers and nobody's details.
 *
 * The turn to send is claimed with one UPDATE, so two runs cannot both send.
 * When no e-mail at all could be sent, the claim is given back, so the next run
 * tries again.
 *
 * @param  array<int, string> $problemJobs   From g2ml_timedJobsProblemJobs().
 * @param  bool               $actorProblem  Erasure has no usable recorded account.
 * @return string  'sent', 'already_sent' (one went within the gap), 'unavailable'
 *                 (e-mail or the record of it cannot be used), 'no_recipient'
 *                 or 'send_failed'.
 */
function g2ml_timedJobsEmailProblem(array $problemJobs, bool $actorProblem): string
{
    // Without the e-mail code nothing can be sent.
    if (!function_exists('g2ml_sendEmail'))
    {
        return 'unavailable'; // Nothing to do.
    }

    // The time of this claim, and the latest earlier time that allows one.
    $now    = gmdate('Y-m-d H:i:s');
    $cutoff = gmdate('Y-m-d H:i:s', time() - G2ML_TIMED_JOBS_EMAIL_GAP_SECONDS); // One gap before now.

    // Make the row if the seed has not been applied; an existing one is kept.
    dbInsert(
        "INSERT IGNORE INTO `tblSettings` (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `isSensitive`) VALUES (?, 'System', NULL, NULL, 0)", // Only adds a missing row.
        's', // One text value.
        [G2ML_TIMED_JOBS_EMAIL_SETTING] // The setting.
    );

    // Claim the turn: one row changes only when the last e-mail is old enough.
    $claimed = dbUpdate(
        "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ? AND `settingScope` = 'System' AND `settingScopeRef` IS NULL " // Writes the time of this claim,
        . "AND (`settingValue` IS NULL OR `settingValue` = '' OR `settingValue` <= ?)", // only over an empty or old one.
        'sss', // Three text values.
        [$now, G2ML_TIMED_JOBS_EMAIL_SETTING, $cutoff] // In the order of the places.
    );

    // The database could not be written.
    if ($claimed === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_timedJobsEmailProblem — could not record the e-mail, so none was sent.'); // Say so.
        return 'unavailable'; // Better none than one on every run.
    }

    // No row changed: one went recently.
    if ($claimed !== 1)
    {
        return 'already_sent'; // Wait.
    }

    // How many e-mails the mail system accepted.
    $sent = 0;
    // What to answer when none is sent.
    $answer = 'no_recipient';

    // The claim is given back if nothing goes, even when sending throws.
    try
    {
        // The global administrators who can still sign in (20 at the most).
        $administrators = dbSelect(
            'SELECT `u`.`email` FROM `tblUsers` AS `u` WHERE ' . g2ml_effectiveRoleSQL('u') . " = 'GlobalAdmin' AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 ORDER BY `u`.`userUID` LIMIT 20", // Active, unsuspended global administrators whose grant still stands (#382).
            '', // No values to bind.
            []
        );

        // false means the query failed; there is then nobody to send to.
        if (is_array($administrators))
        {
            // The words, the same for everyone.
            $subject = g2ml_timedJobsText('timed_jobs.email_subject', 'Go2My.Link: a timed job reported a problem');
            $data    = g2ml_timedJobsProblemEmailData($problemJobs, $actorProblem); // The sentences.

            // One e-mail each, so no address is shown to the others.
            foreach ($administrators as $administrator)
            {
                // There is somebody to send to.
                $answer = 'send_failed';

                // Count the ones accepted.
                if (g2ml_sendEmail((string) $administrator['email'], $subject, 'timed_jobs_problem', $data))
                {
                    $sent = $sent + 1; // One more.
                }
            }
        }
    }
    finally
    {
        // None went: give the turn back so the next run tries again.
        if ($sent === 0)
        {
            dbUpdate(
                "UPDATE `tblSettings` SET `settingValue` = NULL WHERE `settingID` = ? AND `settingScope` = 'System' AND `settingScopeRef` IS NULL AND `settingValue` = ?", // Empty the claim made above, and only that one.
                'ss', // Two text values.
                [G2ML_TIMED_JOBS_EMAIL_SETTING, $now] // The setting and this claim.
            );
        }
    }

    // At least one went: keep the claim.
    if ($sent > 0)
    {
        return 'sent'; // Done for today.
    }

    // Say so where the server's errors go.
    g2ml_serverLog('[Go2My.Link] ERROR: g2ml_timedJobsEmailProblem — no global administrator could be e-mailed about a timed job problem.');

    return $answer; // Why nothing went.
}

/**
 * The words of the problem e-mail, for its template
 * (_includes/email_templates/timed_jobs_problem.php). Not escaped: the
 * template escapes them.
 *
 * @param  array<int, string> $problemJobs   From g2ml_timedJobsProblemJobs().
 * @param  bool               $actorProblem  Erasure has no usable recorded account.
 * @return array{mailHeading: string, mailLines: array<int, string>, mailButton: string}
 */
function g2ml_timedJobsProblemEmailData(array $problemJobs, bool $actorProblem): array
{
    // Each job in ordinary words.
    $jobWords = [
        'deletion'  => g2ml_timedJobsText('timed_jobs.email_job_deletion', 'account erasure'), // Erasure.
        'retention' => g2ml_timedJobsText('timed_jobs.email_job_retention', 'clean-up of old records'), // Clean-up.
    ];

    // The words for the jobs that had a problem.
    $named = [];

    // Take each in turn.
    foreach ($problemJobs as $jobName)
    {
        // A job added later is named as the code names it.
        if (isset($jobWords[$jobName]))
        {
            $named[] = $jobWords[$jobName]; // The ordinary words.
        }
        else // No ordinary words for it.
        {
            $named[] = $jobName; // The code's name.
        }
    }

    // What happened.
    $lines = [
        g2ml_timedJobsText('timed_jobs.email_intro', 'A timed run reported a problem with: {jobs}.', ['jobs' => implode(', ', $named)]), // Which jobs.
    ];

    // The one problem with a known cure.
    if ($actorProblem)
    {
        $lines[] = g2ml_timedJobsText('timed_jobs.email_actor', 'No further account is being erased: the account recorded as carrying out erasures is missing or not active. Record an active account on the Timed Jobs page.'); // What to do about it.
    }

    // How often this arrives.
    $lines[] = g2ml_timedJobsText('timed_jobs.email_once', 'This e-mail is sent at most once a day. The Timed Jobs page lists every run.');

    return [ // What the template shows.
        'mailHeading' => g2ml_timedJobsText('timed_jobs.email_heading', 'A timed job needs attention'), // Heading.
        'mailLines'   => $lines, // Sentences.
        'mailButton'  => g2ml_timedJobsText('timed_jobs.email_button', 'Open the Timed Jobs page'), // Link words.
    ];
}

/**
 * PURE — the part of a job report that is kept in a run's record and sent back
 * to the caller of the address: numbers, yes/no values and short words only. A list (such as the request numbers a
 * report-only erasure run would have carried out) is replaced by how many
 * items it held, so neither ever points at a person. Works on any shape
 * of report, so jobs added later are recorded without a change here.
 *
 * @param  array $report  A job report, or the 'jobs' part of a run report.
 * @param  int   $depth   How deep the walk is; reports nest only a few levels.
 * @return array
 */
function g2ml_timedJobsRunSummary(array $report, int $depth = 0): array
{
    $summary = [];

    // Go through each item of the report.
    foreach ($report as $key => $value)
    {
        if (is_array($value))
        {
            if (array_is_list($value))
            {
                $summary[$key . 'Count'] = count($value);
            }
            elseif ($depth < 4)
            {
                $summary[$key] = g2ml_timedJobsRunSummary($value, $depth + 1);
            }

            // A list or nested group has been dealt with: go on to the next item.
            continue;
        }

        // Numbers, yes/no values and nothing are kept as they are.
        if (is_int($value) || is_bool($value) || is_float($value) || $value === null)
        {
            $summary[$key] = $value;
            continue;
        }

        // Text is cut to 40 characters.
        if (is_string($value))
        {
            $summary[$key] = mb_substr($value, 0, 40, 'UTF-8');
        }
    }

    return $summary;
}

/**
 * Write one run's record, then remove records older than
 * G2ML_TIMED_JOBS_KEEP_RUN_DAYS (at most 500 at a time).
 *
 * @param  string $startedAt      'Y-m-d H:i:s', UTC.
 * @param  string $jobName        'deletion', 'retention' or 'all'.
 * @param  string $triggerSource  From g2ml_timedJobsNormaliseSource().
 * @param  string $runResult      From g2ml_timedJobsRunResult().
 * @param  array  $summary        From g2ml_timedJobsRunSummary().
 * @param  int    $elapsedMs      How long the run took, in milliseconds.
 * @return bool                   True when the record was written.
 */
function g2ml_timedJobsRecordRun(string $startedAt, string $jobName, string $triggerSource, string $runResult, array $summary, int $elapsedMs): bool
{
    $summaryJson = json_encode($summary, JSON_INVALID_UTF8_SUBSTITUTE);

    // A summary that cannot be encoded as JSON is stored as nothing.
    if ($summaryJson === false)
    {
        $summaryJson = null;
    }

    // A negative time cannot be stored, so it becomes zero.
    if ($elapsedMs < 0)
    {
        $elapsedMs = 0;
    }

    // Write this run's record.
    $inserted = dbInsert(
        'INSERT INTO `tblScheduledJobRuns` (`startedAt`, `elapsedMs`, `jobName`, `triggerSource`, `runResult`, `summary`) '
        . 'VALUES (?, ?, ?, ?, ?, ?)',
        'sissss',
        [$startedAt, $elapsedMs, $jobName, $triggerSource, $runResult, $summaryJson]
    );

    // The record could not be written: log it and report failure.
    if ($inserted === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_timedJobsRecordRun — the run could not be recorded. Has migration 051 been applied?');
        return false;
    }

    // Remove up to 500 records older than the keep period.
    $pruned = dbDelete(
        'DELETE FROM `tblScheduledJobRuns` WHERE `startedAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY) LIMIT 500',
        'i',
        [G2ML_TIMED_JOBS_KEEP_RUN_DAYS]
    );

    // A failed clean-up is only logged; the run's own record was written.
    if ($pruned === false)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: g2ml_timedJobsRecordRun — old run records could not be removed.');
    }

    return true;
}

/**
 * The most recent run records, newest first.
 *
 * @param  int $limit  From 1 to 50.
 * @return array|false Rows of {runUID, startedAt, elapsedMs, jobName,
 *                     triggerSource, runResult, summary}, or false when the
 *                     table cannot be read (for example before migration 051).
 */
function g2ml_timedJobsRecentRuns(int $limit): array|false
{
    $limit = g2ml_cronClampInt($limit, 1, 50, 10);

    return dbSelect(
        'SELECT `runUID`, `startedAt`, `elapsedMs`, `jobName`, `triggerSource`, `runResult`, `summary` '
        . 'FROM `tblScheduledJobRuns` ORDER BY `startedAt` DESC, `runUID` DESC LIMIT ?',
        'i',
        [$limit]
    );
}

/**
 * PURE — whether the timed jobs look healthy, for the staff screen's warning.
 *
 * @param  bool        $jobsOn        cron.enabled is on.
 * @param  string|null $lastRunAt     The newest record's startedAt (UTC), or null.
 * @param  string|null $lastResult    The newest record's runResult, or null.
 * @param  int         $warningHours  cron.stale_warning_hours, already clamped.
 * @param  int         $now           The current time (Unix seconds).
 * @return string  'off' (switched off), 'never' (no run recorded), 'stale'
 *                 (none for $warningHours hours), 'error' (the newest run
 *                 reported an error) or 'ok'.
 */
function g2ml_timedJobsHealth(bool $jobsOn, ?string $lastRunAt, ?string $lastResult, int $warningHours, int $now): string
{
    if (!$jobsOn)
    {
        return 'off';
    }

    // No run recorded at all.
    if ($lastRunAt === null || $lastRunAt === '')
    {
        return 'never';
    }

    // Read the last run time as UTC.
    $lastRunTime = strtotime($lastRunAt . ' UTC');

    // A time that cannot be read, or one older than the warning period, is stale.
    if ($lastRunTime === false || $lastRunTime < $now - ($warningHours * 3600))
    {
        return 'stale';
    }

    // The newest run reported an error.
    if ($lastResult === 'error')
    {
        return 'error';
    }

    return 'ok';
}

/**
 * The warning period in hours: cron.stale_warning_hours, kept within its
 * limits.
 *
 * @return int
 */
function g2ml_timedJobsWarningHours(): int
{
    $definition = G2ML_TIMED_JOBS_PERIODS['cron.stale_warning_hours'];

    return g2ml_cronClampInt(
        getSetting('cron.stale_warning_hours', $definition['default']),
        $definition['min'],
        $definition['max'],
        $definition['default']
    );
}

// ============================================================================
// ✏️ The staff screen's changes (GlobalAdmin only — the caller checks)
// ============================================================================

/**
 * The switches the staff screen can change, by the name its forms send. Each
 * names its setting and the value it sets. 'token_create' and
 * 'token_remove' are handled separately, as they are not one setting.
 *
 * @return array<string, array{setting: string, value: bool}>
 */
function g2ml_timedJobsSwitches(): array
{
    return [
        'jobs_on'          => ['setting' => 'cron.enabled', 'value' => true],
        'jobs_off'         => ['setting' => 'cron.enabled', 'value' => false],
        'retention_on'     => ['setting' => 'retention.enforcement_enabled', 'value' => true],
        'retention_off'    => ['setting' => 'retention.enforcement_enabled', 'value' => false],
        'deletion_on'      => ['setting' => 'gdpr.deletion_job_enabled', 'value' => true],
        'deletion_off'     => ['setting' => 'gdpr.deletion_job_enabled', 'value' => false],
        'deletion_live'    => ['setting' => 'gdpr.deletion_job_dry_run', 'value' => false],
        'deletion_dry_run' => ['setting' => 'gdpr.deletion_job_dry_run', 'value' => true],
    ];
}

/**
 * Every change name the staff screen's confirmation step knows.
 *
 * @return array<int, string>
 */
function g2ml_timedJobsChangeNames(): array
{
    $names   = array_keys(g2ml_timedJobsSwitches());
    $names[] = 'token_create';
    $names[] = 'token_remove';

    return $names;
}

/**
 * PURE — whether a change would let accounts really be erased, so the staff
 * member must tick "I understand" (and, except when changing the account
 * itself, an active account must be recorded as carrying it out). True for:
 * choosing to really erase; switching account erasure on while report-only is
 * already off; switching timed jobs on while account erasure is on and
 * report-only is off; and, while all three already allow real erasure, making a
 * new token (timer calls are accepted again) or changing the recorded account.
 *
 * @param  string $change           A name from g2ml_timedJobsChangeNames(), or
 *                                  'actor_change' (the recorded account).
 * @param  bool   $deletionEnabled  Account erasure is switched on now.
 * @param  bool   $deletionLive     Report-only is switched off now.
 * @param  bool   $jobsOn           Timed jobs are switched on now.
 * @return bool
 */
function g2ml_timedJobsAllowsRealErasure(string $change, bool $deletionEnabled, bool $deletionLive, bool $jobsOn): bool
{
    if ($change === 'deletion_live')
    {
        return true;
    }

    // Switching account erasure on needs the tick only when report-only is already off.
    if ($change === 'deletion_on')
    {
        return $deletionLive;
    }

    // Switching timed jobs on needs it only when erasure is on and not report-only.
    if ($change === 'jobs_on')
    {
        return ($deletionEnabled && $deletionLive);
    }

    // A new token or another recorded account can restart real erasure.
    if ($change === 'token_create' || $change === 'actor_change')
    {
        // Only when the three switches already allow real erasure.
        return ($jobsOn && $deletionEnabled && $deletionLive);
    }

    return false;
}

/**
 * g2ml_timedJobsAllowsRealErasure() for the switches as they are stored now.
 *
 * @param  string $change  As for g2ml_timedJobsAllowsRealErasure().
 * @return bool
 */
function g2ml_timedJobsChangeErasesNow(string $change): bool
{
    // Each switch is read the way the jobs themselves read it.
    return g2ml_timedJobsAllowsRealErasure(
        $change, // The change being asked for.
        getSetting('gdpr.deletion_job_enabled', false) === true, // Account erasure is on.
        getSetting('gdpr.deletion_job_dry_run', true) === false, // Report-only is off.
        getSetting('cron.enabled', false) === true // Timed jobs are on.
    );
}

/**
 * PURE — whether the recorded account may carry out erasures: it must exist and
 * be active.
 *
 * @param  array|null $actor  From g2ml_timedJobsActorAccount().
 * @return bool
 */
function g2ml_timedJobsActorUsable(?array $actor): bool
{
    // No account recorded, or the recorded one no longer exists.
    if ($actor === null)
    {
        return false; // Nothing can be recorded as carrying out an erasure.
    }

    return ($actor['isActive'] === 1); // A switched-off account does not count.
}

/**
 * The account recorded as carrying out automatic erasures
 * (gdpr.deletion_job_actor_uid), when it is a real account.
 *
 * @return array{userUID: int, email: string, isActive: int}|null
 */
function g2ml_timedJobsActorAccount(): ?array
{
    $setting = getSetting('gdpr.deletion_job_actor_uid', null);

    // The setting must hold a positive number.
    if (!is_numeric($setting) || (int) $setting <= 0)
    {
        return null;
    }

    // Look up the account that number points to.
    $row = dbSelectOne(
        'SELECT `userUID`, `email`, `isActive` FROM `tblUsers` WHERE `userUID` = ?',
        'i',
        [(int) $setting]
    );

    // No such account.
    if (!is_array($row))
    {
        return null;
    }

    return [
        'userUID'  => (int) $row['userUID'],
        'email'    => (string) $row['email'],
        'isActive' => (int) $row['isActive'],
    ];
}

/**
 * Whether the recorded account has an erasure request still waiting. Once it is
 * carried out, nobody else can be erased until another account is recorded.
 *
 * @param  int  $userUID  The recorded account.
 * @return bool           False also when the query fails.
 */
function g2ml_timedJobsActorErasurePending(int $userUID): bool
{
    // One waiting request is enough.
    $row = dbSelectOne(
        "SELECT `requestUID` FROM `tblDataDeletionRequests` WHERE `userUID` = ? AND `requestType` = 'deletion' AND `status` = 'pending' LIMIT 1", // A pending erasure request of this account.
        'i', // One whole number.
        [$userUID] // The account.
    );

    // A row means one is waiting.
    return is_array($row);
}

/**
 * PURE — whether a change is only the replacing of an existing token while the
 * recorded account cannot be used (#342). Real erasure refuses to run without a
 * usable account, so such a replacement starts nothing, and it must be
 * possible: it is how a leaked token is stopped.
 *
 * @param  string $change       A name from g2ml_timedJobsChangeNames().
 * @param  string $tokenState   From g2ml_timedJobsTokenState().
 * @param  bool   $actorUsable  From g2ml_timedJobsActorUsable().
 * @return bool
 */
function g2ml_timedJobsReplacementOnly(string $change, string $tokenState, bool $actorUsable): bool
{
    // A first token is not a replacement, and a usable account means erasure runs.
    return ($change === 'token_create' && $tokenState !== 'none' && !$actorUsable);
}

/**
 * Why a change that would let real erasure run must be refused, or ''.
 *
 * @param  string $change      A name from g2ml_timedJobsChangeNames().
 * @param  bool   $understood  The staff member ticked "I understand".
 * @return string              '', 'not_confirmed' or 'actor_missing'.
 */
function g2ml_timedJobsErasureRefusal(string $change, bool $understood): string
{
    // A change that cannot lead to real erasure needs neither check.
    if (!g2ml_timedJobsChangeErasesNow($change))
    {
        return ''; // Allowed.
    }

    // Replacing a token while nobody can be erased starts nothing (#342).
    $tokenState = g2ml_timedJobsTokenState(getSetting('cron.dispatch_token_hash', null), getSetting('cron.dispatch_token', null));

    if (g2ml_timedJobsReplacementOnly($change, $tokenState, g2ml_timedJobsActorUsable(g2ml_timedJobsActorAccount()))) // The account is read as the job needs it.
    {
        return ''; // Allowed without the tick or an account.
    }

    // The box must be ticked.
    if (!$understood)
    {
        return 'not_confirmed'; // Ask for the tick.
    }

    // The recorded account must exist and be active.
    if (!g2ml_timedJobsActorUsable(g2ml_timedJobsActorAccount()))
    {
        return 'actor_missing'; // Ask for an account first.
    }

    return ''; // Both checks passed.
}

/**
 * Say whether the clean-up, once on, would remove or delete anything from
 * activity records: either period is above 0 (#253, D-065). Read as the job
 * reads them (g2ml_cronRunRetentionJob()).
 *
 * @return bool
 */
function g2ml_timedJobsActivityCleanUpRemoves(): bool
{
    // Days before IP addresses and browser details are removed; 0 means never.
    $anonymiseDays = g2ml_cronClampInt(getSetting('retention.activity_log_anonymise_days', 0), 0, 3650, 0);

    // Days before whole records are deleted; 0 means never.
    $purgeDays = g2ml_cronClampInt(getSetting('retention.activity_log_purge_days', 0), 0, 3650, 0);

    // Either one is enough.
    return ($anonymiseDays > 0 || $purgeDays > 0);
}

/**
 * Say whether the clean-up, once on, would remove or delete anything for good:
 * from activity records, or old records after one of the periods of #346. It
 * then needs the "I understand" tick.
 *
 * @return bool
 */
function g2ml_timedJobsCleanUpRemoves(): bool
{
    // Activity records first.
    if (g2ml_timedJobsActivityCleanUpRemoves())
    {
        return true; // Something is removed from them.
    }

    // Then each period after which old records are deleted.
    foreach (G2ML_TIMED_JOBS_DELETION_PERIODS as $settingID)
    {
        // The largest value this period accepts.
        $largest = G2ML_TIMED_JOBS_PERIODS[$settingID]['max'];

        // Read as the job reads it; above 0 means records are deleted.
        if (g2ml_retentionPeriod(getSetting($settingID, 0), $largest) > 0)
        {
            return true; // One is enough.
        }
    }

    // Nothing is removed or deleted by age.
    return false;
}

/**
 * PURE — whether a new deletion period deletes records sooner than the old one:
 * a shorter period, or a number where there was "never" (0).
 *
 * @param  int $old  The period now; 0 means never.
 * @param  int $new  The period asked for; 0 means never.
 * @return bool
 */
function g2ml_timedJobsPeriodShortens(int $old, int $new): bool
{
    // "Never" deletes nothing, so it cannot be sooner.
    if ($new === 0)
    {
        return false; // Not sooner.
    }

    // Any number is sooner than "never".
    if ($old === 0)
    {
        return true; // Sooner.
    }

    // Otherwise a smaller number is sooner.
    return ($new < $old);
}

/**
 * Record a change made on the staff screen. Always kept (see
 * activity_logger.php). Never given a token or any part of one.
 *
 * @param  string $action      One of the timed_jobs_* actions.
 * @param  int    $staffUID    Who made the change.
 * @param  array  $details     What changed.
 * @return bool                Whether the record was written.
 */
function g2ml_timedJobsLog(string $action, int $staffUID, array $details): bool
{
    return logActivity($action, 'success', null, [
        'userUID' => $staffUID,
        'logData' => $details,
    ]);
}

/**
 * Make one of the switch changes, or make or remove the token.
 *
 * @param  string $change      A name from g2ml_timedJobsChangeNames().
 * @param  int    $staffUID    Who is making it.
 * @param  bool   $understood  The staff member ticked "I understand that this
 *                             erases accounts for good". Needed when the change
 *                             would let real erasure run
 *                             (g2ml_timedJobsAllowsRealErasure()), which also
 *                             needs an active recorded account. Also needed to
 *                             switch on a clean-up that would remove
 *                             information from activity records or delete old
 *                             records.
 * @return array{success: bool, errorCode: string, token: string|null, logged: bool}
 *         errorCode: '' on success, otherwise 'invalid', 'no_change',
 *         'not_confirmed', 'cleanup_not_confirmed', 'actor_missing',
 *         'save_failed',
 *         'token_create_failed' or 'token_remove_failed'. token: the new
 *         token, only from 'token_create', to be shown once and never stored.
 */
function g2ml_timedJobsApplyChange(string $change, int $staffUID, bool $understood = false): array
{
    $answer = ['success' => false, 'errorCode' => 'invalid', 'token' => null, 'logged' => false];

    if ($change === 'token_create')
    {
        return g2ml_timedJobsCreateToken($staffUID, $understood); // The tick is checked there.
    }

    // Removing the token has its own function.
    if ($change === 'token_remove')
    {
        return g2ml_timedJobsRemoveToken($staffUID);
    }

    // The switches that can be changed here.
    $switches = g2ml_timedJobsSwitches();

    // An unknown change name changes nothing.
    if (!isset($switches[$change]))
    {
        return $answer;
    }

    // Which setting this switch changes, and the value it would give it.
    $settingID = $switches[$change]['setting'];
    $newValue  = $switches[$change]['value'];

    // The dry-run setting is read the way the erasure job reads it: only the
    // exact value false means "really erase" (g2ml_cronDeletionMode()).
    if ($settingID === 'gdpr.deletion_job_dry_run')
    {
        $isLiveNow = (getSetting($settingID, true) === false);

        // The setting already has this value, so there is nothing to change.
        if ($isLiveNow === !$newValue)
        {
            $answer['errorCode'] = 'no_change';
            return $answer;
        }
    }
    elseif ((getSetting($settingID, false) === true) === $newValue)
    {
        $answer['errorCode'] = 'no_change';
        return $answer;
    }

    // The tick and an active recorded account, when real erasure would run.
    $refusal = g2ml_timedJobsErasureRefusal($change, $understood);

    if ($refusal !== '') // Something needed is missing.
    {
        $answer['errorCode'] = $refusal; // Say which.
        return $answer; // Nothing is changed.
    }

    // Switching on a clean-up that would take information out of activity
    // records needs the tick, checked here on the server (#253).
    if ($change === 'retention_on' && !$understood && g2ml_timedJobsCleanUpRemoves())
    {
        // Say which tick is missing.
        $answer['errorCode'] = 'cleanup_not_confirmed';

        // Nothing is changed.
        return $answer;
    }

    // Save the new value; a failure to save is reported.
    if (setSetting($settingID, $newValue, 'System') !== true)
    {
        $answer['errorCode'] = 'save_failed';
        return $answer;
    }

    // Report success and record the change in the log.
    $answer['success']   = true;
    $answer['errorCode'] = '';
    $answer['logged']    = g2ml_timedJobsLog('timed_jobs_switch_changed', $staffUID, [
        'change'  => $change,
        'setting' => $settingID,
        'value'   => $newValue,
    ]);

    return $answer;
}

/**
 * Make a new token, store only its hash, and clear any token set by hand the
 * older way. The previous token stops working at once.
 *
 * The older token is cleared FIRST, and always: if that fails, no new token is
 * made, so a token set by hand can never come back into use later.
 *
 * While timed jobs and real erasure are both on, a new token lets timer calls
 * erase again, so it needs the tick and an active recorded account. The one
 * exception is replacing an existing token while the recorded account cannot be
 * used, when nothing can be erased (g2ml_timedJobsReplacementOnly()).
 *
 * @param  int  $staffUID
 * @param  bool $understood  The staff member ticked "I understand".
 * @return array{success: bool, errorCode: string, token: string|null, logged: bool}
 *         errorCode: '', 'not_confirmed', 'actor_missing' or
 *         'token_create_failed'.
 */
function g2ml_timedJobsCreateToken(int $staffUID, bool $understood = false): array
{
    $answer   = ['success' => false, 'errorCode' => 'token_create_failed', 'token' => null, 'logged' => false];

    // Checked before anything is cleared, so a refusal changes nothing.
    $refusal = g2ml_timedJobsErasureRefusal('token_create', $understood);

    if ($refusal !== '') // Something needed is missing.
    {
        $answer['errorCode'] = $refusal; // Say which.
        return $answer; // The old token, if any, stays.
    }

    // Which kind of token is in place now, for the log.
    $replaced = g2ml_timedJobsTokenState(getSetting('cron.dispatch_token_hash', null), getSetting('cron.dispatch_token', null));

    // setSetting() keeps the older token's row marked as sensitive.
    if (setSetting('cron.dispatch_token', null, 'System') !== true)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_timedJobsCreateToken — the older hand-set token could not be cleared, so no new token was made.');
        return $answer;
    }

    // Make the new token and store only its hash.
    $token = g2ml_generateToken(32);

    // The hash could not be saved, so no new token was made.
    if (setSetting('cron.dispatch_token_hash', g2ml_timedJobsHashToken($token), 'System', null, false) !== true)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_timedJobsCreateToken — the new token could not be saved.');

        // The older token was in use and is now cleared: that is a change.
        if ($replaced === 'legacy')
        {
            g2ml_timedJobsLog('timed_jobs_token_removed', $staffUID, ['removed' => $replaced]);
        }

        // Report the failure: no new token was made.
        return $answer;
    }

    // A failure to record the time is only logged: the token itself works.
    if (setSetting('cron.dispatch_token_created_at', gmdate('Y-m-d H:i:s'), 'System') !== true)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: g2ml_timedJobsCreateToken — the token works, but when it was made could not be saved.');
    }

    // Report success, hand back the new token and record the change in the log.
    $answer['success']   = true;
    $answer['errorCode'] = '';
    $answer['token']     = $token;
    $answer['logged']    = g2ml_timedJobsLog('timed_jobs_token_created', $staffUID, ['replaced' => $replaced]);

    return $answer;
}

/**
 * Remove the token, both kinds. Every call to the address is refused until a
 * new one is made. Success is reported only when both settings were cleared.
 *
 * The older hand-set token is cleared first: while a token made on the screen
 * is still stored the older one is ignored, so a failure part of the way
 * through never brings an older token back into use.
 *
 * @param  int $staffUID
 * @return array{success: bool, errorCode: string, token: string|null, logged: bool}
 *         errorCode: '', 'no_change' or 'token_remove_failed'.
 */
function g2ml_timedJobsRemoveToken(int $staffUID): array
{
    $answer = ['success' => false, 'errorCode' => 'no_change', 'token' => null, 'logged' => false];
    $state  = g2ml_timedJobsTokenState(getSetting('cron.dispatch_token_hash', null), getSetting('cron.dispatch_token', null));

    // There is no token of either kind to remove.
    if ($state === 'none')
    {
        return $answer;
    }

    // Clear the older hand-set token first.
    if (setSetting('cron.dispatch_token', null, 'System') !== true)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_timedJobsRemoveToken — the older hand-set token could not be cleared. Nothing was removed.');
        $answer['errorCode'] = 'token_remove_failed';
        return $answer;
    }

    // Clear the hash of the token made on the staff screen.
    if (setSetting('cron.dispatch_token_hash', null, 'System') !== true)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_timedJobsRemoveToken — the token made on the staff screen could not be cleared.');

        // The older token was in use and is now cleared: that is a change.
        if ($state === 'legacy')
        {
            g2ml_timedJobsLog('timed_jobs_token_removed', $staffUID, ['removed' => $state]);
        }

        // Report the failure.
        $answer['errorCode'] = 'token_remove_failed';
        return $answer;
    }

    // Both tokens are cleared; clear the record of when the token was made too.
    setSetting('cron.dispatch_token_created_at', null, 'System');

    // Report success and record the removal in the log.
    $answer['success']   = true;
    $answer['errorCode'] = '';
    $answer['logged']    = g2ml_timedJobsLog('timed_jobs_token_removed', $staffUID, ['removed' => $state]);

    return $answer;
}

/**
 * Save which method starts the timed jobs (D-008). This only records the
 * choice, for the screen's instructions and warnings: the address itself
 * accepts the right token from any of them.
 *
 * @param  string $method    One of G2ML_TIMED_JOBS_METHODS.
 * @param  int    $staffUID
 * @return array{success: bool, errorCode: string, logged: bool}
 */
function g2ml_timedJobsSetMethod(string $method, int $staffUID): array
{
    $answer = ['success' => false, 'errorCode' => 'invalid', 'logged' => false];

    // Refuse a trigger method that is not on the list.
    if (!in_array($method, G2ML_TIMED_JOBS_METHODS, true))
    {
        return $answer;
    }

    // The method now in force, to see whether anything would change.
    $current = getSetting('cron.trigger_method', null);

    // It is already set to this method.
    if ($current === $method)
    {
        $answer['errorCode'] = 'no_change';
        return $answer;
    }

    // Save the new method; a failure to save is reported.
    if (setSetting('cron.trigger_method', $method, 'System') !== true)
    {
        $answer['errorCode'] = 'save_failed';
        return $answer;
    }

    // The old method for the log: empty when none was stored as text.
    $previous = '';

    // Keep the stored value only when it is text.
    if (is_string($current))
    {
        $previous = $current;
    }

    // Report success and record the change in the log.
    $answer['success']   = true;
    $answer['errorCode'] = '';
    $answer['logged']    = g2ml_timedJobsLog('timed_jobs_method_changed', $staffUID, ['from' => $previous, 'to' => $method]);

    return $answer;
}

/**
 * Set the account recorded as carrying out automatic erasures, by its e-mail
 * address. It must be an active account. A real erasure run refuses to start
 * without one (g2ml_cronRunDeletionJob()). While timed jobs and real erasure
 * are both on, changing it needs the "I understand" tick.
 *
 * @param  string $email
 * @param  int    $staffUID
 * @param  bool   $understood  The staff member ticked "I understand".
 * @return array{success: bool, errorCode: string, logged: bool}
 *         errorCode: 'not_found' (no active account has that address),
 *         'no_change', 'not_confirmed' or 'save_failed'.
 */
function g2ml_timedJobsSetActor(string $email, int $staffUID, bool $understood = false): array
{
    $answer = ['success' => false, 'errorCode' => 'not_found', 'logged' => false];
    $email  = trim($email);

    // An empty or over-long address cannot belong to an account.
    if ($email === '' || strlen($email) > 255)
    {
        return $answer;
    }

    // Look for an active account with this address.
    $row = dbSelectOne(
        'SELECT `userUID` FROM `tblUsers` WHERE `email` = ? AND `isActive` = 1 LIMIT 1',
        's',
        [$email]
    );

    // No active account has this address.
    if (!is_array($row))
    {
        return $answer;
    }

    // The account found, and the one recorded now.
    $userUID = (int) $row['userUID'];
    $current = getSetting('gdpr.deletion_job_actor_uid', null);

    // The recorded account is already this one.
    if (is_numeric($current) && (int) $current === $userUID)
    {
        $answer['errorCode'] = 'no_change';
        return $answer;
    }

    // The new account was found active above; only the tick is left to check.
    if (!$understood && g2ml_timedJobsChangeErasesNow('actor_change'))
    {
        $answer['errorCode'] = 'not_confirmed'; // Ask for the tick.
        return $answer; // The old account stays recorded.
    }

    // Save the new account; a failure to save is reported.
    if (setSetting('gdpr.deletion_job_actor_uid', $userUID, 'System') !== true)
    {
        $answer['errorCode'] = 'save_failed';
        return $answer;
    }

    // Report success and record the change in the log.
    $answer['success']   = true;
    $answer['errorCode'] = '';
    $answer['logged']    = g2ml_timedJobsLog('timed_jobs_actor_changed', $staffUID, ['actorUID' => $userUID]);

    return $answer;
}

/**
 * The period settings to show: those in G2ML_TIMED_JOBS_PERIODS whose row
 * exists, each with its current value kept within its limits.
 *
 * @return array<string, array{min: int, max: int, default: int, unit: string, labelKey: string, label: string, helpKey: string, help: string, value: int}>
 */
function g2ml_timedJobsAvailablePeriods(): array
{
    $available = [];

    // Go through each period setting that this screen can change.
    foreach (G2ML_TIMED_JOBS_PERIODS as $settingID => $definition)
    {
        $raw = getSetting($settingID, null);

        // A period that has no stored value is left out.
        if ($raw === null)
        {
            continue;
        }

        // Clamp the stored number to its allowed range and add it to the answer.
        $definition['value']    = g2ml_cronClampInt($raw, $definition['min'], $definition['max'], $definition['default']);
        $available[$settingID] = $definition;
    }

    return $available;
}

/**
 * PURE — read one posted period value. Only whole numbers written with digits
 * alone, within the limits, are accepted.
 *
 * @param  mixed $posted
 * @param  int   $min
 * @param  int   $max
 * @return int|null  The value, or null when it is not acceptable.
 */
function g2ml_timedJobsParsePeriod(mixed $posted, int $min, int $max): ?int
{
    if (!is_string($posted))
    {
        return null;
    }

    // Remove blank characters round the sent value.
    $posted = trim($posted);

    // Only one to six digits are accepted.
    if (preg_match('/^[0-9]{1,6}$/', $posted) !== 1)
    {
        return null;
    }

    // The sent text as a whole number.
    $value = (int) $posted;

    // A number outside the allowed range is refused.
    if ($value < $min || $value > $max)
    {
        return null;
    }

    return $value;
}

/**
 * Save the period settings sent from the staff screen. Nothing is saved when
 * any value is not acceptable, or when a confirmation is needed and missing.
 *
 * While the clean-up of old records is on, a change that makes it delete
 * records sooner (g2ml_timedJobsPeriodShortens()) needs the "I understand"
 * tick.
 *
 * @param  array $posted      $_POST['period'] — settingID => text.
 * @param  int   $staffUID
 * @param  bool  $understood  The staff member ticked "I understand".
 * @return array{success: bool, errorCode: string, field: string, logged: bool, values: array<string, int>, shortened: array<string, array{from: int, to: int}>}
 *         errorCode: 'invalid' (field names the setting), 'no_change',
 *         'periods_not_confirmed' or 'save_failed'. values and shortened are
 *         filled only for 'periods_not_confirmed': every period sent, and
 *         those that would delete sooner.
 */
function g2ml_timedJobsSetPeriods(array $posted, int $staffUID, bool $understood = false): array
{
    $answer    = ['success' => false, 'errorCode' => 'no_change', 'field' => '', 'logged' => false, 'values' => [], 'shortened' => []];
    $changes   = [];
    $values    = []; // Every period sent, as numbers.
    $shortened = []; // Those that would delete records sooner.

    foreach (g2ml_timedJobsAvailablePeriods() as $settingID => $definition)
    {
        if (isset($posted[$settingID])) // This period was sent in the form.
        {
            $postedPeriod = $posted[$settingID]; // Use what was sent.
        }
        else // Not sent.
        {
            $postedPeriod = null; // The parser treats it as invalid.
        }
        $value = g2ml_timedJobsParsePeriod($postedPeriod, $definition['min'], $definition['max']);

        // A period that cannot be read as a number in its range stops the whole save.
        if ($value === null)
        {
            $answer['errorCode'] = 'invalid';
            $answer['field']     = $settingID;
            return $answer;
        }

        $values[$settingID] = $value; // Kept for a confirmation step.

        // Note the periods whose value differs from the stored one.
        if ($value !== $definition['value'])
        {
            $changes[$settingID] = $value;
        }

        // Only a deletion period can make records go sooner.
        if (in_array($settingID, G2ML_TIMED_JOBS_DELETION_PERIODS, true) && g2ml_timedJobsPeriodShortens($definition['value'], $value))
        {
            $shortened[$settingID] = ['from' => $definition['value'], 'to' => $value]; // Old and new.
        }
    }

    // Nothing differs from what is stored, so nothing is saved.
    if (count($changes) === 0)
    {
        return $answer;
    }

    // While the clean-up is on, deleting sooner needs the tick.
    if (!$understood && count($shortened) > 0 && getSetting('retention.enforcement_enabled', false) === true)
    {
        $answer['errorCode'] = 'periods_not_confirmed'; // Ask for it.
        $answer['values']    = $values; // To send again.
        $answer['shortened'] = $shortened; // To show.
        return $answer; // Nothing is saved.
    }

    // Save every changed period; the first failure stops the save and is reported.
    foreach ($changes as $settingID => $value)
    {
        if (setSetting($settingID, $value, 'System') !== true)
        {
            $answer['errorCode'] = 'save_failed';
            $answer['field']     = $settingID;
            return $answer;
        }
    }

    // Report success and record the changes in the log.
    $answer['success']   = true;
    $answer['errorCode'] = '';
    $answer['logged']    = g2ml_timedJobsLog('timed_jobs_periods_changed', $staffUID, ['changes' => $changes]);

    return $answer;
}
