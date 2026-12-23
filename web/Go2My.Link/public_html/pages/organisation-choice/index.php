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
 * 🏢 Go2My.Link — Organisation choice after erasure (#247, decision D-040)
 * ============================================================================
 *
 * A person who asked to be erased, is the only member of an organisation and
 * was never asked what should happen to it, is e-mailed a one-off link to
 * this page just BEFORE their account is erased:
 * <main site>/organisation-choice?token=<token>. When they open it, the
 * erasure may have happened or may still be waiting (while the e-mail of
 * someone else's question is retried, D-047, or after a failure part-way),
 * so the page says only what the answer actually did
 * (g2ml_orgChoiceSettle()).
 *
 *   - It works without an account (the account may already be gone).
 *   - The token is checked by its SHA-256 against tblDataDeletionRequests; the
 *     e-mail address is never stored.
 *   - It works once: answering forgets the token (g2ml_orgChoiceAnswer() in
 *     web/_functions/data_rights.php).
 *   - Every visit that carries a token counts towards a per-IP-per-hour
 *     limit (security.org_choice_max_per_ip_per_hour, form key 'org_choice').
 *   - After the deadline (gdpr.org_choice_wait_days) the answer is no longer
 *     taken; the deadline counts as remove for the organisation the person is
 *     still in, under the same conditions as an answer (D-040, D-119).
 *   - The answer is only ever used for the organisation the question was
 *     about (#379), and only if the link and that organisation are still the
 *     ones the page found. "Remove" answered about an organisation the person
 *     has left removes it only if nobody else has been in it since (D-113,
 *     D-115); "keep", or no answer by the deadline, changes nothing about it
 *     (D-116). When nothing records which organisation it was about, nothing
 *     is removed and the person is told to contact us (D-114).
 *   - The page is never stored by browsers (a "token" in the address makes
 *     web/_functions/cache_headers.php send no-store, #213) and is kept out
 *     of search results.
 *
 * @package    Go2My.Link
 * @subpackage Pages
 * @since      v1.2.0 — Phase 8 (#247)
 * ============================================================================
 */

// Kept out of search results.
$pageRobots = 'noindex, nofollow';

// The page title and description for the browser: the translated words, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('org_choice.title');
} else {
    $pageTitle = 'Your organisation';
}
if (function_exists('__')) {
    $pageDesc = __('org_choice.description');
} else {
    $pageDesc = 'Choose what happens to the details of your organisation.';
}

// The token from the e-mailed link; empty until a plain-text one is found.
$token = '';

// Only plain text counts as a token, and blank characters at either end are removed.
if (isset($_GET['token']) && is_string($_GET['token']))
{
    $token = trim($_GET['token']);
}

// Start with no question, no errors and no answer.
$question    = null;
$pageError   = '';
$formError   = '';
$answerState = '';

// Every visit with a token counts towards the limit, so a link cannot be
// guessed by trying many.
$attempt = 'unavailable';

// Count this visit against the per-address hourly limit when it carries a token and the limiter is loaded; otherwise the attempt stays "unavailable".
if ($token !== '' && function_exists('g2ml_formRateLimitTake'))
{
    $attempt = g2ml_formRateLimitTake('org_choice', (int) getSetting('security.org_choice_max_per_ip_per_hour', 10));
}

// Decide what the page shows: no token, too many tries, the limit could not be checked, or look the question up.
if ($token === '')
{
    if (function_exists('__')) {
        $pageError = __('org_choice.error_invalid');
    } else {
        $pageError = 'This link is not valid, or it has already been used.';
    }
}
elseif ($attempt === 'limited')
{
    if (function_exists('__')) {
        $pageError = __('org_choice.error_rate_limit');
    } else {
        $pageError = 'Too many attempts. Please try again later.';
    }
}
elseif ($attempt !== 'allowed')
{
    if (function_exists('__')) {
        $pageError = __('form.error_unavailable');
    } else {
        $pageError = 'We cannot process this form just now. Please try again later.';
    }
}
else
{
    $question = g2ml_orgChoiceFind($token);

    // A database fault: nothing is wrong with the link; please try again.
    if ($question === false)
    {
        // Not a question to show.
        $question = null;
        // The usual words for a form that cannot be handled just now.
        $pageError = g2ml_words('form.error_unavailable', 'We cannot process this form just now. Please try again later.');
    }
    elseif ($question === null)
    {
        if (function_exists('__')) {
            $pageError = __('org_choice.error_invalid');
        } else {
            $pageError = 'This link is not valid, or it has already been used.';
        }
    }
    elseif ($question['expired'])
    {
        // The deadline's own outcome is applied now rather than waiting for
        // the scheduled job.
        $expiredResult = g2ml_orgChoiceAnswer($token, G2ML_ORG_CHOICE_DEFAULT);
        $question = null;

        // What the deadline did, in words that are true for it (#379).
        $expiredMessages = [
            'expired_later'   => g2ml_words('org_choice.error_expired_later', 'The time to answer has passed, so the answer is taken as remove. The details are removed when your account is erased, but only if you are still the only member then and nobody else has been a member since you were asked; if that cannot be confirmed, nothing is removed.'),
            'expired_blocked' => g2ml_words('org_choice.error_expired_blocked', 'The time to answer has passed. Somebody else is or has been a member of this organisation since you were asked, or that cannot be confirmed, so nothing has been removed.'),
            'try_again'       => g2ml_words('form.error_unavailable', 'We cannot process this form just now. Please try again later.'),
        ];

        // An organisation they have left: the deadline removed nothing (D-116).
        if ($expiredResult === 'moved')
        {
            // Say that instead.
            $answerState = 'moved';
        }
        // One of the outcomes with its own words.
        elseif (isset($expiredMessages[$expiredResult]))
        {
            // Those words.
            $pageError = $expiredMessages[$expiredResult];
        }
        // Nothing could be tied to an organisation, so nothing was removed (#379, D-114).
        elseif ($expiredResult === 'expired_unconfirmed')
        {
            // Say that instead.
            $pageError = g2ml_words('org_choice.error_expired_unconfirmed', 'The time to answer has passed. We cannot confirm which organisation this question was about, so nothing has been removed. If you want the organisation\'s details removed, please contact us.');
        }
        // Changed in between: as for any used link.
        elseif ($expiredResult === 'invalid')
        {
            // The usual words.
            $pageError = g2ml_words('org_choice.error_invalid', 'This link is not valid, or it has already been used.');
        }
        // Removed now: nobody else had been a member since the question was asked (#379, D-119).
        elseif ($expiredResult === 'expired')
        {
            // Words that state the condition.
            $pageError = g2ml_words('org_choice.error_expired_removed', 'The time to answer has passed, so the answer is taken as remove. Nobody else has been a member of the organisation since you were asked, so its details have been removed.');
        }
        // Anything else: nothing is claimed.
        else
        {
            // The usual words.
            $pageError = g2ml_words('org_choice.error_invalid', 'This link is not valid, or it has already been used.');
        }
    }
}

if ($question !== null && $_SERVER['REQUEST_METHOD'] === 'POST')
{
    if (isset($_POST['_csrf_token'])) // The form sent a token.
    {
        $csrfToken = $_POST['_csrf_token']; // Check what was sent.
    }
    else // The form sent no token.
    {
        $csrfToken = ''; // Treat it as empty.
    }

    // No choice yet, unless the form sent one.
    $postedChoice = '';

    // Keep the choice only if it is plain text.
    if (isset($_POST['org_choice']) && is_string($_POST['org_choice']))
    {
        $postedChoice = $_POST['org_choice'];
    }

    // Refuse a form with a bad security token or a choice that is not allowed; otherwise record the answer.
    if (!g2ml_validateCSRFToken($csrfToken, 'org_choice_form'))
    {
        if (function_exists('__')) {
            $formError = __('org_choice.error_csrf');
        } else {
            $formError = 'Your session has expired. Please reload the page and try again.';
        }
    }
    elseif (!g2ml_isValidOrgChoice($postedChoice))
    {
        if (function_exists('__')) {
            $formError = __('delete.org_error_invalid');
        } else {
            $formError = 'Please choose what should happen to your organisation\'s details.';
        }
    }
    else
    {
        $answerResult = g2ml_orgChoiceAnswer($token, $postedChoice);

        // Messages for the outcomes that are not shown in a box (#379).
        $postMessages = [
            'expired_unconfirmed' => g2ml_words('org_choice.error_expired_unconfirmed', 'The time to answer has passed. We cannot confirm which organisation this question was about, so nothing has been removed. If you want the organisation\'s details removed, please contact us.'),
            'expired_later'       => g2ml_words('org_choice.error_expired_later', 'The time to answer has passed, so the answer is taken as remove. The details are removed when your account is erased, but only if you are still the only member then and nobody else has been a member since you were asked; if that cannot be confirmed, nothing is removed.'),
            'expired_blocked'     => g2ml_words('org_choice.error_expired_blocked', 'The time to answer has passed. Somebody else is or has been a member of this organisation since you were asked, or that cannot be confirmed, so nothing has been removed.'),
            'try_again'           => g2ml_words('form.error_unavailable', 'We cannot process this form just now. Please try again later.'),
        ];

        if (in_array($answerResult, ['kept', 'removed', 'removed_later', 'team', 'moved', 'unconfirmed', 'left_later', 'blocked', 'later_unconfirmed'], true))
        {
            $answerState = $answerResult;
        }
        // It ran out between showing the page and the answer, or the database could not be reached.
        elseif (isset($postMessages[$answerResult]))
        {
            // Words that are true for what happened.
            $pageError = $postMessages[$answerResult];
        }
        // It ran out, and was removed: nobody else had been a member since the question was asked (#379, D-119).
        elseif ($answerResult === 'expired')
        {
            // Words that state the condition.
            $pageError = g2ml_words('org_choice.error_expired_removed', 'The time to answer has passed, so the answer is taken as remove. Nobody else has been a member of the organisation since you were asked, so its details have been removed.');
        }
        else
        {
            if (function_exists('__')) {
                $pageError = __('org_choice.error_invalid');
            } else {
                $pageError = 'This link is not valid, or it has already been used.';
            }
        }

        // Once a valid answer has been sent on, the form is not shown again, whatever the outcome.
        $question = null;
    }
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center" aria-labelledby="org-choice-heading">
    <div class="container">
        <h1 id="org-choice-heading" class="display-5 fw-bold">
            <?php if (function_exists('__')) { echo __('org_choice.heading'); } else { echo 'Your organisation'; } // The page heading: translated, or built-in English when translation is not loaded. ?>
        </h1>
    </div>
</section>

<section class="py-5" aria-labelledby="org-choice-form-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-6 col-md-8">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h2 id="org-choice-form-heading" class="h5 mb-3">
                            <?php if (function_exists('__')) { echo __('org_choice.form_heading'); } else { echo 'What should happen to its details?'; } // The form heading: translated, or built-in English when translation is not loaded. ?>
                        </h2>

                        <?php if ($answerState === 'removed') { // Show what applies: what the answer did, an error, or the form itself. ?>
                        <div class="alert alert-success" role="status">
                            <?php if (function_exists('__')) { echo __('org_choice.done_remove'); } else { echo 'Thank you. Your organisation\'s details have been removed.'; } ?>
                        </div>
                        <?php } elseif ($answerState === 'removed_later') { ?>
                        <div class="alert alert-success" role="status">
                            <?php if (function_exists('__')) { echo __('org_choice.done_remove_later_checked'); } else { echo 'Thank you. Your answer is saved. Your organisation\'s details are removed when your account is erased, but only if you are still its only member then and nobody else has been a member of it since you were asked; if that cannot be confirmed, nothing is removed.'; } ?>
                        </div>
                        <?php } elseif ($answerState === 'blocked') { ?>
                        <div class="alert alert-info" role="status">
                            <?php if (function_exists('__')) { echo __('org_choice.done_blocked'); } else { echo 'Thank you. Your answer is saved, but somebody else has been a member of this organisation since you were asked, or that cannot be confirmed, so nothing has been removed.'; } ?>
                        </div>
                        <?php } elseif ($answerState === 'later_unconfirmed') { ?>
                        <div class="alert alert-info" role="status">
                            <?php if (function_exists('__')) { echo __('org_choice.done_later_unconfirmed'); } else { echo 'Thank you. Your answer is saved, but we cannot confirm which organisation it is about, so it will not be used to remove anything. If you are the only member of an organisation when your account is erased, we e-mail you to ask about it.'; } ?>
                        </div>
                        <?php } elseif ($answerState === 'team') { ?>
                        <div class="alert alert-info" role="status">
                            <?php if (function_exists('__')) { echo __('org_choice.done_team'); } else { echo 'Thank you. Your organisation now has another active member, so its details stay with them and nothing has been removed.'; } ?>
                        </div>
                        <?php } elseif ($answerState === 'moved') { ?>
                        <div class="alert alert-info" role="status">
                            <?php if (function_exists('__')) { echo __('org_choice.done_moved'); } else { echo 'You are no longer a member of this organisation, so nothing about it has been changed.'; } ?>
                        </div>
                        <?php } elseif ($answerState === 'unconfirmed') { ?>
                        <div class="alert alert-info" role="status">
                            <?php if (function_exists('__')) { echo __('org_choice.done_unconfirmed'); } else { echo 'Thank you. Your answer is saved, but we cannot confirm which organisation it is about, so nothing has been removed. If you want the organisation\'s details removed, please contact us.'; } ?>
                        </div>
                        <?php } elseif ($answerState === 'left_later') { ?>
                        <div class="alert alert-success" role="status">
                            <?php if (function_exists('__')) { echo __('org_choice.done_left_later'); } else { echo 'Thank you. Your answer is saved. You are no longer a member of this organisation. Its details are removed when your account is erased, but only if nobody else has been a member of it since you were asked; if that cannot be confirmed, nothing is removed.'; } ?>
                        </div>
                        <?php } elseif ($answerState === 'kept') { ?>
                        <div class="alert alert-success" role="status">
                            <?php if (function_exists('__')) { echo __('org_choice.done_keep'); } else { echo 'Thank you. Your organisation\'s details are kept.'; } ?>
                        </div>
                        <?php } elseif ($pageError !== '') { ?>
                        <div class="alert alert-danger" role="alert">
                            <?php echo g2ml_sanitiseOutput($pageError); ?>
                        </div>
                        <?php } elseif ($question !== null) { ?>

                        <?php if ($formError !== '') { // The error shown after a refused attempt, when there is one. ?>
                        <div class="alert alert-danger" role="alert">
                            <?php echo g2ml_sanitiseOutput($formError); ?>
                        </div>
                        <?php } ?>

                        <p>
                            <?php if (function_exists('__')) { echo __('org_choice.intro', ['orgName' => g2ml_sanitiseOutput($question['orgName'])]); } else { echo 'Your account is being erased, as you asked. You are the only member of the organisation ' . g2ml_sanitiseOutput($question['orgName']) . ', so you decide what happens to its name, description, notes, web addresses and custom domains.'; } // The introduction, naming the organisation. ?>
                        </p>

<?php // The form that sends the choice, with the link's token in the address. ?>
                        <form action="/organisation-choice?token=<?php echo urlencode($token); ?>" method="POST" novalidate>
                            <?php echo g2ml_csrfField('org_choice_form'); ?>
                            <fieldset class="mb-3" aria-describedby="org-choice-page-domains org-choice-page-deadline">
                                <legend class="visually-hidden">
                                    <?php if (function_exists('__')) { echo __('org_choice.form_heading'); } else { echo 'What should happen to its details?'; } ?>
                                </legend>
                                <?php
                                $orgChoiceLabels = [
                                    'remove' => 'Remove its details (default)',
                                    'keep'   => 'Keep its details',
                                ];

                                // One radio button for each choice; "remove" is ticked to begin with.
                                foreach ($orgChoiceLabels as $orgChoiceValue => $orgChoiceFallback)
                                {
                                ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="org_choice"
                                           id="org-choice-page-<?php echo g2ml_sanitiseOutput($orgChoiceValue); ?>"
                                           value="<?php echo g2ml_sanitiseOutput($orgChoiceValue); ?>"<?php if ($orgChoiceValue === 'remove') { echo ' checked'; } ?>>
                                    <label class="form-check-label" for="org-choice-page-<?php echo g2ml_sanitiseOutput($orgChoiceValue); ?>">
                                        <?php if (function_exists('__')) { echo __('delete.org_option_' . $orgChoiceValue); } else { echo $orgChoiceFallback; } ?>
                                    </label>
                                </div>
                                <?php
                                }
                                ?>
                                <p id="org-choice-page-domains" class="form-text">
                                    <?php if (function_exists('__')) { echo __('delete.org_domains_note'); } else { echo 'Its links are kept, with any QR codes connected to them. Only the links you chose to keep working stay on, for the time you chose; all its other links are switched off. Its custom domains stay while any of its short links still works, so those links keep working; after that, a custom domain is kept only as a blocked entry, so visits to it show "not found" and nobody else can claim it.'; } ?>
                                </p>
                                <p id="org-choice-page-deadline" class="form-text mb-0">
                                    <?php if (function_exists('__')) { echo __('org_choice.deadline_note'); } else { echo 'This link works once. If you do not answer in time, the details are removed.'; } ?>
                                </p>
                            </fieldset>
                            <button type="submit" class="btn btn-primary">
                                <?php if (function_exists('__')) { echo __('org_choice.submit'); } else { echo 'Save my answer'; } ?>
                            </button>
                        </form>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
