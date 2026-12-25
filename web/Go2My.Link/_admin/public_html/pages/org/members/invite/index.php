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
 * 📧 Go2My.Link — Invite Member (Admin Dashboard)
 * ============================================================================
 *
 * Form to invite a user to join the organisation via email.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.6.0
 * @since      Phase 5
 * ============================================================================
 */

// Use the translated page title and description when translation is available, otherwise plain ones.
if (function_exists('__')) {
    $pageTitle = __('org.invite_title');
} else {
    $pageTitle = 'Invite Member';
}
if (function_exists('__')) {
    $pageDesc = __('org.invite_description');
} else {
    $pageDesc = 'Send an invitation to join your organisation.';
}

// Find the signed-in person and their organisation.
$currentUser = getCurrentUser();
$orgHandle   = $currentUser['orgHandle'];

// Refuse anyone outside an organisation or without the right to manage it.
if ($orgHandle === '[default]' || !canManageOrg($orgHandle))
{
    if (function_exists('__')) {
        $deniedMessage = __('org.invite_error_forbidden');
    } else {
        $deniedMessage = 'You do not have permission to invite members.';
    }
    g2ml_renderOrgAccessDenied($orgHandle, $deniedMessage);
    return;
}

// Load the organisation, whose name is shown on the page. Without it, stop.
$failedReads = dbFailedReadCount(); // Before asking.
$org         = getOrganisation($orgHandle);
if ($org === null)
{
    g2ml_renderOrganisationUnavailable(dbFailedReadCount() !== $failedReads); // "Not found" or "try again" (#451).
    return;
}

// Work out whether the invitation was already sent, and start with no error.
$formSuccess = !empty($GLOBALS['_g2ml_saved']['sent']);
$formError   = '';

// ============================================================================
// Handle form submission
// ============================================================================

// The form's fields that may be put back after a refusal (D-094).
$refillFields = ['invite_email', 'invite_role'];

// A visit after signing in again: what was typed when the sign-in ran out is
// put back, once, for the same account (form_refill.php, D-094). Nothing is
// saved: the person checks it and sends the form again.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$formSuccess && g2ml_formRefillPosted($refillFields))
{
    $formError = g2ml_formRefillNotice(); // Says what happened.
}

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The security token sent with the form, or an empty one when none was sent.
    $csrfToken = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked just below.
    }

    if (!g2ml_validateCSRFToken($csrfToken, 'invite_member_form'))
    {
        // Put back what passes the checks in form_refill.php (D-094); the
        // rest of what was posted is removed, so nothing from another website
        // is shown.
        if (g2ml_formRefillPosted($refillFields))
        {
            $formError = g2ml_formRefillNotice(); // Says what happened.
        }
        else // Not put back: the usual words.
        {
            $formError = g2ml_words('form.error_session', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        // The email address as sent, or an empty one when it was not sent.
        $postedEmail = '';
        if (isset($_POST['invite_email']))
        {
            $postedEmail = $_POST['invite_email']; // Cleaned and lower-cased just below.
        }
        $email = strtolower(trim(g2ml_sanitiseInput($postedEmail)));

        // The role asked for, or an ordinary user when none was sent.
        $role  = 'User';
        if (isset($_POST['invite_role']))
        {
            $role = $_POST['invite_role']; // The role sent with the form.
        }

        // Ask for an email address; otherwise try to send the invitation.
        if ($email === '')
        {
            $formError = 'Email address is required.';
        }
        else
        {
            $result = inviteMember($orgHandle, $email, $role);

            // On success remember it for the redirect; otherwise show the reason it gave.
            if ($result['success'])
            {
                $formSuccess = true;
                $GLOBALS['_g2ml_after_save'] = ['sent' => true];
            }
            else
            {
                $formError = $result['error'];
            }
        }
    }
}
?>

<section class="py-4" aria-labelledby="invite-heading">
    <div class="container" style="max-width:600px;">

        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/org">Organisation</a></li>
                <li class="breadcrumb-item"><a href="/org/members">Members</a></li>
                <li class="breadcrumb-item active" aria-current="page">Invite</li>
            </ol>
        </nav>

        <h1 id="invite-heading" class="h2 mb-4">
            <i class="fas fa-user-plus" aria-hidden="true"></i>
            Invite Member
        </h1>

        <?php if ($formSuccess) { // Show the success card once the invitation is sent. ?>
        <!-- Success -->
        <div class="card shadow-sm border-success">
            <div class="card-body text-center py-5">
                <i class="fas fa-envelope-circle-check fa-3x text-success mb-3" aria-hidden="true"></i>
                <h2 class="h4">Invitation Sent!</h2>
                <p class="text-body-secondary">
                    An invitation email has been sent. They'll receive a link to join
                    <strong><?php echo g2ml_sanitiseOutput($org['orgName']); ?></strong>.
                </p>
                <div class="d-flex justify-content-center gap-2">
                    <a href="/org/members/invite" class="btn btn-primary">
                        <i class="fas fa-user-plus" aria-hidden="true"></i> Invite Another
                    </a>
                    <a href="/org/members" class="btn btn-outline-secondary">
                        <i class="fas fa-users" aria-hidden="true"></i> View Members
                    </a>
                </div>
            </div>
        </div>

        <?php } else { // Otherwise show the form. ?>
        <!-- Form -->
        <div class="card shadow-sm">
            <div class="card-body">

                <p class="text-body-secondary mb-4">
                    Send an invitation to join <strong><?php echo g2ml_sanitiseOutput($org['orgName']); // The organisation's name. ?></strong>.
                    The invitee will receive an email with a link to accept.
                </p>

                <?php if ($formError !== '') { // Show the error message when there is one. ?>
                <div class="alert alert-danger" role="alert">
                    <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                    <?php echo g2ml_sanitiseOutput($formError); ?>
                </div>
                <?php } ?>

                <form action="/org/members/invite" method="POST" novalidate>
                    <?php echo g2ml_csrfField('invite_member_form'); // The hidden security token for this form. ?>

                    <?php
                    // The email address box.
                    echo formField([
                        'id'           => 'invite-email',
                        'name'         => 'invite_email',
                        'label'        => 'Email Address',
                        'type'         => 'email',
                        'required'     => true,
                        'autocomplete' => 'email',
                        'value'        => g2ml_postedText('invite_email'),
                        'helpText'     => 'The email address of the person you want to invite.',
                    ]);
                    ?>

                    <div class="mb-3">
                        <label for="invite-role" class="form-label">Role</label>
                        <select class="form-select" id="invite-role" name="invite_role">
                            <option value="User" <?php if ((!isset($_POST['invite_role']) || $_POST['invite_role'] === 'User')) { echo 'selected'; } // Selected unless another role was sent. ?>>
                                User — Can create and manage their own short links
                            </option>
                            <option value="Admin" <?php if ((isset($_POST['invite_role']) && $_POST['invite_role'] === 'Admin')) { echo 'selected'; } // Selected only when Admin was sent. ?>>
                                Admin — Can manage organisation settings, members, and domains
                            </option>
                        </select>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-paper-plane" aria-hidden="true"></i> Send Invitation
                        </button>
                        <a href="/org/members" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
        <?php } ?>

    </div>
</section>
