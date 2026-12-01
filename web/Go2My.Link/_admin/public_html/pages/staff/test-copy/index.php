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
 * Go2My.Link — Staff: A Test Site's Own Values (#158, D-056, D-070, D-071, D-086)
 * ============================================================================
 *
 * GlobalAdmin-only page at /staff/test-copy on a test site's dashboard
 * (alpha.admin.go2my.link, beta.admin.go2my.link, rc.admin.go2my.link). For
 * each setting, piece of wording, plan, feature, plan value and built-in
 * LinksPage design it shows the live value and this test site's own value, and
 * lets a global administrator change one, put one back to following live, or
 * put a whole kind or the whole test site back.
 *
 * On the live site the page reads and writes nothing of the test sites' values:
 * it only links to the three test sites' copies of the page. A copy that is
 * marked neither live nor test is refused.
 *
 * The rules and the saving are in web/_functions/test_copy_manage.php, which
 * writes only tblTestCopyValues and the activity log. Works without JavaScript.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #158
 * ============================================================================
 */

requireAuth('User'); // Signed in (the dashboard's front controller checks this too).

// dirname() six levels up is the web folder: https://www.php.net/manual/en/function.dirname.php
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'test_copy_manage.php'; // The rules and saving.
// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php'; // Loaded here too.
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'form_refill.php'; // Typing put back after a refused form (D-094).

// A signed-in global administrator, asked of the database rather than the role
// copied into the session, so someone demoted since signing in is refused.
$staffUID = g2ml_signedInGlobalAdminUID(); // Their number, or 0 (debug_access.php).

if ($staffUID <= 0) // Anyone else, or the database cannot say.
{
    $refusedUID  = null; // Unknown until read.
    $sessionRole = 'User'; // Assume the lowest role.

    if (isset($_SESSION['user_uid'])) // The session holds a number.
    {
        $refusedUID = $_SESSION['user_uid']; // Their number.
    }

    if (isset($_SESSION['user_role'])) // The session holds a role.
    {
        $sessionRole = $_SESSION['user_role']; // Their role.
    }

    logActivity('auth', 'insufficient_role', 403, [ // Record the refusal.
        'userUID' => $refusedUID, // Who.
        'logData' => ['required' => 'GlobalAdmin', 'actual' => $sessionRole], // What was needed and what the session says.
    ]);

    $pageTitle = g2ml_words('test_copy_manage.denied_heading', 'Access Denied'); // The tab title.

    g2ml_renderAccessDenied(g2ml_words('test_copy_manage.denied_text', 'You do not have permission to see this page.')); // A 403 inside the dashboard.

    return; // Nothing below runs.
}

header('Cache-Control: no-store, private'); // No browser or proxy keeps a copy.
header('Pragma: no-cache'); // The same for old proxies.

$pageTitle = g2ml_words('test_copy_manage.title', 'Test site values'); // The tab title.
$pageDesc  = g2ml_words('test_copy_manage.description', 'Staff only: see and change the values a test site keeps for itself, or put them back to live.'); // The page description.

$copyName = g2ml_testCopyName(); // 'alpha', 'beta', 'rc', or null for live and unmarked copies.
$isLive   = ($copyName === null && g2ml_currentCopyChannel() === 'live'); // The live copy.

// ============================================================================
// The live copy: links to the three test sites, and nothing else
// ============================================================================
if ($copyName === null) // Not a test copy.
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent anyway: refused before the token is looked at.
    {
        http_response_code(403); // This copy keeps no test values.
    }

    if (!$isLive) // Nothing says which copy this is.
    {
        http_response_code(403); // Refused.
    }
    ?>
<section class="py-4" aria-labelledby="staff-test-copy-heading">
    <div class="container">
        <h1 id="staff-test-copy-heading" class="h2 mb-2">
            <i class="fas fa-vial me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <?php if ($_SERVER['REQUEST_METHOD'] === 'POST') { // Say why nothing happened. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.error_not_test_copy', 'Nothing changed. This is not a test site, so it keeps no values of its own. Open a test site\'s copy of this page to change that test site.')); // Why. ?></div>
        <?php } // End of the refusal. ?>
        <?php if ($isLive) { // The live site: the three links. ?>
        <p class="mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.live_intro', 'This is the live site. Each test site keeps its own values for what has been changed on it, and everything else follows live. Those values are seen and changed on the test site\'s own copy of this page:')); // What to do. ?></p>
        <ul>
            <?php foreach (g2ml_testCopyManageTestAddresses() as $testCopy => $address) { // One link per test site. ?>
            <li><a href="<?php echo g2ml_sanitiseOutput($address); // One of our own addresses. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.live_link', '{copy} test site', ['copy' => g2ml_testCopyManageCopyLabel($testCopy)])); // Its name. ?></a></li>
            <?php } // End of the links. ?>
        </ul>
        <p class="text-body-secondary mb-0"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.live_gate', 'Only people named on the staff page for the test sites, and global administrators, can open them.')); // Who may. ?></p>
        <?php } else { // A copy nothing identifies. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.error_unknown_copy', 'This copy of the site is not marked as live or as a test site, so this page cannot be used here. Mark the copy as the deployment guide describes.')); // Why. ?></div>
        <?php } // End of the copy's own text. ?>
    </div>
</section>
    <?php
    return; // Nothing below runs: no test value is read or written.
}

// ============================================================================
// A test copy
// ============================================================================
$copyLabel = g2ml_testCopyManageCopyLabel($copyName); // Its name as people know it.
$kinds     = G2ML_TEST_COPY_KINDS; // The six kinds, in their usual order.

// What the page is showing: everything, or only what this copy changed.
$view = 'all'; // Everything unless asked.

if (isset($_GET['view']) && $_GET['view'] === 'changed') // Asked for the changed rows only.
{
    $view = 'changed'; // So.
}

// The wording search.
$wordingLocale = 'en-GB'; // British English unless chosen.
$wordingSearch = ''; // Every key unless a search is typed.
$wordingPage   = 1; // The first page.

if (isset($_GET['wl']) && is_string($_GET['wl']) && preg_match('/\A[A-Za-z0-9\-]{2,10}\z/', $_GET['wl']) === 1) // A language code.
{
    $wordingLocale = $_GET['wl']; // Chosen.
}

if (isset($_GET['wq']) && is_string($_GET['wq'])) // A search.
{
    $wordingSearch = mb_substr(trim($_GET['wq']), 0, 255, 'UTF-8'); // At most as long as a key.
}

if (isset($_GET['wp']) && is_string($_GET['wp']) && ctype_digit($_GET['wp'])) // A page number.
{
    $wordingPage = max(1, (int) $_GET['wp']); // From 1.
}

// The address of the page as it is being viewed, without an open edit form.
$viewQuery = ['view' => '', 'wl' => '', 'wq' => $wordingSearch, 'wp' => '']; // Filled below.

if ($view === 'changed') // Changed only.
{
    $viewQuery['view'] = 'changed'; // Kept.
}

if ($wordingLocale !== 'en-GB') // Another language.
{
    $viewQuery['wl'] = $wordingLocale; // Kept.
}

if ($wordingPage > 1) // A later page.
{
    $viewQuery['wp'] = (string) $wordingPage; // Kept.
}

$formAction = g2ml_testCopyManagePageURL($viewQuery); // Where every form is sent.

// The row whose edit form is open.
$editKind = ''; // None.
$editKey  = ''; // None.

if (isset($_GET['edit'], $_GET['key']) && is_string($_GET['edit']) && is_string($_GET['key']) && in_array($_GET['edit'], $kinds, true)) // Asked for.
{
    $editKind = $_GET['edit']; // Which kind.
    $editKey  = $_GET['key']; // Which row.
}

$actionError = ''; // Why nothing was changed.
$addTyped    = null; // What was typed in the add form, to put back after a refusal.
$errorColumn = ''; // The box at fault.
$typedValues = null; // What was typed, to put back after a refusal.
$outcome     = null; // A change that has just worked.

// ============================================================================
// A change asked for
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $csrfToken    = g2ml_postedText('_csrf_token'); // The form's token.
    $postedAction = g2ml_postedText('action'); // What to do.
    $postedKind   = g2ml_postedText('kind'); // Which kind.
    $postedKey    = g2ml_postedText('key'); // Which row.

    if ($postedAction === 'add_wording') // A new wording key: its key is made from two boxes.
    {
        $postedKind = 'wording'; // Always wording.
        $postedKey  = trim(g2ml_postedText('wording_locale')) . '|' . trim(g2ml_postedText('wording_key')); // Language, then key.
    }

    $knownAction = in_array($postedAction, ['save', 'add_wording', 'follow', 'reset_kind', 'reset_all'], true); // One of the page's forms.

    if (!$knownAction || ($postedAction !== 'reset_all' && !in_array($postedKind, $kinds, true))) // Not a known change.
    {
        $actionError = g2ml_words('test_copy_manage.error_invalid', 'That change is not known.'); // Say so.
    }
    else // A known change.
    {
        $formName = g2ml_testCopyManageFormName($postedAction, $postedKind, $postedKey); // Each form has its own token name.

        if ($postedAction === 'add_wording') // The add form: one per page.
        {
            $formName = g2ml_testCopyManageFormName('add_wording', '', ''); // Its own name.
        }
        elseif ($postedAction === 'reset_kind') // A kind's reset form.
        {
            $formName = g2ml_testCopyManageFormName('reset_kind', $postedKind, ''); // One per kind.
        }
        elseif ($postedAction === 'reset_all') // The whole copy.
        {
            $formName = g2ml_testCopyManageFormName('reset_all', '', ''); // One form.
        }

        $resultOwner = 'test_copy_manage:' . $staffUID; // Whose repeated form this may answer.

        if (!g2ml_validateCSRFToken($csrfToken, $formName)) // Old, used or forged.
        {
            $recalled = g2ml_csrfRecallResult($csrfToken, $formName, $resultOwner); // A second copy of a form that worked (#291).

            if ($recalled !== null) // It did work.
            {
                $outcome = json_decode($recalled, true); // What happened then.
            }

            if (!is_array($outcome)) // Nothing to repeat.
            {
                $outcome     = null; // Nothing was done.
                $actionError = g2ml_words('test_copy_manage.error_session', 'Your session has expired. Nothing changed. Please try again.'); // Say so.

                if ($postedAction === 'save' || $postedAction === 'add_wording') // An edit form: put the typing back (D-094).
                {
                    $typedBack = g2ml_formTypedBack(['tc_value', 'action', 'kind', 'key', 'wording_locale', 'wording_key'], ['action' => $postedAction]); // Only that form's.

                    if ($typedBack !== null && isset($typedBack['tc_value']) && is_array($typedBack['tc_value'])) // Put back.
                    {
                        $typedValues = $typedBack['tc_value']; // The boxes.
                        $editKind    = $postedKind; // Reopen that form.
                        $editKey     = $postedKey; // For that row.
                        $actionError = g2ml_formRefillNotice(); // Says what happened.

                        if ($postedAction === 'add_wording') // The add form: its own boxes too.
                        {
                            $addTyped = ['wording_locale' => g2ml_formRefillText($typedBack, 'wording_locale'), 'wording_key' => g2ml_formRefillText($typedBack, 'wording_key')]; // As typed.
                        }
                    }
                }
            }
        }
        elseif ($postedAction === 'save' || $postedAction === 'add_wording') // Save a row.
        {
            $posted = []; // Column => typed text.

            if (isset($_POST['tc_value']) && is_array($_POST['tc_value'])) // The boxes.
            {
                foreach ($_POST['tc_value'] as $column => $text) // Each box.
                {
                    if (is_string($column) && is_string($text)) // Text only.
                    {
                        $posted[$column] = $text; // Kept.
                    }
                }
            }

            $result = g2ml_testCopyManageSave($postedKind, $postedKey, $posted, $staffUID); // Check and save.

            if ($result['error'] === '') // Saved.
            {
                $outcome = ['action' => 'save', 'kind' => $postedKind, 'key' => $result['rowKey'], 'followsLive' => $result['followsLive'], 'logged' => $result['logged']]; // What happened.
            }
            else // Refused.
            {
                $errorColumn = $result['column']; // The box at fault, if any.
                $typedValues = $posted; // Put back what was typed.

                if ($postedAction === 'add_wording') // The add form: its own boxes too.
                {
                    $addTyped = ['wording_locale' => g2ml_postedText('wording_locale'), 'wording_key' => g2ml_postedText('wording_key')]; // As typed.
                }
                $editKind    = $postedKind; // Reopen the form.
                $editKey     = $postedKey; // For that row.

                switch ($result['error']) // The words for each reason.
                {
                    case 'unreadable': // D-071.
                        $actionError = g2ml_words('test_copy_manage.error_unreadable', 'Nothing changed. Some of this test site\'s values cannot be read, so saving is switched off until that is fixed. Rows that cannot be read can be removed below.'); // Say why.
                        break; // Done.
                    case 'unknown_key': // Not on live.
                        $actionError = g2ml_words('test_copy_manage.error_unknown_key', 'Nothing changed. Live has no such row, and a test site cannot add one: other records point at live\'s own rows.'); // Say why.
                        break; // Done.
                    case 'key_too_long': // Over 255 characters.
                        $actionError = g2ml_words('test_copy_manage.error_key_too_long', 'Nothing changed. The key is longer than 255 characters.'); // Say why.
                        break; // Done.
                    case 'unknown_language': // A language live does not know.
                        $actionError = g2ml_words('test_copy_manage.error_unknown_language', 'Nothing changed. Live does not know that language.'); // Say why.
                        break; // Done.
                    case 'bad_key': // Not key-shaped.
                        $actionError = g2ml_words('test_copy_manage.error_bad_key', 'Nothing changed. A new key may hold only letters, digits, dots, hyphens and underscores.'); // Say what is allowed.
                        break; // Done.
                    case 'shared': // The same everywhere.
                    case 'secret': // Secret.
                        $actionError = g2ml_words('test_copy_manage.error_shared', 'Nothing changed. That setting is the same on every site, so it can only be changed on the live site.'); // Say why.
                        break; // Done.
                    case 'invalid_value': // A box holds something it cannot.
                        $actionError = g2ml_words('test_copy_manage.error_invalid_value', 'Nothing changed. "{column}" cannot hold what was typed. Check the description beside it.', ['column' => g2ml_testCopyManageColumnLabel($result['column'])]); // Say which.
                        break; // Done.
                    default: // The database refused.
                        $actionError = g2ml_words('test_copy_manage.error_save_failed', 'The change could not be saved, and nothing was changed. Try again; if it happens again, check the error log.'); // Say so.
                        break; // Done.
                }
            }
        }
        else // A reset.
        {
            $scope = 'row'; // One row ("follow live").

            if ($postedAction === 'reset_kind') // One kind.
            {
                $scope = 'kind'; // So.
            }
            elseif ($postedAction === 'reset_all') // Everything.
            {
                $scope = 'all'; // So.
            }

            $result = g2ml_testCopyManageReset($scope, $postedKind, $postedKey, g2ml_postedText('copy_name'), g2ml_postedText('understood') === '1', $staffUID); // Check and remove.

            if ($result['error'] === '') // Removed.
            {
                $outcome = ['action' => $postedAction, 'kind' => $postedKind, 'key' => $postedKey, 'removed' => $result['removed'], 'logged' => $result['logged']]; // What happened.
            }
            elseif ($result['error'] === 'not_confirmed' && $scope === 'all') // The name was not typed.
            {
                $actionError = g2ml_words('test_copy_manage.error_confirm_name', 'Nothing changed. Type the test site\'s name, {name}, exactly, to confirm.', ['name' => $copyName]); // Say what to do.
            }
            elseif ($result['error'] === 'not_confirmed') // The box was not ticked.
            {
                $actionError = g2ml_words('test_copy_manage.error_confirm_tick', 'Nothing changed. Tick the box to confirm.'); // Say what to do.
            }
            elseif ($result['error'] === 'unreachable') // The table did not answer.
            {
                $actionError = g2ml_words('test_copy_manage.error_unreachable', 'Nothing changed. This test site\'s values cannot be reached: the table may be missing. See migration 053 in the deployment guide.'); // Say why.
            }
            else // Anything else.
            {
                $actionError = g2ml_words('test_copy_manage.error_save_failed', 'The change could not be saved, and nothing was changed. Try again; if it happens again, check the error log.'); // Say so.
            }
        }

        if ($outcome !== null && !isset($recalled)) // A fresh success: remember it for a double click.
        {
            if (!g2ml_csrfRememberResult($csrfToken, $formName, $resultOwner, (string) json_encode($outcome))) // Kept for two minutes.
            {
                g2ml_serverLog('[Go2My.Link] WARNING: could not remember a test site value change for a repeated form (#158).'); // Record it.
            }
        }
    }

    if ($outcome !== null) // It worked: redirect, so that reloading does not send the form again.
    {
        $GLOBALS['_g2ml_after_save'] = ['test_copy' => $outcome]; // Shown after the redirect (#293).
    }
}

// A visit that follows a successful change.
if (isset($GLOBALS['_g2ml_saved']['test_copy']) && is_array($GLOBALS['_g2ml_saved']['test_copy'])) // Kept by the redirect.
{
    $outcome = $GLOBALS['_g2ml_saved']['test_copy']; // What happened.
}

// An ordinary visit after signing in again: typing kept when the sign-in ran out (D-094).
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $editKind !== '') // An edit form is open.
{
    $typedBack = g2ml_formTypedBack(['tc_value', 'action', 'kind', 'key'], ['kind' => $editKind, 'key' => $editKey]); // That form's.

    if ($typedBack !== null && isset($typedBack['tc_value']) && is_array($typedBack['tc_value'])) // Put back.
    {
        $typedValues = $typedBack['tc_value']; // The boxes.
    }
}

// ============================================================================
// How things stand now (read after any change above)
// ============================================================================
$state      = g2ml_testCopyManageState(); // Whether the values can be read, and every row.
$canSave    = ($state['tableAnswers'] && $state['readable']); // Saving needs everything readable (D-071).
$canRemove  = $state['tableAnswers']; // Removing needs only the table to answer.
$saveLock   = ''; // Added to the edit forms' fieldsets.
$removeLock = ''; // Added to the reset forms' fieldsets.

if (!$canSave) // Saving is refused.
{
    $saveLock = ' disabled'; // Shown switched off.
}

if (!$canRemove) // Removing is refused too.
{
    $removeLock = ' disabled'; // Shown switched off.
}

$actionSuccess = ''; // What was changed.

if (is_array($outcome) && isset($outcome['action'])) // A change to report.
{
    $itemName = ''; // The row's key.

    if (isset($outcome['key']) && is_string($outcome['key'])) // Given.
    {
        $itemName = $outcome['key']; // It.
    }

    $removedCount = '0'; // How many rows went.

    if (isset($outcome['removed'])) // Given.
    {
        $removedCount = (string) (int) $outcome['removed']; // As a number.
    }

    if ($outcome['action'] === 'save' && isset($outcome['followsLive']) && $outcome['followsLive'] === true) // Saved as live's.
    {
        $actionSuccess = g2ml_words('test_copy_manage.success_same', 'Saved. {item} is now the same as live, so it follows live again.', ['item' => $itemName]); // Say so.
    }
    elseif ($outcome['action'] === 'save') // Saved as its own.
    {
        $actionSuccess = g2ml_words('test_copy_manage.success_saved', 'Saved. {item} has its own value on this test site.', ['item' => $itemName]); // Say so.
    }
    elseif ($outcome['action'] === 'follow') // One row back to live.
    {
        $actionSuccess = g2ml_words('test_copy_manage.success_follow', 'Done. {item} follows live again.', ['item' => $itemName]); // Say so.
    }
    elseif ($outcome['action'] === 'reset_kind' && isset($outcome['kind']) && is_string($outcome['kind'])) // A kind back to live.
    {
        $actionSuccess = g2ml_words('test_copy_manage.success_reset_kind', 'Done. Rows removed: {count}. {kind} follow live again.', ['count' => $removedCount, 'kind' => g2ml_testCopyManageKindLabel($outcome['kind'])]); // Say so.
    }
    else // Everything back to live.
    {
        $actionSuccess = g2ml_words('test_copy_manage.success_reset_all', 'Done. Rows removed: {count}. This test site follows live everywhere.', ['count' => $removedCount]); // Say so.
    }
}

// Each kind's rows, read once.
$settingsList = g2ml_testCopyManageSettings(); // Settings, or false.
$rowLists     = []; // Kind => rows, or false.

foreach (['plan', 'feature', 'plan_feature', 'linkspage_design'] as $columnKind) // The kinds with columns.
{
    $rowLists[$columnKind] = g2ml_testCopyManageRows($columnKind); // Their rows.
}

$languages       = g2ml_testCopyManageLanguages(); // For the wording search and the add form.
$wordingFound    = g2ml_testCopyManageWordingSearch($wordingLocale, $wordingSearch, $wordingPage); // One page of the search.
$wordingChanged  = g2ml_testCopyManageWordingChanged(); // What this copy changed.
$readFailed      = false; // Whether any list could not be read.
$knownKeys       = []; // Kind => keys that match a live row (settings in lower case, the rest as live spells them).

foreach ($rowLists as $columnKind => $rows) // Each list.
{
    $knownKeys[$columnKind] = []; // None yet.

    if ($rows === false) // Not read.
    {
        $readFailed = true; // Say so below.
        continue; // Next.
    }

    foreach ($rows as $row) // Each row.
    {
        $knownKeys[$columnKind][$row['key']] = true; // Matches live, spelled as live spells it.
    }
}

$knownKeys['setting'] = []; // The settings' keys.

if ($settingsList === false) // Not read.
{
    $readFailed = true; // Say so below.
}
else // Read.
{
    foreach ($settingsList['rows'] as $row) // Each listed setting.
    {
        if ($row['shared']) // The same in every copy (D-112): a row kept for it changes nothing.
        {
            continue; // Not in use.
        }

        $knownKeys['setting']['system|' . strtolower($row['settingID'])]  = true; // Its System row.
        $knownKeys['setting']['default|' . strtolower($row['settingID'])] = true; // Its Default row.
    }
}

$knownKeys['wording'] = []; // The wording keys in use.

if ($wordingChanged === false || $wordingFound === false || $languages === false) // Not read.
{
    $readFailed = true; // Say so below.
}
else // Read.
{
    foreach ($wordingChanged as $row) // Each changed row.
    {
        if ($row['used']) // In a language live knows.
        {
            $knownKeys['wording'][$row['key']] = true; // In use.
        }
    }
}

// The rows this copy keeps that change nothing: damaged, or matching no live row.
$unusedRows = []; // Kind => list of [key, damaged].

foreach ($state['rows'] as $stateKind => $stateRows) // Each kind this copy keeps.
{
    foreach ($stateRows as $stateKey => $stateColumns) // Each row.
    {
        $match = (string) $stateKey; // Matched as spelled.

        if ($stateKind === 'setting') // Settings match capitals aside.
        {
            $match = strtolower($match); // So.
        }

        if ($stateColumns !== null && isset($knownKeys[$stateKind][$match])) // Readable and in use.
        {
            continue; // Not listed here.
        }

        if ($stateColumns !== null && $stateKind === 'wording' && in_array(null, $stateRows, true)) // Good wording while another wording row is damaged.
        {
            continue; // Not checked against live until the damaged row is gone; only the damaged one is listed.
        }

        if ($stateColumns !== null && !isset($knownKeys[$stateKind])) // A kind the page does not know.
        {
            $unusedRows[$stateKind][] = ['key' => (string) $stateKey, 'damaged' => false]; // Listed.
            continue; // Next.
        }

        $unusedRows[$stateKind][] = ['key' => (string) $stateKey, 'damaged' => ($stateColumns === null)]; // Listed, with why.
    }
}

// How many rows of each kind this copy keeps.
$keptCounts = []; // Kind => count.

foreach ($kinds as $countKind) // Each kind.
{
    $keptCounts[$countKind] = 0; // None unless kept.

    if (isset($state['rows'][$countKind])) // Some kept.
    {
        $keptCounts[$countKind] = count($state['rows'][$countKind]); // How many.
    }
}

/*
 * The parts below print one row's forms. They are written once, as closures,
 * because six sections use them. Each prints escaped HTML only.
 */

// The "follow live" button for one row.
$followForm = static function (string $formKind, string $formKey, string $buttonWords) use ($formAction, $removeLock): void
{
    ?>
    <form action="<?php echo g2ml_sanitiseOutput($formAction); // This page, as viewed. ?>" method="POST" class="d-inline">
        <fieldset class="d-inline"<?php echo $removeLock; // Fixed words. ?>>
            <?php echo g2ml_csrfField(g2ml_testCopyManageFormName('follow', $formKind, $formKey)); // This row's token. ?>
            <input type="hidden" name="action" value="follow">
            <input type="hidden" name="kind" value="<?php echo g2ml_sanitiseOutput($formKind); // The kind. ?>">
            <input type="hidden" name="key" value="<?php echo g2ml_sanitiseOutput($formKey); // The row. ?>">
            <button type="submit" class="btn btn-sm btn-outline-secondary"><?php echo g2ml_sanitiseOutput($buttonWords); // The words. ?><span class="visually-hidden"><?php echo g2ml_sanitiseOutput(': ' . $formKey); // Which row, for screen readers. ?></span></button>
        </fieldset>
    </form>
    <?php
};

// The "edit" link for one row.
$editLink = static function (string $linkKind, string $linkKey) use ($viewQuery): void
{
    $query         = $viewQuery; // The page as viewed.
    $query['edit'] = $linkKind; // Which kind.
    $query['key']  = $linkKey; // Which row.
    ?>
    <a class="btn btn-sm btn-outline-primary" href="<?php echo g2ml_sanitiseOutput(g2ml_testCopyManagePageURL($query) . '#tc-edit'); // Opens the form. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.edit', 'Edit')); // The words. ?><span class="visually-hidden"><?php echo g2ml_sanitiseOutput(': ' . $linkKey); // Which row, for screen readers. ?></span></a>
    <?php
};

// The rows this copy keeps that change nothing, for one kind.
$unusedList = static function (string $listKind) use ($unusedRows, $followForm): void
{
    if (!isset($unusedRows[$listKind]) || count($unusedRows[$listKind]) === 0) // None.
    {
        return; // Nothing to print.
    }
    ?>
    <div class="alert alert-warning mt-3" role="note">
        <h3 class="h6"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.unused_heading', 'Rows that change nothing')); // The heading. ?></h3>
        <p class="small"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.unused_text', 'This test site keeps these rows, but they cannot be read or match nothing on live, so live values are used instead. Remove them here.')); // What they are. ?></p>
        <ul class="list-unstyled mb-0">
            <?php foreach ($unusedRows[$listKind] as $unused) { // Each row. ?>
            <li class="mb-2">
                <code class="text-break"><?php echo g2ml_sanitiseOutput($unused['key']); // Its key. ?></code>
                <?php if ($unused['damaged']) { // Cannot be read. ?>
                <strong class="text-danger"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.unused_damaged', 'cannot be read')); // Why. ?></strong>
                <?php } else { // Matches nothing. ?>
                <span><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.unused_no_match', 'matches nothing on live, or is not allowed')); // Why. ?></span>
                <?php } // End of why. ?>
                <?php $followForm($listKind, $unused['key'], g2ml_words('test_copy_manage.remove', 'Remove')); // Its button. ?>
            </li>
            <?php } // End of the rows. ?>
        </ul>
    </div>
    <?php
};

// The "put this kind back" form, for one kind.
$resetKindForm = static function (string $resetKind) use ($formAction, $removeLock, $keptCounts): void
{
    if ($keptCounts[$resetKind] === 0) // Nothing kept.
    {
        return; // Nothing to reset.
    }

    $kindWords = g2ml_testCopyManageKindLabel($resetKind); // The kind's name.
    ?>
    <form action="<?php echo g2ml_sanitiseOutput($formAction); // This page, as viewed. ?>" method="POST" class="border rounded p-3 mb-3">
        <fieldset<?php echo $removeLock; // Fixed words. ?>>
            <legend class="h6"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.reset_kind_heading', 'Put all {kind} back to live', ['kind' => $kindWords])); // The heading. ?></legend>
            <?php echo g2ml_csrfField(g2ml_testCopyManageFormName('reset_kind', $resetKind, '')); // This form's token. ?>
            <input type="hidden" name="action" value="reset_kind">
            <input type="hidden" name="kind" value="<?php echo g2ml_sanitiseOutput($resetKind); // The kind. ?>">
            <div class="form-check mb-2">
                <input type="checkbox" class="form-check-input" id="tc-reset-<?php echo g2ml_sanitiseOutput($resetKind); // Fixed words. ?>" name="understood" value="1" required>
                <label class="form-check-label" for="tc-reset-<?php echo g2ml_sanitiseOutput($resetKind); // Fixed words. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.reset_kind_confirm', 'I understand that all {count} of this test site\'s own {kind} rows will be removed.', ['count' => (string) $keptCounts[$resetKind], 'kind' => $kindWords])); // The tick. ?></label>
            </div>
            <button type="submit" class="btn btn-sm btn-outline-danger"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.reset_kind_button', 'Put {kind} back to live', ['kind' => $kindWords])); // Do it. ?></button>
        </fieldset>
    </form>
    <?php
};

// One box of the edit form.
$fieldBox = static function (string $column, string $type, string $value, bool $invalid): void
{
    $id        = 'tc-field-' . $column; // The box's id.
    $invalidAt = ''; // Extra attributes when at fault.
    $boxClass  = 'form-control'; // The box's look.

    if ($invalid) // This box is at fault.
    {
        $invalidAt = ' aria-invalid="true" aria-describedby="tc-error"'; // Marked for screen readers.
        $boxClass .= ' is-invalid'; // Marked to the eye.
    }
    ?>
    <div class="mb-3">
        <label for="<?php echo g2ml_sanitiseOutput($id); // Fixed words. ?>" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageColumnLabel($column)); // The label. ?> <code class="small text-body-secondary"><?php echo g2ml_sanitiseOutput($column); // The column's own name. ?></code></label>
        <?php if (str_starts_with($type, 'flag')) { // A switch: a list to choose from. ?>
        <select class="form-select<?php if ($invalid) { echo ' is-invalid'; } // Marked. ?>" id="<?php echo g2ml_sanitiseOutput($id); // Fixed words. ?>" name="tc_value[<?php echo g2ml_sanitiseOutput($column); // Fixed words. ?>]"<?php echo $invalidAt; // Fixed words. ?>>
            <?php if ($type === 'flag_or_none') { // "Not set" is allowed. ?>
            <option value=""<?php if ($value === '') { echo ' selected'; } // Chosen. ?>><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.value_not_set', 'Not set')); // The words. ?></option>
            <?php } // End of "not set". ?>
            <option value="1"<?php if ($value === '1') { echo ' selected'; } // Chosen. ?>><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.value_yes', 'Yes')); // The words. ?></option>
            <option value="0"<?php if ($value === '0') { echo ' selected'; } // Chosen. ?>><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.value_no', 'No')); // The words. ?></option>
        </select>
        <?php } elseif (in_array($column, G2ML_TEST_COPY_MANAGE_LONG_COLUMNS, true) || $column === 'translationValue') { // Long text: a large box. ?>
        <textarea class="<?php echo $boxClass; // Fixed words. ?> font-monospace" id="<?php echo g2ml_sanitiseOutput($id); // Fixed words. ?>" name="tc_value[<?php echo g2ml_sanitiseOutput($column); // Fixed words. ?>]" rows="8" spellcheck="false"<?php echo $invalidAt; // Fixed words. ?>><?php echo g2ml_sanitiseOutput($value); // Escaped. ?></textarea>
        <?php } else { // A one-line box. ?>
        <input type="text" class="<?php echo $boxClass; // Fixed words. ?>" id="<?php echo g2ml_sanitiseOutput($id); // Fixed words. ?>" name="tc_value[<?php echo g2ml_sanitiseOutput($column); // Fixed words. ?>]" value="<?php echo g2ml_sanitiseOutput($value); // Escaped. ?>"<?php if (str_starts_with($type, 'number')) { echo ' inputmode="numeric"'; } // Numbers. ?> autocomplete="off"<?php echo $invalidAt; // Fixed words. ?>>
        <?php } // End of the box. ?>
    </div>
    <?php
};

// The text a box starts with: what was typed, else this copy's value.
$boxValue = static function (string $column, string $type, mixed $copyValue) use (&$typedValues): string
{
    if (is_array($typedValues) && isset($typedValues[$column]) && is_string($typedValues[$column])) // Typed before a refusal.
    {
        return $typedValues[$column]; // As typed.
    }

    if ($copyValue === null) // None.
    {
        return ''; // An empty box.
    }

    if (str_starts_with($type, 'flag')) // A switch.
    {
        if ((int) $copyValue === 1) // Yes.
        {
            return '1'; // Its value.
        }

        return '0'; // No.
    }

    return (string) $copyValue; // As text.
};

// The start and end of an edit form.
$editFormOpen = static function (string $formKind, string $formKey, string $heading, string $formActionName) use ($formAction, $saveLock): void
{
    ?>
    <form action="<?php echo g2ml_sanitiseOutput($formAction); // This page, as viewed. ?>" method="POST" id="tc-edit" class="card shadow-sm mb-3" novalidate>
        <fieldset class="card-body"<?php echo $saveLock; // Fixed words. ?>>
            <legend class="h5"><?php echo g2ml_sanitiseOutput($heading); // What is being changed. ?></legend>
            <?php if ($formActionName === 'add_wording') { // The add form has one token for the page. ?>
            <?php echo g2ml_csrfField(g2ml_testCopyManageFormName('add_wording', '', '')); // Its token. ?>
            <?php } else { // A row's own form. ?>
            <?php echo g2ml_csrfField(g2ml_testCopyManageFormName('save', $formKind, $formKey)); // This row's token. ?>
            <?php } // End of the token. ?>
            <input type="hidden" name="action" value="<?php echo g2ml_sanitiseOutput($formActionName); // Fixed words. ?>">
            <input type="hidden" name="kind" value="<?php echo g2ml_sanitiseOutput($formKind); // The kind. ?>">
            <input type="hidden" name="key" value="<?php echo g2ml_sanitiseOutput($formKey); // The row. ?>">
            <p class="small text-body-secondary"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.edit_help', 'Only what differs from live is kept. Saving live\'s values again makes this row follow live.')); // How saving works. ?></p>
    <?php
};

$editFormClose = static function () use ($formAction): void
{
    ?>
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.save', 'Save')); // Do it. ?></button>
                <a class="btn btn-outline-secondary" href="<?php echo g2ml_sanitiseOutput($formAction); // The list. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.cancel', 'Cancel')); // Close the form. ?></a>
            </div>
        </fieldset>
    </form>
    <?php
};

// The sections' order and ids.
$sectionIDs = ['setting' => 'tc-setting', 'wording' => 'tc-wording', 'plan' => 'tc-plan', 'feature' => 'tc-feature', 'plan_feature' => 'tc-plan-feature', 'linkspage_design' => 'tc-design']; // Kind => id.
?>

<section class="py-4" aria-labelledby="staff-test-copy-heading">
    <div class="container">
        <h1 id="staff-test-copy-heading" class="h2 mb-2">
            <i class="fas fa-vial me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <p class="lead mb-2"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.this_copy', 'This is the {copy} test site.', ['copy' => $copyLabel])); // Which test site. ?></p>
        <p class="text-body-secondary mb-2"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.intro', 'Staff only. The test sites share the live database. Each keeps its own values only for what has been changed on it; everything else follows live. Changes here affect only this test site, never live or the other test sites, and each one is recorded in the activity log.')); // What the page is. ?></p>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.stricter', 'Pages show this test site\'s own values. When something is created or switched on here, the stricter of this test site\'s limit and the live one applies, so a test site can never go past a live limit.')); // D-086. ?></p>

        <?php if ($actionSuccess !== '') { // A change was made. ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($actionSuccess); // Which. ?></div>
        <?php if (isset($outcome['logged']) && $outcome['logged'] !== true) { // Not recorded. ?>
        <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.warning_not_logged', 'The change was made, but it could not be written to the activity log. Tell whoever looks after the server.')); // Say so. ?></div>
        <?php } // End of the log warning. ?>
        <?php } // End of success. ?>
        <?php if ($actionError !== '') { // Nothing was changed. ?>
        <div class="alert alert-danger" role="alert" id="tc-error"><?php echo g2ml_sanitiseOutput($actionError); // Why. ?></div>
        <?php } // End of the error. ?>

        <?php if (!$state['tableAnswers']) { // The table cannot be reached at all. ?>
        <div class="alert alert-danger border-danger" role="alert"><strong><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.warning_heading', 'Warning:')); // Not by colour alone. ?></strong> <?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.warning_unreachable', 'This test site cannot reach its own values, so live values are shown everywhere and nothing can be changed here. Check that migration 053 has been applied.')); // What it means. ?></div>
        <?php } elseif (!$state['readable']) { // Some rows are damaged. ?>
        <div class="alert alert-danger border-danger" role="alert"><strong><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.warning_heading', 'Warning:')); // Not by colour alone. ?></strong> <?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.warning_damaged', 'This test site cannot read some of its own values, so live values are shown for that kind and saving is switched off. Remove the rows marked "cannot be read" below to fix it.')); // What it means. ?></div>
        <?php } // End of the warnings. ?>
        <?php if ($readFailed) { // A list could not be read from live. ?>
        <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.warning_read_failed', 'Some live values could not be read just now, so a list below may be missing. Reload the page to try again.')); // Say so. ?></div>
        <?php } // End of the read warning. ?>

        <nav class="mb-3" aria-label="<?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.view_label', 'What to show')); // The group's name. ?>">
            <ul class="nav nav-pills">
                <?php foreach (['all' => g2ml_words('test_copy_manage.view_all', 'Everything'), 'changed' => g2ml_words('test_copy_manage.view_changed', 'Only what this test site has changed')] as $viewName => $viewWords) { // The two views. ?>
                <?php
                $viewLink         = $viewQuery; // The page as viewed.
                $viewLink['view'] = ''; // Everything.

                if ($viewName === 'changed') // Changed only.
                {
                    $viewLink['view'] = 'changed'; // So.
                }
                ?>
                <li class="nav-item"><a class="nav-link<?php if ($view === $viewName) { echo ' active'; } // The one shown. ?>" href="<?php echo g2ml_sanitiseOutput(g2ml_testCopyManagePageURL($viewLink)); // Its address. ?>"<?php if ($view === $viewName) { echo ' aria-current="page"'; } // Said to screen readers. ?>><?php echo g2ml_sanitiseOutput($viewWords); // Its name. ?></a></li>
                <?php } // End of the views. ?>
            </ul>
        </nav>

        <nav class="mb-4" aria-label="<?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.contents_label', 'Kinds of values')); // The list's name. ?>">
            <ul class="list-inline mb-0">
                <?php foreach ($sectionIDs as $linkKind => $sectionID) { // One link per kind. ?>
                <li class="list-inline-item"><a href="#<?php echo $sectionID; // Fixed words. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.contents_item', '{kind} ({count} changed)', ['kind' => g2ml_testCopyManageKindLabel($linkKind), 'count' => (string) $keptCounts[$linkKind]])); // Its name and count. ?></a></li>
                <?php } // End of the links. ?>
            </ul>
        </nav>

        <?php // ===================== Settings ===================== ?>
        <section class="mb-5" id="tc-setting" aria-labelledby="tc-setting-heading">
            <h2 id="tc-setting-heading" class="h4"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageKindLabel('setting')); // The heading. ?></h2>
            <?php
            $hiddenCount = '0'; // How many settings are left out.

            if ($settingsList !== false) // Read.
            {
                $hiddenCount = (string) $settingsList['hidden']; // Counted.
            }
            ?>
            <p class="text-body-secondary"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.setting_intro', 'Site-wide settings. Shared settings are the same on every site because they decide what goes into records the live site trusts (timed jobs, keeping and erasing data, privacy, security, sign-in, organisations, compliance, the anti-robot check, short code length and characters, adult-content domains, the Terms version and QR scan tagging): they are listed with live\'s value and can only be changed on the live site. Secret settings are not listed: {count} left out.', ['count' => $hiddenCount])); // What is listed. ?></p>
            <?php $resetKindForm('setting'); // Put them all back. ?>
            <?php
            $editSetting = null; // The setting whose form is open.

            if ($editKind === 'setting' && $settingsList !== false) // A setting's form is asked for.
            {
                foreach ($settingsList['rows'] as $settingRow) // Find it.
                {
                    if (!$settingRow['shared'] && (strcasecmp($settingRow['key'], $editKey) === 0 || strcasecmp($settingRow['settingID'], $editKey) === 0)) // This one, if it may be changed.
                    {
                        $editSetting = $settingRow; // Found.
                    }
                }
            }
            ?>
            <?php if ($editSetting !== null) { // Its edit form. ?>
            <?php
            $editFormOpen('setting', $editSetting['key'], g2ml_words('test_copy_manage.edit_heading', 'Change {item}', ['item' => $editSetting['settingID']]), 'save'); // The start.
            $settingTyped = ''; // The box's text.

            if (is_array($typedValues) && isset($typedValues['settingValue']) && is_string($typedValues['settingValue'])) // Typed before a refusal.
            {
                $settingTyped = $typedValues['settingValue']; // As typed.
            }
            elseif ($editSetting['copy'] !== null && $editSetting['dataType'] === 'boolean') // A switch.
            {
                $settingTyped = '0'; // Off unless on.

                if (_g2ml_castSettingValue($editSetting['copy'], 'boolean') === true) // On.
                {
                    $settingTyped = '1'; // So.
                }
            }
            elseif ($editSetting['copy'] !== null) // Any other value.
            {
                $settingTyped = $editSetting['copy']; // As this copy has it.
            }

            $settingInvalid   = ''; // Extra attributes when at fault.
            $settingDescribed = 'tc-setting-help'; // What describes the box.

            if ($actionError !== '') // An error is shown above.
            {
                $settingDescribed .= ' tc-error'; // Read it with the box.
            }

            if ($errorColumn === 'settingValue') // At fault.
            {
                $settingInvalid = ' aria-invalid="true"'; // Marked.
            }
            ?>
            <p class="mb-2"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.live_value_is', 'Live value: {value}', ['value' => g2ml_testCopyManageCellText('text', 'settingValue', $editSetting['live'])])); // Live's value. ?></p>
            <div class="mb-3">
                <label for="tc-field-settingValue" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageColumnLabel('settingValue')); // The label. ?></label>
                <?php if ($editSetting['dataType'] === 'boolean') { // On or off. ?>
                <select class="form-select" id="tc-field-settingValue" name="tc_value[settingValue]" aria-describedby="<?php echo $settingDescribed; // Fixed words. ?>"<?php echo $settingInvalid; // Fixed words. ?>>
                    <option value="1"<?php if ($settingTyped === '1') { echo ' selected'; } // Chosen. ?>><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.value_on', 'On')); // The words. ?></option>
                    <option value="0"<?php if ($settingTyped !== '1') { echo ' selected'; } // Chosen. ?>><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.value_off', 'Off')); // The words. ?></option>
                </select>
                <?php } elseif ($editSetting['dataType'] === 'json' || mb_strlen($settingTyped, 'UTF-8') > 80) { // Long text. ?>
                <textarea class="form-control font-monospace" id="tc-field-settingValue" name="tc_value[settingValue]" rows="6" spellcheck="false" aria-describedby="<?php echo $settingDescribed; // Fixed words. ?>"<?php echo $settingInvalid; // Fixed words. ?>><?php echo g2ml_sanitiseOutput($settingTyped); // Escaped. ?></textarea>
                <?php } else { // One line. ?>
                <input type="text" class="form-control" id="tc-field-settingValue" name="tc_value[settingValue]" value="<?php echo g2ml_sanitiseOutput($settingTyped); // Escaped. ?>" autocomplete="off" aria-describedby="<?php echo $settingDescribed; // Fixed words. ?>"<?php echo $settingInvalid; // Fixed words. ?>>
                <?php } // End of the box. ?>
                <div id="tc-setting-help" class="form-text">
                    <?php echo g2ml_sanitiseOutput(g2ml_testCopyManageSettingTypeWords($editSetting['dataType'])); // What it accepts. ?>
                    <?php if ($editSetting['allowed'] !== null && trim((string) $editSetting['allowed']) !== '') { // Live lists the values. ?>
                    <?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.allowed_values', 'Allowed values: {values}', ['values' => implode(', ', array_map('trim', preg_split('/\R/', (string) $editSetting['allowed'])))])); // Which. ?>
                    <?php } // End of the allowed values. ?>
                    <?php echo g2ml_sanitiseOutput($editSetting['description']); // What it is for. ?>
                </div>
            </div>
            <?php $editFormClose(); // The end. ?>
            <?php } // End of the edit form. ?>

            <?php if ($settingsList === false) { // Not read. ?>
            <p class="text-danger"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.list_unreadable', 'This list could not be read.')); // Say so. ?></p>
            <?php } else { // The table. ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <caption class="visually-hidden"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageKindLabel('setting')); // The table's name. ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_item', 'Item')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_live', 'Live value')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_copy', 'This test site\'s value')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_actions', 'Actions')); // The heading. ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($settingsList['rows'] as $settingRow) { // Each setting. ?>
                        <?php if ($view === 'changed' && !$settingRow['changed']) { continue; } // Changed rows only. ?>
                        <tr>
                            <th scope="row"><code class="text-break"><?php echo g2ml_sanitiseOutput($settingRow['settingID']); // Its name. ?></code></th>
                            <td class="text-break"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageCellText('text', 'settingValue', $settingRow['live'])); // Live's value. ?></td>
                            <?php if ($settingRow['shared']) { // The same on every site (D-112). ?>
                            <td class="text-break"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.shared_value', 'Live only: the same on every site')); // Say so. ?></td>
                            <td><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.shared_action', 'Change it on the live site')); // Where. ?></td>
                            <?php } else { // This copy may keep its own. ?>
                            <td class="text-break"><?php if ($settingRow['changed']) { echo '<strong>' . g2ml_sanitiseOutput(g2ml_testCopyManageCellText('text', 'settingValue', $settingRow['copy'])) . '</strong>'; } else { echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.same_as_live', 'Same as live')); } // This copy's value, or "same". ?></td>
                            <td class="text-nowrap"><?php $editLink('setting', $settingRow['key']); // Edit. ?> <?php if ($settingRow['changed']) { $followForm('setting', $settingRow['key'], g2ml_words('test_copy_manage.follow_live', 'Follow live')); } // Back to live. ?></td>
                            <?php } // End of the copy's value. ?>
                        </tr>
                        <?php } // End of the settings. ?>
                    </tbody>
                </table>
            </div>
            <?php } // End of the table. ?>
            <?php $unusedList('setting'); // Rows that change nothing. ?>
        </section>

        <?php // ===================== Wording ===================== ?>
        <section class="mb-5" id="tc-wording" aria-labelledby="tc-wording-heading">
            <h2 id="tc-wording-heading" class="h4"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageKindLabel('wording')); // The heading. ?></h2>
            <p class="text-body-secondary"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_intro', 'The words the pages show, by language. Search for part of a key to find live\'s words. Words for a key live does not have can be added in a language live knows.')); // What is listed. ?></p>
            <?php $resetKindForm('wording'); // Put them all back. ?>
            <?php
            $editWording = null; // The wording whose form is open.

            if ($editKind === 'wording' && $editKey !== '' && $addTyped === null) // Asked for, and not the add form's refusal.
            {
                $editWording = g2ml_testCopyManageWordingRow($editKey); // Looked up.
            }
            ?>
            <?php if (is_array($editWording)) { // Its edit form. ?>
            <?php
            $editFormOpen('wording', $editWording['key'], g2ml_words('test_copy_manage.edit_heading', 'Change {item}', ['item' => $editWording['key']]), 'save'); // The start.
            $liveWordsText = g2ml_words('test_copy_manage.wording_not_on_live', 'Live has no words for this key.'); // Unless live has some.

            if ($editWording['live'] !== null) // Live has words.
            {
                $liveWordsText = g2ml_words('test_copy_manage.live_value_is', 'Live value: {value}', ['value' => g2ml_testCopyManageCellText('text', 'translationValue', $editWording['live'])]); // Them.
            }
            ?>
            <p class="mb-2 text-break"><?php echo g2ml_sanitiseOutput($liveWordsText); // Live's words. ?></p>
            <p class="small text-danger-emphasis" id="tc-wording-warning"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_unfiltered', 'Words saved here are shown on this test site exactly as typed, and many pages print them as HTML without filtering: markup and scripts in them run in visitors\' browsers. Type only text or markup you trust.')); // The same warning as for designs. ?></p>
            <?php $fieldBox('translationValue', 'text', $boxValue('translationValue', 'text', $editWording['copy']), $errorColumn === 'translationValue'); // The box. ?>
            <?php $editFormClose(); // The end. ?>
            <?php } // End of the edit form. ?>

            <?php if (is_array($wordingChanged) && count($wordingChanged) > 0) { // What this copy changed. ?>
            <h3 class="h6"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_changed_heading', 'Wording this test site has changed')); // The heading. ?></h3>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <caption class="visually-hidden"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_changed_heading', 'Wording this test site has changed')); // The table's name. ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_item', 'Item')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_live', 'Live value')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_copy', 'This test site\'s value')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_actions', 'Actions')); // The heading. ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($wordingChanged as $wordingRow) { // Each changed key. ?>
                        <?php if (!$wordingRow['used']) { continue; } // Listed with the rows that change nothing. ?>
                        <tr>
                            <th scope="row"><code class="text-break"><?php echo g2ml_sanitiseOutput($wordingRow['key']); // Its key. ?></code></th>
                            <td class="text-break"><?php if ($wordingRow['live'] === null) { echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_new', 'None: a key live does not have')); } else { echo g2ml_sanitiseOutput(g2ml_testCopyManageCellText('text', 'translationValue', $wordingRow['live'])); } // Live's words. ?></td>
                            <td class="text-break"><strong><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageCellText('text', 'translationValue', $wordingRow['copy'])); // This copy's words. ?></strong></td>
                            <td class="text-nowrap"><?php $editLink('wording', $wordingRow['key']); // Edit. ?> <?php $followForm('wording', $wordingRow['key'], g2ml_words('test_copy_manage.follow_live', 'Follow live')); // Back to live. ?></td>
                        </tr>
                        <?php } // End of the keys. ?>
                    </tbody>
                </table>
            </div>
            <?php } // End of the changed list. ?>

            <?php if ($view === 'all' && is_array($languages)) { // The search, in the full view. ?>
            <form action="/staff/test-copy" method="GET" class="row g-2 align-items-end mb-3" role="search">
                <div class="col-sm-4">
                    <label for="tc-wording-locale" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_language', 'Language')); // The label. ?></label>
                    <select class="form-select" id="tc-wording-locale" name="wl">
                        <?php foreach ($languages as $language) { // Each language. ?>
                        <option value="<?php echo g2ml_sanitiseOutput((string) $language['localeCode']); // Its code. ?>"<?php if (strcasecmp((string) $language['localeCode'], $wordingLocale) === 0) { echo ' selected'; } // Chosen. ?>><?php echo g2ml_sanitiseOutput($language['languageName'] . ' (' . $language['localeCode'] . ')'); // Its name. ?></option>
                        <?php } // End of the languages. ?>
                    </select>
                </div>
                <div class="col-sm-5">
                    <label for="tc-wording-search" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_search', 'Part of the key')); // The label. ?></label>
                    <input type="search" class="form-control" id="tc-wording-search" name="wq" value="<?php echo g2ml_sanitiseOutput($wordingSearch); // Escaped. ?>" maxlength="255" autocomplete="off">
                </div>
                <div class="col-sm-3">
                    <button type="submit" class="btn btn-outline-primary w-100"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_search_button', 'Search')); // Do it. ?></button>
                </div>
            </form>

            <?php if ($wordingFound === false) { // Not read. ?>
            <p class="text-danger"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.list_unreadable', 'This list could not be read.')); // Say so. ?></p>
            <?php } else { // The results. ?>
            <p class="small" role="status"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_found', 'Page {page} of {pages}: {total} keys found.', ['page' => (string) $wordingFound['page'], 'pages' => (string) $wordingFound['pages'], 'total' => (string) $wordingFound['total']])); // How many. ?></p>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <caption class="visually-hidden"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageKindLabel('wording')); // The table's name. ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_item', 'Item')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_live', 'Live value')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_copy', 'This test site\'s value')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_actions', 'Actions')); // The heading. ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($wordingFound['rows'] as $wordingRow) { // Each key on this page. ?>
                        <tr>
                            <th scope="row"><code class="text-break"><?php echo g2ml_sanitiseOutput($wordingRow['key']); // Its key. ?></code></th>
                            <td class="text-break"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageCellText('text', 'translationValue', $wordingRow['live'])); // Live's words. ?></td>
                            <td class="text-break"><?php if ($wordingRow['changed']) { echo '<strong>' . g2ml_sanitiseOutput(g2ml_testCopyManageCellText('text', 'translationValue', $wordingRow['copy'])) . '</strong>'; } else { echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.same_as_live', 'Same as live')); } // This copy's words, or "same". ?></td>
                            <td class="text-nowrap"><?php $editLink('wording', $wordingRow['key']); // Edit. ?> <?php if ($wordingRow['changed']) { $followForm('wording', $wordingRow['key'], g2ml_words('test_copy_manage.follow_live', 'Follow live')); } // Back to live. ?></td>
                        </tr>
                        <?php } // End of the keys. ?>
                    </tbody>
                </table>
            </div>
            <?php if ($wordingFound['pages'] > 1) { // More than one page. ?>
            <nav aria-label="<?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_pages', 'Wording pages')); // The list's name. ?>">
                <ul class="pagination pagination-sm">
                    <?php if ($wordingFound['page'] > 1) { // A page before. ?>
                    <?php
                    $pageLink       = $viewQuery; // The page as viewed.
                    $pageLink['wl'] = $wordingLocale; // The language searched.
                    $pageLink['wp'] = (string) ($wordingFound['page'] - 1); // The page number.
                    ?>
                    <li class="page-item"><a class="page-link" href="<?php echo g2ml_sanitiseOutput(g2ml_testCopyManagePageURL($pageLink) . '#tc-wording'); // Its address. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.previous_page', 'Previous page')); // The words. ?></a></li>
                    <?php } // End of the page before. ?>
                    <?php if ($wordingFound['page'] < $wordingFound['pages']) { // A page after. ?>
                    <?php
                    $pageLink       = $viewQuery; // The page as viewed.
                    $pageLink['wl'] = $wordingLocale; // The language searched.
                    $pageLink['wp'] = (string) ($wordingFound['page'] + 1); // The page number.
                    ?>
                    <li class="page-item"><a class="page-link" href="<?php echo g2ml_sanitiseOutput(g2ml_testCopyManagePageURL($pageLink) . '#tc-wording'); // Its address. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.next_page', 'Next page')); // The words. ?></a></li>
                    <?php } // End of the page after. ?>
                </ul>
            </nav>
            <?php } // End of the pages. ?>
            <?php } // End of the results. ?>

            <?php
            $addLocale = $wordingLocale; // The language searched, unless typed.
            $addKey    = ''; // Empty, unless typed.
            $addWords  = ''; // Empty, unless typed.

            if (is_array($addTyped)) // Refused: put back what was typed.
            {
                $addLocale = $addTyped['wording_locale']; // The language.
                $addKey    = $addTyped['wording_key']; // The key.

                if (is_array($typedValues) && isset($typedValues['translationValue']) && is_string($typedValues['translationValue'])) // The words.
                {
                    $addWords = $typedValues['translationValue']; // As typed.
                }
            }
            ?>
            <form action="<?php echo g2ml_sanitiseOutput($formAction); // This page, as viewed. ?>" method="POST" class="border rounded p-3 mb-3" novalidate>
                <fieldset<?php echo $saveLock; // Fixed words. ?>>
                    <legend class="h6"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_add_heading', 'Add words for a key live does not have')); // The heading. ?></legend>
                    <?php echo g2ml_csrfField(g2ml_testCopyManageFormName('add_wording', '', '')); // This form's token. ?>
                    <input type="hidden" name="action" value="add_wording">
                    <div class="row g-2">
                        <div class="col-sm-4">
                            <label for="tc-add-locale" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_language', 'Language')); // The label. ?></label>
                            <select class="form-select" id="tc-add-locale" name="wording_locale">
                                <?php foreach ($languages as $language) { // Each language. ?>
                                <option value="<?php echo g2ml_sanitiseOutput((string) $language['localeCode']); // Its code. ?>"<?php if (strcasecmp((string) $language['localeCode'], $addLocale) === 0) { echo ' selected'; } // Chosen. ?>><?php echo g2ml_sanitiseOutput($language['languageName'] . ' (' . $language['localeCode'] . ')'); // Its name. ?></option>
                                <?php } // End of the languages. ?>
                            </select>
                        </div>
                        <div class="col-sm-8">
                            <label for="tc-add-key" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_key', 'Key')); // The label. ?></label>
                            <input type="text" class="form-control font-monospace" id="tc-add-key" name="wording_key" value="<?php echo g2ml_sanitiseOutput($addKey); // Escaped. ?>" maxlength="240" autocomplete="off" spellcheck="false" aria-describedby="tc-add-key-help">
                            <div id="tc-add-key-help" class="form-text"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_key_help', 'Letters, digits, dots, hyphens and underscores, as the code spells it.')); // What it may hold. ?></div>
                        </div>
                    </div>
                    <p class="small text-danger-emphasis" id="tc-add-warning"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_unfiltered', 'Words saved here are shown on this test site exactly as typed, and many pages print them as HTML without filtering: markup and scripts in them run in visitors\' browsers. Type only text or markup you trust.')); // The same warning as for designs. ?></p>
                    <div class="mb-3 mt-2">
                        <label for="tc-add-words" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageColumnLabel('translationValue')); // The label. ?></label>
                        <textarea class="form-control" id="tc-add-words" name="tc_value[translationValue]" rows="3" aria-describedby="tc-add-warning"><?php echo g2ml_sanitiseOutput($addWords); // Escaped. ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-sm btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.wording_add_button', 'Add the words')); // Do it. ?></button>
                </fieldset>
            </form>
            <?php } // End of the search and add form. ?>
            <?php $unusedList('wording'); // Rows that change nothing. ?>
        </section>

        <?php // ===================== Plans, features, plan values, designs ===================== ?>
        <?php foreach (['plan', 'feature', 'plan_feature', 'linkspage_design'] as $columnKind) { // Each kind with columns. ?>
        <section class="mb-5" id="<?php echo $sectionIDs[$columnKind]; // Fixed words. ?>" aria-labelledby="<?php echo $sectionIDs[$columnKind]; // Fixed words. ?>-heading">
            <h2 id="<?php echo $sectionIDs[$columnKind]; // Fixed words. ?>-heading" class="h4"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageKindLabel($columnKind)); // The heading. ?></h2>
            <p class="text-body-secondary">
            <?php
            if ($columnKind === 'plan') // Plans.
            {
                echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.plan_intro', 'The plans and their limits. A test site can change a plan live has, not add one. Creating something here still obeys the stricter of this test site\'s limit and live\'s.')); // What is listed.
            }
            elseif ($columnKind === 'feature') // Features.
            {
                echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.feature_intro', 'The features plans can include, and their defaults. A test site can change a feature live has, not add one. Creating something here still obeys the stricter of this test site\'s value and live\'s.')); // What is listed.
            }
            elseif ($columnKind === 'plan_feature') // Plan values.
            {
                echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.plan_feature_intro', 'Each plan\'s value for each feature, as live picks it today. A test site may give a plan a value that live has no row for. Creating something here still obeys the stricter of this test site\'s value and live\'s.')); // What is listed.
            }
            else // Designs.
            {
                echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.design_intro', 'The built-in LinksPage designs. The HTML and CSS saved here are used on this test site\'s LinksPages exactly as typed: they are not filtered. Paste only code you trust.')); // What is listed, and the warning.
            }
            ?>
            </p>
            <?php $resetKindForm($columnKind); // Put them all back. ?>
            <?php
            $kindRows = $rowLists[$columnKind]; // The rows, or false.
            $editRow  = null; // The row whose form is open.

            if ($editKind === $columnKind && is_array($kindRows)) // A form is asked for.
            {
                foreach ($kindRows as $kindRow) // Find it.
                {
                    if (strcasecmp($kindRow['key'], $editKey) === 0) // This one.
                    {
                        $editRow = $kindRow; // Found.
                    }
                }
            }
            ?>
            <?php if ($editRow !== null) { // Its edit form. ?>
            <?php $editFormOpen($columnKind, $editRow['key'], g2ml_words('test_copy_manage.edit_heading', 'Change {item}', ['item' => $editRow['label']]), 'save'); // The start. ?>
            <?php if ($columnKind === 'plan_feature') { // Live's value in words. ?>
            <p class="mb-2"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.live_value_is', 'Live value: {value}', ['value' => g2ml_testCopyManagePlanValueText($editRow['live'])])); // Live's value. ?></p>
            <?php } // End of live's value. ?>
            <?php
            $formCopy = $editRow['copy']; // This copy's columns.

            if ($formCopy === null) // Neither has a row.
            {
                $formCopy = ['valueBoolean' => null, 'valueInt' => null, 'valueString' => null, 'valueJSON' => null, 'isUnlimited' => 0]; // A blank row.
            }

            foreach (G2ML_TEST_COPY_COLUMNS[$columnKind] as $column => $type) // Each column.
            {
                $copyValue = null; // None unless the row has it.

                if (array_key_exists($column, $formCopy)) // It has it.
                {
                    $copyValue = $formCopy[$column]; // Its value.
                }

                $fieldBox($column, $type, $boxValue($column, $type, $copyValue), $errorColumn === $column); // The box.
            }
            ?>
            <?php $editFormClose(); // The end. ?>
            <?php } // End of the edit form. ?>

            <?php if ($kindRows === false) { // Not read. ?>
            <p class="text-danger"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.list_unreadable', 'This list could not be read.')); // Say so. ?></p>
            <?php } else { // The table. ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <caption class="visually-hidden"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageKindLabel($columnKind)); // The table's name. ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_item', 'Item')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_live', 'Live value')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_copy', 'This test site\'s value')); // The heading. ?></th>
                            <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.col_actions', 'Actions')); // The heading. ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($kindRows as $kindRow) { // Each row. ?>
                        <?php if ($view === 'changed' && !$kindRow['changed']) { continue; } // Changed rows only. ?>
                        <tr>
                            <th scope="row"><?php echo g2ml_sanitiseOutput($kindRow['label']); // Its name. ?><br><code class="small text-break"><?php echo g2ml_sanitiseOutput($kindRow['key']); // Its key. ?></code></th>
                            <?php if ($columnKind === 'plan_feature') { // One value in words. ?>
                            <td class="text-break"><?php echo g2ml_sanitiseOutput(g2ml_testCopyManagePlanValueText($kindRow['live'])); // Live's value. ?></td>
                            <td class="text-break"><?php if ($kindRow['changed']) { echo '<strong>' . g2ml_sanitiseOutput(g2ml_testCopyManagePlanValueText($kindRow['copy'])) . '</strong>'; } else { echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.same_as_live', 'Same as live')); } // This copy's value, or "same". ?></td>
                            <?php } else { // Several columns. ?>
                            <?php $differing = g2ml_testCopyManageChangedColumns($columnKind, $kindRow['live'], $kindRow['copy']); // What differs. ?>
                            <td class="small">
                                <details>
                                    <summary><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.live_values_summary', 'Live\'s {count} values', ['count' => (string) count(G2ML_TEST_COPY_COLUMNS[$columnKind])])); // The fold. ?></summary>
                                    <ul class="list-unstyled mb-0 text-break">
                                        <?php foreach (G2ML_TEST_COPY_COLUMNS[$columnKind] as $column => $type) { // Each column. ?>
                                        <li><code><?php echo g2ml_sanitiseOutput($column); // Its name. ?></code>: <?php echo g2ml_sanitiseOutput(g2ml_testCopyManageCellText($type, $column, $kindRow['live'][$column])); // Live's value. ?></li>
                                        <?php } // End of the columns. ?>
                                    </ul>
                                </details>
                            </td>
                            <td class="small text-break">
                                <?php if (!$kindRow['changed']) { // Follows live. ?>
                                <?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.same_as_live', 'Same as live')); // Say so. ?>
                                <?php } elseif (count($differing) === 0) { // A row kept, but the same as live. ?>
                                <?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.kept_same', 'Kept, but the same as live')); // Say so. ?>
                                <?php } else { // What differs. ?>
                                <ul class="list-unstyled mb-0">
                                    <?php foreach ($differing as $column) { // Each differing column. ?>
                                    <li><code><?php echo g2ml_sanitiseOutput($column); // Its name. ?></code>: <strong><?php echo g2ml_sanitiseOutput(g2ml_testCopyManageCellText(G2ML_TEST_COPY_COLUMNS[$columnKind][$column], $column, $kindRow['copy'][$column])); // This copy's value. ?></strong></li>
                                    <?php } // End of the columns. ?>
                                </ul>
                                <?php } // End of this copy's values. ?>
                            </td>
                            <?php } // End of the values. ?>
                            <td class="text-nowrap"><?php $editLink($columnKind, $kindRow['key']); // Edit. ?> <?php if ($kindRow['changed']) { $followForm($columnKind, $kindRow['key'], g2ml_words('test_copy_manage.follow_live', 'Follow live')); } // Back to live. ?></td>
                        </tr>
                        <?php } // End of the rows. ?>
                    </tbody>
                </table>
            </div>
            <?php } // End of the table. ?>
            <?php $unusedList($columnKind); // Rows that change nothing. ?>
        </section>
        <?php } // End of the kinds with columns. ?>

        <?php // ===================== The whole test site ===================== ?>
        <section class="mb-4" aria-labelledby="tc-reset-all-heading">
            <h2 id="tc-reset-all-heading" class="h4"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.reset_all_heading', 'Put the whole test site back to live')); // The heading. ?></h2>
            <form action="<?php echo g2ml_sanitiseOutput($formAction); // This page, as viewed. ?>" method="POST" class="border border-danger rounded p-3">
                <fieldset<?php echo $removeLock; // Fixed words. ?>>
                    <legend class="visually-hidden"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.reset_all_heading', 'Put the whole test site back to live')); // The group's name. ?></legend>
                    <?php echo g2ml_csrfField(g2ml_testCopyManageFormName('reset_all', '', '')); // This form's token. ?>
                    <input type="hidden" name="action" value="reset_all">
                    <p id="tc-reset-all-help"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.reset_all_text', 'This removes every value this test site keeps, of every kind, including rows that cannot be read. Live values are then shown everywhere. The other test sites are not touched. Type this test site\'s name, {name}, to confirm.', ['name' => $copyName])); // What it does. ?></p>
                    <div class="mb-3">
                        <label for="tc-reset-all-name" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.reset_all_label', 'Test site name')); // The label. ?></label>
                        <input type="text" class="form-control" id="tc-reset-all-name" name="copy_name" autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="tc-reset-all-help">
                    </div>
                    <button type="submit" class="btn btn-danger"><?php echo g2ml_sanitiseOutput(g2ml_words('test_copy_manage.reset_all_button', 'Put everything back to live')); // Do it. ?></button>
                </fieldset>
            </form>
        </section>
    </div>
</section>
