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
 * Go2My.Link — Staff: Contact Form Messages (#352, D-067)
 * ============================================================================
 *
 * GlobalAdmin-only page. Lists the messages sent with the contact form, newest
 * first, shows one, marks it handled or deletes it. A change is made by POST
 * with the form's own token; deleting takes a second step. Works without
 * JavaScript.
 *
 * The live site and the test sites share one database (D-029), so a copy that is
 * not the live one only shows messages: every change is refused there, as on the
 * Timed Jobs page (D-058).
 *
 * Everything a visitor typed is shown as escaped plain text: no links.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #352
 * ============================================================================
 */

// Signed in (the dashboard's front controller checks this too).
requireAuth('User'); // Send away anyone not signed in.

// dirname() six levels up is the web folder.
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'contact_messages.php'; // The saved-message functions.
// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php'; // Loaded here too.

/**
 * One piece of this page's wording: the translation when there is one,
 * otherwise the English given. NOT escaped: escape it where it is printed.
 *
 * @param  string                $key           The translation key.
 * @param  string                $english       The English.
 * @param  array<string, string> $replacements  Values for {name} places.
 * @return string
 */
function g2ml_staffMessagesText(string $key, string $english, array $replacements = []): string // Declare the wording helper.
{
    // The translation functions may not be loaded.
    if (function_exists('__')) // Translations are loaded.
    {
        // __() answers the key itself when there is no translation.
        $text = __($key, $replacements); // Ask for the translation.

        if ($text !== $key) // A real translation came back.
        {
            return $text; // Translated.
        }
    }

    // Fill each {name} place of the English.
    foreach ($replacements as $name => $value) // Each value to fill in.
    {
        $english = str_replace('{' . $name . '}', $value, $english); // One place.
    }

    return $english; // The English.
}

// The signed-in person's role.
$staffUserRole = 'User'; // Assume the lowest role.

// The session holds it.
if (isset($_SESSION['user_role'])) // The session holds a role.
{
    $staffUserRole = $_SESSION['user_role']; // Their role.
}

// GlobalAdmin only, refused inside the dashboard's own page with a 403.
// Nothing below this block runs for anyone else.
if (!hasMinimumRole($staffUserRole, 'GlobalAdmin')) // Anyone below GlobalAdmin.
{
    // Who was refused, for the activity log.
    $refusedUID = null; // Unknown until read.

    if (isset($_SESSION['user_uid'])) // The session holds a number.
    {
        $refusedUID = $_SESSION['user_uid']; // Their number.
    }

    logActivity('auth', 'insufficient_role', 403, [ // Record the refusal.
        'userUID' => $refusedUID, // Who.
        'logData' => ['required' => 'GlobalAdmin', 'actual' => $staffUserRole], // What was needed and what they had.
    ]);

    $pageTitle = g2ml_staffMessagesText('staff_messages.denied_heading', 'Access Denied'); // The tab title.

    g2ml_renderAccessDenied(g2ml_staffMessagesText('staff_messages.denied_text', 'You do not have permission to see this page.')); // The refusal inside the dashboard.

    return; // Stop here.
}

// People's names, addresses and words: never cached.
header('Cache-Control: no-store, private'); // No browser or proxy keeps a copy.
header('Pragma: no-cache'); // The same for old proxies.

$pageTitle = g2ml_staffMessagesText('staff_messages.title', 'Contact Messages'); // The tab title.
$pageDesc  = g2ml_staffMessagesText('staff_messages.description', 'Staff only: read the messages sent with the contact form.'); // The page description.

// Only the live copy may change anything.
$isLiveCopy = g2ml_cleanupAllowed(); // True only on the live copy.

$actionSuccess = ''; // Notice after a change.
$actionWarning = ''; // Notice when logging failed.
$actionError   = ''; // Notice when something went wrong.

// ============================================================================
// A change asked for
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $csrfToken    = g2ml_postedText('_csrf_token'); // The form's token.
    $postedUID    = (int) g2ml_postedText('message_uid'); // Which message.
    $postedChange = g2ml_postedText('change'); // Which change.

    // Refused before the form token is looked at, whatever was sent.
    if (!$isLiveCopy) // A test copy.
    {
        http_response_code(403); // This copy does not allow changes.
        $actionError = g2ml_staffMessagesText('staff_messages.error_test_copy', 'Nothing changed. This is not the live copy of the site, so messages can only be read here. Make changes on the live site.'); // Say why.
    }
    elseif ($postedChange !== 'handled' && $postedChange !== 'delete') // Neither known change.
    {
        $actionError = g2ml_staffMessagesText('staff_messages.error_invalid', 'That change is not known.'); // Say so.
    }
    else
    {
        // Each message and change has its own form name (#147).
        $csrfFormName = 'staff_message_' . $postedChange . '_' . $postedUID; // The form's own name.
        $currentUser  = getCurrentUser(); // The signed-in account.
        $staffUID     = (int) $currentUser['userUID']; // Its number.
        $resultOwner  = 'staff:' . $staffUID; // Who a remembered answer belongs to.
        $done         = ''; // The change that was made.
        $logged       = true; // Whether it was written to the activity log.

        if (g2ml_validateCSRFToken($csrfToken, $csrfFormName)) // The token is good.
        {
            $result = g2ml_contactMessageApply($postedUID, $postedChange, $staffUID); // Make the change.

            if ($result['success']) // It worked.
            {
                $done   = $postedChange; // Note which.
                $logged = $result['logged']; // Whether it was recorded.

                // Remembered for a second copy of this form (a double click),
                // which arrives with the same, now used, token (#291).
                if (!g2ml_csrfRememberResult($csrfToken, $csrfFormName, $resultOwner, $postedChange)) // Keep the answer for a repeat.
                {
                    g2ml_serverLog('[Go2My.Link] WARNING: could not remember a contact message change for a repeated form (#352).'); // Note that it could not be kept.
                }
            }
            elseif ($result['errorCode'] === 'no_change') // Nothing to change.
            {
                $actionError = g2ml_staffMessagesText('staff_messages.error_no_change', 'Nothing changed: the message was already handled, or no longer exists.'); // Say so.
            }
            else
            {
                $actionError = g2ml_staffMessagesText('staff_messages.error_failed', 'The message could not be changed. Please try again.'); // The database refused it.
            }
        }
        else
        {
            $recalled = g2ml_csrfRecallResult($csrfToken, $csrfFormName, $resultOwner); // Was this token already used for this form?

            if ($recalled === $postedChange) // Yes, for this change.
            {
                $done = $postedChange; // The first copy of the form did it.
            }
            else
            {
                $actionError = g2ml_staffMessagesText('staff_messages.error_session', 'Your session has expired. Please try again.'); // No: an old or wrong token.
            }
        }

        if ($done === 'handled') // Marked handled.
        {
            $actionSuccess = g2ml_staffMessagesText('staff_messages.success_handled', 'The message is marked as handled.'); // Say so.
        }
        elseif ($done === 'delete') // Deleted.
        {
            $actionSuccess = g2ml_staffMessagesText('staff_messages.success_deleted', 'The message is deleted.'); // Say so.
        }

        if (!$logged) // The activity log failed.
        {
            $actionWarning = g2ml_staffMessagesText('staff_messages.warning_not_logged', 'The change was made, but it could not be written to the activity log. Tell whoever looks after the server.'); // Ask for it to be passed on.
        }
    }
}

// ============================================================================
// What to show
// ============================================================================
// The page of the list; 1 is the newest.
$pageNumber = 1; // Start at the first page.

if (isset($_GET['page']) && is_string($_GET['page'])) // A page was asked for.
{
    $pageNumber = max(1, min(1000000, (int) $_GET['page'])); // Kept sensible.
}

// One message, when asked for.
$message       = null; // None until one is read.
$confirmDelete = false; // Not asking yet.

if (isset($_GET['message']) && is_string($_GET['message'])) // A message was asked for.
{
    $message = g2ml_contactMessageGet((int) $_GET['message']); // Read it.

    // A message just deleted is simply not there: no second notice.
    if ($message === null && $actionSuccess === '' && $actionError === '') // Not there, and nothing else to say.
    {
        $actionError = g2ml_staffMessagesText('staff_messages.error_not_found', 'That message could not be found. It may have been deleted.'); // Say so.
    }

    // The second step of deleting (a GET, which changes nothing).
    $confirmDelete = ($message !== null && $isLiveCopy && isset($_GET['confirm']) && $_GET['confirm'] === 'delete');
}

$total    = null; // Unknown until counted.
$messages = []; // Empty until read.
$lastPage = 1; // At least one page.

// The list is read only when one message is not being shown.
if ($message === null) // Showing the list.
{
    $total = g2ml_contactMessageCount(); // How many there are.

    if ($total !== null) // The count was read.
    {
        // ceil() rounds up: https://www.php.net/manual/en/function.ceil.php
        $lastPage   = max(1, (int) ceil($total / G2ML_CONTACT_MESSAGES_PER_PAGE));
        $pageNumber = min($pageNumber, $lastPage); // Never past the last page.
        $messages   = g2ml_contactMessageList($pageNumber); // Read this page.
    }
}

// The words for each e-mail state.
$emailLabels = [ // One entry per stored state.
    'sent'    => g2ml_staffMessagesText('staff_messages.email_sent', 'E-mailed to the team'), // It went.
    'failed'  => g2ml_staffMessagesText('staff_messages.email_failed', 'The e-mail failed'), // It did not.
    'pending' => g2ml_staffMessagesText('staff_messages.email_pending', 'E-mail result not recorded'), // Nothing recorded.
];
$handledText  = g2ml_staffMessagesText('staff_messages.status_handled', 'Handled'); // For handled messages.
$newText      = g2ml_staffMessagesText('staff_messages.status_open', 'Not handled'); // For waiting ones.
$testText     = g2ml_staffMessagesText('staff_messages.from_test_copy', 'Sent from a test site'); // For test-site messages.
$noSubject    = g2ml_staffMessagesText('staff_messages.no_subject', '(no subject)'); // For an empty subject.
$listAddress  = '/staff/contact-messages?page=' . $pageNumber; // The list page to go back to.
?>

<section class="py-4" aria-labelledby="staff-messages-heading">
    <div class="container">
        <h1 id="staff-messages-heading" class="h2 mb-2">
            <i class="fas fa-inbox me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.intro', 'Staff only. Messages sent with the contact form, newest first.')); // What the page is. ?></p>

        <?php if (!$isLiveCopy) { // A test copy: say so. ?>
        <div class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.test_copy_notice', 'This is not the live copy of the site. Messages can be read here, but not changed.')); // Why there are no buttons. ?></div>
        <?php } // End of the notice. ?>
        <?php if ($actionSuccess !== '') { // A change was made. ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($actionSuccess); // Which. ?></div>
        <?php } // End of success. ?>
        <?php if ($actionWarning !== '') { // Something to pass on. ?>
        <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput($actionWarning); // What. ?></div>
        <?php } // End of warning. ?>
        <?php if ($actionError !== '') { // Something went wrong. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($actionError); // What. ?></div>
        <?php } // End of error. ?>

        <?php if ($message !== null) { // One message. ?>
        <?php
        $messageUID = (int) $message['messageUID']; // Its number.
        $subject    = (string) $message['subject']; // Its subject.

        if ($subject === '') // Empty.
        {
            $subject = $noSubject; // None was given.
        }
        ?>
        <p><a href="<?php echo g2ml_sanitiseOutput($listAddress); // The list. ?>"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.back', 'Back to the list')); // The link. ?></a></p>
        <article class="card shadow-sm mb-3" aria-labelledby="staff-message-subject">
            <div class="card-body">
                <h2 id="staff-message-subject" class="h5 text-break"><?php echo g2ml_sanitiseOutput($subject); // Escaped. ?></h2>
                <dl class="row">
                    <dt class="col-sm-3"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.label_name', 'Name')); // Label. ?></dt>
                    <dd class="col-sm-9 text-break"><?php echo g2ml_sanitiseOutput((string) $message['senderName']); // Escaped. ?></dd>
                    <dt class="col-sm-3"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.label_email', 'Email address')); // Label. ?></dt>
                    <dd class="col-sm-9 text-break"><?php echo g2ml_sanitiseOutput((string) $message['senderEmail']); // Escaped. ?></dd>
                    <dt class="col-sm-3"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.label_received', 'Received')); // Label. ?></dt>
                    <dd class="col-sm-9"><?php echo g2ml_sanitiseOutput(g2ml_userDateTime((string) $message['receivedAt'])); // In the person's time zone. ?></dd>
                    <dt class="col-sm-3"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.label_delivery', 'E-mail')); // Label. ?></dt>
                    <dd class="col-sm-9"><?php echo g2ml_sanitiseOutput($emailLabels[$message['emailStatus']]); // Whether it went. ?></dd>
                    <?php if ($message['sourceCopy'] === 'test') { // From a test site. ?>
                    <dt class="col-sm-3"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.label_source', 'Source')); // Label. ?></dt>
                    <dd class="col-sm-9"><?php echo g2ml_sanitiseOutput($testText); // Said so. ?></dd>
                    <?php } // End of the source. ?>
                    <dt class="col-sm-3"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.label_status', 'Status')); // Label. ?></dt>
                    <dd class="col-sm-9 text-break"><?php
                    if ($message['handledAt'] === null) // Not handled yet.
                    {
                        echo g2ml_sanitiseOutput($newText); // Waiting.
                    }
                    else
                    {
                        echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.handled_on', 'Handled on {date} by {who}', [ // Escaped sentence.
                            'date' => g2ml_userDateTime((string) $message['handledAt']), // The date.
                            'who'  => (string) $message['handledByEmail'], // The staff member.
                        ])); // When and who.
                    }
                    ?></dd>
                </dl>
                <h3 class="h6"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.label_message', 'Message')); // Heading. ?></h3>
                <p class="text-break" style="white-space: pre-wrap;"><?php echo g2ml_sanitiseOutput((string) $message['messageText']); // Escaped; line breaks kept by the style. ?></p>

                <?php if ($confirmDelete) { // The second step. ?>
                <hr>
                <h3 class="h5"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.confirm_heading', 'Delete this message?')); // The question. ?></h3>
                <p><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.confirm_text', 'The saved message is deleted for good. The copy sent by e-mail is not affected.')); // What happens. ?></p>
                <form action="/staff/contact-messages?page=<?php echo $pageNumber; // A number. ?>" method="POST" class="d-flex flex-wrap gap-2">
                    <?php echo g2ml_csrfField('staff_message_delete_' . $messageUID); // This form's token. ?>
                    <input type="hidden" name="message_uid" value="<?php echo $messageUID; // A number. ?>">
                    <input type="hidden" name="change" value="delete">
                    <button type="submit" class="btn btn-danger"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.confirm_button', 'Yes, delete it')); // Do it. ?></button>
                    <a class="btn btn-outline-secondary" href="<?php echo g2ml_sanitiseOutput('/staff/contact-messages?message=' . $messageUID . '&page=' . $pageNumber); // Back. ?>"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.cancel', 'Cancel')); // Leave it. ?></a>
                </form>
                <?php } elseif ($isLiveCopy) { // The buttons, on the live copy only. ?>
                <div class="d-flex flex-wrap gap-2">
                    <?php if ($message['handledAt'] === null) { // Not handled yet. ?>
                    <form action="<?php echo g2ml_sanitiseOutput('/staff/contact-messages?message=' . $messageUID . '&page=' . $pageNumber); // Stay here. ?>" method="POST">
                        <?php echo g2ml_csrfField('staff_message_handled_' . $messageUID); // This form's token. ?>
                        <input type="hidden" name="message_uid" value="<?php echo $messageUID; // A number. ?>">
                        <input type="hidden" name="change" value="handled">
                        <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.button_handled', 'Mark as handled')); // Do it. ?></button>
                    </form>
                    <?php } // End of the handled button. ?>
                    <a class="btn btn-outline-danger" href="<?php echo g2ml_sanitiseOutput('/staff/contact-messages?message=' . $messageUID . '&page=' . $pageNumber . '&confirm=delete'); // Ask first. ?>"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.button_delete', 'Delete')); // The link. ?></a>
                </div>
                <?php } // End of the buttons. ?>
            </div>
        </article>
        <?php } elseif ($total === null || $messages === false) { // The list cannot be read. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.error_unreadable', 'The messages cannot be read. Check that migration 055 has been applied to the database.')); // Say why it may be. ?></div>
        <?php } elseif ($total === 0) { // Nothing saved. ?>
        <p><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.empty', 'There are no saved messages.')); // The empty page. ?></p>
        <?php } else { // The list. ?>
        <p><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.count', 'Saved messages: {count}', ['count' => (string) $total])); // How many. ?></p>
        <div class="list-group mb-3">
            <?php foreach ($messages as $row) { // One entry per message. ?>
            <?php
            $subject = (string) $row['subject']; // Its subject.

            if ($subject === '') // Empty.
            {
                $subject = $noSubject; // None was given.
            }

            // Whether it still waits.
            $stateClass = 'bg-warning text-dark'; // Colour for waiting.
            $stateText  = $newText; // Words for waiting.

            if ($row['handledAt'] !== null) // Already handled.
            {
                $stateClass = 'bg-secondary'; // Grey.
                $stateText  = $handledText; // Words for handled.
            }
            ?>
            <a class="list-group-item list-group-item-action" href="<?php echo g2ml_sanitiseOutput('/staff/contact-messages?message=' . (int) $row['messageUID'] . '&page=' . $pageNumber); // Open it. ?>">
                <span class="d-block fw-semibold text-break"><?php echo g2ml_sanitiseOutput($subject); // Escaped. ?></span>
                <span class="d-block text-break"><?php echo g2ml_sanitiseOutput($row['senderName'] . ' <' . $row['senderEmail'] . '>'); // Escaped. ?></span>
                <span class="d-block small"><?php echo g2ml_sanitiseOutput(g2ml_userDateTime((string) $row['receivedAt'])); // When. ?></span>
                <span class="badge <?php echo $stateClass; // Fixed words. ?> text-wrap"><?php echo g2ml_sanitiseOutput($stateText); // Handled or not. ?></span>
                <?php if ($row['emailStatus'] !== 'sent') { // Draw attention to it. ?>
                <span class="badge bg-danger text-wrap"><?php echo g2ml_sanitiseOutput($emailLabels[$row['emailStatus']]); // Failed or unknown. ?></span>
                <?php } // End of the e-mail badge. ?>
                <?php if ($row['sourceCopy'] === 'test') { // From a test site. ?>
                <span class="badge bg-info text-dark text-wrap"><?php echo g2ml_sanitiseOutput($testText); // Said so. ?></span>
                <?php } // End of the test badge. ?>
            </a>
            <?php } // End of the entries. ?>
        </div>
        <?php if ($lastPage > 1) { // More than one page. ?>
        <nav aria-label="<?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.pages_label', 'Pages of messages')); // For screen readers. ?>" class="d-flex flex-wrap align-items-center gap-3">
            <?php if ($pageNumber > 1) { // There is a newer page. ?>
            <a class="btn btn-outline-secondary" href="/staff/contact-messages?page=<?php echo $pageNumber - 1; // A number. ?>"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.newer', 'Newer')); // The link. ?></a>
            <?php } // End of newer. ?>
            <span><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.page_of', 'Page {page} of {pages}', ['page' => (string) $pageNumber, 'pages' => (string) $lastPage])); // Where we are. ?></span>
            <?php if ($pageNumber < $lastPage) { // There is an older page. ?>
            <a class="btn btn-outline-secondary" href="/staff/contact-messages?page=<?php echo $pageNumber + 1; // A number. ?>"><?php echo g2ml_sanitiseOutput(g2ml_staffMessagesText('staff_messages.older', 'Older')); // The link. ?></a>
            <?php } // End of older. ?>
        </nav>
        <?php } // End of the page links. ?>
        <?php } // End of what is shown. ?>
    </div>
</section>
