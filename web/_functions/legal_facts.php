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
 * Go2My.Link — The facts behind the Privacy Policy's retention wording (#253)
 * ============================================================================
 *
 * The Privacy Policy used to have "90 days" typed into it, and promised things
 * the clean-up never did. These functions read the SAME settings the clean-up
 * job reads (web/_functions/cron.php), so the page and the job cannot
 * disagree, and pick the wording that is true for those settings.
 *
 * Only g2ml_privacyRetentionFacts() reads settings. The others work from what
 * they are given, so every choice can be tested without a database.
 *
 * ALL OF THE WORDING NEEDS THE OWNER'S LEGAL REVIEW (decision D-014).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #253
 * ============================================================================
 */

// The path of the file the web server was asked for; empty when there is none.
$g2mlGuardScriptPath = '';

// isset() checks the entry exists before it is read.
if (isset($_SERVER['SCRIPT_FILENAME']))
{
    // Keep it as text.
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME'];
}

// Somebody opening this file directly is sent to the home page. Real, resolved
// paths are compared (#198): https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    // Redirect to the main site.
    header('Location: https://go2my.link');
    // Stop here.
    exit;
}

// The guard variable is no longer needed.
unset($g2mlGuardScriptPath);

// The timed jobs' own functions: how the numbers, the token, the erasure mode
// and the recorded account are read. It loads cron.php too.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'timed_jobs.php';

/**
 * Read the settings that decide what is removed or deleted, and when.
 *
 * @return array{enforcementOn: bool, timerOn: bool, pageLoadOn: bool,
 *               erasureOn: bool, ipDays: int, purgeDays: int,
 *               graceDays: int, exportHours: int, apiDays: int, geoOn: bool}
 */
function g2ml_privacyRetentionFacts(): array
{
    // The clean-up's master switch; only a real true counts, as in the job.
    $enforcementOn = (g2ml_privacyRetentionRead('retention.enforcement_enabled', false) === true);

    // How many page visits per clean-up (0 means page visits never start one).
    $divisor = g2ml_cronClampInt(g2ml_privacyRetentionRead('retention.probabilistic_divisor', 500), 0, PHP_INT_MAX, 500);

    // The erasure mode, worked out exactly as the job works it out.
    $mode = g2ml_cronDeletionMode(g2ml_privacyRetentionRead('gdpr.deletion_job_enabled', false), g2ml_privacyRetentionRead('gdpr.deletion_job_dry_run', true));

    // Real erasure also needs an active account recorded as carrying it out.
    $actorUsable = false;

    // The account is looked up only when it matters and the database can be asked.
    if ($mode === 'live' && function_exists('dbSelectOne') && function_exists('getSetting'))
    {
        // The same test the staff screen uses.
        $actorUsable = g2ml_timedJobsActorUsable(g2ml_timedJobsActorAccount());
    }

    // What the live copy does with these settings.
    $abilities = g2ml_privacyRetentionAbilities(
        (g2ml_privacyRetentionRead('cron.enabled', false) === true),
        g2ml_privacyRetentionTokenUsable(g2ml_privacyRetentionRead('cron.dispatch_token_hash', null), g2ml_privacyRetentionRead('cron.dispatch_token', null)),
        $divisor,
        $mode,
        $actorUsable
    );

    // Every number is limited exactly as the code that acts on it limits it.
    return [
        // The master switch.
        'enforcementOn' => $enforcementOn,
        // A timer can start the jobs.
        'timerOn'       => $abilities['timerOn'],
        // A page visit can start the clean-up.
        'pageLoadOn'    => $abilities['pageLoadOn'],
        // Accounts can really be erased by the job.
        'erasureOn'     => $abilities['erasureOn'],
        // Age in days at which IP addresses and browser details are removed; 0 means never (D-065).
        'ipDays'        => g2ml_cronClampInt(g2ml_privacyRetentionRead('retention.activity_log_anonymise_days', 0), 0, 3650, 0),
        // Age in days at which whole records are deleted; 0 means never.
        'purgeDays'     => g2ml_cronClampInt(g2ml_privacyRetentionRead('retention.activity_log_purge_days', 0), 0, 3650, 0),
        // Days a person has to cancel an erasure request.
        'graceDays'     => g2ml_retentionGraceDays(g2ml_privacyRetentionRead('compliance.data_deletion_grace_days', 30)),
        // Hours a data export can be downloaded.
        'exportHours'   => g2ml_retentionExportHours(g2ml_privacyRetentionRead('compliance.data_export_expiry_hours', 48)),
        // Days API request records are kept; 0 means they are not deleted.
        'apiDays'       => g2ml_retentionApiLogDays(g2ml_privacyRetentionRead('api.request_log_retention_days', 30)),
        // Whether the location is looked up when a link is clicked.
        'geoOn'         => g2ml_privacyRetentionSwitchIsOn(g2ml_privacyRetentionRead('analytics.geolocation_enabled', '0')),
    ];
}

/**
 * Say whether any caller could be let in by the timed-jobs address: there is a
 * token, in a form g2ml_timedJobsTokenMatches() can match.
 *
 * @param  mixed $storedHash   The cron.dispatch_token_hash setting.
 * @param  mixed $legacyToken  The cron.dispatch_token setting.
 * @return bool
 */
function g2ml_privacyRetentionTokenUsable(mixed $storedHash, mixed $legacyToken): bool
{
    // Which kind of token is in place.
    $state = g2ml_timedJobsTokenState($storedHash, $legacyToken);

    // No token: every call is turned away.
    if ($state === 'none')
    {
        // Nobody can start a job.
        return false;
    }

    // A stored hash of the wrong shape also turns every call away.
    if ($state === 'screen')
    {
        // 64 lower-case hexadecimal characters:
        // https://www.php.net/manual/en/function.preg-match.php
        return (preg_match('/^[0-9a-f]{64}$/', $storedHash) === 1);
    }

    // An older token of at least 32 characters.
    return true;
}

/**
 * Work out what the live copy of the site does with these settings. A switch
 * being on is not enough: a timer needs a token, and real erasure needs a
 * timer, the live mode and an active account to record it under. Whether a
 * timer is actually calling cannot be known from the settings.
 *
 * Which copy is showing the page does not matter: all copies share one
 * database, and the live copy acts on it. So a test copy says the same.
 *
 * @param  bool   $cronOn        cron.enabled is on.
 * @param  bool   $tokenUsable   From g2ml_privacyRetentionTokenUsable().
 * @param  int    $divisor       retention.probabilistic_divisor, limited.
 * @param  string $deletionMode  From g2ml_cronDeletionMode().
 * @param  bool   $actorUsable   From g2ml_timedJobsActorUsable().
 * @return array{timerOn: bool, pageLoadOn: bool, erasureOn: bool}
 */
function g2ml_privacyRetentionAbilities(bool $cronOn, bool $tokenUsable, int $divisor, string $deletionMode, bool $actorUsable): array
{
    // A timer needs both.
    $timerOn = ($cronOn && $tokenUsable);

    // The three answers.
    return [
        // A timer can start the jobs.
        'timerOn'    => $timerOn,
        // A page visit can start the clean-up.
        'pageLoadOn' => ($divisor > 0),
        // The job can really erase accounts.
        'erasureOn'  => ($timerOn && $deletionMode === 'live' && $actorUsable),
    ];
}

/**
 * Read one setting. Where the settings functions are not loaded, the default
 * is used, as the rest of the Privacy Policy page does.
 *
 * @param  string $settingID  The setting's name.
 * @param  mixed  $default    Used when there is nothing to read.
 * @return mixed              What getSetting() returned, or the default.
 */
function g2ml_privacyRetentionRead(string $settingID, mixed $default): mixed
{
    // getSetting() lives in settings.php.
    if (function_exists('getSetting'))
    {
        // The stored value, already converted to its type.
        return getSetting($settingID, $default);
    }

    // Nothing to read from.
    return $default;
}

/**
 * Say whether a stored switch is on, by the same rule as the location lookup
 * (g2ml_geolocationEnabled() in geolocation.php).
 *
 * @param  mixed $value  What getSetting() returned.
 * @return bool          True for true, 1 or '1' only.
 */
function g2ml_privacyRetentionSwitchIsOn(mixed $value): bool
{
    // in_array() with true compares type as well as value:
    // https://www.php.net/manual/en/function.in-array.php
    return in_array($value, [true, 1, '1'], true);
}

/**
 * The numbers to put into the {name} places of the wording.
 *
 * @param  array $facts  From g2ml_privacyRetentionFacts().
 * @return array{ip_days: int, purge_days: int, grace_days: int, export_hours: int, api_days: int}
 */
function g2ml_privacyRetentionReplacements(array $facts): array
{
    // One entry per place used in any of the texts.
    return [
        // Days before IP addresses and browser details go.
        'ip_days'      => $facts['ipDays'],
        // Days before whole records go.
        'purge_days'   => $facts['purgeDays'],
        // Days to cancel an erasure.
        'grace_days'   => $facts['graceDays'],
        // Hours an export can be downloaded.
        'export_hours' => $facts['exportHours'],
        // Days API request records are kept.
        'api_days'     => $facts['apiDays'],
    ];
}

/**
 * Say whether the clean-up can run at all: it is switched on, and either a
 * timer or an ordinary page visit is allowed to start it.
 *
 * @param  array $facts  From g2ml_privacyRetentionFacts().
 * @return bool
 */
function g2ml_privacyRetentionCleanUpRuns(array $facts): bool
{
    // The master switch must be on.
    if ($facts['enforcementOn'] !== true)
    {
        // Switched off.
        return false;
    }

    // At least one way of starting it must be open.
    return ($facts['timerOn'] === true || $facts['pageLoadOn'] === true);
}

/**
 * Say whether whole activity records are being deleted. The job only does this
 * from the timer, with a period above 0 that is not shorter than the period for
 * IP addresses (g2ml_cronRunRetentionJob()).
 *
 * @param  array $facts  From g2ml_privacyRetentionFacts().
 * @return bool
 */
function g2ml_privacyRetentionPurgeRuns(array $facts): bool
{
    // The master switch and the timer must both be on.
    if ($facts['enforcementOn'] !== true || $facts['timerOn'] !== true)
    {
        // The delete step cannot run.
        return false;
    }

    // 0 means never; a period that is too short makes the job skip the step.
    return ($facts['purgeDays'] > 0 && $facts['purgeDays'] >= $facts['ipDays']);
}

/**
 * Choose the wording that is true for the settings.
 *
 * @param  string $base   The key without any ending.
 * @param  array  $facts  From g2ml_privacyRetentionFacts().
 * @return string         The translation key to show.
 */
function g2ml_privacyRetentionKey(string $base, array $facts): string
{
    // Whether the clean-up can run at all.
    $runs = g2ml_privacyRetentionCleanUpRuns($facts);

    // Whether IP addresses and browser details really are removed by age.
    $removes = ($runs === true && $facts['ipDays'] > 0);

    // Whether whole records really are deleted by age.
    $purges = g2ml_privacyRetentionPurgeRuns($facts);

    // Which wording fits the IP address and browser details: removed by age.
    $details = '';

    // Nothing is removed from a record while it exists.
    if ($removes !== true)
    {
        // Whole records are deleted, details and all.
        if ($purges === true)
        {
            // Say how long the record lasts.
            $details = '_purged';
        }
        // A period is set, but nothing can run it.
        elseif ($facts['ipDays'] > 0)
        {
            // Say it is not running, so there is no time limit.
            $details = '_pending';
        }
        // No period and no deleting.
        else
        {
            // Say there is no time limit.
            $details = '_kept';
        }
    }

    // switch compares the base key against each case:
    // https://www.php.net/manual/en/control-structures.switch.php
    switch ($base)
    {
        // The IP address line in Section 2.2.
        case 'legal.privacy_retention_ip_collected':
            // Leave out the location sentence when no location is looked up.
            if ($facts['geoOn'] !== true)
            {
                // Add the second ending.
                return $base . $details . '_nogeo';
            }

            // With the location sentence.
            return $base . $details;

        // The two cells of the click data row.
        case 'legal.privacy_retention_clicks_period':
        case 'legal.privacy_retention_clicks_notes':
            // The ending worked out above.
            return $base . $details;

        // How long activity records are kept.
        case 'legal.privacy_retention_activity_period':
            // Records are being deleted.
            if ($purges === true)
            {
                // The "deleted" wording.
                return $base . '_purged';
            }

            // Records are kept.
            return $base . '_kept';

        // The note beside it.
        case 'legal.privacy_retention_activity_notes':
            // Records are being deleted.
            if ($purges === true)
            {
                // The "deleted" wording.
                return $base . '_purged';
            }

            // Kept, but the IP address and browser details go by age.
            if ($removes === true)
            {
                // Point to the row above for those two.
                return $base . '_kept';
            }

            // Kept with everything in them, with no time limit.
            return $base . '_kept_all';

        // The note about data export files.
        case 'legal.privacy_retention_exports_notes':
            // The job deletes expired files only when it runs.
            if ($runs !== true)
            {
                // The files are not deleted by it.
                return $base . '_pending';
            }

            // The normal case.
            return $base;

        // The three texts that speak about erasing accounts.
        case 'legal.privacy_retention_account_period':
        case 'legal.privacy_retention_account_notes':
        case 'legal.privacy_retention_deletion':
            // Off, practice mode, or something the job needs is missing.
            if ($facts['erasureOn'] !== true)
            {
                // Say requests wait.
                return $base . '_waiting';
            }

            // The job really erases.
            return $base;

        // The note about other records holding an IP address.
        case 'legal.privacy_retention_other_notes':
            // 0 days means API request records are not deleted.
            if ($facts['apiDays'] === 0)
            {
                // Say so.
                return $base . '_api_kept';
            }

            // The normal case.
            return $base;

        // Every other key has one wording only.
        default:
            // Unchanged.
            return $base;
    }
}

/**
 * The English for every text, word for word as seed
 * web/_sql/seeds/094_privacy_retention_translations.sql holds it (a unit test
 * compares them). Used only where the translation functions are not loaded.
 *
 * @return array<string, string>  Translation key => English.
 */
function g2ml_privacyRetentionTexts(): array
{
    // One entry per seeded row.
    return [
        // The English for legal.privacy_retention_session_notes.
        'legal.privacy_retention_session_notes' => 'Signing out ends the session at once. The record of it is deleted later by an automatic clean-up.',
        // The English for legal.privacy_retention_ip_collected.
        'legal.privacy_retention_ip_collected' => 'IP address, kept with the record of a click or other action and removed by an automatic clean-up once that record is more than {ip_days} days old. The country, region and city worked out from the address when a short link is clicked are kept. Some other records keep an IP address for longer: see Section 7.',
        // The English for legal.privacy_retention_ip_collected_nogeo.
        'legal.privacy_retention_ip_collected_nogeo' => 'IP address, kept with the record of a click or other action and removed by an automatic clean-up once that record is more than {ip_days} days old. Some other records keep an IP address for longer: see Section 7.',
        // The English for legal.privacy_retention_ip_collected_pending.
        'legal.privacy_retention_ip_collected_pending' => 'IP address, kept with the record of a click or other action. The automatic clean-up is not running at present, so it is kept there, with your browser details, with no time limit. The country, region and city worked out from the address when a short link is clicked are kept. Erasing your account removes your IP address and browser details from the records connected to you. Other records that hold an IP address are described in Section 7.',
        // The English for legal.privacy_retention_ip_collected_pending_nogeo.
        'legal.privacy_retention_ip_collected_pending_nogeo' => 'IP address, kept with the record of a click or other action. The automatic clean-up is not running at present, so it is kept there, with your browser details, with no time limit. Erasing your account removes your IP address and browser details from the records connected to you. Other records that hold an IP address are described in Section 7.',
        // The English for legal.privacy_retention_ip_collected_kept.
        'legal.privacy_retention_ip_collected_kept' => 'IP address, kept with your browser details in the record of a click or other action, such as signing up or signing in, with no time limit. Neither is removed because of the age of the record. The country, region and city worked out from the address when a short link is clicked are kept. Erasing your account removes your IP address and browser details from the records connected to you. Other records that hold an IP address are described in Section 7.',
        // The English for legal.privacy_retention_ip_collected_kept_nogeo.
        'legal.privacy_retention_ip_collected_kept_nogeo' => 'IP address, kept with your browser details in the record of a click or other action, such as signing up or signing in, with no time limit. Neither is removed because of the age of the record. Erasing your account removes your IP address and browser details from the records connected to you. Other records that hold an IP address are described in Section 7.',
        // The English for legal.privacy_retention_ip_collected_purged.
        'legal.privacy_retention_ip_collected_purged' => 'IP address, kept with your browser details in the record of a click or other action for as long as that record is kept: it is deleted about {purge_days} days after it was made (see Section 7). The country, region and city worked out from the address when a short link is clicked are kept. Other records that hold an IP address are described in Section 7.',
        // The English for legal.privacy_retention_ip_collected_purged_nogeo.
        'legal.privacy_retention_ip_collected_purged_nogeo' => 'IP address, kept with your browser details in the record of a click or other action for as long as that record is kept: it is deleted about {purge_days} days after it was made (see Section 7). Other records that hold an IP address are described in Section 7.',
        // The English for legal.privacy_retention_account_period.
        'legal.privacy_retention_account_period' => 'Duration of account + at least {grace_days} days',
        // The English for legal.privacy_retention_account_period_waiting.
        'legal.privacy_retention_account_period_waiting' => 'Until your account is erased',
        // The English for legal.privacy_retention_account_notes.
        'legal.privacy_retention_account_notes' => 'After you ask us to close your account there is a {grace_days}-day grace period in which you can cancel. Once your request is at least {grace_days} days old, a scheduled job erases your account when it next runs. It takes a limited number of requests each time, so this can be later. Your name, email address, username, password, sign-in sessions, API keys, any notes our staff wrote about you, and the internet (IP) addresses and browser details recorded about you are removed. Records of what was done with your account, such as sign-ins and changes, are kept only with everything that identifies you removed. We keep a record that you accepted or refused cookies (which kind, when, and under which version of our notice), without your IP address or browser details, so that we can show we asked you properly. We also keep the record of your request to be erased. If you are the only member of an organisation, you choose whether its name, description, notes, web addresses and custom domains are removed or kept. If you were not asked when you made your request, we e-mail you a one-off link to choose when your account is erased, and if you do not answer in the time given in that e-mail, they are removed. Its links are kept, with any QR codes connected to them; only the links you chose to keep working stay on, for the time you chose, and all its other links are switched off. Its custom domains stay while any of its links still works; after that, a custom domain is kept only as a blocked entry, so it shows "not found" and nobody else can claim it. What happens to your short links is described in the next row.',
        // The English for legal.privacy_retention_account_notes_waiting.
        'legal.privacy_retention_account_notes_waiting' => 'After you ask us to close your account there is a {grace_days}-day grace period in which you can cancel. Accounts are not being erased automatically at present, so after that period your request waits and your account is kept until erasure is running. When your account is erased: Your name, email address, username, password, sign-in sessions, API keys, any notes our staff wrote about you, and the internet (IP) addresses and browser details recorded about you are removed. Records of what was done with your account, such as sign-ins and changes, are kept only with everything that identifies you removed. We keep a record that you accepted or refused cookies (which kind, when, and under which version of our notice), without your IP address or browser details, so that we can show we asked you properly. We also keep the record of your request to be erased. If you are the only member of an organisation, you choose whether its name, description, notes, web addresses and custom domains are removed or kept. If you were not asked when you made your request, we e-mail you a one-off link to choose when your account is erased, and if you do not answer in the time given in that e-mail, they are removed. Its links are kept, with any QR codes connected to them; only the links you chose to keep working stay on, for the time you chose, and all its other links are switched off. Its custom domains stay while any of its links still works; after that, a custom domain is kept only as a blocked entry, so it shows "not found" and nobody else can claim it. What happens to your short links is described in the next row.',
        // The English for legal.privacy_retention_urls_period.
        'legal.privacy_retention_urls_period' => 'No automatic time limit',
        // The English for legal.privacy_retention_urls.
        'legal.privacy_retention_urls' => 'You can set an expiry date on a short link. After that date the link stops working, but it is not deleted automatically.',
        // The English for legal.privacy_retention_clicks_period.
        'legal.privacy_retention_clicks_period' => '{ip_days} days with the IP address and browser details, then without them',
        // The English for legal.privacy_retention_clicks_period_pending.
        'legal.privacy_retention_clicks_period_pending' => 'No time limit at present',
        // The English for legal.privacy_retention_clicks_period_kept.
        'legal.privacy_retention_clicks_period_kept' => 'No time limit',
        // The English for legal.privacy_retention_clicks_period_purged.
        'legal.privacy_retention_clicks_period_purged' => 'About {purge_days} days',
        // The English for legal.privacy_retention_clicks_notes.
        'legal.privacy_retention_clicks_notes' => 'Once a click record is more than {ip_days} days old, an automatic clean-up removes its IP address and browser details (the user agent text your browser sends). The clean-up runs from time to time, so this can happen later than that. The rest of the record is kept, including the date and time, the short link and where it led, the page you came from, the browser and operating system names and versions, the type of device, any country, region and city recorded at the time, and any account number or other details recorded with it. The next row says how long the record itself is kept.',
        // The English for legal.privacy_retention_clicks_notes_pending.
        'legal.privacy_retention_clicks_notes_pending' => 'The automatic clean-up is not running at present. Click records, including the IP address and browser details (the user agent text your browser sends), are kept with no time limit. A record also holds the date and time, the short link and where it led, the page you came from, the browser and operating system names and versions, the type of device, any country, region and city recorded at the time, and any account number or other details recorded with it. Erasing your account removes your IP address and browser details from the records connected to you.',
        // The English for legal.privacy_retention_clicks_notes_kept.
        'legal.privacy_retention_clicks_notes_kept' => 'Click records, including the IP address and browser details (the user agent text your browser sends), are kept with no time limit. Nothing is removed from them because of their age. A record also holds the date and time, the short link and where it led, the page you came from, the browser and operating system names and versions, the type of device, any country, region and city recorded at the time, and any account number or other details recorded with it. Erasing your account removes your IP address and browser details from the records connected to you.',
        // The English for legal.privacy_retention_clicks_notes_purged.
        'legal.privacy_retention_clicks_notes_purged' => 'Click records keep their IP address and browser details (the user agent text your browser sends) for as long as the record is kept. Nothing is removed from a record before the whole record is deleted. A record also holds the date and time, the short link and where it led, the page you came from, the browser and operating system names and versions, the type of device, any country, region and city recorded at the time, and any account number or other details recorded with it. The next row says how long the record itself is kept.',
        // The English for legal.privacy_retention_activity_period_kept.
        'legal.privacy_retention_activity_period_kept' => 'No time limit',
        // The English for legal.privacy_retention_activity_notes_kept.
        'legal.privacy_retention_activity_notes_kept' => 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. These records are not deleted automatically. Apart from the IP address and browser details, covered in the row above, they are kept with no time limit. Records of signing up and signing in hold the account number and sometimes the email address used. If your account is erased, the details that identify you are removed as described in the account data row.',
        // The English for legal.privacy_retention_activity_notes_kept_all.
        'legal.privacy_retention_activity_notes_kept_all' => 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. These records, including the IP address and browser details, are kept with no time limit: they are not deleted automatically, and nothing is removed from them because of their age. Records of signing up and signing in hold the account number and sometimes the email address used. If your account is erased, the details that identify you are removed as described in the account data row.',
        // The English for legal.privacy_retention_activity_period_purged.
        'legal.privacy_retention_activity_period_purged' => 'About {purge_days} days',
        // The English for legal.privacy_retention_activity_notes_purged.
        'legal.privacy_retention_activity_notes_purged' => 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. The scheduled clean-up deletes them once the whole day they were made on is more than {purge_days} days old, so a record can stay a little longer. The number of clicks on each link on each day is saved first. Records of signing up and signing in hold the account number and sometimes the email address used. If your account is erased, the details that identify you are removed as described in the account data row.',
        // The English for legal.privacy_retention_counts_label.
        'legal.privacy_retention_counts_label' => 'Daily click counts',
        // The English for legal.privacy_retention_counts_period.
        'legal.privacy_retention_counts_period' => 'No set time limit',
        // The English for legal.privacy_retention_counts.
        'legal.privacy_retention_counts' => 'For a short link and a day (counted in UTC) we may store one total. It holds the organisation the link belongs to, the short code, the date, how many clicks left no detailed record (for example because your browser sent Do Not Track or Global Privacy Control, logging was switched off, or saving the record failed), how many clicks had their detailed record deleted by the clean-up, and when the total last changed. It holds no IP address, location, browser, device, referring page or account. These totals are not deleted.',
        // The English for legal.privacy_retention_exports_label.
        'legal.privacy_retention_exports_label' => 'Data export files',
        // The English for legal.privacy_retention_exports_period.
        'legal.privacy_retention_exports_period' => 'Can be downloaded for {export_hours} hours',
        // The English for legal.privacy_retention_exports_notes.
        'legal.privacy_retention_exports_notes' => 'After {export_hours} hours the file can no longer be downloaded, and the automatic clean-up then deletes it. We keep a record that you asked for it.',
        // The English for legal.privacy_retention_exports_notes_pending.
        'legal.privacy_retention_exports_notes_pending' => 'After {export_hours} hours the file can no longer be downloaded. The automatic clean-up does not delete it at present. We keep a record that you asked for it.',
        // The English for legal.privacy_retention_other_label.
        'legal.privacy_retention_other_label' => 'Other records holding an IP address',
        // The English for legal.privacy_retention_other_period.
        'legal.privacy_retention_other_period' => 'Varies',
        // The English for legal.privacy_retention_other_notes.
        'legal.privacy_retention_other_notes' => 'Sign-in sessions are deleted some time after they expire. The IP address of your last sign-in is kept on your account until your next sign-in replaces it or your account is erased. Records of your cookie choices, and records of faults in the service, are not deleted automatically; erasing your account removes your IP address from them. Records of requests to our API are deleted once they are more than {api_days} days old, by a clean-up that runs now and then while the API is being used.',
        // The English for legal.privacy_retention_other_notes_api_kept.
        'legal.privacy_retention_other_notes_api_kept' => 'Sign-in sessions are deleted some time after they expire. The IP address of your last sign-in is kept on your account until your next sign-in replaces it or your account is erased. Records of your cookie choices, records of faults in the service, and records of requests to our API are not deleted automatically; erasing your account removes your IP address from them.',
        // The English for legal.privacy_retention_deletion.
        'legal.privacy_retention_deletion' => 'You may request deletion of your data at any time (see Section 8). Once a request is at least {grace_days} days old, a scheduled job carries it out when it next runs. It takes a limited number of requests each time, so this can be later. This is subject to any legal obligations that require us to retain certain data.',
        // The English for legal.privacy_retention_deletion_waiting.
        'legal.privacy_retention_deletion_waiting' => 'You may request deletion of your data at any time (see Section 8). Requests are not being carried out automatically at present: after the {grace_days}-day period in which you can cancel, a request waits until erasure is running. This is subject to any legal obligations that require us to retain certain data.',
    ];
}

/**
 * One finished piece of the wording: chosen for the settings, translated, with
 * its numbers filled in.
 *
 * @param  string $base   The key without any ending.
 * @param  array  $facts  From g2ml_privacyRetentionFacts().
 * @return string         Plain text; escape it where it is printed.
 */
function g2ml_privacyRetentionText(string $base, array $facts): string
{
    // The key that is true for these settings.
    $key = g2ml_privacyRetentionKey($base, $facts);

    // The numbers for its {name} places.
    $replacements = g2ml_privacyRetentionReplacements($facts);

    // The normal route: __() reads the translation and fills in the numbers.
    if (function_exists('__'))
    {
        // The translated text.
        return __($key, $replacements);
    }

    // Without translations, start from the English.
    $text = g2ml_privacyRetentionTexts()[$key];

    // Fill in each {name} place in turn.
    foreach ($replacements as $name => $value)
    {
        // str_replace() swaps every occurrence:
        // https://www.php.net/manual/en/function.str-replace.php
        $text = str_replace('{' . $name . '}', (string) $value, $text);
    }

    // The finished English.
    return $text;
}
