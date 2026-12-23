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
 * 📝 Go2My.Link — Registration Page (Component A)
 * ============================================================================
 *
 * User registration form with CSRF protection, password validation, CAPTCHA,
 * and email verification. Follows the contact form pattern.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.5.0
 * @since      Phase 4
 * ============================================================================
 */

// Redirect if already authenticated: to this copy's own addresses, never
// another copy's (#158, D-057). The live site goes to the dashboard; a test
// copy to its own /test-sites page (main_site_url.php).
if (function_exists('isAuthenticated') && isAuthenticated())
{
    $signedInAddress = 'https://admin.go2my.link/'; // The live dashboard, when the helper is missing.

    if (function_exists('g2ml_afterSignInAddress')) // The copy-aware helper is loaded.
    {
        $signedInAddress = g2ml_afterSignInAddress('/'); // This copy's address.
    }

    header('Location: ' . $signedInAddress); // Sent there.
    exit; // Nothing else runs.
}

// Kept out of search results (#282).
$pageRobots = 'noindex, nofollow';

// The page title and description for the browser: the translated words, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('register.title');
} else {
    $pageTitle = 'Create Account';
}
if (function_exists('__')) {
    $pageDesc = __('register.description');
} else {
    $pageDesc = 'Sign up for a free Go2My.Link account.';
}

// A box counts as ticked only when it was sent with its own value. Read before
// any check, so a form drawn again keeps what the person ticked (#355).
$termsAccepted = (isset($_POST['accept_terms']) && $_POST['accept_terms'] === '1');
// The same for the age box.
$ageConfirmed  = (isset($_POST['confirm_age']) && $_POST['confirm_age'] === '1');

// ============================================================================
// Process form submission
// ============================================================================

$formError   = '';
$confirmError = '';
// The messages beside the two boxes that must be ticked (#355).
$termsError   = '';
// The one beside the age box.
$ageError     = '';
$formSuccess = false;
// False when the account was made but the confirmation e-mail was not sent.
$verificationSent = true;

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

    if (!g2ml_validateCSRFToken($csrfToken, 'register_form'))
    {
        // Put back only what passes the checks in form_refill.php (D-094);
        // anything else posted is removed, so the form shows nothing from
        // another website. Passwords are never put back.
        if (g2ml_formRefillPosted(['first_name', 'last_name', 'email']))
        {
            $formError = g2ml_formRefillNotice(); // Says what happened.
        }
        else // Not put back: the usual words.
        {
            $formError = g2ml_words('register.error_csrf', 'Your session has expired. Please reload the page and try again.');
        }

        // The two boxes are never ticked again for the person: agreeing to the
        // Terms and confirming an age must be done afresh (#355).
        $termsAccepted = false;
        $ageConfirmed  = false;
    }
    else
    {
        // Verify CAPTCHA if configured (web/_functions/captcha.php). Refused
        // unless it passed or no keys are set; also refused if that file did
        // not load.
        $captchaOutcome = 'unavailable';

        // Check the CAPTCHA when its helper is loaded; without the helper it stays "unavailable" and is refused.
        if (function_exists('g2ml_captchaCheck'))
        {
            $captchaOutcome = g2ml_captchaCheck($_POST);
        }

        // Refuse unless the CAPTCHA passed or no keys are set.
        if ($captchaOutcome !== 'passed' && $captchaOutcome !== 'not_configured')
        {
            if ($captchaOutcome === 'unavailable') {
                $captchaMessageKey = 'captcha.error_unavailable';
                $captchaMessage    = 'We could not check the CAPTCHA just now. Please try again in a few minutes.';
            } else {
                $captchaMessageKey = 'register.error_captcha';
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
            // Rate limit check (#212). Registration had no rate limit of any
            // kind before this fix — CAPTCHA (checked above) was the only
            // brake, and only once CAPTCHA keys are configured. This counts
            // attempts per IP address in tblFormAttempts, which also counts
            // a visitor who has sent Do Not Track: the OTHER two forms this
            // file's pattern is shared with (contact, forgot-password) used
            // to count via tblActivityLog, which skips logging most actions
            // for exactly that visitor. See web/_functions/form_rate_limit.php.
            // 'unavailable' (also used if the limiter is not loaded) refuses.
            $registerAttempt = 'unavailable';

            // Take one place in the per-address hourly limit, when the limiter is loaded; without it the request is refused.
            if (function_exists('g2ml_formRateLimitTake'))
            {
                $registerAttempt = g2ml_formRateLimitTake(
                    'register',
                    (int) getSetting('security.register_max_per_ip_per_hour', 10)
                );
            }

            if ($registerAttempt === 'unavailable')
            {
                if (function_exists('__')) {
                    $formError = __('form.error_unavailable');
                } else {
                    $formError = 'We cannot process this form just now. Please try again later.';
                }
            }
            elseif ($registerAttempt === 'limited')
            {
                if (function_exists('__')) {
                    $formError = __('register.error_rate_limit');
                } else {
                    $formError = 'Too many sign-ups from your network in the last hour. Please try again later.';
                }
            }
            else
            {
                // Extract fields
                if (isset($_POST['first_name'])) // The form sent a first name.
                {
                    $registerPostedFirstName = $_POST['first_name']; // Use what was sent.
                }
                else // The form sent no first name.
                {
                    $registerPostedFirstName = ''; // Treat it as empty.
                }
                $firstName = trim(g2ml_sanitiseInput($registerPostedFirstName)); // The input cleaner removes tags, then blank characters at either end are removed.
                if (isset($_POST['last_name'])) // The form sent a last name.
                {
                    $registerPostedLastName = $_POST['last_name']; // Use what was sent.
                }
                else // The form sent no last name.
                {
                    $registerPostedLastName = ''; // Treat it as empty.
                }
                $lastName = trim(g2ml_sanitiseInput($registerPostedLastName)); // The input cleaner removes tags, then blank characters at either end are removed.
                if (isset($_POST['email'])) // The form sent an address.
                {
                    $registerPostedEmail = $_POST['email']; // Use what was sent.
                }
                else // The form sent no address.
                {
                    $registerPostedEmail = ''; // Treat it as empty.
                }
                $email = trim($registerPostedEmail); // Without blank characters at either end.
                if (isset($_POST['password'])) // The form sent a password.
                {
                    $password = $_POST['password']; // Use it exactly as sent (it is never trimmed).
                }
                else // The form sent no password.
                {
                    $password = ''; // Treat it as empty.
                }
                if (isset($_POST['confirm_password'])) // The form sent the repeated password.
                {
                    $confirmPassword = $_POST['confirm_password']; // Use it exactly as sent (it is never trimmed).
                }
                else // The form sent no repeated password.
                {
                    $confirmPassword = ''; // Treat it as empty.
                }

                // Every problem found below, so all are said at once.
                $fieldErrors = [];

                // Check passwords match
                if ($password !== $confirmPassword)
                {
                    $confirmError = g2ml_words('register.error_password_mismatch', 'Passwords do not match.');
                    // Add it to the list shown at the top.
                    $fieldErrors[] = $confirmError;
                }

                // The Terms box must be ticked (D-084).
                if (!$termsAccepted)
                {
                    // The message beside the box.
                    $termsError = g2ml_words('register.error_terms', 'Tick the box to accept the Terms and confirm that you have read the Privacy Policy.');
                    // Add it to the list shown at the top.
                    $fieldErrors[] = $termsError;
                }

                // The age box must be ticked (D-085).
                if (!$ageConfirmed)
                {
                    // The message beside the box.
                    $ageError = g2ml_words('register.error_age', 'Tick the box to confirm that you are 16 or over. You must be 16 or over to create an account.');
                    // Add it to the list shown at the top.
                    $fieldErrors[] = $ageError;
                }

                // Any problem: no account is made.
                if ($fieldErrors !== [])
                {
                    // One message at the top of the form.
                    $formError = implode(' ', $fieldErrors);
                }
                else
                {
                    // Attempt registration
                    $result = registerUser($email, $password, $firstName, $lastName, $termsAccepted, $ageConfirmed);

                    if ($result['success'])
                    {
                        // Send the confirmation e-mail and note whether it went.
                        // The account cannot sign in until its link is clicked
                        // (#350), so a failure has to be said.
                        $verificationSent = g2ml_sendVerificationEmail($email, $firstName, $result['verifyToken']);

                        // The account was made: show the confirmation instead of the form.
                        $formSuccess = true;
                    }
                    else
                    {
                        $formError = $result['error'];
                    }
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

// Hand the chosen type and site key to the page below; both site keys hold the same value and only the one for the chosen type is used.
$captchaType      = $captchaWidget['type'];
$turnstileSiteKey = $captchaWidget['siteKey'];
$recaptchaSiteKey = $captchaWidget['siteKey'];
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center" aria-labelledby="register-heading">
    <div class="container">
        <h1 id="register-heading" class="display-4 fw-bold">
            <?php if (function_exists('__')) { echo __('register.heading'); } else { echo 'Create Your Account'; } // The page heading: translated, or built-in English when translation is not loaded. ?>
        </h1>
        <p class="lead text-body-secondary">
            <?php if (function_exists('__')) { echo __('register.subtitle'); } else { echo 'Sign up to manage your short links, view analytics, and more.'; } ?>
        </p>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Registration Form                                                       -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="form-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-6 col-md-8">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h2 id="form-heading" class="h5 mb-3">
                            <i class="fas fa-user-plus" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('register.form_heading'); } else { echo 'Sign Up'; } // The form heading: translated, or built-in English when translation is not loaded. ?>
                        </h2>

                        <?php if ($formSuccess) { ?>
                        <?php if ($verificationSent) { // The usual case. ?>
                        <div class="alert alert-success" role="status">
                            <i class="fas fa-check-circle" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('register.success'); } else { echo 'Account created! Please check your email to verify your address, then log in.'; } ?>
                        </div>
                        <?php } else { // The account exists, but no e-mail went. ?>
                        <div class="alert alert-warning" role="alert">
                            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput(g2ml_words('register.success_not_sent', 'Your account was created, but we could not send the confirmation email. You cannot log in until your address is confirmed. Ask for a new link in a few minutes, or contact us if it still does not arrive.')); // What to do next. ?>
                        </div>
                        <?php } // End of the two messages. ?>
                        <div class="d-flex flex-wrap justify-content-center gap-2">
                            <a href="/resend-verification" class="btn btn-outline-primary">
                                <i class="fas fa-paper-plane" aria-hidden="true"></i>
                                <?php echo g2ml_sanitiseOutput(g2ml_words('resend.link', 'Send a new link')); // The button's words. ?>
                            </a>
                            <?php if (!$verificationSent) { // A person to ask when e-mail fails. ?>
                            <a href="/contact" class="btn btn-outline-secondary">
                                <?php echo g2ml_sanitiseOutput(g2ml_words('resend.contact', 'Contact Us')); // The button's words. ?>
                            </a>
                            <?php } // End of the contact button. ?>
                            <a href="/login" class="btn btn-primary">
                                <i class="fas fa-sign-in-alt" aria-hidden="true"></i>
                                <?php if (function_exists('__')) { echo __('register.go_to_login'); } else { echo 'Go to Login'; } ?>
                            </a>
                        </div>
                        <?php } else { ?>

                            <?php if ($formError !== '') { // The error shown after a refused attempt, when there is one. ?>
                            <div class="alert alert-danger" role="alert">
                                <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                                <?php echo g2ml_sanitiseOutput($formError); ?>
                            </div>
                            <?php } ?>

                            <form action="/register" method="POST" id="register-form" novalidate>
                                <?php echo g2ml_csrfField('register_form'); // The hidden security token that proves the form came from this site. ?>

                                <div class="row">
                                    <div class="col-md-6">
                                        <?php
                                            // The first name field's label, hint and starting value (what was typed before a refused attempt), then the field itself.
                                            if (function_exists('__')) {
                                                $fieldLabel = __('register.label_first_name');
                                            } else {
                                                $fieldLabel = 'First Name';
                                            }
                                            if (function_exists('__')) {
                                                $fieldPlaceholder = __('register.placeholder_first_name');
                                            } else {
                                                $fieldPlaceholder = 'John';
                                            }
                                            if (isset($_POST['first_name']) && is_string($_POST['first_name'])) {
                                                $fieldValue = $_POST['first_name'];
                                            } else {
                                                $fieldValue = '';
                                            }
                                        echo formField([
                                            'id'           => 'reg-first-name',
                                            'name'         => 'first_name',
                                            'label' => $fieldLabel,
                                            'type'         => 'text',
                                            'placeholder' => $fieldPlaceholder,
                                            'required'     => true,
                                            'autocomplete' => 'given-name',
                                            'value' => $fieldValue,
                                        ]);
                                        ?>
                                    </div>
                                    <div class="col-md-6">
                                        <?php
                                            if (function_exists('__')) {
                                                $fieldLabel = __('register.label_last_name');
                                            } else {
                                                $fieldLabel = 'Last Name';
                                            }
                                            if (function_exists('__')) {
                                                $fieldPlaceholder = __('register.placeholder_last_name');
                                            } else {
                                                $fieldPlaceholder = 'Doe';
                                            }
                                            if (isset($_POST['last_name']) && is_string($_POST['last_name'])) {
                                                $fieldValue = $_POST['last_name'];
                                            } else {
                                                $fieldValue = '';
                                            }
                                        echo formField([
                                            'id'           => 'reg-last-name',
                                            'name'         => 'last_name',
                                            'label' => $fieldLabel,
                                            'type'         => 'text',
                                            'placeholder' => $fieldPlaceholder,
                                            'required'     => true,
                                            'autocomplete' => 'family-name',
                                            'value' => $fieldValue,
                                        ]);
                                        ?>
                                    </div>
                                </div>

                                <?php
                                    // The email field's label, hint and starting value (what was typed before a refused attempt), then the field itself.
                                    if (function_exists('__')) {
                                        $fieldLabel = __('register.label_email');
                                    } else {
                                        $fieldLabel = 'Email Address';
                                    }
                                    if (function_exists('__')) {
                                        $fieldPlaceholder = __('register.placeholder_email');
                                    } else {
                                        $fieldPlaceholder = 'you@example.com';
                                    }
                                    if (isset($_POST['email']) && is_string($_POST['email'])) {
                                        $fieldValue = $_POST['email'];
                                    } else {
                                        $fieldValue = '';
                                    }
                                echo formField([
                                    'id'           => 'reg-email',
                                    'name'         => 'email',
                                    'label' => $fieldLabel,
                                    'type'         => 'email',
                                    'placeholder' => $fieldPlaceholder,
                                    'required'     => true,
                                    'autocomplete' => 'email',
                                    'value' => $fieldValue,
                                ]);

                                    // The password field's label, hint and help text, then the field itself.
                                    if (function_exists('__')) {
                                        $fieldLabel = __('register.label_password');
                                    } else {
                                        $fieldLabel = 'Password';
                                    }
                                    if (function_exists('__')) {
                                        $fieldPlaceholder = __('register.placeholder_password');
                                    } else {
                                        $fieldPlaceholder = 'At least 8 characters';
                                    }
                                    if (function_exists('__')) {
                                        $fieldHelpText = __('register.password_help');
                                    } else {
                                        $fieldHelpText = 'Minimum 8 characters with at least one uppercase letter, one lowercase letter, and one number.';
                                    }
                                echo formField([
                                    'id'           => 'reg-password',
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
                                        $fieldLabel = __('register.label_confirm_password');
                                    } else {
                                        $fieldLabel = 'Confirm Password';
                                    }
                                    if (function_exists('__')) {
                                        $fieldPlaceholder = __('register.placeholder_confirm_password');
                                    } else {
                                        $fieldPlaceholder = 'Re-enter your password';
                                    }
                                echo formField([
                                    'id'           => 'reg-confirm-password',
                                    'name'         => 'confirm_password',
                                    'error'        => $confirmError,
                                    'label' => $fieldLabel,
                                    'type'         => 'password',
                                    'placeholder' => $fieldPlaceholder,
                                    'required'     => true,
                                    'autocomplete' => 'new-password',
                                ]);
                                ?>

                                <?php
                                // The Terms link opens in a new tab, so nothing typed is lost.
                                $termsLink = '<a href="/legal/terms" target="_blank" rel="noopener">'
                                    . g2ml_sanitiseOutput(g2ml_words('register.terms_link', 'Terms')) . newTabNotice() . '</a>';
                                // The Privacy Policy link, in the same way.
                                $privacyLink = '<a href="/legal/privacy" target="_blank" rel="noopener">'
                                    . g2ml_sanitiseOutput(g2ml_words('register.privacy_link', 'Privacy Policy')) . newTabNotice() . '</a>';
                                // The sentence, made safe, with the two links put into it.
                                $termsLabel = str_replace(
                                    ['{terms}', '{privacy}'],
                                    [$termsLink, $privacyLink],
                                    g2ml_sanitiseOutput(g2ml_words('register.accept_terms', 'I accept the {terms} and have read the {privacy}'))
                                );
                                // The two boxes: name, id, label, whether ticked, and message.
                                $consentBoxes = [
                                    // Acceptance of the Terms.
                                    ['accept_terms', 'reg-accept-terms', $termsLabel, $termsAccepted, $termsError],
                                    // Confirmation of age.
                                    ['confirm_age', 'reg-confirm-age', g2ml_sanitiseOutput(g2ml_words('register.confirm_age', 'I confirm that I am 16 or over')), $ageConfirmed, $ageError],
                                ];

                                // Draw each box. Neither is ticked unless the person ticked it.
                                foreach ($consentBoxes as [$boxName, $boxID, $boxLabel, $boxTicked, $boxError])
                                {
                                    // The extra attributes of this box.
                                    $boxState = '';
                                    // The styling of this box.
                                    $boxClass = 'form-check-input';

                                    // Keep the person's own tick.
                                    if ($boxTicked)
                                    {
                                        // Draw it ticked.
                                        $boxState .= ' checked';
                                    }

                                    // Tie a message to its box.
                                    if ($boxError !== '')
                                    {
                                        // Mark it as wrong, point to the message and move the keyboard there.
                                        $boxState .= ' aria-invalid="true" aria-describedby="' . $boxID . '-error" autofocus';
                                        // Show it as wrong.
                                        $boxClass .= ' is-invalid';
                                    }

                                    // The wrapper.
                                    echo '<div class="form-check mb-3">';
                                    // The box itself.
                                    echo '<input class="' . $boxClass . '" type="checkbox" value="1" id="' . $boxID . '" name="' . $boxName . '" required' . $boxState . '>';
                                    // Its label.
                                    echo '<label class="form-check-label" for="' . $boxID . '">' . $boxLabel . '</label>';

                                    // The message under the box.
                                    if ($boxError !== '')
                                    {
                                        // The summary above announces it, so this is not announced twice.
                                        echo '<div id="' . $boxID . '-error" class="invalid-feedback">' . g2ml_sanitiseOutput($boxError) . '</div>';
                                    }

                                    // Close the wrapper.
                                    echo '</div>';
                                }
                                ?>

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
                                    <button type="submit" class="btn btn-primary btn-lg">
                                        <i class="fas fa-user-plus" aria-hidden="true"></i>
                                        <?php if (function_exists('__')) { echo __('register.submit_button'); } else { echo 'Create Account'; } // The submit button's words: translated, or built-in English. ?>
                                    </button>
                                </div>

                                <p class="text-center text-body-secondary small mb-0">
                                    <?php if (function_exists('__')) { echo __('register.has_account'); } else { echo 'Already have an account?'; } // The prompt to sign in instead, with its link, translated or in built-in English. ?>
                                    <a href="/login"><?php if (function_exists('__')) { echo __('register.login_link'); } else { echo 'Log in'; } ?></a>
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
