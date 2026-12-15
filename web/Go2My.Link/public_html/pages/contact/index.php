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
 * Go2My.Link — Contact Page (Component A)
 * ============================================================================
 *
 * Contact form with CSRF protection, optional CAPTCHA, and rate limiting.
 * Sends email via g2ml_sendEmail() (#212 — previously a raw PHP mail() call).
 * Every message is saved first, then e-mailed (#352, D-067).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.4.0
 * @since      Phase 3
 * ============================================================================
 */

// The page title and description for the browser: the translated words, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('contact.title');
} else {
    $pageTitle = 'Contact Us';
}
if (function_exists('__')) {
    $pageDesc = __('contact.description');
} else {
    $pageDesc = 'Get in touch with the Go2My.Link team.';
}

// Saving messages (#352). dirname() four levels up is the web folder.
require_once dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'contact_messages.php'; // Save, and record the e-mail.
// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php'; // Loaded here too.

// Process form submission (no-JS fallback)
$formSuccess = false;
// What is said after a message was taken; empty means the usual "sent".
$formNotice  = ''; // Set after sending.
// The colour of that box: success, or warning when something did not work.
$formNoticeClass = 'success'; // Set after sending.
$formError   = '';

// What the visitor typed, kept so a failed send does not wipe the form (#286).
// Raw values on purpose: formField() below escapes each one exactly once.
// A field posted as something other than plain text (an array, for example)
// is treated as empty.
$postedValues = [
    'contact_name'    => '',
    'contact_email'   => '',
    'contact_subject' => '',
    'contact_message' => '',
];

// Problems tied to one field, shown under that field (#293).
$fieldErrors = [];

// Only a sent form needs work: keep what was typed, check the security token, then check and send the message.
if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    foreach (array_keys($postedValues) as $postedKey)
    {
        if (isset($_POST[$postedKey]) && is_string($_POST[$postedKey]))
        {
            $postedValues[$postedKey] = $_POST[$postedKey];
        }
    }

    // Validate CSRF token
    if (isset($_POST['_csrf_token'])) // The form sent a token.
    {
        $csrfToken = $_POST['_csrf_token']; // Check what was sent.
    }
    else // The form sent no token.
    {
        $csrfToken = ''; // Treat it as empty.
    }

    if (!g2ml_validateCSRFToken($csrfToken, 'contact_form'))
    {
        // Put back only what passes the checks in form_refill.php (D-094):
        // sent from this site, to the same person.
        $typedBack = g2ml_formTypedBack(array_keys($postedValues));

        // Each field: the value put back, or empty.
        foreach (array_keys($postedValues) as $postedKey)
        {
            $postedValues[$postedKey] = g2ml_formRefillText($typedBack, $postedKey);
        }

        if ($typedBack !== null) // Put back: say so.
        {
            $formError = g2ml_formRefillNotice();
        }
        else // Not put back: the usual words.
        {
            $formError = g2ml_words('contact.error_csrf', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        // Extract and validate fields
        if (isset($_POST['contact_name'])) // The form sent a name.
        {
            $postedContactName = $_POST['contact_name']; // Use what was sent.
        }
        else // The form sent no name.
        {
            $postedContactName = ''; // Treat it as empty.
        }
        $contactName = trim(g2ml_sanitiseInput($postedContactName)); // The input cleaner removes tags, then blank characters at either end are removed.
        if (isset($_POST['contact_email'])) // The form sent an e-mail address.
        {
            $postedContactEmail = $_POST['contact_email']; // Use what was sent.
        }
        else // The form sent no e-mail address.
        {
            $postedContactEmail = ''; // Treat it as empty.
        }
        $contactEmail = trim(g2ml_sanitiseInput($postedContactEmail)); // The input cleaner removes tags, then blank characters at either end are removed.
        if (isset($_POST['contact_subject'])) // The form sent a subject.
        {
            $postedContactSubject = $_POST['contact_subject']; // Use what was sent.
        }
        else // The form sent no subject.
        {
            $postedContactSubject = ''; // Treat it as empty.
        }
        $contactSubject = trim(g2ml_sanitiseInput($postedContactSubject)); // The input cleaner removes tags, then blank characters at either end are removed.
        if (isset($_POST['contact_message'])) // The form sent a message.
        {
            $postedContactMessage = $_POST['contact_message']; // Use what was sent.
        }
        else // The form sent no message.
        {
            $postedContactMessage = ''; // Treat it as empty.
        }
        $contactMessage = trim(g2ml_sanitiseInput($postedContactMessage)); // The input cleaner removes tags, then blank characters at either end are removed.

        // 🤖 Server-side CAPTCHA verification (web/_functions/captcha.php).
        // Refused unless it passed or no keys are set; also refused if that
        // file did not load.
        $captchaOutcome = 'unavailable';

        // Check the CAPTCHA when its helper is loaded; without the helper it stays "unavailable" and is refused.
        if (function_exists('g2ml_captchaCheck'))
        {
            $captchaOutcome = g2ml_captchaCheck($_POST);
        }

        // No CAPTCHA problem unless the check below finds one.
        $captchaError = '';

        // Refuse unless the CAPTCHA passed or no keys are set.
        if ($captchaOutcome !== 'passed' && $captchaOutcome !== 'not_configured')
        {
            if ($captchaOutcome === 'unavailable') {
                $captchaMessageKey = 'captcha.error_unavailable';
                $captchaMessage    = 'We could not check the CAPTCHA just now. Please try again in a few minutes.';
            } else {
                $captchaMessageKey = 'captcha.error_failed';
                $captchaMessage    = 'CAPTCHA verification failed. Please try again.';
            }

            // The CAPTCHA problem to show: translated, or built-in English when translation is not loaded.
            if (function_exists('__')) {
                $captchaError = __($captchaMessageKey);
            } else {
                $captchaError = $captchaMessage;
            }
        }

        // Decide what to do, in this order: a CAPTCHA problem, a missing field, a bad address, something too long, or go on to the rate limit and sending.
        if ($captchaError !== '')
        {
            $formError = $captchaError;
        }
        elseif ($contactName === '' || $contactEmail === '' || $contactMessage === '')
        {
            foreach (['contact_name' => $contactName, 'contact_email' => $contactEmail, 'contact_message' => $contactMessage] as $fieldName => $fieldText)
            {
                if ($fieldText === '')
                {
                    $fieldErrors[$fieldName] = g2ml_words('errors.field_required', 'Please fill in this field.');
                }
            }

            // The notice above the form for a missing field: translated, or built-in English when translation is not loaded.
            if (function_exists('__')) {
                $formError = __('contact.error_required');
            } else {
                $formError = 'Please fill in all required fields.';
            }
        }
        elseif (!filter_var($contactEmail, FILTER_VALIDATE_EMAIL))
        {
            $fieldErrors['contact_email'] = g2ml_words('errors.field_email', 'Enter an email address, for example name@example.com.');

            if (function_exists('__')) {
                $formError = __('contact.error_email');
            } else {
                $formError = 'Please enter a valid email address.';
            }
        }
        elseif (count(g2ml_contactMessageTooLong($contactName, $contactSubject, $contactMessage)) > 0) // Something is too long (#352).
        {
            // Checked before the rate limit, so this uses up no attempt. The
            // form keeps everything typed ($postedValues).
            $tooLong = g2ml_contactMessageTooLong($contactName, $contactSubject, $contactMessage); // Field => limit.

            // The words for each field that can be too long.
            if (isset($tooLong['contact_name'])) // The name.
            {
                $fieldErrors['contact_name'] = g2ml_words('errors.contact_name_long', 'Please shorten your name. It can be up to {max} characters.', ['max' => number_format($tooLong['contact_name'])]); // Say how long it may be.
            }

            if (isset($tooLong['contact_subject'])) // The subject.
            {
                $fieldErrors['contact_subject'] = g2ml_words('errors.contact_subject_long', 'Please shorten the subject. It can be up to {max} characters.', ['max' => number_format($tooLong['contact_subject'])]); // Say how long it may be.
            }

            if (isset($tooLong['contact_message'])) // The message.
            {
                $fieldErrors['contact_message'] = g2ml_words('errors.contact_message_long', 'Please shorten your message. It can be up to {max} characters.', ['max' => number_format($tooLong['contact_message'])]); // Say how long it may be.
            }

            // The notice above the form says every thing to shorten.
            $formError = implode(' ', $fieldErrors); // One sentence pair per field.
        }
        else
        {
            // Rate limit check (#212). This USED TO count rows in
            // tblActivityLog for logAction = 'contact_form'. That table is
            // written by logActivity(), which SKIPS most actions for a
            // visitor who has sent Do Not Track, and 'contact_form' was
            // never on activity_logger.php's short "always log" list — so a
            // visitor with Do Not Track on could send unlimited messages no
            // matter how the limit was set. tblFormAttempts
            // (web/_functions/form_rate_limit.php) records every attempt
            // with no DNT check at all, which closes that gap. The message
            // shown on refusal is unchanged.
            // 'unavailable' (also used if the limiter is not loaded) refuses.
            $contactAttempt = 'unavailable';

            // Take one place in the per-address hourly limit, when the limiter is loaded; without it the request is refused.
            if (function_exists('g2ml_formRateLimitTake'))
            {
                $contactAttempt = g2ml_formRateLimitTake(
                    'contact',
                    (int) getSetting('security.contact_max_per_ip_per_hour', 5)
                );
            }

            if ($contactAttempt === 'unavailable')
            {
                if (function_exists('__')) {
                    $formError = __('form.error_unavailable');
                } else {
                    $formError = 'We cannot process this form just now. Please try again later.';
                }
            }
            elseif ($contactAttempt === 'limited')
            {
                if (function_exists('__')) {
                    $formError = __('contact.error_rate_limit');
                } else {
                    $formError = 'Too many messages sent. Please try again later.';
                }
            }
            else
            {
                // Send email
                $recipient = getSetting('contact.email_recipient', 'support@go2my.link');

                // Strip CR/LF/NUL from the subject to prevent mail header injection.
                $safeSubject = str_replace(["\r", "\n", "\0"], '', $contactSubject);

                // The e-mail's subject: the visitor's subject after a fixed prefix, or a plain one when they gave none.
                if ($safeSubject !== '')
                {
                    $subject = '[Go2My.Link Contact] ' . $safeSubject;
                }
                else
                {
                    $subject = '[Go2My.Link Contact] New Message';
                }

                // Which copy of the site this is; test copies share the
                // database (D-029). Unknown counts as not live.
                $isLiveCopy = false; // Assume not.

                // environment.php answers it.
                if (function_exists('g2ml_cleanupAllowed')) // The function is loaded.
                {
                    $isLiveCopy = g2ml_cleanupAllowed(); // True only on the live copy.
                }

                // Saved BEFORE the e-mail (#352, D-067), so that a message is
                // not lost when sending fails. If saving fails the e-mail is
                // still sent.
                $savedUID = g2ml_contactMessageSave($contactName, $contactEmail, $contactSubject, $contactMessage, $isLiveCopy); // The number, or null.

                // Sent through the shared g2ml_sendEmail() (#212) instead of
                // a raw @mail() call, so this message gets the same
                // multipart HTML/plain-text body, From/List-Unsubscribe
                // headers and CRLF-injection defences as every other
                // outgoing email. The visitor's address is passed as a
                // Reply-To override (see web/_functions/email.php) so
                // replying from the support inbox reaches them directly,
                // without making the message's own From address the
                // visitor's (which would fail sender-authentication checks
                // at the recipient's mail server). The visitor's IP address
                // is deliberately NOT included any more — the old plain
                // @mail() body put it in the message text, which is more
                // than the message needs (data minimisation).
                $mailSent = g2ml_sendEmail(
                    $recipient,
                    $subject,
                    'contact_message',
                    [
                        'contactName'    => $contactName,
                        'contactEmail'   => $contactEmail,
                        'contactSubject' => $contactSubject,
                        'contactMessage' => $contactMessage,
                    ],
                    '',
                    ['Reply-To' => $contactEmail]
                );

                // Record on the saved message whether the e-mail went. If this
                // fails, the staff page shows "not recorded".
                if ($savedUID !== null && !g2ml_contactMessageRecordEmail($savedUID, $mailSent)) // Update the saved row.
                {
                    g2ml_serverLog('[Go2My.Link] WARNING: the contact page could not record whether a message was e-mailed (#352).'); // Note the failure.
                }

                // Log the activity regardless of mail success
                if ($mailSent) {
                    $logStatus = 'success';
                    $logCode = 200;
                } else {
                    $logStatus = 'mail_failed';
                    $logCode = 500;
                }

                // The visitor's email address used to be stored here too
                // ('senderEmail'). It is personal data that this log entry
                // does not need — the address is not used for the rate
                // limit (tblFormAttempts holds only a hashed IP address, not
                // an email address) and is not needed to tell whether the
                // send succeeded. Only whether a subject was given is kept.
                logActivity('contact_form', $logStatus, $logCode, [
                    'logData' => [
                        'hasSubject' => ($safeSubject !== ''),
                        // Whether a copy was saved (#352).
                        'saved'      => ($savedUID !== null), // True or false only.
                    ],
                ]);

                // The visitor is told what really happened (#352).
                if ($mailSent && $savedUID !== null) // Both worked.
                {
                    $formSuccess = true; // Sent and saved: the usual words.
                }
                elseif ($mailSent) // Only the e-mail worked.
                {
                    $formSuccess = true; // It reached the team by e-mail only.
                    $formNotice  = g2ml_words('contact.sent_not_saved', 'Your message has been sent to our team by email. We could not also save a copy on our website.'); // Say so.
                }
                elseif ($savedUID !== null) // Only the save worked.
                {
                    $formSuccess     = true; // Kept, so sending it again is not needed.
                    $formNoticeClass = 'warning'; // Something did not work.
                    $formNotice      = g2ml_words('contact.saved_not_sent', 'We have saved your message, but we could not email it to our team. Our staff can read saved messages, but a reply may take longer. You do not need to send it again.'); // Say so.
                }
                else
                {
                    $formError = g2ml_words('errors.contact_send', 'We could not send your message. It is still in the form below: copy it somewhere safe, then try again later.');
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
<section class="page-header text-center" aria-labelledby="contact-heading">
    <div class="container">
        <h1 id="contact-heading" class="display-4 fw-bold">
            <?php if (function_exists('__')) { echo __('contact.heading'); } else { echo 'Contact Us'; } // The page heading: translated, or built-in English when translation is not loaded. ?>
        </h1>
        <p class="lead text-body-secondary">
            <?php if (function_exists('__')) { echo __('contact.subtitle'); } else { echo 'Have a question or feedback? We\'d love to hear from you.'; } ?>
        </p>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Contact Form                                                            -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="form-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="card shadow-sm contact-card mx-auto">
                    <div class="card-body p-4">
                        <h2 id="form-heading" class="h5 mb-3">
                            <i class="fas fa-envelope" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('contact.form_heading'); } else { echo 'Send a Message'; } // The form heading: translated, or built-in English when translation is not loaded. ?>
                        </h2>

                        <?php if ($formSuccess) { ?>
                        <div class="alert alert-<?php echo $formNoticeClass; // Fixed word. ?>" role="status">
                            <i class="fas <?php if ($formNoticeClass === 'warning') { echo 'fa-exclamation-triangle'; } else { echo 'fa-check-circle'; } // The icon. ?>" aria-hidden="true"></i>
                            <?php if ($formNotice !== '') { echo g2ml_sanitiseOutput($formNotice); } elseif (function_exists('__')) { echo __('contact.success'); } else { echo 'Your message has been sent. We\'ll get back to you as soon as possible.'; } // The special notice, or the usual one. ?>
                        </div>
                        <?php } else { ?>

                            <?php if ($formError !== '') { // The error shown after a refused attempt, when there is one. ?>
                            <div class="alert alert-danger" role="alert">
                                <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                                <?php echo g2ml_sanitiseOutput($formError); ?>
                            </div>
                            <?php } ?>

                            <form action="/contact" method="POST" id="contact-form">
                                <?php echo g2ml_csrfField('contact_form'); // The hidden security token that proves the form came from this site. ?>

                                <?php
                                    if (function_exists('__')) {
                                        $fieldLabel = __('contact.label_name');
                                    } else {
                                        $fieldLabel = 'Your Name';
                                    }
                                    if (function_exists('__')) {
                                        $fieldPlaceholder = __('contact.placeholder_name');
                                    } else {
                                        $fieldPlaceholder = 'John Doe';
                                    }
                                if (isset($fieldErrors['contact_name'])) // This field has a problem to show.
                                {
                                    $contactNameFieldError = $fieldErrors['contact_name']; // Show it under the field.
                                }
                                else // No problem with this field.
                                {
                                    $contactNameFieldError = ''; // Show nothing.
                                }
                                echo formField([
                                    'id'           => 'contact-name',
                                    'name'         => 'contact_name',
                                    'label' => $fieldLabel,
                                    'type'         => 'text',
                                    'placeholder' => $fieldPlaceholder,
                                    'required'     => true,
                                    'autocomplete' => 'name',
                                    'maxlength'    => G2ML_CONTACT_NAME_MAX, // The browser's limit (#352).
                                    'value'        => $postedValues['contact_name'],
                                    'error'        => $contactNameFieldError,
                                ]);

                                    if (function_exists('__')) {
                                        $fieldLabel = __('contact.label_email');
                                    } else {
                                        $fieldLabel = 'Email Address';
                                    }
                                    if (function_exists('__')) {
                                        $fieldPlaceholder = __('contact.placeholder_email');
                                    } else {
                                        $fieldPlaceholder = 'you@example.com';
                                    }
                                if (isset($fieldErrors['contact_email'])) // This field has a problem to show.
                                {
                                    $contactEmailFieldError = $fieldErrors['contact_email']; // Show it under the field.
                                }
                                else // No problem with this field.
                                {
                                    $contactEmailFieldError = ''; // Show nothing.
                                }
                                echo formField([
                                    'id'           => 'contact-email',
                                    'name'         => 'contact_email',
                                    'label' => $fieldLabel,
                                    'type'         => 'email',
                                    'placeholder' => $fieldPlaceholder,
                                    'required'     => true,
                                    'autocomplete' => 'email',
                                    'maxlength'    => G2ML_CONTACT_EMAIL_MAX, // The browser's limit (#352).
                                    'value'        => $postedValues['contact_email'],
                                    'error'        => $contactEmailFieldError,
                                ]);

                                    if (function_exists('__')) {
                                        $fieldLabel = __('contact.label_subject');
                                    } else {
                                        $fieldLabel = 'Subject';
                                    }
                                    if (function_exists('__')) {
                                        $fieldPlaceholder = __('contact.placeholder_subject');
                                    } else {
                                        $fieldPlaceholder = 'How can we help?';
                                    }
                                if (isset($fieldErrors['contact_subject'])) // This field has a problem to show.
                                {
                                    $contactSubjectFieldError = $fieldErrors['contact_subject']; // Show it under the field.
                                }
                                else // No problem with this field.
                                {
                                    $contactSubjectFieldError = ''; // Show nothing.
                                }
                                echo formField([
                                    'id'          => 'contact-subject',
                                    'name'        => 'contact_subject',
                                    'label' => $fieldLabel,
                                    'type'        => 'text',
                                    'placeholder' => $fieldPlaceholder,
                                    'required'    => false,
                                    'maxlength'    => G2ML_CONTACT_SUBJECT_MAX, // The browser's limit (#352).
                                    'value'       => $postedValues['contact_subject'],
                                    'error'        => $contactSubjectFieldError,
                                ]);

                                    if (function_exists('__')) {
                                        $fieldLabel = __('contact.label_message');
                                    } else {
                                        $fieldLabel = 'Message';
                                    }
                                    if (function_exists('__')) {
                                        $fieldPlaceholder = __('contact.placeholder_message');
                                    } else {
                                        $fieldPlaceholder = 'Your message...';
                                    }
                                if (isset($fieldErrors['contact_message'])) // This field has a problem to show.
                                {
                                    $contactMessageFieldError = $fieldErrors['contact_message']; // Show it under the field.
                                }
                                else // No problem with this field.
                                {
                                    $contactMessageFieldError = ''; // Show nothing.
                                }
                                echo formField([
                                    'id'          => 'contact-message',
                                    'name'        => 'contact_message',
                                    'label' => $fieldLabel,
                                    'type'        => 'textarea',
                                    'placeholder' => $fieldPlaceholder,
                                    'required'    => true,
                                    'rows'        => 5,
                                    'maxlength'    => G2ML_CONTACT_MESSAGE_MAX, // The browser's limit (#352).
                                    'value'       => $postedValues['contact_message'],
                                    'error'        => $contactMessageFieldError,
                                ]);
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

                                <div class="d-grid">
                                    <button type="submit" class="btn btn-primary btn-lg">
                                        <i class="fas fa-paper-plane" aria-hidden="true"></i>
                                        <?php if (function_exists('__')) { echo __('contact.send_button'); } else { echo 'Send Message'; } // The send button's words: translated, or built-in English. ?>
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
