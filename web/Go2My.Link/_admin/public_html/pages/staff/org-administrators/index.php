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
 * Go2My.Link — Staff: give an organisation a new administrator (#456, D-172)
 * ============================================================================
 *
 * GlobalAdmin-only page. For an organisation whose administrator is lost: find
 * it by its handle, choose one of its members, say how the request was checked
 * and type your own password. The work, with every refusal, is in
 * web/_functions/org_admin_restore.php. Works without JavaScript.
 *
 * Nobody from outside the organisation can be chosen (D-172). The test copies
 * share the live database (D-029), so a copy that is not the live one only
 * shows the members.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #456
 * ============================================================================
 */

require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'org_admin_restore.php'; // The checks and the change.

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

    $pageTitle = g2ml_words('org_restore.denied_heading', 'Access Denied'); // The tab title.

    g2ml_renderAccessDenied(g2ml_words('org_restore.denied_text', 'You do not have permission to see this page.')); // The refusal, with a 403.

    return; // Stop here.
}

// Staff work: never cached.
header('Cache-Control: no-store, private'); // No browser or proxy keeps a copy.
header('Pragma: no-cache'); // The same for old proxies.

$pageTitle = g2ml_words('org_restore.title', 'Give an organisation a new administrator'); // The tab title.
$pageDesc  = g2ml_words('org_restore.description', 'Staff only: make a member of an organisation its administrator when the administrator is lost.'); // The page description.

$isLiveCopy    = g2ml_cleanupAllowed(); // Only the live copy may change anything.
$actionSuccess = ''; // Notice after a change.
$actionError   = ''; // Notice when something went wrong.

// A message kept from the change just made (the redirect after saving, #293).
if (isset($GLOBALS['_g2ml_saved']['message']) && is_string($GLOBALS['_g2ml_saved']['message'])) // There is one.
{
    $actionSuccess = $GLOBALS['_g2ml_saved']['message']; // Shown once.
}

// Which organisation: from the form just sent, or from the address.
$orgTyped = ''; // Nothing yet.

if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $orgTyped = trim(g2ml_postedText('org')); // The hidden field.
}
elseif (isset($_GET['org']) && is_string($_GET['org'])) // A search.
{
    $orgTyped = trim($_GET['org']); // As typed.
}

// A change asked for.
if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    if (!g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'org_restore')) // Old or forged form.
    {
        $actionError = g2ml_words('org_restore.error_session', 'Nothing changed, because this form was open too long or was not sent from this page. Please try again.'); // Say so.
    }
    else
    {
        $outcome = g2ml_staffGiveOrgAdmin(constant('G2ML_ROOT'), $orgTyped, (int) g2ml_postedText('account'), g2ml_postedText('current_password'), g2ml_postedText('check_method'), time()); // Every check is in there.

        if ($outcome['success'] !== true) // Refused.
        {
            $actionError = $outcome['error']; // Why.
        }
        else
        {
            $actionSuccess = g2ml_words('org_restore.done', 'Done. That member is now an administrator of the organisation, and e-mails have been sent to them and to the other administrators.'); // Say so.

            if ($outcome['emailFailed'] > 0) // Somebody was not told.
            {
                $actionSuccess = g2ml_words('org_restore.done_email_failed', 'Done. That member is now an administrator of the organisation, but at least one e-mail could not be sent. Tell them another way.'); // Say so.
            }

            $GLOBALS['_g2ml_after_save'] = ['message' => $actionSuccess]; // Redirect, so a reload does not send the form again (#293).
        }
    }
}

// The organisation asked about, and its members.
$organisation = null; // None yet.
$members      = []; // None yet.

if ($orgTyped !== '' && $orgTyped !== '[default]') // Something to look up.
{
    $row = dbSelectOne('SELECT `orgHandle`, `orgName` FROM `tblOrganisations` WHERE `orgHandle` = ? LIMIT 1', 's', [$orgTyped]); // By its handle.

    if (is_array($row)) // Found.
    {
        $organisation = $row; // Kept.
        $listed       = dbSelect('SELECT `u`.`userUID`, `u`.`username`, `u`.`email`, `u`.`isActive`, `u`.`isSuspended`, `u`.`emailVerified`, ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`orgHandle` = ? ORDER BY `u`.`username` LIMIT 200', 's', [$orgTyped]); // Its members.

        if (is_array($listed)) // Read.
        {
            $members = $listed; // Shown below.
        }
    }
    else
    {
        $actionError = g2ml_words('org_restore.not_found', 'No organisation has that handle.'); // Say so.
    }
}
?>

<section class="py-4" aria-labelledby="staff-org-admin-heading">
    <div class="container">
        <h1 id="staff-org-admin-heading" class="h2 mb-2">
            <i class="fas fa-user-shield me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.intro', 'Use this when an organisation has lost its administrator. Check the request first. You can only choose somebody who is already a member. Nobody is removed or demoted, and the change is recorded and e-mailed.')); // What the page is for. ?></p>

        <?php if (!$isLiveCopy) { // A test copy: say so. ?>
        <div class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.test_copy_notice', 'This is not the live copy of the site. Members can be read here, but not changed.')); // Why there is no button. ?></div>
        <?php } // End of the notice. ?>
        <?php if ($actionSuccess !== '') { // A change was made. ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($actionSuccess); // What. ?></div>
        <?php } // End of success. ?>
        <?php if ($actionError !== '') { // Something went wrong. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($actionError); // What. ?></div>
        <?php } // End of error. ?>

        <form action="/staff/org-administrators" method="GET" class="mb-4">
            <label for="org-admin-search" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.find_label', 'The organisation\'s handle')); // The label. ?></label>
            <input type="text" class="form-control mb-3" id="org-admin-search" name="org" maxlength="64" autocomplete="off" value="<?php echo g2ml_sanitiseOutput($orgTyped); // As typed. ?>">
            <button type="submit" class="btn btn-outline-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.find_button', 'Find organisation')); // Search. ?></button>
        </form>

        <?php if ($organisation !== null) { // An organisation to show. ?>
        <h2 class="h5 text-break"><?php echo g2ml_sanitiseOutput((string) $organisation['orgName']); // Its name. ?></h2>
        <?php if (count($members) === 0) { // Nobody in it. ?>
        <p><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.no_members', 'This organisation has no members, so there is nobody to choose.')); // Say so. ?></p>
        <?php } else { // Its members. ?>
        <form action="/staff/org-administrators?org=<?php echo g2ml_sanitiseOutput(rawurlencode((string) $organisation['orgHandle'])); // Keeps it on the page. ?>" method="POST">
            <?php echo g2ml_csrfField('org_restore'); // This form's token. ?>
            <input type="hidden" name="org" value="<?php echo g2ml_sanitiseOutput((string) $organisation['orgHandle']); // Which organisation. ?>">
            <fieldset class="mb-3">
                <legend class="h6"><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.members_legend', 'Member to make an administrator')); // The group's name. ?></legend>
                <?php foreach ($members as $member) { // One choice each. ?>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="account" id="org-admin-member-<?php echo (int) $member['userUID']; // A number. ?>" value="<?php echo (int) $member['userUID']; // A number. ?>" required="required">
                    <label class="form-check-label text-break" for="org-admin-member-<?php echo (int) $member['userUID']; // A number. ?>">
                        <?php echo g2ml_sanitiseOutput((string) $member['username'] . ' — ' . (string) $member['email']); // Who. ?>
                        <span class="badge text-bg-secondary"><?php echo g2ml_sanitiseOutput((string) $member['role']); // Their role now. ?></span>
                        <?php if ((int) $member['isActive'] !== 1 || (int) $member['isSuspended'] !== 0 || (int) $member['emailVerified'] !== 1) { // Cannot be chosen successfully. ?>
                        <span class="badge text-bg-warning"><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.member_unusable', 'Switched off, suspended or unconfirmed')); // Why it will be refused. ?></span>
                        <?php } // End of the warning. ?>
                    </label>
                </div>
                <?php } // End of the members. ?>
            </fieldset>
            <label for="org-admin-check" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.check_label', 'How did you check this request?')); // The label. ?></label>
            <select class="form-select mb-3" id="org-admin-check" name="check_method" required="required">
                <option value=""><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.check_choose', 'Choose one')); // No answer yet. ?></option>
                <?php foreach (g2ml_orgAdminCheckMethods() as $checkKey => $checkWords) { // Each way. ?>
                <option value="<?php echo g2ml_sanitiseOutput($checkKey); // Recorded. ?>"><?php echo g2ml_sanitiseOutput($checkWords); // Shown. ?></option>
                <?php } // End of the ways. ?>
            </select>
            <label for="org-admin-password" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.password_label', 'Your own password')); // The label. ?></label>
            <input type="password" class="form-control mb-3" id="org-admin-password" name="current_password" autocomplete="current-password" required="required">
            <?php if ($isLiveCopy) { // Only where a change can be made. ?>
            <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('org_restore.submit', 'Make this member an administrator')); // Do it. ?></button>
            <?php } // End of the button. ?>
        </form>
        <?php } // End of the members. ?>
        <?php } // End of the organisation. ?>
    </div>
</section>
