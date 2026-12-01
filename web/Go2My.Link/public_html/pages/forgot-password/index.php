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
 * 🔑 Go2My.Link — Forgot Password Page (Component A)
 * ============================================================================
 *
 * Password reset request form. Sends a reset email if the account exists,
 * but always shows a generic success message (email enumeration prevention).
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

if (function_exists('__')) {
    $pageTitle = __('forgot_password.title');
} else {
    $pageTitle = 'Forgot Password';
}
if (function_exists('__')) {
    $pageDesc = __('forgot_password.description');
} else {
    $pageDesc = 'Reset your Go2My.Link account password.';
}

// ============================================================================
// Process form submission
// ============================================================================

$formError   = '';
$formSuccess = false;
$emailError  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // Validate CSRF token
    $csrfToken = $_POST['_csrf_token'] ?? '';

    if (!g2ml_validateCSRFToken($csrfToken, 'forgot_password_form'))
    {
        // Put back only what passes the checks in form_refill.php (D-094);
        // anything else posted is removed, so the form shows nothing from
        // another website. Passwords are never put back.
        if (g2ml_formRefillPosted(['email']))
        {
            $formError = g2ml_formRefillNotice(); // Says what happened.
        }
        else // Not put back: the usual words.
        {
            $formError = g2ml_words('forgot_password.error_csrf', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        // Verify CAPTCHA if configured (web/_functions/captcha.php). Refused
        // unless it passed or no keys are set; also refused if that file did
        // not load.
        $captchaOutcome = 'unavailable';

        if (function_exists('g2ml_captchaCheck'))
        {
            $captchaOutcome = g2ml_captchaCheck($_POST);
        }

        if ($captchaOutcome !== 'passed' && $captchaOutcome !== 'not_configured')
        {
            if ($captchaOutcome === 'unavailable') {
                $captchaMessageKey = 'captcha.error_unavailable';
                $captchaMessage    = 'We could not check the CAPTCHA just now. Please try again in a few minutes.';
            } else {
                $captchaMessageKey = 'forgot_password.error_captcha';
                $captchaMessage    = 'CAPTCHA verification failed. Please try again.';
            }

            if (function_exists('__')) {
                $formError = __($captchaMessageKey);
            } else {
                $formError = $captchaMessage;
            }
        }
        else
        {
            // Rate limit check (#212). This USED TO count rows in
            // tblActivityLog for logAction = 'password_reset_request'. That
            // table is written by logActivity(), which SKIPS most actions
            // for a visitor who has sent Do Not Track — and
            // 'password_reset_request' was never on activity_logger.php's
            // short "always log" list — so a visitor with Do Not Track on
            // could request unlimited resets no matter how the limit was
            // set. tblFormAttempts (web/_functions/form_rate_limit.php)
            // records every attempt with no DNT check at all, which closes
            // that gap. The message shown on refusal is unchanged.
            // 'unavailable' (also used if the limiter is not loaded) refuses.
            $resetAttempt = 'unavailable';

            if (function_exists('g2ml_formRateLimitTake'))
            {
                $resetAttempt = g2ml_formRateLimitTake(
                    'password_reset',
                    (int) getSetting('security.password_reset_max_per_ip_per_hour', 5)
                );
            }

            if ($resetAttempt === 'unavailable')
            {
                if (function_exists('__')) {
                    $formError = __('form.error_unavailable');
                } else {
                    $formError = 'We cannot process this form just now. Please try again later.';
                }
            }
            elseif ($resetAttempt === 'limited')
            {
                if (function_exists('__')) {
                    $formError = __('forgot_password.error_rate_limit');
                } else {
                    $formError = 'Too many reset requests. Please try again later.';
                }
            }
            else
            {
                $email = trim($_POST['email'] ?? '');

                if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false)
                {
                    $emailError = g2ml_words('errors.field_email', 'Enter an email address, for example name@example.com.');

                    if (function_exists('__')) {
                        $formError = __('forgot_password.error_email');
                    } else {
                        $formError = 'Please enter a valid email address.';
                    }
                }
                else
                {
                    // Always returns success (enumeration prevention)
                    generatePasswordResetToken($email);
                    $formSuccess = true;
                }
            }
        }
    }
}

// CAPTCHA box, and the security policy that lets the browser load it
$captchaWidget = ['type' => 'none', 'siteKey' => ''];

if (function_exists('g2ml_captchaPrepareWidget'))
{
    $captchaWidget = g2ml_captchaPrepareWidget();
}

$captchaType      = $captchaWidget['type'];
$turnstileSiteKey = $captchaWidget['siteKey'];
$recaptchaSiteKey = $captchaWidget['siteKey'];
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center" aria-labelledby="forgot-heading">
    <div class="container">
        <h1 id="forgot-heading" class="display-4 fw-bold">
            <?php if (function_exists('__')) { echo __('forgot_password.heading'); } else { echo 'Forgot Password'; } ?>
        </h1>
        <p class="lead text-body-secondary">
            <?php if (function_exists('__')) { echo __('forgot_password.subtitle'); } else { echo "Enter your email and we'll send you a reset link."; } ?>
        </p>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Reset Request Form                                                      -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="form-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-5 col-md-7">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h2 id="form-heading" class="h5 mb-3">
                            <i class="fas fa-envelope" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('forgot_password.form_heading'); } else { echo 'Reset Your Password'; } ?>
                        </h2>

                        <?php if ($formSuccess) { ?>
                        <div class="alert alert-success" role="status">
                            <i class="fas fa-check-circle" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('forgot_password.success'); } else { echo 'If an account exists with that email, we\'ve sent a password reset link. Please check your inbox (and spam folder).'; } ?>
                        </div>
                        <div class="text-center">
                            <a href="/login" class="btn btn-primary">
                                <i class="fas fa-sign-in-alt" aria-hidden="true"></i>
                                <?php if (function_exists('__')) { echo __('forgot_password.back_to_login'); } else { echo 'Back to Login'; } ?>
                            </a>
                        </div>
                        <?php } else { ?>

                            <?php if ($formError !== '') { ?>
                            <div class="alert alert-danger" role="alert">
                                <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                                <?php echo g2ml_sanitiseOutput($formError); ?>
                            </div>
                            <?php } ?>

                            <form action="/forgot-password" method="POST" id="forgot-password-form" novalidate>
                                <?php echo g2ml_csrfField('forgot_password_form'); ?>

                                <?php
                                    if (function_exists('__')) {
                                        $fieldLabel = __('forgot_password.label_email');
                                    } else {
                                        $fieldLabel = 'Email Address';
                                    }
                                    if (function_exists('__')) {
                                        $fieldPlaceholder = __('forgot_password.placeholder_email');
                                    } else {
                                        $fieldPlaceholder = 'you@example.com';
                                    }
                                    if (isset($_POST['email']) && is_string($_POST['email'])) {
                                        $fieldValue = $_POST['email'];
                                    } else {
                                        $fieldValue = '';
                                    }
                                echo formField([
                                    'id'           => 'forgot-email',
                                    'name'         => 'email',
                                    'label' => $fieldLabel,
                                    'type'         => 'email',
                                    'placeholder' => $fieldPlaceholder,
                                    'required'     => true,
                                    'autocomplete' => 'email',
                                    'value' => $fieldValue,
                                    'error' => $emailError,
                                ]);
                                ?>

                                <?php if ($captchaType === 'turnstile') { ?>
                                <div class="cf-turnstile mb-3"
                                     data-sitekey="<?php echo g2ml_sanitiseOutput($turnstileSiteKey); ?>"
                                     data-theme="auto">
                                </div>
                                <?php } elseif ($captchaType === 'recaptcha') { ?>
                                <div class="g-recaptcha mb-3"
                                     data-sitekey="<?php echo g2ml_sanitiseOutput($recaptchaSiteKey); ?>">
                                </div>
                                <?php } ?>

                                <div class="d-grid mb-3">
                                    <button type="submit" class="btn btn-primary btn-lg">
                                        <i class="fas fa-paper-plane" aria-hidden="true"></i>
                                        <?php if (function_exists('__')) { echo __('forgot_password.submit_button'); } else { echo 'Send Reset Link'; } ?>
                                    </button>
                                </div>

                                <p class="text-center text-body-secondary small mb-0">
                                    <?php if (function_exists('__')) { echo __('forgot_password.remember_password'); } else { echo 'Remember your password?'; } ?>
                                    <a href="/login"><?php if (function_exists('__')) { echo __('forgot_password.login_link'); } else { echo 'Log in'; } ?></a>
                                </p>
                            </form>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php
// Load CAPTCHA JS SDK if needed
if ($captchaType === 'turnstile') {
?>
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
<?php } elseif ($captchaType === 'recaptcha') { ?>
<script src="https://www.google.com/recaptcha/api.js" async defer></script>
<?php } ?>
