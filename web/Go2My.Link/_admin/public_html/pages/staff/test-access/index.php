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
 * Go2My.Link — Staff: Who May Use the Test Sites (#357, D-087)
 * ============================================================================
 *
 * GlobalAdmin-only page. Lists, for alpha, beta and release-candidate, the
 * people named for that test copy; adds a person by the e-mail address of
 * their account, and removes one. Global administrators may always use every
 * test copy and need no name here. Every change is written to the activity
 * log. Works without JavaScript.
 *
 * The test copies share the live database (D-029), so a copy that is not the
 * live one only shows the list: every change is refused there, as on the
 * Timed Jobs page (D-058).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #357
 * ============================================================================
 */

// Signed in (the dashboard's front controller checks this too).
requireAuth('User'); // Send away anyone not signed in.

// dirname() six levels up is the web folder.
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'test_gate.php'; // The list's functions.

// The signed-in person's role.
$staffUserRole = 'User'; // Assume the lowest role.

if (isset($_SESSION['user_role'])) // The session holds a role.
{
    $staffUserRole = $_SESSION['user_role']; // Their role.
}

// GlobalAdmin only, refused inside the dashboard's own page with a 403.
// Nothing below this block runs for anyone else.
if (!hasMinimumRole($staffUserRole, 'GlobalAdmin')) // Anyone below GlobalAdmin.
{
    $refusedUID = null; // Unknown until read.

    if (isset($_SESSION['user_uid'])) // The session holds a number.
    {
        $refusedUID = $_SESSION['user_uid']; // Their number.
    }

    logActivity('auth', 'insufficient_role', 403, [ // Record the refusal.
        'userUID' => $refusedUID, // Who.
        'logData' => ['required' => 'GlobalAdmin', 'actual' => $staffUserRole], // What was needed and what they had.
    ]);

    $pageTitle = g2ml_testGateText('test_access.denied_heading', 'Access Denied'); // The tab title.

    g2ml_renderAccessDenied(g2ml_testGateText('test_access.denied_text', 'You do not have permission to see this page.')); // The refusal inside the dashboard.

    return; // Stop here.
}

// People's addresses: never cached.
header('Cache-Control: no-store, private'); // No browser or proxy keeps a copy.
header('Pragma: no-cache'); // The same for old proxies.

$pageTitle = g2ml_testGateText('test_access.title', 'Who may use the test sites'); // The tab title.
$pageDesc  = g2ml_testGateText('test_access.description', 'Staff only: name the people who may use the alpha, beta and release-candidate test sites.'); // The page description.

// Only the live copy may change anything.
$isLiveCopy = g2ml_cleanupAllowed(); // True only on the live copy.

// The names of the copies, as people know them.
$copyLabels = [ // copy => words.
    'alpha' => g2ml_testGateText('test_access.copy_alpha', 'Alpha'), // alpha.go2my.link.
    'beta'  => g2ml_testGateText('test_access.copy_beta', 'Beta'), // beta.go2my.link.
    'rc'    => g2ml_testGateText('test_access.copy_rc', 'Release candidate'), // rc.go2my.link.
];

$actionSuccess = ''; // Notice after a change.
$actionError   = ''; // Notice when something went wrong.

// ============================================================================
// A change asked for
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $csrfToken    = g2ml_postedText('_csrf_token'); // The form's token.
    $postedChange = g2ml_postedText('change'); // 'add' or 'remove'.
    $postedCopy   = g2ml_postedText('copy'); // Which copy.

    // Refused before the form token is looked at, whatever was sent.
    if (!$isLiveCopy) // A test copy.
    {
        http_response_code(403); // This copy does not allow changes.
        $actionError = g2ml_testGateText('test_access.error_test_copy', 'Nothing changed. This is not the live copy of the site, so the list can only be read here. Make changes on the live site.'); // Say why.
    }
    elseif (!isset($copyLabels[$postedCopy]) || ($postedChange !== 'add' && $postedChange !== 'remove')) // Not a known copy or change.
    {
        $actionError = g2ml_testGateText('test_access.error_invalid', 'That change is not known.'); // Say so.
    }
    else
    {
        $currentUser = getCurrentUser(); // The signed-in account.
        $staffUID    = (int) $currentUser['userUID']; // Its number.

        if ($postedChange === 'add') // Add a name.
        {
            $formName = 'test_access_add_' . $postedCopy; // One form per copy.

            if (!g2ml_validateCSRFToken($csrfToken, $formName)) // Old or forged form.
            {
                $actionError = g2ml_testGateText('test_access.error_session', 'Your session has expired. Please try again.'); // Say so.
            }
            else
            {
                $result = g2ml_testAccessGrant($postedCopy, g2ml_postedText('email'), $staffUID); // Add them.

                if ($result === 'added') // Done.
                {
                    $actionSuccess = g2ml_testGateText('test_access.success_added', 'The person was added to {copy}.', ['copy' => $copyLabels[$postedCopy]]); // Say so.
                }
                elseif ($result === 'already') // Nothing to do.
                {
                    $actionSuccess = g2ml_testGateText('test_access.already', 'That person was already named for {copy}.', ['copy' => $copyLabels[$postedCopy]]); // Say so.
                }
                elseif ($result === 'no_account') // Unknown address.
                {
                    $actionError = g2ml_testGateText('test_access.error_no_account', 'No account uses that e-mail address. The person must have an account first.'); // Say so.
                }
                elseif ($result === 'invalid') // Empty or too long.
                {
                    $actionError = g2ml_testGateText('test_access.error_email', 'Type the e-mail address of the person\'s account.'); // Say so.
                }
                else
                {
                    $actionError = g2ml_testGateText('test_access.error_failed', 'The list could not be changed. Check that migration 057 has been applied, then try again.'); // The database refused.
                }
            }
        }
        else
        {
            $postedUID = (int) g2ml_postedText('user_uid'); // Whom to remove.
            $formName  = 'test_access_remove_' . $postedCopy . '_' . $postedUID; // One form per name.

            if (!g2ml_validateCSRFToken($csrfToken, $formName)) // Old or forged form.
            {
                $actionError = g2ml_testGateText('test_access.error_session', 'Your session has expired. Please try again.'); // Say so.
            }
            else
            {
                $result = g2ml_testAccessRevoke($postedCopy, $postedUID, $staffUID); // Remove them.

                if ($result === 'removed') // Done.
                {
                    $actionSuccess = g2ml_testGateText('test_access.success_removed', 'The person was removed from {copy}.', ['copy' => $copyLabels[$postedCopy]]); // Say so.
                }
                elseif ($result === 'not_named') // Nothing to do.
                {
                    $actionSuccess = g2ml_testGateText('test_access.not_named', 'That person was not named for {copy}.', ['copy' => $copyLabels[$postedCopy]]); // Say so.
                }
                else
                {
                    $actionError = g2ml_testGateText('test_access.error_failed', 'The list could not be changed. Check that migration 057 has been applied, then try again.'); // The database refused.
                }
            }
        }
    }
}

$list = g2ml_testAccessList(); // Everyone named, by copy; false when unreadable.
?>

<section class="py-4" aria-labelledby="staff-test-access-heading">
    <div class="container">
        <h1 id="staff-test-access-heading" class="h2 mb-2">
            <i class="fas fa-user-lock me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <p class="text-body-secondary mb-2"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.intro', 'Staff only. The test sites work on the live data, so only the people named here, and every global administrator, may use them.')); // What the page is. ?></p>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.intro_keys', 'The same list decides whose API keys work on each test site.')); // API keys too. ?></p>

        <?php if (!$isLiveCopy) { // A test copy: say so. ?>
        <div class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.test_copy_notice', 'This is not the live copy of the site. The list can be read here, but not changed.')); // Why there are no buttons. ?></div>
        <?php } // End of the notice. ?>
        <?php if (g2ml_testGateCurrentCopy() !== null && g2ml_testGateStaticRuleMissing(g2ml_testGateRoot(), (string) g2ml_testGateCurrentCopy())) { // This test copy's plain files are open. ?>
        <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_gate.static_open', 'This test site\'s pictures, styles and scripts are open to anyone: the rule that protects them is missing or out of date. Only the upload script writes it. Run the upload for this test site again.')); // Say what to do. ?></div>
        <?php } // End of the warning. ?>
        <?php if ($actionSuccess !== '') { // A change was made. ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($actionSuccess); // Which. ?></div>
        <?php } // End of success. ?>
        <?php if ($actionError !== '') { // Something went wrong. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($actionError); // What. ?></div>
        <?php } // End of error. ?>

        <?php if ($list === false) { // The list cannot be read. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.error_unreadable', 'The list cannot be read. Check that migration 057 has been applied to the database. Until then only global administrators may use the test sites.')); // Say why it may be. ?></div>
        <?php } else { // One card per copy. ?>
        <?php foreach ($copyLabels as $copy => $copyLabel) { // Each test copy. ?>
        <section class="card shadow-sm mb-4" aria-labelledby="test-access-<?php echo $copy; // Fixed words. ?>">
            <div class="card-body">
                <h2 id="test-access-<?php echo $copy; // Fixed words. ?>" class="h5"><?php echo g2ml_sanitiseOutput($copyLabel); // The copy. ?></h2>
                <?php if (count($list[$copy]) === 0) { // Nobody named. ?>
                <p class="mb-3"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.empty', 'Nobody is named. Only global administrators may use this test site.')); // The empty list. ?></p>
                <?php } else { // The names. ?>
                <ul class="list-group mb-3">
                    <?php foreach ($list[$copy] as $row) { // One entry per name. ?>
                    <?php
                    $namedUID = (int) $row['userUID']; // Their number.
                    $grantedBy = (string) $row['grantedByEmail']; // Who added them, if known.

                    if ($grantedBy === '') // Unknown or erased.
                    {
                        $grantedBy = g2ml_testGateText('test_access.granted_by_unknown', 'an account that no longer exists'); // Said plainly.
                    }
                    ?>
                    <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span class="text-break">
                            <span class="d-block fw-semibold"><?php echo g2ml_sanitiseOutput((string) $row['email']); // Escaped. ?></span>
                            <span class="d-block small"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.granted', 'Added on {date} by {who}', ['date' => g2ml_userDateTime((string) $row['grantedAt']), 'who' => $grantedBy])); // When and by whom. ?></span>
                            <?php if ((int) $row['isActive'] !== 1 || (int) $row['isSuspended'] !== 0) { // A closed account. ?>
                            <span class="badge bg-secondary text-wrap"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.account_closed', 'Account closed or suspended: cannot sign in')); // Why it does nothing. ?></span>
                            <?php } // End of the badge. ?>
                        </span>
                        <?php if ($isLiveCopy) { // The button, on the live copy only. ?>
                        <form action="/staff/test-access" method="POST">
                            <?php echo g2ml_csrfField('test_access_remove_' . $copy . '_' . $namedUID); // This form's token. ?>
                            <input type="hidden" name="change" value="remove">
                            <input type="hidden" name="copy" value="<?php echo $copy; // Fixed words. ?>">
                            <input type="hidden" name="user_uid" value="<?php echo $namedUID; // A number. ?>">
                            <button type="submit" class="btn btn-outline-danger btn-sm"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.remove', 'Remove')); // Do it. ?><span class="visually-hidden"> <?php echo g2ml_sanitiseOutput((string) $row['email']); // Whom, for screen readers. ?></span></button>
                        </form>
                        <?php } // End of the button. ?>
                    </li>
                    <?php } // End of the names. ?>
                </ul>
                <?php } // End of the list. ?>

                <?php if ($isLiveCopy) { // The add form, on the live copy only. ?>
                <form action="/staff/test-access" method="POST" class="row g-2 align-items-end">
                    <?php echo g2ml_csrfField('test_access_add_' . $copy); // This form's token. ?>
                    <input type="hidden" name="change" value="add">
                    <input type="hidden" name="copy" value="<?php echo $copy; // Fixed words. ?>">
                    <div class="col-sm-8">
                        <label for="test-access-email-<?php echo $copy; // Fixed words. ?>" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.label_email', 'E-mail address of the account to add')); // The label. ?></label>
                        <input type="email" class="form-control" id="test-access-email-<?php echo $copy; // Fixed words. ?>" name="email" autocomplete="off" required maxlength="320">
                    </div>
                    <div class="col-sm-4">
                        <button type="submit" class="btn btn-primary w-100"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.add', 'Add')); // Do it. ?></button>
                    </div>
                </form>
                <?php } // End of the add form. ?>
            </div>
        </section>
        <?php } // End of the copies. ?>
        <?php } // End of what is shown. ?>
    </div>
</section>
