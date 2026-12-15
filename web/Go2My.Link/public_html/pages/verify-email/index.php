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
 * ✉️ Go2My.Link — Email Verification Page (Component A)
 * ============================================================================
 *
 * Handles email verification via token from URL. Verifies the token on page
 * load and shows success or error.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.5.0
 * @since      Phase 4
 * ============================================================================
 */

// Kept out of search results (#282).
$pageRobots = 'noindex, nofollow';

// The page title and description for the browser: the translated words, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('verify_email.title');
} else {
    $pageTitle = 'Verify Email';
}
if (function_exists('__')) {
    $pageDesc = __('verify_email.description');
} else {
    $pageDesc = 'Verify your email address.';
}

// ============================================================================
// Process the verification token
// ============================================================================

if (isset($_GET['token'])) // The address carries a token.
{
    $token = $_GET['token']; // Use what was sent.
}
else // The address carries no token.
{
    $token = ''; // Treat it as empty.
}
$verified    = false;
$verifyError = '';

// With no token there is nothing to check, so say so; otherwise ask whether the token confirms an address.
if ($token === '')
{
    if (function_exists('__')) {
        $verifyError = __('verify_email.error_no_token');
    } else {
        $verifyError = 'No verification token provided. Please use the link from your email.';
    }
}
else
{
    $result = verifyEmail($token);

    // A good token marks the address as verified; any other gives the reason it did not work.
    if ($result['success'])
    {
        $verified = true;
    }
    else
    {
        $verifyError = $result['error'];
    }
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center" aria-labelledby="verify-heading">
    <div class="container">
        <h1 id="verify-heading" class="display-4 fw-bold">
            <?php if (function_exists('__')) { echo __('verify_email.heading'); } else { echo 'Email Verification'; } // The page heading: translated, or built-in English when translation is not loaded. ?>
        </h1>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Verification Result                                                     -->
<!-- ====================================================================== -->
<section class="py-5" aria-label="Verification result">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-6 col-md-8">
                <div class="card shadow-sm">
                    <div class="card-body p-4 text-center">

                        <?php if ($verified) { // The address was verified: say so. ?>
                        <!-- Success -->
                        <div class="py-3">
                            <i class="fas fa-check-circle fa-4x text-success mb-3" aria-hidden="true"></i>
                            <h2 class="h4 mb-3">
                                <?php if (function_exists('__')) { echo __('verify_email.success_heading'); } else { echo 'Email Verified!'; } ?>
                            </h2>
                            <p class="text-body-secondary mb-4">
                                <?php if (function_exists('__')) { echo __('verify_email.success_message'); } else { echo 'Your email address has been verified successfully. You can now log in and access all features.'; } ?>
                            </p>

                            <?php if (function_exists('isAuthenticated') && isAuthenticated()) { // Offer the dashboard to someone already signed in, or the sign-in page to anyone else. ?>
                            <a href="<?php echo g2ml_currentSiteURL('admin', '/'); ?>" class="btn btn-primary">
                                <i class="fas fa-tachometer-alt" aria-hidden="true"></i>
                                <?php if (function_exists('__')) { echo __('verify_email.go_to_dashboard'); } else { echo 'Go to Dashboard'; } ?>
                            </a>
                            <?php } else { ?>
                            <a href="/login?verified=1" class="btn btn-primary">
                                <i class="fas fa-sign-in-alt" aria-hidden="true"></i>
                                <?php if (function_exists('__')) { echo __('verify_email.go_to_login'); } else { echo 'Log In'; } ?>
                            </a>
                            <?php } ?>
                        </div>

                        <?php } else { // The address was not verified: say why and offer other ways forward. ?>
                        <!-- Error -->
                        <div class="py-3">
                            <i class="fas fa-exclamation-circle fa-4x text-danger mb-3" aria-hidden="true"></i>
                            <h2 class="h4 mb-3">
                                <?php if (function_exists('__')) { echo __('verify_email.error_heading'); } else { echo 'Verification Failed'; } ?>
                            </h2>
                            <p class="text-body-secondary mb-4">
                                <?php echo g2ml_sanitiseOutput($verifyError); ?>
                            </p>

                            <div class="d-flex flex-wrap justify-content-center gap-2">
                                <a href="/resend-verification" class="btn btn-primary">
                                    <i class="fas fa-paper-plane" aria-hidden="true"></i>
                                    <?php echo g2ml_sanitiseOutput(g2ml_words('resend.link', 'Send a new link')); // The button that asks for a new link, from the site's words with built-in English as the fall-back. ?>
                                </a>
                                <a href="/login" class="btn btn-outline-primary">
                                    <i class="fas fa-sign-in-alt" aria-hidden="true"></i>
                                    <?php if (function_exists('__')) { echo __('verify_email.go_to_login'); } else { echo 'Log In'; } ?>
                                </a>
                                <a href="/register" class="btn btn-outline-primary">
                                    <i class="fas fa-user-plus" aria-hidden="true"></i>
                                    <?php if (function_exists('__')) { echo __('verify_email.register_again'); } else { echo 'Register Again'; } ?>
                                </a>
                            </div>
                        </div>
                        <?php } ?>

                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
