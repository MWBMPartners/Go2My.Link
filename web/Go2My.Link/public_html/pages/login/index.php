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
 * 🔐 Go2My.Link — Login Page (Component A)
 * ============================================================================
 *
 * Login form with CSRF protection, CAPTCHA after N failed attempts,
 * account lockout display, and redirect-back support.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.5.0
 * @since      Phase 4
 * ============================================================================
 */

// Where a signed-in person goes when nothing else was asked for: this copy's
// own address, never another copy's (#158, D-057). The live site sends them
// to its dashboard; a test copy to its own /test-sites page.
$afterSignIn = 'https://admin.go2my.link/'; // The live dashboard, when the helper is missing.

if (function_exists('g2ml_afterSignInAddress')) // The copy-aware helper is loaded (main_site_url.php).
{
    $afterSignIn = g2ml_afterSignInAddress('/'); // This copy's address.
}

// On go2my.link only: a sign-in made to go back to a test site whose sign-in
// choice is "live" or "shared" (#158, D-111). The redirect value must be
// exactly /test-sites?copy=alpha, beta or rc.
$testSiteReturn = null; // The test site to go back to, if any.

if (isset($_GET['redirect']) && function_exists('g2ml_testSignInCopyFromReturn') && g2ml_testSignInLiveSideHere()) // Asked for, on the live copy.
{
    $testSiteReturn = g2ml_testSignInCopyFromReturn($_GET['redirect']); // Only the exact path counts.
}

// Redirect if already authenticated
if (function_exists('isAuthenticated') && isAuthenticated())
{
    if ($testSiteReturn === null) // The usual case.
    {
        header('Location: ' . $afterSignIn); // This copy's dashboard, or its /test-sites page.
        exit; // Nothing else runs.
    }

    // A test site set to "live" asks for the password again on go2my.link
    // every time (D-111), so the form is shown below. For any other choice the
    // page of test sites decides what can be offered.
    if (g2ml_testSignInMode($testSiteReturn) !== 'live')
    {
        header('Location: ' . g2ml_testSignInReturnPath($testSiteReturn)); // go2my.link's page of test sites.
        exit; // Nothing else runs.
    }
}

// Kept out of search results (#282).
$pageRobots = 'noindex, nofollow';

// The page title and description for the browser: the translated words, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('login.title');
} else {
    $pageTitle = 'Log In';
}
if (function_exists('__')) {
    $pageDesc = __('login.description');
} else {
    $pageDesc = 'Log in to your Go2My.Link account.';
}

// ============================================================================
// Determine if CAPTCHA should be shown (after N failed attempts from this IP)
// ============================================================================
// Failures are counted in tblFormAttempts, as a keyed hash of the address.
// They used to be counted from tblActivityLog, which is not written for a Do
// Not Track or Global Privacy Control visitor, or when analytics.log_activity
// is off (#332). If the count cannot be taken, the CAPTCHA is asked for.
// With no CAPTCHA site key there is nothing to show, so nothing is counted.
// ============================================================================

// How many failed attempts from this address are allowed before the CAPTCHA is asked for (a setting, 3 unless changed).
$captchaThreshold = (int) getSetting('auth.login_captcha_threshold', 3);

// With no CAPTCHA keys there is nothing to ask for, so nothing is counted.
$captchaConfigured = false;

// Is a CAPTCHA set up? Yes unless its settings say it is off; if the CAPTCHA helper did not load, it is assumed to be set up.
if (function_exists('g2ml_captchaConfig'))
{
    $captchaConfigured = (g2ml_captchaConfig()['state'] !== 'off');
}
else
{
    $captchaConfigured = true;
}

// Do not show the CAPTCHA unless the checks below say so.
$showCaptcha = false;

// When a CAPTCHA is set up, show it unless the failure count says it is not needed yet.
if ($captchaConfigured)
{
    $showCaptcha = true;

    // Let the failed-attempt count decide, when its helper is loaded; without the helper the CAPTCHA is always shown.
    if (function_exists('g2ml_loginCaptchaRequired'))
    {
        $showCaptcha = g2ml_loginCaptchaRequired($captchaThreshold);
    }
}

// ============================================================================
// Process form submission
// ============================================================================

$formError  = '';
$isLocked   = false;
$lockSeconds = 0;
// True after a right password on an unconfirmed account (#350).
$isUnconfirmed = false;

// Get redirect URL from query string (for post-login redirect). The safety
// rules live in g2ml_safePostLoginRedirect() (web/_functions/security.php),
// shared with the check after sign-in below.
$redirectURL = '';

// The page to go back to after signing in, if one was asked for, cleaned and checked by the safety rules.
if (isset($_GET['redirect']) && is_string($_GET['redirect']))
{
    $redirectURL = g2ml_safePostLoginRedirect(g2ml_sanitiseInput($_GET['redirect']));
}

// Flash message from registration or password reset
$flashMessage = '';

// The notice shown above the form after registering, resetting a password or confirming an address; built-in English when translation is not loaded.
if (isset($_GET['registered']) && $_GET['registered'] === '1')
{
    if (function_exists('__')) {
        $flashMessage = __('login.flash_registered');
    } else {
        $flashMessage = 'Account created! Please check your email to verify your address, then log in.';
    }
}
elseif (isset($_GET['reset']) && $_GET['reset'] === '1')
{
    if (function_exists('__')) {
        $flashMessage = __('login.flash_password_reset');
    } else {
        $flashMessage = 'Your password has been reset. You can now log in with your new password.';
    }
}
elseif (isset($_GET['verified']) && $_GET['verified'] === '1')
{
    if (function_exists('__')) {
        $flashMessage = __('login.flash_email_verified');
    } else {
        $flashMessage = 'Email verified successfully! You can now log in.';
    }
}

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

    if (!g2ml_validateCSRFToken($csrfToken, 'login_form'))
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
            $formError = g2ml_words('login.error_csrf', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        // Count this attempt before the password is tried, so many sent at
        // once cannot all slip under the threshold (#332).
        $loginAttemptUID = null;

        // Reserve this attempt in the count, when a CAPTCHA is set up and the helper is loaded, and learn whether the CAPTCHA is now needed.
        if ($captchaConfigured && function_exists('g2ml_loginAttemptReserve'))
        {
            $loginAttempt    = g2ml_loginAttemptReserve($captchaThreshold);
            $showCaptcha     = $loginAttempt['captchaRequired'];
            $loginAttemptUID = $loginAttempt['attemptUID'];
        }

        // Verify CAPTCHA if required
        $captchaValid   = true;
        $captchaOutcome = 'unavailable';

        if ($showCaptcha)
        {
            // web/_functions/captcha.php. Accepted only if it passed or no
            // keys are set; refused if that file did not load.
            if (function_exists('g2ml_captchaCheck'))
            {
                $captchaOutcome = g2ml_captchaCheck($_POST);
            }

            // The CAPTCHA counts as answered when it passed or no keys are set.
            $captchaValid = ($captchaOutcome === 'passed' || $captchaOutcome === 'not_configured');
        }

        if (!$captchaValid)
        {
            // The password was never tried, so this is not a failed sign-in.
            if (function_exists('g2ml_formRateLimitRelease'))
            {
                g2ml_formRateLimitRelease($loginAttemptUID);
            }

            // Choose the message: one for a CAPTCHA that could not be checked at all, another for a wrong answer.
            if ($captchaOutcome === 'unavailable') {
                $captchaMessageKey = 'captcha.error_unavailable';
                $captchaMessage    = 'We could not check the CAPTCHA just now. Please try again in a few minutes.';
            } else {
                $captchaMessageKey = 'login.error_captcha';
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
            if (isset($_POST['email'])) // The form sent an address.
            {
                $loginPostedEmail = $_POST['email']; // Use what was sent.
            }
            else // The form sent no address.
            {
                $loginPostedEmail = ''; // Treat it as empty.
            }
            $email    = trim($loginPostedEmail); // Without blank characters at either end.
            if (isset($_POST['password'])) // The form sent a password.
            {
                $password = $_POST['password']; // Use it exactly as sent (it is never trimmed).
            }
            else // The form sent no password.
            {
                $password = ''; // Treat it as empty.
            }

            // "Keep me signed in" (D-100): only an exact "1" counts as ticked.
            $staysSignedIn = (isset($_POST['stay_signed_in']) && $_POST['stay_signed_in'] === '1');

            // Someone already signed in who signs in again to open a test site
            // (#158, D-111): the sign-ins this browser holds now end once the
            // new one starts, so none is left open without a way to use it.
            $previousTokens = []; // Their tokens, from the session and the cookie.

            if (isset($_SESSION['session_token']) && is_string($_SESSION['session_token']) && $_SESSION['session_token'] !== '') // A sign-in in the session.
            {
                $previousTokens[] = $_SESSION['session_token']; // Its token.
            }

            if (function_exists('g2ml_signInCookieValue') && function_exists('g2ml_signInTokenShapeOK') && g2ml_signInTokenShapeOK(g2ml_signInCookieValue())) // A "Keep me signed in" cookie.
            {
                $previousTokens[] = g2ml_signInCookieValue(); // Its token.
            }

            // Try the sign-in. The result says whether it worked and, if not, why (locked, password reset needed, address not confirmed or an error message).
            $result = loginUser($email, $password, $staysSignedIn);

            // A successful sign-in is not counted. A forced password reset or an
            // unconfirmed address (#350) also means the password was right.
            if (($result['success'] || !empty($result['forcePasswordReset']) || !empty($result['emailUnconfirmed'])) && function_exists('g2ml_formRateLimitRelease'))
            {
                g2ml_formRateLimitRelease($loginAttemptUID);
            }

            if ($result['success'])
            {
                // The earlier sign-ins of this browser, other than the new one.
                $newToken = ''; // The new sign-in's token.

                if (isset($_SESSION['session_token']) && is_string($_SESSION['session_token'])) // Set by loginUser().
                {
                    $newToken = $_SESSION['session_token']; // Read it.
                }

                foreach ($previousTokens as $previousToken) // Each earlier one.
                {
                    if (!hash_equals($newToken, $previousToken)) // Not the new one.
                    {
                        dbUpdate('UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `sessionToken` = ?', 's', [hash('sha256', $previousToken)]); // Ended.
                    }
                }

                // Determine where to redirect: this copy's own address (#158).
                $postLoginRedirect = $afterSignIn;

                // No page to go back to, unless the form sent one.
                $postRedirect = '';

                // The form sent one as text: keep it only if it passes the safety rules.
                if (isset($_POST['redirect']) && is_string($_POST['redirect']))
                {
                    $postRedirect = g2ml_safePostLoginRedirect($_POST['redirect']);
                }

                // Use that page instead of the default one when there is one.
                if ($postRedirect !== '')
                {
                    $postLoginRedirect = $postRedirect;
                }

                // Back to a test site (#158, D-111): go2my.link's page of test
                // sites, with a one-time code that only this browser's session
                // can match, so it hands the sign-in over straight away.
                if ($testSiteReturn !== null)
                {
                    $postLoginRedirect = g2ml_testSignInReturnPath($testSiteReturn) . '&signed_in=' . g2ml_testSignInMarkFresh($testSiteReturn); // Straight back.
                }

                header('Location: ' . $postLoginRedirect);
                exit;
            }
            elseif (!empty($result['forcePasswordReset']))
            {
                // Forced password reset (e.g., after breach response)
                // 🛡️ Token is stored in $_SESSION['forced_reset_token'] by loginUser()
                // Redirect without token in URL to prevent leakage via Referer/logs/history
                header('Location: /reset-password?forced=1');
                exit;
            }
            else
            {
                $isLocked    = $result['locked'];

                if (!$isLocked) // A lock has its own warning box below, with the same words, so it is not said twice.
                {
                    $formError = $result['error']; // Why sign-in was refused.
                }

                $lockSeconds = $result['lockSeconds'];
                // Offer a new link only when this is why sign-in was refused.
                $isUnconfirmed = !empty($result['emailUnconfirmed']);
            }
        }
    }

    // The failure just made may have reached the threshold: show the CAPTCHA
    // on this very page, so the next attempt can answer it.
    if ($captchaConfigured && function_exists('g2ml_loginCaptchaRequired'))
    {
        $showCaptcha = g2ml_loginCaptchaRequired($captchaThreshold);
    }
}

// CAPTCHA box and its security policy, only when this page shows the box
$captchaWidget = ['type' => 'none', 'siteKey' => ''];

// Fetch the CAPTCHA box details when the box is to be shown and the helper is loaded.
if ($showCaptcha && function_exists('g2ml_captchaPrepareWidget'))
{
    $captchaWidget = g2ml_captchaPrepareWidget();
}

// Hand the chosen type and site key to the page below; both site keys hold the same value and only the one for the chosen type is used.
$captchaType      = $captchaWidget['type'];
$turnstileSiteKey = $captchaWidget['siteKey'];
$recaptchaSiteKey = $captchaWidget['siteKey'];
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center" aria-labelledby="login-heading">
    <div class="container">
        <h1 id="login-heading" class="display-4 fw-bold">
            <?php if (function_exists('__')) { echo __('login.heading'); } else { echo 'Log In'; } // The page heading: translated, or built-in English when translation is not loaded. ?>
        </h1>
        <p class="lead text-body-secondary">
            <?php if (function_exists('__')) { echo __('login.subtitle'); } else { echo 'Sign in to manage your short links and analytics.'; } ?>
        </p>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Login Form                                                              -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="form-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-5 col-md-7">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h2 id="form-heading" class="h5 mb-3">
                            <i class="fas fa-sign-in-alt" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('login.form_heading'); } else { echo 'Sign In'; } // The form heading: translated, or built-in English when translation is not loaded. ?>
                        </h2>

                        <?php if ($flashMessage !== '') { // The notice after registering, resetting a password or confirming an address, when there is one. ?>
                        <div class="alert alert-success" role="status">
                            <i class="fas fa-check-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput($flashMessage); ?>
                        </div>
                        <?php } ?>

                        <?php if ($testSiteReturn !== null) { // Signing in to go back to a test site (#158, D-111). ?>
                        <div class="alert alert-info" role="note">
                            <?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.login_return', 'After you sign in, you will be taken back to the {copy} test site.', ['copy' => g2ml_testSignInCopyLabel($testSiteReturn)])); // Where they will go. ?>
                        </div>
                        <?php } // End of the note. ?>

                        <?php if ($formError !== '') { // The error shown after a refused attempt, when there is one. ?>
                        <div class="alert alert-danger" role="alert">
                            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput($formError); ?>
                        </div>
                        <?php } ?>

                        <?php if ($isUnconfirmed) { // Right password, address not confirmed (#350). ?>
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <a href="/resend-verification" class="btn btn-outline-primary">
                                <i class="fas fa-paper-plane" aria-hidden="true"></i>
                                <?php echo g2ml_sanitiseOutput(g2ml_words('resend.link', 'Send a new link')); // The button's words. ?>
                            </a>
                            <a href="/contact" class="btn btn-outline-secondary">
                                <?php echo g2ml_sanitiseOutput(g2ml_words('resend.contact', 'Contact Us')); // For when no e-mail arrives. ?>
                            </a>
                        </div>
                        <?php } // End of the offer. ?>

                        <?php if ($isLocked) { // The warning that the account is locked, when it is. ?>
                        <div class="alert alert-warning" role="alert">
                            <i class="fas fa-lock" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('login.locked_message'); } else { echo 'Account temporarily locked. Please try again later or reset your password.'; } ?>
                        </div>
                        <?php } ?>

<?php // The form posts to /login and keeps the page to go back to in the address. ?>
                        <form action="/login<?php if ($redirectURL !== '') { echo '?redirect=' . urlencode($redirectURL); } ?>" method="POST" id="login-form" novalidate>
                            <?php echo g2ml_csrfField('login_form'); ?>

                            <?php if ($redirectURL !== '') { // Keep the page to go back to as a hidden field, when there is one. ?>
                            <input type="hidden" name="redirect" value="<?php echo g2ml_sanitiseOutput($redirectURL); ?>">
                            <?php } ?>

                            <?php
                                // The email field's label, hint and starting value (what was typed before a refused attempt), then the field itself.
                                if (function_exists('__')) {
                                    $fieldLabel = __('login.label_email');
                                } else {
                                    $fieldLabel = 'Email Address';
                                }
                                if (function_exists('__')) {
                                    $fieldPlaceholder = __('login.placeholder_email');
                                } else {
                                    $fieldPlaceholder = 'you@example.com';
                                }
                                if (isset($_POST['email']) && is_string($_POST['email'])) {
                                    $fieldValue = $_POST['email'];
                                } else {
                                    $fieldValue = '';
                                }
                            echo formField([
                                'id'           => 'login-email',
                                'name'         => 'email',
                                'label' => $fieldLabel,
                                'type'         => 'email',
                                'placeholder' => $fieldPlaceholder,
                                'required'     => true,
                                'autocomplete' => 'email',
                                'value' => $fieldValue,
                            ]);

                                // The password field's label and hint, then the field itself.
                                if (function_exists('__')) {
                                    $fieldLabel = __('login.label_password');
                                } else {
                                    $fieldLabel = 'Password';
                                }
                                if (function_exists('__')) {
                                    $fieldPlaceholder = __('login.placeholder_password');
                                } else {
                                    $fieldPlaceholder = 'Your password';
                                }
                            echo formField([
                                'id'           => 'login-password',
                                'name'         => 'password',
                                'label' => $fieldLabel,
                                'type'         => 'password',
                                'placeholder' => $fieldPlaceholder,
                                'required'     => true,
                                'autocomplete' => 'current-password',
                            ]);

                            // "Keep me signed in" (#368, D-100): unticked unless the person
                            // ticked it on the form just sent, so a refused attempt does not
                            // make them tick it again (WCAG 3.3.7).
                            $staySignedInTicked = (isset($_POST['stay_signed_in']) && $_POST['stay_signed_in'] === '1');

                            // How long a ticked sign-in lasts, from the setting (D-099).
                            $staySignedInDays = G2ML_SIGNIN_DEFAULT_DAYS;

                            // The settings are loaded on every real page.
                            if (function_exists('getSetting'))
                            {
                                $staySignedInDays = g2ml_signInDaysFrom(getSetting('security.signin_lifetime_days', G2ML_SIGNIN_DEFAULT_DAYS)); // Checked.
                            }
                            ?>

                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" name="stay_signed_in" id="login-stay-signed-in" value="1" aria-describedby="login-stay-signed-in-help"<?php if ($staySignedInTicked) { echo ' checked="checked"'; } // Never ticked to begin with (D-100). ?>>
                                <label class="form-check-label" for="login-stay-signed-in">
                                    <?php echo g2ml_sanitiseOutput(g2ml_words('login.stay_signed_in', 'Keep me signed in')); // The box's words. ?>
                                </label>
                                <div id="login-stay-signed-in-help" class="form-text">
                                    <?php echo g2ml_sanitiseOutput(g2ml_words('login.stay_signed_in_help', 'You stay signed in on this browser, even after closing it, until you sign out or have not used the site for {days} days. Staff accounts are signed out sooner. Do not tick this on a shared or public computer.', ['days' => $staySignedInDays])); // What it does, and when not to use it. ?>
                                </div>
                            </div>

                            <div class="d-flex justify-content-end mb-3">
                                <a href="/forgot-password" class="small">
                                    <?php if (function_exists('__')) { echo __('login.forgot_password'); } else { echo 'Forgot password?'; } // The link to the password-reset page, translated or in built-in English. ?>
                                </a>
                            </div>

                            <?php if ($captchaType === 'turnstile') { // The CAPTCHA box for the kind in use, Cloudflare Turnstile or Google reCAPTCHA; nothing when there is none. ?>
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
<?php // The submit button, switched off while the account is locked. ?>
                                <button type="submit" class="btn btn-primary btn-lg" <?php if ($isLocked) { echo 'disabled'; } ?>>
                                    <i class="fas fa-sign-in-alt" aria-hidden="true"></i>
                                    <?php if (function_exists('__')) { echo __('login.submit_button'); } else { echo 'Log In'; } ?>
                                </button>
                            </div>

                            <p class="text-center text-body-secondary small mb-0">
                                <?php if (function_exists('__')) { echo __('login.no_account'); } else { echo "Don't have an account?"; } // The prompt to sign up, translated or in built-in English. ?>
                                <a href="/register"><?php if (function_exists('__')) { echo __('login.register_link'); } else { echo 'Sign up'; } ?></a>
                            </p>
                        </form>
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
