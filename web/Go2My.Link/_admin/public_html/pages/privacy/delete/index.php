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
 * 🔒 Go2My.Link — Delete Your Account (Admin Dashboard)
 * ============================================================================
 *
 * Account deletion request page. Allows the user to request permanent
 * deletion of their account and all associated data, as provided under
 * GDPR Article 17 (Right to Erasure) and CCPA (Right to Delete).
 *
 * Deletion is not immediate — a grace period allows cancellation. After
 * the grace period, data is anonymised and the account is deactivated.
 * The person also chooses here what happens to their short links at that
 * point: switched off (the default) or kept working (#246, D-017, D-021).
 *
 * @package    Go2My.Link
 * @subpackage AdminDashboard
 * @version    0.7.0
 * @since      Phase 6
 * ============================================================================
 */

requireAuth(); // Only a signed-in person may ask for their account to be erased.

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php'; // Loaded here too.

// Choose the page title: the translated text when translations are loaded, else English.
if (function_exists('__')) {
    $pageTitle = __('delete.title');
} else {
    $pageTitle = 'Delete Your Account';
}
if (function_exists('__')) {
    $pageDesc = __('delete.description');
} else {
    $pageDesc = 'Request permanent deletion of your account.';
}

// Find out who is signed in, because the request is about their own account.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];

// Start with the message kept from the last change (shown after the redirect), if there is one.
if (isset($GLOBALS['_g2ml_saved']['message']))
{
    $deleteSavedMessage = $GLOBALS['_g2ml_saved']['message']; // The message kept from the last change.
}
else
{
    $deleteSavedMessage = ''; // Nothing was kept, so there is no message.
}
$actionSuccess = (string) $deleteSavedMessage; // Always text, never null.
$actionError   = '';

// The link choice shown as selected in the form. Kept after a failed submit
// (for example a mistyped password) so the person's choice is not lost.
$selectedLinkChoice = 'off';

// The organisation question (#247, decision D-031) is asked only of a person
// who is the only active member of an organisation other than the shared
// default one. 'remove' is preselected, the safer answer for their privacy.
$soleOrganisation  = null;
$selectedOrgChoice = 'remove';

// Look for an organisation this person is the only active member of; a failure only logs.
try
{
    $deleteDB = getDB(); // The database connection.

    // Ask only when the connection works and the function is loaded.
    if ($deleteDB !== null && function_exists('g2ml_soleOrganisationFor'))
    {
        $soleOrganisation = g2ml_soleOrganisationFor($deleteDB, (int) $userUID);
    }
}
catch (\Throwable $e)
{
    g2ml_serverLog('[Go2My.Link] ERROR: delete page could not check the organisation: ' . $e->getMessage());
}

// Distinguish which POST action was submitted (cancel vs request deletion).
$postAction = '';
// The reason typed in a refused request (#337, WCAG 3.3.7).
$keptReason = ''; // Empty until a request is refused.

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The button pressed; a form that says nothing counts as a deletion request.
    if (isset($_POST['action']))
    {
        $postedAction = $_POST['action']; // The action the form sent.
    }
    else
    {
        $postedAction = 'request'; // None sent: the usual request.
    }
    $postAction = (string) $postedAction; // Always text.
}

// Fills the deletion form from typed values put back (D-094): the reason as
// typed, and the two choices only when they are ones the form offers.
$deletePageRefill = function (array $typedBack) use (&$keptReason, &$selectedLinkChoice, &$selectedOrgChoice): void
{
    // The reason, as typed.
    $keptReason = g2ml_formRefillText($typedBack, 'delete_reason');

    // The link choice, if it is a real one.
    $linkChoice = g2ml_formRefillText($typedBack, 'link_choice');

    if (g2ml_isValidLinkChoice($linkChoice)) // One of the offered answers.
    {
        $selectedLinkChoice = $linkChoice;
    }

    // The organisation choice, if it is a real one.
    $orgChoice = g2ml_formRefillText($typedBack, 'org_choice');

    if (g2ml_isValidOrgChoice($orgChoice)) // One of the offered answers.
    {
        $selectedOrgChoice = $orgChoice;
    }
};

// A visit after signing in again: what was typed into the deletion request
// when the sign-in ran out is put back, once, for the same account (D-094).
// Nothing is sent: the password must still be typed and the button pressed.
if ($_SERVER['REQUEST_METHOD'] === 'GET')
{
    $typedBack = g2ml_formTypedBack(['delete_reason', 'link_choice', 'org_choice']);

    if ($typedBack !== null) // Put back: say so.
    {
        $deletePageRefill($typedBack);
        $actionError = g2ml_formRefillNotice();
    }
}

// ============================================================================
// Handle cancellation of a pending deletion request (CSRF-protected POST)
// ============================================================================
// Cancellation is a state-changing action, so it must arrive as a POST with a
// valid CSRF token tied to the session. The previous GET-based path allowed a
// forged link/img to cancel a user's deletion request (CSRF, F-002 / #98).

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $postAction === 'cancel')
{
    // Take the security token from the form; an empty one will fail the check below.
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // The token the form carried.
    }
    else
    {
        $csrfToken = ''; // The form carried none.
    }

    // Refuse the cancellation when the token is wrong or missing.
    if (!g2ml_validateCSRFToken($csrfToken, 'account_delete_cancel'))
    {
        if (function_exists('__')) {
            $actionError = __('delete.error_csrf');
        } else {
            $actionError = 'Session expired. Please try again.';
        }
    }
    else
    {
        // The number of the request to cancel; zero when none was sent.
        if (isset($_POST['requestUID']))
        {
            $postedRequestUID = $_POST['requestUID']; // The number the form sent.
        }
        else
        {
            $postedRequestUID = 0; // None sent.
        }
        $cancelRequestUID = (int) $postedRequestUID; // Always a whole number.

        // No usable number means there is nothing to cancel.
        if ($cancelRequestUID <= 0)
        {
            if (function_exists('__')) {
                $actionError = __('delete.error_not_found');
            } else {
                $actionError = 'Deletion request not found.';
            }
        }
        else
        {
            // Verify the request belongs to this user and is still pending
            $cancelRequest = dbSelectOne(
                "SELECT requestUID, status FROM tblDataDeletionRequests
                 WHERE requestUID = ? AND userUID = ? AND requestType = 'deletion' LIMIT 1",
                'ii',
                [$cancelRequestUID, $userUID]
            );

            // No such request for this person (or the database could not be read): say it was not found.
            if ($cancelRequest === null || $cancelRequest === false)
            {
                if (function_exists('__')) {
                    $actionError = __('delete.error_not_found');
                } else {
                    $actionError = 'Deletion request not found.';
                }
            }
            elseif ($cancelRequest['status'] !== 'pending')
            {
                if (function_exists('__')) {
                    $actionError = __('delete.error_not_cancellable');
                } else {
                    $actionError = 'This request can no longer be cancelled.';
                }
            }
            else
            {
                // Cancel it, only if it is still waiting when the change is made (#465).
                $cancelOutcome = g2ml_cancelDataDeletion($cancelRequestUID, (int) $userUID);

                // Say it worked and log it, or show why it did not.
                if ($cancelOutcome === 'cancelled')
                {
                    if (function_exists('__')) {
                        $actionSuccess = __('delete.cancel_success');
                    } else {
                        $actionSuccess = 'Deletion request cancelled. Your account will not be deleted.';
                    }

                    // Record the cancellation in the activity log, when logging is loaded.
                    if (function_exists('logActivity'))
                    {
                        logActivity('data_deletion_cancelled', 'success', 200, [
                            'userUID' => $userUID,
                            'logData' => ['requestUID' => $cancelRequestUID],
                        ]);
                    }
                }
                elseif ($cancelOutcome === 'not_pending') // Carried out, or cancelled, a moment ago.
                {
                    if (function_exists('__')) // Translations are loaded.
                    {
                        $actionError = __('delete.error_not_cancellable'); // Their language.
                    }
                    else // No translations.
                    {
                        $actionError = 'This request can no longer be cancelled.'; // In English.
                    }
                }
                else
                {
                    $actionError = g2ml_words('errors.deletion_cancel', 'Your deletion request was not cancelled. Please try again now. If it keeps happening, contact us before the date it is due.');
                }
            }
        }
    }
}

// ============================================================================
// Handle deletion request (CSRF-protected POST)
// ============================================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $postAction !== 'cancel')
{
    // No choice sent means the default, 'off'. Anything that is not one of the
    // five choices is refused by g2ml_requestDataDeletion().
    if (isset($_POST['link_choice']))
    {
        $postedLinkChoice = $_POST['link_choice']; // The choice the form sent.
    }
    else
    {
        $postedLinkChoice = 'off'; // None sent: the default.
    }

    // Anything that is not text is treated as an empty choice, which is refused later.
    if (!is_string($postedLinkChoice))
    {
        $postedLinkChoice = '';
    }

    // Show the choice as selected again only when it is one the form offers.
    if (g2ml_isValidLinkChoice($postedLinkChoice))
    {
        $selectedLinkChoice = $postedLinkChoice;
    }

    // Only sent when the question was shown. g2ml_requestDataDeletion()
    // checks again whether it applies: it refuses an answer that is neither
    // remove nor keep, and stores no answer when none was sent, in which
    // case the person is asked by e-mail at erasure (D-040).
    $postedOrgChoice = null;
    // Which organisation the page asked about (#379); none when the page did not say.
    $postedOrgHandle = null;

    // Take the organisation answer only when it was sent as text.
    if (isset($_POST['org_choice']) && is_string($_POST['org_choice']))
    {
        $postedOrgChoice = $_POST['org_choice']; // As sent.

        // Show it as selected again only when it is one the form offers.
        if (g2ml_isValidOrgChoice($postedOrgChoice))
        {
            $selectedOrgChoice = $postedOrgChoice;
        }
    }

    // Sent with the question; g2ml_requestDataDeletion() stores the answer only if it is still their organisation.
    if (isset($_POST['org_choice_org']) && is_string($_POST['org_choice_org']))
    {
        // As sent.
        $postedOrgHandle = $_POST['org_choice_org'];
    }

    // Take the security token from the form; an empty one will fail the check below.
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // The token the form carried.
    }
    else
    {
        $csrfToken = ''; // The form carried none.
    }

    // Refuse the request when the token is wrong or missing.
    if (!g2ml_validateCSRFToken($csrfToken, 'account_delete'))
    {
        // The choices read above came from the refused form: back to the
        // defaults unless they pass the checks in form_refill.php (D-094).
        $selectedLinkChoice = 'off';
        $selectedOrgChoice  = 'remove';
        $typedBack          = g2ml_formTypedBack(['delete_reason', 'link_choice', 'org_choice']);

        if ($typedBack !== null) // Put back: say so.
        {
            $deletePageRefill($typedBack);
            $actionError = g2ml_formRefillNotice();
        }
        else // Not put back: the usual words.
        {
            $actionError = g2ml_words('delete.error_csrf', 'Session expired. Please try again.');
        }
    }
    else
    {
        // The password typed to confirm; blank when none was sent, or it is not text.
        if (isset($_POST['confirm_password']) && is_string($_POST['confirm_password']))
        {
            $password = $_POST['confirm_password']; // As sent.
        }
        else
        {
            $password = ''; // None sent.
        }

        // The reason typed, if any; blank when none was sent.
        if (isset($_POST['delete_reason']))
        {
            $postedDeleteReason = $_POST['delete_reason']; // As sent.
        }
        else
        {
            $postedDeleteReason = ''; // None sent.
        }
        $reason   = trim(g2ml_sanitiseInput($postedDeleteReason)); // HTML tags removed, blank characters trimmed off both ends.
        // Put back in the box if the request is refused, for example by a wrong password (#337).
        $keptReason = g2ml_postedText('delete_reason'); // As typed.

        // Validate password is provided
        if ($password === '')
        {
            if (function_exists('__')) {
                $actionError = __('delete.error_password_required');
            } else {
                $actionError = 'Please enter your password to confirm account deletion.';
            }
        }
        else
        {
            // Fetch the user's password hash for verification
            $userData = dbSelectOne(
                "SELECT passwordHash FROM tblUsers WHERE userUID = ? LIMIT 1",
                'i',
                [$userUID]
            );

            // No row (or a database failure) means the account cannot be checked.
            if ($userData === null || $userData === false)
            {
                if (function_exists('__')) {
                    $actionError = __('delete.error_user_not_found');
                } else {
                    $actionError = 'Unable to verify your identity. Please try again.';
                }

                $passwordProved = false; // Nothing was checked.
            }
            else
            {
                // Wrong passwords are counted per account with the other pages that
                // ask for it again (#463), before anything else in the form is looked
                // at: after too many, even the right one is refused for a while.
                require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'update_admin.php'; // g2ml_updateAdminReauth().
                $proof          = g2ml_updateAdminReauth(dirname(G2ML_FUNCTIONS), (int) $userUID, $password, (string) $userData['passwordHash'], time());
                $passwordProved = ($proof['ok'] === true);

                if ($proof['reason'] === 'unavailable') // Wrong ones cannot be counted, so nothing is checked.
                {
                    $actionError = g2ml_words('errors.password_unavailable', 'Your password could not be checked just now. Please try again later.');
                }
                elseif (!$passwordProved) // Wrong, or too many wrong ones.
                {
                    if ($proof['reason'] === 'locked') // Say why even the right one is refused.
                    {
                        $actionError = g2ml_words('errors.password_locked', 'There have been too many wrong passwords. Wait a while, then try again.');
                    }
                    else
                    {
                        $actionError = g2ml_words('delete.error_wrong_password', 'Incorrect password. Please try again.');
                    }

                    // Recorded also while locked, so a run of guesses stays visible.
                    if (function_exists('logActivity'))
                    {
                        logActivity('data_deletion_failed', 'wrong_password', 401, [
                            'userUID' => $userUID,
                        ]);
                    }
                }
            }

            if ($passwordProved)
            {
                // Password verified — create the deletion request
                if ($reason !== '') {
                    $reasonParam = $reason;
                } else {
                    $reasonParam = null;
                }
                $result = g2ml_requestDataDeletion($userUID, $reasonParam, $postedLinkChoice, $postedOrgChoice, $postedOrgHandle);

                // Say it was submitted, or show why it was not.
                if ($result['success'])
                {
                    // The days to cancel; 30 when the result does not say.
                    if (isset($result['graceDays']))
                    {
                        $graceDays = $result['graceDays']; // The number given.
                    }
                    else
                    {
                        $graceDays = 30; // The usual waiting period.
                    }

                    // Build the success message, translated when possible.
                    if (function_exists('__')) {
                        // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string -- a translated message, not SQL
                        $actionSuccess = sprintf(__('delete.success_message'), $graceDays);
                    } else {
                        $actionSuccess = 'Your account deletion request has been submitted. You have ' . $graceDays . ' days to cancel before your data is permanently removed.';
                    }

                    // The only global administrator: accepted, but held (#461, D-173).
                    if (isset($result['held']) && $result['held'] === true)
                    {
                        $actionSuccess = g2ml_words('delete.held_message', 'Your request is recorded, but your account will not be erased yet, because no other global administrator can be relied on: able to sign in, with no end date on the role, and not waiting to be erased. Add another one first. After that your account is erased, but not before the waiting days have passed. You can cancel the request here.'); // Instead of the usual words.
                    }

                    // The organisation answer was not stored (#379): say so.
                    if (isset($result['orgChoiceNotStored']) && $result['orgChoiceNotStored'] === true)
                    {
                        // The form did not say which organisation it asked about (a page opened before that was sent with it).
                        if ($postedOrgHandle === null || trim($postedOrgHandle) === '')
                        {
                            // Added to the message.
                            $actionSuccess = $actionSuccess . ' ' . g2ml_words('delete.org_not_stored_unnamed', 'Your answer about the organisation was not saved, because the page did not say which organisation it asked about. If you are the only member of an organisation when your account is erased, we e-mail you to ask about it.');
                        }
                        // The form asked about another organisation.
                        else
                        {
                            // Added to the message.
                            $actionSuccess = $actionSuccess . ' ' . g2ml_words('delete.org_not_stored', 'Your answer about the organisation was not saved, because the page asked about an organisation you are no longer the only member of. If you are the only member of an organisation when your account is erased, we e-mail you to ask about it.');
                        }
                    }
                }
                else
                {
                    $errorMsg = g2ml_words('errors.deletion_submit', 'Your deletion request was not submitted. Please try again later. If it keeps happening, contact us.');
                    // Show the reason given; when none was given, show the general message above.
                    if (isset($result['error']))
                    {
                        $deleteErrorText = $result['error']; // The reason given.
                    }
                    else
                    {
                        $deleteErrorText = $errorMsg; // No reason given, so the general message.
                    }
                    $actionError = g2ml_sanitiseOutput($deleteErrorText); // Made safe for the page.

                    // The password was right but nothing was asked for: recorded, so a
                    // guess sent with a form that is refused anyway still leaves a trace (#463).
                    if (function_exists('logActivity'))
                    {
                        logActivity('data_deletion_failed', 'refused_after_password', 400, [
                            'userUID' => $userUID,
                        ]);
                    }
                }
            }
        }
    }
}

// The change worked: redirect, so a reload does not send the form again (#293).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $actionSuccess !== '' && $actionError === '')
{
    $GLOBALS['_g2ml_after_save'] = ['message' => $actionSuccess];
}

// ============================================================================
// Check for existing pending deletion request
// ============================================================================

// Read the person's data requests, when that function is loaded.
if (function_exists('g2ml_getUserDataRequests')) {
    $allRequests = g2ml_getUserDataRequests($userUID);
} else {
    $allRequests = [];
}
$pendingDeletion   = null;
// How retention settings are limited, shared with the job and the Privacy Policy (#253).
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'retention_numbers.php';

// getSetting() lives in settings.php.
if (function_exists('getSetting')) {
    // The days a person has to cancel.
    $graceDaysSetting = g2ml_retentionGraceDays(getSetting('compliance.data_deletion_grace_days', 30));
} else {
    // The published default.
    $graceDaysSetting = 30;
}

// Find the first deletion request that is still waiting.
foreach ($allRequests as $req)
{
    // A row missing either field cannot match.
    if (isset($req['requestType']) && $req['requestType'] === 'deletion' && isset($req['status']) && $req['status'] === 'pending')
    {
        $pendingDeletion = $req;
        break;
    }
}

// Whether a waiting request is held, because this is the only global administrator (#461, D-173).
$pendingHeld = false;

// Only while a request waits.
if ($pendingDeletion !== null)
{
    require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'global_admin_rules.php'; // The rule.
    $adminState  = g2ml_globalAdminErasureState((int) $userUID); // Asked afresh.
    $pendingHeld = ($adminState !== null && $adminState['held']); // Say nothing when not known.
}

// The sentences about organisations for a waiting request (#379); none otherwise.
$pendingOrgSummary = [];

// Only while a request waits.
if ($pendingDeletion !== null && function_exists('g2ml_orgChoicePendingSummary'))
{
    // The organisation the person is in now.
    $currentOrgRow = dbSelectOne('SELECT `orgHandle` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$userUID]);
    // Unknown when it cannot be read.
    $currentOrgHandle = null;

    // Read.
    if (is_array($currentOrgRow))
    {
        // Their organisation.
        $currentOrgHandle = (string) $currentOrgRow['orgHandle'];
    }

    // Each sentence says what the erasure will really do.
    $pendingOrgSummary = g2ml_orgChoicePendingSummary($pendingDeletion, $currentOrgHandle);
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="delete-heading">
    <div class="container">

        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/privacy"><?php /* Breadcrumb text, translated when possible. */ if (function_exists('__')) { echo __('delete.breadcrumb_privacy'); } else { echo 'Privacy & Data'; } ?></a></li>
                <li class="breadcrumb-item active" aria-current="page"><?php if (function_exists('__')) { echo __('delete.breadcrumb_delete'); } else { echo 'Delete Account'; } ?></li>
            </ol>
        </nav>

        <h1 id="delete-heading" class="h2 mb-4 text-danger">
            <i class="fas fa-trash-alt" aria-hidden="true"></i>
            <?php /* Page heading, translated when possible. */ if (function_exists('__')) { echo __('delete.heading'); } else { echo 'Delete Your Account'; } ?>
        </h1>

        <!-- Alerts -->
        <?php /* Show the success message only when there is one. */ if ($actionSuccess !== '') { ?>
        <div class="alert alert-success alert-dismissible fade show" role="status">
            <i class="fas fa-check-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionSuccess); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?php if (function_exists('__')) { echo __('delete.close'); } else { echo 'Close'; } ?>"></button>
        </div>
        <?php } ?>

        <?php /* Show the error message only when there is one. */ if ($actionError !== '') { ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionError); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?php if (function_exists('__')) { echo __('delete.close'); } else { echo 'Close'; } ?>"></button>
        </div>
        <?php } ?>

        <?php if ($pendingDeletion !== null) { ?>
        <!-- ============================================================== -->
        <!-- Pending Deletion Status                                         -->
        <!-- ============================================================== -->
        <div class="card shadow-sm border-warning mb-4">
            <div class="card-header bg-warning text-dark">
                <h2 class="h5 mb-0">
                    <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('delete.pending_heading'); } else { echo 'Deletion Request Pending'; } ?>
                </h2>
            </div>
            <div class="card-body">
                <?php if ($pendingHeld) { // The only global administrator: it waits. ?>
                <p class="mb-2"><?php echo g2ml_sanitiseOutput(g2ml_words('delete.held_pending', 'Your request is waiting, because no other global administrator can be relied on: able to sign in, with no end date on the role, and not waiting to be erased. Add another one first. After that your account is erased, but not before the waiting days have passed. You can cancel the request below.')); // Why it waits. ?></p>
                <p class="mb-2"><a href="/staff/global-administrators"><?php echo g2ml_sanitiseOutput(g2ml_words('delete.held_link', 'Appoint another global administrator')); // Where to go. ?></a></p>
                <?php } else { // The usual words. ?>
                <p class="mb-2">
                    <?php if (function_exists('__')) { echo __('delete.pending_message'); } else { echo 'Your account is scheduled for deletion. During the grace period, you can cancel this request and keep your account.'; } ?>
                </p>
                <?php } // End of the two messages. ?>
                <ul class="mb-3">
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('delete.requested_on'); } else { echo 'Requested on'; } ?>:</strong>
                        <?php if (!empty($pendingDeletion['createdAt'])) { ?>
                        <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($pendingDeletion['createdAt'])); // UTC, marked as UTC. ?>">
                            <?php echo g2ml_sanitiseOutput(g2ml_userDateTime($pendingDeletion['createdAt'])); // In the person's time zone (#353). ?>
                        </time>
                        <?php } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('delete.grace_period'); } else { echo 'Grace period'; } ?>:</strong>
                        <?php echo $graceDaysSetting; ?> <?php if (function_exists('__')) { echo __('delete.days'); } else { echo 'days'; } ?>
                    </li>
                    <li>
                        <?php
                        // What happens to the short links; "off" when the request records no choice.
                        if (isset($pendingDeletion['linkChoice']))
                        {
                            $pendingLinkChoice = $pendingDeletion['linkChoice']; // The choice recorded.
                        }
                        else
                        {
                            $pendingLinkChoice = 'off'; // None recorded: the default.
                        }
                        echo g2ml_sanitiseOutput(g2ml_linkChoiceSummary((string) $pendingLinkChoice)); // Show it as a sentence.
                        ?>
                    </li>
                    <?php
                    // What will really happen about organisations (#379, D-113): one sentence each.
                    foreach ($pendingOrgSummary as $pendingOrgSentence)
                    {
                    ?>
                    <li>
                        <?php echo g2ml_sanitiseOutput($pendingOrgSentence); ?>
                    </li>
                    <?php
                    }
                    ?>
                </ul>
                <p class="text-body-secondary">
                    <?php if (function_exists('__')) { echo __('delete.links_pending_change'); } else { echo 'To change this choice, cancel the request and submit a new one. The grace period then starts again.'; } ?>
                </p>

                <form action="/privacy/delete" method="POST"
                      onsubmit="return confirm('<?php /* The question asked before cancelling. */ if (function_exists('__')) { echo __('delete.cancel_confirm'); } else { echo 'Cancel your deletion request and keep your account?'; } ?>');">
                    <?php echo g2ml_csrfField('account_delete_cancel'); ?>
                    <input type="hidden" name="action" value="cancel">
                    <input type="hidden" name="requestUID" value="<?php echo (int) $pendingDeletion['requestUID']; ?>">
                    <button type="submit" class="btn btn-warning">
                        <i class="fas fa-undo" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('delete.cancel_button'); } else { echo 'Cancel Deletion Request'; } ?>
                    </button>
                </form>
            </div>
        </div>

        <?php } else { ?>
        <!-- ============================================================== -->
        <!-- Warning Card                                                    -->
        <!-- ============================================================== -->
        <div class="card shadow-sm border-danger mb-4">
            <div class="card-header bg-danger text-white">
                <h2 class="h5 mb-0">
                    <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                    <?php /* Card heading, translated when possible. */ if (function_exists('__')) { echo __('delete.warning_heading'); } else { echo 'Warning: This Action is Permanent'; } ?>
                </h2>
            </div>
            <div class="card-body">
                <p class="mb-2">
                    <?php if (function_exists('__')) { echo __('delete.warning_intro'); } else { echo 'Deleting your account will result in the following:'; } ?>
                </p>
                <ul class="mb-3">
                    <li>
                        <i class="fas fa-user-slash text-danger" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('delete.warning_profile'); } else { echo 'Your profile and personal information will be permanently removed.'; } ?>
                    </li>
                    <li>
                        <i class="fas fa-unlink text-danger" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('delete.warning_links_choice'); } else { echo 'Your short links will be switched off when your account is erased, unless you choose below to keep them working.'; } ?>
                    </li>
                    <li>
                        <i class="fas fa-chart-line text-danger" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('delete.warning_analytics_v2'); } else { echo 'Your IP address and browser details are removed from the click and usage records connected to your account, and so is your account number, except on records of things you did to other people\'s accounts, memberships or links. Records of things other people did to you, such as a role change or being removed from an organisation, keep your account number among their details. Records of clicks you made while signed in keep the country and place, the names (but not the exact versions) of the browser and system, the type of device and the page you came from.'; } ?>
                    </li>
                    <li>
                        <i class="fas fa-sign-out-alt text-danger" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('delete.warning_sessions'); } else { echo 'All active sessions will be terminated across all devices.'; } ?>
                    </li>
                    <li>
                        <?php
                            /*
                                Added for #219: before this, the warning list said nothing
                                about LinksPages, so someone could delete their account
                                without knowing their public page — and any traffic still
                                arriving at it from social media bios, business cards and
                                the like — would disappear with it. Deletion removes the
                                user's LinksPages inside the account-deletion transaction
                                (see web/_functions/data_rights.php), so the page stops
                                being reachable at its address the moment deletion
                                completes. This is a PHP comment, not an HTML one,
                                because any signed-in user can open this page (for
                                their own account), so an HTML comment, including the
                                internal file and function names, would be readable
                                by anyone with an account.
                            */
                        ?>
                        <i class="fas fa-link-slash text-danger" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('delete.warning_linkspages'); } else { echo 'Your LinksPages, and every link on them, will be permanently deleted and will stop being visible at their lnks.page address.'; } ?>
                    </li>
                    <li>
                        <i class="fas fa-building text-danger" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('delete.warning_org_later', ['days' => (string) g2ml_orgChoiceWaitDays()]); } else { echo 'If you are the only member of an organisation when your account is erased and we have not asked you what should happen to its details, we e-mail you a one-off link to choose. If you do not answer within ' . g2ml_orgChoiceWaitDays() . ' days, the details are removed.'; } ?>
                    </li>
                    <li>
                        <?php
                            /*
                                Added for #247, worded again for #356: erasure keeps some
                                records, some with the account number (see
                                g2ml_anonymiseUserData()), so "permanently removed" above
                                is only true with this line.
                            */
                        ?>
                        <i class="fas fa-file-shield text-danger" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('delete.warning_kept_records_v2'); } else { echo 'A few records are kept, with your account number: the record of your request to be erased and your cookie choices (without your IP address or browser details). Records of what you did in your account are kept too, without your IP address or browser details, and without your account number except on records of things you did to other people\'s accounts, memberships or links. Records of things other people did to you, such as a role change or being removed from an organisation, keep your account number among their details. Counts of activity and clicks that cannot be connected to you are kept as well.'; } ?>
                    </li>
                </ul>

                <div class="alert alert-info mb-0" role="note">
                    <i class="fas fa-clock" aria-hidden="true"></i>
                    <strong><?php /* Heading of the grace period note. */ if (function_exists('__')) { echo __('delete.grace_info_title'); } else { echo 'Grace Period'; } ?>:</strong>
                    <?php if (function_exists('__')) { echo sprintf(__('delete.grace_info_message'), $graceDaysSetting); } else { echo 'After submitting your request, you have ' . $graceDaysSetting . ' days to change your mind. During this period, you can cancel the request from this page. After the grace period, deletion is irreversible.'; } ?>
                </div>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- Deletion Request Form                                           -->
        <!-- ============================================================== -->
        <div class="card shadow-sm border-danger mb-4">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-key" aria-hidden="true"></i>
                    <?php /* Card heading, translated when possible. */ if (function_exists('__')) { echo __('delete.confirm_heading'); } else { echo 'Confirm Account Deletion'; } ?>
                </h2>
            </div>
            <div class="card-body">
                <p class="text-body-secondary mb-3">
                    <?php if (function_exists('__')) { echo __('delete.confirm_intro'); } else { echo 'To proceed, please enter your password to confirm your identity.'; } ?>
                </p>

                <form action="/privacy/delete" method="POST" novalidate
                      onsubmit="return confirm('<?php /* The question asked before sending. */ if (function_exists('__')) { echo __('delete.submit_confirm'); } else { echo 'Are you sure you want to request account deletion? You can cancel within the grace period.'; } ?>');">
                    <?php echo g2ml_csrfField('account_delete'); ?>

                    <!-- What happens to short links (#246) -->
                    <fieldset class="mb-4" aria-describedby="link-choice-help link-choice-kept link-choice-address link-choice-org">
                        <legend class="fs-6 fw-semibold">
                            <?php /* Question above the choices, translated when possible. */ if (function_exists('__')) { echo __('delete.links_legend'); } else { echo 'What should happen to your short links?'; } ?>
                        </legend>
                        <p id="link-choice-help" class="form-text mt-0">
                            <?php if (function_exists('__')) { echo __('delete.links_help'); } else { echo 'One choice covers all of your links. It takes effect when your account is erased, not today, and any period is counted from that day. A link that already expires sooner keeps its own expiry date. A link that is switched off stays off.'; } ?>
                        </p>
                        <?php
                        // The five choices for the short links, with the English words used when no translation is loaded.
                        $linkChoiceLabels = [
                            'off'     => 'Switch them off (default)',
                            '30_days' => 'Keep them working for 30 days',
                            '90_days' => 'Keep them working for 90 days',
                            '1_year'  => 'Keep them working for 1 year',
                            'forever' => 'Keep them working for ever',
                        ];

                        // One radio button for each choice.
                        foreach ($linkChoiceLabels as $choiceValue => $choiceFallback)
                        {
                        ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="link_choice"
                                   id="link-choice-<?php echo g2ml_sanitiseOutput($choiceValue); ?>"
                                   value="<?php echo g2ml_sanitiseOutput($choiceValue); ?>"<?php if ($choiceValue === $selectedLinkChoice) { echo ' checked'; } ?>>
                            <label class="form-check-label" for="link-choice-<?php echo g2ml_sanitiseOutput($choiceValue); ?>">
                                <?php if (function_exists('__')) { echo __('delete.links_option_' . $choiceValue); } else { echo $choiceFallback; } ?>
                            </label>
                        </div>
                        <?php
                        }
                        ?>
                        <p id="link-choice-kept" class="form-text">
                            <?php if (function_exists('__')) { echo __('delete.links_kept_note'); } else { echo 'Links you keep are disconnected from your account, so you cannot change them, switch them off or see their statistics afterwards. Their titles and private notes are removed. The destination addresses stay as you entered them, so check that they contain nothing personal. Our terms still apply, and a link that breaks them can still be switched off.'; } ?>
                        </p>
                        <p id="link-choice-address" class="form-text">
                            <?php if (function_exists('__')) { echo __('delete.links_address_note'); } else { echo 'Every link keeps its short code and the address it points to, including a link that is switched off, so check that those addresses contain nothing personal.'; } ?>
                        </p>
                        <p id="link-choice-org" class="form-text mb-0">
                            <?php if (function_exists('__')) { echo __('delete.links_org_note'); } else { echo 'Links that belong to an organisation with other active members stay with that organisation. This choice does not change them; they are only disconnected from your account.'; } ?>
                        </p>
                    </fieldset>

                    <?php /* Ask about the organisation only when this person is its only active member. */ if ($soleOrganisation !== null) { ?>
                    <!-- What happens to an organisation they are the only member of (#247, D-031) -->
                    <fieldset class="mb-4" aria-describedby="org-choice-help org-choice-domains org-choice-recheck org-choice-moved">
                        <!-- Which organisation this question is about, so the answer is stored only for it (#379). -->
                        <input type="hidden" name="org_choice_org" value="<?php echo g2ml_sanitiseOutput($soleOrganisation['orgHandle']); ?>">
                        <legend class="fs-6 fw-semibold">
                            <?php if (function_exists('__')) { echo __('delete.org_legend', ['orgName' => g2ml_sanitiseOutput($soleOrganisation['orgName'])]); } else { echo 'What should happen to your organisation ' . g2ml_sanitiseOutput($soleOrganisation['orgName']) . '?'; } ?>
                        </legend>
                        <p id="org-choice-help" class="form-text mt-0">
                            <?php if (function_exists('__')) { echo __('delete.org_help'); } else { echo 'You are its only active member, so you decide what happens to its details when your account is erased: its name, description, notes, web addresses and custom domains.'; } ?>
                        </p>
                        <?php
                        // The two choices for the organisation, with the English words used when no translation is loaded.
                        $orgChoiceLabels = [
                            'remove' => 'Remove its details (default)',
                            'keep'   => 'Keep its details',
                        ];

                        // One radio button for each choice.
                        foreach ($orgChoiceLabels as $orgChoiceValue => $orgChoiceFallback)
                        {
                        ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="org_choice"
                                   id="org-choice-<?php echo g2ml_sanitiseOutput($orgChoiceValue); ?>"
                                   value="<?php echo g2ml_sanitiseOutput($orgChoiceValue); ?>"<?php if ($orgChoiceValue === $selectedOrgChoice) { echo ' checked'; } ?>>
                            <label class="form-check-label" for="org-choice-<?php echo g2ml_sanitiseOutput($orgChoiceValue); ?>">
                                <?php if (function_exists('__')) { echo __('delete.org_option_' . $orgChoiceValue); } else { echo $orgChoiceFallback; } ?>
                            </label>
                        </div>
                        <?php
                        }
                        ?>
                        <p id="org-choice-domains" class="form-text">
                            <?php if (function_exists('__')) { echo __('delete.org_domains_note'); } else { echo 'Its links are kept, with any QR codes connected to them. Only the links you chose to keep working stay on, for the time you chose; all its other links are switched off. Its custom domains stay while any of its short links still works, so those links keep working; after that, a custom domain is kept only as a blocked entry, so visits to it show "not found" and nobody else can claim it.'; } ?>
                        </p>
                        <p id="org-choice-recheck" class="form-text">
                            <?php if (function_exists('__')) { echo __('delete.org_recheck_note'); } else { echo 'If somebody else becomes an active member before your account is erased, the organisation stays with them and nothing about it changes.'; } ?>
                        </p>
                        <p id="org-choice-moved" class="form-text mb-0">
                            <?php if (function_exists('__')) { echo __('delete.org_moved_note'); } else { echo 'Your answer is only about this organisation and is never used for another. If you leave it before your account is erased, a "remove" still applies to it, but only if nobody else has been a member of it since you were asked; if that cannot be confirmed, nothing is removed. If you are then the only member of a different organisation, we e-mail you to ask about that one.'; } ?>
                        </p>
                    </fieldset>
                    <?php } ?>

                    <!-- Password Confirmation -->
                    <div class="mb-3">
                        <label for="confirm-password" class="form-label">
                            <?php /* Label of the password box, translated when possible. */ if (function_exists('__')) { echo __('delete.password_label'); } else { echo 'Your Password'; } ?>
                            <span class="text-danger" aria-hidden="true">*</span>
                            <span class="visually-hidden">(<?php if (function_exists('__')) { echo __('common.required'); } else { echo 'required'; } ?>)</span>
                        </label>
                        <input type="password" class="form-control" id="confirm-password"
                               name="confirm_password" required aria-required="true"
                               autocomplete="current-password"
                               aria-describedby="password-help"
                               placeholder="<?php if (function_exists('__')) { echo __('delete.password_placeholder'); } else { echo 'Enter your current password'; } ?>">
                        <div id="password-help" class="form-text">
                            <?php if (function_exists('__')) { echo __('delete.password_help'); } else { echo 'Required to verify your identity before processing the deletion request.'; } ?>
                        </div>
                    </div>

                    <!-- Optional Reason -->
                    <div class="mb-4">
                        <label for="delete-reason" class="form-label">
                            <?php if (function_exists('__')) { echo __('delete.reason_label'); } else { echo 'Reason for Leaving'; } ?>
                            <span class="text-body-secondary">(<?php if (function_exists('__')) { echo __('delete.optional'); } else { echo 'optional'; } ?>)</span>
                        </label>
                        <textarea class="form-control" id="delete-reason" name="delete_reason"
                                  rows="3" maxlength="1000"
                                  aria-describedby="reason-help"
                                  placeholder="<?php if (function_exists('__')) { echo __('delete.reason_placeholder'); } else { echo 'Help us improve by sharing why you\'re leaving...'; } ?>"><?php echo g2ml_sanitiseOutput($keptReason); // Kept after a refused request (#337). ?></textarea>
                        <div id="reason-help" class="form-text">
                            <?php if (function_exists('__')) { echo __('delete.reason_help'); } else { echo 'Your feedback is anonymous and helps us improve our service.'; } ?>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-danger">
                        <i class="fas fa-trash-alt" aria-hidden="true"></i>
                        <?php /* Label of the submit button. */ if (function_exists('__')) { echo __('delete.submit_button'); } else { echo 'Request Account Deletion'; } ?>
                    </button>
                </form>
            </div>
        </div>
        <?php } ?>

        <!-- Back link -->
        <div class="mt-4">
            <a href="/privacy" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left" aria-hidden="true"></i>
                <?php /* Label of the back link. */ if (function_exists('__')) { echo __('delete.back_privacy'); } else { echo 'Back to Privacy & Data'; } ?>
            </a>
        </div>
    </div>
</section>
