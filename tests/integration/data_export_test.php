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
 * 🧪 Integration test — g2ml_requestDataExport() regression guard (#138)
 * ============================================================================
 *
 * Regression coverage for issue #138 (P0 GDPR/CCPA compliance blocker):
 * g2ml_requestDataExport() in web/_functions/data_rights.php SELECTed columns
 * that do not exist — `expiresAt` on `tblShortURLs` (the schema uses
 * `startDate`/`endDate`) and `deviceType`/`browserName`/`osName` on
 * `tblUserSessions` (the schema uses `deviceInfo`). Because db_connect.php's
 * getDB() sets MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT, prepare() threw on
 * the very first affected SELECT, and the function's own broad try/catch
 * swallowed the exception, returning
 * ['success' => false, 'error' => 'Export failed. Please try again later.']
 * for every user, every time. GDPR Art. 20 / CCPA right-to-know was therefore
 * non-functional. Fixed in commit 602573e (SELECTs realigned to the real
 * schema columns); this file is the outstanding regression test tracked by
 * that commit's follow-up.
 *
 * This test drives the REAL g2ml_requestDataExport() from
 * web/_functions/data_rights.php against a freshly imported test database
 * (see tests/README.md). It:
 *
 *   1. seeds the [default] organisation + free tier (FK targets, mirrors
 *      sibling integration files), a throwaway user (tblUsers), one short
 *      URL owned by that user (tblShortURLs — exercises the previously
 *      broken startDate/endDate SELECT), and one active session for that
 *      user (tblUserSessions — exercises the previously broken deviceInfo
 *      SELECT);
 *   2. calls the real g2ml_requestDataExport($userUID);
 *   3. asserts success === true and a positive requestUID — proving every
 *      prepare()/execute() in the function completed without a MySQLi
 *      strict-mode error (the exact failure mode of the original bug);
 *   4. reads back the written export JSON file (its path is not returned by
 *      the function itself — it lives in
 *      tblDataDeletionRequests.exportFilePath — mirroring
 *      auth_register_test.php's read-back-via-direct-SELECT pattern) and
 *      asserts the payload actually contains the seeded user's profile, the
 *      seeded short URL with the schema-valid startDate/endDate keys (NOT
 *      the non-existent expiresAt), and the seeded session with the
 *      schema-valid deviceInfo key (NOT the non-existent deviceType /
 *      browserName / osName).
 *
 * Only db_connect.php (getDB()) and data_rights.php itself are loaded.
 * g2ml_requestDataExport()'s other collaborators — getSetting(),
 * logActivity(), g2ml_sendEmail() — are ALL called behind function_exists()
 * guards inside the function under test, so leaving them unloaded exercises
 * the function's own defined fallbacks (a fixed 48-hour expiry, no activity
 * log row, no email) rather than pulling in unrelated systems this test does
 * not need.
 *
 * A second case (#219) covers LinksPages: g2ml_requestDataExport() used to
 * say nothing at all about a user's LinksPage profile pages or the links on
 * them (a right-of-access gap), and g2ml_anonymiseUserData() left a
 * deleted user's page published under their real name, bio and avatar (a
 * right-to-erasure gap — the page is public content, not a private record).
 * That case seeds one page and one item via raw INSERTs against the real
 * schema (mirroring tests/integration/linkspage_manage_test.php's own
 * fixtures), proves both appear in the exported JSON with the columns the
 * fix actually SELECTs (including, since #366, the page's own customHTML and
 * customCSS beside the hasCustomHTML/hasCustomCSS flags), then proves
 * the page row — and its item, via the schema's own FK_item_page ON DELETE
 * CASCADE — is gone after g2ml_anonymiseUserData() runs.
 *
 * Review round 1 on #219 (2026-09-21) found that this case, as first
 * written, only ever seeded ONE user — so it could not tell the difference
 * between "the SELECTs are scoped to the right user" and "the SELECTs have
 * no WHERE clause at all and return everyone's pages". A broken JOIN/WHERE
 * in either direction would have slipped straight through: an export that
 * leaked a second user's pages (a privacy leak of its own) or an
 * anonymisation that deleted every user's pages (data loss on a scale far
 * past what erasure is supposed to do) would both still have passed. The
 * case now seeds a SECOND, unrelated user with the SAME fixtures and
 * asserts, in both directions, that the two accounts never cross: the
 * second user's page/item are absent from the first user's export, and the
 * second user's page/item are still there, completely untouched, after the
 * FIRST user's account is anonymised.
 *
 * Registration model mirrors auth_register_test.php / activity_log_test.php:
 * this file registers its case at INCLUDE time using the $db handle from
 * run_integration.php's script scope, rather than the
 * g2ml_register_integration_tests() hook (owned by shorturl_lookup_test.php).
 * Helper names are prefixed g2ml_dataexport_test_* to stay unique alongside
 * sibling integration files. With no reachable test DB the runner skips
 * before this file is ever included.
 *
 * A fresh random marker is used for every run (mirrors auth_register_test.php),
 * so a rerun never collides with a previous run's rows on a UNIQUE
 * constraint — whether or not that previous run reached its own cleanup —
 * and every seeded row plus the written export file is removed at the end
 * of the case (issue #148's idempotent-cleanup lesson).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#138)
 * ============================================================================
 */

declare(strict_types=1);

// ----------------------------------------------------------------------------
// $db is provided by run_integration.php's script scope (a connected mysqli).
// If it is somehow unavailable, register nothing rather than fataling.
// ----------------------------------------------------------------------------
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

// ----------------------------------------------------------------------------
// Point the application DB layer (getDB) at the same throwaway server. Each
// constant is guarded individually so this file composes with any sibling
// integration file that already defined them.
// ----------------------------------------------------------------------------
if (!defined('DB_HOST'))
{
    $g2mlDataExportTestHost = getenv('G2ML_TEST_DB_HOST');

    // Use the local machine when no database host is given.
    if ($g2mlDataExportTestHost === false || $g2mlDataExportTestHost === '')
    {
        $g2mlDataExportTestHost = '127.0.0.1';
    }

    // Tell the application the database host.
    define('DB_HOST', $g2mlDataExportTestHost);
}

// Take the database port from the environment when the application has none yet.
if (!defined('DB_PORT'))
{
    $g2mlDataExportTestPortRaw = getenv('G2ML_TEST_DB_PORT');

    // Use the standard MySQL port when none is given.
    if ($g2mlDataExportTestPortRaw === false || $g2mlDataExportTestPortRaw === '')
    {
        $g2mlDataExportTestPortRaw = '3306';
    }

    // Tell the application the database port.
    define('DB_PORT', (int) $g2mlDataExportTestPortRaw);
}

// Take the database user from the environment when the application has none yet.
if (!defined('DB_USER'))
{
    $g2mlDataExportTestUser = getenv('G2ML_TEST_DB_USER');

    // Use the administrator account when none is given.
    if ($g2mlDataExportTestUser === false || $g2mlDataExportTestUser === '')
    {
        $g2mlDataExportTestUser = 'root';
    }

    // Tell the application the database user.
    define('DB_USER', $g2mlDataExportTestUser);
}

// Take the database password from the environment when the application has none yet.
if (!defined('DB_PASS'))
{
    $g2mlDataExportTestPass = getenv('G2ML_TEST_DB_PASS');

    // An unset password means an empty password.
    if ($g2mlDataExportTestPass === false)
    {
        $g2mlDataExportTestPass = '';
    }

    // Tell the application the database password.
    define('DB_PASS', $g2mlDataExportTestPass);
}

// Take the database name from the environment when the application has none yet.
if (!defined('DB_NAME'))
{
    $g2mlDataExportTestName = getenv('G2ML_TEST_DB_NAME');

    // Use the project's usual development database name when none is given.
    if ($g2mlDataExportTestName === false || $g2mlDataExportTestName === '')
    {
        $g2mlDataExportTestName = 'mwtools_Go2MyLink';
    }

    // Tell the application the database name.
    define('DB_NAME', $g2mlDataExportTestName);
}

// Use the four-byte Unicode character set when the application has none yet.
if (!defined('DB_CHARSET'))
{
    define('DB_CHARSET', 'utf8mb4');
}

// ----------------------------------------------------------------------------
// g2ml_requestDataExport() writes its JSON export under
// G2ML_UPLOADS . '/exports/'. The real constant is defined by
// web/_includes/page_init.php from the running component's document root,
// which this CLI harness never loads, so point it at a throwaway directory
// under the system temp path instead. Guarded so this composes with any
// sibling integration file that defines it first.
// ----------------------------------------------------------------------------
if (!defined('G2ML_UPLOADS'))
{
    $g2mlDataExportTestUploadsDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_it_uploads';

    // Make the uploads folder when it does not exist yet.
    if (!is_dir($g2mlDataExportTestUploadsDir))
    {
        mkdir($g2mlDataExportTestUploadsDir, 0750, true);
    }

    // Define the uploads location as that folder.
    define('G2ML_UPLOADS', $g2mlDataExportTestUploadsDir);
}

// ----------------------------------------------------------------------------
// Load the real application function files the code under test depends on.
// ----------------------------------------------------------------------------
$g2mlDataExportFunctionsDir = dirname(__DIR__, 2) . '/web/_functions';

require_once $g2mlDataExportFunctionsDir . '/db_connect.php';
require_once $g2mlDataExportFunctionsDir . '/data_rights.php';

// ----------------------------------------------------------------------------
// Small DB helpers (prepared statements throughout).
// ----------------------------------------------------------------------------

/**
 * Execute a setup/teardown query, aborting loudly on failure (setup faults
 * are not characterised behaviour and must not masquerade as assertion
 * failures).
 *
 * @param  mysqli $db
 * @param  string $sql
 * @return void
 */
function g2ml_dataexport_test_exec(mysqli $db, string $sql): void
{
    $result = mysqli_query($db, $sql);

    // Stop with the database's message when the query failed.
    if ($result === false)
    {
        throw new RuntimeException('Setup query failed: ' . mysqli_error($db) . ' — SQL: ' . $sql);
    }
}

/**
 * Insert a throwaway user for the given org and return its userUID.
 *
 * @param  mysqli $db
 * @param  string $orgHandle
 * @param  string $marker
 * @return int
 */
function g2ml_dataexport_test_insert_user(mysqli $db, string $orgHandle, string $marker): int
{
    $statement = mysqli_prepare(
        $db,
        'INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `isActive`, `termsAcceptedAt`) '
        . 'VALUES (?, ?, ?, ?, ?, ?, 1, NOW())'
    );

    // Fixed made-up values for the user's columns.
    $username     = $marker;
    $email        = $marker . '@dataexport138.test';
    $passwordHash = 'x';
    $firstName    = 'Export';
    $lastName     = 'Tester';

    // Bind the values and run the statement.
    mysqli_stmt_bind_param($statement, 'ssssss', $orgHandle, $username, $email, $passwordHash, $firstName, $lastName);
    $ok = mysqli_stmt_execute($statement);

    // Close the statement and stop when the insert failed.
    if ($ok === false)
    {
        $error = mysqli_stmt_error($statement);
        mysqli_stmt_close($statement);
        throw new RuntimeException('Insert (user) failed: ' . $error);
    }

    // Read the new user's number and close the statement.
    $userUID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

    return $userUID;
}

/**
 * Insert a throwaway short URL owned by the given user. Sets startDate and
 * endDate — the exact tblShortURLs columns the original bug's SELECT
 * referenced by the non-existent name `expiresAt` — so the export payload
 * can be checked for the schema-valid keys.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @param  string $orgHandle
 * @param  string $marker
 * @return int
 */
function g2ml_dataexport_test_insert_shorturl(mysqli $db, int $userUID, string $orgHandle, string $marker): int
{
    $statement = mysqli_prepare(
        $db,
        'INSERT INTO `tblShortURLs` '
        . '(`orgHandle`, `shortCode`, `destinationURL`, `title`, `createdByUserUID`, `isActive`, `startDate`, `endDate`) '
        . 'VALUES (?, ?, ?, ?, ?, 1, ?, ?)'
    );

    // Fixed made-up values for the link's columns, with a window of dates around now.
    $shortCode      = $marker;
    $destinationURL = 'https://example.com/' . $marker;
    $title          = 'Data export test link';
    $startDate      = date('Y-m-d H:i:s', time() - 3600);
    $endDate        = date('Y-m-d H:i:s', time() + 3600);

    // Bind the link values to the insert.
    mysqli_stmt_bind_param(
        $statement,
        'ssssiss',
        $orgHandle,
        $shortCode,
        $destinationURL,
        $title,
        $userUID,
        $startDate,
        $endDate
    );

    // Run the insert.
    $ok = mysqli_stmt_execute($statement);

    // Close the statement and stop when the insert failed.
    if ($ok === false)
    {
        $error = mysqli_stmt_error($statement);
        mysqli_stmt_close($statement);
        throw new RuntimeException('Insert (short URL) failed: ' . $error);
    }

    // Read the new link's number and close the statement.
    $urlUID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

    return $urlUID;
}

/**
 * Insert a throwaway active session for the given user. Sets deviceInfo —
 * the exact tblUserSessions column the original bug's SELECT referenced by
 * the non-existent names `deviceType`/`browserName`/`osName` — so the
 * export payload can be checked for the schema-valid key.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @param  string $marker
 * @return int
 */
function g2ml_dataexport_test_insert_session(mysqli $db, int $userUID, string $marker): int
{
    $statement = mysqli_prepare(
        $db,
        'INSERT INTO `tblUserSessions` '
        . '(`userUID`, `sessionToken`, `ipAddress`, `userAgent`, `deviceInfo`, `expiresAt`, `isActive`) '
        . 'VALUES (?, ?, ?, ?, ?, ?, 1)'
    );

    // Fixed made-up values for the session's columns.
    $sessionToken = hash('sha256', $marker);
    $ipAddress    = '203.0.113.138';
    $userAgent    = 'IntegrationTest/1.0';
    $deviceInfo   = 'Chrome 120 on macOS';
    $expiresAt    = date('Y-m-d H:i:s', time() + 3600);

    // Bind the session values to the insert.
    mysqli_stmt_bind_param(
        $statement,
        'isssss',
        $userUID,
        $sessionToken,
        $ipAddress,
        $userAgent,
        $deviceInfo,
        $expiresAt
    );

    // Run the insert.
    $ok = mysqli_stmt_execute($statement);

    // Close the statement and stop when the insert failed.
    if ($ok === false)
    {
        $error = mysqli_stmt_error($statement);
        mysqli_stmt_close($statement);
        throw new RuntimeException('Insert (session) failed: ' . $error);
    }

    // Read the new session's number and close the statement.
    $sessionUID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

    return $sessionUID;
}

/**
 * Insert a throwaway LinksPage owned by the given user and return its
 * pageUID (#219 fixture). A raw INSERT against the real schema, not a call
 * through web/_functions/linkspage_manage.php — that file pulls in
 * entitlements.php/security.php/settings.php just to create a page, which
 * this test does not otherwise need, and mirrors the same "raw insert,
 * bypass the manage layer" approach linkspage_manage_test.php itself uses
 * for its own item fixtures.
 *
 * customHTML is deliberately left NULL (the default) so the export's
 * hasCustomHTML flag can be asserted false — a second, dedicated case would
 * be needed to prove the flag flips true, which is out of scope for #219's
 * acceptance criteria.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @param  string $marker
 * @return int
 */
function g2ml_dataexport_test_insert_linkspage(mysqli $db, int $userUID, string $marker): int
{
    $statement = mysqli_prepare(
        $db,
        'INSERT INTO `tblLinksPages` '
        . '(`userUID`, `slug`, `pageTitle`, `pageDescription`, `avatarPath`, `fontFamily`, `socialLinks`, `isPublished`) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
    );

    // Fixed made-up values for the LinksPage's columns.
    $slug            = $marker . '-page';
    $pageTitle       = 'Data Export Test Page';
    $pageDescription = 'Seeded for the #219 data export / erasure regression test.';
    $avatarPath      = '/uploads/avatars/' . $marker . '.png';
    $fontFamily      = 'Georgia';
    $socialLinks     = json_encode(['twitter' => 'https://twitter.com/' . $marker]);

    // Bind the LinksPage values to the insert.
    mysqli_stmt_bind_param(
        $statement,
        'issssss',
        $userUID,
        $slug,
        $pageTitle,
        $pageDescription,
        $avatarPath,
        $fontFamily,
        $socialLinks
    );

    // Run the insert.
    $ok = mysqli_stmt_execute($statement);

    // Close the statement and stop when the insert failed.
    if ($ok === false)
    {
        $error = mysqli_stmt_error($statement);
        mysqli_stmt_close($statement);
        throw new RuntimeException('Insert (LinksPage) failed: ' . $error);
    }

    // Read the new page's number and close the statement.
    $pageUID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

    return $pageUID;
}

/**
 * Insert a throwaway LinksPage item on the given page and return its
 * itemUID (#219 fixture). A raw INSERT, for the same reason as
 * g2ml_dataexport_test_insert_linkspage() above.
 *
 * @param  mysqli $db
 * @param  int    $pageUID
 * @param  string $marker
 * @return int
 */
function g2ml_dataexport_test_insert_linkspage_item(mysqli $db, int $pageUID, string $marker): int
{
    $statement = mysqli_prepare(
        $db,
        'INSERT INTO `tblLinksPageItems` (`pageUID`, `itemTitle`, `itemURL`, `itemDescription`, `sortOrder`) '
        . 'VALUES (?, ?, ?, ?, ?)'
    );

    // Fixed made-up values for the item's columns.
    $itemTitle       = 'Data Export Test Link';
    $itemURL         = 'https://example.com/' . $marker;
    $itemDescription = 'Seeded item for the #219 data export / erasure regression test.';
    $sortOrder       = 0;

    // Bind the values and run the statement.
    mysqli_stmt_bind_param($statement, 'isssi', $pageUID, $itemTitle, $itemURL, $itemDescription, $sortOrder);
    $ok = mysqli_stmt_execute($statement);

    // Close the statement and stop when the insert failed.
    if ($ok === false)
    {
        $error = mysqli_stmt_error($statement);
        mysqli_stmt_close($statement);
        throw new RuntimeException('Insert (LinksPage item) failed: ' . $error);
    }

    // Read the new item's number and close the statement.
    $itemUID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

    return $itemUID;
}

/**
 * Delete every row seeded/written for a userUID, in FK-safe order, plus the
 * export file it wrote (if any). Safe to call even when some rows or the
 * file were never created, so a partially-failed prior run never blocks a
 * fresh one — that, and a fresh random marker per run so a leftover row
 * from an earlier failed run can never collide with a UNIQUE constraint in
 * this one, is what makes it safe to call at the end of every run.
 *
 * The LinksPages delete runs BEFORE the tblUsers delete because
 * `FK_page_user` (web/_sql/schema/032_linkspage.sql) is ON DELETE SET NULL,
 * not CASCADE: deleting the user row first would clear the page's userUID
 * to NULL and leave an ownerless page behind instead of removing it.
 *
 * (Corrected in review round 5 of #219 — this comment used to say the
 * delete was "a no-op" for the case below because the page was "already
 * gone" by the time cleanup ran. That stopped being true the moment round 1
 * of #219 added a second user to the case: this call is what removes the
 * SECOND user's page, which is still there and untouched at this point —
 * see the comment right before the two cleanup calls at the end of that
 * case. The first user's own page genuinely is already gone by then,
 * because that is what the case's own DELETE assertion proves.)
 *
 * One more thing worth being honest about: this cleanup only runs at all
 * if the calling test case's closure reaches its own end without throwing.
 * test() in tests/bootstrap.php just registers the callback — there is no
 * try/finally around it — so a failed assert_*() call throws straight out
 * of the closure and every cleanup call after it, including these, is
 * skipped. A run that fails partway through can leave rows behind; the
 * fresh random marker per run is what stops that leftover row from
 * blocking the NEXT run, not this function.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @return void
 */
function g2ml_dataexport_test_cleanup(mysqli $db, int $userUID): void
{
    $deleteLinksPagesStatement = mysqli_prepare($db, 'DELETE FROM `tblLinksPages` WHERE `userUID` = ?');
    mysqli_stmt_bind_param($deleteLinksPagesStatement, 'i', $userUID);
    mysqli_stmt_execute($deleteLinksPagesStatement);
    mysqli_stmt_close($deleteLinksPagesStatement);

    // Find the export files this user made, so they can be deleted from disk.
    $selectStatement = mysqli_prepare(
        $db,
        'SELECT `exportFilePath` FROM `tblDataDeletionRequests` WHERE `userUID` = ? AND `requestType` = \'export\''
    );
    mysqli_stmt_bind_param($selectStatement, 'i', $userUID);
    mysqli_stmt_execute($selectStatement);
    $result = mysqli_stmt_get_result($selectStatement);

    // Go through each export request row.
    while (($row = mysqli_fetch_assoc($result)) !== null)
    {
        $exportFilePath = $row['exportFilePath'];

        // Delete the export file when it is still on disk.
        if (is_string($exportFilePath) && $exportFilePath !== '' && is_file($exportFilePath))
        {
            unlink($exportFilePath);
        }
    }

    // Close the lookup statement.
    mysqli_stmt_close($selectStatement);

    // Delete the user's data requests.
    $deleteRequestsStatement = mysqli_prepare($db, 'DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ?');
    mysqli_stmt_bind_param($deleteRequestsStatement, 'i', $userUID);
    mysqli_stmt_execute($deleteRequestsStatement);
    mysqli_stmt_close($deleteRequestsStatement);

    // Delete the user's sessions.
    $deleteSessionsStatement = mysqli_prepare($db, 'DELETE FROM `tblUserSessions` WHERE `userUID` = ?');
    mysqli_stmt_bind_param($deleteSessionsStatement, 'i', $userUID);
    mysqli_stmt_execute($deleteSessionsStatement);
    mysqli_stmt_close($deleteSessionsStatement);

    // Delete the user's consent records.
    $deleteConsentStatement = mysqli_prepare($db, 'DELETE FROM `tblConsentRecords` WHERE `userUID` = ?');
    mysqli_stmt_bind_param($deleteConsentStatement, 'i', $userUID);
    mysqli_stmt_execute($deleteConsentStatement);
    mysqli_stmt_close($deleteConsentStatement);

    // Delete the links the user created.
    $deleteShortUrlsStatement = mysqli_prepare($db, 'DELETE FROM `tblShortURLs` WHERE `createdByUserUID` = ?');
    mysqli_stmt_bind_param($deleteShortUrlsStatement, 'i', $userUID);
    mysqli_stmt_execute($deleteShortUrlsStatement);
    mysqli_stmt_close($deleteShortUrlsStatement);

    // Delete the user.
    $deleteUserStatement = mysqli_prepare($db, 'DELETE FROM `tblUsers` WHERE `userUID` = ?');
    mysqli_stmt_bind_param($deleteUserStatement, 'i', $userUID);
    mysqli_stmt_execute($deleteUserStatement);
    mysqli_stmt_close($deleteUserStatement);
}

// ----------------------------------------------------------------------------
// Register the test. Seeding happens inside the closure so it only runs when
// a test DB is present (the runner has already proven $db is connected).
// ----------------------------------------------------------------------------
test('g2ml_requestDataExport (#138): succeeds against the real schema and exports the seeded user, short URL, and session', function () use ($db): void
{
    // Ensure the [default] org + free tier exist (FK targets for tblUsers).
    // ON DUPLICATE KEY UPDATE makes this idempotent regardless of run order,
    // mirroring auth_register_test.php / entitlements_test.php.
    g2ml_dataexport_test_exec(
        $db,
        "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`) "
        . "VALUES ('free', 'Free') "
        . "ON DUPLICATE KEY UPDATE `tierName` = VALUES(`tierName`)"
    );

    // Add the default organisation.
    g2ml_dataexport_test_exec(
        $db,
        "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `orgFallbackURL`, `tierID`, `isActive`) "
        . "VALUES ('[default]', 'Default Test Org', 'https://go2my.link/fallback', 'free', 1) "
        . "ON DUPLICATE KEY UPDATE `orgFallbackURL` = VALUES(`orgFallbackURL`)"
    );

    // Use a unique marker so reruns never collide on a UNIQUE constraint
    // (username/email/shortCode), regardless of whether a previous run's
    // cleanup ever ran.
    $marker = 'dataexport138_' . substr(hash('sha256', (string) microtime(true)), 0, 12);

    // Seed a user, a link and a session.
    $userUID    = g2ml_dataexport_test_insert_user($db, '[default]', $marker);
    $urlUID     = g2ml_dataexport_test_insert_shorturl($db, $userUID, '[default]', $marker);
    $sessionUID = g2ml_dataexport_test_insert_session($db, $userUID, $marker);

    // Run the export.
    $result = g2ml_requestDataExport($userUID);

    assert_true(
        $result['success'],
        'Export must succeed against the real schema (this fails pre-fix: the '
        . 'expiresAt/deviceType/browserName/osName SELECTs throw under '
        . 'MYSQLI_REPORT_STRICT and are swallowed as "Export failed")'
    );
    // The request number is read once, as 0 when the export returned none.
    if (isset($result['requestUID'])) // The export reported a request number.
    {
        $reportedRequestUID = $result['requestUID']; // Use it.
    }
    else // No request number came back.
    {
        $reportedRequestUID = 0; // Zero fails the positive-number check below.
    }
    assert_true($reportedRequestUID > 0, 'A successful export returns a positive requestUID'); // A real request number is positive.

    // Read the request's number from the result.
    $requestUID = (int) $result['requestUID'];

    // The function does not return the export file path — it lives on the
    // authoritative tblDataDeletionRequests row — mirroring
    // auth_register_test.php's read-back-via-direct-SELECT pattern.
    $pathStatement = mysqli_prepare(
        $db,
        'SELECT `exportFilePath` FROM `tblDataDeletionRequests` WHERE `requestUID` = ? LIMIT 1'
    );
    mysqli_stmt_bind_param($pathStatement, 'i', $requestUID);
    mysqli_stmt_execute($pathStatement);
    $requestRow = mysqli_stmt_get_result($pathStatement)->fetch_assoc();
    mysqli_stmt_close($pathStatement);

    // Check the request row was written.
    assert_true($requestRow !== null, 'The export request row was written');

    // Read the path of the export file.
    $exportFilePath = $requestRow['exportFilePath'];

    // Check the path was stored and the file exists.
    assert_true(is_string($exportFilePath) && $exportFilePath !== '', 'The export request row stores an export file path');
    assert_true(is_file($exportFilePath), 'The export JSON file actually exists on disk');

    // Read and decode the file.
    $exportJson = file_get_contents($exportFilePath);
    $exportData = json_decode($exportJson, true);

    // Check the file's contents are well formed.
    assert_true(is_array($exportData), 'The export file contains valid, decodable JSON');
    assert_true(isset($exportData['data']['profile']), 'The export payload has a profile section');
    assert_same($userUID, (int) $exportData['data']['profile']['userUID'], 'The export payload profile is the seeded user');

    // ---- The previously-broken tblShortURLs SELECT. ----
    $shortUrls = $exportData['data']['short_urls'];

    // Check the seeded link appears.
    assert_true(is_array($shortUrls) && count($shortUrls) >= 1, 'The seeded short URL appears in the export');

    // Look for the seeded link by its short code.
    $matchedUrl = null;

    // Go through the exported links.
    foreach ($shortUrls as $urlRow)
    {
        if ($urlRow['shortCode'] === $marker)
        {
            $matchedUrl = $urlRow;
        }
    }

    // Check the link was found and uses the real column names.
    assert_true($matchedUrl !== null, 'The seeded short URL is present in the export by shortCode');
    assert_true(array_key_exists('startDate', $matchedUrl), 'The export uses the schema-valid startDate column');
    assert_true(array_key_exists('endDate', $matchedUrl), 'The export uses the schema-valid endDate column');
    assert_false(array_key_exists('expiresAt', $matchedUrl), 'The non-existent expiresAt column from the original bug is not present');

    // ---- The previously-broken tblUserSessions SELECT. ----
    $sessions = $exportData['data']['sessions'];

    // Check the seeded session appears.
    assert_true(is_array($sessions) && count($sessions) >= 1, 'The seeded session appears in the export');

    // Look for the seeded session by its number.
    $matchedSession = null;

    // Go through the exported sessions.
    foreach ($sessions as $sessionRow)
    {
        if ((int) $sessionRow['sessionUID'] === $sessionUID)
        {
            $matchedSession = $sessionRow;
        }
    }

    // Check the session was found and uses the real column names.
    assert_true($matchedSession !== null, 'The seeded session is present in the export by sessionUID');
    assert_true(array_key_exists('deviceInfo', $matchedSession), 'The export uses the schema-valid deviceInfo column');
    assert_same('Chrome 120 on macOS', $matchedSession['deviceInfo'], 'The seeded deviceInfo value round-trips through the export');
    assert_false(array_key_exists('deviceType', $matchedSession), 'The non-existent deviceType column from the original bug is not present');
    assert_false(array_key_exists('browserName', $matchedSession), 'The non-existent browserName column from the original bug is not present');
    assert_false(array_key_exists('osName', $matchedSession), 'The non-existent osName column from the original bug is not present');

    // ---- The untouched-but-present tblConsentRecords SELECT still completes cleanly. ----
    assert_true(is_array($exportData['data']['consent_records']), 'The consent_records section is present and array-shaped, even with none seeded');

    // Cleanup — idempotent, safe on rerun (see file docblock).
    g2ml_dataexport_test_cleanup($db, $userUID);
});

test('g2ml_requestDataExport / g2ml_anonymiseUserData (#219): a user\'s LinksPages are exported, then deleted on erasure', function () use ($db): void
{
    // Ensure the [default] org + free tier exist (FK targets for tblUsers).
    // Idempotent (ON DUPLICATE KEY UPDATE), so repeating this from the case
    // above is harmless regardless of run order.
    g2ml_dataexport_test_exec(
        $db,
        "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`) "
        . "VALUES ('free', 'Free') "
        . "ON DUPLICATE KEY UPDATE `tierName` = VALUES(`tierName`)"
    );

    // Add the default organisation.
    g2ml_dataexport_test_exec(
        $db,
        "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `orgFallbackURL`, `tierID`, `isActive`) "
        . "VALUES ('[default]', 'Default Test Org', 'https://go2my.link/fallback', 'free', 1) "
        . "ON DUPLICATE KEY UPDATE `orgFallbackURL` = VALUES(`orgFallbackURL`)"
    );

    // Seed the first user with a page and an item.
    $marker  = 'dataexport219_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $userUID = g2ml_dataexport_test_insert_user($db, '[default]', $marker);
    $pageUID = g2ml_dataexport_test_insert_linkspage($db, $userUID, $marker);
    $itemUID = g2ml_dataexport_test_insert_linkspage_item($db, $pageUID, $marker);

    // A SECOND, unrelated user with their own page and item (review round 1
    // on #219 — see the file docblock's note on this case). Everything
    // below that touches $userUID's export or erasure must leave this
    // second user's rows completely alone; if it does not, that is either a
    // privacy leak (their page shows up in someone else's export) or data
    // loss on a scale the fix was never meant to cause (their page gets
    // deleted by someone else's erasure).
    $otherMarker  = 'dataexport219other_' . substr(hash('sha256', (string) microtime(true) . 'other'), 0, 12);
    $otherUserUID = g2ml_dataexport_test_insert_user($db, '[default]', $otherMarker);
    $otherPageUID = g2ml_dataexport_test_insert_linkspage($db, $otherUserUID, $otherMarker);
    $otherItemUID = g2ml_dataexport_test_insert_linkspage_item($db, $otherPageUID, $otherMarker);

    // ------------------------------------------------------------------
    // Right of access (GDPR Art. 20): the export must include the page and
    // its item.
    // ------------------------------------------------------------------
    $result = g2ml_requestDataExport($userUID);

    // The failure text is read once, as an empty string when the export gave none.
    if (isset($result['error'])) // The export reported an error message.
    {
        $exportError = $result['error']; // Show it in the failure message.
    }
    else // No error message came back.
    {
        $exportError = ''; // Nothing to add to the failure message.
    }
    assert_true($result['success'], 'Export must succeed with a LinksPage present: ' . $exportError); // The export worked with a LinksPage present.

    // Read the request's number from the result.
    $requestUID = (int) $result['requestUID'];

    // Read the export file's path from the request row.
    $pathStatement = mysqli_prepare(
        $db,
        'SELECT `exportFilePath` FROM `tblDataDeletionRequests` WHERE `requestUID` = ? LIMIT 1'
    );
    mysqli_stmt_bind_param($pathStatement, 'i', $requestUID);
    mysqli_stmt_execute($pathStatement);
    $requestRow = mysqli_stmt_get_result($pathStatement)->fetch_assoc();
    mysqli_stmt_close($pathStatement);

    // Check the request row was written.
    assert_true($requestRow !== null, 'The export request row was written');

    // Read the file's path and check it exists.
    $exportFilePath = $requestRow['exportFilePath'];
    assert_true(is_string($exportFilePath) && is_file($exportFilePath), 'The export JSON file actually exists on disk');

    // Read and decode the file.
    $exportData = json_decode((string) file_get_contents($exportFilePath), true);
    assert_true(is_array($exportData), 'The export file contains valid, decodable JSON');

    // ---- LinksPages section (previously entirely missing — #219). ----
    assert_true(isset($exportData['data']['linkspages']), 'The export payload has a linkspages section');
    $linkspages = $exportData['data']['linkspages'];
    assert_true(is_array($linkspages) && count($linkspages) >= 1, 'The seeded LinksPage appears in the export');

    // Look for the seeded page by its number.
    $matchedPage = null;

    // Go through the exported pages.
    foreach ($linkspages as $pageRow)
    {
        if ((int) $pageRow['pageUID'] === $pageUID)
        {
            $matchedPage = $pageRow;
        }
    }

    // Check the page was found and its details are right.
    assert_true($matchedPage !== null, 'The seeded page is present in the export by pageUID');
    assert_same($marker . '-page', $matchedPage['slug'], 'The export must carry the page\'s real slug — an acceptance criterion of #219');
    assert_same('Data Export Test Page', $matchedPage['pageTitle'], 'The export must carry the page\'s real title');
    assert_same(1, (int) $matchedPage['isPublished'], 'The seeded isPublished value round-trips through the export');
    assert_true(array_key_exists('customHTML', $matchedPage), 'The page\'s own HTML is in the export (#366)');
    assert_same(null, $matchedPage['customHTML'], 'None was set on the seeded page');
    assert_true(array_key_exists('hasCustomHTML', $matchedPage), 'The hasCustomHTML flag is still there');
    assert_same(0, (int) $matchedPage['hasCustomHTML'], 'No custom HTML was set on the seeded page, so the flag must read false');
    assert_true(array_key_exists('customCSS', $matchedPage), 'The page\'s own CSS is in the export (#366)');
    assert_true(array_key_exists('hasCustomCSS', $matchedPage), 'The hasCustomCSS flag is still there');
    assert_same(0, (int) $matchedPage['hasCustomCSS'], 'No custom CSS was set on the seeded page, so the flag must read false');

    // ---- Isolation (review round 1 — #219): the SECOND user's page must
    // NEVER appear in the FIRST user's export. If it did, the SELECT that
    // built $linkspages would have to be missing its WHERE userUID = ?
    // clause — exactly the kind of fault a single-user test cannot catch.
    $leakedPage = null;

    // Go through the exported pages looking for the second user's page.
    foreach ($linkspages as $pageRow)
    {
        if ((int) $pageRow['pageUID'] === $otherPageUID)
        {
            $leakedPage = $pageRow;
        }
    }

    // Check the second user's page did not leak into the export.
    assert_true($leakedPage === null, 'The SECOND user\'s LinksPage must NOT appear in the FIRST user\'s export — a scoping/privacy check, not just a presence check');

    // ---- LinksPage items section (previously entirely missing — #219). ----
    assert_true(isset($exportData['data']['linkspage_items']), 'The export payload has a linkspage_items section');
    $items = $exportData['data']['linkspage_items'];
    assert_true(is_array($items) && count($items) >= 1, 'The seeded item appears in the export');

    // Look for the seeded item by its page number.
    $matchedItem = null;

    // Go through the exported items.
    foreach ($items as $itemRow)
    {
        if ((int) $itemRow['pageUID'] === $pageUID)
        {
            $matchedItem = $itemRow;
        }
    }

    // Check the item was found and its details are right.
    assert_true($matchedItem !== null, 'The seeded item is present in the export by pageUID');
    assert_same('Data Export Test Link', $matchedItem['itemTitle'], 'The export must carry the item\'s real title — an acceptance criterion of #219');
    assert_same('https://example.com/' . $marker, $matchedItem['itemURL'], 'The export must carry the item\'s real URL');

    // itemUID itself is not one of the SELECTed export columns (the export
    // is scoped by pageUID, not itemUID — see g2ml_requestDataExport()), so
    // this confirms the exported row really is the one this test inserted,
    // by looking it up directly rather than leaving $itemUID unused.
    $seededItemLookupStatement = mysqli_prepare($db, 'SELECT `itemTitle` FROM `tblLinksPageItems` WHERE `itemUID` = ?');
    mysqli_stmt_bind_param($seededItemLookupStatement, 'i', $itemUID);
    mysqli_stmt_execute($seededItemLookupStatement);
    $seededItemRow = mysqli_stmt_get_result($seededItemLookupStatement)->fetch_assoc();
    mysqli_stmt_close($seededItemLookupStatement);

    // Check the looked-up row is the same item as the exported one.
    assert_true($seededItemRow !== null, 'The item this test inserted (looked up by its own itemUID) really exists before erasure');
    assert_same($matchedItem['itemTitle'], $seededItemRow['itemTitle'], 'The exported item and the item at this itemUID are the same row');

    // ---- Isolation (review round 1 — #219): the SECOND user's item must
    // NEVER appear in the FIRST user's export.
    $leakedItem = null;

    // Go through the exported items looking for the second user's item.
    foreach ($items as $itemRow)
    {
        if ((int) $itemRow['pageUID'] === $otherPageUID)
        {
            $leakedItem = $itemRow;
        }
    }

    // Check the second user's item did not leak into the export.
    assert_true($leakedItem === null, 'The SECOND user\'s LinksPage item must NOT appear in the FIRST user\'s export');

    // ------------------------------------------------------------------
    // Right to erasure (GDPR Art. 17): anonymising the account must delete
    // the LinksPage (and, via FK_item_page ON DELETE CASCADE, its item)
    // rather than leaving a published page behind under the deleted
    // account's old details.
    // ------------------------------------------------------------------
    $anonymiseResult = g2ml_anonymiseUserData($userUID);
    assert_true($anonymiseResult, 'Anonymisation must succeed with a LinksPage present');

    // Look for the first user's page after the erasure.
    $pageLookupStatement = mysqli_prepare($db, 'SELECT `pageUID` FROM `tblLinksPages` WHERE `pageUID` = ?');
    mysqli_stmt_bind_param($pageLookupStatement, 'i', $pageUID);
    mysqli_stmt_execute($pageLookupStatement);
    $pageStillThere = mysqli_stmt_get_result($pageLookupStatement)->fetch_assoc();
    mysqli_stmt_close($pageLookupStatement);

    // Check the page is gone.
    assert_true($pageStillThere === null, 'The LinksPage row must be GONE after account deletion — the #219 right-to-erasure gap');

    // Look for the first user's item after the erasure.
    $itemLookupStatement = mysqli_prepare($db, 'SELECT `itemUID` FROM `tblLinksPageItems` WHERE `pageUID` = ?');
    mysqli_stmt_bind_param($itemLookupStatement, 'i', $pageUID);
    mysqli_stmt_execute($itemLookupStatement);
    $itemStillThere = mysqli_stmt_get_result($itemLookupStatement)->fetch_assoc();
    mysqli_stmt_close($itemLookupStatement);

    // Check the item is gone too.
    assert_true($itemStillThere === null, 'The item must be gone too, via FK_item_page ON DELETE CASCADE');

    // ---- Isolation (review round 1 — #219): anonymising the FIRST user
    // must NEVER touch the SECOND user's page or item. If the DELETE in
    // g2ml_anonymiseUserData() were missing its WHERE userUID = ? clause (or
    // had the wrong one), this is the check that would catch it — the
    // single-user version of this test could not, because there was no
    // other user's data to accidentally destroy.
    $otherPageLookupStatement = mysqli_prepare($db, 'SELECT `pageUID` FROM `tblLinksPages` WHERE `pageUID` = ?');
    mysqli_stmt_bind_param($otherPageLookupStatement, 'i', $otherPageUID);
    mysqli_stmt_execute($otherPageLookupStatement);
    $otherPageStillThere = mysqli_stmt_get_result($otherPageLookupStatement)->fetch_assoc();
    mysqli_stmt_close($otherPageLookupStatement);

    // Check the second user's page survived.
    assert_true($otherPageStillThere !== null, 'The SECOND user\'s LinksPage must SURVIVE the FIRST user\'s erasure — anonymising one account must never delete another user\'s page');

    // Look for the second user's item.
    $otherItemLookupStatement = mysqli_prepare($db, 'SELECT `itemUID` FROM `tblLinksPageItems` WHERE `itemUID` = ?');
    mysqli_stmt_bind_param($otherItemLookupStatement, 'i', $otherItemUID);
    mysqli_stmt_execute($otherItemLookupStatement);
    $otherItemStillThere = mysqli_stmt_get_result($otherItemLookupStatement)->fetch_assoc();
    mysqli_stmt_close($otherItemLookupStatement);

    // Check the second user's item survived.
    assert_true($otherItemStillThere !== null, 'The SECOND user\'s LinksPage item must SURVIVE the FIRST user\'s erasure too');

    // Cleanup — idempotent, safe on rerun (see file docblock). The first
    // user's page is already gone by this point; the second user's page is
    // still there and this removes it along with both users' other rows.
    g2ml_dataexport_test_cleanup($db, $userUID);
    g2ml_dataexport_test_cleanup($db, $otherUserUID);
});

// ============================================================================
// #311 — an export file that was not saved must never be called ready
// ============================================================================

/**
 * Count one person's rows in a table that has a userUID column.
 *
 * @param  mysqli $db
 * @param  string $sql      A fixed query with one userUID placeholder.
 * @param  int    $userUID
 * @return int
 */
function g2ml_dataexport_test_count(mysqli $db, string $sql, int $userUID): int
{
    $statement = mysqli_prepare($db, $sql);
    mysqli_stmt_bind_param($statement, 'i', $userUID);
    mysqli_stmt_execute($statement);
    $row = mysqli_stmt_get_result($statement)->fetch_row();
    mysqli_stmt_close($statement);

    return (int) $row[0];
}

/**
 * Assert a failed export left nothing behind that says it is ready.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @param  array  $result   What g2ml_requestDataExport() returned.
 * @return void
 */
function g2ml_dataexport_test_assert_not_ready(mysqli $db, int $userUID, array $result): void
{
    assert_false($result['success'], 'An export whose file was not saved must not report success');
    assert_true(
        str_contains((string) $result['error'], 'export.error_write')
        || str_contains((string) $result['error'], 'could not be saved'),
        'The person is told the file could not be saved, got: ' . $result['error']
    );
    assert_same(0, g2ml_dataexport_test_count($db, 'SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `userUID` = ?', $userUID), 'No export request row is stored, so nothing says "ready" and a retry is not blocked');
    assert_same(0, g2ml_dataexport_test_count($db, "SELECT COUNT(*) FROM `tblActivityLog` WHERE `userUID` = ? AND `logAction` = 'data_export_requested' AND `logStatus` = 'success'", $userUID), 'No success is recorded in the activity log');
}

test('g2ml_requestDataExport (#311): a failure part way through writing gives an error, leaves no file or row, and a retry works', function () use ($db): void
{
    // The tags table is read while the file is being written, so taking it away
    // fails the export after the file has been started. (A short write itself is
    // covered by tests/unit/data_export_write_test.php.)
    $marker  = 'dataexport311a_' . substr(hash('sha256', (string) microtime(true)), 0, 12); // A fresh marker.
    $userUID = g2ml_dataexport_test_insert_user($db, '[default]', $marker); // An account.
    g2ml_dataexport_test_insert_shorturl($db, $userUID, '[default]', $marker); // With a link, so tags are read.
    $pattern = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'export_' . $userUID . '_*'; // Any file of theirs.
    $db->query('RENAME TABLE `tblShortURLTags` TO `tblShortURLTags_g2ml366`'); // Take it away.

    try
    {
        $result = g2ml_requestDataExport($userUID); // Try.

        assert_false($result['success'], 'A failed export does not report success'); // An error.
        assert_same(0, g2ml_dataexport_test_count($db, 'SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `userUID` = ?', $userUID), 'No request row'); // So a retry is not blocked.
        assert_same([], glob($pattern), 'No file or part file is left'); // Nothing on disk.
    }
    finally
    {
        $db->query('RENAME TABLE `tblShortURLTags_g2ml366` TO `tblShortURLTags`'); // Put it back.
    }

    $retry = g2ml_requestDataExport($userUID); // Again.
    assert_true($retry['success'], 'Once the fault is gone, the same person can retry'); // It works.
    $second = g2ml_requestDataExport($userUID); // At once, most likely in the same second.
    assert_true($second['success'], 'A second request works too'); // It works.

    $files = glob($pattern); // What is on disk.
    assert_same(2, count($files), 'Two requests make two files'); // Never shared.
    assert_same(0600, fileperms($files[0]) & 0777, 'Readable by its owner only'); // Private.

    foreach ($files as $file) // Both.
    {
        unlink($file); // Remove it.
    }

    g2ml_dataexport_test_cleanup($db, $userUID); // Tidy up.
});

// An unusable exports folder gives an error and no request row.
test('g2ml_requestDataExport (#311): an unusable exports folder gives an error and no request row', function () use ($db): void
{
    $marker    = 'dataexport311b_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $userUID   = g2ml_dataexport_test_insert_user($db, '[default]', $marker);
    $exportDir = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports';
    $aside     = $exportDir . '_aside_' . $marker;
    $hadFolder = is_dir($exportDir);

    // Move any real exports folder out of the way.
    if ($hadFolder)
    {
        rename($exportDir, $aside);
    }

    // A plain file where the folder should be: it cannot be made or written into.
    file_put_contents($exportDir, 'in the way');

    // Run the export with a plain file where the folder should be.
    try
    {
        $result = g2ml_requestDataExport($userUID);

        // Check it was not reported ready.
        g2ml_dataexport_test_assert_not_ready($db, $userUID, $result);
    }
    finally
    {
        unlink($exportDir);

        // Put the real exports folder back.
        if ($hadFolder)
        {
            rename($aside, $exportDir);
        }

        // Tidy up the test data.
        g2ml_dataexport_test_cleanup($db, $userUID);
    }
});

// ============================================================================
// 📋 #366 (D-096): the items added to the download, and what stays out
// ============================================================================

/**
 * Insert one row from a column => value list and return its row number. Table
 * and column names come only from this file.
 *
 * @param  mysqli                $db
 * @param  string                $table
 * @param  array<string, mixed>  $values
 * @return int
 */
function g2ml_dataexport_test_row(mysqli $db, string $table, array $values): int
{
    $columns   = '`' . implode('`, `', array_keys($values)) . '`'; // The column list.
    $marks     = implode(', ', array_fill(0, count($values), '?')); // One "?" each.
    $statement = $db->prepare('INSERT INTO `' . $table . '` (' . $columns . ') VALUES (' . $marks . ')'); // Prepare it.

    if ($statement === false) // A setup fault.
    {
        throw new RuntimeException('Prepare failed for ' . $table . ': ' . $db->error); // Stop loudly.
    }

    $list = array_values($values); // The values in order.

    if (!$statement->bind_param(str_repeat('s', count($list)), ...$list) || !$statement->execute()) // Run it.
    {
        throw new RuntimeException('Insert failed for ' . $table . ': ' . $statement->error); // Stop loudly.
    }

    $rowNumber = (int) $statement->insert_id; // The new number.
    $statement->close(); // Release it.

    return $rowNumber; // Hand it back.
}

/**
 * Make an export and return [decoded file, its raw text]; the file is removed.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @return array{0: array<string, mixed>, 1: string}
 */
function g2ml_dataexport_test_make(mysqli $db, int $userUID): array
{
    $result = g2ml_requestDataExport($userUID); // The real function.
    assert_true($result['success'], 'The export is made: ' . json_encode($result)); // It worked.

    $row  = $db->query('SELECT `exportFilePath` FROM `tblDataDeletionRequests` WHERE `requestUID` = ' . (int) $result['requestUID'])->fetch_assoc(); // Where it is.
    $text = (string) file_get_contents($row['exportFilePath']); // Read it.
    unlink($row['exportFilePath']); // Remove the file.
    $data = json_decode($text, true); // Decode it.
    assert_true(is_array($data), 'The file is valid JSON'); // Whole and correct.

    return [$data, $text]; // Both forms.
}

test('g2ml_requestDataExport (#366): holds the added items, in large numbers too, and no secret, staff note or other person', function () use ($db): void // The case.
{
    $m      = 'x366' . substr(hash('sha256', (string) microtime(true)), 0, 10); // A fresh marker.
    $org    = $m . 'org'; // An organisation of one.
    $secret = 'NEVEREXPORT' . $m; // Every secret and every other person's detail holds this.
    $uids   = []; // Accounts made here.

    try // Clean up whatever happens.
    {
        g2ml_dataexport_test_row($db, 'tblOrganisations', ['orgHandle' => $org, 'orgName' => 'Sole Org ' . $m, 'orgDescription' => 'about ' . $m, 'orgNotes' => $secret . 'orgnotes', 'tierID' => 'free']); // A row in tblOrganisations.

        $other = g2ml_dataexport_test_row($db, 'tblUsers', ['orgHandle' => '[default]', 'username' => $secret . 'staff', 'email' => $secret . '@staff366.test', 'passwordHash' => 'x', 'firstName' => $secret . 'name', 'lastName' => 'Staff']); // A row in tblUsers.
        $uids[] = $other; // Remember.

        $me = g2ml_dataexport_test_row($db, 'tblUsers', [ // A row in tblUsers.
            'orgHandle' => $org, 'username' => $m . 'user', 'email' => $m . '@export366.test', 'emailVerified' => 1, // More values for this row.
            'firstName' => 'Me', 'lastName' => 'Person', 'locale' => 'cy-GB', 'avatarPath' => 'https://example.com/' . $m . '.png', // More values for this row.
            'lastLoginIP' => '203.0.113.66', 'lastLoginAt' => '2026-01-02 03:04:05', 'twoFactorEnabled' => 1, // More values for this row.
            'passwordHash' => $secret . 'hash', 'emailVerifyToken' => $secret . 'verify', 'passwordResetToken' => $secret . 'reset', // More values for this row.
            'twoFactorSecret' => $secret . '2fa', 'twoFactorRecoveryCodes' => $secret . 'codes', // More values for this row.
            'isSuspended' => 1, 'suspendedReason' => $secret . 'why', 'userNotes' => $secret . 'usernotes', // More values for this row.
        ]);
        $uids[] = $me; // Remember.

        // More links than one read holds, so batching is exercised.
        $linkCount = G2ML_EXPORT_ROWS_PER_READ + 5; // Set up for the check.
        $first     = 0; // The first link's number.

        for ($n = 0; $n < $linkCount; $n++) // Make them.
        {
            $urlUID = g2ml_dataexport_test_row($db, 'tblShortURLs', ['orgHandle' => $org, 'shortCode' => $m . 'c' . $n, 'destinationURL' => 'https://example.com/' . $n, 'createdByUserUID' => $me]); // A row in tblShortURLs.

            if ($n === 0) // Keep the first.
            {
                $first = $urlUID; // Set up for the check.
            }
        }

        $db->query("UPDATE `tblShortURLs` SET `urlNotes` = 'my private note', `utmSource` = 'src366', `utmMedium` = 'med366', `utmCampaign` = 'camp366', `utmTerm` = 'term366', `utmContent` = 'cont366', `categoryID` = 'cat366', `isActive` = 0, `staffPreviousIsActive` = 1, `staffDisabledAt` = '2026-02-03 04:05:06', `staffDisableReason` = '" . $secret . "block', `staffDisabledByUserUID` = " . $other . ' WHERE `urlUID` = ' . $first); // Change the rows.
        g2ml_dataexport_test_row($db, 'tblCategories', ['orgHandle' => $org, 'categoryID' => 'cat366', 'categoryName' => 'Category ' . $m]); // A row in tblCategories.
        $tag = g2ml_dataexport_test_row($db, 'tblTags', ['orgHandle' => $org, 'tagName' => 'Tag ' . $m, 'tagSlug' => 'tag-' . $m]); // A row in tblTags.
        g2ml_dataexport_test_row($db, 'tblShortURLTags', ['urlUID' => $first, 'tagUID' => $tag]); // A row in tblShortURLTags.
        g2ml_dataexport_test_row($db, 'tblShortURLs', ['orgHandle' => '[default]', 'shortCode' => $m . 'oth', 'destinationURL' => 'https://example.com/' . $secret, 'createdByUserUID' => $other, 'urlNotes' => $secret . 'note']); // A row in tblShortURLs.

        // More pages than one read holds; the first has its own code.
        $pageCount = G2ML_EXPORT_PAGES_PER_READ + 3; // Set up for the check.

        for ($n = 0; $n < $pageCount; $n++) // Make them.
        {
            $page = g2ml_dataexport_test_row($db, 'tblLinksPages', ['userUID' => $me, 'slug' => $m . 'p' . $n, 'pageTitle' => 'Page ' . $n, 'customHTML' => '<p>mine ' . $n . '</p>', 'customCSS' => 'p { color: red; }']); // A row in tblLinksPages.
            g2ml_dataexport_test_row($db, 'tblLinksPageItems', ['pageUID' => $page, 'itemTitle' => 'Item ' . $n, 'itemURL' => 'https://example.com/i' . $n]); // A row in tblLinksPageItems.
        }

        g2ml_dataexport_test_row($db, 'tblConsentRecords', ['userUID' => $me, 'sessionID' => $secret . 'sid', 'consentType' => 'analytics', 'consentGiven' => 1, 'ipAddress' => '203.0.113.67', 'userAgent' => 'ConsentAgent366']); // A row in tblConsentRecords.
        g2ml_dataexport_test_row($db, 'tblUserSessions', ['userUID' => $me, 'sessionToken' => $secret . 'session', 'userAgent' => 'SessionAgent366', 'expiresAt' => '2099-01-01 00:00:00']); // A row in tblUserSessions.
        g2ml_dataexport_test_row($db, 'tblAPIKeys', ['userUID' => $me, 'orgHandle' => $org, 'apiKey' => $secret . 'keyhash', 'apiKeyPrefix' => 'NEVER366', 'keyName' => 'My key ' . $m]); // A row in tblAPIKeys.
        g2ml_dataexport_test_row($db, 'tblDataDeletionRequests', ['userUID' => $me, 'requestType' => 'deletion', 'status' => 'rejected', 'requestReason' => 'my reason 366', 'adminNotes' => $secret . 'admin', 'orgChoiceTokenHash' => str_pad($secret, 64, 'z'), 'processedByUserUID' => $other]); // A row in tblDataDeletionRequests.
        g2ml_dataexport_test_row($db, 'tblUserAccountTypes', ['userUID' => $me, 'orgHandle' => $org, 'accountTypeID' => 'user', 'grantedByUserUID' => $other]); // A row in tblUserAccountTypes.
        g2ml_dataexport_test_row($db, 'tblOrgShortDomains', ['orgHandle' => $org, 'shortDomain' => $m . '.example', 'verificationToken' => $secret . 'dns']); // A row in tblOrgShortDomains.
        // One invitation to them, and one they sent to somebody else.
        g2ml_dataexport_test_row($db, 'tblOrgInvitations', ['orgHandle' => $org, 'email' => $m . '@export366.test', 'invitationToken' => $secret . 'invite', 'invitedByUserUID' => $other, 'status' => 'cancelled', 'expiresAt' => '2099-01-01 00:00:00']); // A row in tblOrgInvitations.
        g2ml_dataexport_test_row($db, 'tblOrgInvitations', ['orgHandle' => $org, 'email' => $secret . '@invitee366.test', 'invitationToken' => $secret . 'invite2', 'invitedByUserUID' => $me, 'expiresAt' => '2099-01-01 00:00:00']); // A row in tblOrgInvitations.

        [$export, $text] = g2ml_dataexport_test_make($db, $me); // Make it.
        $data            = $export['data']; // The sections.

        assert_same(false, stripos($text, 'NEVEREXPORT'), 'No secret, staff note or other person is in the file'); // The main safety check.
        assert_same(false, strpos($text, 'NEVER366'), 'Not even the start of an API key'); // The prefix.
        assert_same('1.1', $export['export_version']); // The new shape.

        $profile = $data['profile']; // The account.
        assert_same($m . 'user', $profile['username']); // Check it.
        assert_same('cy-GB', $profile['locale']); // Check it.
        assert_same('https://example.com/' . $m . '.png', $profile['avatarPath']); // Check it.
        assert_same('203.0.113.66', $profile['lastLoginIP']); // Check it.
        assert_same($org, $profile['orgHandle']); // Check it.
        assert_same(1, (int) $profile['isSuspended']); // Check it.
        assert_same(1, (int) $profile['twoFactorEnabled']); // Their own two-step setting.

        assert_same($linkCount, count($data['short_urls']), 'Every link, across more than one read'); // All of them.
        assert_same($linkCount, count(array_unique(array_column($data['short_urls'], 'shortCode'))), 'None twice'); // Once each.
        $link = $data['short_urls'][0]; // The first made.
        assert_same('my private note', $link['urlNotes']); // Check it.
        assert_same(['src366', 'med366', 'camp366', 'term366', 'cont366'], [$link['utmSource'], $link['utmMedium'], $link['utmCampaign'], $link['utmTerm'], $link['utmContent']]); // Check it.
        assert_same(['Tag ' . $m], $link['tags']); // Check it.
        assert_same('Category ' . $m, $link['categoryName']); // Check it.
        assert_same('2026-02-03 04:05:06', $link['blockedByStaffAt']); // Check it.
        assert_same([], $data['short_urls'][1]['tags'], 'A link with no tags has an empty list'); // Check it.

        assert_same($pageCount, count($data['linkspages']), 'Every page'); // Across reads.
        assert_same('<p>mine 0</p>', $data['linkspages'][0]['customHTML']); // Check it.
        assert_same('p { color: red; }', $data['linkspages'][0]['customCSS']); // Check it.
        assert_same($pageCount, count($data['linkspage_items']), 'Every page link'); // All.

        assert_same('203.0.113.67', $data['consent_records'][0]['ipAddress']); // Check it.
        assert_same('ConsentAgent366', $data['consent_records'][0]['userAgent']); // Check it.
        assert_same('SessionAgent366', $data['sessions'][0]['userAgent']); // Check it.
        assert_same('My key ' . $m, $data['api_keys'][0]['keyName']); // Check it.
        assert_same('my reason 366', $data['rights_requests'][0]['requestReason']); // Check it.
        assert_same('user', $data['account_types'][0]['accountTypeID']); // Check it.
        assert_true($data['organisation']['onlyMember'], 'They are the only member'); // So details are theirs.
        assert_same('about ' . $m, $data['organisation']['details']['orgDescription']); // Check it.
        assert_same($m . '.example', $data['organisation']['shortDomains'][0]['shortDomain']); // Check it.
        assert_same(1, count($data['invitations_received']), 'Only the one sent to them'); // Not the one they sent.
        assert_same('cancelled', $data['invitations_received'][0]['status']); // Check it.

        // A second active member makes it a team's, and an unconfirmed address proves nothing.
        $db->query("UPDATE `tblUsers` SET `orgHandle` = '" . $org . "', `isActive` = 1 WHERE `userUID` = " . $other); // Change the rows.
        $db->query('UPDATE `tblUsers` SET `emailVerified` = 0 WHERE `userUID` = ' . $me); // Change the rows.

        [$export, $text] = g2ml_dataexport_test_make($db, $me); // Again.

        assert_same(['orgHandle', 'orgName', 'onlyMember'], array_keys($export['data']['organisation']), 'A team organisation gives its handle and name only'); // Check it.
        assert_false($export['data']['organisation']['onlyMember']); // Check it.
        assert_same([], $export['data']['invitations_received'], 'No invitations for an unconfirmed address'); // Check it.
        assert_same(false, stripos($text, 'NEVEREXPORT'), 'Still nothing secret'); // Safety again.
    }
    finally // Always tidy up.
    {
        $db->query("DELETE FROM `tblShortURLTags` WHERE `urlUID` IN (SELECT `urlUID` FROM `tblShortURLs` WHERE `shortCode` LIKE '" . $m . "%')"); // Tag links.
        $db->query("DELETE FROM `tblTags` WHERE `orgHandle` = '" . $org . "'"); // The tag.
        $db->query("DELETE FROM `tblCategories` WHERE `orgHandle` = '" . $org . "'"); // The category.
        $db->query("DELETE FROM `tblOrgShortDomains` WHERE `orgHandle` = '" . $org . "'"); // The web address.
        $db->query("DELETE FROM `tblOrgInvitations` WHERE `orgHandle` = '" . $org . "'"); // Invitations.
        $db->query("DELETE FROM `tblShortURLs` WHERE `shortCode` LIKE '" . $m . "%'"); // Links (their tags go too).

        foreach ($uids as $uid) // Each account.
        {
            $db->query('DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ' . $uid); // Requests.
            $db->query('DELETE FROM `tblLinksPages` WHERE `userUID` = ' . $uid); // Pages.
            $db->query('DELETE FROM `tblUsers` WHERE `userUID` = ' . $uid); // The account.
        }

        $db->query("DELETE FROM `tblOrganisations` WHERE `orgHandle` = '" . $org . "'"); // The organisation.
    }
});
