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
 * 📨 Go2My.Link — Send the Address-Confirmation Link Again (Component A)
 * ============================================================================
 *
 * The confirmation link lasts 24 hours. This page sends a new one.
 *
 * After a request that is accepted, the page says the same thing whether the
 * address has an account waiting to be confirmed, a confirmed account, or no
 * account at all, and whether or not the e-mail could be sent. It therefore
 * does not tell a stranger which addresses have accounts. Requests are limited
 * per connection (tblFormAttempts, setting
 * security.verify_resend_max_per_ip_per_hour) and ask for the CAPTCHA where
 * one is set up. Each account is also sent at most one link per waiting time
 * (setting security.verify_resend_cooldown_seconds, #350).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @since      #293
 * ============================================================================
 */

// Kept out of search results (#282).
$pageRobots = 'noindex, nofollow';

// The page title and description for the browser, from the site's words with built-in English as the fall-back.
$pageTitle = g2ml_words('resend.title', 'Send a New Confirmation Link');
$pageDesc  = g2ml_words('resend.description', 'Get a new link to confirm your email address.');

// ============================================================================
// Process form submission
// ============================================================================

// Start with no error, no success and no field error.
$formError   = '';
$formSuccess = false;
$emailError  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST')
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

    if (!g2ml_validateCSRFToken($csrfToken, 'resend_verification_page_form'))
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
            $formError = g2ml_words('resend.error_csrf', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        // Refused unless the CAPTCHA passed or no keys are set; also refused
        // if captcha.php did not load.
        $captchaOutcome = 'unavailable';

        // Check the CAPTCHA when its helper is loaded; without the helper it stays "unavailable" and is refused.
        if (function_exists('g2ml_captchaCheck'))
        {
            $captchaOutcome = g2ml_captchaCheck($_POST);
        }

        if ($captchaOutcome !== 'passed' && $captchaOutcome !== 'not_configured')
        {
            if ($captchaOutcome === 'unavailable') {
                $formError = g2ml_words('captcha.error_unavailable', 'We could not check the CAPTCHA just now. Please try again in a few minutes.');
            } else {
                $formError = g2ml_words('captcha.error_failed', 'CAPTCHA verification failed. Please try again.');
            }
        }
        else
        {
            // 'unavailable' (also used if the limiter is not loaded) refuses.
            $resendAttempt = 'unavailable';

            // Take one place in the per-address hourly limit, when the limiter is loaded; without it the request is refused.
            if (function_exists('g2ml_formRateLimitTake'))
            {
                $resendAttempt = g2ml_formRateLimitTake(
                    'verify_resend',
                    (int) getSetting('security.verify_resend_max_per_ip_per_hour', 5)
                );
            }

            // Say why the request was refused, or carry on when the limit allows it.
            if ($resendAttempt === 'unavailable')
            {
                $formError = g2ml_words('form.error_unavailable', 'We cannot process this form just now. Please try again later.');
            }
            elseif ($resendAttempt === 'limited')
            {
                $formError = g2ml_words('resend.error_rate_limit', 'Too many requests from your network in the last hour. Please try again later.');
            }
            else
            {
                $email = trim(g2ml_postedText('email'));

                if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false)
                {
                    $emailError = g2ml_words('errors.field_email', 'Enter an email address, for example name@example.com.');
                    $formError  = $emailError;
                }
                else
                {
                    // The result is deliberately not looked at: see the top of
                    // this file. Where the server allows, the work is done after
                    // the answer is sent, so its length shows nothing (#350).
                    g2ml_afterResponse(function () use ($email): void
                    {
                        // Look the account up and send the link if one is due.
                        g2ml_resendVerification($email);
                    }, g2ml_responseFinisher());
                    $formSuccess = true;
                }
            }
        }
    }
}

// CAPTCHA box, and the security policy that lets the browser load it
$captchaWidget = ['type' => 'none', 'siteKey' => ''];

// Fetch the CAPTCHA box details when the helper is loaded.
if (function_exists('g2ml_captchaPrepareWidget'))
{
    $captchaWidget = g2ml_captchaPrepareWidget();
}

// Hand the chosen type and site key to the page below.
$captchaType = $captchaWidget['type'];
$captchaKey  = $captchaWidget['siteKey'];
?>

<section class="page-header text-center" aria-labelledby="resend-heading">
    <div class="container">
        <h1 id="resend-heading" class="display-4 fw-bold">
            <?php echo g2ml_sanitiseOutput(g2ml_words('resend.heading', 'Confirm Your Email')); // The page heading, from the site's words with built-in English as the fall-back. ?>
        </h1>
        <p class="lead text-body-secondary">
            <?php echo g2ml_sanitiseOutput(g2ml_words('resend.subtitle', 'Enter the email address you registered with.')); ?>
        </p>
    </div>
</section>

<section class="py-5" aria-labelledby="resend-form-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-5 col-md-7">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h2 id="resend-form-heading" class="h5 mb-3">
                            <i class="fas fa-paper-plane" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput(g2ml_words('resend.title', 'Send a New Confirmation Link')); // The form heading, from the site's words with built-in English as the fall-back. ?>
                        </h2>

                        <?php if ($formSuccess) { // After a request that was accepted, show the confirmation and the buttons that follow; otherwise show the form. ?>
                        <div class="alert alert-success" role="status">
                            <i class="fas fa-check-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput(g2ml_words('resend.success_wait', 'If an account with that address is waiting to be confirmed, we send it a new link, unless one was sent in the last few minutes. Please check your inbox and spam folder. If nothing arrives, wait a few minutes and try again, or contact us.')); ?>
                        </div>
                        <div class="d-flex flex-wrap justify-content-center gap-2">
                            <a href="/login" class="btn btn-primary">
                                <i class="fas fa-sign-in-alt" aria-hidden="true"></i>
                                <?php echo g2ml_sanitiseOutput(g2ml_words('verify_email.go_to_login', 'Log In')); ?>
                            </a>
                            <a href="/contact" class="btn btn-outline-secondary">
                                <?php echo g2ml_sanitiseOutput(g2ml_words('resend.contact', 'Contact Us')); ?>
                            </a>
                        </div>
                        <?php } else { ?>

                            <?php if ($formError !== '') { // The error shown after a refused attempt, when there is one. ?>
                            <div class="alert alert-danger" role="alert">
                                <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                                <?php echo g2ml_sanitiseOutput($formError); ?>
                            </div>
                            <?php } ?>

                            <form action="/resend-verification" method="POST" id="resend-verification-form" novalidate>
                                <?php echo g2ml_csrfField('resend_verification_page_form'); // The hidden security token that proves the form came from this site. ?>

                                <?php
                                // The e-mail address field, filled with what was typed before a refused attempt.
                                echo formField([
                                    'id'           => 'resend-email',
                                    'name'         => 'email',
                                    'label'        => g2ml_words('resend.label_email', 'Email Address'),
                                    'type'         => 'email',
                                    'required'     => true,
                                    'autocomplete' => 'email',
                                    'value'        => g2ml_postedText('email'),
                                    'error'        => $emailError,
                                ]);
                                ?>

                                <?php if ($captchaType === 'turnstile') { // The CAPTCHA box for the kind in use, Cloudflare Turnstile or Google reCAPTCHA; nothing when there is none. ?>
                                <div class="cf-turnstile mb-3"
                                     data-sitekey="<?php echo g2ml_sanitiseOutput($captchaKey); ?>"
                                     data-theme="auto">
                                </div>
                                <?php } elseif ($captchaType === 'recaptcha') { ?>
                                <div class="g-recaptcha mb-3"
                                     data-sitekey="<?php echo g2ml_sanitiseOutput($captchaKey); ?>">
                                </div>
                                <?php } ?>

                                <div class="d-grid">
                                    <button type="submit" class="btn btn-primary btn-lg">
                                        <i class="fas fa-paper-plane" aria-hidden="true"></i>
                                        <?php echo g2ml_sanitiseOutput(g2ml_words('resend.submit', 'Send New Link')); // The submit button's words, from the site's words with built-in English as the fall-back. ?>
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

<?php
// Load CAPTCHA JS SDK if needed
if ($captchaType === 'turnstile') {
?>
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
<?php } elseif ($captchaType === 'recaptcha') { ?>
<script src="https://www.google.com/recaptcha/api.js" async defer></script>
<?php } ?>
