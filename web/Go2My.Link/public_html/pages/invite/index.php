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
 * 📧 Go2My.Link — Accept Organisation Invitation (Public Page)
 * ============================================================================
 *
 * Handles the invitation acceptance flow:
 *   1. Validate token from URL
 *   2. If not logged in → redirect to login with return URL
 *   3. If logged in but already in a non-default org → show error
 *   4. If valid → call acceptInvitation(), show success
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.6.0
 * @since      Phase 5
 * ============================================================================
 */

// Kept out of search results (#282).
$pageRobots = 'noindex, nofollow';

// The page title and description for the browser: the translated words, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('invite.page_title');
} else {
    $pageTitle = 'Accept Invitation';
}
if (function_exists('__')) {
    $pageDesc = __('invite.page_description');
} else {
    $pageDesc = 'Join an organisation on Go2My.Link.';
}

if (isset($_GET['token'])) // The address carries a token.
{
    $inviteQueryToken = $_GET['token']; // Use what was sent.
}
else // The address carries no token.
{
    $inviteQueryToken = ''; // Treat it as empty.
}
$token       = trim($inviteQueryToken); // Without blank characters at either end.
$isLoggedIn  = isset($_SESSION['user_uid']) && $_SESSION['user_uid'] > 0;
$error       = '';
$success     = false;
$orgName     = '';

// ============================================================================
// Validate token presence
// ============================================================================

// Without a token there is no invitation to accept.
if ($token === '')
{
    $error = 'No invitation token provided. Please check the link in your email.';
}

// ============================================================================
// If not logged in, redirect to login with return URL
// ============================================================================

// Someone not signed in is sent to sign in first, and brought back to this link afterwards.
if ($error === '' && !$isLoggedIn)
{
    $returnURL = '/invite?token=' . urlencode($token);
    header('Location: /login?redirect=' . urlencode($returnURL));
    exit;
}

// ============================================================================
// Check if user is already in a non-default organisation
// ============================================================================
// (the "not logged in" branch above always exit()s, so by this point
// $isLoggedIn is guaranteed true — no need to re-check it here.)

// Look up the signed-in person's account and check they are free to join an organisation.
if ($error === '')
{
    $currentUser = getCurrentUser();

    // No account found: ask them to sign in again; or refuse when they already belong to an organisation other than the default one.
    if ($currentUser === null)
    {
        $error = 'Unable to load your account. Please log in again.';
    }
    elseif ($currentUser['orgHandle'] !== '[default]')
    {
        $error = 'You are already a member of an organisation ('
               . g2ml_sanitiseOutput($currentUser['orgHandle'])
               . '). You must leave your current organisation before joining another.';
    }
}

// ============================================================================
// Attempt to accept the invitation
// ============================================================================
// (the "not logged in" branch above always exit()s, so by this point
// $isLoggedIn is guaranteed true — no need to re-check it here.)

// Accept the invitation: ask for it to be accepted, then show the result.
if ($error === '')
{
    $result = acceptInvitation($token);

    if ($result['success'])
    {
        $success = true;
        if (isset($result['orgName'])) // The answer names the organisation.
        {
            $orgName = $result['orgName']; // Show that name.
        }
        else // The answer does not name the organisation.
        {
            $orgName = ''; // Treat it as empty.
        }
    }
    else
    {
        if (isset($result['error'])) // The answer says what went wrong.
        {
            $error = $result['error']; // Show that reason.
        }
        else // The answer says nothing about what went wrong.
        {
            $error = 'Unable to accept invitation. The link may have expired or already been used.'; // Use the general message.
        }
    }
}
?>

<section class="py-5" aria-labelledby="invite-heading">
    <div class="container" style="max-width:600px;">

        <?php if ($success) { // The invitation was accepted: welcome the person. ?>
        <!-- ================================================================ -->
        <!-- Success State                                                     -->
        <!-- ================================================================ -->
        <div class="card shadow-sm border-success">
            <div class="card-body text-center py-5">
                <i class="fas fa-check-circle fa-3x text-success mb-3" aria-hidden="true"></i>
                <h1 id="invite-heading" class="h3 mb-3">You've Joined <?php echo g2ml_sanitiseOutput($orgName); ?>!</h1>
                <p class="text-body-secondary mb-4">
                    Welcome to the team. You can now access organisation resources and start creating short links.
                </p>
                <div class="d-flex justify-content-center gap-2">
                    <a href="<?php echo g2ml_currentSiteURL('admin', '/org'); ?>" class="btn btn-primary">
                        <i class="fas fa-building" aria-hidden="true"></i> Go to Organisation
                    </a>
                    <a href="<?php echo g2ml_currentSiteURL('admin', '/'); ?>" class="btn btn-outline-secondary">
                        <i class="fas fa-tachometer-alt" aria-hidden="true"></i> Dashboard
                    </a>
                </div>
            </div>
        </div>

        <?php } else { // The invitation was not accepted: show the reason and what to do next. ?>
        <!-- ================================================================ -->
        <!-- Error State                                                       -->
        <!-- ================================================================ -->
        <div class="card shadow-sm">
            <div class="card-body text-center py-5">
                <i class="fas fa-exclamation-triangle fa-3x text-warning mb-3" aria-hidden="true"></i>
                <h1 id="invite-heading" class="h3 mb-3">Invitation Problem</h1>
                <div class="alert alert-danger text-start" role="alert">
                    <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                    <?php echo g2ml_sanitiseOutput($error); ?>
                </div>
                <p class="text-body-secondary mb-4">
                    If you believe this is an error, please contact the organisation administrator
                    or ask them to resend the invitation.
                </p>
                <div class="d-flex justify-content-center gap-2">
                    <a href="/" class="btn btn-primary">
                        <i class="fas fa-home" aria-hidden="true"></i> Go Home
                    </a>
                    <?php if (!$isLoggedIn) { ?>
                    <a href="/login" class="btn btn-outline-secondary">
                        <i class="fas fa-sign-in-alt" aria-hidden="true"></i> Log In
                    </a>
                    <?php } ?>
                </div>
            </div>
        </div>
        <?php } ?>

    </div>
</section>
