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
 * Go2My.Link — How retention settings are limited (#253)
 * ============================================================================
 *
 * The code that acts on these settings and the Privacy Policy that states them
 * must read them the same way, so the limits are written here only.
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

/**
 * Days API request records are kept (api.request_log_retention_days).
 *
 * @param  mixed $value  The stored setting.
 * @return int           0 to 3650; 0 means not deleted; 30 when not a number.
 */
function g2ml_retentionApiLogDays(mixed $value): int
{
    // is_numeric(): https://www.php.net/manual/en/function.is-numeric.php
    if (!is_numeric($value))
    {
        // The seeded default.
        return 30;
    }

    // max() and min() keep the number inside the limits:
    // https://www.php.net/manual/en/function.max.php
    return max(0, min(3650, (int) $value));
}

/**
 * Hours a data export can be downloaded (compliance.data_export_expiry_hours).
 *
 * @param  mixed $value  The stored setting.
 * @return int           1 to 8760; 48 when not a number.
 */
function g2ml_retentionExportHours(mixed $value): int
{
    // Anything that is not a number is not used.
    if (!is_numeric($value))
    {
        // The seeded default.
        return 48;
    }

    // At least one hour and at most a year.
    return max(1, min(8760, (int) $value));
}

/**
 * Days a person has to cancel an erasure request
 * (compliance.data_deletion_grace_days).
 *
 * @param  mixed $value  The stored setting.
 * @return int           1 to 365; 30 when not a number or outside those limits.
 */
function g2ml_retentionGraceDays(mixed $value): int
{
    // Anything that is not a number is not used.
    if (!is_numeric($value))
    {
        // The published default.
        return 30;
    }

    // Whole days only.
    $days = (int) $value;

    // Never so short that nobody can cancel, and never absurdly long.
    if ($days < 1 || $days > 365)
    {
        // The published default.
        return 30;
    }

    // Inside the limits.
    return $days;
}

// The longest period, in days, an old-record clean-up can be set to (#346).
const G2ML_RETENTION_MAX_DAYS = 3650;

// The longest period, in years, consent choice records can be set to (#346).
const G2ML_RETENTION_MAX_YEARS = 100;

// The longest period, in months, saved contact messages can be kept for (#352).
const G2ML_RETENTION_MAX_MONTHS = 1200; // A hundred years.

/**
 * A period after which old records are deleted (#346, D-062):
 * retention.error_log_days, retention.dead_invitation_days,
 * retention.consent_record_years and retention.contact_message_months (#352,
 * D-073). 0 means never.
 *
 * What cannot be read as a number, or is below 0, also means never: deleting
 * cannot be undone, so a missing or damaged setting deletes nothing. The
 * defaults of D-062 and D-073 come from seeds 098 and 099, not from here.
 *
 * @param  mixed $value    The stored setting.
 * @param  int   $largest  The longest period accepted, in the setting's unit.
 * @return int             0 to $largest.
 */
function g2ml_retentionPeriod(mixed $value, int $largest): int
{
    // is_numeric(): https://www.php.net/manual/en/function.is-numeric.php
    if (!is_numeric($value))
    {
        // Never.
        return 0;
    }

    // Whole units only, kept inside the limits:
    // https://www.php.net/manual/en/function.max.php
    return max(0, min($largest, (int) $value));
}
