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
 * Go2My.Link — Acceptance of the Terms (#355, decisions D-084 and D-085)
 * ============================================================================
 *
 * The one place that says which version of the Terms is current, and whether
 * the database can keep a person's acceptance of it.
 *
 * Since #365 (decision D-095) it also holds the check that runs on every
 * request: an account with no acceptance recorded (moved from the old service,
 * made before #355, or the installer's first administrator) can reach only the
 * page that asks for both boxes, plus a short list of places it must never be
 * kept from: signing out, the legal pages, its data download and account
 * deletion, its profile (to correct its details, change its password and sign
 * other devices out, D-109), the pages opened from e-mailed links, display
 * settings and the cookie choice. Someone signed in who opens "forgotten
 * password" is sent to that profile page, as before. Everything else on the
 * main site and the dashboard sends it to that page, and its API keys are
 * paused (D-108). Short links and LinksPages are never checked, so they keep
 * working (D-095).
 *
 * FAIL-SAFE. When the acceptance cannot be read (code uploaded before
 * migration 056, or a database fault) nobody is held back: the check lets the
 * request through.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #355
 * ============================================================================
 */

// The guard asks whether the web server was asked for this very file.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__))
{
    // Send the visitor to the home page.
    header('Location: https://go2my.link');
    // Stop here.
    exit;
}

// The server's error log, with personal data hidden (#347): g2ml_serverLog().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

/**
 * The version of the Terms in force now. It is the legal.terms_version setting,
 * which the Terms page shows and which is saved on each new account.
 *
 * @return string  For example "1.0".
 */
function g2ml_currentTermsVersion(): string
{
    // Used when the settings cannot be read.
    $version = '1.0';

    // The settings functions may not be loaded.
    if (function_exists('getSetting'))
    {
        // Read the setting as text.
        $version = trim((string) getSetting('legal.terms_version', '1.0'));
    }

    // An emptied setting must not record an empty version.
    if ($version === '')
    {
        // Fall back to the first version.
        $version = '1.0';
    }

    // Hand it back.
    return $version;
}

/**
 * Say whether tblUsers has both acceptance columns (migration 056).
 *
 * @param  mysqli $db  The connection.
 * @return bool        False also when the question cannot be asked.
 */
function g2ml_termsColumnsExist(mysqli $db): bool
{
    // Count the two columns in the database's own list.
    $result = $db->query(
        "SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUsers'
           AND `COLUMN_NAME` IN ('termsAcceptedAt', 'termsVersion')"
    );

    // A failed query gives no result object.
    if (!($result instanceof mysqli_result))
    {
        // Cannot tell, so "no".
        return false;
    }

    // Both must be there.
    return $result->num_rows === 2;
}

// ============================================================================
// 🚪 Accounts that never accepted the Terms (#365, D-095)
// ============================================================================

/**
 * Words for the acceptance page and the check, from the translation table, or
 * the English given here when the translation is missing (seed 120 not yet
 * applied). A missing translation comes back from __() as the key itself, and
 * a page of key names would leave a person unable to tell what to tick, so the
 * English is used instead. The English must match seed 120.
 *
 * @param  string                $key           The translation key.
 * @param  string                $english       The seeded English, with any {name} places.
 * @param  array<string, string> $replacements  Values for the {name} places.
 * @return string                Plain text: escape it where it is printed.
 */
function g2ml_termsText(string $key, string $english, array $replacements = []): string
{
    // The translation function is loaded on every page, but not in every test.
    if (function_exists('__'))
    {
        // Ask for the translation, with its {name} places filled in.
        $text = __($key, $replacements);

        // Anything other than the key itself is a real translation.
        if ($text !== $key)
        {
            // Use it.
            return $text;
        }
    }

    // Fill each {name} place in the English, one at a time.
    foreach ($replacements as $name => $value)
    {
        // Put the value where {name} is.
        $english = str_replace('{' . $name . '}', (string) $value, $english);
    }

    // The English from the code.
    return $english;
}

/**
 * Whether an account has accepted the Terms, read from the database now.
 *
 * Every answer other than 'pending' lets the person through, so a fault never
 * locks anyone out:
 *   - 'accepted': an acceptance is recorded (termsAcceptedAt has a date);
 *   - 'pending':  the account exists and has no acceptance recorded;
 *   - 'unknown':  the question could not be answered. The columns are missing
 *                 (code uploaded before migration 056: MySQL and MariaDB error
 *                 1054, "unknown column", which is expected and not logged),
 *                 the account was not found, or the database failed (logged).
 *
 * One small prepared statement on the table's primary key, asked on every
 * signed-in request so that a sign-in already running when this code arrived
 * is checked too.
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli.prepare.php
 * 📖 Reference: https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html (1054)
 *
 * @param  int    $userUID  The account's number.
 * @return string           'accepted', 'pending' or 'unknown'.
 */
function g2ml_termsAcceptanceState(int $userUID): string
{
    // No account number, nothing to ask.
    if ($userUID <= 0)
    {
        // Cannot tell.
        return 'unknown';
    }

    // The database connection function may not be loaded (a command or a test).
    if (!function_exists('getDB'))
    {
        // Cannot tell.
        return 'unknown';
    }

    // The shared connection, or null when the database cannot be reached.
    $db = getDB();

    // No connection.
    if (!($db instanceof mysqli))
    {
        // Cannot tell.
        return 'unknown';
    }

    // The row read below, when there is one.
    $row = null;

    // The site turns on mysqli's exceptions (db_connect.php), so a fault is
    // caught here rather than ending the request.
    // 📖 Reference: https://www.php.net/manual/en/class.mysqli-sql-exception.php
    try
    {
        // Ask for this account's acceptance date only. Backticks around every name.
        $statement = $db->prepare('SELECT `termsAcceptedAt` FROM `tblUsers` WHERE `userUID` = ? LIMIT 1');

        // Without exceptions, a failed prepare gives false instead.
        if ($statement === false)
        {
            // "Unknown column": the migration has not been run. Expected, so not logged.
            if ((int) $db->errno !== 1054)
            {
                // Anything else is a fault worth seeing, without personal data.
                g2ml_termsLog('the acceptance of the Terms could not be read (error ' . (int) $db->errno . ')');
            }

            // Cannot tell, so the person is let through.
            return 'unknown';
        }

        // The account's number, as a whole number ("i").
        $statement->bind_param('i', $userUID);
        // Run the question.
        $statement->execute();
        // Take the one row, or null when there is none.
        $row = $statement->get_result()->fetch_assoc();
        // Finished with the statement.
        $statement->close();
    }
    catch (\mysqli_sql_exception $fault)
    {
        // "Unknown column": the migration has not been run. Expected, so not logged.
        if ((int) $fault->getCode() !== 1054)
        {
            // Anything else is a fault worth seeing, without personal data.
            g2ml_termsLog('the acceptance of the Terms could not be read (error ' . (int) $fault->getCode() . ')');
        }

        // Cannot tell, so the person is let through.
        return 'unknown';
    }

    // No such account (it will be signed out by the session check anyway).
    if (!is_array($row))
    {
        // Cannot tell.
        return 'unknown';
    }

    // An empty date means no acceptance was ever recorded.
    if ($row['termsAcceptedAt'] === null)
    {
        // The person must tick both boxes (D-095).
        return 'pending';
    }

    // A date is recorded.
    return 'accepted';
}

/**
 * Record that a signed-in account has now accepted the Terms and confirmed
 * being 16 or over: the time now and the current Terms version, in the same
 * two columns sign-up fills (#355, migration 056). An acceptance already
 * recorded is never overwritten, so the first date stays the true one.
 *
 * @param  int    $userUID  The account's number.
 * @return string           'saved' (written now), 'already' (one was recorded
 *                          before), 'unknown' (the columns are missing: there
 *                          is nowhere to save it, and the check is off too) or
 *                          'failed' (the database refused; logged).
 */
function g2ml_termsRecordAcceptance(int $userUID): string
{
    // The version shown on the Terms page now.
    $version = g2ml_currentTermsVersion();

    // The connection function must be loaded.
    if ($userUID <= 0 || !function_exists('getDB'))
    {
        // Nothing can be written.
        return 'failed';
    }

    // The shared connection.
    $db = getDB();

    // No connection.
    if (!($db instanceof mysqli))
    {
        // Say so in the server's log.
        g2ml_termsLog('the acceptance of the Terms could not be saved (no database connection)');
        // Nothing was written.
        return 'failed';
    }

    // How many rows the statement changed.
    $changed = 0;

    // Faults are caught, as in g2ml_termsAcceptanceState().
    try
    {
        // Fill both columns, only while no acceptance is recorded. Prepared
        // statement, with every name in backticks.
        $statement = $db->prepare('UPDATE `tblUsers` SET `termsAcceptedAt` = NOW(), `termsVersion` = ? WHERE `userUID` = ? AND `termsAcceptedAt` IS NULL');

        // Without exceptions, a failed prepare gives false instead.
        if ($statement === false)
        {
            // "Unknown column": the migration has not been run.
            if ((int) $db->errno === 1054)
            {
                // Nowhere to save it.
                return 'unknown';
            }

            // Anything else is a fault.
            g2ml_termsLog('the acceptance of the Terms could not be saved (error ' . (int) $db->errno . ')');
            // Nothing was written.
            return 'failed';
        }

        // The version as text ("s") and the account as a whole number ("i").
        $statement->bind_param('si', $version, $userUID);
        // Run it.
        $statement->execute();
        // One row when it was written now, none when one was recorded before.
        $changed = (int) $statement->affected_rows;
        // Finished with the statement.
        $statement->close();
    }
    catch (\mysqli_sql_exception $fault)
    {
        // "Unknown column": the migration has not been run.
        if ((int) $fault->getCode() === 1054)
        {
            // Nowhere to save it.
            return 'unknown';
        }

        // Anything else is a fault.
        g2ml_termsLog('the acceptance of the Terms could not be saved (error ' . (int) $fault->getCode() . ')');
        // Nothing was written.
        return 'failed';
    }

    // Written now.
    if ($changed === 1)
    {
        // Saved.
        return 'saved';
    }

    // Nothing changed: either recorded before (a second press of the button,
    // or another tab), or the account is gone. Read it again to tell which.
    if (g2ml_termsAcceptanceState($userUID) === 'accepted')
    {
        // Recorded before.
        return 'already';
    }

    // Neither: say so in the server's log.
    g2ml_termsLog('the acceptance of the Terms was not saved: no account row was changed');

    // Not saved.
    return 'failed';
}

/**
 * One line in the server's own error log, through the site's logger, which
 * hides personal data (#347). Never holds an e-mail address or a token.
 *
 * @param  string $message  What happened.
 * @return void
 */
function g2ml_termsLog(string $message): void
{
    // Written with the site's prefix and the issue number (log_redaction.php, loaded above).
    g2ml_serverLog('[Go2My.Link] WARNING: ' . $message . ' (#365).');
}

/**
 * PURE — which place a request is for, in the form the allowed list uses.
 *
 * The main site and the dashboard send every page through their index.php
 * with the page's path in ?route=, and router.php's resolveRoute() decides
 * which file that is. Those two files define G2ML_PAGE_ROUTER before
 * page_init.php, and this repeats resolveRoute()'s clean-up exactly (each part
 * keeps only letters, digits, "-" and "_"; an empty part means no page), so
 * the place checked is the page that will really run. Reading the address bar
 * instead would be wrong: "/legal/terms?route=links" shows a legal page in the
 * address but runs the links page, because PHP keeps the last "route" value.
 *
 * Any other script is either one that declares itself open (it defines
 * G2ML_TERMS_GATE_OPEN before page_init.php: the cookie and display choice
 * endpoints, the offline pages, the timed-job address) or closed. The web
 * server's SCRIPT_NAME is deliberately not used: hosts set it differently,
 * and a wrong value would close the acceptance page itself and send people
 * round in a loop.
 *
 * @param  bool  $isRouter      True when G2ML_PAGE_ROUTER is defined.
 * @param  bool  $isOpenScript  True when G2ML_TERMS_GATE_OPEN is defined.
 * @param  mixed $route         $_GET['route'], or null.
 * @return string               'route:<path>' ('route:' is the home page,
 *                              'route:#invalid' a route that finds no page),
 *                              'script:open' or 'script:closed'.
 */
function g2ml_termsGatePlace(bool $isRouter, bool $isOpenScript, mixed $route): string
{
    // Not the page router: the script says whether it is open.
    if (!$isRouter)
    {
        // Declared open by the script itself.
        if ($isOpenScript)
        {
            // Open.
            return 'script:open';
        }

        // Everything else, for example the link form's JSON endpoint or the analytics download.
        return 'script:closed';
    }

    // No route at all is the home page, as in the two index.php files.
    if ($route === null)
    {
        // The home page.
        return 'route:';
    }

    // A route sent as a list (route[]=x) is not a page.
    if (!is_string($route))
    {
        // No page.
        return 'route:#invalid';
    }

    // The same trimming as resolveRoute().
    $clean = trim($route, '/ ');

    // Empty is the home page.
    if ($clean === '')
    {
        // The home page.
        return 'route:';
    }

    // The cleaned parts, in order.
    $segments = [];

    // Each part between slashes.
    foreach (explode('/', $clean) as $segment)
    {
        // Keep only letters, digits, hyphens and underscores, as resolveRoute() does.
        // 📖 Reference: https://www.php.net/manual/en/function.preg-replace.php
        $cleanSegment = preg_replace('/[^a-zA-Z0-9\-_]/', '', $segment);

        // A part that cleans to nothing finds no page there either.
        if (!is_string($cleanSegment) || $cleanSegment === '')
        {
            // No page.
            return 'route:#invalid';
        }

        // Keep the cleaned part.
        $segments[] = $cleanSegment;
    }

    // For example 'route:privacy/export'.
    return 'route:' . implode('/', $segments);
}

/**
 * PURE — whether a person who has not yet accepted the Terms may use a place.
 * Everything not listed here is refused, so a page added later is covered
 * without anyone remembering to add it.
 *
 * Always open: a script that declares itself open (the cookie and display
 * choice endpoints, so the cookie banner and display settings work on the
 * acceptance page; the offline pages; the timed-job address, which acts for
 * nobody signed in).
 *
 * Main site (component 'A'): the acceptance page, signing out, the legal
 * pages, the pages reached from e-mailed links (confirming an address, a new
 * confirmation link, the organisation choice sent before an erasure), the
 * public information pages (about, features, pricing, help, contact), display
 * settings and the error pages. The "forgotten password" and "new password"
 * pages are listed too, but they send someone who is signed in to the profile
 * page, where the password is changed instead. Not the home page's link form,
 * the sign-in and sign-up pages, invitations, the full link details or the
 * test-site hand-over.
 *
 * Dashboard ('Admin'): the acceptance page, the privacy pages (data download,
 * including the download itself, account deletion and cookie choices), the
 * profile page and its signed-in devices page (correcting one's details,
 * changing the password and signing other devices out, D-109), display
 * settings, its own sign-out page (#372) and the error pages. Nothing else: no links, LinksPages, analytics,
 * exports, organisation, API keys (paused, D-108) or staff pages.
 *
 * @param  string $component  G2ML_COMPONENT: 'A' or 'Admin'.
 * @param  string $place      From g2ml_termsGatePlace().
 * @return bool               True when the place stays open.
 */
function g2ml_termsGatePlaceAllowed(string $component, string $place): bool
{
    // A script that declares itself open, on either site.
    if ($place === 'script:open')
    {
        // Open.
        return true;
    }

    // Pages open on each site, by exact route.
    $openRoutes = [];
    // Pages open on each site, by the start of the route.
    $openPrefixes = [];

    // The main site.
    if ($component === 'A')
    {
        // Exact routes.
        $openRoutes = [
            'route:accept-terms',        // The acceptance page itself.
            'route:logout',              // Signing out.
            'route:legal',               // The legal pages' index.
            'route:forgot-password',     // Sends a signed-in person to the profile page.
            'route:reset-password',      // The same.
            'route:verify-email',        // Confirming an address, from an e-mailed link.
            'route:resend-verification', // Asking for a new confirmation link.
            'route:organisation-choice', // The e-mailed choice about an organisation before erasure (#247).
            'route:about',               // Public information.
            'route:features',            // Public information.
            'route:pricing',             // Public information.
            'route:help',                // Help.
            'route:contact',             // Asking us something, for example about the Terms.
            'route:display',             // Display settings.
        ];
        // Whole sections.
        $openPrefixes = ['route:legal/', 'route:help/', 'route:errors/'];
    }
    elseif ($component === 'Admin')
    {
        // Exact routes.
        $openRoutes = [
            'route:accept-terms',     // The acceptance page itself.
            'route:privacy',          // Privacy and data.
            'route:privacy/export',   // The data download, and the download itself.
            'route:privacy/delete',   // Deleting the account.
            'route:privacy/consent',  // Cookie and tracking choices.
            'route:profile',          // Correcting one's details, and the password (D-109).
            'route:profile/sessions', // Signed-in devices: seeing them and signing others out (D-109).
            'route:display',          // Display settings.
            'route:logout',           // Signing out: the dashboard's own sign-out page (#372).
        ];
        // Whole sections.
        $openPrefixes = ['route:errors/'];
    }

    // One of the exact routes.
    if (in_array($place, $openRoutes, true))
    {
        // Open.
        return true;
    }

    // Inside one of the open sections.
    foreach ($openPrefixes as $prefix)
    {
        // The route starts with it, and has a page after it.
        if (strlen($place) > strlen($prefix) && strncmp($place, $prefix, strlen($prefix)) === 0)
        {
            // Open.
            return true;
        }
    }

    // Everything else is closed until the Terms are accepted.
    return false;
}

/**
 * PURE — a path as the web server reads it before choosing a page: "%xx"
 * escapes decoded once, empty parts and "." removed, and ".." taking away the
 * part before it. Used only to work out where an address leads; the address
 * itself is never changed.
 *
 * 📖 Reference: https://www.rfc-editor.org/rfc/rfc3986#section-5.2.4 (removing dot segments)
 *
 * @param  string $path  The path part of an address, starting with "/".
 * @return string        The tidied path, starting with "/".
 */
function g2ml_termsTidyPath(string $path): string
{
    // The parts kept so far.
    $kept = [];

    // Each part between slashes, after decoding "%xx" once, as the server does.
    // 📖 Reference: https://www.php.net/manual/en/function.rawurldecode.php
    foreach (explode('/', rawurldecode($path)) as $part)
    {
        // An empty part ("//") or "." changes nothing.
        if ($part === '' || $part === '.')
        {
            // Skip it.
            continue;
        }

        // ".." takes away the part before it.
        if ($part === '..')
        {
            // Remove the last part kept, if any.
            array_pop($kept);
            // Nothing to add.
            continue;
        }

        // An ordinary part.
        $kept[] = $part;
    }

    // Joined again, with one slash in front.
    return '/' . implode('/', $kept);
}

/**
 * PURE — an address on this site to come back to after accepting, or '' when
 * the value is not one. Only a path on the same site is taken: one slash at
 * the start, not followed by another slash or a backslash, and ordinary
 * printable characters only, so it can never lead to another website. The
 * acceptance page and signing out are refused, worked out as the server would
 * read the address (escapes decoded, "." and ".." resolved, and a "route" in
 * the query winning over the path, as the rewrite rules' QSA flag makes it),
 * so accepting never lands on either.
 *
 * @param  mixed  $value  For example $_SERVER['REQUEST_URI'] or $_GET['redirect'].
 * @return string         The path unchanged, or ''.
 */
function g2ml_termsSafeReturnPath(mixed $value): string
{
    // Only text.
    if (!is_string($value))
    {
        // Not an address.
        return '';
    }

    // Long values are refused rather than cut.
    if (strlen($value) > 1000)
    {
        // Too long.
        return '';
    }

    // One leading slash, then printable characters with no spaces; "//" and "/\" would leave the site.
    if (preg_match('#\A/(?![/\\\\])[\x21-\x7E]*\z#', $value) !== 1)
    {
        // Not a path on this site.
        return '';
    }

    // The path as the server reads it.
    $path  = g2ml_termsTidyPath((string) parse_url('https://go2my.link' . $value, PHP_URL_PATH));
    // Its query, as a list.
    $query = [];
    // Fill the list from the part after "?" (parse_str decodes "%xx" and keeps the last of a repeated name).
    // 📖 Reference: https://www.php.net/manual/en/function.parse-str.php
    parse_str((string) parse_url('https://go2my.link' . $value, PHP_URL_QUERY), $query);

    // The route the page router would be given.
    $route = null;

    // A clean address such as /accept-terms carries its route in the path.
    if ($path !== '/index.php')
    {
        // The path is the route.
        $route = $path;
    }

    // A "route" in the query is added after the rewritten one, so it wins.
    if (isset($query['route']))
    {
        // Use it.
        $route = $query['route'];
    }

    // Where it would go.
    $place = g2ml_termsGatePlace(true, false, $route);

    // Never back to the acceptance page or to signing out.
    if ($place === 'route:accept-terms' || $place === 'route:logout')
    {
        // Refused.
        return '';
    }

    // Safe.
    return $value;
}

/**
 * Whether the person signed in on this request still has to accept the Terms.
 * Set by g2ml_termsGateEnforce(); the menu uses it to offer only what is open.
 *
 * @return bool
 */
function g2ml_termsPending(): bool
{
    // Set to true only by the check, for this request.
    return (isset($GLOBALS['g2ml_termsPending']) && $GLOBALS['g2ml_termsPending'] === true);
}

/**
 * Answer a request that the check does not let through, then stop.
 *
 * A web page (or a form sent to one) goes to this site's acceptance page with
 * a 303 redirect, carrying the address to come back to. The home page's link
 * form and other scripts that answer in JSON get a 403 with a sentence saying
 * what to do; a plain-text address gets "Forbidden".
 *
 * 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Status/303
 *
 * @param  string $kind        'page', 'api-flat', 'api-v1' or 'text'.
 * @param  string $returnPath  From g2ml_termsSafeReturnPath(), or ''.
 * @return never
 */
function g2ml_termsGateRespond(string $kind, string $returnPath): never
{
    // Throw away anything printed so far.
    if (function_exists('g2ml_discardOutput'))
    {
        // Gone.
        g2ml_discardOutput();
    }

    // Headers can only be sent while nothing has gone out.
    if (!headers_sent())
    {
        // Never stored by the browser or anything in between.
        header('Cache-Control: no-store, private');
        // No download that an earlier step may have started.
        header_remove('Content-Disposition');
    }

    // A plain-text address.
    if ($kind === 'text')
    {
        // Refused.
        http_response_code(403);
        // Plain text.
        header('Content-Type: text/plain; charset=UTF-8');
        // The one word.
        echo 'Forbidden';
        // Done.
        exit;
    }

    // A JSON answer.
    if ($kind === 'api-flat' || $kind === 'api-v1')
    {
        // The sentence.
        $message = g2ml_termsText('terms_accept.api_refused', 'Accept the Terms first. Open the site in your browser and tick both boxes on the page it shows you.');

        // The public API's shape.
        if ($kind === 'api-v1')
        {
            // As every API error.
            $body = ['status' => 'error', 'error' => ['code' => 403, 'message' => $message, 'field' => null, 'error_code' => 'terms_not_accepted']];

            if (defined('G2ML_API_REQUEST_ID')) // The front controller gave this call an id (#437).
            {
                $body['meta'] = ['timestamp' => gmdate('Y-m-d\TH:i:s\Z'), 'requestId' => G2ML_API_REQUEST_ID]; // As every API error.
            }
        }
        else
        {
            // The site's own scripts' shape.
            $body = ['success' => false, 'error' => $message];
        }

        // Refused.
        http_response_code(403);
        // JSON.
        header('Content-Type: application/json; charset=UTF-8');
        // The answer.
        echo json_encode($body);
        // Done.
        exit;
    }

    // The acceptance page on this same site, so the sign-in in use is the one
    // that is asked (on a test site the main site and the dashboard do not
    // share a sign-in).
    $location = '/accept-terms';

    // Come back here afterwards, unless here is just the home page.
    if ($returnPath !== '' && $returnPath !== '/')
    {
        // The address, made safe for a query value.
        $location .= '?redirect=' . rawurlencode($returnPath);
    }

    // "See Other": the browser asks for the acceptance page with GET.
    header('Location: ' . $location, true, 303);
    // Done.
    exit;
}

/**
 * The check, run on every request by page_init.php, after the sign-in has been
 * checked or rebuilt from the "Keep me signed in" cookie and after the test
 * site gate. Returns when the request may carry on; otherwise answers and
 * stops.
 *
 * Because it runs on every request and reads the account each time, it covers
 * every way of being signed in: a password sign-in, a sign-in that was already
 * running when this code arrived, one rebuilt from the cookie (#368), the test
 * site hand-over and the test site gate's own sign-in form (#357). None of
 * those needs a check of its own.
 *
 * Does nothing on the short-link site and LinksPages (they have no sign-in, and
 * D-095 keeps them working), for the API (no session; its keys are paused in
 * api_auth.php instead), for nobody signed in, and whenever the acceptance
 * cannot be read (fail-safe).
 *
 * @return void
 */
function g2ml_termsGateEnforce(): void
{
    // Nobody is held back until the account says otherwise.
    $GLOBALS['g2ml_termsPending'] = false;

    // A command run on the server itself is not a web request.
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg')
    {
        // Nothing to do.
        return;
    }

    // Every entry point names its component before page_init.php.
    if (!defined('G2ML_COMPONENT'))
    {
        // Nothing to do.
        return;
    }

    // 'A' (main site), 'Admin' (dashboard), 'B' (short links) or 'C' (LinksPage).
    $component = (string) constant('G2ML_COMPONENT');

    // Only the main site and the dashboard have sign-ins; short links and
    // LinksPages must keep working (D-095).
    if ($component !== 'A' && $component !== 'Admin')
    {
        // Nothing to do.
        return;
    }

    // The programming interface has no session (#368); its keys are checked elsewhere.
    if (defined('G2ML_NO_LONG_SESSION'))
    {
        // Nothing to do.
        return;
    }

    // Nobody signed in.
    if (!isset($_SESSION['user_uid']) || (int) $_SESSION['user_uid'] <= 0)
    {
        // Nothing to do.
        return;
    }

    // Read the account now, on this request.
    if (g2ml_termsAcceptanceState((int) $_SESSION['user_uid']) !== 'pending')
    {
        // Accepted, or cannot tell: let the request through.
        return;
    }

    // Remembered for the menu.
    $GLOBALS['g2ml_termsPending'] = true;

    // The page asked for through index.php, if any.
    $route = null;

    // Sent.
    if (isset($_GET['route']))
    {
        // As sent; checked by g2ml_termsGatePlace().
        $route = $_GET['route'];
    }

    // Which place this request is for: the router's page, or a script that
    // says whether it is open. Both come from constants the entry point sets,
    // never from the web server's SCRIPT_NAME.
    $place = g2ml_termsGatePlace(defined('G2ML_PAGE_ROUTER'), defined('G2ML_TERMS_GATE_OPEN'), $route);

    // Open places carry on.
    if (g2ml_termsGatePlaceAllowed($component, $place))
    {
        // Let it through.
        return;
    }

    // What kind of answer the request expects (error_page.php).
    $kind = 'page';

    // The usual decision, when it is loaded.
    if (function_exists('g2ml_failureResponseKind'))
    {
        // Use it.
        $kind = g2ml_failureResponseKind();
    }

    // The address asked for, to come back to after accepting. Only a page
    // other than the home page is worth coming back to: the home page is
    // where accepting leads anyway, and a script (the link form's JSON
    // endpoint, the analytics download) is not a page to land on.
    $returnPath = '';

    // A page through the router, other than the home page, and the server gave its address.
    if (strncmp($place, 'route:', 6) === 0 && $place !== 'route:' && isset($_SERVER['REQUEST_URI']))
    {
        // Only a safe path on this site is kept.
        $returnPath = g2ml_termsSafeReturnPath($_SERVER['REQUEST_URI']);
    }

    // Answer and stop.
    g2ml_termsGateRespond($kind, $returnPath);
}
