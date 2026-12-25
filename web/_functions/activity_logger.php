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
 * 📊 Go2My.Link — Activity Logger
 * ============================================================================
 *
 * Logs request/redirect activity to tblActivityLog with basic User-Agent
 * parsing. Uses a direct INSERT (not the sp_logActivity stored procedure)
 * to populate all columns including parsed UA fields in one query.
 *
 * GeoIP columns (countryCode/regionCode/cityName) are populated from the
 * caller's $context (#43 — see web/_functions/geolocation.php) and default
 * to NULL when the caller omits them, exactly like scanSource/
 * qrCodeExternalID (#145) below.
 *
 * Dependencies: db_connect.php (getDB()), security.php (g2ml_getClientIP())
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.7.0
 * @since      Phase 2 (DNT support added Phase 6)
 *
 * 📖 References:
 *     - tblActivityLog schema: web/_sql/schema/030_analytics.sql
 *     - UA parsing: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/User-Agent
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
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

// Removes secrets in web addresses from everything logged here (#323)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// Makes values fit their database columns, so a row is never refused (#331)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'text_fit.php';

// ============================================================================
// 🛡️ Which records are kept whatever the visitor's tracking preference
// ============================================================================

/**
 * Staff actions: a record of what staff did to somebody's link (#325), or to
 * the timed jobs that erase accounts and clean up old records (#178). These
 * are kept even when activity logging is switched off.
 *
 * @return array<int, string>  Action names, exactly as the code records them.
 */
function g2ml_activityStaffActions(): array
{
    return [ // Every name here must be one the code really records (tested).
        'staff_link_disabled',       // Staff blocked a link.
        'staff_link_unblocked',      // Staff removed a block.
        'timed_jobs_switch_changed', // Staff switched a timed job on or off.
        'timed_jobs_token_created',  // Staff made the timed-job token.
        'timed_jobs_token_removed',  // Staff removed the timed-job token.
        'timed_jobs_method_changed', // Staff changed how the jobs are started.
        'timed_jobs_actor_changed',  // Staff changed the account erasures are recorded under.
        'timed_jobs_periods_changed', // Staff changed how long things are kept.
        'contact_message_handled',    // Staff marked a contact message handled (#352).
        'contact_message_deleted',    // Staff deleted a contact message (#352).
        'test_access_granted',        // Staff named someone for a test site (#357).
        'test_access_removed',        // Staff removed someone from a test site (#357).
        'test_signin_changed',        // Staff changed how people sign in on a test site (#158).
        'signin_length_changed',      // Staff changed how long sign-ins last (#368).
        'captcha_settings_changed',   // Staff changed the anti-robot check's keys (#374).
        'test_copy_value_changed',    // Staff changed a test site's own value (#158).
        'test_copy_value_reset',      // Staff put a test site's values back to live (#158).
        'update_action',              // Staff used the Updates screen: check, prepare, install, roll back or the install switch (#384).
        'admin_restore',              // Somebody with the server's files restored a global administrator (#456).
        'org_admin_given',            // Staff gave an organisation a new administrator (#456).
        'global_admin_given',         // Staff made somebody a global administrator (#457).
        'global_admin_removed',       // Staff took the global administrator role away (#457).
    ];
}

/**
 * Security records. These are kept for a visitor who asks not to be tracked
 * (#343), and when activity logging is switched off (#348).
 *
 * Each entry is an action name, then either null (keep it whatever its
 * status) or the list of statuses to keep. Successful sign-ins and sign-outs
 * are left out: the session table already records them, and they do not show
 * an attack. Every name and status must match a real logActivity() call
 * (tests/unit/activity_security_records_test.php checks this).
 *
 * @return array<string, array<int, string>|null>
 */
function g2ml_activitySecurityRecords(): array
{
    return [ // Action name => statuses to keep (null means all).
        // Sign-in: only the refused and failed attempts.
        'login' => ['wrong_password', 'unknown_email', 'inactive', 'account_locked', 'locked_out', 'suspended', 'force_password_reset', 'email_unconfirmed', 'kept_signin_device_changed'],
        'revoke_session'            => null, // One other device was signed out.
        'revoke_all_sessions'       => null, // All other devices were signed out.
        'data_export_requested'     => null, // A copy of a person's data was made.
        'auth'                      => null, // A signed-in person was refused a page.
        'csrf_failure'              => null, // A form's security token was refused.
        'rate_limited'              => null, // A limit on a public form was reached.
        'cron_dispatch_denied'      => null, // Wrong token on the timed-job address.
        'change_password'           => null, // A password change, a wrong current password, or a refusal after a right one.
        'password_reset_request'    => null, // Somebody asked to reset a password.
        'password_reset'            => null, // A password was reset.
        'consent_recorded'          => null, // Proof of a consent choice.
        'data_export_downloaded'    => null, // A copy of a person's data left the service.
        'data_deletion_requested'   => null, // Erasure was asked for.
        'data_deletion_failed'      => null, // Wrong password on the erasure form, or refused after a right one.
        'data_deletion_cancelled'   => null, // Erasure was called off.
        'data_deletion_executed'    => null, // Erasure ran, or failed.
        'cron_deletion_job_run'     => null, // The erasure job ran, or refused to.
        'org_choice_undelivered'    => null, // An erasure question could not be sent.
        'org_choice_unconfirmed'    => null, // An organisation answer could not be tied to its organisation (#379).
        'org_choice_left_removed'   => null, // A left organisation's details were removed as asked (#379, D-113).
        'breach_response'           => null, // Staff ran the breach response.
        'assign_account_type'       => null, // Somebody was given more access.
        'revoke_account_type'       => null, // Somebody lost access.
        'invite_org_member'         => null, // Somebody was invited into an organisation.
        'cancel_org_invitation'     => null, // An invitation was withdrawn.
        'change_org_member_role'    => null, // A member's access was changed.
        'remove_org_member'         => null, // A member was removed.
        'link_erased'               => null, // A short link was erased at an app's request (#447).
        'api_key_created'           => null, // An API key was made (#438).
        'api_key_revoked'           => null, // An API key was withdrawn (#438).
    ];
}

/**
 * Is this one of the security records above?
 *
 * @param  string      $action   Action name.
 * @param  string|null $status   Outcome status.
 * @param  array       $context  The context given to logActivity().
 * @return bool                  True when it must be kept.
 */
function g2ml_activityIsSecurityRecord(string $action, ?string $status, array $context): bool
{
    $records = g2ml_activitySecurityRecords(); // The list of what is kept.

    if (!array_key_exists($action, $records)) // Not a security action at all.
    {
        return false; // May be dropped.
    }

    // Every new account is given the basic account type with nobody granting
    // it (userUID 0). That is part of signing up, not a change somebody made.
    if ($action === 'assign_account_type' && empty($context['userUID']))
    {
        return false; // May be dropped.
    }

    if ($records[$action] === null) // Every status of this action is kept.
    {
        return true; // Keep it.
    }

    return in_array($status, $records[$action], true); // Only the listed statuses.
}

/**
 * Cut a kept record down for a visitor who asks not to be tracked (#343).
 * What remains is what happened, when, to which account, from which IP
 * address, and on which page. The referring page, browser details, location,
 * scan details, destination address and the query part of the page address
 * (which carries campaign tags) are not kept.
 *
 * @param  string $action   Action name.
 * @param  array  $context  The context given to logActivity().
 * @return array            The context with the unneeded values removed.
 */
function g2ml_activityMinimalContext(string $action, array $context): array
{
    unset($context['destinationURL']); // Not needed for a security record.
    unset($context['scanSource']); // Campaign or scan detail.
    unset($context['qrCodeExternalID']); // Campaign or scan detail.
    unset($context['countryCode']); // Location.
    unset($context['regionCode']); // Location.
    unset($context['cityName']); // Location.

    // A sign-in or reset request for a real account names it by its number, so
    // the e-mail address adds nothing. A sign-in for an address with no account
    // has no number; the address is still left out, to keep no more than needed.
    if (($action === 'login' || $action === 'password_reset_request') && isset($context['logData']) && is_array($context['logData']))
    {
        unset($context['logData']['email']); // Leave the other details.
    }

    return $context; // The smaller context.
}

// ============================================================================
// 🌊 Stop one stranger filling the log (#348)
// ============================================================================

/**
 * The most records of one kind of repeatable security event written for one
 * network address in an hour.
 */
const G2ML_SECURITY_LOG_MAX_PER_HOUR = 10;

/**
 * May one more record of this kind be written for this visitor's address?
 *
 * The count is kept in tblFormAttempts (a keyed hash of the address, rows
 * deleted after a day), under its own keys, so it never touches the counts
 * behind the form limits or the sign-in CAPTCHA. It limits only what is
 * logged: nobody is refused or let in because of it.
 *
 * When the count cannot be taken, nothing is written: a fault must not open
 * the log to a flood. g2ml_formRateLimitReserve() reports the fault to the
 * server's log.
 *
 * @param  string     $logKey  A 'log_...' key known to form_rate_limit.php.
 * @return array|null          Null: do not record. Otherwise details to add to
 *                             the record's logData (the last one allowed says
 *                             that further ones are not recorded).
 */
function g2ml_securityLogPlace(string $logKey): ?array
{
    if (!function_exists('g2ml_formRateLimitReserve')) // The counter is not loaded.
    {
        return null; // Nothing can be capped, so nothing is written.
    }

    $reservation = g2ml_formRateLimitReserve($logKey, [3600 => G2ML_SECURITY_LOG_MAX_PER_HOUR]); // Take a place.

    if ($reservation['outcome'] !== 'allowed') // Full, or the count failed.
    {
        return null; // Do not record.
    }

    if ($reservation['counts'][3600] >= G2ML_SECURITY_LOG_MAX_PER_HOUR - 1) // This is the last place.
    {
        return ['furtherNotRecorded' => true]; // Say so in the record.
    }

    return []; // Record it as it is.
}

/**
 * The cap that logActivity() itself applies to a record a signed-in person can
 * repeat without end (#348). Applying it there covers every place that writes
 * the record.
 *
 * @param  string      $action  The action name.
 * @param  string|null $status  The status written with it.
 * @return string|null          The cap's 'log_...' key, or null for no cap here.
 */
function g2ml_activityCappedLogKey(string $action, ?string $status): ?string
{
    if ($action === 'auth' && $status === 'insufficient_role') // A page refused for lack of rights.
    {
        return 'log_role_refused'; // Its cap.
    }

    if ($action === 'change_password' && $status === 'wrong_current') // A wrong current password.
    {
        return 'log_wrong_current'; // Its cap.
    }

    // A right password on a form refused anyway. Its own cap, or ten wrong
    // tries would leave no room to record the right one after them (#463).
    if (($action === 'data_deletion_failed' || $action === 'change_password') && $status === 'refused_after_password')
    {
        return 'log_refused_after_password'; // Its cap.
    }

    if ($action === 'data_deletion_failed') // The erasure form's wrong passwords (#463).
    {
        return 'log_wrong_current'; // The same cap: they are guesses at the same password.
    }

    return null; // Not capped here.
}

/**
 * Record that a form's security (CSRF) token was refused.
 *
 * The LinksPage age check is left out on purpose: a security record keeps the
 * visitor's IP address whatever their tracking preference, and that would tie
 * an address to an adult page.
 *
 * @param  string $formName  The form's name, as given to the token check.
 * @return void
 */
function g2ml_logRejectedToken(string $formName): void
{
    if (str_starts_with($formName, 'linkspage_agegate_confirm_')) // The age check.
    {
        return; // Never a security record.
    }

    try
    {
        $details = g2ml_securityLogPlace('log_csrf'); // Under the hourly cap?

        if ($details === null) // No.
        {
            return; // Nothing more to do.
        }

        $details['form'] = $formName; // Which form it was.

        logActivity('csrf_failure', 'error', 403, ['logData' => $details]); // Write the record.
    }
    catch (\Throwable $e) // Recording must never change what the form does.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: could not record a refused security token: ' . $e->getMessage()); // Report it.
    }
}

/**
 * Record that a public form's rate limit refused an attempt.
 *
 * @param  string $formKey  The limit's key, as in form_rate_limit.php.
 * @return void
 */
function g2ml_logRateLimitRefusal(string $formKey): void
{
    try
    {
        $details = g2ml_securityLogPlace('log_limit_' . $formKey); // Under the hourly cap for this form?

        if ($details === null) // No.
        {
            return; // Nothing more to do.
        }

        $details['form'] = $formKey; // Which limit it was.

        logActivity('rate_limited', 'failed', 429, ['logData' => $details]); // Write the record.
    }
    catch (\Throwable $e) // Recording must never change what the limit does.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: could not record a reached rate limit: ' . $e->getMessage()); // Report it.
    }
}

// ============================================================================
// 📝 Log Activity
// ============================================================================

/**
 * Log an activity event to tblActivityLog.
 *
 * Populates all request metadata (domain, path, method, referer, UA) and
 * parses the User-Agent string into structured fields using basic regex.
 *
 * @param  string      $action       Action type (e.g., 'redirect', 'create_link', 'login', 'page_view')
 * @param  string|null $status       Outcome status (e.g., 'success', 'error', 'not_found')
 * @param  int|null    $statusCode   HTTP status code or custom code
 * @param  array       $context      Additional context: orgHandle, userUID, shortCode, destinationURL,
 *                                   apiKeyUID, logData (JSON-encodable array), scanSource,
 *                                   qrCodeExternalID (#145 — CueRCode scan attribution; both default
 *                                   to NULL when absent, so every pre-#145 caller is unaffected),
 *                                   countryCode, regionCode, cityName (#43 — IP geolocation; all
 *                                   three default to NULL when absent, so every pre-#43 caller is
 *                                   unaffected)
 * @return bool                      True if the log was written successfully
 *
 * Usage example:
 *   logActivity('redirect', 'success', 302, [
 *       'orgHandle'      => 'myorg',
 *       'shortCode'      => 'abc123',
 *       'destinationURL' => 'https://example.com',
 *   ]);
 *
 *   logActivity('page_view', 'success', 200, [
 *       'logData' => ['page' => 'homepage'],
 *   ]);
 */
function logActivity(string $action, ?string $status = null, ?int $statusCode = null, array $context = []): bool
{
    // Staff actions are always kept: neither the logging setting nor a staff
    // member's own tracking preference may leave "who changed this"
    // unrecorded.
    $isStaffAction = in_array($action, g2ml_activityStaffActions(), true); // Staff record?

    // Security records are written whatever the logging setting and the
    // visitor's tracking preference say (#343, #348).
    $isSecurityRecord = g2ml_activityIsSecurityRecord($action, $status, $context); // Security record?
    $loggingOff       = false; // Whether activity logging is switched off.

    // Check if activity logging is enabled
    if (!$isStaffAction && function_exists('getSetting')) // Staff actions ignore the switch.
    {
        $loggingOff = (getSetting('analytics.log_activity', true) === false); // Off only when set so.
    }

    if ($loggingOff && !$isSecurityRecord) // Ordinary activity with logging off.
    {
        return true; // Logging disabled — silently succeed
    }

    // DNT/GPC check — a visitor who asks not to be tracked has only staff and
    // security records kept, each cut down to what it needs (#343). With
    // logging switched off, security records are cut down in the same way.
    // 📖 Reference: web/_functions/dnt.php
    $askedNotToBeTracked = (function_exists('g2ml_shouldTrack') && !g2ml_shouldTrack()); // DNT, GPC or the setting.

    if ($askedNotToBeTracked && !$isStaffAction && !$isSecurityRecord) // Ordinary activity.
    {
        return true; // DNT active — skip non-critical logging
    }

    $keepMinimum = ($askedNotToBeTracked || $loggingOff); // Whether to leave out the extra details.

    if ($keepMinimum) // Keep the record, but only what it needs.
    {
        $context = g2ml_activityMinimalContext($action, $context); // Cut the caller's details.
    }

    // Records a signed-in person can repeat without end are capped (#348).
    $capKey = g2ml_activityCappedLogKey($action, $status); // Null for most records.

    if ($capKey !== null) // This one is capped.
    {
        $capDetails = g2ml_securityLogPlace($capKey); // Under the hourly cap?

        if ($capDetails === null) // No.
        {
            return true; // Deliberately not written.
        }

        if ($capDetails !== []) // The last one allowed says so.
        {
            $logData = []; // The caller's details, if any.

            if (isset($context['logData']) && is_array($context['logData'])) // There are some.
            {
                $logData = $context['logData']; // Keep them.
            }

            $context['logData'] = array_merge($logData, $capDetails); // Add the note.
        }
    }

    // Get the database connection; without one the activity cannot be recorded.
    $db = getDB();

    // Without a database, note it in the server log and report that nothing was saved.
    if ($db === null)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: logActivity failed — no database connection.');
        return false;
    }

    // Extract context values with defaults
    if (isset($context['orgHandle'])) // An organisation was given.
    {
        $orgHandle = $context['orgHandle']; // Use it.
    }
    else // Not given.
    {
        $orgHandle = null; // Use the default.
    }

    if (isset($context['userUID'])) // The caller named the user.
    {
        $userUID = $context['userUID']; // Use it.
    }
    elseif (isset($_SESSION['user_uid'])) // Otherwise the signed-in user.
    {
        $userUID = $_SESSION['user_uid']; // Use the session's user.
    }
    else // Nobody known.
    {
        $userUID = null; // No user.
    }

    if (isset($context['shortCode'])) // A short code was given.
    {
        $shortCode = $context['shortCode']; // Use it.
    }
    else // Not given.
    {
        $shortCode = null; // Use the default.
    }

    if (isset($context['destinationURL'])) // A destination address was given.
    {
        $destinationURL = $context['destinationURL']; // Use it.
    }
    else // Not given.
    {
        $destinationURL = null; // Use the default.
    }

    if (isset($context['apiKeyUID'])) // An API key was given.
    {
        $apiKeyUID = $context['apiKeyUID']; // Use it.
    }
    else // Not given.
    {
        $apiKeyUID = null; // Use the default.
    }

    // Clean the extra log data of secrets and store it as valid JSON text, or as nothing.
    if (isset($context['logData'])) {
        $safeLogData = $context['logData'];

        // Arrays are cleaned value by value and text is cleaned as a whole.
        if (is_array($safeLogData))
        {
            $safeLogData = g2ml_redactLogData($safeLogData);
        }
        elseif (is_string($safeLogData))
        {
            $safeLogData = g2ml_redactLogText($safeLogData);
        }

        // logData is a JSON column, so what is written must be valid JSON
        // (#330, #331). Bytes that are not valid UTF-8 are replaced, data
        // nested too deeply for MariaDB (or too large) is replaced by a short
        // note, and data that still cannot be written as JSON leaves the
        // column empty. The row is kept in every case.
        $logData = g2ml_encodeJSONColumn($safeLogData, 'log data', 'activity log');
    } else {
        $logData = null;
    }

    // CueRCode scan attribution (#145) — both default to NULL when absent, so
    // every caller that predates this option (every redirect/action logged
    // before #145, and any non-redirect action today) is completely
    // unaffected. The caller (the Component B redirect hot path) is
    // responsible for only ever passing a value here after it has already
    // verified the scan-source param against the operator-configured
    // expected value AND looked qrCodeExternalID up from the STORED short
    // URL row — logActivity() itself just binds whatever it is given.
    if (isset($context['scanSource'])) // A scan source was given.
    {
        $scanSource = $context['scanSource']; // Use it.
    }
    else // Not given.
    {
        $scanSource = null; // Use the default.
    }

    if (isset($context['qrCodeExternalID'])) // A QR code reference was given.
    {
        $qrCodeExternalID = $context['qrCodeExternalID']; // Use it.
    }
    else // Not given.
    {
        $qrCodeExternalID = null; // Use the default.
    }

    // A QR code reference must be a whole number when it is present.
    if ($qrCodeExternalID !== null)
    {
        $qrCodeExternalID = (int) $qrCodeExternalID;
    }

    // IP geolocation (#43) — both default to NULL when absent, so every
    // caller that predates this option is completely unaffected. The caller
    // (the Component B redirect hot path) is responsible for only ever
    // passing a value here after g2ml_geolocationAvailable() confirmed
    // geolocation is enabled and a database is present — logActivity()
    // itself just binds whatever it is given, with no lookup of its own.
    if (isset($context['countryCode'])) // A country code was given.
    {
        $countryCode = $context['countryCode']; // Use it.
    }
    else // Not given.
    {
        $countryCode = null; // Use the default.
    }

    if (isset($context['regionCode'])) // A region code was given.
    {
        $regionCode = $context['regionCode']; // Use it.
    }
    else // Not given.
    {
        $regionCode = null; // Use the default.
    }

    if (isset($context['cityName'])) // A city name was given.
    {
        $cityName = $context['cityName']; // Use it.
    }
    else // Not given.
    {
        $cityName = null; // Use the default.
    }

    // Gather request metadata
    if (isset($_SERVER['HTTP_HOST'])) // The server reported the host name.
    {
        $requestDomain = $_SERVER['HTTP_HOST']; // Use it.
    }
    else // Not reported.
    {
        $requestDomain = null; // Leave it empty.
    }

    // Both addresses are cleaned of tokens and other secrets (#323)
    if (isset($_SERVER['REQUEST_URI'])) // The server reported the address asked for.
    {
        $rawRequestURI = $_SERVER['REQUEST_URI']; // Use it.
    }
    else // Not reported.
    {
        $rawRequestURI = null; // Nothing to clean.
    }

    $requestPath = g2ml_redactLogURL($rawRequestURI); // Clean it before it is stored.

    if (isset($_SERVER['REQUEST_METHOD'])) // The server reported the HTTP method.
    {
        $requestMethod = $_SERVER['REQUEST_METHOD']; // Use it.
    }
    else // Not reported.
    {
        $requestMethod = null; // Leave it empty.
    }

    if (isset($_SERVER['HTTP_REFERER'])) // The browser said which page sent the visitor.
    {
        $rawReferer = $_SERVER['HTTP_REFERER']; // Use it.
    }
    else // Not sent.
    {
        $rawReferer = null; // Nothing to clean.
    }

    $requestReferer = g2ml_redactLogURL($rawReferer); // Clean it before it is stored.

    if (isset($_SERVER['HTTP_USER_AGENT'])) // The browser identified itself.
    {
        $requestUA = $_SERVER['HTTP_USER_AGENT']; // Use it.
    }
    else // Not sent.
    {
        $requestUA = null; // Leave it empty.
    }

    if (isset($_SERVER['REMOTE_ADDR'])) // The server reported the visitor's address.
    {
        $rawRemoteAddress = $_SERVER['REMOTE_ADDR']; // Use it.
    }
    else // Not reported.
    {
        $rawRemoteAddress = '0.0.0.0'; // The same placeholder the client-address helper uses.
    }

    $ipAddress = g2ml_clientIpOrDefault($rawRemoteAddress); // Uses the proxy-aware client address when that helper is loaded, else the value given.

    // A cut-down record (see $keepMinimum above) holds no
    // referring page, no browser details and no query part of the address.
    if ($keepMinimum) // Set above.
    {
        $requestReferer = null; // Where they came from.
        $requestUA      = null; // Their browser; the parsed fields stay empty too.

        if ($requestPath !== null) // There is a page address.
        {
            $requestPath = explode('?', $requestPath, 2)[0]; // The page only.
        }
    }

    // Parse User-Agent for structured fields
    $uaParsed = _g2ml_parseUserAgent($requestUA);

    // No full e-mail address is written in any of the other columns that take
    // outside text (#347). The page addresses and logData were done above.
    if ($destinationURL !== null) // There is a destination.
    {
        $destinationURL = g2ml_maskLogEmails((string) $destinationURL); // Mask only; the rest is the link itself.
    }

    if ($requestUA !== null) // There is a browser string.
    {
        $requestUA = g2ml_maskLogEmails((string) $requestUA); // Some robots put an address in it.
    }

    if ($requestDomain !== null) // There is a host name.
    {
        $requestDomain = g2ml_maskLogEmails((string) $requestDomain); // It comes from the request.
    }

    if ($shortCode !== null) // There is a short code.
    {
        $shortCode = g2ml_maskLogEmails((string) $shortCode); // It comes from the request; a real code is unchanged.
    }

    // Make every text value valid UTF-8 and cut it to its column's size, on a
    // character boundary (#331). The database refuses the whole row otherwise,
    // and rows here are what the failed-login CAPTCHA and the anonymous link
    // limit count. Several of these come straight from the request (the host
    // name, address, referring page, browser name and the short code).
    // Sizes: tblActivityLog in web/_sql/schema/030_analytics.sql. TEXT columns
    // are measured in bytes, the others in characters. The short code and the
    // method columns are wider (255) only so the old MWlink history fits
    // exactly (#402, D-018); a new row keeps the old limits of 50 and 10,
    // because a real code is at most 50 characters and the daily click counts
    // (tblDailyClickCounts.shortCode) hold 50.
    $action         = (string) g2ml_fitCharacters($action, 100);
    $status         = g2ml_fitCharacters($status, 50);
    $orgHandle      = g2ml_fitCharacters($orgHandle, 50);
    $shortCode      = g2ml_fitCharacters($shortCode, 50);
    $destinationURL = g2ml_fitBytes($destinationURL, 65535);
    $requestDomain  = g2ml_fitCharacters($requestDomain, 255);
    $requestPath    = g2ml_fitCharacters($requestPath, 500);
    $requestMethod  = g2ml_fitCharacters($requestMethod, 10);
    $requestReferer = g2ml_fitCharacters($requestReferer, 500);
    $requestUA      = g2ml_fitCharacters($requestUA, 500);
    $ipAddress      = g2ml_fitCharacters($ipAddress, 45);
    $scanSource     = g2ml_fitCharacters($scanSource, 50);
    $countryCode    = g2ml_fitCharacters($countryCode, 2);
    $regionCode     = g2ml_fitCharacters($regionCode, 10);
    $cityName       = g2ml_fitCharacters($cityName, 255);

    // The version numbers are cut out of the User-Agent, so they can be long
    $uaParsed['browserName']    = g2ml_fitCharacters($uaParsed['browserName'], 100);
    $uaParsed['browserVersion'] = g2ml_fitCharacters($uaParsed['browserVersion'], 50);
    $uaParsed['osName']         = g2ml_fitCharacters($uaParsed['osName'], 100);
    $uaParsed['osVersion']      = g2ml_fitCharacters($uaParsed['osVersion'], 50);
    $uaParsed['deviceType']     = g2ml_fitCharacters($uaParsed['deviceType'], 50);

    // Save the row; any failure is caught below so logging never breaks the page.
    try
    {
        $sql = "INSERT INTO tblActivityLog (
                    logAction, logStatus, statusCode,
                    orgHandle, userUID, shortCode, destinationURL,
                    requestDomain, requestPath, requestMethod,
                    requestReferer, requestUserAgent,
                    browserName, browserVersion, osName, osVersion, deviceType,
                    ipAddress, isBot,
                    apiKeyUID, logData,
                    scanSource, qrCodeExternalID,
                    countryCode, regionCode, cityName
                ) VALUES (
                    ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?,
                    ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?,
                    ?, ?,
                    ?, ?,
                    ?, ?, ?
                )";

        // Prepare the insert, so the values are sent separately from the SQL text.
        $stmt = $db->prepare($sql);

        // If the statement cannot be prepared, log why and report that nothing was saved.
        if ($stmt === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: logActivity prepare failed: ' . $db->error);
            return false;
        }

        // Type string MUST have exactly one character per bound variable (26,
        // extended from 23 by #43 — the three new TRAILING columns below),
        // each matching its column: s=string, i=int. RECOUNT placeholders vs
        // columns vs this type string on every future change to this INSERT.
        //   1  s  logAction        (VARCHAR)
        //   2  s  logStatus        (VARCHAR)
        //   3  i  statusCode       (SMALLINT UNSIGNED)
        //   4  s  orgHandle        (VARCHAR)
        //   5  i  userUID          (BIGINT UNSIGNED)
        //   6  s  shortCode        (VARCHAR)
        //   7  s  destinationURL   (TEXT)
        //   8  s  requestDomain    (VARCHAR)
        //   9  s  requestPath      (VARCHAR)
        //   10 s  requestMethod    (VARCHAR)
        //   11 s  requestReferer   (VARCHAR)
        //   12 s  requestUserAgent (VARCHAR)
        //   13 s  browserName      (VARCHAR)
        //   14 s  browserVersion   (VARCHAR)
        //   15 s  osName           (VARCHAR)
        //   16 s  osVersion        (VARCHAR)
        //   17 s  deviceType       (VARCHAR)
        //   18 s  ipAddress        (VARCHAR — NOT an int)
        //   19 i  isBot            (TINYINT UNSIGNED)
        //   20 i  apiKeyUID        (BIGINT UNSIGNED)
        //   21 s  logData          (JSON, bound as a string)
        //   22 s  scanSource       (VARCHAR(50) — #145, NULL when absent)
        //   23 i  qrCodeExternalID (BIGINT UNSIGNED — #145, NULL when absent)
        //   24 s  countryCode      (CHAR(2) — #43, NULL when absent/unknown)
        //   25 s  regionCode       (VARCHAR(10) — #43, NULL when absent/unknown)
        //   26 s  cityName         (VARCHAR(255) — #43, NULL when absent/unknown)
        $stmt->bind_param(
            'ssisisssssssssssssiississs',
            $action,
            $status,
            $statusCode,
            $orgHandle,
            $userUID,
            $shortCode,
            $destinationURL,
            $requestDomain,
            $requestPath,
            $requestMethod,
            $requestReferer,
            $requestUA,
            $uaParsed['browserName'],
            $uaParsed['browserVersion'],
            $uaParsed['osName'],
            $uaParsed['osVersion'],
            $uaParsed['deviceType'],
            $ipAddress,
            $uaParsed['isBot'],
            $apiKeyUID,
            $logData,
            $scanSource,
            $qrCodeExternalID,
            $countryCode,
            $regionCode,
            $cityName
        );

        // Run the insert and release the statement.
        $stmt->execute();
        $stmt->close();

        return true;
    }
    catch (\Throwable $e)
    {
        // Don't let activity logging failures break the application
        g2ml_serverLog('[Go2My.Link] ERROR: logActivity exception: ' . $e->getMessage());
        return false;
    }
}

// ============================================================================
// 🔍 Basic User-Agent Parser
// ============================================================================
// Provides basic browser, OS, and device type detection using regex patterns.
// This is a lightweight parser for Phase 2 — will be replaced with the
// WhichBrowser library in Phase 6 for more accurate detection.
//
// 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/User-Agent
// ============================================================================

/**
 * Parse a User-Agent string into structured components.
 *
 * @param  string|null $userAgent  The raw User-Agent string
 * @return array                   Associative array with keys:
 *                                 browserName, browserVersion, osName, osVersion,
 *                                 deviceType, isBot
 */
function _g2ml_parseUserAgent(?string $userAgent): array
{
    $result = [
        'browserName'    => null,
        'browserVersion' => null,
        'osName'         => null,
        'osVersion'      => null,
        'deviceType'     => null,
        'isBot'          => null,
    ];

    // With no browser text there is nothing to work out, so return the empty result.
    if ($userAgent === null || $userAgent === '')
    {
        return $result;
    }

    // ========================================================================
    // Bot detection — check first since bots fake other UA strings
    // ========================================================================
    $botPatterns = [
        'Googlebot', 'Bingbot', 'Slurp', 'DuckDuckBot', 'Baiduspider',
        'YandexBot', 'facebookexternalhit', 'Twitterbot', 'LinkedInBot',
        'WhatsApp', 'TelegramBot', 'Discordbot', 'Applebot',
        'bot', 'crawler', 'spider', 'scraper', 'curl', 'wget', 'python-requests',
        'Go-http-client', 'Java/', 'axios', 'node-fetch', 'PostmanRuntime',
    ];

    // Escape each pattern for the '/' delimiter — several patterns (e.g. 'Java/')
    // contain a slash that would otherwise close the delimiter early and raise a
    // PCRE "Unknown modifier" warning, silently breaking bot detection (B-043).
    // 📖 Reference: https://www.php.net/manual/en/function.preg-quote.php
    // 📖 Reference: https://www.php.net/manual/en/function.preg-match.php
    $quotedBotPatterns = array_map(
        function (string $botPattern): string
        {
            return preg_quote($botPattern, '/');
        },
        $botPatterns
    );
    $botRegex = '/' . implode('|', $quotedBotPatterns) . '/i';

    // A bot or tool is recognised by its name in the browser text.
    if (preg_match($botRegex, $userAgent))
    {
        $result['isBot']       = 1;
        $result['deviceType']  = 'bot';
        $result['browserName'] = 'Bot';

        // Try to extract specific bot name
        if (preg_match('/([A-Za-z]+bot|crawler|spider)/i', $userAgent, $matches))
        {
            $result['browserName'] = $matches[1];
        }

        // Bots need no further browser or system detection.
        return $result;
    }

    // Anything that did not match a bot pattern counts as a person.
    $result['isBot'] = 0;

    // ========================================================================
    // Browser detection (order matters — check specific before generic)
    // ========================================================================
    $browsers = [
        // Edge must come before Chrome (Edge contains "Chrome" in UA)
        ['pattern' => '/Edg(?:e|A|iOS)?\/(\d+[\.\d]*)/', 'name' => 'Edge'],
        // Opera must come before Chrome (Opera contains "Chrome" in UA)
        ['pattern' => '/OPR\/(\d+[\.\d]*)/',              'name' => 'Opera'],
        // Samsung Internet must come before Chrome
        ['pattern' => '/SamsungBrowser\/(\d+[\.\d]*)/',    'name' => 'Samsung Internet'],
        // Vivaldi must come before Chrome
        ['pattern' => '/Vivaldi\/(\d+[\.\d]*)/',           'name' => 'Vivaldi'],
        // Brave doesn't always identify itself; check before Chrome
        ['pattern' => '/Brave\/(\d+[\.\d]*)/',             'name' => 'Brave'],
        // Standard browsers
        ['pattern' => '/Firefox\/(\d+[\.\d]*)/',           'name' => 'Firefox'],
        ['pattern' => '/Chrome\/(\d+[\.\d]*)/',            'name' => 'Chrome'],
        ['pattern' => '/Safari\/(\d+[\.\d]*)/',            'name' => 'Safari'],
        // IE detection
        ['pattern' => '/MSIE (\d+[\.\d]*)/',              'name' => 'Internet Explorer'],
        ['pattern' => '/Trident.*rv:(\d+[\.\d]*)/',        'name' => 'Internet Explorer'],
    ];

    // Try each known browser pattern in order and stop at the first match.
    foreach ($browsers as $browser)
    {
        if (preg_match($browser['pattern'], $userAgent, $matches))
        {
            $result['browserName']    = $browser['name'];
            $result['browserVersion'] = $matches[1];

            // Special case: Safari version is in "Version/" not "Safari/"
            if ($browser['name'] === 'Safari' && preg_match('/Version\/(\d+[\.\d]*)/', $userAgent, $versionMatches))
            {
                $result['browserVersion'] = $versionMatches[1];
            }

            // Stop at the first browser that matches.
            break;
        }
    }

    // ========================================================================
    // OS detection
    // ========================================================================
    if (preg_match('/Windows NT (\d+\.\d+)/', $userAgent, $matches))
    {
        $result['osName'] = 'Windows';

        // Map Windows NT versions to marketing names
        if ($matches[1] === '10.0') // Windows 10 and 11 share NT 10.0.
        {
            $result['osVersion'] = '10/11'; // Both names.
        }
        elseif ($matches[1] === '6.3') // NT 6.3.
        {
            $result['osVersion'] = '8.1'; // Windows 8.1.
        }
        elseif ($matches[1] === '6.2') // NT 6.2.
        {
            $result['osVersion'] = '8'; // Windows 8.
        }
        elseif ($matches[1] === '6.1') // NT 6.1.
        {
            $result['osVersion'] = '7'; // Windows 7.
        }
        else // An NT version we have no name for.
        {
            $result['osVersion'] = $matches[1]; // Keep the raw number.
        }
    }
    elseif (preg_match('/Mac OS X (\d+[._]\d+[._]?\d*)/', $userAgent, $matches))
    {
        $result['osName']    = 'macOS';
        $result['osVersion'] = str_replace('_', '.', $matches[1]);
    }
    elseif (preg_match('/iPhone OS (\d+[._]\d+)/', $userAgent, $matches))
    {
        $result['osName']    = 'iOS';
        $result['osVersion'] = str_replace('_', '.', $matches[1]);
    }
    elseif (preg_match('/Android (\d+[\.\d]*)/', $userAgent, $matches))
    {
        $result['osName']    = 'Android';
        $result['osVersion'] = $matches[1];
    }
    elseif (preg_match('/CrOS/', $userAgent))
    {
        $result['osName'] = 'Chrome OS';
    }
    elseif (preg_match('/Linux/', $userAgent))
    {
        $result['osName'] = 'Linux';
    }

    // ========================================================================
    // Device type detection
    // ========================================================================
    if (preg_match('/iPad/', $userAgent))
    {
        $result['deviceType'] = 'tablet';
    }
    elseif (preg_match('/iPhone|iPod/', $userAgent))
    {
        $result['deviceType'] = 'mobile';
    }
    elseif (preg_match('/Android/', $userAgent))
    {
        // Android tablets typically don't have "Mobile" in the UA
        if (preg_match('/Mobile/', $userAgent))
        {
            $result['deviceType'] = 'mobile';
        }
        else
        {
            $result['deviceType'] = 'tablet';
        }
    }
    elseif (preg_match('/Windows Phone/', $userAgent))
    {
        $result['deviceType'] = 'mobile';
    }
    else
    {
        $result['deviceType'] = 'desktop';
    }

    // Return everything that was worked out.
    return $result;
}
