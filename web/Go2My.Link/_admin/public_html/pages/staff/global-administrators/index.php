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
 * Go2My.Link — Staff: global administrators (#457, D-173)
 * ============================================================================
 *
 * GlobalAdmin-only page. Lists who is a global administrator, gives the role to
 * an existing account and takes it away (never from the last one who can sign
 * in). Each change asks for your own password. The work, with every refusal, is
 * in web/_functions/global_admin.php. Works without JavaScript. A copy that is
 * not the live one only shows the list (D-029).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #457
 * ============================================================================
 */

require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'global_admin.php'; // The checks and the change.

// Signed in (the dashboard's front controller checks this too).
requireAuth('User'); // Send away anyone not signed in.

// The signed-in person's role.
$staffUserRole = 'User'; // Assume the lowest role.

if (isset($_SESSION['user_role'])) // The session holds a role.
{
    $staffUserRole = $_SESSION['user_role']; // Their role, read again from the account on this request.
}

// GlobalAdmin only, refused inside the dashboard's own page with a 403.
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

    $pageTitle = g2ml_words('global_admins.denied_heading', 'Access Denied'); // The tab title.

    g2ml_renderAccessDenied(g2ml_words('global_admins.denied_text', 'You do not have permission to see this page.')); // The refusal, with a 403.

    return; // Stop here.
}

// Staff work: never cached.
header('Cache-Control: no-store, private'); // No browser or proxy keeps a copy.
header('Pragma: no-cache'); // The same for old proxies.

$pageTitle = g2ml_words('global_admins.title', 'Global administrators'); // The tab title.
$pageDesc  = g2ml_words('global_admins.description', 'Staff only: add or remove a global administrator.'); // The page description.

$isLiveCopy    = g2ml_cleanupAllowed(); // Only the live copy may change anything.
$actionSuccess = ''; // Notice after a change.
$actionError   = ''; // Notice when something went wrong.
$signedOut     = false; // Whether the person has just removed themself.

// A message kept from the change just made (the redirect after saving, #293).
if (isset($GLOBALS['_g2ml_saved']['message']) && is_string($GLOBALS['_g2ml_saved']['message'])) // There is one.
{
    $actionSuccess = $GLOBALS['_g2ml_saved']['message']; // Shown once.
}

// A change asked for.
if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $change  = g2ml_postedText('change'); // Which form.
    $target  = (int) g2ml_postedText('account'); // Which account.
    $outcome = null; // Nothing done yet.

    if ($change === 'add' && g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'global_admin_add')) // Give the role.
    {
        $outcome = g2ml_staffAddGlobalAdmin(constant('G2ML_ROOT'), $target, g2ml_postedText('current_password'), time()); // Every check is in there.
        $done    = g2ml_words('global_admins.added', 'Done. That person is now a global administrator. Every global administrator is being e-mailed.');
    }
    elseif ($change === 'permanent' && g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'global_admin_permanent')) // Take the end date away.
    {
        $outcome = g2ml_staffAddGlobalAdmin(constant('G2ML_ROOT'), $target, g2ml_postedText('current_password'), time()); // The same checks: it is an addition with no end.
        $done    = g2ml_words('global_admins.made_permanent', 'Done. That role no longer has an end date. Every global administrator is being e-mailed.');
    }
    elseif ($change === 'remove' && g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'global_admin_remove')) // Take it away.
    {
        $outcome = g2ml_staffRemoveGlobalAdmin(constant('G2ML_ROOT'), $target, g2ml_postedText('current_password'), time()); // Every check is in there.
        $done    = g2ml_words('global_admins.removed', 'Done. That person is no longer a global administrator and has been signed out. Every global administrator is being e-mailed.');
    }

    if ($outcome === null) // Old or forged form.
    {
        $actionError = g2ml_words('global_admins.error_session', 'Nothing changed, because this form was open too long or was not sent from this page. Please try again.'); // Say so.
    }
    elseif ($outcome['success'] !== true) // Refused.
    {
        $actionError = $outcome['error']; // Why.
    }
    else // Changed.
    {
        g2ml_sendAdminNoticesAfterAnswer($outcome['tell']); // The page does not wait for the mail server.
        $actionSuccess = $done; // Say so.
        $signedOut     = $outcome['self']; // Their own account changed, so their sign-ins ended.

        if (!$signedOut) // Still signed in.
        {
            $GLOBALS['_g2ml_after_save'] = ['message' => $actionSuccess]; // Redirect, so a reload does not send the form again (#293).
        }
        elseif ($change === 'remove') // Shown in this answer: a redirect would reach the sign-in page without it.
        {
            $actionSuccess = g2ml_words('global_admins.removed_self', 'Done. You are no longer a global administrator, and you have been signed out everywhere. Every global administrator is being e-mailed.');
        }
        else // Their own end date went.
        {
            $actionSuccess = g2ml_words('global_admins.permanent_self', 'Done. Your role no longer has an end date. You have been signed out everywhere, so sign in again. Every global administrator is being e-mailed.');
        }
    }
}

// What there is to show.
$findTyped  = ''; // The search.
$admins     = [];  // Nobody after removing oneself.
$candidates = ['accounts' => [], 'cut' => false]; // Nothing searched.

if (isset($_GET['find']) && is_string($_GET['find'])) // A search.
{
    $findTyped = trim($_GET['find']); // As typed.
}

// An addition sends the search with it, so a refused one still shows the matches.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && g2ml_postedText('change') === 'add')
{
    $findTyped = trim(g2ml_postedText('find')); // As searched.
}

if (!$signedOut) // Somebody who is no longer staff sees nothing more.
{
    $admins     = g2ml_globalAdminList(); // Null when it cannot be read.
    $candidates = g2ml_globalAdminCandidates($findTyped); // Who could be added.
}

$ownUID = 0; // Unknown until read.

if (isset($_SESSION['user_uid'])) // Signed in.
{
    $ownUID = (int) $_SESSION['user_uid']; // Their number.
}
?>

<section class="py-4" aria-labelledby="staff-global-admin-heading">
    <div class="container">
        <h1 id="staff-global-admin-heading" class="h2 mb-2">
            <i class="fas fa-user-lock me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.intro', 'A global administrator can do anything on every part of the service. Add only somebody you trust. Each change is recorded and e-mailed to every global administrator, and signs the person out.')); // What the page is for. ?></p>

        <?php if (!$isLiveCopy) { // A test copy: say so. ?>
        <div class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.test_copy_notice', 'This is not the live copy of the site. The list can be read here, but not changed.')); // Why there is no button. ?></div>
        <?php } // End of the notice. ?>
        <?php if ($actionSuccess !== '') { // A change was made. ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($actionSuccess); // What. ?></div>
        <?php } // End of success. ?>
        <?php if ($actionError !== '') { // Something went wrong. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($actionError); // What. ?></div>
        <?php } // End of error. ?>

        <?php if (!$signedOut) { // Still staff. ?>
        <h2 class="h5"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.current_heading', 'Who is a global administrator')); // The list. ?></h2>
        <?php if ($admins === null) { // Could not be read. ?>
        <p><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.unreadable', 'The list could not be read just now.')); // Say so. ?></p>
        <?php } else { // The list. ?>
        <form action="/staff/global-administrators" method="POST" class="mb-5">
            <?php echo g2ml_csrfField('global_admin_remove'); // This form's token. ?>
            <input type="hidden" name="change" value="remove">
            <fieldset class="mb-3">
                <legend class="h6"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.remove_legend', 'Person to remove')); // The group's name. ?></legend>
                <?php foreach ($admins as $admin) { // One choice each. ?>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="account" id="global-admin-<?php echo (int) $admin['userUID']; // A number. ?>" value="<?php echo (int) $admin['userUID']; // A number. ?>" required="required">
                    <label class="form-check-label text-break" for="global-admin-<?php echo (int) $admin['userUID']; // A number. ?>">
                        <?php echo g2ml_sanitiseOutput((string) $admin['username'] . ' — ' . (string) $admin['email']); // Who. ?>
                        <?php if ((int) $admin['userUID'] === $ownUID) { // The person looking. ?>
                        <span class="badge text-bg-secondary"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.you', 'You')); // Their own entry. ?></span>
                        <?php } // End of their own mark. ?>
                        <?php if ((int) $admin['usable'] !== 1) { // Does not count towards the one that must remain. ?>
                        <span class="badge text-bg-warning"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.not_usable', 'Cannot be relied on: cannot sign in now, or the role has an end date')); // Why. ?></span>
                        <?php } // End of the warning. ?>
                    </label>
                </div>
                <?php } // End of the list. ?>
            </fieldset>
            <label for="global-admin-remove-password" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.password_label', 'Your own password')); // The label. ?></label>
            <input type="password" class="form-control mb-3" id="global-admin-remove-password" name="current_password" autocomplete="current-password" required="required">
            <?php if ($isLiveCopy) { // Only where a change can be made. ?>
            <button type="submit" class="btn btn-outline-danger"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.remove_button', 'Remove this global administrator')); // Do it. ?></button>
            <?php } // End of the button. ?>
        </form>
        <?php } // End of the list. ?>
        <?php
        // Those whose role is due to end: it can be made permanent here.
        $ending = []; // Nobody yet.

        if ($admins !== null) // The list was read.
        {
            foreach ($admins as $admin) // Each one.
            {
                if ((int) $admin['ends'] === 1) // Has an end date.
                {
                    $ending[] = $admin; // Offered below.
                }
            }
        }
        ?>
        <?php if (count($ending) > 0) { // Somebody's role will end. ?>
        <h2 class="h5"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.permanent_heading', 'Make a role permanent')); // The part. ?></h2>
        <form action="/staff/global-administrators" method="POST" class="mb-5">
            <?php echo g2ml_csrfField('global_admin_permanent'); // This form's token. ?>
            <input type="hidden" name="change" value="permanent">
            <fieldset class="mb-3">
                <legend class="h6"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.permanent_legend', 'Person whose role has an end date')); // The group's name. ?></legend>
                <?php foreach ($ending as $admin) { // One choice each. ?>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="account" id="global-admin-permanent-<?php echo (int) $admin['userUID']; // A number. ?>" value="<?php echo (int) $admin['userUID']; // A number. ?>" required="required">
                    <label class="form-check-label text-break" for="global-admin-permanent-<?php echo (int) $admin['userUID']; // A number. ?>"><?php echo g2ml_sanitiseOutput((string) $admin['username'] . ' — ' . (string) $admin['email']); // Who. ?></label>
                </div>
                <?php } // End of the choices. ?>
            </fieldset>
            <label for="global-admin-permanent-password" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.password_label', 'Your own password')); // The label. ?></label>
            <input type="password" class="form-control mb-3" id="global-admin-permanent-password" name="current_password" autocomplete="current-password" required="required">
            <?php if ($isLiveCopy) { // Only where a change can be made. ?>
            <button type="submit" class="btn btn-outline-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.permanent_button', 'Remove the end date')); // Do it. ?></button>
            <?php } // End of the button. ?>
        </form>
        <?php } // End of the roles with an end date. ?>

        <h2 class="h5"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.add_heading', 'Add a global administrator')); // The second part. ?></h2>
        <p><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.old_keys', 'Making somebody a global administrator also lets any API keys of theirs that are still switched on work again, including keys that had stopped working when the person lost a role or moved organisation.')); // Worth knowing first. ?></p>
        <form action="/staff/global-administrators" method="GET" class="mb-4">
            <label for="global-admin-find" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.find_label', 'Part of the person\'s user name or e-mail address')); // The label. ?></label>
            <input type="text" class="form-control mb-3" id="global-admin-find" name="find" maxlength="255" autocomplete="off" value="<?php echo g2ml_sanitiseOutput($findTyped); // As typed. ?>">
            <button type="submit" class="btn btn-outline-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.find_button', 'Find account')); // Search. ?></button>
        </form>
        <?php if ($findTyped !== '' && count($candidates['accounts']) === 0) { // Nobody found. ?>
        <p><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.find_none', 'No account that is not already a global administrator matches that.')); // Say so. ?></p>
        <?php } elseif (count($candidates['accounts']) > 0) { // Accounts to choose from. ?>
        <?php if ($candidates['cut']) { // More than are shown. ?>
        <p class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.cut', 'Only the first 20 matches are shown. Type more of the name or address.')); // Why somebody may be missing. ?></p>
        <?php } // End of the note. ?>
        <form action="/staff/global-administrators" method="POST">
            <?php echo g2ml_csrfField('global_admin_add'); // This form's token. ?>
            <input type="hidden" name="change" value="add">
            <input type="hidden" name="find" value="<?php echo g2ml_sanitiseOutput($findTyped); // So a refusal keeps the matches. ?>">
            <fieldset class="mb-3">
                <legend class="h6"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.add_legend', 'Person to add')); // The group's name. ?></legend>
                <?php foreach ($candidates['accounts'] as $account) { // One choice each. ?>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="account" id="global-admin-new-<?php echo (int) $account['userUID']; // A number. ?>" value="<?php echo (int) $account['userUID']; // A number. ?>" required="required">
                    <label class="form-check-label text-break" for="global-admin-new-<?php echo (int) $account['userUID']; // A number. ?>">
                        <?php echo g2ml_sanitiseOutput((string) $account['username'] . ' — ' . (string) $account['email']); // Who. ?>
                        <?php if ((int) $account['isActive'] !== 1 || (int) $account['isSuspended'] !== 0 || (int) $account['emailVerified'] !== 1) { // Cannot be chosen successfully. ?>
                        <span class="badge text-bg-warning"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.account_unusable', 'Switched off, suspended or unconfirmed')); // Why it will be refused. ?></span>
                        <?php } // End of the warning. ?>
                    </label>
                </div>
                <?php } // End of the accounts. ?>
            </fieldset>
            <label for="global-admin-add-password" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.password_label', 'Your own password')); // The label. ?></label>
            <input type="password" class="form-control mb-3" id="global-admin-add-password" name="current_password" autocomplete="current-password" required="required">
            <?php if ($isLiveCopy) { // Only where a change can be made. ?>
            <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('global_admins.add_button', 'Make this person a global administrator')); // Do it. ?></button>
            <?php } // End of the button. ?>
        </form>
        <?php } // End of the accounts. ?>
        <?php } // End of the lists. ?>
    </div>
</section>
