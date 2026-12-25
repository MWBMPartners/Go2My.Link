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
 * 📋 Go2My.Link — Data Subject Rights Functions
 * ============================================================================
 *
 * Implements GDPR/CCPA data subject rights:
 *   - Data export (Article 20 / CCPA right to know)
 *   - Data deletion (Article 17 / CCPA right to delete)
 *   - Data anonymisation
 *   - Consent history
 *
 * Dependencies: db_connect.php, db_query.php, settings.php, email.php,
 *               security.php, auth.php, data_export.php; the data export's click counts also
 *               need analytics.php and entitlements.php (without the plan code
 *               every plan gets the 30-day count)
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.7.0
 * @since      Phase 6
 *
 * 📖 References:
 *     - GDPR Art 17: https://gdpr-info.eu/art-17-gdpr/
 *     - GDPR Art 20: https://gdpr-info.eu/art-20-gdpr/
 *     - CCPA:        https://oag.ca.gov/privacy/ccpa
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

// How retention settings are limited, shared with the Privacy Policy (#253).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'retention_numbers.php';
// The masked form of e-mail addresses in logs, and the server-log writer (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// Saved contact-form messages, matched to an account by e-mail address (#352).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'contact_messages.php'; // Used by export and erasure.

// The addresses of our own sites on the copy that is running (#294).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'main_site_url.php';

// Who may use the test copies (#357): exported and erased with the account.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_gate.php'; // Used by export and erasure.

// What goes into the data download, section by section (#366).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'data_export.php'; // Used by export.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'api_key_notices.php'; // Whether a withdrawn key's date is stored (#438).

// The ending of an export file that is still being written.
const G2ML_EXPORT_PART_ENDING = '.part'; // Renamed away once the file is whole.

// ============================================================================
// 📦 Request Data Export
// ============================================================================

/**
 * Gather the person's data and create a downloadable JSON export file.
 *
 * Holds data from: tblUsers, tblShortURLs (with tblCategories and tblTags),
 * tblConsentRecords, tblUserSessions, tblDataDeletionRequests, tblAPIKeys,
 * tblUserAccountTypes, tblOrganisations (more for an only member, with
 * tblOrgShortDomains and tblOrgDomains), tblOrgInvitations and
 * tblContactMessages (both only for the account's confirmed e-mail address,
 * #352), tblTestCopyAccess (#357), tblLinksPages and tblLinksPageItems (#219).
 *
 * It does NOT hold everything: secrets, staff notes, other people's details,
 * security counters, the activity, error and API request logs and detailed
 * visitor statistics are left out (#366, D-096). The Export page names them.
 * Change that list when this function changes.
 *
 * @param  int   $userUID  The user requesting the export
 * @return array           ['success' => bool, 'requestUID' => int|null, 'error' => string|null]
 */
function g2ml_requestDataExport(int $userUID): array
{
    // Only where the files are cleaned up again; never on a test copy (#371).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';

    // Refused before anything is read, written or e-mailed.
    if (!g2ml_dataDownloadsAllowed())
    {
        // Say where to go instead.
        return ['success' => false, 'error' => g2ml_dataDownloadsRefusedText()];
    }

    // Open the database connection.
    $db = getDB();

    // Report when the database is not available.
    if ($db === null)
    {
        return ['success' => false, 'error' => 'Database unavailable'];
    }

    // Check for pending/processing export request
    $sql  = "SELECT `requestUID` FROM `tblDataDeletionRequests`
             WHERE `userUID` = ? AND `requestType` = 'export'
               AND `status` IN ('pending', 'processing')
             LIMIT 1";
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $userUID);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Refuse when an export is already waiting or being made for this person.
    if ($existing !== null)
    {
        return ['success' => false, 'error' => 'An export request is already in progress'];
    }

    // The finished export file while no request row points at it yet.
    $unrecordedFile = null;

    try
    {
        // Gather user profile data
        $userData = [];

        // Every column named: never the password hash, codes, two-step secrets,
        // failed sign-in counts, locks or staff notes (#366). Whether two-step
        // sign-in is on is the person's own setting, so it is included.
        $sql  = "SELECT `userUID`, `orgHandle`, `username`, `email`, `firstName`, `lastName`, `displayName`,
                        `avatarPath`, `timezone`, `locale`, `role`, `isActive`, `isSuspended`,
                        `emailVerified`, `emailVerifiedAt`, `passwordChangedAt`, `twoFactorEnabled`,
                        `lastLoginAt`, `lastLoginIP`, `createdAt`, `updatedAt`
                 FROM `tblUsers` WHERE `userUID` = ?";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $userUID);
        $stmt->execute();
        $userData['profile'] = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // The display choice saved on the account (#354); null when there is
        // none, or the database has no column for it yet.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_query.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'display.php';
        $userData['profile']['displayPrefs'] = g2ml_displayAccountStored($userUID);

        // When the Terms were accepted, and which version (#355). Both are null
        // for an account that never recorded it, or before migration 056.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'terms.php';
        // The answer when there is nothing to read.
        $acceptance = ['termsAcceptedAt' => null, 'termsVersion' => null];

        // Only a database with the columns can be asked.
        if (g2ml_termsColumnsExist($db))
        {
            // Read this person's two values.
            $stmt = $db->prepare('SELECT `termsAcceptedAt`, `termsVersion` FROM `tblUsers` WHERE `userUID` = ?');
            // The account's number.
            $stmt->bind_param('i', $userUID);
            // Run it.
            $stmt->execute();
            // Take the one row.
            $row = $stmt->get_result()->fetch_assoc();
            // Finished with the statement.
            $stmt->close();

            // An account that exists gives a row.
            if (is_array($row))
            {
                // Use what is stored.
                $acceptance = $row;
            }
        }

        // Add both to the profile.
        $userData['profile'] = array_merge((array) $userData['profile'], $acceptance);

        // Short links. Click counts follow the person's statistics window
        // (#259, decision D-048; legal review still to confirm it). Every link
        // is still exported; they are read a few at a time as the file is
        // written (data_export.php).
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_query.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'analytics.php';

        // Read which organisation the person belongs to.
        $sql  = "SELECT `orgHandle` FROM `tblUsers` WHERE `userUID` = ?";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $userUID);
        $stmt->execute();
        $orgRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // The organisation decides the plan; none means the shared default one.
        $planOrgHandle = '[default]';

        // isset() checks both that the row came back and that it names one.
        if (isset($orgRow['orgHandle']))
        {
            // Their organisation.
            $planOrgHandle = (string) $orgRow['orgHandle'];
        }

        // Work out how far back their click statistics may go, on their organisation's plan.
        $windowDays  = g2ml_analyticsWindowDays($planOrgHandle, $userUID);
        $clicksSince = g2ml_analyticsEarliestAllowed($windowDays, time());

        // Add their short links, with click counts from that date on.
        $userData['short_urls'] = g2ml_exportShortLinks($db, $userUID, $clicksSince);

        // Gather consent records
        // The session ID stored with a choice is left out.
        $sql  = "SELECT `consentType`, `consentGiven`, `consentMethod`, `jurisdiction`,
                        `consentVersion`, `ipAddress`, `userAgent`, `createdAt`, `expiresAt`
                 FROM `tblConsentRecords` WHERE `userUID` = ? ORDER BY `createdAt` DESC";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $userUID);
        $stmt->execute();
        $userData['consent_records'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        // Gather sessions (exclude tokens for security)
        $sql  = "SELECT `sessionUID`, `deviceInfo`, `ipAddress`, `userAgent`,
                        `isActive`, `createdAt`, `lastActivityAt`, `expiresAt`
                 FROM `tblUserSessions` WHERE `userUID` = ? ORDER BY `createdAt` DESC";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $userUID);
        $stmt->execute();
        $userData['sessions'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        // Gather contact-form messages sent from this account's address
        // (#352). Only a confirmed address counts: otherwise somebody who
        // signed up with another person's address could read their messages.
        // The account's address and whether it is confirmed.
        $sql  = "SELECT `email`, `emailVerified` FROM `tblUsers` WHERE `userUID` = ?";
        $stmt = $db->prepare($sql); // Prepare it.
        $stmt->bind_param('i', $userUID); // The account number.
        $stmt->execute(); // Run it.
        $accountRow = $stmt->get_result()->fetch_assoc(); // The one row.
        $stmt->close(); // Release it.

        // Empty until a message is found.
        $userData['contact_messages'] = [];

        // The account exists and its address is confirmed.
        if ($accountRow !== null && (int) $accountRow['emailVerified'] === 1)
        {
            // The address to look for.
            $accountEmail = (string) $accountRow['email'];
            // The database narrows the search; the exact test follows.
            $sql  = "SELECT `senderName`, `senderEmail`, `subject`, `messageText`, `emailStatus`, `sourceCopy`,
                            `receivedAt`, `handledAt`
                     FROM `tblContactMessages` WHERE `senderEmail` = ? ORDER BY `receivedAt`, `messageUID`";

            // This try holds the one query on this table, nothing else.
            try
            {
                $stmt = $db->prepare($sql); // Prepare it.
                $stmt->bind_param('s', $accountEmail); // The address.
                $stmt->execute(); // Run it.
                $messageRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); // Every candidate.
                $stmt->close(); // Release it.
            }
            catch (\mysqli_sql_exception $e) // The database refused.
            {
                // Any fault but a missing table fails the export, as before.
                if (!g2ml_contactMessageTableMissing($e)) // Something else.
                {
                    throw $e; // Handled by the outer catch.
                }

                $messageRows = []; // No table, so no messages.
                g2ml_serverLog('[Go2My.Link] WARNING: data export found no contact message table; apply migration 055 (#352).'); // Say so.
            }

            // Look at each one.
            foreach ($messageRows as $messageRow)
            {
                // Only the very same address, never a look-alike.
                if (g2ml_contactMessageIsFrom((string) $messageRow['senderEmail'], $accountEmail))
                {
                    $userData['contact_messages'][] = $messageRow; // Theirs.
                }
            }
        }

        // The test sites the person is named for (#357); none without the table.
        $userData['test_site_access'] = g2ml_testAccessExport($db, $userUID); // Copy names and dates.

        // Privacy requests, API keys (never the key), account types and the
        // organisation (#366).
        $userData['rights_requests'] = g2ml_exportRightsRequests($db, $userUID);
        $userData['api_keys']        = g2ml_exportAPIKeys($db, $userUID);
        $userData['account_types']   = g2ml_exportAccountTypes($db, $userUID);
        $userData['organisation']    = g2ml_exportOrganisation($db, $userUID);

        // Invitations sent to them, found only by a confirmed address.
        $userData['invitations_received'] = [];

        // The account exists and its address is confirmed.
        if ($accountRow !== null && (int) $accountRow['emailVerified'] === 1)
        {
            // Look them up.
            $userData['invitations_received'] = g2ml_exportInvitationsReceived($db, (string) $accountRow['email']);
        }

        // LinksPages (#219) with the person's own HTML and CSS (#366), and the
        // links on them. Read a few at a time as the file is written.
        $userData['linkspages']      = g2ml_exportLinksPages($db, $userUID);
        $userData['linkspage_items'] = g2ml_exportLinksPageItems($db, $userUID);

        // Write JSON export
        $exportDir = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports';

        if (!is_dir($exportDir))
        {
            // A failure here shows up as a failed write below.
            @mkdir($exportDir, 0750, true);
        }

        // A random ending, so two requests in the same second never share a
        // file: https://www.php.net/manual/en/function.random-bytes.php
        $filename = 'export_' . $userUID . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.json';
        $filepath = $exportDir . DIRECTORY_SEPARATOR . $filename;

        // Made a piece at a time, as the writer below asks for it (#366).
        $jsonContent = g2ml_exportJSONPieces([
            'export_date'    => date('Y-m-d\TH:i:s\Z'),
            'export_version' => '1.1',
            'service'        => 'Go2My.Link',
            'user_uid'       => $userUID,
            'data'           => $userData,
        ]);

        // No request row, e-mail or "ready" message unless the whole file was
        // saved (#311). With no row stored, the person can simply try again.
        if (!g2ml_writeExportFile($filepath, $jsonContent))
        {
            if (function_exists('__'))
            {
                return ['success' => false, 'error' => __('export.error_write')];
            }

            // Report that the export file could not be saved, using the plain-English fallback because the translator is not loaded.
            return ['success' => false, 'error' => 'Your export file could not be saved, so it is not ready. Please try again. If this keeps happening, please contact us.'];
        }

        // Until its request row is stored, a failure must take the file away.
        $unrecordedFile = $filepath;

        // Calculate expiry
        if (function_exists('getSetting'))
        {
            // The same limits as the clean-up and the Privacy Policy (#253).
            $expiryHours = g2ml_retentionExportHours(getSetting('compliance.data_export_expiry_hours', 48));
        }
        else
        {
            // The seeded default.
            $expiryHours = 48;
        }

        // Work out when the download stops being available.
        $expiresAt   = date('Y-m-d H:i:s', strtotime("+{$expiryHours} hours"));

        // Create request record
        $sql = "INSERT INTO `tblDataDeletionRequests`
                (`userUID`, `requestType`, `status`, `exportFilePath`, `exportExpiresAt`)
                VALUES (?, 'export', 'completed', ?, ?)";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('iss', $userUID, $filepath, $expiresAt);
        $stmt->execute();
        $requestUID = $stmt->insert_id;
        $stmt->close();

        // The row now points at the file, so the usual clean-up covers it.
        $unrecordedFile = null;

        // Update processedAt
        $sql = "UPDATE `tblDataDeletionRequests` SET `processedAt` = NOW(), `status` = 'completed'
                WHERE `requestUID` = ?";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $requestUID);
        $stmt->execute();
        $stmt->close();

        // Send email notification
        if (function_exists('g2ml_sendEmail')) // The profile is always an array by now: it was merged with the terms answer above.
        {
            $email = $userData['profile']['email'];
            if (isset($userData['profile']['displayName'])) // The person has a display name.
            {
                $exportGreetingName = $userData['profile']['displayName']; // Greet them by it.
            }
            else // No display name stored.
            {
                $exportGreetingName = $userData['profile']['firstName']; // Greet them by first name instead.
            }
            g2ml_sendEmail($email, 'Your Data Export is Ready', 'data_export_ready', [ // Tell them the export is ready.
                'displayName' => $exportGreetingName,
                'downloadURL' => g2ml_currentSiteURL('admin', '/privacy/export?download=' . $requestUID),
                'expiryHours' => $expiryHours,
            ]);
        }

        // Write the request to the activity log when the logger is loaded.
        if (function_exists('logActivity'))
        {
            logActivity('data_export_requested', 'success', null, [
                'userUID' => $userUID,
                'logData' => ['requestUID' => $requestUID],
            ]);
        }

        // Report success with the number of the request.
        return ['success' => true, 'requestUID' => $requestUID];
    }
    catch (\Throwable $e)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_requestDataExport failed: ' . $e->getMessage());

        // A finished file that no request row points at is removed.
        if ($unrecordedFile !== null)
        {
            // Take it away.
            g2ml_removeExportFile($unrecordedFile);
        }

        // Tell the caller the export failed, without showing the cause.
        return ['success' => false, 'error' => 'Export failed. Please try again later.'];
    }
}

/**
 * Whether the copy and request running now are a test copy or test address (#371).
 *
 * @return bool  False for a copy nothing identifies, at an ordinary address.
 */
function g2ml_dataDownloadsRefusedOnTestCopy(): bool
{
    // The copy rules.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';

    // Used when page_init.php has not been loaded.
    $environment = 'production';

    // The page start-up has worked it out.
    if (function_exists('g2ml_getEnvironment'))
    {
        $environment = g2ml_getEnvironment(); // Use its answer.
    }

    return g2ml_dataDownloadsOnTestCopy(g2ml_currentCopyChannel(), $environment); // Decide.
}

/**
 * What a person is told where data downloads are refused (#371). Only a test
 * copy points to the live site: a copy nothing identifies may be that site.
 * Neither sentence says whether anything was attempted.
 *
 * @return string  The sentences, in the page's language where possible.
 */
function g2ml_dataDownloadsRefusedText(): string
{
    // On a test copy: where to go instead.
    if (g2ml_dataDownloadsRefusedOnTestCopy())
    {
        return g2ml_dataDownloadsWords('export.notice_test_copy', 'This copy of the site cannot make or send data downloads. Sign in on the live site, admin.go2my.link, and use the Export Your Data page there.');
    }

    // On a copy nothing identifies.
    return g2ml_dataDownloadsWords('export.notice_unidentified', 'Data downloads cannot be made or sent here at the moment. Please contact us.');
}

/**
 * One translated sentence, or the English given when translations are not loaded.
 *
 * @param  string $key      The translation key.
 * @param  string $english  The English.
 * @return string
 */
function g2ml_dataDownloadsWords(string $key, string $english): string
{
    // The translated sentence.
    if (function_exists('__'))
    {
        return __($key);
    }

    return $english;
}

/**
 * Save the export file, and say whether ALL of it was saved (#311).
 *
 * The text is written to "<file>.part", readable by the web server's own user
 * only (0600), and renamed to its real name once every byte is in. So a file
 * with the real name is always whole.
 *
 * A write can fail outright (no permission, no folder) or stop part way (disk
 * full), and making the content can fail part way too (a database read, or a
 * value that cannot be turned into JSON). The part file is then removed. It is
 * removed too if PHP stops with a fatal error while writing (a shutdown
 * function). If the process is killed outright nothing in it can run, and the
 * timed clean-up removes the part file a few hours later
 * (g2ml_retentionSweepStrayExportFiles() in cron.php).
 *
 * An existing file or part file is never written over or removed.
 *
 * @param  string                $filepath  Where to save the finished file.
 * @param  string|false|iterable $content   The file's text, whole or in pieces
 *                                          (g2ml_exportJSONPieces()); false, as
 *                                          the whole or as a piece, if it could
 *                                          not be built.
 * @return bool                  True only when every byte was written and the
 *                               file has its real name.
 * @throws \Throwable            Whatever making a piece threw, after the part
 *                               file has been removed.
 */
function g2ml_writeExportFile(string $filepath, string|false|iterable $content): bool
{
    // Content that could not be built at all.
    if ($content === false)
    {
        // Say why.
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_writeExportFile — the export could not be turned into JSON: ' . json_last_error_msg());
        return false;
    }

    // One piece of text is written the same way as many.
    if (is_string($content))
    {
        // A list of one.
        $content = [$content];
    }

    // Somebody else's finished file is left alone.
    if (file_exists($filepath))
    {
        // Say which (its name only).
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_writeExportFile — the export file already exists: ' . basename($filepath));
        return false;
    }

    // Where the text goes until it is complete.
    $partPath = $filepath . G2ML_EXPORT_PART_ENDING;

    // New files are made without any access for other users from the first
    // moment: https://www.php.net/manual/en/function.umask.php
    $previousMask = umask(0077);
    // 'x' fails if the file is already there, so two writers never share one.
    // @ keeps PHP's own warning (which names the full path) off the page; the
    // failure is logged just below. https://www.php.net/manual/en/function.fopen.php
    $handle = @fopen($partPath, 'xb');
    // Put the process's own setting back.
    umask($previousMask);

    // It could not be made: no folder, no permission, or it is already there.
    if ($handle === false)
    {
        // Nothing was made here, so nothing is removed.
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_writeExportFile — the export file could not be created: ' . basename($filepath));
        return false;
    }

    // Remember that this part file is being written, until this function is
    // done with it.
    $GLOBALS['_g2ml_export_parts'][$partPath] = true;
    // Runs even after a fatal error; it does nothing once the file is finished
    // with. https://www.php.net/manual/en/function.register-shutdown-function.php
    register_shutdown_function('g2ml_removeAbandonedExportPart', $partPath);

    // Owner read and write only, whatever the folder's own defaults say. A file
    // system that cannot change this still has the mask above.
    @chmod($partPath, 0600);

    // Nothing has gone wrong yet.
    $complete = true;

    // Making a piece may throw (a database read).
    try
    {
        // One piece at a time.
        foreach ($content as $piece)
        {
            // This piece could not be built.
            if ($piece === false)
            {
                // Say why.
                g2ml_serverLog('[Go2My.Link] ERROR: g2ml_writeExportFile — the export could not be turned into JSON: ' . json_last_error_msg());
                // The file is not whole.
                $complete = false;
                // Stop writing.
                break;
            }

            // Fewer bytes than asked for means the write failed.
            if (@fwrite($handle, $piece) !== strlen($piece))
            {
                // The file is not whole.
                $complete = false;
                // Stop writing.
                break;
            }
        }
    }
    catch (\Throwable $fault) // Making the content failed.
    {
        // Close the part file.
        fclose($handle);
        // Take it away.
        g2ml_removeExportFile($partPath);
        // Nothing is left for the shutdown function.
        unset($GLOBALS['_g2ml_export_parts'][$partPath]);
        // The caller reports the failure.
        throw $fault;
    }

    // A failed close can also mean unsaved bytes.
    if (!fclose($handle))
    {
        // Treat it as not saved.
        $complete = false;
    }

    // Give a whole file its real name: https://www.php.net/manual/en/function.rename.php
    if ($complete && @rename($partPath, $filepath))
    {
        // Nothing is left for the shutdown function.
        unset($GLOBALS['_g2ml_export_parts'][$partPath]);
        return true;
    }

    // Say which file (its name only).
    g2ml_serverLog('[Go2My.Link] ERROR: g2ml_writeExportFile — the export file could not be written in full: ' . basename($filepath));

    // Take the part file away.
    g2ml_removeExportFile($partPath);
    // Nothing is left for the shutdown function.
    unset($GLOBALS['_g2ml_export_parts'][$partPath]);

    return false;
}

/**
 * Shutdown function: remove a part file that g2ml_writeExportFile() was still
 * writing when PHP stopped (a fatal error, or the time limit).
 *
 * @param  string $partPath  The part file.
 * @return void
 */
function g2ml_removeAbandonedExportPart(string $partPath): void
{
    // Only a file still being written; a finished one is already dealt with.
    if (isset($GLOBALS['_g2ml_export_parts'][$partPath]))
    {
        // Take it away.
        g2ml_removeExportFile($partPath);
    }
}

/**
 * Remove an export file that is not wanted, if anything is there.
 *
 * @param  string $filepath  The file.
 * @return void
 */
function g2ml_removeExportFile(string $filepath): void
{
    // Ask the file system again, not PHP's memory of it.
    clearstatcache(true, $filepath);

    // Only a file or a link, never a folder.
    if (is_file($filepath) || is_link($filepath))
    {
        // Remove it.
        @unlink($filepath);
    }
}

// ============================================================================
// 📥 Handle Data Export Download (#162)
// ============================================================================
//
// The admin dashboard page pages/privacy/export/index.php links to (and
// g2ml_requestDataExport()'s own email above sends) a download URL of the
// form /privacy/export?download=<requestUID>. The router
// (web/Go2My.Link/_admin/public_html/index.php, Step 5b) calls
// g2ml_handleDataExportDownloadRequest() below for it before any page HTML is
// produced, so the file is sent with its own headers at the same URL the page
// and the email promise.
// ============================================================================

/**
 * Look up a data-export request row for download, scoped to the CURRENT user
 * in the SAME prepared statement as the ownership check.
 *
 * ⚠️ IDOR guard (#162): requestUID is NEVER trusted alone — every caller must
 * also supply the authenticated session's own userUID, and both are matched
 * in one WHERE clause. A requestUID that exists but belongs to a DIFFERENT
 * user therefore returns null here — indistinguishable from a requestUID
 * that does not exist at all, which is exactly the non-disclosure behaviour
 * g2ml_handleDataExportDownloadRequest() needs.
 *
 * @param  int $requestUID  The requestUID from ?download=.
 * @param  int $userUID     The CURRENT authenticated user's userUID (never
 *                          client-supplied).
 * @return array|null|false The row (requestUID, status, exportFilePath,
 *                          exportExpiresAt), null if no matching row exists
 *                          for THIS user, or false on a DB error.
 */
function g2ml_findExportRequestForDownload(int $requestUID, int $userUID): array|null|false
{
    return dbSelectOne(
        "SELECT requestUID, status, exportFilePath, exportExpiresAt
         FROM tblDataDeletionRequests
         WHERE requestUID = ? AND userUID = ? AND requestType = 'export'
         LIMIT 1",
        'ii',
        [$requestUID, $userUID]
    );
}

/**
 * PURE — determine whether an export-request row (already ownership-scoped
 * by g2ml_findExportRequestForDownload()) is in a downloadable state.
 *
 * A row is downloadable only when ALL of the following hold:
 *   - it is not null/false (not found, wrong owner, or a DB error);
 *   - status is exactly 'completed' (pending/processing/rejected are refused);
 *   - exportFilePath is a non-empty string;
 *   - exportExpiresAt is a non-empty, parseable timestamp still in the future
 *     (an expired or missing expiry is refused).
 *
 * No I/O, no superglobals — safe to unit test without a database.
 *
 * @param  array|null|false $requestRow  A row from
 *                                       g2ml_findExportRequestForDownload(),
 *                                       or null/false as that function
 *                                       returns for "not found"/"DB error".
 * @return bool
 *
 * @phpstan-assert-if-true array $requestRow
 */
function g2ml_isExportRequestDownloadable(array|null|false $requestRow): bool
{
    if (!is_array($requestRow))
    {
        return false;
    }

    if (isset($requestRow['status'])) // The request has a status.
    {
        $requestStatus = $requestRow['status']; // Use it.
    }
    else // No status stored.
    {
        $requestStatus = ''; // Treat it as not completed.
    }
    if ($requestStatus !== 'completed')
    {
        return false;
    }

    if (isset($requestRow['exportFilePath'])) // The request names its export file.
    {
        $exportFilePath = $requestRow['exportFilePath']; // Use it.
    }
    else // No file recorded.
    {
        $exportFilePath = null; // Treat it as none.
    }

    // A file name that is not text, or is empty, cannot be downloaded.
    if (!is_string($exportFilePath) || $exportFilePath === '')
    {
        return false;
    }

    if (isset($requestRow['exportExpiresAt'])) // The request records when the export expires.
    {
        $exportExpiresAt = $requestRow['exportExpiresAt']; // Use it.
    }
    else // No expiry recorded.
    {
        $exportExpiresAt = null; // Treat it as none.
    }

    // An expiry time that is not text, or is empty, cannot be downloaded.
    if (!is_string($exportExpiresAt) || $exportExpiresAt === '')
    {
        return false;
    }

    // Read the expiry time as a point in time.
    $expiryTimestamp = strtotime($exportExpiresAt);

    // An expiry time that cannot be read is not downloadable.
    if ($expiryTimestamp === false)
    {
        return false;
    }

    // An export that has expired is not downloadable.
    if ($expiryTimestamp <= time())
    {
        return false;
    }

    return true;
}

/**
 * Redirect back to the privacy export page with a single, generic,
 * non-disclosing error flag.
 *
 * Used for EVERY rejection reason (not found, wrong owner, wrong status,
 * expired, or a corrupted/missing file all land here via the SAME code path)
 * so the response can never be used as an oracle for whether a given
 * requestUID exists or who owns it (#162 IDOR guard).
 *
 * Called from g2ml_handleDataExportDownloadRequest() and
 * g2ml_streamExportDownload(), which only ever run from the router's Step 5b,
 * before any page HTML is produced.
 *
 * @return void  Always exits — never returns.
 */
function g2ml_redirectExportDownloadError(): void
{
    header('Location: /privacy/export?export_error=1');
    exit;
}

/**
 * Stream a validated, ownership-checked export file to the browser as a JSON
 * download, log the download, then exit.
 *
 * NOT pure — sends headers, echoes output, calls exit(). Callers MUST have
 * already confirmed g2ml_isExportRequestDownloadable($requestRow) === true
 * and that $requestRow was resolved via g2ml_findExportRequestForDownload()
 * scoped to the CURRENT userUID — never call this with an unverified row.
 *
 * The stored exportFilePath is never client-supplied (see
 * g2ml_requestDataExport() above), but is still confined to the expected
 * exports directory via realpath() before being opened, as defence in depth
 * against a corrupted or tampered path ever escaping it.
 *
 * @param  array $requestRow  A downloadable row from
 *                            g2ml_findExportRequestForDownload().
 * @param  int   $userUID     The current, authenticated user (for the
 *                            activity log).
 * @return void               Always exits — never returns.
 */
function g2ml_streamExportDownload(array $requestRow, int $userUID): void
{
    $requestUID     = (int) $requestRow['requestUID'];
    $exportFilePath = (string) $requestRow['exportFilePath'];

    // Work out the real, resolved paths of the exports folder and of the file.
    $exportsDirectory     = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports';
    $realExportsDirectory = realpath($exportsDirectory);
    $realFilePath         = realpath($exportFilePath);

    // When either path does not exist, log it, send the person to the error page and stop.
    if ($realExportsDirectory === false || $realFilePath === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_streamExportDownload — export file missing on disk for requestUID ' . $requestUID);
        g2ml_redirectExportDownloadError();
        return;
    }

    // The exports folder as a prefix, ending in a separator.
    $confinedPrefix = $realExportsDirectory . DIRECTORY_SEPARATOR;

    // When the file is not inside the exports folder, log it, send the person to the error page and stop.
    if (strncmp($realFilePath, $confinedPrefix, strlen($confinedPrefix)) !== 0)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_streamExportDownload — exportFilePath escapes the exports directory for requestUID ' . $requestUID);
        g2ml_redirectExportDownloadError();
        return;
    }

    // Opened, not read into memory: a large export is sent a piece at a time.
    $exportHandle = @fopen($realFilePath, 'rb');

    // The file could not be opened.
    if ($exportHandle === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_streamExportDownload — could not read export file for requestUID ' . $requestUID);
        g2ml_redirectExportDownloadError();
        return;
    }

    // Write the download to the activity log when the logger is loaded.
    if (function_exists('logActivity'))
    {
        logActivity('data_export_downloaded', 'success', null, [
            'userUID' => $userUID,
            'logData' => ['requestUID' => $requestUID],
        ]);
    }

    // The name the browser saves the file under.
    $downloadFilename = 'go2mylink-data-export-' . $requestUID . '.json';

    // Send the headers that make the browser save the file, and keep it out of caches.
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $downloadFilename . '"');
    header('Content-Length: ' . (string) filesize($realFilePath));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, private');

    // Send the file straight out rather than holding it in memory first (#292)
    if (function_exists('g2ml_stopOutputGuard'))
    {
        g2ml_stopOutputGuard();
    }

    // Send the file from disk to the browser: https://www.php.net/manual/en/function.fpassthru.php
    fpassthru($exportHandle);
    // Close the file.
    fclose($exportHandle);

    // End the request, because the file has been sent.
    exit;
}

/**
 * Handle a GET ?download=<requestUID> request against the /privacy/export
 * route (#162).
 *
 * Called from the router (web/Go2My.Link/_admin/public_html/index.php,
 * Step 5b) before any page HTML is produced, because it sends its own
 * headers and the file, then exits.
 *
 * Reuses the page's own requireAuth() guard, then re-verifies ownership by
 * matching BOTH requestUID and the session's userUID in the SAME prepared
 * statement (g2ml_findExportRequestForDownload()) — requestUID is NEVER
 * trusted alone. Only a 'completed', unexpired request is streamed; every
 * other outcome (not found, wrong owner, wrong status, expired, unreadable
 * file) redirects to a single generic error state so the response can never
 * disclose whether a given requestUID exists or who owns it.
 *
 * @return void  Always exits — never returns.
 */
function g2ml_handleDataExportDownloadRequest(): void
{
    requireAuth();

    // Find who is signed in.
    $currentUser = getCurrentUser();

    // Send anyone not signed in to the error page.
    if ($currentUser === null)
    {
        g2ml_redirectExportDownloadError();
        return;
    }

    // The signed-in person's number.
    $userUID = (int) $currentUser['userUID'];

    // A test copy hands out no files either (#371); the page it goes back to says why.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';

    // Refused here: nothing is read, and nothing is logged as downloaded.
    if (!g2ml_dataDownloadsAllowed())
    {
        // Back to the Export page, without the "link unavailable" message.
        header('Location: /privacy/export');
        exit;
    }

    // Start with no request number.
    $rawRequestUID = '';

    // Take the request number from the address when it is given as text.
    if (isset($_GET['download']) && is_string($_GET['download']))
    {
        $rawRequestUID = $_GET['download'];
    }

    // Send the person to the error page when the number is empty or not made only of digits.
    if ($rawRequestUID === '' || !ctype_digit($rawRequestUID))
    {
        g2ml_redirectExportDownloadError();
        return;
    }

    // The request number as a whole number.
    $requestUID = (int) $rawRequestUID;

    // Send the person to the error page when the number is not above zero.
    if ($requestUID <= 0)
    {
        g2ml_redirectExportDownloadError();
        return;
    }

    // Find the request, but only if it belongs to this person.
    $requestRow = g2ml_findExportRequestForDownload($requestUID, $userUID);

    // Send the person to the error page unless the export can still be downloaded.
    if (!g2ml_isExportRequestDownloadable($requestRow))
    {
        g2ml_redirectExportDownloadError();
        return;
    }

    // Send the file to the person.
    g2ml_streamExportDownload($requestRow, $userUID);
}

// ============================================================================
// 🔗 What happens to short links on erasure (#246 — D-017, D-021)
// ============================================================================
// One choice covers all of a person's links. The values are the ones stored in
// tblDataDeletionRequests.linkChoice. 'off' is the default (D-017).
// 📖 Reference: docs/decisions/D-017-erased-account-links.md
// 📖 Reference: docs/decisions/D-021-kept-links-one-choice.md
// ============================================================================

// The link choice used when none is given: switch the links off.
const G2ML_LINK_CHOICE_DEFAULT = 'off';

// Every link choice that is allowed.
const G2ML_LINK_CHOICES = ['off', '30_days', '90_days', '1_year', 'forever'];

/**
 * The test for "this link is the person's own, not an organisation's" (D-022),
 * as a fixed SQL fragment. The table must be aliased `s`, and the one
 * placeholder takes the person's userUID. Nothing from a request is ever put
 * into it. Used by g2ml_applyLinkChoiceOnErasure() and g2ml_eraseActivityLog(),
 * so both always agree on whose links are whose.
 */
const G2ML_ERASURE_THEIR_OWN_LINK_SQL = "(`s`.`orgHandle` = '[default]' OR NOT EXISTS (
                        SELECT 1 FROM `tblUsers` AS `m`
                        WHERE `m`.`orgHandle` = `s`.`orgHandle`
                          AND `m`.`userUID` <> ?
                          AND `m`.`isActive` = 1))";

/**
 * PURE — is this one of the five link choices a person may make?
 *
 * @param  string $linkChoice
 * @return bool
 */
function g2ml_isValidLinkChoice(string $linkChoice): bool
{
    return in_array($linkChoice, G2ML_LINK_CHOICES, true);
}

/**
 * The sentence that tells the person what their choice means, used on the
 * Delete Account page and in the confirmation email.
 *
 * An unrecognised value is described as 'off', because that is what
 * g2ml_applyLinkChoiceOnErasure() does with it.
 *
 * @param  string $linkChoice  One of G2ML_LINK_CHOICES.
 * @return string              Translated sentence (English if translations are unavailable).
 */
function g2ml_linkChoiceSummary(string $linkChoice): string
{
    $fallbacks = [
        'off'     => 'Your short links are switched off when your account is erased.',
        '30_days' => 'Your short links keep working for 30 days after your account is erased, then stop.',
        '90_days' => 'Your short links keep working for 90 days after your account is erased, then stop.',
        '1_year'  => 'Your short links keep working for 1 year after your account is erased, then stop.',
        'forever' => 'Your short links keep working for ever. A link with its own expiry date still stops on that date.',
    ];

    // Describe the default choice when the one given is not a known choice.
    if (!g2ml_isValidLinkChoice($linkChoice))
    {
        $linkChoice = G2ML_LINK_CHOICE_DEFAULT;
    }

    // Use the translated sentence when the translator is loaded.
    if (function_exists('__'))
    {
        return __('delete.links_summary_' . $linkChoice);
    }

    return $fallbacks[$linkChoice];
}

/**
 * Apply the person's link choice to their short links, then disconnect every
 * one of those links from them. Called ONLY from g2ml_anonymiseUserData(),
 * inside its transaction. Any failure throws, so the whole erasure rolls back.
 *
 * WHOSE LINKS ARE THEY? A link the person created is treated as THEIRS unless
 * it sits in an organisation (not '[default]') that still has at least one
 * other active member. Such a link belongs to the organisation: the choice
 * does not touch it, because one person leaving must not stop the
 * organisation's links.
 *
 * THEIR links:
 *   - 'off' (and any unrecognised value): links that are on are switched off.
 *   - a period: links that are on get an end date that far from NOW (the
 *     moment of erasure, not of the request). An end date that is already
 *     sooner is left alone.
 *   - 'forever': neither the switch nor the end date changes.
 *   - Links that were already off are never switched on or given a new date.
 *
 * Then, for the disconnecting:
 *   - THEIR links lose createdByUserUID, createdViaAPIKeyUID, title and
 *     urlNotes. None of these affects where the link goes.
 *   - ORGANISATION links lose createdByUserUID and createdViaAPIKeyUID only;
 *     the title and notes are the organisation's.
 *
 * destinationURL and the UTM columns are kept as the person entered them (the
 * link cannot work without the address). The activity log is dealt with by
 * g2ml_eraseActivityLog() (#247), which runs before this function.
 *
 * A link staff have blocked (#325) counts as switched on when it was on before
 * the block (staffPreviousIsActive = 1), so the choice still applies to it once
 * the block is removed (D-026).
 *
 * Running this twice is harmless: after the first run no link carries the
 * person's userUID, so a later run changes nothing and no period is restarted.
 *
 * The end date is worked out from UTC_TIMESTAMP(), because
 * sp_lookupShortURL compares endDate with NOW() in the UTC time zone.
 *
 * @param  mysqli $db          Open connection, inside a transaction.
 * @param  int    $userUID     The person being erased.
 * @param  string $linkChoice  One of G2ML_LINK_CHOICES.
 * @return void
 */
function g2ml_applyLinkChoiceOnErasure(mysqli $db, int $userUID, string $linkChoice): void
{
    $theirOwnLink = G2ML_ERASURE_THEIR_OWN_LINK_SQL;

    // The time added to the end date for each timed choice.
    $periods = [
        '30_days' => 'INTERVAL 30 DAY',
        '90_days' => 'INTERVAL 90 DAY',
        '1_year'  => 'INTERVAL 1 YEAR',
    ];

    // Start with no statement to run.
    $sql = null;

    // For a timed choice, give each of the person's own live links (including ones a staff member switched off that were live before) an end date that many days or years from now, unless it ends sooner already.
    if (isset($periods[$linkChoice]))
    {
        $newEnd = 'DATE_ADD(UTC_TIMESTAMP(), ' . $periods[$linkChoice] . ')';

        // The statement that sets the end dates, using the same end date in both places.
        $sql = "UPDATE `tblShortURLs` AS `s`
                SET `s`.`endDate` = " . $newEnd . "
                WHERE `s`.`createdByUserUID` = ?
                  AND (`s`.`isActive` = 1 OR `s`.`staffPreviousIsActive` = 1)
                  AND (`s`.`endDate` IS NULL OR `s`.`endDate` > " . $newEnd . ")
                  AND " . $theirOwnLink;
    }
    elseif ($linkChoice !== 'forever')
    {
        $sql = "UPDATE `tblShortURLs` AS `s`
                SET `s`.`isActive` = 0,
                    `s`.`staffPreviousIsActive` = IF(`s`.`staffDisabledAt` IS NULL, NULL, 0)
                WHERE `s`.`createdByUserUID` = ?
                  AND (`s`.`isActive` = 1 OR `s`.`staffPreviousIsActive` = 1)
                  AND " . $theirOwnLink;
    }

    // Run the statement when there is one.
    if ($sql !== null)
    {
        $stmt = $db->prepare($sql);
        $stmt->bind_param('ii', $userUID, $userUID);
        $stmt->execute();
        $stmt->close();
    }

    // Disconnect the person's own links.
    $sql = "UPDATE `tblShortURLs` AS `s`
            SET `s`.`createdByUserUID` = NULL, `s`.`createdViaAPIKeyUID` = NULL,
                `s`.`title` = NULL, `s`.`urlNotes` = NULL
            WHERE `s`.`createdByUserUID` = ?
              AND " . $theirOwnLink;
    $stmt = $db->prepare($sql);
    $stmt->bind_param('ii', $userUID, $userUID);
    $stmt->execute();
    $stmt->close();

    // Whatever still carries the person's userUID belongs to an organisation.
    $sql  = "UPDATE `tblShortURLs`
             SET `createdByUserUID` = NULL, `createdViaAPIKeyUID` = NULL
             WHERE `createdByUserUID` = ?";
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $userUID);
    $stmt->execute();
    $stmt->close();
}

// ============================================================================
// 🗑️ Request Data Deletion
// ============================================================================

/**
 * Create a pending data deletion request with a grace period.
 *
 * The deletion is NOT executed immediately — it enters a grace period
 * during which the user can cancel. After the grace period, an admin
 * (or automated process) executes the deletion.
 *
 * The link choice is only RECORDED here. Nothing happens to any link until
 * the account is erased, and cancelling the request leaves every link as it
 * was.
 *
 * The organisation choice (D-031) is asked only of a person who is, right
 * now, the only active member of an organisation other than '[default]'
 * (g2ml_soleOrganisationFor()). For them a given answer must be 'remove' or
 * 'keep' (anything else is refused); no answer at all stores NULL. The Delete
 * Account page always sends an answer when it asks. For everybody else the
 * answer is ignored and NULL is stored. Whether it applies is checked again at
 * erasure; a person who is the only member then but has no stored answer is
 * asked by e-mail (D-040, g2ml_eraseOrganisation()).
 *
 * The answer is stored WITH the organisation it is about (#379,
 * orgChoiceOrgHandle), and is only ever used for that organisation. It is
 * stored only when the page says which organisation it asked about
 * ($shownOrgHandle) and that is the one the person is the only member of now
 * (g2ml_orgChoiceFromForm()). When the page named a different one, or did not
 * name one at all, a "remove" is not stored: it may not be about this
 * organisation, so they are asked by e-mail at erasure instead. A "keep" with
 * no organisation named is stored against the organisation they are the only
 * member of now (D-160). Before
 * migration 059 the organisation cannot be stored, and the answer is saved
 * without it (see g2ml_orgChoiceAppliesTo()).
 *
 * @param  int         $userUID         The user requesting deletion
 * @param  string|null $reason          Optional reason for the request
 * @param  string      $linkChoice      What to do with their short links at erasure (G2ML_LINK_CHOICES)
 * @param  string|null $orgChoice       What to do with their organisation's details (G2ML_ORG_CHOICES)
 * @param  string|null $shownOrgHandle  The organisation the page asked about; null when not known
 * @return array                        ['success' => bool, 'requestUID' => int|null, 'graceDays' => int,
 *                                       'orgChoiceNotStored' => bool (an answer was given but not stored), 'error' => string|null]
 */
function g2ml_requestDataDeletion(int $userUID, ?string $reason = null, string $linkChoice = G2ML_LINK_CHOICE_DEFAULT, ?string $orgChoice = null, ?string $shownOrgHandle = null): array
{
    if (!g2ml_isValidLinkChoice($linkChoice))
    {
        if (function_exists('__'))
        {
            return ['success' => false, 'error' => __('delete.links_error_invalid')];
        }

        // Report that the link choice must be one of the allowed ones.
        return ['success' => false, 'error' => 'Please choose what should happen to your short links.'];
    }

    // Open the database connection.
    $db = getDB();

    // Report when the database is not available.
    if ($db === null)
    {
        return ['success' => false, 'error' => 'Database unavailable'];
    }

    $storedOrgChoice = null;
    // The organisation the stored answer is about (#379); none until one is stored.
    $storedOrgHandle = null;
    // Whether an answer was given but not stored, so the page can say so (#379).
    $orgChoiceNotStored = false;

    try
    {
        $soleOrganisation = g2ml_soleOrganisationFor($db, $userUID);
        // Whether migration 059 has added the column for the organisation.
        $orgColumnExists = g2ml_orgChoiceOrgColumnExists($db);
    }
    catch (\Throwable $e)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_requestDataDeletion could not check the organisation: ' . $e->getMessage());
        return ['success' => false, 'error' => 'Request failed. Please try again later.'];
    }

    // When the person is the only member of an organisation and gave an answer, check that the answer is allowed.
    if ($soleOrganisation !== null && $orgChoice !== null)
    {
        if (!g2ml_isValidOrgChoice($orgChoice))
        {
            if (function_exists('__'))
            {
                return ['success' => false, 'error' => __('delete.org_error_invalid')];
            }

            // Plain English for the same refusal.
            return ['success' => false, 'error' => 'Please choose what should happen to your organisation\'s details.'];
        }

        // Stored only when the page named the organisation they are the only member of now.
        $fromForm = g2ml_orgChoiceFromForm($orgChoice, $shownOrgHandle, (string) $soleOrganisation['orgHandle']);
        // The answer to store, or null.
        $storedOrgChoice = $fromForm['orgChoice'];
        // With the organisation it is about, or null.
        $storedOrgHandle = $fromForm['orgHandle'];
        // Whether an answer was given but not stored.
        $orgChoiceNotStored = $fromForm['notStored'];

        // Not stored: they are asked about their organisation by e-mail at erasure (D-040).
        if ($orgChoiceNotStored)
        {
            // Said in the error log too.
            g2ml_serverLog('[Go2My.Link] NOTICE: g2ml_requestDataDeletion did not store the organisation answer for user ' . $userUID . ', because the page asked about a different organisation from the one they are the only member of now, or did not say which organisation it asked about (#379).');
        }
    }

    // getSetting() lives in settings.php.
    if (function_exists('getSetting'))
    {
        // The same limits as the job and the Privacy Policy (#253).
        $graceDays = g2ml_retentionGraceDays(getSetting('compliance.data_deletion_grace_days', 30));
    }
    // Without settings.
    else
    {
        // The published default.
        $graceDays = 30;
    }

    // The check for a waiting request, the hold on the last global
    // administrator (#461, D-173) and the save happen under the lock that
    // adding and removing global administrators use, so neither can change in
    // between.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'global_admin_rules.php'; // The lock and the rule.

    if (!g2ml_globalAdminLock()) // Busy for longer than the wait.
    {
        return ['success' => false, 'error' => g2ml_words('delete.error_busy', 'Your deletion request was not submitted. Please try again in a moment.')]; // Say so.
    }

    $locked = true; // Given back once the request is saved, or at the end.

    try
    {
        // Check for existing pending deletion request
        $sql  = "SELECT requestUID FROM tblDataDeletionRequests
                 WHERE userUID = ? AND requestType = 'deletion'
                   AND status IN ('pending', 'processing')
                 LIMIT 1";
        $stmt = $db->prepare($sql); // Prepared.
        $stmt->bind_param('i', $userUID); // This account.
        $stmt->execute(); // Asked.
        $existing = $stmt->get_result()->fetch_assoc(); // A waiting request, if any.
        $stmt->close(); // Done with it.

        // Refuse when a deletion request is already waiting.
        if ($existing !== null)
        {
            return ['success' => false, 'error' => 'A deletion request is already pending'];
        }

        // Whether this is the only global administrator: accepted, but held.
        $adminState = g2ml_globalAdminErasureState($userUID);

        if ($adminState === null) // Not known: do not guess.
        {
            return ['success' => false, 'error' => 'Request failed. Please try again later.']; // Nothing saved.
        }

        $held = $adminState['held']; // Told to the person below.

        // With migration 059: the organisation, and when the answer was given, are stored with it (#379, D-115).
        if ($orgColumnExists)
        {
            // Six values filled in here; the time only when there is an answer.
            $sql = "INSERT INTO `tblDataDeletionRequests`
                    (`userUID`, `requestType`, `status`, `requestReason`, `linkChoice`, `orgChoice`, `orgChoiceOrgHandle`, `orgChoiceAnsweredAt`)
                    VALUES (?, 'deletion', 'pending', ?, ?, ?, ?, IF(? IS NULL, NULL, NOW()))";
            // Prepared.
            $stmt = $db->prepare($sql);
            // The answer twice: stored, and deciding whether a time is stored.
            $stmt->bind_param('isssss', $userUID, $reason, $linkChoice, $storedOrgChoice, $storedOrgHandle, $storedOrgChoice);
        }
        // Before migration 059: the answer alone, read later as one saved before the organisation was recorded.
        else
        {
            // Four values filled in here.
            $sql = "INSERT INTO `tblDataDeletionRequests`
                    (`userUID`, `requestType`, `status`, `requestReason`, `linkChoice`, `orgChoice`)
                    VALUES (?, 'deletion', 'pending', ?, ?, ?)";
            // Prepared.
            $stmt = $db->prepare($sql);
            // As before.
            $stmt->bind_param('isss', $userUID, $reason, $linkChoice, $storedOrgChoice);
        }

        // Run the save and keep the number of the new request.
        $stmt->execute();
        $requestUID = $stmt->insert_id;
        $stmt->close();

        // Saved: give the lock back before the e-mail, which can be slow.
        g2ml_globalAdminUnlock();
        $locked = false; // Not to be given back twice.

        $heldText = ''; // Nothing extra to say.

        if ($held) // The only global administrator.
        {
            $heldText = g2ml_words('delete.held_email', 'No other global administrator can be relied on (able to sign in, with no end date on the role, and not waiting to be erased), so your account will not be erased yet. Add another one first, on the page "Staff: global administrators". After that your account is erased.'); // Why, and what to do.
        }

        // Send confirmation email
        if (function_exists('g2ml_sendEmail') && function_exists('getCurrentUser'))
        {
            $user = getCurrentUser();

            if ($user !== null)
            {
                if (isset($user['displayName'])) // The person has a display name.
                {
                    $deletionGreetingName = $user['displayName']; // Greet them by it.
                }
                else // No display name stored.
                {
                    $deletionGreetingName = $user['firstName']; // Greet them by first name instead.
                }
                g2ml_sendEmail($user['email'], 'Data Deletion Request Received', 'data_deletion_requested', [ // Confirm the request.
                    'displayName' => $deletionGreetingName,
                    'graceDays'   => $graceDays,
                    'cancelURL'   => g2ml_currentSiteURL('admin', '/privacy/delete?cancel=' . $requestUID),
                    'linkChoiceText' => g2ml_linkChoiceSummary($linkChoice),
                    'heldText'    => $heldText, // Only for the only global administrator.
                ]);
            }
        }

        // Write the request to the activity log when the logger is loaded.
        if (function_exists('logActivity'))
        {
            logActivity('data_deletion_requested', 'success', null, [
                'userUID' => $userUID,
                'logData' => ['requestUID' => $requestUID, 'graceDays' => $graceDays, 'linkChoice' => $linkChoice, 'orgChoice' => $storedOrgChoice],
            ]);
        }

        // Report success with the request number, the waiting days and whether the organisation answer was kept.
        return ['success' => true, 'requestUID' => $requestUID, 'graceDays' => $graceDays, 'orgChoiceNotStored' => $orgChoiceNotStored, 'held' => $held];
    }
    catch (\Throwable $e)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_requestDataDeletion failed: ' . $e->getMessage());
        return ['success' => false, 'error' => 'Request failed. Please try again later.'];
    }
    finally // However it ended.
    {
        if ($locked) // Still held: a refusal or a fault.
        {
            g2ml_globalAdminUnlock(); // Give it back.
        }
    }
}

/**
 * Cancel a person's own waiting deletion request. Only a request still
 * 'pending' is changed, so one that an erasure has finished meanwhile is not
 * marked cancelled (#465). While an erasure holds the request, this waits.
 *
 * @param  int    $requestUID
 * @param  int    $userUID     The person cancelling; it must be their request.
 * @return string              'cancelled', 'not_pending' (nothing changed) or
 *                             'failed' (the database did not do it).
 */
function g2ml_cancelDataDeletion(int $requestUID, int $userUID): string
{
    $changed = dbUpdate( // How many rows changed, or false.
        // A waiting organisation question (#247) dies with the request.
        "UPDATE `tblDataDeletionRequests` SET `status` = 'rejected', `processedAt` = NOW(), `orgChoiceTokenHash` = NULL, `orgChoiceDeadline` = NULL
         WHERE `requestUID` = ? AND `userUID` = ? AND `requestType` = 'deletion' AND `status` = 'pending'",
        'ii', // Two numbers.
        [$requestUID, $userUID] // Which request, and whose.
    );

    if ($changed === false) // Not done.
    {
        return 'failed'; // Try again.
    }

    if ($changed < 1) // It was no longer waiting.
    {
        return 'not_pending'; // Too late.
    }

    return 'cancelled'; // Done.
}

// ============================================================================
// 🔒 Erase (anonymise) one person's account (#247)
// ============================================================================
// 📖 Reference: GDPR Art 17 — https://gdpr-info.eu/art-17-gdpr/
// 📖 Reference: docs/decisions/D-022-team-links-stay-with-team.md
// ============================================================================

/**
 * What every erased value is replaced with, inside log text and log data.
 */
const G2ML_ERASED_PLACEHOLDER = '[erased]';

/**
 * The domain of the stand-in email address an erased account is given. An
 * address on this domain means the account has already been erased.
 */
const G2ML_ERASED_EMAIL_DOMAIN = '@anonymised.go2my.link';

/**
 * The two answers to the organisation question (D-031), and the one used when
 * an e-mailed question goes unanswered past its deadline (D-040): 'remove'.
 */
const G2ML_ORG_CHOICES = ['remove', 'keep'];

// The organisation choice used when none is given: remove the details.
const G2ML_ORG_CHOICE_DEFAULT = 'remove';

/**
 * Activity-log actions that record something done to SOMEBODY ELSE'S account,
 * membership or link (for example a staff member switching a link off, #325,
 * or an organisation admin changing a member's role). When the erased person
 * did one of these, the row keeps its link to the emptied account and its
 * logData, so "which account did this" survives as a record. Their IP address,
 * browser details and other identifiers are still removed.
 */
const G2ML_ERASURE_AUDIT_ACTIONS = [
    'staff_link_disabled',
    'staff_link_unblocked',
    'change_org_member_role',
    'remove_org_member',
    'invite_org_member',
    'cancel_org_invitation',
    'assign_account_type',
    'revoke_account_type',
    'breach_response',
];

/**
 * PURE — is this one of the two organisation answers?
 *
 * @param  string|null $orgChoice
 * @return bool
 */
function g2ml_isValidOrgChoice(?string $orgChoice): bool
{
    if ($orgChoice === null)
    {
        return false;
    }

    return in_array($orgChoice, G2ML_ORG_CHOICES, true);
}

/**
 * Say whether the five columns of migration 059 (#379) are there:
 * tblDataDeletionRequests.orgChoiceOrgHandle (which organisation an answer or
 * e-mailed question is about), orgChoiceAskedAt (when the question was asked,
 * D-119), orgChoiceAnsweredAt (when the answer was given),
 * orgChoiceLeftOrgs (organisations the person left but asked to have removed,
 * D-113) and tblOrganisations.lastJoinedAt (when somebody last joined, D-115).
 * They arrive together; with any missing, the code works as before the
 * migration. Asked afresh each time, so a migration run while the site is up
 * is seen at once. When they are missing, the server error log says so once
 * per page or job run. A database fault is thrown to the caller.
 *
 * @param  mysqli $db  The connection.
 * @return bool        False also when the question cannot be asked.
 */
function g2ml_orgChoiceOrgColumnExists(mysqli $db): bool
{
    // Whether the warning was written in this run already.
    static $warned = false;

    // Ask the database about its own tables.
    $result = $db->query(
        "SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE()
           AND ((`TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` IN ('orgChoiceOrgHandle', 'orgChoiceAskedAt', 'orgChoiceAnsweredAt', 'orgChoiceLeftOrgs'))
             OR (`TABLE_NAME` = 'tblOrganisations' AND `COLUMN_NAME` = 'lastJoinedAt'))"
    );

    // A failed query gives no result object: cannot tell, so "no". All five must be there.
    $found = (($result instanceof mysqli_result) && $result->num_rows === 5);

    // Missing, and not yet said in this run.
    if (!$found && !$warned)
    {
        // Say what it means and what to do.
        g2ml_serverLog('[Go2My.Link] WARNING: the columns of migration 059 are missing, so no organisation answer can be tied to its organisation and no "remove" answer is carried out. Apply migration 059 (#379).');
        // Once is enough.
        $warned = true;
    }

    // The answer.
    return $found;
}

/**
 * PURE — are two organisation handles the same organisation? Compared as the
 * database compares them (utf8mb4_unicode_ci): capital letters and trailing
 * spaces make no difference (#379). Handles are letters, digits and hyphens
 * (_g2ml_validateOrgHandle() in org.php), so no other difference arises.
 *
 * @param  string|null $first
 * @param  string|null $second
 * @return bool  False when either is missing.
 */
function g2ml_orgHandlesMatch(?string $first, ?string $second): bool
{
    // A missing handle matches nothing.
    if ($first === null || $second === null)
    {
        // Not the same.
        return false;
    }

    // Lower case, trailing spaces ignored.
    return strtolower(rtrim($first, ' ')) === strtolower(rtrim($second, ' '));
}

/**
 * PURE — what to store from the organisation question on the Delete Account
 * form (#379). The form sends the answer and the organisation it showed. The
 * answer is stored, tied to the organisation, only when the form names the
 * organisation the person is the only member of now. Otherwise nothing is
 * stored and the person is asked by e-mail at erasure (D-040):
 *
 *   - the form showed another organisation (the person has moved since the
 *     page was opened);
 *   - the form did not say which organisation it showed (a page opened before
 *     the organisation was sent with it, or a hand-made request) and the answer
 *     is "remove". It may have been another one, so a removal cannot be tied to
 *     this one safely. A "keep" in that case IS stored, against the
 *     organisation the person is the only member of now (D-160): keeping
 *     removes nothing, and storing it stops later silence removing the details.
 *
 * The answer's own validity is checked by the caller first
 * (g2ml_isValidOrgChoice()).
 *
 * @param  string|null $orgChoice         The answer sent, or null when none was.
 * @param  string|null $shownOrgHandle    The organisation the form showed; null when the form did not say.
 * @param  string|null $soleOrgHandle     The organisation the person is the only member of now; null when none.
 * @return array{orgChoice: string|null, orgHandle: string|null, notStored: bool}
 *         The answer and organisation to store (both null when nothing is stored), and
 *         whether an answer was given but not stored, so the page can say so.
 */
function g2ml_orgChoiceFromForm(?string $orgChoice, ?string $shownOrgHandle, ?string $soleOrgHandle): array
{
    // Nothing to store unless shown otherwise below.
    $result = ['orgChoice' => null, 'orgHandle' => null, 'notStored' => false];

    // No answer sent, or the question does not apply (not the only member of an organisation).
    if ($orgChoice === null || $soleOrgHandle === null)
    {
        // Nothing stored, nothing to say.
        return $result;
    }

    // The form named the organisation the person is the only member of now (a missing name matches nothing).
    if (g2ml_orgHandlesMatch($shownOrgHandle, $soleOrgHandle))
    {
        // The answer.
        $result['orgChoice'] = $orgChoice;
        // With the organisation it is about, as the database holds it.
        $result['orgHandle'] = $soleOrgHandle;
        // Stored.
        return $result;
    }

    // The form did not name an organisation at all (null, or blank): a page opened before the name was sent, or a hand-made request.
    $notNamed = ($shownOrgHandle === null || trim($shownOrgHandle) === '');

    // A "keep" answer with no organisation named is saved against the organisation they belong to now (D-160, #379), so later silence cannot remove the details.
    if ($notNamed && $orgChoice === 'keep')
    {
        // The answer.
        $result['orgChoice'] = $orgChoice;
        // With the organisation they are the only member of now, as the database holds it.
        $result['orgHandle'] = $soleOrgHandle;
        // Stored.
        return $result;
    }

    // Another organisation, or a "remove" with no organisation named: not stored, and the page says so.
    $result['notStored'] = true;

    // Hand it back.
    return $result;
}

/**
 * PURE — read the list of organisations a person has left but asked to have
 * removed (orgChoiceLeftOrgs, D-113). Each entry holds 'since': the earlier of
 * when they were asked and when they answered, from which nobody else may have
 * been in it (D-115). Anything unreadable gives an empty list, so nothing is
 * removed on it.
 *
 * @param  string|null $text  The stored JSON text.
 * @return array<int, array{orgHandle: string, since: string|null}>
 */
function g2ml_orgChoiceLeftList(?string $text): array
{
    // Nothing stored.
    if ($text === null || $text === '')
    {
        // An empty list.
        return [];
    }

    // Read it; a fault gives nothing.
    try
    {
        // Strict reading.
        $decoded = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e)
    {
        // Unreadable: remove nothing on it.
        return [];
    }

    // Not a list.
    if (!is_array($decoded))
    {
        // Nothing usable.
        return [];
    }

    // The usable entries.
    $list = [];

    // One at a time.
    foreach ($decoded as $entry)
    {
        // Each must name an organisation.
        if (!is_array($entry) || !isset($entry['orgHandle']) || !is_string($entry['orgHandle']) || $entry['orgHandle'] === '')
        {
            // Skipped.
            continue;
        }

        // From when they are protected (asked or answered, the earlier), if known.
        $since = null;

        // Recorded.
        if (isset($entry['since']) && is_string($entry['since']))
        {
            // Kept as written.
            $since = $entry['since'];
        }

        // Added.
        $list[] = ['orgHandle' => $entry['orgHandle'], 'since' => $since];
    }

    // The list.
    return $list;
}

/**
 * PURE — the list with one organisation added, or its entry replaced by the
 * newer answer (the same organisation is never listed twice).
 *
 * @param  array<int, array{orgHandle: string, since: string|null}> $list
 * @param  string      $orgHandle
 * @param  string|null $since
 * @return array<int, array{orgHandle: string, since: string|null}>
 */
function g2ml_orgChoiceLeftListAdd(array $list, string $orgHandle, ?string $since): array
{
    // Without any older entry for it, then the newer one.
    $list = g2ml_orgChoiceLeftListRemove($list, $orgHandle);
    // Added.
    $list[] = ['orgHandle' => $orgHandle, 'since' => $since];

    // The list.
    return $list;
}

/**
 * PURE — the list without an organisation (a newer answer about it replaces
 * the earlier "remove", #379).
 *
 * @param  array<int, array{orgHandle: string, since: string|null}> $list
 * @param  string $orgHandle
 * @return array<int, array{orgHandle: string, since: string|null}>
 */
function g2ml_orgChoiceLeftListRemove(array $list, string $orgHandle): array
{
    // The entries kept.
    $kept = [];

    // One at a time.
    foreach ($list as $entry)
    {
        // Not this organisation.
        if (!g2ml_orgHandlesMatch($entry['orgHandle'], $orgHandle))
        {
            // Kept.
            $kept[] = $entry;
        }
    }

    // The list.
    return $kept;
}

/**
 * PURE — the list as stored: JSON text, or null when it is empty.
 *
 * @param  array<int, array{orgHandle: string, since: string|null}> $list
 * @return string|null
 */
function g2ml_orgChoiceLeftListText(array $list): ?string
{
    // Empty.
    if (count($list) === 0)
    {
        // Stored as nothing.
        return null;
    }

    // As JSON text.
    return json_encode(array_values($list), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * PURE — the stored organisation answer that applies to the organisation the
 * person is the only member of now, or null when none does (#379).
 *
 * An answer is about one organisation and is only ever used for that one. A
 * person who said "remove" (or "keep") about one organisation and has since
 * moved to another was never asked about the other, so they are asked again by
 * e-mail (D-040).
 *
 * An answer saved before migration 059 has no organisation recorded. It is
 * read the safest way: "keep" is used, because keeping removes nothing whichever
 * organisation it was about; "remove" is not used, because it may have been
 * about another organisation, so the person is asked again.
 *
 * @param  string|null $orgChoice        The stored answer, or null.
 * @param  string|null $answerOrgHandle  The organisation it was given about; null when not recorded.
 * @param  string      $orgHandle        The organisation the person is the only member of now.
 * @return string|null                   'remove', 'keep', or null when no answer applies.
 */
function g2ml_orgChoiceAppliesTo(?string $orgChoice, ?string $answerOrgHandle, string $orgHandle): ?string
{
    // No answer, or not a real one.
    if (!g2ml_isValidOrgChoice($orgChoice))
    {
        // Nothing applies.
        return null;
    }

    // The organisation is recorded.
    if ($answerOrgHandle !== null)
    {
        // About this organisation (compared as the database does).
        if (g2ml_orgHandlesMatch($answerOrgHandle, $orgHandle))
        {
            // It applies.
            return $orgChoice;
        }

        // About another one: it does not apply here.
        return null;
    }

    // Not recorded, and "keep": nothing would be removed whatever it was about.
    if ($orgChoice === 'keep')
    {
        // Kept.
        return 'keep';
    }

    // Not recorded, and "remove": it may be about another organisation.
    return null;
}

/**
 * The sentence that tells the person what their organisation choice means,
 * shown on the Delete Account page while the request waits.
 *
 * @param  string $orgChoice  One of G2ML_ORG_CHOICES.
 * @return string             Translated sentence (English if translations are unavailable).
 */
function g2ml_orgChoiceSummary(string $orgChoice): string
{
    $fallbacks = [
        'remove' => 'Your organisation\'s details are removed when your account is erased, if you are still its only member then.',
        'keep'   => 'Your organisation\'s details are kept when your account is erased.',
    ];

    // Describe the default choice when the one given is not a known choice.
    if (!g2ml_isValidOrgChoice($orgChoice))
    {
        $orgChoice = G2ML_ORG_CHOICE_DEFAULT;
    }

    // Use the translated sentence when the translator is loaded.
    if (function_exists('__'))
    {
        return __('delete.org_summary_' . $orgChoice);
    }

    return $fallbacks[$orgChoice];
}

/**
 * PURE — the sentences that tell a person, while their deletion request
 * waits, what will happen about organisations (#379, D-113). Each says only
 * what the erasure will really do:
 *
 *   - an answer about the organisation they are in now: "keep" in the usual
 *     words (g2ml_orgChoiceSummary()); "remove" with its condition (only if
 *     nobody else has been a member since they were asked, D-119);
 *   - "remove" about an organisation they have left (stored, or listed in
 *     orgChoiceLeftOrgs): removed at erasure only if nobody else has been a
 *     member of it since they were asked (D-115);
 *   - "keep" about an organisation they have left: nothing about it changes;
 *   - a "remove" from the deadline (no answer time) about an organisation they
 *     have left: nothing about it changes (D-116);
 *   - an old "remove" with no organisation recorded: not used;
 *   - an old "keep" with no organisation recorded: the usual keep summary.
 *
 * @param  array<string, mixed> $request           A row from g2ml_getUserDataRequests().
 * @param  string|null          $currentOrgHandle  The organisation the person is in now.
 * @return array<int, string>                       Translated sentences (English without translations); none when there is nothing to say.
 */
function g2ml_orgChoicePendingSummary(array $request, ?string $currentOrgHandle): array
{
    // The English, when translations are unavailable.
    $fallbacks = [
        'delete.org_summary_left_remove' => 'You asked for the details of an organisation you have since left to be removed. They are removed when your account is erased, but only if nobody else has been a member of it since you were asked; if that cannot be confirmed, nothing is removed. If you are then the only member of another organisation, we e-mail you to ask about that one.',
        'delete.org_summary_left_silence' => 'You did not answer our question about an organisation you have since left, so nothing about it changes. If you are the only member of another organisation when your account is erased, we e-mail you to ask about that one.',
        'delete.org_summary_left_keep'   => 'Your answer was about an organisation you have since left, so nothing about it changes. If you are the only member of another organisation when your account is erased, we e-mail you to ask about that one.',
        'delete.org_summary_remove_checked' => 'Your organisation\'s details are removed when your account is erased, but only if you are still its only member then and nobody else has been a member of it since you were asked; if that cannot be confirmed, nothing is removed.',
        'delete.org_summary_not_used'    => 'We did not record which organisation your answer was about, so it will not be used to remove anything. If you are the only member of an organisation when your account is erased, we e-mail you to ask about it.',
    ];
    // The keys of the sentences to show, in order.
    $keys = [];
    // The stored answer.
    $orgChoice = null;
    // The organisation it is about.
    $answerOrgHandle = null;
    // Left organisations listed for removal.
    $leftList = [];
    // Whether the stored answer was given by the person (silence has no answer time, D-116).
    $answered = isset($request['orgChoiceAnsweredAt']); // isset is false for null, so a set time is a real answer.

    // Only real answers count.
    if (isset($request['orgChoice']) && g2ml_isValidOrgChoice((string) $request['orgChoice']))
    {
        // The answer.
        $orgChoice = (string) $request['orgChoice'];
    }

    // Recorded since migration 059.
    if (isset($request['orgChoiceOrgHandle']))
    {
        // Its organisation.
        $answerOrgHandle = (string) $request['orgChoiceOrgHandle'];
    }

    // Recorded since migration 059.
    if (isset($request['orgChoiceLeftOrgs']))
    {
        // The list.
        $leftList = g2ml_orgChoiceLeftList((string) $request['orgChoiceLeftOrgs']);
    }

    // Any listed organisation they are not back in: said once.
    foreach ($leftList as $leftEntry)
    {
        // Not the one they are in.
        if (!g2ml_orgHandlesMatch($leftEntry['orgHandle'], $currentOrgHandle))
        {
            // Removed at erasure only if nobody else has been in it.
            $keys[] = 'delete.org_summary_left_remove';
            // Once is enough.
            break;
        }
    }

    // No answer: nothing more to say.
    if ($orgChoice === null)
    {
        // The sentences so far.
        return g2ml_orgChoiceSummaryWords($keys, $fallbacks);
    }

    // Not recorded: an old answer.
    if ($answerOrgHandle === null)
    {
        // "Keep" removes nothing whatever it was about.
        if ($orgChoice === 'keep')
        {
            // The usual words.
            return array_merge(g2ml_orgChoiceSummaryWords($keys, $fallbacks), [g2ml_orgChoiceSummary('keep')]);
        }

        // "Remove" is not used.
        $keys[] = 'delete.org_summary_not_used';

        // The sentences.
        return g2ml_orgChoiceSummaryWords($keys, $fallbacks);
    }

    // About the organisation they are in now (compared as the database does).
    if (g2ml_orgHandlesMatch($answerOrgHandle, $currentOrgHandle))
    {
        // "Remove": with the check that applies at erasure (D-119).
        if ($orgChoice === 'remove')
        {
            // Said with its condition.
            $keys[] = 'delete.org_summary_remove_checked';
            // The sentences.
            return g2ml_orgChoiceSummaryWords($keys, $fallbacks);
        }

        // "Keep": the usual words.
        return array_merge(g2ml_orgChoiceSummaryWords($keys, $fallbacks), [g2ml_orgChoiceSummary($orgChoice)]);
    }

    // About one they have left, from the deadline: silence removes nothing (D-116).
    if ($orgChoice === 'remove' && !$answered)
    {
        // Nothing changes about it.
        $keys[] = 'delete.org_summary_left_silence';
    }
    // About one they have left: a "remove" they gave still applies to it (D-113, D-115), said once.
    elseif ($orgChoice === 'remove' && !in_array('delete.org_summary_left_remove', $keys, true))
    {
        // Removed at erasure if nobody is in it.
        $keys[] = 'delete.org_summary_left_remove';
    }
    // "Keep" about one they have left.
    elseif ($orgChoice === 'keep')
    {
        // Nothing changes about it.
        $keys[] = 'delete.org_summary_left_keep';
    }

    // The sentences.
    return g2ml_orgChoiceSummaryWords($keys, $fallbacks);
}

/**
 * The words for a list of keys: translated, or the English given.
 *
 * @param  array<int, string>    $keys       Translation keys.
 * @param  array<string, string> $fallbacks  Key => English.
 * @return array<int, string>
 */
function g2ml_orgChoiceSummaryWords(array $keys, array $fallbacks): array
{
    // The sentences.
    $words = [];

    // One at a time.
    foreach ($keys as $key)
    {
        // Translated where possible.
        if (function_exists('__'))
        {
            // From the database.
            $words[] = __($key);
        }
        // Without translations.
        else
        {
            // The English.
            $words[] = $fallbacks[$key];
        }
    }

    // Hand them back.
    return $words;
}

/**
 * PURE — the forms of a person's email address to look for in logs.
 *
 * The address as typed (lower case, because every sign-in and registration
 * path lower-cases it), the address as it appears inside a web address, where
 * "@" is written "%40", and the masked stand-ins newer log entries hold
 * instead (g2ml_logEmailTokens(), #347). Entries written before #347 still
 * hold the address itself and are not rewritten, so both are needed. An empty
 * address, an address with
 * no "@", or the stand-in address of an account already erased gives an empty
 * list, so nothing is searched for.
 *
 * @param  string $email  The person's real email address.
 * @return array<int, string>
 */
function g2ml_erasureSearchTerms(string $email): array
{
    $email = strtolower(trim($email));

    // An empty address, or one with no @, gives nothing to search for.
    if ($email === '' || strpos($email, '@') === false)
    {
        return [];
    }

    // An address already replaced by the erased stand-in gives nothing to search for.
    if (str_ends_with($email, G2ML_ERASED_EMAIL_DOMAIN))
    {
        return [];
    }

    // Search for the address as typed first.
    $terms = [$email];

    // The same address as it appears inside a web address, where the @ is written %40.
    $encoded = strtolower(rawurlencode($email));

    // Search for that form as well when it differs.
    if ($encoded !== $email)
    {
        $terms[] = $encoded;
    }

    // Since #347 logs hold a stand-in instead of the address: look for those
    // too. Each is made from this exact address, so it finds nobody else.
    foreach (g2ml_logEmailTokens($email) as $token) // One for each key.
    {
        $terms[] = $token; // Searched for like the address.
    }

    return $terms;
}

/**
 * PURE — the character just before a position, reading a %XX sequence as the
 * character it stands for.
 *
 * @param  string $text
 * @param  int    $position
 * @return array{0: int|null, 1: int, 2: bool}  [byte or null, position before it, whether it was %-encoded]
 */
function g2ml_erasureByteBefore(string $text, int $position): array
{
    if ($position <= 0)
    {
        return [null, 0, false];
    }

    // When the three characters before are a %XX code, return the character it stands for, where it starts, and that it was a code.
    if ($position >= 3 && $text[$position - 3] === '%' && ctype_xdigit(substr($text, $position - 2, 2)))
    {
        return [(int) hexdec(substr($text, $position - 2, 2)), $position - 3, true];
    }

    return [ord($text[$position - 1]), $position - 1, false];
}

/**
 * PURE — the character at a position, reading a %XX sequence as the character
 * it stands for.
 *
 * @param  string $text
 * @param  int    $position
 * @return array{0: int|null, 1: int}  [byte or null, position after it]
 */
function g2ml_erasureByteAfter(string $text, int $position): array
{
    $length = strlen($text);

    // At the end of the text there is nothing after.
    if ($position >= $length)
    {
        return [null, $length];
    }

    // When a %XX code starts here, return the character it stands for and the position after it.
    if ($text[$position] === '%' && $position + 2 < $length && ctype_xdigit(substr($text, $position + 1, 2)))
    {
        return [(int) hexdec(substr($text, $position + 1, 2)), $position + 3];
    }

    return [ord($text[$position]), $position + 1];
}

/**
 * PURE — what part a character can play just before an address that is being
 * looked for: 'name' (it would make it part of a DIFFERENT address), 'soft'
 * (it might, depending on what comes before it) or 'other' (it cannot, so the
 * address may start here).
 *
 * The name characters are every one PHP's FILTER_VALIDATE_EMAIL accepts
 * before the "@" (letters, digits and ! # $ % & ' * + / = ? ^ _ ` { | } ~ . -)
 * plus any non-ASCII byte for international addresses. How they are read
 * depends on where the text is ($mode):
 *
 *   'text'    ordinary text. All of them are name characters, except the
 *             apostrophe, which is 'soft' because it is also the quote mark
 *             databases put round a value ("Duplicate entry 'bob@…'").
 *   'web'     a web address holding the address as typed. "?", "&" and "#"
 *             only ever separate parts of a web address, so they are 'other'.
 *             "+", "=", "/" and the apostrophe are 'soft': they can be inside
 *             an address (jim+sam@) or separate parts of a web address
 *             (/u/sam@, ?e=sam@).
 *   'encoded' the %40 form of the address. Inside a web address the address's
 *             own special characters would be %-encoded too, so a character
 *             written as itself is a name character only if a web address
 *             leaves it alone (letters, digits, . _ ~ - ! *); "=", "&", "+"
 *             and the rest are separators.
 *
 * A character that came from a %XX sequence is read as the character it
 * stands for, with the 'text' rules.
 *
 * @param  int    $byte
 * @param  bool   $writtenAsItself  false when it came from a %XX sequence.
 * @param  string $mode             'text', 'web' or 'encoded'.
 * @return string                   'name', 'soft' or 'other'.
 */
function g2ml_erasureCharacterKind(int $byte, bool $writtenAsItself, string $mode): string
{
    if ($byte >= 0x80)
    {
        return 'name';
    }

    // The character as text.
    $character = chr($byte);

    // Letters and digits are name characters.
    if (ctype_alnum($character))
    {
        return 'name';
    }

    // The apostrophe is a soft character in every mode.
    if ($character === "'")
    {
        return 'soft';
    }

    // A character written as itself in the %40 form of an address: some are name characters, the rest cannot be part of one.
    if ($writtenAsItself && $mode === 'encoded')
    {
        if (strpos('._~-!*', $character) !== false)
        {
            return 'name';
        }

        // Anything else cannot be part of an address name.
        return 'other';
    }

    // A character written as itself in a web address: some are soft, some are name characters, the rest cannot be part of one.
    if ($writtenAsItself && $mode === 'web')
    {
        if (strpos('+=/', $character) !== false)
        {
            return 'soft';
        }

        // These characters are name characters in a web address.
        if (strpos('!$%*^_`{|}~.-', $character) !== false)
        {
            return 'name';
        }

        // Anything else cannot be part of an address name.
        return 'other';
    }

    // In ordinary text these characters (and, in web and encoded mode, their %XX-decoded forms) are name characters.
    if (strpos('!#$%&*+/=?^_`{|}~.-', $character) !== false)
    {
        return 'name';
    }

    return 'other';
}

/**
 * PURE — may an address start at $position, as far as the text before it is
 * concerned?
 *
 * A 'soft' character (see g2ml_erasureCharacterKind()) counts as part of
 * another address only when a name character comes before it: o'bob@ and
 * jim+sam@ are other people, while 'bob@ after a space, /sam@ at the start of
 * a path or +sam@ after a space are not. The cost, on purpose: an address
 * written straight after "key=" or a path segment ("?email=sam@…",
 * "/users/sam@…") is not found when typed as itself; its %40 form is.
 *
 * @param  string $text
 * @param  int    $position
 * @param  string $mode      'text', 'web' or 'encoded'.
 * @return bool
 */
function g2ml_erasureBoundaryBefore(string $text, int $position, string $mode): bool
{
    $before = g2ml_erasureByteBefore($text, $position);

    // Nothing before the address means it may start here.
    if ($before[0] === null)
    {
        return true;
    }

    // What kind of character comes just before.
    $kind = g2ml_erasureCharacterKind($before[0], !$before[2], $mode);

    // A name character before it means this is part of another address.
    if ($kind === 'name')
    {
        return false;
    }

    // A character that cannot be part of a name means the address may start here.
    if ($kind === 'other')
    {
        return true;
    }

    // A soft character: look at the one before it.
    $further = g2ml_erasureByteBefore($text, $before[1]);

    // Nothing before the soft character means the address may start here.
    if ($further[0] === null)
    {
        return true;
    }

    return (g2ml_erasureCharacterKind($further[0], !$further[2], $mode) !== 'name');
}

/**
 * PURE — can this character carry a domain on (letter, digit, hyphen or a
 * non-ASCII byte of an international domain)?
 *
 * @param  int $byte
 * @return bool
 */
function g2ml_erasureIsDomainByte(int $byte): bool
{
    if ($byte >= 0x80)
    {
        return true;
    }

    // The character as text.
    $character = chr($byte);

    return (ctype_alnum($character) || $character === '-');
}

/**
 * PURE — does the domain stop at $position? A domain carries on with a letter,
 * digit, hyphen or non-ASCII byte, or with a dot followed by one of those
 * (example.com.au). Anything else, such as a closing quote, ends it. %XX
 * sequences are read as the character they stand for.
 *
 * @param  string $text
 * @param  int    $position
 * @return bool
 */
function g2ml_erasureBoundaryAfter(string $text, int $position): bool
{
    $after = g2ml_erasureByteAfter($text, $position);

    // Nothing after the address means it ends here.
    if ($after[0] === null)
    {
        return true;
    }

    // A domain character straight after means the domain goes on, so it is another address.
    if (g2ml_erasureIsDomainByte($after[0]))
    {
        return false;
    }

    // A dot after the address may carry the domain on, so look at what follows the dot.
    if ($after[0] === 0x2E)
    {
        $further = g2ml_erasureByteAfter($text, $after[1]);

        // A domain character after the dot, other than a hyphen, means the domain goes on, so it is another address.
        if ($further[0] !== null && $further[0] !== 0x2D && g2ml_erasureIsDomainByte($further[0]))
        {
            return false;
        }
    }

    return true;
}

/**
 * PURE — replace every whole occurrence of each search term in a piece of
 * text with G2ML_ERASED_PLACEHOLDER, ignoring capitals.
 *
 * "Whole" is what stops one person's erasure touching somebody else's address:
 * erasing bob@example.com must not change jimbob@, o'bob@, !bob@ or
 * bob@example.com.au. See g2ml_erasureBoundaryBefore() and
 * g2ml_erasureBoundaryAfter(). Both read %XX sequences as the character they
 * stand for, so "%22bob%40example.com%22" (an address in quotes inside a web
 * address) is found while "o%27bob%40example.com" is not.
 *
 * Plain string searching, no pattern engine: nothing in the text can make it
 * fail, so nothing a visitor typed can stop an erasure.
 *
 * @param  string             $text
 * @param  array<int, string> $searchTerms  From g2ml_erasureSearchTerms() (lower case).
 * @param  bool               $isWebAddress true for a logged web address (path,
 *                                          referring page, request URL).
 * @return string
 */
function g2ml_erasureScrubText(string $text, array $searchTerms, bool $isWebAddress = false): string
{
    foreach ($searchTerms as $searchTerm)
    {
        if ($searchTerm === '')
        {
            continue;
        }

        // A masked stand-in (#347) is marked at both ends, so wherever it
        // appears it is this person's: no boundary check is needed.
        if (str_starts_with($searchTerm, G2ML_LOG_EMAIL_MARK)) // A stand-in.
        {
            $text = str_ireplace($searchTerm, G2ML_ERASED_PLACEHOLDER, $text); // Replace every one.
            continue; // Next search word.
        }

        // Choose how to read the characters around the match: %40 form, web address or ordinary text.
        if (strpos($searchTerm, '@') === false)
        {
            $mode = 'encoded';
        }
        elseif ($isWebAddress)
        {
            $mode = 'web';
        }
        else
        {
            $mode = 'text';
        }
        $termLength  = strlen($searchTerm);
        $lowerText   = strtolower($text);
        $result      = '';
        $copiedUpTo  = 0;
        $searchFrom  = 0;

        // Look for each match in turn: after a replacement from where it ended, after a rejected match from one character on.
        while (true)
        {
            $found = strpos($lowerText, $searchTerm, $searchFrom);

            // Stop when there are no more matches.
            if ($found === false)
            {
                break;
            }

            // Where this match ends.
            $end = $found + $termLength;

            // Replace it only when it is a whole address on both sides; otherwise move on by one character.
            if (g2ml_erasureBoundaryBefore($text, $found, $mode) && g2ml_erasureBoundaryAfter($text, $end))
            {
                $result     = $result . substr($text, $copiedUpTo, $found - $copiedUpTo) . G2ML_ERASED_PLACEHOLDER;
                $copiedUpTo = $end;
                $searchFrom = $end;
            }
            else
            {
                $searchFrom = $found + 1;
            }
        }

        // Add the text after the last replacement.
        $text = $result . substr($text, $copiedUpTo);
    }

    return $text;
}

/**
 * PURE — shorten a value to what its column holds, so that replacing a short
 * address with the longer placeholder can never make a save fail (and with it
 * the whole erasure).
 *
 * @param  string|null $text
 * @param  int         $limit       Characters (VARCHAR) or bytes (TEXT).
 * @param  bool        $countBytes  true for a TEXT column.
 * @return string|null
 */
function g2ml_erasureFit(?string $text, int $limit, bool $countBytes = false): ?string
{
    if ($text === null)
    {
        return null;
    }

    // For a TEXT column the limit counts bytes.
    if ($countBytes)
    {
        if (strlen($text) <= $limit)
        {
            return $text;
        }

        // Cut at a character boundary, so no character is split.
        return mb_strcut($text, 0, $limit, 'UTF-8');
    }

    // For a VARCHAR column the limit counts characters.
    if (mb_strlen($text, 'UTF-8') <= $limit)
    {
        return $text;
    }

    return mb_substr($text, 0, $limit, 'UTF-8');
}

/**
 * PURE — apply g2ml_erasureScrubText() to every text value inside a decoded
 * JSON value (objects, lists and plain values, at any depth). Keys are left
 * alone; only values change.
 *
 * Objects are changed in place (PHP passes objects by handle), so the caller
 * cannot compare "before" and "after"; $changed tells it instead.
 *
 * @param  mixed              $value        A value from json_decode() (objects as stdClass).
 * @param  array<int, string> $searchTerms
 * @param  bool               $changed      Set to true when any value was replaced.
 * @return mixed
 */
function g2ml_erasureScrubJSONValue(mixed $value, array $searchTerms, bool &$changed): mixed
{
    if (is_string($value))
    {
        // A value that is itself a web address (logData often holds one) is
        // read with web-address rules; see g2ml_erasureCharacterKind().
        $looksLikeWebAddress = (str_starts_with($value, '/') || strpos($value, '://') !== false);
        $scrubbed            = g2ml_erasureScrubText($value, $searchTerms, $looksLikeWebAddress);

        // Note that this value changed.
        if ($scrubbed !== $value)
        {
            $changed = true;
        }

        // Hand back the cleaned text.
        return $scrubbed;
    }

    // Clean every item of a list.
    if (is_array($value))
    {
        foreach ($value as $key => $item)
        {
            $value[$key] = g2ml_erasureScrubJSONValue($item, $searchTerms, $changed);
        }

        // Hand back the cleaned list.
        return $value;
    }

    // Clean every property of an object.
    if ($value instanceof stdClass)
    {
        foreach (get_object_vars($value) as $key => $item)
        {
            $value->{$key} = g2ml_erasureScrubJSONValue($item, $searchTerms, $changed);
        }

        // Hand back the cleaned object.
        return $value;
    }

    return $value;
}

/**
 * PURE — scrub a JSON document held as text. Returns the text unchanged when
 * nothing in it matched, so the caller can tell whether to save it.
 *
 * Never throws, so no stored value can stop an erasure. If the text cannot be
 * read as JSON (deeper than PHP's limit, for example), the address is
 * replaced in the raw text instead; if that is still not JSON, NULL is
 * returned, which removes the value rather than keep the address.
 *
 * @param  string|null        $json
 * @param  array<int, string> $searchTerms
 * @return string|null
 */
function g2ml_erasureScrubJSONText(?string $json, array $searchTerms): ?string
{
    if ($json === null)
    {
        return null;
    }

    // Read the text as JSON, clean every value and note whether any changed.
    try
    {
        $changed  = false;
        $decoded  = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $scrubbed = g2ml_erasureScrubJSONValue($decoded, $searchTerms, $changed);

        // Return the original text when nothing changed, so the caller saves nothing.
        if (!$changed)
        {
            return $json;
        }

        // Write the cleaned value back as JSON text.
        return json_encode($scrubbed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    catch (\JsonException $e)
    {
        $rawScrubbed = g2ml_erasureScrubText($json, $searchTerms);

        // Text that is not JSON is cleaned as plain text; unchanged means nothing to save.
        if ($rawScrubbed === $json)
        {
            return $json;
        }

        // Return the cleaned text when it is still valid JSON.
        if (json_validate($rawScrubbed, 2147483647))
        {
            return $rawScrubbed;
        }

        // Otherwise return nothing, so the caller does not save broken JSON.
        return null;
    }
}

/**
 * PURE — remove a LinksPage address (slug) from the web address a lnks.page
 * visit was logged with. lnks.page serves a page at /<slug> (the server
 * passes it on as ?slug=<slug>, and that form also works if typed), so both
 * are replaced with G2ML_ERASED_PLACEHOLDER, ignoring capitals. Only the
 * whole slug counts: erasing "sam" leaves /samuel alone.
 *
 * @param  string $path  The logged requestPath.
 * @param  string $slug  The person's page address.
 * @return string
 */
function g2ml_erasureScrubPagePath(string $path, string $slug): string
{
    if ($slug === '')
    {
        return $path;
    }

    // The slug as it appears in a web address, made safe to use inside a pattern.
    $quotedSlug = preg_quote(rawurlencode($slug), '~');

    // Replace the slug at the start of the path and in a slug= value, only when it is the whole slug.
    $scrubbed = preg_replace(
        [
            '~^/' . $quotedSlug . '(?=$|[/?#])~i',
            '~([?&]slug=)' . $quotedSlug . '(?=$|[&#])~i',
        ],
        ['/' . G2ML_ERASED_PLACEHOLDER, '${1}' . G2ML_ERASED_PLACEHOLDER],
        $path
    );

    if ($scrubbed === null)
    {
        // The pattern engine failed (it cannot for a valid slug, but nothing
        // here may stop an erasure): drop the address instead.
        return '/' . G2ML_ERASED_PLACEHOLDER;
    }

    return $scrubbed;
}

/**
 * PURE — the WHERE condition "this text contains any of N search terms",
 * ignoring capitals, with one placeholder per term. $textExpression is fixed
 * SQL written in this file, never anything from a request.
 *
 * @param  string $textExpression
 * @param  int    $termCount       At least 1.
 * @return string
 */
function g2ml_erasureMentionCondition(string $textExpression, int $termCount): string
{
    $conditions = [];

    // Add one test for each search term.
    for ($index = 0; $index < $termCount; $index++)
    {
        $conditions[] = 'INSTR(LOWER(' . $textExpression . '), ?) > 0';
    }

    return '(' . implode(' OR ', $conditions) . ')';
}

/**
 * A JSON column read as text in the same collation as the other text columns.
 * MariaDB stores JSON as text with a binary collation, and joining that to an
 * ordinary column fails with "Illegal mix of collations", so it is converted
 * first. Fixed SQL; the column name is always written in this file.
 *
 * @param  string $column  A JSON column name, without backticks.
 * @return string
 */
function g2ml_erasureJSONAsText(string $column): string
{
    return 'CONVERT(CAST(`' . $column . '` AS CHAR) USING utf8mb4) COLLATE utf8mb4_unicode_ci';
}

/**
 * Run one prepared statement on the erasure's connection and return the
 * number of rows it changed. The connection throws on any error (see
 * getDB()), so a failure stops the erasure and rolls it back.
 *
 * @param  mysqli            $db
 * @param  string            $sql
 * @param  string            $types   bind_param type letters, '' for none.
 * @param  array<int, mixed> $params
 * @return int
 */
function g2ml_erasureRun(mysqli $db, string $sql, string $types = '', array $params = []): int
{
    $stmt = $db->prepare($sql);

    // Bind the values when there are any.
    if ($types !== '')
    {
        $stmt->bind_param($types, ...$params);
    }

    // Run the statement and keep how many rows it changed.
    $stmt->execute();
    $affectedRows = (int) $stmt->affected_rows;
    $stmt->close();

    return $affectedRows;
}

/**
 * Select rows on the erasure's connection.
 *
 * A plain SELECT inside the transaction reads a snapshot and takes no row
 * locks, which is why the larger searches below find rows with a SELECT and
 * then change them one at a time by their primary key: an UPDATE with a
 * WHERE clause that cannot use an index would lock every row it scans until
 * the erasure commits, holding up everyone else's activity logging.
 *
 * @param  mysqli            $db
 * @param  string            $sql
 * @param  string            $types
 * @param  array<int, mixed> $params
 * @return array<int, array<string, mixed>>
 */
function g2ml_erasureSelect(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $stmt = $db->prepare($sql);

    // Bind the values when there are any.
    if ($types !== '')
    {
        $stmt->bind_param($types, ...$params);
    }

    // Run the query and read every row.
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

/**
 * The SET list that removes the details of the person's connection from an
 * activity-log row: IP address, browser and system, device, referring page
 * and location. Fixed text.
 */
const G2ML_ERASURE_ACTIVITY_IDENTITY_SET = "`ipAddress` = '0.0.0.0', `requestUserAgent` = NULL,
                `browserName` = NULL, `browserVersion` = NULL, `osName` = NULL, `osVersion` = NULL,
                `deviceType` = NULL, `requestReferer` = NULL, `countryCode` = NULL, `regionCode` = NULL,
                `cityName` = NULL, `latitude` = NULL, `longitude` = NULL, `isVPN` = NULL";

/**
 * The SET list for a CLICK row (logAction 'redirect') that carries the
 * person's userUID because they followed a link while signed in. A click is
 * part of the link owner's statistics, which are somebody else's data, so the
 * columns those statistics read (country, browser and system name, device
 * type, referring page, scan source, the tracking tags in logData) are kept,
 * and so is the location (owner decision 7 on #243). What ties the click to
 * the person goes: their userUID, IP address, full browser string, the exact
 * browser and system versions, and the map position. Fixed text.
 */
const G2ML_ERASURE_ACTIVITY_CLICK_SET = "`userUID` = NULL, `apiKeyUID` = NULL, `ipAddress` = '0.0.0.0',
                `requestUserAgent` = NULL, `browserVersion` = NULL, `osVersion` = NULL,
                `latitude` = NULL, `longitude` = NULL, `isVPN` = NULL";

/**
 * Actions a person does for themselves while signed out (registering, signing
 * in, asking for a password reset, confirming an address) and the e-mails sent
 * to them. A row of one of these with no userUID whose logData names the
 * person's address in its 'email' or 'recipient' value is THEIR action, so its
 * connection details are theirs and go too. Any other row that merely mentions
 * the address (a click on somebody's link with the address in its web
 * address, say) is somebody else's data: only the address is replaced, and
 * the link owner's statistics stay (owner decision 7 on #243).
 */
const G2ML_ERASURE_OWN_SIGNED_OUT_ACTIONS = [
    'register',
    'login',
    'password_reset_request',
    'password_reset',
    'verify_email',
    'send_email',
];

/**
 * The pages a person uses for themselves while signed out. An error-log row
 * with no userUID recorded on one of these, and naming the person's address,
 * is treated as theirs (its IP address and headers go too).
 */
const G2ML_ERASURE_OWN_SIGNED_OUT_PAGES = [
    '/register',
    '/login',
    '/forgot-password',
    '/reset-password',
    '/verify-email',
    '/resend-verification',
];

/**
 * PURE — is this activity row, recorded with no userUID, the person's own
 * signed-out action? See G2ML_ERASURE_OWN_SIGNED_OUT_ACTIONS.
 *
 * @param  string      $logAction
 * @param  string|null $logDataText  The row's logData as text.
 * @param  string      $email        The person's address, lower case.
 * @return bool
 */
function g2ml_erasureIsOwnSignedOutAction(string $logAction, ?string $logDataText, string $email): bool
{
    if ($email === '' || $logDataText === null || !in_array($logAction, G2ML_ERASURE_OWN_SIGNED_OUT_ACTIONS, true))
    {
        return false;
    }

    // Read the logged data as JSON; data that cannot be read is not theirs.
    try
    {
        $logData = json_decode($logDataText, true, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e)
    {
        return false;
    }

    // Data that is not a list or object is not theirs.
    if (!is_array($logData))
    {
        return false;
    }

    // The row may name the address itself (before #347) or its stand-in.
    $forms = array_merge([$email], g2ml_logEmailTokens($email)); // Every way it can be written.

    // Theirs when the logged address or recipient is one of the forms of their address.
    foreach (['email', 'recipient'] as $key)
    {
        if (isset($logData[$key]) && is_string($logData[$key]) && in_array(mb_strtolower(trim($logData[$key]), 'UTF-8'), $forms, true))
        {
            return true;
        }
    }

    return false;
}

/**
 * PURE — was this error-log row, recorded with no userUID, made on one of the
 * person's own signed-out pages? See G2ML_ERASURE_OWN_SIGNED_OUT_PAGES.
 *
 * @param  string|null $requestURL
 * @return bool
 */
function g2ml_erasureIsOwnSignedOutPage(?string $requestURL): bool
{
    if ($requestURL === null || $requestURL === '')
    {
        return false;
    }

    // Take the path part of the address.
    $path = parse_url($requestURL, PHP_URL_PATH);

    // An address with no readable path is not one of theirs.
    if (!is_string($path))
    {
        return false;
    }

    // Tidy the path: lower case, with a single slash at the front.
    $path = '/' . trim(strtolower($path), '/');

    return in_array($path, G2ML_ERASURE_OWN_SIGNED_OUT_PAGES, true);
}

/**
 * Every LinksPage the person has had: the ones they have now, plus any they
 * deleted earlier, found from their own page-management rows in the activity
 * log (create_linkspage, update_linkspage and so on, which record the page
 * number and its address). A page deleted earlier is marked 'current' =>
 * false: rows about it are matched by its page number only, because its
 * address may since have been given to somebody else's page.
 *
 * @param  mysqli                           $db
 * @param  int                              $userUID
 * @param  array<int, array<string, mixed>> $currentPages  pageUID, slug.
 * @return array<int, array{pageUID: int, slug: string, current: bool}>
 */
function g2ml_erasurePageHistory(mysqli $db, int $userUID, array $currentPages): array
{
    $pages = [];

    // Start with the pages they have now.
    foreach ($currentPages as $page)
    {
        $pages[(int) $page['pageUID']] = ['pageUID' => (int) $page['pageUID'], 'slug' => (string) $page['slug'], 'current' => true];
    }

    // Read their page-management rows from the activity log.
    $rows = g2ml_erasureSelect(
        $db,
        "SELECT CAST(`logData` AS CHAR) AS `logDataText` FROM `tblActivityLog`
         WHERE `userUID` = ? AND `logAction` LIKE '%linkspage%' AND `logData` IS NOT NULL",
        'i',
        [$userUID]
    );

    // Go through the rows, skipping any whose data cannot be read.
    foreach ($rows as $row)
    {
        try
        {
            $logData = json_decode((string) $row['logDataText'], true, 512, JSON_THROW_ON_ERROR);
        }
        catch (\JsonException $e)
        {
            continue;
        }

        // Skip a row that does not name a page number.
        if (!is_array($logData) || !isset($logData['pageUID']) || !is_numeric($logData['pageUID']))
        {
            continue;
        }

        // The page number in the row.
        $pageUID = (int) $logData['pageUID'];

        // Skip a page already known.
        if (isset($pages[$pageUID]))
        {
            continue;
        }

        // Start with no address.
        $slug = '';

        // Take the address from the row when it has one.
        if (isset($logData['slug']) && is_string($logData['slug']))
        {
            $slug = $logData['slug'];
        }

        // Remember the page as one that no longer exists.
        $pages[$pageUID] = ['pageUID' => $pageUID, 'slug' => $slug, 'current' => false];
    }

    return array_values($pages);
}

/**
 * The person's identifiers in old history moved from the previous system
 * (#317, migration 007): logData.logUser (their old username) and
 * logData.custAPIKey (their old key) and logData.logReqIPHex (their old IP
 * address in hex form) and logData.logReqData (the original request data, which
 * probably repeats their key, username and browser details) on rows the move linked to them through userUID. Replaced with G2ML_ERASED_PLACEHOLDER (owner decision D-038); the
 * IP address and browser details go with the rest of their rows in
 * g2ml_eraseActivityLog(). A moved row that was not linked to an account
 * cannot be found, so it keeps its old values.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @return void
 */
function g2ml_eraseMovedHistory(mysqli $db, int $userUID): void
{
    $rows = g2ml_erasureSelect(
        $db,
        "SELECT `logUID`, CAST(`logData` AS CHAR) AS `logDataText` FROM `tblActivityLog`
         WHERE `userUID` = ? AND `logData` IS NOT NULL
           AND JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL",
        'i',
        [$userUID]
    );

    // Go through their moved rows, skipping any whose data cannot be read.
    foreach ($rows as $row)
    {
        try
        {
            $logData = json_decode((string) $row['logDataText'], true, 512, JSON_THROW_ON_ERROR);
        }
        catch (\JsonException $e)
        {
            continue;
        }

        // Skip a row whose data is not a list or object.
        if (!is_array($logData))
        {
            continue;
        }

        // Note whether anything in this row changes.
        $rowChanged = false;

        // Replace each old identifier that holds a value.
        foreach (['logUser', 'custAPIKey', 'logReqIPHex', 'logReqData'] as $key)
        {
            if (isset($logData[$key]) && $logData[$key] !== '')
            {
                $logData[$key] = G2ML_ERASED_PLACEHOLDER;
                $rowChanged    = true;
            }
        }

        // Save the row only when something changed.
        if ($rowChanged)
        {
            g2ml_erasureRun(
                $db,
                "UPDATE `tblActivityLog` SET `logData` = ? WHERE `logUID` = ?",
                'si',
                [json_encode($logData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), (int) $row['logUID']]
            );
        }
    }
}

/**
 * Whose links are whose, worked out once before the links are disconnected:
 * every link the person created, split into their own and their teams'
 * (D-022, G2ML_ERASURE_THEIR_OWN_LINK_SQL).
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @return array{own: array<string, true>, team: array<string, true>}  Keyed by orgHandle . "\n" . shortCode.
 */
function g2ml_erasureLinkOwnership(mysqli $db, int $userUID): array
{
    $ownership = ['own' => [], 'team' => []];

    // Read their links and whether each one is their own or a team's.
    $rows = g2ml_erasureSelect(
        $db,
        "SELECT `s`.`shortCode`, `s`.`orgHandle`, (" . G2ML_ERASURE_THEIR_OWN_LINK_SQL . ") AS `isOwn`
         FROM `tblShortURLs` AS `s`
         WHERE `s`.`createdByUserUID` = ?",
        'ii',
        [$userUID, $userUID]
    );

    // Sort each link into their own or a team's.
    foreach ($rows as $row)
    {
        $key = (string) $row['orgHandle'] . "\n" . (string) $row['shortCode'];

        // A link is their own when the database says so; otherwise it is a team's.
        if ((int) $row['isOwn'] === 1)
        {
            $ownership['own'][$key] = true;
        }
        else
        {
            $ownership['team'][$key] = true;
        }
    }

    return $ownership;
}

/**
 * Remove the person from the activity log (#247). Called only from
 * g2ml_anonymiseUserData(), inside its transaction, BEFORE the person's links
 * are disconnected and their pages deleted (both are needed here).
 *
 *   1. Click rows carrying their userUID: G2ML_ERASURE_ACTIVITY_CLICK_SET.
 *   2. Every other row carrying their userUID: the connection details
 *      (G2ML_ERASURE_ACTIVITY_IDENTITY_SET) and the web address go, and the
 *      link to them, except on G2ML_ERASURE_AUDIT_ACTIONS rows. The address a
 *      link pointed to goes unless the link is a team's (D-022). logData is
 *      KEPT (it says what was done, often to somebody else); their email
 *      address and page addresses in it are removed by steps 4 and 5.
 *   3. 'create_link' rows with NO userUID for links they made: a link made
 *      through the API is logged without a userUID, because an API call has
 *      no signed-in session. The connection details are theirs, so they go.
 *      For their own links the address shortened goes too; for a team's link
 *      it stays with the team.
 *   4. Any row whose logData, web address or referring page contains their
 *      email address: the address is replaced with G2ML_ERASED_PLACEHOLDER.
 *      When the row is their own signed-out action (no userUID, one of
 *      G2ML_ERASURE_OWN_SIGNED_OUT_ACTIONS, naming them in 'email' or
 *      'recipient': registering, signing in, a password reset, the e-mails
 *      sent to them) the connection details go as well, because they are the
 *      person's. Any other row (a click on somebody's link carrying the
 *      address in its web address, an organisation admin's invitation) is
 *      somebody else's: only the address changes.
 *   5. Rows about their LinksPages, including pages they deleted earlier
 *      (g2ml_erasurePageHistory()): the page address (slug) is replaced in
 *      logData and in the logged web address (requestPath, for example
 *      /<slug>). A row that names a different page is left alone.
 *
 * @param  mysqli                                               $db
 * @param  int                                                  $userUID
 * @param  array<int, string>                                   $searchTerms  From g2ml_erasureSearchTerms().
 * @param  array<int, array<string, mixed>>                     $pages        The person's pages: pageUID, slug.
 * @param  array{own: array<string, true>, team: array<string, true>} $links  From g2ml_erasureLinkOwnership().
 * @return void
 */
function g2ml_eraseActivityLog(mysqli $db, int $userUID, array $searchTerms, array $pages, array $links): void
{
    // The address as typed (the first search term), for recognising the
    // person's own signed-out rows in step 4.
    $email = '';

    // Use the first search term, the address as typed.
    if (count($searchTerms) > 0)
    {
        $email = $searchTerms[0];
    }

    // 1 — clicks (IDX_log_user keeps this narrow).
    g2ml_erasureRun(
        $db,
        "UPDATE `tblActivityLog` SET " . G2ML_ERASURE_ACTIVITY_CLICK_SET . "
         WHERE `userUID` = ? AND `logAction` = 'redirect'",
        'i',
        [$userUID]
    );

    // 2a — addresses of links, on their rows that carry one: kept only for a
    // team's link.
    $destinationRows = g2ml_erasureSelect(
        $db,
        "SELECT `logUID`, `shortCode`, `orgHandle` FROM `tblActivityLog`
         WHERE `userUID` = ? AND `destinationURL` IS NOT NULL",
        'i',
        [$userUID]
    );

    // Go through the logged addresses of their links.
    foreach ($destinationRows as $destinationRow)
    {
        $key = (string) $destinationRow['orgHandle'] . "\n" . (string) $destinationRow['shortCode'];

        // Leave the address in place for a team's link.
        if (isset($links['team'][$key]))
        {
            continue;
        }

        // Remove the address from the row.
        g2ml_erasureRun(
            $db,
            "UPDATE `tblActivityLog` SET `destinationURL` = NULL WHERE `logUID` = ?",
            'i',
            [(int) $destinationRow['logUID']]
        );
    }

    // 2b — everything else about the connection. The audit actions keep the
    // link to the emptied account.
    $auditPlaceholders = implode(', ', array_fill(0, count(G2ML_ERASURE_AUDIT_ACTIONS), '?'));
    $auditTypes        = str_repeat('s', count(G2ML_ERASURE_AUDIT_ACTIONS));

    // Rows of the kinds that must stay linked to them: clear the connection details and the web address but keep the link to them.
    g2ml_erasureRun(
        $db,
        "UPDATE `tblActivityLog` SET " . G2ML_ERASURE_ACTIVITY_IDENTITY_SET . ",
                `requestPath` = NULL, `apiKeyUID` = NULL
         WHERE `userUID` = ? AND `logAction` IN (" . $auditPlaceholders . ")",
        'i' . $auditTypes,
        array_merge([$userUID], G2ML_ERASURE_AUDIT_ACTIONS)
    );

    // All other rows with their userUID: clear the connection details and the web address and the link to them.
    g2ml_erasureRun(
        $db,
        "UPDATE `tblActivityLog` SET " . G2ML_ERASURE_ACTIVITY_IDENTITY_SET . ",
                `requestPath` = NULL, `apiKeyUID` = NULL, `userUID` = NULL
         WHERE `userUID` = ? AND `logAction` NOT IN (" . $auditPlaceholders . ")",
        'i' . $auditTypes,
        array_merge([$userUID], G2ML_ERASURE_AUDIT_ACTIONS)
    );

    // 3 — 'create_link' rows logged without a userUID for links they made.
    foreach (['own', 'team'] as $whose)
    {
        foreach (array_keys($links[$whose]) as $key)
        {
            $parts = explode("\n", $key, 2);

            // Find the create-link rows for this link that were logged without a userUID.
            $createRows = g2ml_erasureSelect(
                $db,
                "SELECT `logUID` FROM `tblActivityLog`
                 WHERE `shortCode` = ? AND `logAction` = 'create_link'
                   AND `userUID` IS NULL AND `orgHandle` <=> ?",
                'ss',
                [$parts[1], $parts[0]]
            );

            // Clear the connection details, and for their own links the address shortened as well.
            foreach ($createRows as $createRow)
            {
                if ($whose === 'own')
                {
                    $sql = "UPDATE `tblActivityLog` SET " . G2ML_ERASURE_ACTIVITY_IDENTITY_SET . ",
                                   `requestPath` = NULL, `destinationURL` = NULL
                            WHERE `logUID` = ?";
                }
                else
                {
                    $sql = "UPDATE `tblActivityLog` SET " . G2ML_ERASURE_ACTIVITY_IDENTITY_SET . ",
                                   `requestPath` = NULL
                            WHERE `logUID` = ?";
                }

                // Run the chosen statement for this row.
                g2ml_erasureRun($db, $sql, 'i', [(int) $createRow['logUID']]);
            }
        }
    }

    // 4 — rows anywhere that mention the email address. INSTR on lower-cased
    // text finds every row that MIGHT hold it; g2ml_erasureScrubText() then
    // decides, so a near miss (jimbob@ for bob@) is read but never changed.
    // One scan of the table covers every search term.
    if (count($searchTerms) > 0)
    {
        $mentionRows = g2ml_erasureSelect(
            $db,
            "SELECT `logUID`, `userUID`, `logAction`, CAST(`logData` AS CHAR) AS `logDataText`, `requestPath`, `requestReferer`
             FROM `tblActivityLog`
             WHERE " . g2ml_erasureMentionCondition(
                "CONCAT_WS(' ', " . g2ml_erasureJSONAsText('logData') . ", `requestPath`, `requestReferer`)",
                count($searchTerms)
            ),
            str_repeat('s', count($searchTerms)),
            $searchTerms
        );

        // Go through the rows that mention their address.
        foreach ($mentionRows as $mentionRow)
        {
            $logDataText = g2ml_erasureScrubJSONText($mentionRow['logDataText'], $searchTerms);

            // Start from the logged web address.
            $requestPath = $mentionRow['requestPath'];

            // Replace their address in it, cut to fit the column.
            if ($requestPath !== null)
            {
                $requestPath = g2ml_erasureFit(g2ml_erasureScrubText((string) $requestPath, $searchTerms, true), 500);
            }

            // Start from the logged referring page.
            $requestReferer = $mentionRow['requestReferer'];

            // Replace their address in it, cut to fit the column.
            if ($requestReferer !== null)
            {
                $requestReferer = g2ml_erasureFit(g2ml_erasureScrubText((string) $requestReferer, $searchTerms, true), 500);
            }

            // Work out whether anything changed.
            $unchanged = ($logDataText === $mentionRow['logDataText']
                && $requestPath === $mentionRow['requestPath']
                && $requestReferer === $mentionRow['requestReferer']);

            // Leave a row that did not change.
            if ($unchanged)
            {
                continue;
            }

            // Whether this is their own signed-out action, which has no userUID and names them.
            $ownAction = ($mentionRow['userUID'] === null
                && g2ml_erasureIsOwnSignedOutAction((string) $mentionRow['logAction'], $mentionRow['logDataText'], $email));

            if ($ownAction)
            {
                // Their own signed-out action: the connection details are theirs.
                g2ml_erasureRun(
                    $db,
                    "UPDATE `tblActivityLog` SET " . G2ML_ERASURE_ACTIVITY_IDENTITY_SET . ",
                            `logData` = ?, `requestPath` = ?
                     WHERE `logUID` = ?",
                    'ssi',
                    [$logDataText, $requestPath, (int) $mentionRow['logUID']]
                );
            }
            else
            {
                g2ml_erasureRun(
                    $db,
                    "UPDATE `tblActivityLog` SET `logData` = ?, `requestPath` = ?, `requestReferer` = ?
                     WHERE `logUID` = ?",
                    'sssi',
                    [$logDataText, $requestPath, $requestReferer, (int) $mentionRow['logUID']]
                );
            }
        }
    }

    // 5 — rows about their LinksPages (lnks.page logs the slug and page number;
    // the page's own management rows log the page number and slug).
    foreach ($pages as $page)
    {
        $pageUID   = (int) $page['pageUID'];
        $slug      = strtolower((string) $page['slug']);
        if (isset($page['current'])) // The page says whether it is current.
        {
            $pageCurrentFlag = $page['current']; // Use it.
        }
        else // The page does not say.
        {
            $pageCurrentFlag = true; // Treat it as current.
        }
        $isCurrent = ($pageCurrentFlag === true); // True only for an exact true.

        if ($isCurrent && $slug !== '')
        {
            $pageRows = g2ml_erasureSelect(
                $db,
                "SELECT `logUID`, CAST(`logData` AS CHAR) AS `logDataText`, `requestPath`
                 FROM `tblActivityLog`
                 WHERE `logData` IS NOT NULL
                   AND (JSON_EXTRACT(`logData`, '$.pageUID') = ?
                        OR (`logAction` IN ('linkspage_view', 'linkspage_agegate')
                            AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`logData`, '$.slug'))) = ?))",
                'is',
                [$pageUID, $slug]
            );
        }
        else
        {
            // A page deleted earlier: its address may belong to somebody
            // else's page now, so only rows naming its page number count.
            $pageRows = g2ml_erasureSelect(
                $db,
                "SELECT `logUID`, CAST(`logData` AS CHAR) AS `logDataText`, `requestPath`
                 FROM `tblActivityLog`
                 WHERE `logData` IS NOT NULL AND JSON_EXTRACT(`logData`, '$.pageUID') = ?",
                'i',
                [$pageUID]
            );
        }

        // Go through each row about the page, skipping any whose data cannot be read.
        foreach ($pageRows as $pageRow)
        {
            try
            {
                $logData = json_decode((string) $pageRow['logDataText'], true, 512, JSON_THROW_ON_ERROR);
            }
            catch (\JsonException $e)
            {
                continue;
            }

            // Skip a row that names no address.
            if (!is_array($logData) || !isset($logData['slug']) || !is_string($logData['slug']))
            {
                continue;
            }

            // A row naming a page number must name THIS page. A row with no
            // page number (an address nobody had, or a refused age check)
            // is matched by the address alone.
            if (isset($logData['pageUID']) && (int) $logData['pageUID'] !== $pageUID)
            {
                continue;
            }

            // For a page deleted earlier, a row without a page number is matched only if its address is the page's own, so somebody else's page is left alone.
            if (!isset($logData['pageUID']) && ($slug === '' || strtolower($logData['slug']) !== $slug))
            {
                continue;
            }

            // The slug is taken from the row itself, so an older address the
            // page had before being renamed goes as well.
            $requestPath = $pageRow['requestPath'];

            // Replace the page's address in the logged web address, cut to fit the column.
            if ($requestPath !== null)
            {
                $requestPath = g2ml_erasureFit(g2ml_erasureScrubPagePath((string) $requestPath, $logData['slug']), 500);
            }

            // Replace the address in the logged data.
            $logData['slug'] = G2ML_ERASED_PLACEHOLDER;

            // Save the changed row.
            g2ml_erasureRun(
                $db,
                "UPDATE `tblActivityLog` SET `logData` = ?, `requestPath` = ? WHERE `logUID` = ?",
                'ssi',
                [json_encode($logData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $requestPath, (int) $pageRow['logUID']]
            );
        }
    }
}

/**
 * Remove the person from the error log (#247). Called only from
 * g2ml_anonymiseUserData(), inside its transaction.
 *
 *   - Rows recorded while they were signed in: the link to them (userUID), the
 *     IP address, the web address and the request headers go, and their email
 *     address and username are replaced in the error text. The error itself
 *     (what went wrong, in which file and line) is kept, so faults can still
 *     be fixed.
 *   - Any other row whose text, address or headers contain their email
 *     address: the address is replaced. Database errors repeat the value that
 *     caused them ("Duplicate entry 'name@example.com'"). When the row has no
 *     userUID and was recorded on one of their own signed-out pages
 *     (G2ML_ERASURE_OWN_SIGNED_OUT_PAGES, such as registration) the IP
 *     address and headers go as well; otherwise only the address changes.
 *
 * Every changed value is shortened to fit its column (g2ml_erasureFit()).
 * tblErrorLog has no index on userUID, so rows are found with a SELECT and
 * changed one at a time (see g2ml_erasureSelect() for why).
 *
 * @param  mysqli             $db
 * @param  int                $userUID
 * @param  array<int, string> $searchTerms
 * @param  string             $username     The person's username before erasure.
 * @return void
 */
function g2ml_eraseErrorLog(mysqli $db, int $userUID, array $searchTerms, string $username): void
{
    $ownTerms = $searchTerms;

    // Also search for their username, unless it was already replaced.
    if ($username !== '' && !str_starts_with($username, '[erased-'))
    {
        $ownTerms[] = strtolower($username);
    }

    // Read the error rows recorded while they were signed in.
    $ownRows = g2ml_erasureSelect(
        $db,
        "SELECT `errorUID`, `errorTitle`, `errorDetail`, `errorBacktrace`
         FROM `tblErrorLog` WHERE `userUID` = ?",
        'i',
        [$userUID]
    );

    // Go through their error rows.
    foreach ($ownRows as $ownRow)
    {
        $errorDetail = $ownRow['errorDetail'];

        // Replace their address and username in the error detail, cut to fit the column.
        if ($errorDetail !== null)
        {
            $errorDetail = g2ml_erasureFit(g2ml_erasureScrubText((string) $errorDetail, $ownTerms), 65535, true);
        }

        // The error backtrace as it was.
        $errorBacktrace = $ownRow['errorBacktrace'];

        // Replace their address and username in it, cut to fit the column.
        if ($errorBacktrace !== null)
        {
            $errorBacktrace = g2ml_erasureFit(g2ml_erasureScrubText((string) $errorBacktrace, $ownTerms), 65535, true);
        }

        // Remove the link to them, their IP address, web address and headers, and save the cleaned text.
        g2ml_erasureRun(
            $db,
            "UPDATE `tblErrorLog`
             SET `userUID` = NULL, `ipAddress` = NULL, `requestURL` = NULL, `requestHeaders` = NULL,
                 `errorTitle` = ?, `errorDetail` = ?, `errorBacktrace` = ?
             WHERE `errorUID` = ?",
            'sssi',
            [
                g2ml_erasureFit(g2ml_erasureScrubText((string) $ownRow['errorTitle'], $ownTerms), 500),
                $errorDetail,
                $errorBacktrace,
                (int) $ownRow['errorUID'],
            ]
        );
    }

    // Stop when there is nothing to search for.
    if (count($searchTerms) === 0)
    {
        return;
    }

    // Find the error rows that mention their address anywhere.
    $mentionRows = g2ml_erasureSelect(
        $db,
        "SELECT `errorUID`, `userUID`, `errorTitle`, `errorDetail`, `errorBacktrace`, `requestURL`,
                CAST(`requestHeaders` AS CHAR) AS `requestHeadersText`
         FROM `tblErrorLog`
         WHERE " . g2ml_erasureMentionCondition(
            "CONCAT_WS(' ', `errorTitle`, `errorDetail`, `errorBacktrace`, `requestURL`, " . g2ml_erasureJSONAsText('requestHeaders') . ")",
            count($searchTerms)
        ),
        str_repeat('s', count($searchTerms)),
        $searchTerms
    );

    // The length each column can hold, and whether it counts bytes.
    $limits = [
        'errorTitle'     => [500, false],
        'errorDetail'    => [65535, true],
        'errorBacktrace' => [65535, true],
        'requestURL'     => [500, false],
    ];

    // Go through the rows that mention their address.
    foreach ($mentionRows as $mentionRow)
    {
        $changed = [];

        // Clean each column and keep the results.
        foreach ($limits as $column => $limit)
        {
            if ($mentionRow[$column] !== null)
            {
                $changed[$column] = g2ml_erasureFit(g2ml_erasureScrubText((string) $mentionRow[$column], $searchTerms, ($column === 'requestURL')), $limit[0], $limit[1]);
            }
            else
            {
                $changed[$column] = null;
            }
        }

        // Clean the request headers as JSON.
        $changed['requestHeaders'] = g2ml_erasureScrubJSONText($mentionRow['requestHeadersText'], $searchTerms);

        // Work out whether anything changed.
        $unchanged = ($changed['errorTitle'] === $mentionRow['errorTitle']
            && $changed['errorDetail'] === $mentionRow['errorDetail']
            && $changed['errorBacktrace'] === $mentionRow['errorBacktrace']
            && $changed['requestURL'] === $mentionRow['requestURL']
            && $changed['requestHeaders'] === $mentionRow['requestHeadersText']);

        // Leave a row that did not change.
        if ($unchanged)
        {
            continue;
        }

        if ($mentionRow['userUID'] === null && g2ml_erasureIsOwnSignedOutPage($mentionRow['requestURL']))
        {
            // Recorded on one of their own signed-out pages: the IP address
            // and headers are the person's.
            $changed['requestHeaders'] = null;
            $sql = "UPDATE `tblErrorLog`
                    SET `errorTitle` = ?, `errorDetail` = ?, `errorBacktrace` = ?, `requestURL` = ?, `requestHeaders` = ?,
                        `ipAddress` = NULL
                    WHERE `errorUID` = ?";
        }
        else
        {
            $sql = "UPDATE `tblErrorLog`
                    SET `errorTitle` = ?, `errorDetail` = ?, `errorBacktrace` = ?, `requestURL` = ?, `requestHeaders` = ?
                    WHERE `errorUID` = ?";
        }

        // Save the cleaned values.
        g2ml_erasureRun(
            $db,
            $sql,
            'sssssi',
            [
                $changed['errorTitle'],
                $changed['errorDetail'],
                $changed['errorBacktrace'],
                $changed['requestURL'],
                $changed['requestHeaders'],
                (int) $mentionRow['errorUID'],
            ]
        );
    }
}

/**
 * Replace a key's name in the records of making and withdrawing it (#438). The
 * name is what the person typed, and may hold their own name. The records stay.
 *
 * @param  mysqli $db
 * @param  int    $apiKeyUID  The key.
 * @return void
 */
function g2ml_eraseAPIKeyNameFromRecords(mysqli $db, int $apiKeyUID): void
{
    // Found through the action's index, then by the key's number in the record.
    $records = g2ml_erasureSelect(
        $db,
        "SELECT `logUID` FROM `tblActivityLog`
         WHERE `logAction` IN ('api_key_created', 'api_key_revoked') AND JSON_EXTRACT(`logData`, '$.apiKeyUID') = ?",
        'i',
        [$apiKeyUID]
    );

    // One at a time, by primary key, so nothing else is locked.
    foreach ($records as $record)
    {
        g2ml_erasureRun(
            $db,
            "UPDATE `tblActivityLog` SET `logData` = JSON_SET(`logData`, '$.keyName', ?) WHERE `logUID` = ?",
            'si',
            [G2ML_ERASED_PLACEHOLDER, (int) $record['logUID']]
        );
    }
}

/**
 * Remove the person's API keys (#247).
 *
 *   - A key of their own (in '[default]', or in an organisation nobody else is
 *     active in) is DELETED. Its request-log rows lose the IP address,
 *     browser string and request body first, then lose the key link through
 *     FK_apireq_key (ON DELETE SET NULL).
 *   - A key made in an organisation that still has another active member is
 *     KEPT, switched off, with its name replaced (it may be the person's
 *     name), so the team keeps the record of how that key was used (D-022).
 *     Its request-log rows lose only the IP address and browser string; what
 *     was asked for stays with the team.
 *
 * Either way the key had already stopped working: a key only works while its
 * owner's account is active.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @return void
 */
function g2ml_eraseAPIKeys(mysqli $db, int $userUID): void
{
    $keys = g2ml_erasureSelect(
        $db,
        "SELECT `k`.`apiKeyUID`,
                (`k`.`orgHandle` = '[default]' OR NOT EXISTS (
                    SELECT 1 FROM `tblUsers` AS `m`
                    WHERE `m`.`orgHandle` = `k`.`orgHandle` AND `m`.`userUID` <> ? AND `m`.`isActive` = 1)) AS `isOwn`
         FROM `tblAPIKeys` AS `k` WHERE `k`.`userUID` = ?",
        'ii',
        [$userUID, $userUID]
    );

    // Empty the stored replies their keys' calls left (#440), while the keys still say whose they are.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'api_idempotency.php'; // Not every caller has loaded it.
    g2ml_apiIdempotencyEmptyForOwner($db, $userUID); // Throws on failure, as the rest of the erasure does.

    // Whether withdrawn keys can be dated (migration 066).
    $canDate = g2ml_apiKeyWithdrawalColumnsExist($db);

    // Go through each of their keys.
    foreach ($keys as $key)
    {
        $apiKeyUID = (int) $key['apiKeyUID'];

        // The records of making and withdrawing it keep everything but its name (#438).
        g2ml_eraseAPIKeyNameFromRecords($db, $apiKeyUID);

        // A key of their own is cleared and then deleted.
        if ((int) $key['isOwn'] === 1)
        {
            g2ml_erasureRun(
                $db,
                "UPDATE `tblAPIRequestLog` SET `ipAddress` = '0.0.0.0', `userAgent` = NULL, `requestBody` = NULL
                 WHERE `apiKeyUID` = ?",
                'i',
                [$apiKeyUID]
            );
            g2ml_erasureRun($db, "DELETE FROM `tblAPIKeys` WHERE `apiKeyUID` = ?", 'i', [$apiKeyUID]);
        }
        else
        {
            g2ml_erasureRun(
                $db,
                "UPDATE `tblAPIRequestLog` SET `ipAddress` = '0.0.0.0', `userAgent` = NULL WHERE `apiKeyUID` = ?",
                'i',
                [$apiKeyUID]
            );
            // A key still on is dated as withdrawn now (#438). One already off keeps its date. The date comes
            // first: the server applies the changes from left to right.
            $dated = '';

            if ($canDate) // Migration 066 has run.
            {
                $dated = '`revokedAt` = IF(`isActive` = 1, NOW(), `revokedAt`), '; // Only for a key still on.
            }

            // Switched off and renamed.
            g2ml_erasureRun(
                $db,
                "UPDATE `tblAPIKeys` SET " . $dated . "`isActive` = 0, `keyName` = ? WHERE `apiKeyUID` = ?",
                'si',
                [G2ML_ERASED_PLACEHOLDER, $apiKeyUID]
            );
        }
    }
}

/**
 * The organisation a person is the ONLY active member of, if any (D-031).
 *
 * "Only active member" uses the same rule as the links (D-022): the shared
 * '[default]' organisation never counts, and nobody else in the organisation
 * has an active account. Used when the request is made (to decide whether to
 * ask) and again at erasure (in case somebody joined meanwhile).
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @return array{orgHandle: string, orgName: string}|null
 */
function g2ml_soleOrganisationFor(mysqli $db, int $userUID): ?array
{
    $rows = g2ml_erasureSelect(
        $db,
        "SELECT `o`.`orgHandle`, `o`.`orgName`
         FROM `tblUsers` AS `u`
         INNER JOIN `tblOrganisations` AS `o` ON `o`.`orgHandle` = `u`.`orgHandle`
         WHERE `u`.`userUID` = ?
           AND `u`.`orgHandle` <> '[default]'
           AND NOT EXISTS (
               SELECT 1 FROM `tblUsers` AS `m`
               WHERE `m`.`orgHandle` = `u`.`orgHandle` AND `m`.`userUID` <> `u`.`userUID` AND `m`.`isActive` = 1)",
        'i',
        [$userUID]
    );

    // Return nothing when they are not the only member of any organisation.
    if (count($rows) === 0)
    {
        return null;
    }

    return ['orgHandle' => (string) $rows[0]['orgHandle'], 'orgName' => (string) $rows[0]['orgName']];
}

/**
 * The name a removed organisation is given. It is NOT how a removed
 * organisation is recognised: tblOrganisations.removedAt is.
 */
const G2ML_REMOVED_ORG_NAME = '[DELETED]';

/**
 * SQL condition, for a table aliased `l` that has orgHandle and the link
 * columns, meaning "this link still works or will work again": switched on,
 * or switched off only by staff and due back on when the block is removed
 * (staffPreviousIsActive = 1, #325), and not past its end date. Fixed text.
 */
const G2ML_ERASURE_WORKING_LINK_SQL = "(`l`.`isActive` = 1 OR `l`.`staffPreviousIsActive` = 1)
                AND (`l`.`endDate` IS NULL OR `l`.`endDate` > UTC_TIMESTAMP())";

/**
 * Finish a removed organisation once none of its links still works (D-039,
 * D-041; finding 5 of the #247 review): its links are marked switched off,
 * the organisation is switched off, and its custom short web addresses are
 * blocked.
 *
 * LINKS ARE NEVER DELETED (D-041). Every link of the organisation stays, with
 * its QR code connection (qrCodeExternalID, qrCodeUUID, qrCodeLinkedAt)
 * untouched. A link the person chose to keep working (30 days, 90 days,
 * 1 year or for ever, D-021) keeps working until its end date; removing the
 * organisation does not shorten that. Once no link works any more, any link
 * still marked on (one whose end date has passed) is set to isActive = 0, so
 * every link of the organisation reads as switched off, and the
 * organisation's own isActive becomes 0. Redirects never look at the
 * organisation's isActive, and this only happens when no link works, so no
 * working link is affected.
 *
 * A blocked address is NOT deleted: its row stays with blockedAt set, switched
 * off and with its verification token, default flag and LinksPage pointer
 * cleared. sp_lookupShortURL then still finds the row and, because it is not
 * active, never looks at g2my.link's codes; the redirect page shows "not
 * found" for a blocked address. The unique key on the address means nobody
 * else can add it, and the dashboard refuses to verify, change or delete a
 * blocked row (web/_functions/org.php).
 *
 * The old domain records (tblOrgDomains, no longer used to route anything)
 * are deleted at the same moment.
 *
 * While a link of the organisation still works, nothing changes, because that
 * link's address is on these domains. The retention job calls
 * g2ml_blockFreedDomains() to try again later.
 *
 * @param  mysqli $db
 * @param  string $orgHandle
 * @return array<int, string>  The addresses blocked now (empty when none).
 */
function g2ml_blockOrganisationDomainsIfUnused(mysqli $db, string $orgHandle): array
{
    $working = g2ml_erasureSelect(
        $db,
        "SELECT COUNT(*) AS `n` FROM `tblShortURLs` AS `l`
         WHERE `l`.`orgHandle` = ? AND " . G2ML_ERASURE_WORKING_LINK_SQL,
        's',
        [$orgHandle]
    );

    // Do nothing while any link of the organisation still works.
    if ((int) $working[0]['n'] > 0)
    {
        return [];
    }

    // D-041: switched off, never deleted. Staff-blocked links are left as
    // staff set them (they reach here only with staffPreviousIsActive not 1).
    g2ml_erasureRun(
        $db,
        "UPDATE `tblShortURLs` SET `isActive` = 0 WHERE `orgHandle` = ? AND `isActive` = 1",
        's',
        [$orgHandle]
    );
    g2ml_erasureRun(
        $db,
        "UPDATE `tblOrganisations` SET `isActive` = 0 WHERE `orgHandle` = ? AND `orgHandle` <> '[default]'",
        's',
        [$orgHandle]
    );

    // The domain names that are about to be blocked.
    $domainNames = [];

    // Add the organisation's short domains that are not blocked yet.
    foreach (g2ml_erasureSelect($db, "SELECT `shortDomain` FROM `tblOrgShortDomains` WHERE `orgHandle` = ? AND `blockedAt` IS NULL", 's', [$orgHandle]) as $row)
    {
        $domainNames[] = (string) $row['shortDomain'];
    }

    // Add the organisation's old domain records.
    foreach (g2ml_erasureSelect($db, "SELECT `domainName` FROM `tblOrgDomains` WHERE `orgHandle` = ?", 's', [$orgHandle]) as $row)
    {
        $domainNames[] = (string) $row['domainName'];
    }

    // Block the short domains, and delete the old domain records.
    g2ml_erasureRun(
        $db,
        "UPDATE `tblOrgShortDomains`
         SET `blockedAt` = UTC_TIMESTAMP(), `isActive` = 0, `isDefault` = 0,
             `verificationToken` = NULL, `linksPageUID` = NULL
         WHERE `orgHandle` = ? AND `blockedAt` IS NULL",
        's',
        [$orgHandle]
    );
    g2ml_erasureRun($db, "DELETE FROM `tblOrgDomains` WHERE `orgHandle` = ?", 's', [$orgHandle]);

    // Replace the names in the activity log when there were any domains.
    if (count($domainNames) > 0)
    {
        g2ml_erasureScrubOrganisationLog($db, $orgHandle, false, $domainNames);
    }

    return $domainNames;
}

/**
 * Replace an organisation's name, or the names of its removed domains, in the
 * activity log's logData (keys orgName, domain, shortDomain).
 *
 * @param  mysqli             $db
 * @param  string             $orgHandle
 * @param  bool               $orgName      Replace orgName values.
 * @param  array<int, string> $domainNames  Domain names to replace.
 * @return void
 */
function g2ml_erasureScrubOrganisationLog(mysqli $db, string $orgHandle, bool $orgName, array $domainNames): void
{
    $lowerDomains = array_map('strtolower', $domainNames);

    // Read the log rows that belong to the organisation or name it.
    $logRows = g2ml_erasureSelect(
        $db,
        "SELECT `logUID`, CAST(`logData` AS CHAR) AS `logDataText` FROM `tblActivityLog`
         WHERE `logData` IS NOT NULL
           AND (`orgHandle` = ? OR JSON_UNQUOTE(JSON_EXTRACT(`logData`, '$.orgHandle')) = ?)",
        'ss',
        [$orgHandle, $orgHandle]
    );

    // Go through the rows, skipping any whose data cannot be read.
    foreach ($logRows as $logRow)
    {
        try
        {
            $logData = json_decode((string) $logRow['logDataText'], true, 512, JSON_THROW_ON_ERROR);
        }
        catch (\JsonException $e)
        {
            continue;
        }

        // Skip a row whose data is not a list or object.
        if (!is_array($logData))
        {
            continue;
        }

        // Note whether anything in this row changes.
        $rowChanged = false;

        // Replace the organisation's name when it was asked for and it holds one.
        if ($orgName && isset($logData['orgName']) && is_string($logData['orgName']) && $logData['orgName'] !== G2ML_ERASED_PLACEHOLDER)
        {
            $logData['orgName'] = G2ML_ERASED_PLACEHOLDER;
            $rowChanged         = true;
        }

        // Replace a domain name that is one of the removed ones.
        foreach (['domain', 'shortDomain'] as $domainKey)
        {
            if (isset($logData[$domainKey]) && is_string($logData[$domainKey]) && in_array(strtolower($logData[$domainKey]), $lowerDomains, true))
            {
                $logData[$domainKey] = G2ML_ERASED_PLACEHOLDER;
                $rowChanged          = true;
            }
        }

        // Save the row only when something changed.
        if ($rowChanged)
        {
            g2ml_erasureRun(
                $db,
                "UPDATE `tblActivityLog` SET `logData` = ? WHERE `logUID` = ?",
                'si',
                [json_encode($logData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), (int) $logRow['logUID']]
            );
        }
    }
}

/**
 * Remove an organisation's details (D-031 'remove'). Used at erasure, when the
 * person answers the e-mailed question later, and when that question runs out
 * (D-040). The caller has already checked that nobody else is an active
 * member.
 *
 *   - tblOrganisations: the name becomes G2ML_REMOVED_ORG_NAME; description,
 *     notes, logo, website, domain and fallback address are cleared. The row
 *     and its handle stay, because its links and any payment records point at
 *     it.
 *   - Pending invitations into it are cancelled, so nobody joins an
 *     organisation whose only member has gone.
 *   - Its name is replaced in the activity log.
 *   - removedAt is set: the marker the scheduled job uses to finish the
 *     organisation (never its name, which anybody could choose).
 *   - Its links are kept, with their QR code connections (D-041). Only the
 *     links the remover chose to keep working (keptByDeletionRequestUID is
 *     this request) stay on, for the period they chose; every other link is
 *     switched off now. Once none works, the organisation is switched off and
 *     its custom short web addresses are blocked: now if no link works
 *     already, otherwise later (g2ml_blockOrganisationDomainsIfUnused()).
 *
 * @param  mysqli   $db
 * @param  string   $orgHandle
 * @param  int|null $requestUID  The remover's deletion request.
 * @return void
 */
function g2ml_removeOrganisationDetails(mysqli $db, string $orgHandle, ?int $requestUID): void
{
    g2ml_erasureRun(
        $db,
        "UPDATE `tblOrganisations`
         SET `orgName` = ?, `orgURL` = NULL, `orgDomain` = NULL, `orgFallbackURL` = NULL,
             `orgDescription` = NULL, `orgLogoPath` = NULL, `orgNotes` = NULL,
             `removedAt` = IFNULL(`removedAt`, UTC_TIMESTAMP())
         WHERE `orgHandle` = ?",
        'ss',
        [G2ML_REMOVED_ORG_NAME, $orgHandle]
    );

    // D-041: only a link the REMOVER chose to keep working stays on. Every
    // other link of the organisation (including links left by members erased
    // earlier, whatever they chose) is switched off now, never deleted. A
    // staff-blocked link is told not to come back on when the block is lifted
    // (the same rule as g2ml_applyLinkChoiceOnErasure()).
    g2ml_erasureRun(
        $db,
        "UPDATE `tblShortURLs`
         SET `isActive` = 0,
             `staffPreviousIsActive` = IF(`staffDisabledAt` IS NULL, NULL, 0)
         WHERE `orgHandle` = ?
           AND (`isActive` = 1 OR `staffPreviousIsActive` = 1)
           AND NOT (`keptByDeletionRequestUID` <=> ?)",
        'si',
        [$orgHandle, $requestUID]
    );

    // Cancel the organisation's pending invitations.
    g2ml_erasureRun(
        $db,
        "UPDATE `tblOrgInvitations` SET `status` = 'cancelled' WHERE `orgHandle` = ? AND `status` = 'pending'",
        's',
        [$orgHandle]
    );

    // Replace the organisation's name in the activity log.
    g2ml_erasureScrubOrganisationLog($db, $orgHandle, true, []);

    // Block its short domains if no link of the organisation still works.
    g2ml_blockOrganisationDomainsIfUnused($db, $orgHandle);
}

/**
 * Does an organisation (other than '[default]') have no active member at all?
 * Used just before its details are removed: at erasure (the person's own
 * account is already switched off by then, in the same transaction), when an
 * e-mailed answer or its deadline is carried out, and for an organisation the
 * person has left (D-113).
 *
 * Inside a transaction it LOCKS, in this order, the organisation's row and
 * then every account row in it, together with the range of the organisation
 * index those rows sit in, until the transaction ends (#379). While it holds
 * them, a statement that puts an account into the organisation, or switches
 * one on in it, waits. acceptInvitation() (org.php) locks the organisation's
 * row first too, and refuses an organisation already marked removed, so a
 * join cannot slip in between this check and a removal made in the same
 * transaction. Outside a transaction it is a plain check.
 *
 * @param  mysqli $db
 * @param  string $orgHandle
 * @return bool
 */
function g2ml_organisationHasNoActiveMember(mysqli $db, string $orgHandle): bool
{
    if ($orgHandle === '[default]')
    {
        return false;
    }

    // The organisation's row first, in the same order as a join.
    g2ml_erasureSelect($db, "SELECT `orgHandle` FROM `tblOrganisations` WHERE `orgHandle` = ? FOR UPDATE", 's', [$orgHandle]);

    // Every account in it, locked; counted here rather than by the database so the lock covers them all.
    $members = g2ml_erasureSelect(
        $db,
        "SELECT `userUID`, `isActive` FROM `tblUsers` WHERE `orgHandle` = ? FOR UPDATE",
        's',
        [$orgHandle]
    );

    // One at a time.
    foreach ($members as $member)
    {
        // An active member.
        if ((int) $member['isActive'] === 1)
        {
            // It is not empty.
            return false;
        }
    }

    // Nobody active.
    return true;
}

/**
 * PURE — the time from which nobody else may have been in an organisation
 * for a "remove" to be carried out (#379): the earlier of when the person was
 * asked and when they answered, whichever are known. The earlier time looks
 * further back, so it removes less (owner decisions D-115, D-119).
 *
 * @param  string|null $answeredAt  When the answer was given (database time).
 * @param  string|null $askedAt     When the question was asked (database time).
 * @return string|null              Null when neither is known.
 */
function g2ml_orgChoiceSinceTime(?string $answeredAt, ?string $askedAt): ?string
{
    // Neither known.
    if ($answeredAt === null)
    {
        // The other, which may be null too.
        return $askedAt;
    }

    // Only the answer time.
    if ($askedAt === null)
    {
        // That one.
        return $answeredAt;
    }

    // Both: the earlier (same text form, so text order is time order).
    if (strcmp($askedAt, $answeredAt) < 0)
    {
        // Asked first.
        return $askedAt;
    }

    // Answered first, or at the same moment.
    return $answeredAt;
}

/**
 * Has anybody other than this person been in an organisation since a given
 * time (owner decisions D-115 and D-119, #379)? Every read here is a locking
 * read, after g2ml_organisationHasNoActiveMember() has locked the
 * organisation's row and the account rows in it, so it sees the latest data
 * and holds it until the transaction ends.
 *
 * The answer is a reason not to remove, or null when, as far as anything
 * stored shows, nobody else has been in it:
 *
 *   - 'active'   somebody is an active member now (D-022, D-113);
 *   - 'since'    somebody joined it through an invitation at or after the time
 *                (tblOrganisations.lastJoinedAt, stamped by acceptInvitation(),
 *                even if they have since left or been erased), or another
 *                account in it now was created or changed at or after the time
 *                (a move made some other way, or an account erased since);
 *   - 'unknown'  the time is not known, it is the shared organisation, or
 *                migration 059 has not run: it cannot be confirmed, so nothing
 *                is removed.
 *
 * The one thing this cannot see is an account moved into the organisation
 * and out again other than by an invitation (the site has no such screen):
 * nothing stored records that.
 *
 * @param  mysqli      $db
 * @param  string      $orgHandle  The organisation.
 * @param  int         $userUID    The person (their own account does not count).
 * @param  string|null $since      From g2ml_orgChoiceSinceTime().
 * @return string|null             'active', 'since', 'unknown', or null for nobody.
 */
function g2ml_orgChoiceSomebodyElseSince(mysqli $db, string $orgHandle, int $userUID, ?string $since): ?string
{
    // The shared organisation, or no migration: cannot be confirmed.
    if (g2ml_orgHandlesMatch($orgHandle, '[default]') || !g2ml_orgChoiceOrgColumnExists($db))
    {
        // Remove nothing.
        return 'unknown';
    }

    // Somebody active now, under the lock (organisation row first).
    if (!g2ml_organisationHasNoActiveMember($db, $orgHandle))
    {
        // Somebody is in it.
        return 'active';
    }

    // No time to measure from: cannot be confirmed.
    if ($since === null)
    {
        // Remove nothing.
        return 'unknown';
    }

    // Somebody joined through an invitation at or after the time (a locking read: the latest value).
    $joined = g2ml_erasureSelect(
        $db,
        "SELECT (`lastJoinedAt` IS NOT NULL AND `lastJoinedAt` >= ?) AS `joinedSince` FROM `tblOrganisations` WHERE `orgHandle` = ? FOR UPDATE",
        'ss',
        [$since, $orgHandle]
    );

    // A missing organisation: cannot be confirmed.
    if (count($joined) === 0)
    {
        // Remove nothing.
        return 'unknown';
    }

    // A join since.
    if ((int) $joined[0]['joinedSince'] === 1)
    {
        // Somebody has been in it.
        return 'since';
    }

    // Any other account in it now, made or changed at or after the time (a locking read).
    $touched = g2ml_erasureSelect(
        $db,
        "SELECT `userUID` FROM `tblUsers`
         WHERE `orgHandle` = ? AND `userUID` <> ? AND (`createdAt` >= ? OR `updatedAt` >= ?)
         FOR UPDATE",
        'siss',
        [$orgHandle, $userUID, $since, $since]
    );

    // One or more.
    if (count($touched) > 0)
    {
        // Somebody has been in it.
        return 'since';
    }

    // Nobody else, as far as anything stored shows.
    return null;
}

/**
 * Remove an organisation's details if nobody else has been in it since a
 * given time; otherwise remove nothing (#379). Runs inside the caller's
 * transaction, so the checks and the removal hold the same locks. Used for
 * every removal on a person's answer or on the deadline:
 *
 *   - the organisation they are still in, on a stored "remove" or on the
 *     deadline: measured from the earlier of when they were asked and when
 *     they answered (owner decision D-119);
 *   - an organisation they have LEFT, on a "remove" they answered (D-113,
 *     D-115): the same, and the removal is also recorded in the activity log
 *     as a kept security record ('org_choice_left_removed'), naming the
 *     request and the organisation's handle only.
 *
 * @param  mysqli      $db
 * @param  string      $orgHandle   The organisation.
 * @param  int|null    $requestUID  Their deletion request.
 * @param  int         $userUID     The person.
 * @param  string|null $since       From g2ml_orgChoiceSinceTime().
 * @param  bool        $left        True for an organisation they have left.
 * @return string                   'removed', 'team' (somebody is in it now) or 'blocked' (somebody has been, or it cannot be confirmed).
 */
function g2ml_orgChoiceRemoveIfNobodyElse(mysqli $db, string $orgHandle, ?int $requestUID, int $userUID, ?string $since, bool $left): string
{
    // Why not, if anything.
    $reason = g2ml_orgChoiceSomebodyElseSince($db, $orgHandle, $userUID, $since);

    // Somebody else is, or has been, in it, or that cannot be ruled out.
    if ($reason !== null)
    {
        // Said in the error log, without the organisation's name.
        g2ml_serverLog('[Go2My.Link] NOTICE: deletion request ' . (string) $requestUID . ' asked to remove an organisation, but nothing of it was removed (' . $reason . '): somebody else is or has been in it since the person was asked, or that cannot be confirmed (D-115, D-119).');

        // Somebody in it now.
        if ($reason === 'active')
        {
            // A team.
            return 'team';
        }

        // Has been, or cannot be confirmed.
        return 'blocked';
    }

    // The removal itself.
    g2ml_removeOrganisationDetails($db, $orgHandle, $requestUID);

    // A left organisation: a kept security record, in the same transaction, so it exists only if the removal does.
    if ($left && function_exists('logActivity'))
    {
        // The request and the handle; no name, no address.
        logActivity('org_choice_left_removed', 'success', null, [
            'logData' => ['requestUID' => $requestUID, 'orgHandle' => $orgHandle],
        ]);
    }

    // Removed.
    return 'removed';
}

/**
 * How many days the person has to answer the e-mailed organisation question
 * (D-040): the global administrator's setting gdpr.org_choice_wait_days,
 * default 30, kept between 1 and 365.
 *
 * @return int
 */
function g2ml_orgChoiceWaitDays(): int
{
    $days = 30;

    // Start from the setting, when the settings code is loaded.
    if (function_exists('getSetting'))
    {
        $setting = getSetting('gdpr.org_choice_wait_days', 30);

        // Use the setting when it is a number.
        if (is_numeric($setting))
        {
            $days = (int) $setting;
        }
    }

    // At least 1 day.
    if ($days < 1)
    {
        $days = 1;
    }

    // At most 365 days.
    if ($days > 365)
    {
        $days = 365;
    }

    return $days;
}

/**
 * Apply the organisation choice at erasure (D-031, D-040, D-113, D-115).
 * Called only from g2ml_anonymiseUserData(), inside its transaction, AFTER the
 * person's account row has been switched off and AFTER the link choice has
 * been applied (whether any link still works decides the domains).
 *
 * When there is a deletion request, its stored answer and organisations are
 * read again here, because the question asked just before this transaction
 * may have changed them; $orgChoice is used only when there is no request row.
 *
 * FIRST, each organisation the person has LEFT whose details they asked to
 * remove: those listed in orgChoiceLeftOrgs when they were asked about their
 * new organisation, and a stored "remove" they gave (one with an answer time:
 * a "remove" from the deadline has none and is never used this way, D-116)
 * whose organisation is not the one they are in now. Each is removed only if nobody else has been in it since
 * they were asked or answered, whichever was earlier
 * (g2ml_orgChoiceRemoveIfNobodyElse(), checked under the same locks as the
 * removal). That answer is never applied to any other organisation, and one
 * they are back in is skipped here.
 *
 * THEN the organisation they are in now. Nothing happens unless the person
 * was its only active member and it is not '[default]'. Only an answer about
 * THIS organisation is used (g2ml_orgChoiceAppliesTo()):
 *
 *   - 'remove': removed only if, checked under lock immediately before the
 *     removal, nobody else is an active member (somebody who joined while
 *     the erasure was running makes it a team, D-022) and nobody else has
 *     been in it since they were asked or answered (the same check as D-115,
 *     applied here under owner decision D-119). If that cannot be confirmed,
 *     nothing is removed.
 *   - 'keep': nothing changes.
 *   - No answer that applies: the details wait. The question was asked by
 *     e-mail before this transaction began (g2ml_orgChoiceAskBeforeErasure(),
 *     D-040), or recorded as undelivered (D-047); either way the answer, or
 *     the deadline, settles it later (g2ml_orgChoiceSettle()).
 *
 * @param  mysqli      $db
 * @param  int         $userUID
 * @param  string|null $orgChoice   The answer when there is no request row; NULL when not answered.
 * @param  int|null    $requestUID  The deletion request being carried out.
 * @return void
 */
function g2ml_eraseOrganisation(mysqli $db, int $userUID, ?string $orgChoice, ?int $requestUID): void
{
    // The organisation the answer is about: unknown unless the request records it.
    $answerOrgHandle = null;
    // When the answer was given: unknown unless recorded.
    $answeredAt = null;
    // When the question was asked: unknown unless recorded.
    $askedAt = null;
    // Organisations they left and asked to have removed.
    $leftList = [];
    // Whether migration 059 has added the columns.
    $orgColumnsExist = g2ml_orgChoiceOrgColumnExists($db);

    // A request is being carried out: its row is the record of the answer.
    if ($requestUID !== null)
    {
        // Read as NULL when the columns are not there (fixed texts only).
        $recordedColumns = 'NULL AS `answerOrgHandle`, NULL AS `askedAt`, NULL AS `answeredAt`, NULL AS `leftOrgs`';

        // The columns are there.
        if ($orgColumnsExist)
        {
            // Read them.
            $recordedColumns = '`orgChoiceOrgHandle` AS `answerOrgHandle`, `orgChoiceAskedAt` AS `askedAt`, `orgChoiceAnsweredAt` AS `answeredAt`, `orgChoiceLeftOrgs` AS `leftOrgs`';
        }

        // The answer as stored now. Not locked: an answer arriving meanwhile waits on the account row
        // this erasure holds, then sees the account erased and is carried out itself (g2ml_orgChoiceSettle()).
        $stored = g2ml_erasureSelect(
            $db,
            "SELECT `orgChoice`, " . $recordedColumns . " FROM `tblDataDeletionRequests` WHERE `requestUID` = ?",
            'i',
            [$requestUID]
        );

        // The row is there.
        if (count($stored) > 0)
        {
            // Its answer, which may be none.
            $orgChoice = $stored[0]['orgChoice'];
            // The organisation it is about, which may be unrecorded.
            $answerOrgHandle = $stored[0]['answerOrgHandle'];
            // When it was given.
            $answeredAt = $stored[0]['answeredAt'];
            // When the question was asked, if it was.
            $askedAt = $stored[0]['askedAt'];
            // Left organisations saved earlier.
            $leftList = g2ml_orgChoiceLeftList($stored[0]['leftOrgs']);
        }
    }

    // The organisation the person is in now (their row is already locked by the erasure).
    $current = g2ml_erasureSelect($db, "SELECT `orgHandle` FROM `tblUsers` WHERE `userUID` = ?", 'i', [$userUID]);
    // None when the row is missing.
    $currentOrgHandle = null;

    // The row is there.
    if (count($current) > 0)
    {
        // Its organisation.
        $currentOrgHandle = (string) $current[0]['orgHandle'];
    }

    // From when nobody else may have been in the organisation the stored answer is about (D-115, D-119).
    $since = g2ml_orgChoiceSinceTime($answeredAt, $askedAt);

    // A "remove" the person GAVE (it has an answer time; silence has none, D-116) about one they are no longer in:
    // it is a left organisation too.
    if ($orgChoice === 'remove' && $answeredAt !== null && $answerOrgHandle !== null && !g2ml_orgHandlesMatch($answerOrgHandle, $currentOrgHandle))
    {
        // With its own time.
        $leftList = g2ml_orgChoiceLeftListAdd($leftList, (string) $answerOrgHandle, $since);
    }

    // D-113 and D-115: each organisation they left, unless they are back in it.
    foreach ($leftList as $leftEntry)
    {
        // Back in it, or the shared organisation: skipped.
        if (g2ml_orgHandlesMatch($leftEntry['orgHandle'], $currentOrgHandle) || g2ml_orgHandlesMatch($leftEntry['orgHandle'], '[default]'))
        {
            // Not this one.
            continue;
        }

        // Removed only if nobody else has been in it since they were asked or answered.
        g2ml_orgChoiceRemoveIfNobodyElse($db, $leftEntry['orgHandle'], $requestUID, $userUID, $leftEntry['since'], true);
    }

    // Find the organisation they are the only active member of.
    $organisation = g2ml_soleOrganisationFor($db, $userUID);

    // Do nothing when there is none.
    if ($organisation === null)
    {
        return;
    }

    // Only an answer about this organisation counts.
    $applies = g2ml_orgChoiceAppliesTo($orgChoice, $answerOrgHandle, $organisation['orgHandle']);

    // An answer was stored but is not about this organisation (or cannot be tied to it).
    if ($orgChoice !== null && $applies === null)
    {
        // Said in the error log; nothing of this organisation is removed on it.
        g2ml_serverLog('[Go2My.Link] NOTICE: g2ml_eraseOrganisation — the stored organisation answer for user ' . $userUID . ' is not about the organisation they are the only member of now, so it is not used for it and its details wait for the e-mailed question (#379).');
    }

    // An answer to keep the organisation leaves it as it is.
    if ($applies === 'keep')
    {
        return;
    }

    if ($applies === 'remove')
    {
        // Checked under lock immediately before the removal: nobody else in it now, nor since (D-022, D-119).
        g2ml_orgChoiceRemoveIfNobodyElse($db, $organisation['orgHandle'], $requestUID, $userUID, $since, false);
        return;
    }

    // No answer: the question was asked (or recorded as undelivered) before
    // this transaction began, by g2ml_orgChoiceAskBeforeErasure(), and the
    // details wait for the answer or the deadline (D-040, D-047). With no
    // question on record (an erasure run without a deletion request), they
    // are left as they are.
    if ($requestUID === null)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: g2ml_eraseOrganisation — user ' . $userUID . ' was erased without a deletion request, so their organisation\'s details are left as they are.');
    }

    return;
}

/**
 * How many days an organisation question that cannot be e-mailed is retried
 * before the account is erased anyway (D-047): the global administrator's
 * setting gdpr.org_choice_send_retry_days, default 7, kept between 1 and 90.
 *
 * @return int
 */
function g2ml_orgChoiceSendRetryDays(): int
{
    $days = 7;

    // Start from the setting, when the settings code is loaded.
    if (function_exists('getSetting'))
    {
        $setting = getSetting('gdpr.org_choice_send_retry_days', 7);

        // Use the setting when it is a number.
        if (is_numeric($setting))
        {
            $days = (int) $setting;
        }
    }

    // At least 1 day.
    if ($days < 1)
    {
        $days = 1;
    }

    // At most 90 days.
    if ($days > 90)
    {
        $days = 90;
    }

    return $days;
}

/**
 * Ask the organisation question BEFORE the erasure starts (D-040, D-047).
 * The person is told their account is being erased, not that it has been:
 * the erasure may still be waiting when they answer (for example while
 * this e-mail is retried, or after a failure part-way).
 * Called from g2ml_anonymiseUserData() outside its transaction, only when the
 * person is now the only active member of an organisation, has no stored
 * answer, and either has not been asked yet (no token and no deadline on the
 * request) or had the link cancelled before the erasure (#351).
 *
 * In this order, each step committed on its own so a later failure never
 * undoes an earlier one:
 *   0. The organisation the question is about, and the time it is asked, are
 *      stored with the request (orgChoiceOrgHandle, orgChoiceAskedAt, #379;
 *      asked again about the same organisation, the first time is kept),
 *      so the answer, or the deadline, is only ever applied to that
 *      organisation, and only if nobody else has been in it since it was
 *      asked (D-119). Not possible before migration 059.
 *   1. A token is made and its SHA-256 and deadline are stored and
 *      committed. From here the link in the e-mail is valid whatever happens
 *      next, and "already asked" is recorded, so a re-run never sends again.
 *   2. The e-mail is sent, to the real address read just before; never to a
 *      stand-in address (an erased account has no search terms).
 *   3a. Sent: the e-mail record in the activity log is cleaned. Returns
 *       'asked', and the erasure goes ahead.
 *   3b. Not sent, or never sendable (the address fails the same check
 *       g2ml_sendEmail() makes, as some moved addresses may): the token and
 *       deadline are cleared again, and the first failure time is kept.
 *       Within gdpr.org_choice_send_retry_days of that first failure, returns
 *       'retry': the erasure waits (the request stays pending and the job
 *       tries the others first). After that, the question is recorded as unanswered
 *       with a deadline and no token, so its details are removed after the
 *       wait like any unanswered question; the administrator is told in the
 *       activity log ('org_choice_undelivered') and the error log, without
 *       the address; and it returns 'give_up', so the erasure goes ahead.
 *
 * @param  mysqli             $db
 * @param  int                $requestUID
 * @param  string             $email        The real address, lower case.
 * @param  array<int, string> $searchTerms
 * @param  string             $orgName
 * @param  string             $orgHandle    The organisation the question is about.
 * @return string             'asked', 'retry' or 'give_up'.
 */
function g2ml_orgChoiceAskBeforeErasure(mysqli $db, int $requestUID, string $email, array $searchTerms, string $orgName, string $orgHandle): string
{
    $days        = g2ml_orgChoiceWaitDays();
    $deliverable = (count($searchTerms) > 0 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false);

    // Step 0: the organisation and the time go with the question, before any link exists (#379, D-119).
    if (g2ml_orgChoiceOrgColumnExists($db))
    {
        // Committed on its own, like each step here.
        g2ml_erasureRun(
            $db,
            // Asked again about the same organisation (a retry, or after the breach response): the FIRST ask time
            // is kept, because measuring from it removes less (D-119). The time is set before the organisation,
            // so it compares against the organisation as it was.
            "UPDATE `tblDataDeletionRequests`
             SET `orgChoiceAskedAt` = IF(`orgChoiceAskedAt` IS NOT NULL AND `orgChoiceOrgHandle` = ?, `orgChoiceAskedAt`, NOW()),
                 `orgChoiceOrgHandle` = ?
             WHERE `requestUID` = ? AND `orgChoice` IS NULL",
            'ssi',
            [$orgHandle, $orgHandle, $requestUID]
        );
    }

    // When the address can be e-mailed, make a random token for the link in the e-mail.
    if ($deliverable)
    {
        $token = bin2hex(random_bytes(32));

        // Store only the token's hash and the deadline, unless a question is already waiting.
        g2ml_erasureRun(
            $db,
            "UPDATE `tblDataDeletionRequests`
             SET `orgChoiceTokenHash` = ?, `orgChoiceDeadline` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY)
             WHERE `requestUID` = ? AND `orgChoiceTokenHash` IS NULL
               AND (`orgChoiceDeadline` IS NULL OR `orgChoiceSendFailedAt` IS NULL)",
            'sii',
            [hash('sha256', $token), $days, $requestUID]
        );

        // What the e-mail will say: the token, the organisation name and the days.
        $question = ['token' => $token, 'orgName' => $orgName, 'days' => $days];

        // Send the question and stop here when it was sent.
        if (g2ml_orgChoiceSendQuestion($db, $email, $searchTerms, $question))
        {
            return 'asked';
        }

        // The e-mail was refused, so clear the token and the deadline again.
        g2ml_erasureRun(
            $db,
            "UPDATE `tblDataDeletionRequests` SET `orgChoiceTokenHash` = NULL, `orgChoiceDeadline` = NULL WHERE `requestUID` = ?",
            'i',
            [$requestUID]
        );
    }

    // Not delivered (the mail system refused it, or the address can never
    // pass the check). Retried for the set number of days from the first
    // failure; the job tries other requests first meanwhile.
    g2ml_erasureRun(
        $db,
        // Any deadline kept through a breach response is cleared too (#351), or a
        // refused re-send would look "given up" and skip the retry period (D-047).
        "UPDATE `tblDataDeletionRequests`
         SET `orgChoiceSendFailedAt` = IFNULL(`orgChoiceSendFailedAt`, UTC_TIMESTAMP()),
             `orgChoiceDeadline` = NULL
         WHERE `requestUID` = ?",
        'i',
        [$requestUID]
    );

    // Read whether the retry time since the first failure has run out.
    $failedFor = g2ml_erasureSelect(
        $db,
        "SELECT (`orgChoiceSendFailedAt` <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)) AS `givenUp`
         FROM `tblDataDeletionRequests` WHERE `requestUID` = ?",
        'ii',
        [g2ml_orgChoiceSendRetryDays(), $requestUID]
    );

    // While the retry time has not run out, log why and tell the caller to wait.
    if (count($failedFor) > 0 && (int) $failedFor[0]['givenUp'] !== 1)
    {
        if ($deliverable)
        {
            $reason = 'could not be e-mailed';
        }
        else
        {
            $reason = 'cannot be e-mailed, because the address on the account does not pass the e-mail check';
        }

        // Say in the server log why the erasure waits.
        g2ml_serverLog('[Go2My.Link] ERROR: the organisation question for deletion request ' . $requestUID . ' ' . $reason . '; that erasure waits and is tried again, for up to ' . g2ml_orgChoiceSendRetryDays() . ' days from the first failure (D-047).');
        return 'retry';
    }

    // The retry time has run out: record the question as unanswered, with a deadline and no token.
    g2ml_erasureRun(
        $db,
        "UPDATE `tblDataDeletionRequests`
         SET `orgChoiceTokenHash` = NULL, `orgChoiceDeadline` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY),
             `orgChoiceSendFailedAt` = IFNULL(`orgChoiceSendFailedAt`, UTC_TIMESTAMP())
         WHERE `requestUID` = ?",
        'ii',
        [$days, $requestUID]
    );

    // Write the missing delivery to the activity log when the logger is loaded.
    if (function_exists('logActivity'))
    {
        logActivity('org_choice_undelivered', 'error', null, [
            'logData' => ['requestUID' => $requestUID, 'removeAfterDays' => $days],
        ]);
    }

    // Say in the server log that the account is erased without an answer.
    g2ml_serverLog('[Go2My.Link] ERROR: the organisation question for deletion request ' . $requestUID . ' could not be delivered, so the account is erased anyway and the organisation\'s details will be removed after ' . $days . ' days unless an administrator acts (D-047).');

    return 'give_up';
}

/**
 * Ask the organisation question if this erasure needs it (D-040, D-047).
 * Called from g2ml_anonymiseUserData() before its transaction begins.
 *
 * Nothing is asked unless there is a deletion request and the person is now
 * the only active member of an organisation other than '[default]'. Then:
 *
 *   - A stored answer that applies to that organisation
 *     (g2ml_orgChoiceAppliesTo()): nothing to ask.
 *   - A stored answer, or a waiting question, that is OUT OF DATE
 *     (g2ml_orgChoiceIsOutOfDate(), #379): about another organisation (the
 *     person has moved), an old "remove" that does not record its
 *     organisation, or (once migration 059 has run) an old waiting question
 *     that does not record it. It is cleared under lock and the question is
 *     asked about the organisation they are the only member of now
 *     (g2ml_orgChoiceClearOutOfDate()). A "remove" the person GAVE about the
 *     organisation they left is not lost: it goes on the list in
 *     orgChoiceLeftOrgs and is carried out at erasure only if nobody else has
 *     been in that organisation since they were asked (D-113, D-115); a
 *     "remove" from the deadline is silence and is dropped (D-116). For an
 *     account already erased nothing is cleared, because it can no longer be
 *     asked; its answer is still never used for another organisation.
 *   - A link already waiting, or a question given up on after D-047's retries:
 *     nothing to ask.
 *   - A link cancelled by the breach response (no token, a deadline, no send
 *     failure time, g2ml_orgChoiceCancelLinks()): asked again, unless the
 *     account is already erased (its deadline then still applies).
 *   - Never asked: asked.
 *
 * @param  mysqli   $db
 * @param  int      $userUID
 * @param  int|null $requestUID  Filled in with the latest deletion request when null.
 * @return string                'none', 'asked', 'retry' or 'give_up' (see g2ml_orgChoiceAskBeforeErasure()).
 */
function g2ml_orgChoiceAskIfNeeded(mysqli $db, int $userUID, ?int &$requestUID): string
{
    if ($requestUID === null)
    {
        $latest = g2ml_erasureSelect(
            $db,
            "SELECT `requestUID` FROM `tblDataDeletionRequests`
             WHERE `userUID` = ? AND `requestType` = 'deletion'
             ORDER BY `requestUID` DESC LIMIT 1",
            'i',
            [$userUID]
        );

        // Do nothing when the person has no deletion request.
        if (count($latest) === 0)
        {
            return 'none';
        }

        // Use the latest request.
        $requestUID = (int) $latest[0]['requestUID'];
    }

    // Whether migration 059 has added the organisation column (#379).
    $orgColumnExists = g2ml_orgChoiceOrgColumnExists($db);
    // Read as NULL when the columns are not there (fixed texts only).
    $recordedColumn = 'NULL';
    // The same for when the answer was given.
    $answeredColumn = 'NULL';

    // The columns are there.
    if ($orgColumnExists)
    {
        // Read them.
        $recordedColumn = '`orgChoiceOrgHandle`';
        // And this one.
        $answeredColumn = '`orgChoiceAnsweredAt`';
    }

    // Read what is stored for the request.
    $request = g2ml_erasureSelect(
        $db,
        "SELECT `orgChoice`, `orgChoiceTokenHash`, `orgChoiceDeadline`, `orgChoiceSendFailedAt`, " . $recordedColumn . " AS `recordedOrgHandle`, " . $answeredColumn . " AS `answeredAt`
         FROM `tblDataDeletionRequests` WHERE `requestUID` = ?",
        'i',
        [$requestUID]
    );

    // No such request.
    if (count($request) === 0)
    {
        // Nothing to ask.
        return 'none';
    }

    // Find the organisation they are the only active member of.
    $organisation = g2ml_soleOrganisationFor($db, $userUID);

    // Nothing to ask when there is none.
    if ($organisation === null)
    {
        return 'none';
    }

    // Read their e-mail address.
    $person = g2ml_erasureSelect($db, "SELECT `email` FROM `tblUsers` WHERE `userUID` = ?", 'i', [$userUID]);

    // Nothing to ask when the person was not found.
    if (count($person) === 0)
    {
        return 'none';
    }

    $email = strtolower(trim((string) $person[0]['email']));
    // An account already erased has only a stand-in address and can no longer be asked.
    $erased = str_ends_with($email, G2ML_ERASED_EMAIL_DOMAIN);
    // The organisation the stored answer or the waiting question is about, if recorded.
    $recordedOrgHandle = $request[0]['recordedOrgHandle'];
    // An answer that applies to this organisation: nothing to ask.
    if ($request[0]['orgChoice'] !== null && g2ml_orgChoiceAppliesTo($request[0]['orgChoice'], $recordedOrgHandle, $organisation['orgHandle']) !== null)
    {
        // Nothing to ask.
        return 'none';
    }

    // Out of date: replaced by a question about this organisation.
    if (g2ml_orgChoiceIsOutOfDate($request[0], $organisation['orgHandle'], $orgColumnExists))
    {
        // An erased account cannot be asked; nothing it holds is used for this organisation.
        if ($erased)
        {
            // Nothing to ask.
            return 'none';
        }

        // Cleared under lock, deciding again from the locked row; something changed meanwhile: nothing more now.
        if (!g2ml_orgChoiceClearOutOfDate($db, $requestUID, $orgColumnExists, $organisation['orgHandle']))
        {
            // Nothing to ask on this try.
            return 'none';
        }

        // Recorded for whoever reads the error log, without the organisation's name.
        g2ml_serverLog('[Go2My.Link] NOTICE: deletion request ' . $requestUID . ' held an organisation answer or question that is not about the organisation the person is the only member of now; it was cleared and they are asked again (#379).');

        // Ask about this organisation.
        return g2ml_orgChoiceAskBeforeErasure($db, $requestUID, $email, g2ml_erasureSearchTerms($email), $organisation['orgName'], $organisation['orgHandle']);
    }

    // A link is waiting for an answer.
    if ($request[0]['orgChoiceTokenHash'] !== null)
    {
        // Nothing to ask.
        return 'none';
    }

    // A deadline with a send failure time is a question given up on (D-047): it is not sent again.
    if ($request[0]['orgChoiceDeadline'] !== null && $request[0]['orgChoiceSendFailedAt'] !== null)
    {
        // Nothing to ask.
        return 'none';
    }

    // A cancelled link of an account already erased cannot be sent again; its deadline still applies (#351).
    if ($request[0]['orgChoiceDeadline'] !== null && $erased)
    {
        // Leave the deadline to run.
        return 'none';
    }

    return g2ml_orgChoiceAskBeforeErasure($db, $requestUID, $email, g2ml_erasureSearchTerms($email), $organisation['orgName'], $organisation['orgHandle']);
}

/**
 * PURE — is what a request holds about the organisation question out of date
 * for the organisation the person is the only member of now (#379)?
 *
 *   - a stored answer that does not apply to it (g2ml_orgChoiceAppliesTo());
 *   - a waiting question (a link, or a deadline still running) about another
 *     organisation, or, once migration 059 has run, one that records none
 *     (before the migration such a question is left alone, so it is not sent
 *     again on every try).
 *
 * @param  array<string, mixed> $row               orgChoice, orgChoiceTokenHash, orgChoiceDeadline, recordedOrgHandle.
 * @param  string               $currentOrgHandle  The organisation they are the only member of now.
 * @param  bool                 $orgColumnExists   Whether migration 059 has added the columns.
 * @return bool
 */
function g2ml_orgChoiceIsOutOfDate(array $row, string $currentOrgHandle, bool $orgColumnExists): bool
{
    // The organisation recorded, if any.
    $recordedOrgHandle = null;

    // Present in the row.
    if (isset($row['recordedOrgHandle']))
    {
        // As text.
        $recordedOrgHandle = (string) $row['recordedOrgHandle'];
    }

    // A stored answer.
    if (isset($row['orgChoice'])) // isset is false for null, so this means a stored answer.
    {
        // Out of date unless it applies here.
        return (g2ml_orgChoiceAppliesTo((string) $row['orgChoice'], $recordedOrgHandle, $currentOrgHandle) === null);
    }

    // A waiting question.
    if (isset($row['orgChoiceTokenHash']) || isset($row['orgChoiceDeadline'])) // isset is false for null, so either one means a question is waiting.
    {
        // Only once migration 059 has run.
        return ($orgColumnExists && !g2ml_orgHandlesMatch($recordedOrgHandle, $currentOrgHandle));
    }

    // Nothing asked or answered.
    return false;
}

/**
 * Clear an organisation answer or question that is out of date (#379): the
 * answer, the link, the deadline, the first send failure time and, with
 * migration 059, the organisation and the times. Everything is decided again
 * from the request row as locked here (g2ml_orgChoiceIsOutOfDate()), so an
 * answer saved a moment earlier is never thrown away; then nothing is changed
 * and false is returned.
 *
 * A stored "remove" the person gave (it has an answer time; one from the
 * deadline has none, D-116) about an organisation they have left is first added
 * to the list in orgChoiceLeftOrgs, with the earlier of when they were asked
 * and when they answered (D-113, D-115), taken from the locked row. The list
 * holds any number; an earlier entry for the same organisation is replaced by
 * the newer one. Done in its own transaction, committed before the new
 * question is asked, like each step of asking.
 *
 * @param  mysqli $db
 * @param  int    $requestUID
 * @param  bool   $orgColumnExists   Whether migration 059 has added the columns.
 * @param  string $currentOrgHandle  The organisation the person is the only member of now.
 * @return bool                      True when it was cleared.
 */
function g2ml_orgChoiceClearOutOfDate(mysqli $db, int $requestUID, bool $orgColumnExists, string $currentOrgHandle): bool
{
    // The columns every database has.
    $set = "`orgChoice` = NULL, `orgChoiceTokenHash` = NULL, `orgChoiceDeadline` = NULL, `orgChoiceSendFailedAt` = NULL";
    // The columns read, NULL for those the database lacks (fixed texts only).
    $extra = "NULL AS `recordedOrgHandle`, NULL AS `askedAt`, NULL AS `answeredAt`, NULL AS `leftOrgs`";

    // The columns are there.
    if ($orgColumnExists)
    {
        // Read them.
        $extra = "`orgChoiceOrgHandle` AS `recordedOrgHandle`, `orgChoiceAskedAt` AS `askedAt`, `orgChoiceAnsweredAt` AS `answeredAt`, `orgChoiceLeftOrgs` AS `leftOrgs`";
    }

    // Read, decide and write together.
    $db->begin_transaction();

    // Every step or none.
    try
    {
        // The row as it is now, locked.
        $rows = g2ml_erasureSelect(
            $db,
            "SELECT `orgChoice`, `orgChoiceTokenHash`, `orgChoiceDeadline`, " . $extra . " FROM `tblDataDeletionRequests` WHERE `requestUID` = ? FOR UPDATE",
            'i',
            [$requestUID]
        );

        // Gone, or no longer out of date.
        if (count($rows) === 0 || !g2ml_orgChoiceIsOutOfDate($rows[0], $currentOrgHandle, $orgColumnExists))
        {
            // Nothing changes.
            $db->rollback();
            // Not cleared.
            return false;
        }

        // Before migration 059: the answer and the question only.
        if (!$orgColumnExists)
        {
            // Only that request (fixed SQL apart from the number).
            g2ml_erasureRun($db, "UPDATE `tblDataDeletionRequests` SET " . $set . " WHERE `requestUID` = ?", 'i', [$requestUID]);
            // Saved.
            $db->commit();
            // Cleared.
            return true;
        }

        // The list as it is.
        $list = g2ml_orgChoiceLeftList($rows[0]['leftOrgs']);

        // A recorded "remove" the person gave about the organisation they left is kept for the erasure (D-113);
        // a "remove" from the deadline has no answer time and is not (D-116).
        if ($rows[0]['orgChoice'] === 'remove' && $rows[0]['recordedOrgHandle'] !== null && $rows[0]['answeredAt'] !== null)
        {
            // With the earlier of when they were asked and when they answered (D-115).
            $list = g2ml_orgChoiceLeftListAdd($list, (string) $rows[0]['recordedOrgHandle'], g2ml_orgChoiceSinceTime($rows[0]['answeredAt'], $rows[0]['askedAt']));
        }

        // Everything cleared except the list, which is written back.
        g2ml_erasureRun(
            $db,
            "UPDATE `tblDataDeletionRequests` SET " . $set . ", `orgChoiceOrgHandle` = NULL, `orgChoiceAskedAt` = NULL, `orgChoiceAnsweredAt` = NULL, `orgChoiceLeftOrgs` = ? WHERE `requestUID` = ?",
            'si',
            [g2ml_orgChoiceLeftListText($list), $requestUID]
        );

        // Saved.
        $db->commit();

        // Cleared.
        return true;
    }
    catch (\Throwable $e)
    {
        // Nothing changed.
        $db->rollback();
        // The caller reports it.
        throw $e;
    }
}

/**
 * Cancel every outstanding e-mailed organisation-choice link, for the breach
 * response (#351): a link needs no sign-in, so one an intruder has read must
 * stop working. No erasure is held up.
 *
 *   - 'resend': the request is still pending and the account not yet erased. The
 *     link and any first send failure time are cleared and the deadline is kept.
 *     That marks the link as cancelled: the next try of that erasure e-mails a
 *     new link with a new waiting time (g2ml_orgChoiceAskIfNeeded()). Clearing
 *     the failure time means that, if it cannot be sent, the D-047 retry period
 *     starts again from that new try.
 *   - 'lapsing': every other request, normally an account already erased. Its
 *     address is not kept, so nothing can be sent again. Only the link is
 *     cleared; the deadline stays, and with no answer by then it is settled
 *     like any unanswered question (g2ml_orgChoiceApplyExpired()): the details
 *     are removed only if the account is still in that organisation and nobody
 *     else has been in it since the question was asked (D-116, D-119).
 *
 * The organisation each question is about (orgChoiceOrgHandle, #379) is left
 * as it is. A new link is only sent about the organisation the person is the
 * only member of at the next try, and a deadline is only ever applied to the
 * organisation recorded with it, and only while the account is still in it
 * (g2ml_orgChoiceSettle()).
 *
 * No deadline is ever removed here. An erasure may be running at the same
 * moment (its question sent, its changes not yet saved), so a request must
 * never be left with no deadline and no address to ask (D-040). If the old
 * deadline ends before the erasure is tried again, the question counts as
 * unanswered.
 *
 * The first statement must work before the second runs: otherwise a pending
 * request would lose its link and not be asked again.
 *
 * The breach response page shows both statements for running by hand; keep the
 * two in step.
 *
 * @return array{resend: int, lapsing: int}|false  How many of each, or false when the database refused.
 */
function g2ml_orgChoiceCancelLinks(): array|false
{
    // Pending requests whose account still has its real address.
    $resend = dbUpdate(
        "UPDATE `tblDataDeletionRequests` AS `r`
         INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `r`.`userUID`
         SET `r`.`orgChoiceTokenHash` = NULL, `r`.`orgChoiceSendFailedAt` = NULL
         WHERE `r`.`orgChoiceTokenHash` IS NOT NULL AND `r`.`requestType` = 'deletion'
           AND `r`.`status` = 'pending' AND `u`.`email` NOT LIKE ?",
        // One text value.
        's',
        // The ending of an erased account's stand-in address.
        ['%' . G2ML_ERASED_EMAIL_DOMAIN]
    );

    // The database refused.
    if ($resend === false)
    {
        // Write it to the server's error log.
        g2ml_serverLog('[Go2My.Link] CRITICAL: g2ml_orgChoiceCancelLinks could not cancel any link.');
        // Nothing changed.
        return false;
    }

    // Every link still left.
    $lapsing = dbUpdate(
        // The link only; the deadline stays.
        'UPDATE `tblDataDeletionRequests` SET `orgChoiceTokenHash` = NULL WHERE `orgChoiceTokenHash` IS NOT NULL'
    );

    // The database refused.
    if ($lapsing === false)
    {
        // Write it to the server's error log.
        g2ml_serverLog('[Go2My.Link] CRITICAL: g2ml_orgChoiceCancelLinks left links of erased accounts working.');
        // Report the failure.
        return false;
    }

    // How many of each.
    return ['resend' => (int) $resend, 'lapsing' => (int) $lapsing];
}

/**
 * Settle a waiting organisation question (D-040): store the answer, forget
 * the token, and carry it out as far as it can be now. Runs in its own
 * transaction, and says what it did, so the answer page never claims more.
 *
 * LOCK ORDER (#379): the person's account row is locked first, then the
 * request row, the same order as an erasure (which locks the account row as it
 * starts and changes the request rows later), so the two cannot wait on each
 * other in a circle. The account lock also waits for an erasure that is
 * running to finish, so an answer arriving during the erasure sees the account
 * erased and is carried out here, rather than being saved for an erasure that
 * has already happened. The account counts as erased when the request is
 * completed OR the account already has its stand-in address.
 *
 * ANSWERS FROM THE LINK PAGE ($fromLink, from g2ml_orgChoiceFind()) are only
 * taken if, under that lock, the request still holds the SAME link fingerprint
 * and the question is still about the SAME organisation the page showed.
 * Otherwise nothing changes and 'failed' is returned: the link was answered,
 * replaced or cancelled (for example by the breach response) in between. The
 * deadline job passes no $fromLink. The deadline's outcome ($byDeadline) is
 * only applied if, under the lock, the deadline really has passed. A database
 * fault, including a deadlock or
 * a lock wait that ran out, gives 'error', so the page can ask the person to
 * try again rather than call the link invalid.
 *
 * EVERY REMOVAL here is decided under the same locks as the removal
 * (g2ml_orgChoiceRemoveIfNobodyElse()), measured from when the question was
 * ASKED (orgChoiceAskedAt; for a question saved before migration 059, from
 * when the request was made, which is earlier, so it removes less). That is
 * the safer of asked and answered (#379), it is owner decision D-119 for the
 * organisation the person is still in, and D-115 for one they have left.
 *
 * A question saved before migration 059 records no organisation. Answered from
 * the page once the migration has run, the organisation the page showed is
 * saved with the answer, so it is carried out like any other. A stored answer
 * about an organisation also takes that organisation off the list of left
 * organisations to remove (orgChoiceLeftOrgs): the newer answer wins.
 *
 * Outcomes:
 *   - 'kept'              the answer was keep: nothing changes.
 *   - 'removed'           the account is erased and nobody else is, or has been
 *                         since the question was asked, in the organisation: its
 *                         details were removed now.
 *   - 'removed_later'     "remove" (answered, or by the deadline) about the
 *                         organisation they are still in, account not erased
 *                         yet: stored, and carried out at erasure under the same
 *                         rule. A "remove" from the deadline is stored with no
 *                         answer time (orgChoiceAnsweredAt NULL), which marks it
 *                         as silence: if the person then leaves the organisation,
 *                         it is never carried out (D-116).
 *   - 'later_unconfirmed' as above, but nothing records which organisation the
 *                         question was about (migration 059 not run, or an old
 *                         question reaching its deadline): stored, but it will
 *                         not be used to remove anything; they are asked again
 *                         at erasure if they are an only member then.
 *   - 'team'              somebody else is a member now: nothing changes (D-022).
 *   - 'blocked'           somebody else has been a member since the question
 *                         was asked, or that cannot be confirmed: nothing
 *                         changes (D-115, D-119).
 *   - 'left_later'        "remove" ANSWERED about an organisation the person has
 *                         since left, account not yet erased: stored, and
 *                         carried out at erasure under the same rule (D-113).
 *   - 'moved'             the person has left the organisation, and either the
 *                         answer was "keep" or nobody answered by the deadline
 *                         (D-116: silence never removes an organisation they
 *                         have left): the question is closed and nothing changes.
 *   - 'unconfirmed'       "remove" on an erased account, but nothing records
 *                         which organisation the question was about: stored but
 *                         NOT carried out. Logged in the activity log
 *                         ('org_choice_unconfirmed') and the error log; the
 *                         person is told to contact us if they want the details
 *                         removed (D-114).
 *   - 'failed'            nothing was waiting (already answered, the link
 *                         replaced or cancelled, or the request cancelled):
 *                         nothing changed.
 *   - 'error'             a database fault: nothing changed; try again.
 *
 * A cancelled request (status 'rejected') never acts on anything.
 *
 * @param  int                                              $requestUID
 * @param  string                                           $orgChoice   'remove' or 'keep'.
 * @param  array{tokenHash: string, orgHandle: string}|null $fromLink    From g2ml_orgChoiceFind() when answered from the page.
 * @param  bool                                             $byDeadline  True when this is the deadline's outcome, not an answer.
 * @return string  One of the outcomes above.
 */
function g2ml_orgChoiceSettle(int $requestUID, string $orgChoice, ?array $fromLink = null, bool $byDeadline = false): string
{
    $db = getDB();

    // Report an error when there is no database or the answer is not one of the allowed ones.
    if ($db === null || !g2ml_isValidOrgChoice($orgChoice))
    {
        return 'error';
    }

    try
    {
        // Whether migration 059 has added the columns.
        $columnsExist = g2ml_orgChoiceOrgColumnExists($db);
        // Read as NULL without them (fixed texts only).
        $recordedColumn = 'NULL';
        // The same for the list of left organisations.
        $leftColumn = 'NULL';
        // The same for when the question was asked.
        $askedColumn = 'NULL';
        // The organisation the page shows: the person's own without the columns.
        $shownExpression = '`u`.`orgHandle`';

        // The columns are there.
        if ($columnsExist)
        {
            // The organisation recorded with the question.
            $recordedColumn = '`r`.`orgChoiceOrgHandle`';
            // The list.
            $leftColumn = '`r`.`orgChoiceLeftOrgs`';
            // When it was asked.
            $askedColumn = '`r`.`orgChoiceAskedAt`';
            // As g2ml_orgChoiceFind() names it.
            $shownExpression = 'IFNULL(`r`.`orgChoiceOrgHandle`, `u`.`orgHandle`)';
        }

        // Whose request it is, read without a lock, to lock their account first.
        $owner = g2ml_erasureSelect($db, "SELECT `userUID` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?", 'i', [$requestUID]);

        // No such request.
        if (count($owner) === 0)
        {
            // Nothing waiting.
            return 'failed';
        }

        // The extra conditions for an answer from the page, and their values.
        $linkCondition = '';
        // The pattern, then the request number.
        $types = 'si';
        // Their values.
        $params = ['%' . G2ML_ERASED_EMAIL_DOMAIN, $requestUID];

        // Answered from the page: the same link, about the same organisation.
        if ($fromLink !== null)
        {
            // Both checked under the lock below.
            $linkCondition = ' AND `r`.`orgChoiceTokenHash` = ? AND ' . $shownExpression . ' = ?';
            // Two more texts.
            $types = 'siss';
            // The fingerprint and the organisation the page showed.
            $params = ['%' . G2ML_ERASED_EMAIL_DOMAIN, $requestUID, (string) $fromLink['tokenHash'], (string) $fromLink['orgHandle']];
        }

        // The deadline's outcome: checked again under the lock that the deadline really has passed.
        if ($byDeadline)
        {
            // Fixed text.
            $linkCondition = $linkCondition . ' AND `r`.`orgChoiceDeadline` <= UTC_TIMESTAMP()';
        }

        // Start one transaction for everything below, so it all happens or none of it does.
        $db->begin_transaction();

        // 1. The account row first (an erasure that holds it is waited for).
        g2ml_erasureSelect($db, "SELECT `userUID` FROM `tblUsers` WHERE `userUID` = ? FOR UPDATE", 'i', [(int) $owner[0]['userUID']]);

        // 2. Then the request, with the account read again under the lock.
        $rows = g2ml_erasureSelect(
            $db,
            "SELECT `r`.`requestUID`, `r`.`userUID`, `r`.`status`, `r`.`createdAt`, " . $recordedColumn . " AS `questionOrgHandle`,
                    (`u`.`orgHandle` = " . $recordedColumn . ") AS `stillMember`,
                    (`u`.`email` LIKE ?) AS `erased`, " . $leftColumn . " AS `leftOrgs`, " . $askedColumn . " AS `askedAt`, NOW() AS `now`
             FROM `tblDataDeletionRequests` AS `r`
             INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `r`.`userUID`
             WHERE `r`.`requestUID` = ? AND `r`.`requestType` = 'deletion' AND `r`.`status` <> 'rejected'
               AND `r`.`orgChoice` IS NULL AND `r`.`orgChoiceDeadline` IS NOT NULL" . $linkCondition . "
             FOR UPDATE",
            $types,
            $params
        );

        // Nothing was waiting for this answer: undo and report that nothing changed.
        if (count($rows) === 0)
        {
            $db->rollback();
            return 'failed';
        }

        // The organisation the question was about; null when not recorded.
        $questionOrgHandle = $rows[0]['questionOrgHandle'];
        // Whether the person is still in it (only meaningful when recorded).
        $stillMember = ((int) $rows[0]['stillMember'] === 1);
        // Erased: completed, or the account already has its stand-in address.
        $erased = ($rows[0]['status'] === 'completed' || (int) $rows[0]['erased'] === 1);
        // The person.
        $userUID = (int) $rows[0]['userUID'];
        // This moment, in database time, as the answer time.
        $now = (string) $rows[0]['now'];
        // When the question was asked; for an old one, when the request was made (earlier, so safer).
        $askedAt = $rows[0]['askedAt'];

        // Not recorded.
        if ($askedAt === null)
        {
            // The request's own time.
            $askedAt = (string) $rows[0]['createdAt'];
        }

        // Whether the organisation the page showed is saved with the answer.
        $recordShown = false;

        // An old question answered from the page after migration 059: the page's organisation goes with the answer.
        if ($questionOrgHandle === null && $fromLink !== null && !$byDeadline && $columnsExist)
        {
            // The one the person saw; it is their own organisation (checked above).
            $questionOrgHandle = (string) $fromLink['orgHandle'];
            // Saved below.
            $recordShown = true;
            // Checked by the query: it is the organisation they are in.
            $stillMember = true;
        }

        // The person has left the organisation the question was about.
        $left = ($questionOrgHandle !== null && !$stillMember);

        // Left, and "keep" or nobody answered (D-116): nothing to do.
        if ($left && ($orgChoice === 'keep' || $byDeadline))
        {
            // Closed: the link stops working and the deadline cannot run out on it.
            g2ml_erasureRun(
                $db,
                "UPDATE `tblDataDeletionRequests`
                 SET `orgChoiceTokenHash` = NULL, `orgChoiceDeadline` = NULL, `orgChoiceOrgHandle` = NULL, `orgChoiceAskedAt` = NULL
                 WHERE `requestUID` = ?",
                'i',
                [$requestUID]
            );
            // Saved.
            $db->commit();

            // Nothing stored or changed.
            return 'moved';
        }

        // The answer is stored, with its times; the columns of migration 059 only where they exist.
        if ($columnsExist)
        {
            // The list without this organisation: the newer answer replaces an earlier "remove" about it.
            $leftList = g2ml_orgChoiceLeftList($rows[0]['leftOrgs']);

            // Only when the organisation is known.
            if ($questionOrgHandle !== null)
            {
                // Taken off.
                $leftList = g2ml_orgChoiceLeftListRemove($leftList, (string) $questionOrgHandle);
            }

            // Silence is not an answer: settled by the deadline, no answer time is stored, so the "remove"
            // can never be taken for one the person gave (D-116: it is never put on the left list).
            $answeredAt = $now;

            // The deadline's outcome.
            if ($byDeadline)
            {
                // No answer was given.
                $answeredAt = null;
            }

            // Answer, organisation, times and list together; the asked time is kept for the erasure.
            g2ml_erasureRun(
                $db,
                "UPDATE `tblDataDeletionRequests`
                 SET `orgChoice` = ?, `orgChoiceTokenHash` = NULL, `orgChoiceDeadline` = NULL,
                     `orgChoiceOrgHandle` = ?, `orgChoiceAskedAt` = ?, `orgChoiceAnsweredAt` = ?, `orgChoiceLeftOrgs` = ?
                 WHERE `requestUID` = ?",
                'sssssi',
                [$orgChoice, $questionOrgHandle, $askedAt, $answeredAt, g2ml_orgChoiceLeftListText($leftList), $requestUID]
            );
        }
        // Before migration 059.
        else
        {
            // The answer alone.
            g2ml_erasureRun(
                $db,
                "UPDATE `tblDataDeletionRequests`
                 SET `orgChoice` = ?, `orgChoiceTokenHash` = NULL, `orgChoiceDeadline` = NULL
                 WHERE `requestUID` = ?",
                'si',
                [$orgChoice, $requestUID]
            );
        }

        if ($orgChoice === 'keep')
        {
            $outcome = 'kept';
        }
        // Nothing records the organisation: never removed on it.
        elseif ($questionOrgHandle === null && !$erased)
        {
            // Stored, not to be used; asked again at erasure if it applies.
            $outcome = 'later_unconfirmed';
        }
        elseif ($questionOrgHandle === null)
        {
            // Stored, not carried out; logged after the commit.
            $outcome = 'unconfirmed';
        }
        // "Remove" answered about an organisation they have left, account not erased yet: done at erasure (D-113).
        elseif ($left && !$erased)
        {
            // Stored with its organisation and times.
            $outcome = 'left_later';
        }
        // The organisation they are still in, account not erased yet: done at erasure.
        elseif (!$erased)
        {
            $outcome = 'removed_later';
        }
        // Erased: now, if nobody else is or has been in it since the question was asked (D-115, D-119).
        else
        {
            // 'removed', 'team' or 'blocked'.
            $outcome = g2ml_orgChoiceRemoveIfNobodyElse($db, (string) $questionOrgHandle, $requestUID, $userUID, $askedAt, $left);
        }

        // Save the changes.
        $db->commit();

        // Record an answer that could not be carried out (D-114: the logs are enough).
        if ($outcome === 'unconfirmed')
        {
            // In the activity log, kept as a security record, naming only the request.
            if (function_exists('logActivity'))
            {
                // No address and no organisation name.
                logActivity('org_choice_unconfirmed', 'error', null, [
                    'logData' => ['requestUID' => $requestUID],
                ]);
            }

            // And in the server's error log.
            g2ml_serverLog('[Go2My.Link] NOTICE: the organisation answer for deletion request ' . $requestUID . ' is "remove", but nothing records which organisation the question was about (an old question, or migration 059 not run), so nothing was removed. The person was told to contact us if they want the details removed (#379, D-114).');
        }

        // Report what happened. Any unexpected error undoes the transaction and is logged.
        return $outcome;
    }
    catch (\Throwable $e)
    {
        $db->rollback();
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_orgChoiceSettle failed for requestUID ' . $requestUID . ' (code ' . (string) $e->getCode() . '): ' . $e->getMessage());
        return 'error';
    }
}

/**
 * Find the waiting question a one-off link belongs to (D-040). Only the hash
 * of the token is stored, so the token from the link is hashed and looked up.
 * A link for a cancelled request, or one already answered, finds nothing.
 *
 * The name shown is that of the organisation the question was asked about
 * (#379), even if the person has left it since. A question saved before
 * migration 059 records no organisation, so the person's organisation is
 * named, as before. The fingerprint and the organisation shown are returned
 * too, so that g2ml_orgChoiceSettle() acts only if both are still the same.
 *
 * A database fault gives false (the page then asks the person to try again)
 * and a line in the server's error log, never an error page.
 *
 * @param  string $token  From the link.
 * @return array{requestUID: int, orgName: string, orgHandle: string, tokenHash: string, expired: bool}|null|false  null when the link is not (or no longer) valid; false on a database fault.
 */
function g2ml_orgChoiceFind(string $token): array|null|false
{
    if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1)
    {
        return null;
    }

    // The person's organisation, as before migration 059 (one of two fixed texts).
    $organisationOf = '`u`.`orgHandle`';
    // The connection, to ask whether the columns are there.
    $db = getDB();

    // The check can meet a database fault; the public page must not fail on it.
    try
    {
        // With the columns: the organisation the question was about, where recorded.
        if ($db !== null && g2ml_orgChoiceOrgColumnExists($db))
        {
            // The recorded one first.
            $organisationOf = 'IFNULL(`r`.`orgChoiceOrgHandle`, `u`.`orgHandle`)';
        }
    }
    catch (\Throwable $e)
    {
        // Said in the error log.
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_orgChoiceFind could not check the organisation columns: ' . $e->getMessage());
        // A fault, not an invalid link.
        return false;
    }

    // Its fingerprint, as stored.
    $tokenHash = hash('sha256', $token);

    // Look up the waiting question for this token's hash, with the organisation it is about.
    $row = dbSelectOne(
        "SELECT `r`.`requestUID`, `o`.`orgName`, `o`.`orgHandle`, (`r`.`orgChoiceDeadline` <= UTC_TIMESTAMP()) AS `expired`
         FROM `tblDataDeletionRequests` AS `r`
         INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `r`.`userUID`
         INNER JOIN `tblOrganisations` AS `o` ON `o`.`orgHandle` = " . $organisationOf . "
         WHERE `r`.`orgChoiceTokenHash` = ? AND `r`.`requestType` = 'deletion' AND `r`.`status` <> 'rejected'
           AND `r`.`orgChoice` IS NULL
         LIMIT 1",
        's',
        [$tokenHash]
    );

    // The query helper gives false on a database fault.
    if ($row === false)
    {
        // A fault, not an invalid link.
        return false;
    }

    // No row found means the link is not valid.
    if (!is_array($row))
    {
        return null;
    }

    return [
        'requestUID' => (int) $row['requestUID'],
        'orgName'    => (string) $row['orgName'],
        'orgHandle'  => (string) $row['orgHandle'], // The organisation shown.
        'tokenHash'  => $tokenHash, // The link's fingerprint.
        'expired'    => ((int) $row['expired'] === 1),
    ];
}

/**
 * Answer a waiting question from its one-off link (D-040). The link works
 * once: settling it forgets the token. An answer after the deadline is not
 * accepted; the deadline's own outcome is applied instead. Both are settled
 * only if the link and the organisation shown are still the ones found
 * (g2ml_orgChoiceSettle()).
 *
 * @param  string $token
 * @param  string $orgChoice  'remove' or 'keep'.
 * @return string  'invalid'; 'try_again' (a database fault, nothing changed);
 *                 after the deadline 'expired' (removed now), 'expired_later'
 *                 (to be removed at erasure, under the same rule),
 *                 'expired_blocked' (somebody else is or has been a member, or
 *                 that cannot be confirmed: nothing removed),
 *                 'expired_unconfirmed' (no organisation recorded: nothing
 *                 removed) or 'moved' (an organisation they have left: nothing
 *                 removed, D-116); otherwise what g2ml_orgChoiceSettle() did.
 */
function g2ml_orgChoiceAnswer(string $token, string $orgChoice): string
{
    if (!g2ml_isValidOrgChoice($orgChoice))
    {
        return 'invalid';
    }

    // Look up the question the link belongs to.
    $question = g2ml_orgChoiceFind($token);

    // A database fault.
    if ($question === false)
    {
        // Nothing changed; please try again.
        return 'try_again';
    }

    // No question found means the link is not valid.
    if ($question === null)
    {
        return 'invalid';
    }

    // What the page found: the link's fingerprint and the organisation it showed.
    $fromLink = ['tokenHash' => $question['tokenHash'], 'orgHandle' => $question['orgHandle']];

    if ($question['expired'])
    {
        // The deadline's own outcome, for the same link and organisation.
        $expiredOutcome = g2ml_orgChoiceSettle($question['requestUID'], G2ML_ORG_CHOICE_DEFAULT, $fromLink, true);
        // What the page is told, for each outcome of the deadline.
        $expiredWords = [
            'failed'            => 'invalid',
            'error'             => 'try_again',
            'removed'           => 'expired',
            'removed_later'     => 'expired_later',
            'team'              => 'expired_blocked',
            'blocked'           => 'expired_blocked',
            'unconfirmed'       => 'expired_unconfirmed',
            'later_unconfirmed' => 'expired_unconfirmed',
            'moved'             => 'moved',
        ];

        // Known.
        if (isset($expiredWords[$expiredOutcome]))
        {
            // Its words.
            return $expiredWords[$expiredOutcome];
        }

        // Anything else: nothing claimed.
        return 'invalid';
    }

    // Settle the question with the person's answer.
    $outcome = g2ml_orgChoiceSettle($question['requestUID'], $orgChoice, $fromLink, false);

    // A database fault.
    if ($outcome === 'error')
    {
        // Please try again.
        return 'try_again';
    }

    // Report what happened, unless nothing was waiting.
    if ($outcome !== 'failed')
    {
        return $outcome;
    }

    return 'invalid';
}

/**
 * Settle every waiting question whose deadline has passed as 'remove'
 * (D-040). Called by the retention job (cron.php) on every run, whatever the
 * retention switch says, and so also from the occasional page-load run.
 *
 * @param  int   $limit     At most this many per call.
 * @param  float $deadline  microtime(true) value to stop by.
 * @return array{settled: int, partial: bool}
 */
function g2ml_orgChoiceApplyExpired(int $limit, float $deadline): array
{
    $rows = dbSelect(
        "SELECT `requestUID` FROM `tblDataDeletionRequests`
         WHERE `requestType` = 'deletion' AND `status` <> 'rejected'
           AND `orgChoice` IS NULL AND `orgChoiceDeadline` IS NOT NULL AND `orgChoiceDeadline` <= UTC_TIMESTAMP()
         ORDER BY `orgChoiceDeadline` ASC LIMIT ?",
        'i',
        [$limit]
    );

    // Count the questions settled, and note whether the time ran out.
    $settled = 0;
    $partial = false;

    // When the waiting questions could not be read, log it and report none.
    if (!is_array($rows))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_orgChoiceApplyExpired could not read the waiting questions.');
        return ['settled' => 0, 'partial' => false];
    }

    // Settle each waiting question, until the time limit is reached.
    foreach ($rows as $row)
    {
        if (microtime(true) >= $deadline)
        {
            $partial = true;
            break;
        }

        // What the deadline did.
        $settledOutcome = g2ml_orgChoiceSettle((int) $row['requestUID'], G2ML_ORG_CHOICE_DEFAULT, null, true);

        // Settled (a fault or nothing waiting is not).
        if ($settledOutcome !== 'failed' && $settledOutcome !== 'error')
        {
            $settled = $settled + 1;
        }
    }

    return ['settled' => $settled, 'partial' => $partial];
}

/**
 * Finish removed organisations whose last working link has now stopped
 * (D-039, D-041; finding 5 of the #247 review), through
 * g2ml_blockOrganisationDomainsIfUnused(). An organisation counts when its
 * details were removed (removedAt is set; its name is never used for this),
 * it has no active member, none of its links still works, and it is still
 * switched on or still has an address that is not blocked. An organisation
 * whose links still work is left out of the query itself, so however many
 * there are they never fill the batch and hold back the ones that are ready.
 * Called by the retention job on every run.
 *
 * @param  int   $limit     At most this many organisations per call.
 * @param  float $deadline  microtime(true) value to stop by.
 * @return array{blocked: int, partial: bool}
 */
function g2ml_blockFreedDomains(int $limit, float $deadline): array
{
    $rows = dbSelect(
        "SELECT `o`.`orgHandle`
         FROM `tblOrganisations` AS `o`
         WHERE `o`.`removedAt` IS NOT NULL AND `o`.`orgHandle` <> '[default]'
           AND (`o`.`isActive` = 1 OR EXISTS (
                SELECT 1 FROM `tblOrgShortDomains` AS `d` WHERE `d`.`orgHandle` = `o`.`orgHandle` AND `d`.`blockedAt` IS NULL))
           AND NOT EXISTS (SELECT 1 FROM `tblUsers` AS `m` WHERE `m`.`orgHandle` = `o`.`orgHandle` AND `m`.`isActive` = 1)
           AND NOT EXISTS (SELECT 1 FROM `tblShortURLs` AS `l` WHERE `l`.`orgHandle` = `o`.`orgHandle` AND " . G2ML_ERASURE_WORKING_LINK_SQL . ")
         ORDER BY `o`.`removedAt` ASC
         LIMIT ?",
        'i',
        [$limit]
    );

    // Count the organisations finished, and note whether the time ran out.
    $blocked = 0;
    $partial = false;

    // When the organisations could not be read, log it and report none.
    if (!is_array($rows))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_blockFreedDomains could not read the organisations.');
        return ['blocked' => 0, 'partial' => false];
    }

    // Open the database connection.
    $db = getDB();

    // Report none when the database is not available.
    if ($db === null)
    {
        return ['blocked' => 0, 'partial' => false];
    }

    // Go through each organisation, until the time limit is reached.
    foreach ($rows as $row)
    {
        if (microtime(true) >= $deadline)
        {
            $partial = true;
            break;
        }

        // Block each organisation in its own transaction, so a failure undoes only that one and is logged.
        try
        {
            $db->begin_transaction();
            $blocked = $blocked + count(g2ml_blockOrganisationDomainsIfUnused($db, (string) $row['orgHandle']));
            $db->commit();
        }
        catch (\Throwable $e)
        {
            $db->rollback();
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_blockFreedDomains failed for one organisation: ' . $e->getMessage());
        }
    }

    return ['blocked' => $blocked, 'partial' => $partial];
}

/**
 * The address the one-off answer page is reached at: the main site of the
 * environment this runs in (g2ml_mainSiteBaseURL(), main_site_url.php), so a
 * test site's e-mail points at the test site.
 *
 * @param  string $token
 * @return string
 */
function g2ml_orgChoiceAnswerURL(string $token): string
{
    $environment = 'production';

    // Use the environment name when one is defined.
    if (defined('G2ML_ENVIRONMENT'))
    {
        $environment = (string) G2ML_ENVIRONMENT;
    }

    // Start with no host name.
    $localHost = null;

    // Take the host name from the server when it is given as text.
    if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']))
    {
        $localHost = $_SERVER['HTTP_HOST'];
    }

    // Use the main site's address for this environment, or the live address when that function is not loaded.
    if (function_exists('g2ml_mainSiteBaseURL'))
    {
        $base = g2ml_mainSiteBaseURL($environment, $localHost);
    }
    else
    {
        $base = 'https://go2my.link';
    }

    return $base . '/organisation-choice?token=' . $token;
}

/**
 * E-mail the person the one-off link to answer the organisation question
 * (D-040). Called only from g2ml_orgChoiceAskBeforeErasure(), before the
 * erasure begins, while their real address is still known. The address is
 * used only here and is not stored anywhere.
 *
 * g2ml_sendEmail() records what it sent in the activity log, recipient
 * included, so that record is cleaned straight away.
 *
 * Tests may set $GLOBALS['g2ml_orgChoiceMailer'] to a function
 * (string $email, string $subject, array $data): bool to stand in for
 * g2ml_sendEmail(); nothing else uses it.
 *
 * @param  mysqli             $db
 * @param  string             $email
 * @param  array<int, string> $searchTerms
 * @param  array{token: string, orgName: string, days: int} $question
 * @return bool               true when the e-mail was handed to the mail system
 */
function g2ml_orgChoiceSendQuestion(mysqli $db, string $email, array $searchTerms, array $question): bool
{
    if (function_exists('__'))
    {
        $subject = __('org_choice.email_subject');
    }
    else
    {
        $subject = 'What should happen to your organisation on Go2My.Link?';
    }

    // What the e-mail needs: the organisation name, the link to answer at and the days left.
    $data = [
        'orgName'   => $question['orgName'],
        'answerURL' => g2ml_orgChoiceAnswerURL($question['token']),
        'days'      => $question['days'],
    ];

    // Start as not sent.
    $sent = false;

    // Use a test's stand-in sender when one is set, otherwise the real sender.
    if (isset($GLOBALS['g2ml_orgChoiceMailer']) && is_callable($GLOBALS['g2ml_orgChoiceMailer']))
    {
        $sent = (bool) call_user_func($GLOBALS['g2ml_orgChoiceMailer'], $email, $subject, $data);
    }
    elseif ($email !== '' && function_exists('g2ml_sendEmail'))
    {
        $sent = g2ml_sendEmail($email, $subject, 'org_choice_request', $data);
    }

    if (!$sent)
    {
        // The caller writes the error log line (without the address).
        return false;
    }

    // With nothing to search for, there is nothing to clean up.
    if (count($searchTerms) === 0)
    {
        return true;
    }

    // Read the e-mails sent in the last ten minutes, newest first.
    $rows = g2ml_erasureSelect(
        $db,
        "SELECT `logUID`, CAST(`logData` AS CHAR) AS `logDataText` FROM `tblActivityLog`
         WHERE `logAction` = 'send_email' AND `createdAt` >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
         ORDER BY `logUID` DESC LIMIT 20"
    );

    // Go through them and remove the address from each.
    foreach ($rows as $row)
    {
        $scrubbed = g2ml_erasureScrubJSONText($row['logDataText'], $searchTerms);

        // Save a row only when it changed.
        if ($scrubbed !== $row['logDataText'])
        {
            g2ml_erasureRun(
                $db,
                "UPDATE `tblActivityLog` SET `logData` = ?, " . G2ML_ERASURE_ACTIVITY_IDENTITY_SET . " WHERE `logUID` = ?",
                'si',
                [$scrubbed, (int) $row['logUID']]
            );
        }
    }

    return true;
}

/**
 * Delete the person's data-export files from disk (#247), and clear the
 * stored path of each one that is gone. Called inside the erasure
 * transaction, just before it commits.
 *
 * A file is only ever deleted when its real location is inside the exports
 * folder, the same check g2ml_streamExportDownload() makes. Files named
 * export_<userUID>_*.json with no database row (left by older code) go too.
 *
 * A file that cannot be deleted does NOT stop the erasure: everything else
 * is still removed, the failure is written to the PHP error log, and that
 * row keeps its path, so running the erasure again tries again. (The
 * expired-export clean-up in cron.php, g2ml_retentionPurgeExpiredExports(),
 * also deletes export files once they expire, but only while
 * retention.enforcement_enabled is on.)
 *
 * If the transaction later rolls back, deleted files stay deleted. That is
 * harmless: an export is only a copy, made for a person who has asked to be
 * erased.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @return void
 */
function g2ml_eraseExportFiles(mysqli $db, int $userUID): void
{
    $exportRows = g2ml_erasureSelect(
        $db,
        "SELECT `requestUID`, `exportFilePath` FROM `tblDataDeletionRequests`
         WHERE `userUID` = ? AND `exportFilePath` IS NOT NULL",
        'i',
        [$userUID]
    );

    // Start with no exports folder, until it is found.
    $realExportsDirectory = false;

    // Find the real exports folder, when the uploads folder is known.
    if (defined('G2ML_UPLOADS'))
    {
        $realExportsDirectory = realpath(G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports');
    }

    // Go through each export file the person has.
    foreach ($exportRows as $exportRow)
    {
        $filePath = (string) $exportRow['exportFilePath'];
        $gone     = false;

        // Work out whether the file is gone: already missing, or deleted now when it lies inside the exports folder.
        if (!file_exists($filePath))
        {
            $gone = true;
        }
        elseif ($realExportsDirectory !== false)
        {
            $realFilePath   = realpath($filePath);
            $confinedPrefix = $realExportsDirectory . DIRECTORY_SEPARATOR;

            // Delete it only when it is a real path inside the exports folder.
            if ($realFilePath !== false && strncmp($realFilePath, $confinedPrefix, strlen($confinedPrefix)) === 0)
            {
                if (is_file($realFilePath) && unlink($realFilePath))
                {
                    $gone = true;
                }
            }
        }

        // Clear the stored path when the file is gone; otherwise log it, so a later run tries again.
        if ($gone)
        {
            g2ml_erasureRun(
                $db,
                "UPDATE `tblDataDeletionRequests` SET `exportFilePath` = NULL WHERE `requestUID` = ?",
                'i',
                [(int) $exportRow['requestUID']]
            );
        }
        else
        {
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_eraseExportFiles could not delete the export file for requestUID ' . (int) $exportRow['requestUID'] . '; it will be tried again.');
        }
    }

    // Without an exports folder there are no leftover files to look for.
    if ($realExportsDirectory === false)
    {
        return;
    }

    // Finished files, and part files a stopped request may have left (#366).
    $leftoverFiles = [];

    // Both endings.
    foreach (['*.json', '*.json' . G2ML_EXPORT_PART_ENDING] as $ending)
    {
        // This person's files with that ending.
        $matches = glob($realExportsDirectory . DIRECTORY_SEPARATOR . 'export_' . $userUID . '_' . $ending);

        // false means the folder could not be searched.
        if ($matches !== false)
        {
            // Add what was found.
            $leftoverFiles = array_merge($leftoverFiles, $matches);
        }
    }

    // Delete each leftover file, and log any that cannot be deleted.
    foreach ($leftoverFiles as $leftoverFile)
    {
        if (is_file($leftoverFile) && !unlink($leftoverFile))
        {
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_eraseExportFiles could not delete a leftover export file for userUID ' . $userUID . '.');
        }
    }
}

/**
 * A stand-in value for a unique column that nobody else holds. Somebody could
 * register the stand-in address an erased account will get; if they had, the
 * erasure would fail for ever on the duplicate. So when $preferred is taken by
 * another user, a random part is added.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @param  string $column     'email' or 'username' (fixed by the caller).
 * @param  string $preferred
 * @param  string $randomised  sprintf pattern with one %s for the random part.
 * @return string
 */
function g2ml_erasureFreeValue(mysqli $db, int $userUID, string $column, string $preferred, string $randomised): string
{
    $taken = g2ml_erasureSelect(
        $db,
        "SELECT 1 FROM `tblUsers` WHERE `" . $column . "` = ? AND `userUID` <> ? LIMIT 1",
        'si',
        [$preferred, $userUID]
    );

    // Use the preferred value when nobody else holds it.
    if (count($taken) === 0)
    {
        return $preferred;
    }

    return sprintf($randomised, bin2hex(random_bytes(6)));
}

/**
 * Erase one person's account (GDPR Article 17), after the grace period of a
 * deletion request.
 *
 * Everything below happens inside ONE database transaction, so a failure
 * part-way rolls every change back instead of leaving the account half
 * erased. Running it again on an account already erased is harmless: the
 * stand-in email address tells it there is nothing left to search for, every
 * other step finds nothing left to change, and no link period is restarted.
 * Values a person or visitor typed are not meant to be able to make it fail:
 * values that grow are shortened to fit, the email search uses plain string
 * matching (the page-address clean-up uses a pattern on the slug, with a
 * fall-back if it ever fails), JSON that cannot be read is handled, and
 * stand-in values that somebody already holds are made unique. A database
 * fault still stops it, and the request then stays pending.
 *
 * WHAT IS REMOVED
 *   - tblUsers (the row is kept as an empty shell, because the deletion
 *     request must keep pointing at it): email becomes
 *     'deleted_<userUID>@anonymised.go2my.link'; username becomes
 *     '[erased-<userUID>]'; first, last and display name become '[DELETED]';
 *     password hash emptied; avatar, email-check and password-reset tokens,
 *     every two-factor value, last sign-in time and IP address, admin notes
 *     and suspension reason all cleared; time zone and language set back to
 *     the defaults; signed-in, verified and locked-out state reset. The
 *     isSuspended flag and the dates the account was made and changed stay.
 *   - tblUserSessions, tblUserSocialLogins, tblUserPassKeys: their rows are
 *     DELETED.
 *   - tblAPIKeys and tblAPIRequestLog: see g2ml_eraseAPIKeys().
 *   - tblTestCopyAccess and tblTestCopyHandOvers: their names on the test
 *     sites and their hand-overs are DELETED; where they named someone else,
 *     that name stays without their account number (#357).
 *   - tblActivityLog: see g2ml_eraseActivityLog().
 *   - tblErrorLog: see g2ml_eraseErrorLog().
 *   - tblConsentRecords: IP address, browser string and session ID cleared.
 *   - tblOrgInvitations: invitations sent TO their email address are DELETED.
 *   - tblContactMessages: contact-form messages sent from their email address
 *     are DELETED (#352), when that address was confirmed as theirs. The copy
 *     already e-mailed to the team is not reached.
 *   - tblDataDeletionRequests: the free-text reason they gave is cleared, and
 *     their export files are deleted from disk (g2ml_eraseExportFiles()).
 *   - tblLinksPages: their pages are DELETED (#219, explained at the DELETE
 *     below).
 *   - tblShortURLs: their links follow their choice and are disconnected from
 *     them (#246, g2ml_applyLinkChoiceOnErasure()). Each link keeps its short
 *     code and the address it points to, even when switched off (D-030).
 *   - An organisation they are the only member of: see
 *     g2ml_eraseOrganisation() (D-031, D-039, D-040). If no stored answer is
 *     about that organisation, they are e-mailed a one-off link just BEFORE
 *     the erasure starts (g2ml_orgChoiceAskIfNeeded()); the account is then
 *     erased on time and the organisation's details wait for the answer or
 *     the deadline. While that e-mail cannot be sent, the erasure waits
 *     (D-047).
 *   - An organisation they have LEFT but asked to have removed: removed only
 *     if nobody else has been in it since they were asked (D-113, D-115).
 *
 * WHAT IS KEPT, AND WHY
 *   - The empty tblUsers row and every tblDataDeletionRequests row (type,
 *     status, dates, link and organisation choices): the record that the
 *     request was made and carried out, which GDPR Article 5(2) expects us to
 *     be able to show.
 *   - tblConsentRecords rows without anything that identifies the person:
 *     which kind of consent, given or refused, how it was asked, which version
 *     of the notice, under which country's rules, and when. GDPR Article 7(1)
 *     says we must be able to show that consent was properly asked for; this
 *     is the least that does that. The wording needs the owner's legal review.
 *   - Activity-log rows, without identifiers (owner decision 31 on #243), and
 *     clicks with the columns of the link owner's statistics (decision 7).
 *     What they did to somebody else's account or link stays recorded against
 *     the emptied account (G2ML_ERASURE_AUDIT_ACTIONS).
 *   - Invitations the person SENT stay: they hold the invited person's email
 *     address (not this person's), and an organisation with other members
 *     keeps working (D-022).
 *   - tblFormAttempts: it holds only a one-way scrambled form of an IP
 *     address or, for wrong passwords (#455), of an account number, its
 *     stored password hash and sometimes an IP address, and every row is
 *     deleted after about a day.
 *   - An organisation with other active members, and anything it holds.
 *
 * NOT REACHED: the web server's own PHP error log file, backups, copies held
 * by search engines or in visitors' browsers, and email already sent.
 *
 * @param  int         $userUID     The user to erase
 * @param  string      $linkChoice  What to do with their short links (G2ML_LINK_CHOICES);
 *                                  'off' when not given (D-017)
 * @param  string|null $orgChoice   What to do with an organisation they are the only
 *                                  member of (G2ML_ORG_CHOICES), used only when there
 *                                  is no deletion request row; otherwise the request's
 *                                  stored answer is used, and only for the organisation
 *                                  it is about (#379). With no answer that applies they
 *                                  are asked by e-mail (D-040)
 * @param  int|null    $requestUID  The deletion request being carried out, where the
 *                                  e-mailed question is recorded
 * @param  int|null    $completeByUserUID  When given, $requestUID must still be a
 *                                  waiting request of this person: it is locked,
 *                                  and marked done by this account together with
 *                                  the erasure, or nothing happens (#465)
 * @return bool                     true if the erasure completed
 */
function g2ml_anonymiseUserData(int $userUID, string $linkChoice = G2ML_LINK_CHOICE_DEFAULT, ?string $orgChoice = null, ?int $requestUID = null, ?int $completeByUserUID = null): bool
{

    // Open the database connection.
    $db = getDB();

    // Report failure when the database is not available.
    if ($db === null)
    {
        return false;
    }

    // The text that replaces their names.
    $placeholder = '[DELETED]';

    // The organisation question (D-040, D-047) is asked BEFORE the erasure
    // transaction, and each step of asking commits on its own: so once the
    // e-mail has gone out its link stays valid and it is never sent twice,
    // even if the erasure below fails and is tried again. While a question
    // that cannot be sent is still being retried, the erasure waits.
    // Checked even when an answer is stored, because an answer about another
    // organisation than the person's present one is not used and they are
    // asked about the present one instead (#379).
    try
    {
        $askResult = g2ml_orgChoiceAskIfNeeded($db, $userUID, $requestUID);
    }
    catch (\Throwable $e)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_anonymiseUserData could not ask the organisation question: ' . $e->getMessage());
        return false;
    }

    // While the organisation question is still being retried, the erasure waits.
    if ($askResult === 'retry')
    {
        return false;
    }

    // Everything from here to the commit happens in one transaction.
    try
    {
        $db->begin_transaction();

        // The real email address and username are read first (and the row
        // locked), because the log searches below need them.
        $people = g2ml_erasureSelect(
            $db,
            "SELECT `email`, `username`, `emailVerified` FROM `tblUsers` WHERE `userUID` = ? FOR UPDATE",
            'i',
            [$userUID]
        );

        // When the person is not found, undo, log it and report failure.
        if (count($people) === 0)
        {
            $db->rollback();
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_anonymiseUserData — no user ' . $userUID . '.');
            return false;
        }

        // A request being carried out is locked here, so a cancellation either
        // came first (and stops the erasure) or waits and finds it done (#465).
        // The account row is always locked before the request row.
        if ($completeByUserUID !== null)
        {
            // Only a request that is still waiting.
            $stillWaiting = g2ml_erasureSelect(
                $db,
                "SELECT `requestUID` FROM `tblDataDeletionRequests`
                 WHERE `requestUID` = ? AND `userUID` = ? AND `requestType` = 'deletion' AND `status` = 'pending'
                 FOR UPDATE",
                'ii',
                [$requestUID, $userUID]
            );

            // Cancelled, or already done: nothing is erased.
            if (count($stillWaiting) === 0)
            {
                $db->rollback(); // Nothing was changed.
                return false; // The caller reads why.
            }
        }

        // The forms of their address to search for, and the address as typed.
        $searchTerms = g2ml_erasureSearchTerms((string) $people[0]['email']);
        $realEmail   = strtolower(trim((string) $people[0]['email']));

        // The stand-in address and username, made unique if somebody already holds them.
        $anonEmail = g2ml_erasureFreeValue(
            $db,
            $userUID,
            'email',
            'deleted_' . $userUID . G2ML_ERASED_EMAIL_DOMAIN,
            'deleted_' . $userUID . '-%s' . G2ML_ERASED_EMAIL_DOMAIN
        );
        $erasedUsername = g2ml_erasureFreeValue(
            $db,
            $userUID,
            'username',
            '[erased-' . $userUID . ']',
            '[erased-' . $userUID . '-%s]'
        );

        // Read their pages and the pages they had before.
        $currentPages = g2ml_erasureSelect(
            $db,
            "SELECT `pageUID`, `slug` FROM `tblLinksPages` WHERE `userUID` = ?",
            'i',
            [$userUID]
        );
        $pages = g2ml_erasurePageHistory($db, $userUID, $currentPages);

        // Work out which links are theirs and which belong to a team.
        $links = g2ml_erasureLinkOwnership($db, $userUID);

        // The request being carried out (the latest one when the caller did
        // not say), for the organisation question and the kept-link marker.
        if ($requestUID === null)
        {
            $latestRequest = g2ml_erasureSelect(
                $db,
                "SELECT `requestUID` FROM `tblDataDeletionRequests`
                 WHERE `userUID` = ? AND `requestType` = 'deletion'
                 ORDER BY `requestUID` DESC LIMIT 1",
                'i',
                [$userUID]
            );

            // Use the latest request when it was found.
            if (count($latestRequest) > 0)
            {
                $requestUID = (int) $latestRequest[0]['requestUID'];
            }
        }

        // Logs first: they need the links and pages still connected.
        g2ml_eraseMovedHistory($db, $userUID);
        g2ml_eraseActivityLog($db, $userUID, $searchTerms, $pages, $links);
        g2ml_eraseErrorLog($db, $userUID, $searchTerms, (string) $people[0]['username']);

        // The account itself.
        g2ml_erasureRun(
            $db,
            "UPDATE `tblUsers` SET
                `email` = ?, `username` = ?, `firstName` = ?, `lastName` = ?, `displayName` = ?,
                `passwordHash` = '', `avatarPath` = NULL,
                `emailVerified` = 0, `emailVerifiedAt` = NULL,
                `emailVerifyToken` = NULL, `emailVerifyExpiry` = NULL,
                `passwordResetToken` = NULL, `passwordResetExpiry` = NULL,
                `passwordChangedAt` = NULL, `forcePasswordReset` = 0,
                `twoFactorEnabled` = 0, `twoFactorSecret` = NULL,
                `twoFactorRecoveryCodes` = NULL, `twoFactorVerifiedAt` = NULL,
                `timezone` = 'UTC', `locale` = 'en-GB',
                `isActive` = 0, `suspendedReason` = NULL,
                `lastLoginAt` = NULL, `lastLoginIP` = NULL,
                `failedLoginAttempts` = 0, `lockedUntil` = NULL,
                `userNotes` = NULL, `updatedAt` = NOW()
             WHERE `userUID` = ?",
            'sssssi',
            [$anonEmail, $erasedUsername, $placeholder, $placeholder, $placeholder, $userUID]
        );

        // The display choice (#354). Its own statement, because a database
        // without migration 054 has no such column.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'display.php';

        if (g2ml_displayColumnExists($db))
        {
            // Back to "no choice".
            g2ml_erasureRun($db, 'UPDATE `tblUsers` SET `displayPrefs` = NULL WHERE `userUID` = ?', 'i', [$userUID]);
        }

        // The acceptance of the Terms (#355), in its own statement for the same
        // reason: a database without migration 056 has no such columns.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'terms.php';

        // Only where the columns exist.
        if (g2ml_termsColumnsExist($db))
        {
            // Empty both.
            g2ml_erasureRun($db, 'UPDATE `tblUsers` SET `termsAcceptedAt` = NULL, `termsVersion` = NULL WHERE `userUID` = ?', 'i', [$userUID]);
        }

        // Sign-in records: nothing in them is worth keeping once the
        // account is gone.
        g2ml_erasureRun($db, "DELETE FROM `tblUserSessions` WHERE `userUID` = ?", 'i', [$userUID]);
        g2ml_erasureRun($db, "DELETE FROM `tblUserSocialLogins` WHERE `userUID` = ?", 'i', [$userUID]);
        g2ml_erasureRun($db, "DELETE FROM `tblUserPassKeys` WHERE `userUID` = ?", 'i', [$userUID]);

        // Delete or clear their API keys.
        g2ml_eraseAPIKeys($db, $userUID);

        // Their names on the test sites, and their hand-overs (#357).
        g2ml_testAccessErase($db, $userUID); // In the same transaction.

        // Consent records: keep what shows consent was asked for, nothing more.
        g2ml_erasureRun(
            $db,
            "UPDATE `tblConsentRecords`
             SET `ipAddress` = NULL, `userAgent` = NULL, `sessionID` = NULL
             WHERE `userUID` = ?",
            'i',
            [$userUID]
        );

        // Invitations sent to their email address. Found by SELECT, then
        // deleted by primary key, because the email column has no index.
        if (count($searchTerms) > 0)
        {
            $invitations = g2ml_erasureSelect(
                $db,
                "SELECT `invitationUID` FROM `tblOrgInvitations` WHERE LOWER(`email`) = ?",
                's',
                [$realEmail]
            );

            // Delete each invitation that was sent to their address.
            foreach ($invitations as $invitation)
            {
                g2ml_erasureRun(
                    $db,
                    "DELETE FROM `tblOrgInvitations` WHERE `invitationUID` = ?",
                    'i',
                    [(int) $invitation['invitationUID']]
                );
            }
        }

        // Contact-form messages sent from their address (#352), only when the
        // address was confirmed as theirs. Found by SELECT, tested for the
        // exact address, then deleted by primary key.
        if (count($searchTerms) > 0 && (int) $people[0]['emailVerified'] === 1) // A confirmed, real address.
        {
            // This try holds the one search of this table, nothing else.
            try
            {
                // The database narrows the search.
                $messages = g2ml_erasureSelect( // Candidates only.
                    $db, // The erasure's connection.
                    "SELECT `messageUID`, `senderEmail` FROM `tblContactMessages` WHERE `senderEmail` = ?",
                    's', // One text value.
                    [$realEmail] // The address.
                );
            }
            catch (\mysqli_sql_exception $e) // The database refused.
            {
                // Any fault but a missing table stops the erasure, as before.
                if (!g2ml_contactMessageTableMissing($e)) // Something else.
                {
                    throw $e; // The outer catch rolls back.
                }

                $messages = []; // No table, so nothing to delete.
                g2ml_serverLog('[Go2My.Link] WARNING: account erasure found no contact message table; apply migration 055 (#352).'); // Say so.
            }

            // One at a time.
            foreach ($messages as $message)
            {
                // A look-alike address is somebody else's: leave it.
                if (g2ml_contactMessageIsFrom((string) $message['senderEmail'], $realEmail))
                {
                    g2ml_erasureRun( // Delete it.
                        $db, // Same transaction.
                        "DELETE FROM `tblContactMessages` WHERE `messageUID` = ?",
                        'i', // One number.
                        [(int) $message['messageUID']] // Which row.
                    );
                }
            }
        }

        // The reason they gave for leaving is their own words.
        g2ml_erasureRun(
            $db,
            "UPDATE `tblDataDeletionRequests` SET `requestReason` = NULL WHERE `userUID` = ?",
            'i',
            [$userUID]
        );

        // Delete the person's LinksPages entirely (#219).
        //
        // A LinksPage row IS the person's personal data — a title that is
        // often their name, a bio, an avatar address, social links and the
        // links they chose to publish — so it is deleted rather than emptied
        // (merely unpublishing it would keep the data). Deleting cannot remove
        // copies held by search engines or in visitors' browsers.
        //
        // Deleting also frees the address (slug) at once, so somebody else
        // could claim lnks.page/<slug> and receive traffic still sent there.
        // Holding a freed address back is tracked as #244.
        //
        // The page's tblLinksPageItems rows go with it through FK_item_page
        // (ON DELETE CASCADE). A custom short domain that pointed at the page
        // has that pointer cleared through FK_short_domain_linkspage (ON
        // DELETE SET NULL); the domain then behaves as if no page had been
        // chosen: a visit to the bare domain is redirected to the site's
        // fallback address (redirect.fallback_url), and an unknown path gets
        // the usual not-found page, unless the organisation has set its own
        // fallback address (orgFallbackURL), in which case the visitor is
        // redirected there.
        g2ml_erasureRun($db, "DELETE FROM `tblLinksPages` WHERE `userUID` = ?", 'i', [$userUID]);

        // D-041: remember which links this person chose to keep working, so
        // that removing their organisation leaves exactly those on. Marked
        // before the links are disconnected from them.
        if ($requestUID !== null && $linkChoice !== G2ML_LINK_CHOICE_DEFAULT && g2ml_isValidLinkChoice($linkChoice))
        {
            g2ml_erasureRun(
                $db,
                "UPDATE `tblShortURLs` AS `s`
                 SET `s`.`keptByDeletionRequestUID` = ?
                 WHERE `s`.`createdByUserUID` = ?
                   AND (`s`.`isActive` = 1 OR `s`.`staffPreviousIsActive` = 1)
                   AND " . G2ML_ERASURE_THEIR_OWN_LINK_SQL,
                'iii',
                [$requestUID, $userUID, $userUID]
            );
        }

        // Short links (#246): apply the person's choice and disconnect the
        // links from them.
        g2ml_applyLinkChoiceOnErasure($db, $userUID, $linkChoice);

        // Their organisation, if they are its only member (D-031, D-040).
        // After the links, because whether any link still works decides the
        // domains.
        g2ml_eraseOrganisation($db, $userUID, $orgChoice, $requestUID);

        // Mark the request done, and record who processed it and when, in the
        // same transaction as the erasure (#465).
        if ($completeByUserUID !== null)
        {
            g2ml_erasureRun( // Both happen, or neither.
                $db, // The erasure's connection.
                "UPDATE `tblDataDeletionRequests` SET `status` = 'completed', `processedByUserUID` = ?, `processedAt` = NOW() WHERE `requestUID` = ?",
                'ii', // Two numbers.
                [$completeByUserUID, $requestUID] // Who, and which request.
            );
        }

        // Files last, so that a database error above stops the erasure
        // before anything is deleted from disk.
        g2ml_eraseExportFiles($db, $userUID);

        // Save the whole erasure.
        $db->commit();
    }
    catch (\Throwable $e)
    {
        $db->rollback();
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_anonymiseUserData failed: ' . $e->getMessage());
        return false;
    }

    return true;
}

// ============================================================================
// ⚙️ Process Data Deletion (Admin Action)
// ============================================================================

/**
 * Execute a pending data deletion request (after grace period).
 *
 * Only a deletion request still 'pending' is processed, and one cancelled at any
 * point before the erasure's own transaction has locked it is left alone (#465).
 * When the erasure succeeds the request becomes 'completed'. When it fails for a technical
 * reason (the database was unavailable, say) the request STAYS 'pending',
 * so the next run of the erasure job tries again; marking it 'rejected', as
 * older code did, left the person's data in place for good with nothing to
 * retry it (#247). The failure is written to the PHP error log.
 *
 * The only global administrator who can be relied on is not erased (#461,
 * D-173): the request stays 'pending' and nothing is changed until another one
 * has been appointed. The check, and the erasure of a global administrator,
 * happen under the lock that adding and removing global administrators use.
 *
 * @param  int         $requestUID         The deletion request to process
 * @param  int         $processedByUserUID Admin user processing the request
 * @param  string|null $outcome            Set to 'erased', 'held', 'cancelled' or 'failed'.
 * @param-out string $outcome
 * @return bool                            true if processed successfully
 */
function g2ml_processDataDeletion(int $requestUID, int $processedByUserUID, ?string &$outcome = null): bool
{
    $outcome = 'failed'; // Until shown otherwise.

    $db = getDB(); // The connection.

    // Report failure when the database is not available.
    if ($db === null)
    {
        return false;
    }

    // Read the request.
    $sql  = "SELECT `userUID`, `requestType`, `status`, `linkChoice`, `orgChoice`
             FROM `tblDataDeletionRequests` WHERE `requestUID` = ?";
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $requestUID);
    $stmt->execute();
    $request = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Do nothing unless it is a deletion request that is still pending.
    if ($request === null || $request['status'] !== 'pending' || $request['requestType'] !== 'deletion')
    {
        // The person cancelled it, which is not a failure.
        if ($request !== null && $request['status'] === 'rejected')
        {
            $outcome = 'cancelled'; // Said to the caller.
        }

        return false; // Nothing is erased.
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'global_admin_rules.php'; // The lock and the rule.

    $success = false; // Until the erasure has worked.
    $held    = false; // Until the rule says to wait.

    // Without the lock nothing is erased; the request is tried again next run.
    if (g2ml_globalAdminLock())
    {
        $locked = true; // Ours to give back.

        try // However it ends.
        {
            // Read again: it may have been cancelled, or its answer changed, while this waited for the lock.
            $stmt = $db->prepare($sql);
            $stmt->bind_param('i', $requestUID);
            $stmt->execute();
            $request = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($request === null || $request['status'] !== 'pending' || $request['requestType'] !== 'deletion') // No longer wanted.
            {
                if ($request !== null && $request['status'] === 'rejected') // Cancelled meanwhile.
                {
                    $outcome = 'cancelled'; // Not a failure.
                }

                return false; // The lock is given back below.
            }

            // The organisation answer as it is now.
            $orgChoice = null;

            if ($request['orgChoice'] !== null) // One is stored.
            {
                $orgChoice = (string) $request['orgChoice'];
            }

            $adminState = g2ml_globalAdminErasureState((int) $request['userUID']); // May this account go?

            if ($adminState !== null) // When it cannot be read, nothing is erased.
            {
                $held = $adminState['held']; // The only global administrator waits.

                // Only a global administrator's erasure needs the lock to stay: the others must not wait on it.
                if (!$adminState['admin'])
                {
                    g2ml_globalAdminUnlock(); // Given back early.
                    $locked = false; // Not twice.
                }

                if (!$held) // Carry out the erasure.
                {
                    // It also marks the request completed, in the same transaction (#465).
                    $success = g2ml_anonymiseUserData((int) $request['userUID'], (string) $request['linkChoice'], $orgChoice, $requestUID, $processedByUserUID);
                }
            }

            if ($success) // Erased and marked done.
            {
                $outcome = 'erased'; // Done.
            }
        }
        finally // Success or fault.
        {
            if ($locked) // Still ours.
            {
                g2ml_globalAdminUnlock(); // Given back.
            }
        }
    }

    if (!$success)
    {
        // Cancelled while this ran (#465): nothing failed, and nothing to retry.
        $now = dbSelectOne('SELECT `status` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', 'i', [$requestUID]); // As it is now.

        if (is_array($now) && $now['status'] === 'rejected') // The person cancelled it.
        {
            $outcome = 'cancelled'; // Said to the caller.
            return false; // Not erased.
        }

        // Recorded so the scheduled job tries the others first next time
        // (g2ml_cronFindDueDeletionRequests()).
        try
        {
            $stmt = $db->prepare("UPDATE `tblDataDeletionRequests` SET `lastAttemptAt` = UTC_TIMESTAMP() WHERE `requestUID` = ?");
            $stmt->bind_param('i', $requestUID);
            $stmt->execute();
            $stmt->close();
        }
        catch (\Throwable $e)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_processDataDeletion could not record the failed attempt: ' . $e->getMessage());
        }

        // A held request is not a failure, and is not written to the error log on every run.
        if ($held)
        {
            $outcome = 'held'; // Waiting for another global administrator.
            return false; // Not erased.
        }

        // Say in the server log that the request stays pending, and report failure.
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_processDataDeletion — erasure failed for requestUID ' . $requestUID . '; the request stays pending and will be tried again.');
        return false;
    }

    return true;
}

// ============================================================================
// 📜 Get Consent History
// ============================================================================

/**
 * Retrieve the full consent history for a user.
 *
 * @param  int   $userUID  The user to query
 * @return array           Array of consent records sorted by date desc
 */
function g2ml_getConsentHistory(int $userUID): array
{
    $db = getDB();

    // Report no records when the database is not available.
    if ($db === null)
    {
        return [];
    }

    // Read their consent records, newest first.
    $sql  = "SELECT consentUID, consentType, consentGiven, consentMethod,
                    jurisdiction, consentVersion, createdAt, expiresAt
             FROM tblConsentRecords WHERE userUID = ?
             ORDER BY createdAt DESC";
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $userUID);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $result;
}

// ============================================================================
// 📋 Get User Data Requests
// ============================================================================

/**
 * Retrieve all data subject requests for a user (exports, deletions, etc.).
 *
 * @param  int   $userUID  The user to query
 * @return array           Array of request records sorted by date desc
 */
function g2ml_getUserDataRequests(int $userUID): array
{
    $db = getDB();

    // Report no requests when the database is not available.
    if ($db === null)
    {
        return [];
    }

    // The organisations of an organisation answer (#379), read as NULL before migration 059 (fixed texts only).
    $organisationColumns = 'NULL AS `orgChoiceOrgHandle`, NULL AS `orgChoiceAnsweredAt`, NULL AS `orgChoiceLeftOrgs`';

    // A fault in the check leaves them out rather than failing the page.
    try
    {
        // The columns are there.
        if (g2ml_orgChoiceOrgColumnExists($db))
        {
            // Read them.
            $organisationColumns = '`orgChoiceOrgHandle`, `orgChoiceAnsweredAt`, `orgChoiceLeftOrgs`';
        }
    }
    catch (\Throwable $e)
    {
        // Said in the error log.
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_getUserDataRequests could not check the organisation columns: ' . $e->getMessage());
    }

    // Read their requests, newest first.
    $sql  = "SELECT `requestUID`, `requestType`, `status`, `requestReason`, `linkChoice`, `orgChoice`, " . $organisationColumns . ",
                    `exportFilePath`, `exportExpiresAt`, `createdAt`, `processedAt`
             FROM `tblDataDeletionRequests` WHERE `userUID` = ?
             ORDER BY `createdAt` DESC";
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $userUID);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $result;
}
