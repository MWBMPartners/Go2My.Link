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
 * 🔑 Go2My.Link — Reset Password Page (Component A)
 * ============================================================================
 *
 * Password reset form. Requires a valid token from the forgot-password email.
 * Validates the token before showing the form, then resets the password.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.5.0
 * @since      Phase 4
 * ============================================================================
 */

// Redirect if already authenticated: to this copy's own addresses, never
// another copy's (#158, D-057). The live site goes to the profile page; a
// test copy to its own /test-sites page (main_site_url.php).
if (function_exists('isAuthenticated') && isAuthenticated())
{
    $signedInAddress = 'https://admin.go2my.link/profile'; // The live profile page, when the helper is missing.

    if (function_exists('g2ml_afterSignInAddress')) // The copy-aware helper is loaded.
    {
        $signedInAddress = g2ml_afterSignInAddress('/profile'); // This copy's address.
    }

    header('Location: ' . $signedInAddress); // Sent there.
    exit; // Nothing else runs.
}

// Kept out of search results (#282).
$pageRobots = 'noindex, nofollow';

// The page title and description for the browser: the translated words, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('reset_password.title');
} else {
    $pageTitle = 'Reset Password';
}
if (function_exists('__')) {
    $pageDesc = __('reset_password.description');
} else {
    $pageDesc = 'Choose a new password for your account.';
}

// ============================================================================
// Validate the token from the URL
// ============================================================================

// The token from the e-mailed link; empty when the address carries none.
$token       = '';
// Whether the token may be used.
$tokenValid  = false;
// Why it may not be used.
$tokenError  = '';
// What went wrong with the form.
$formError   = '';
// Whether the new password was saved.
$formSuccess = false;
// Whether the sign-in page sent the person here.
$isForced    = isset($_GET['forced']);
// Whether the token is held in the session instead of the address.
$fromSession = false;

// Only plain text counts as a token.
if (isset($_GET['token']) && is_string($_GET['token']))
{
    // Take it from the address.
    $token = $_GET['token'];
}

// 🛡️ A forced reset keeps its token in the session from start to finish, so it
// is never in the page address, server logs or browser history (#351).
if ($token === '' && $isForced && isset($_SESSION['forced_reset_token']) && is_string($_SESSION['forced_reset_token']))
{
    // Take it from the session.
    $token = $_SESSION['forced_reset_token'];
    // Remember where it came from.
    $fromSession = true;
}

// With no token there is nothing to check, so say so; otherwise ask whether the token can still be used.
if ($token === '')
{
    if (function_exists('__')) {
        $tokenError = __('reset_password.error_no_token');
    } else {
        $tokenError = 'No reset token provided. Please use the link from your email.';
    }
}
else
{
    $tokenCheck = validatePasswordResetToken($token);

    // A token that can be used lets the form work; any other gives the reason it cannot.
    if ($tokenCheck['valid'])
    {
        $tokenValid = true;
    }
    else
    {
        $tokenError = $tokenCheck['error'];

        // A session token that no longer works is of no further use.
        if ($fromSession)
        {
            // Forget it.
            unset($_SESSION['forced_reset_token']);
        }
    }
}

// Where the form is sent. An e-mailed link already has its token in the address.
$formAction = '/reset-password?token=' . urlencode($token);

// A session token stays out of the address (#351).
if ($fromSession)
{
    // Only the marker that this is a forced reset.
    $formAction = '/reset-password?forced=1';
}

// ============================================================================
// Process form submission
// ============================================================================

if ($tokenValid && $_SERVER['REQUEST_METHOD'] === 'POST')
{
    // Validate CSRF token
    if (isset($_POST['_csrf_token'])) // The form sent a token.
    {
        $csrfToken = $_POST['_csrf_token']; // Check what was sent.
    }
    else // The form sent no token.
    {
        $csrfToken = ''; // Treat it as empty.
    }

    if (!g2ml_validateCSRFToken($csrfToken, 'reset_password_form'))
    {
        if (function_exists('__')) {
            $formError = __('reset_password.error_csrf');
        } else {
            $formError = 'Your session has expired. Please reload the page and try again.';
        }
    }
    else
    {
        if (isset($_POST['password'])) // The form sent a new password.
        {
            $newPassword = $_POST['password']; // Use it exactly as sent (it is never trimmed).
        }
        else // The form sent no new password.
        {
            $newPassword = ''; // Treat it as empty.
        }
        if (isset($_POST['confirm_password'])) // The form sent the repeated password.
        {
            $confirmPassword = $_POST['confirm_password']; // Use it exactly as sent (it is never trimmed).
        }
        else // The form sent no repeated password.
        {
            $confirmPassword = ''; // Treat it as empty.
        }

        // The two passwords must match before the password is changed.
        if ($newPassword !== $confirmPassword)
        {
            if (function_exists('__')) {
                $formError = __('reset_password.error_password_mismatch');
            } else {
                $formError = 'Passwords do not match.';
            }
        }
        else
        {
            $result = resetPassword($token, $newPassword);

            // On success show the confirmation (and drop a used-up session token); otherwise show the reason it failed.
            if ($result['success'])
            {
                $formSuccess = true;

                // The token is used up, so the session need not keep it.
                if ($fromSession)
                {
                    // Forget it.
                    unset($_SESSION['forced_reset_token']);
                }
            }
            else
            {
                $formError = $result['error'];
            }
        }
    }
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center" aria-labelledby="reset-heading">
    <div class="container">
        <h1 id="reset-heading" class="display-4 fw-bold">
            <?php if (function_exists('__')) { echo __('reset_password.heading'); } else { echo 'Reset Password'; } // The page heading: translated, or built-in English when translation is not loaded. ?>
        </h1>
        <p class="lead text-body-secondary">
            <?php if (function_exists('__')) { echo __('reset_password.subtitle'); } else { echo 'Choose a new password for your account.'; } ?>
        </p>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Reset Form                                                              -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="form-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-5 col-md-7">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h2 id="form-heading" class="h5 mb-3">
                            <i class="fas fa-key" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('reset_password.form_heading'); } else { echo 'New Password'; } // The form heading: translated, or built-in English when translation is not loaded. ?>
                        </h2>

                        <?php if ($tokenError !== '') { // The token cannot be used: say why and offer a new link. ?>
                        <!-- Invalid/expired token -->
                        <div class="alert alert-danger" role="alert">
                            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput($tokenError); ?>
                        </div>
                        <div class="text-center">
                            <a href="/forgot-password" class="btn btn-primary">
                                <i class="fas fa-redo" aria-hidden="true"></i>
                                <?php if (function_exists('__')) { echo __('reset_password.request_new'); } else { echo 'Request a New Link'; } ?>
                            </a>
                        </div>

                        <?php } elseif ($formSuccess) { // The password was reset: confirm it and link to sign in. ?>
                        <!-- Password reset successful -->
                        <div class="alert alert-success" role="status">
                            <i class="fas fa-check-circle" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('reset_password.success'); } else { echo 'Your password has been reset successfully. You can now log in with your new password.'; } ?>
                        </div>
                        <div class="text-center">
                            <a href="/login?reset=1" class="btn btn-primary">
                                <i class="fas fa-sign-in-alt" aria-hidden="true"></i>
                                <?php if (function_exists('__')) { echo __('reset_password.go_to_login'); } else { echo 'Go to Login'; } ?>
                            </a>
                        </div>

                        <?php } else { // Otherwise show the form for choosing a new password. ?>
                        <!-- Reset form -->

                            <?php if ($formError !== '') { // The error shown after a refused attempt, when there is one. ?>
                            <div class="alert alert-danger" role="alert">
                                <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                                <?php echo g2ml_sanitiseOutput($formError); ?>
                            </div>
                            <?php } ?>

                            <form action="<?php echo g2ml_sanitiseOutput($formAction); /* Never carries a session token. */ ?>" method="POST" id="reset-password-form" novalidate>
                                <?php echo g2ml_csrfField('reset_password_form'); ?>

                                <?php
                                    // The new password field's label, hint and help text, then the field itself.
                                    if (function_exists('__')) {
                                        $fieldLabel = __('reset_password.label_password');
                                    } else {
                                        $fieldLabel = 'New Password';
                                    }
                                    if (function_exists('__')) {
                                        $fieldPlaceholder = __('reset_password.placeholder_password');
                                    } else {
                                        $fieldPlaceholder = 'At least 8 characters';
                                    }
                                    if (function_exists('__')) {
                                        $fieldHelpText = __('reset_password.password_help');
                                    } else {
                                        $fieldHelpText = 'Minimum 8 characters with at least one uppercase letter, one lowercase letter, and one number.';
                                    }
                                echo formField([
                                    'id'           => 'reset-password',
                                    'name'         => 'password',
                                    'label' => $fieldLabel,
                                    'type'         => 'password',
                                    'placeholder' => $fieldPlaceholder,
                                    'required'     => true,
                                    'autocomplete' => 'new-password',
                                    'helpText' => $fieldHelpText,
                                ]);

                                    // The repeated password field's label and hint, then the field itself.
                                    if (function_exists('__')) {
                                        $fieldLabel = __('reset_password.label_confirm_password');
                                    } else {
                                        $fieldLabel = 'Confirm New Password';
                                    }
                                    if (function_exists('__')) {
                                        $fieldPlaceholder = __('reset_password.placeholder_confirm_password');
                                    } else {
                                        $fieldPlaceholder = 'Re-enter your new password';
                                    }
                                echo formField([
                                    'id'           => 'reset-confirm-password',
                                    'name'         => 'confirm_password',
                                    'label' => $fieldLabel,
                                    'type'         => 'password',
                                    'placeholder' => $fieldPlaceholder,
                                    'required'     => true,
                                    'autocomplete' => 'new-password',
                                ]);
                                ?>

                                <div class="d-grid">
                                    <button type="submit" class="btn btn-primary btn-lg">
                                        <i class="fas fa-key" aria-hidden="true"></i>
                                        <?php if (function_exists('__')) { echo __('reset_password.submit_button'); } else { echo 'Reset Password'; } // The submit button's words: translated, or built-in English. ?>
                                    </button>
                                </div>
                            </form>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
