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
 * Go2My.Link — Saved contact-form messages (#352, D-067)
 * ============================================================================
 *
 * Every message sent with the public contact form is saved in
 * tblContactMessages as well as e-mailed. Only what the visitor typed is kept
 * (name, e-mail address, subject, message), with the time, whether the e-mail
 * went and which copy of the site took it. No IP address, browser details or
 * account number.
 *
 * Used by the contact page, the staff page (pages/staff/contact-messages/) and
 * account export and erasure (data_rights.php). The clean-up that deletes old
 * messages is in cron.php.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #352
 * ============================================================================
 */

// The path of the file the web server was asked for; empty when there is none.
$g2mlGuardScriptPath = ''; // The requested file's path.

// isset() checks the entry exists before it is read.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The server gave one.
{
    // Keep it as text.
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME'];
}

// Somebody opening this file directly is sent to the home page. Real, resolved
// paths are compared (#198): https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for directly.
{
    // Redirect to the main site.
    header('Location: https://go2my.link');
    // Stop here.
    exit;
}

// The guard variable is no longer needed.
unset($g2mlGuardScriptPath);

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// How many messages the staff list shows on one page.
const G2ML_CONTACT_MESSAGES_PER_PAGE = 25; // Used for the list and its page count.

// The most characters each typed field may hold. The e-mail address has no
// number here: its validity check limits it.
const G2ML_CONTACT_NAME_MAX    = 200;   // The name.
const G2ML_CONTACT_SUBJECT_MAX = 200;   // The subject.
const G2ML_CONTACT_MESSAGE_MAX = 10000; // The message.

// The longest address filter_var() accepts, for the form's maxlength.
const G2ML_CONTACT_EMAIL_MAX = 254; // The e-mail box.

// The database's error number for "table does not exist" (ER_NO_SUCH_TABLE):
// https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html
const G2ML_CONTACT_NO_TABLE_ERROR = 1146; // Same number on MariaDB.

/**
 * PURE — which typed fields are too long. Characters are counted, not bytes,
 * and a line break counts as one, as the browser's maxlength counts it (a form
 * sends it as two).
 *
 * @param  string $name     The visitor's name.
 * @param  string $subject  The subject.
 * @param  string $message  The message.
 * @return array<string, int>  Form field name => its limit; empty when all fit.
 */
function g2ml_contactMessageTooLong(string $name, string $subject, string $message): array // Declare the length check.
{
    // Each field with its text and limit.
    $fields = [
        'contact_name'    => [$name, G2ML_CONTACT_NAME_MAX],       // The name.
        'contact_subject' => [$subject, G2ML_CONTACT_SUBJECT_MAX], // The subject.
        'contact_message' => [$message, G2ML_CONTACT_MESSAGE_MAX], // The message.
    ];

    // The fields over their limit.
    $tooLong = []; // None yet.

    // Look at each one.
    foreach ($fields as $fieldName => [$text, $limit]) // Text and limit unpacked.
    {
        // mb_strlen() counts characters: https://www.php.net/manual/en/function.mb-strlen.php
        if (mb_strlen(str_replace("\r\n", "\n", $text), 'UTF-8') > $limit) // Over the limit.
        {
            $tooLong[$fieldName] = $limit; // Note it.
        }
    }

    return $tooLong; // The answer.
}

/**
 * PURE — whether a database fault only says that a table does not exist. Used by
 * account export and erasure around queries on tblContactMessages alone, so
 * that a database without the table counts as holding no messages.
 *
 * @param  \Throwable $fault  What was thrown.
 * @return bool
 */
function g2ml_contactMessageTableMissing(\Throwable $fault): bool // Declare the test.
{
    // Only a database fault with that exact number.
    return ($fault instanceof \mysqli_sql_exception && $fault->getCode() === G2ML_CONTACT_NO_TABLE_ERROR);
}

/**
 * Save one message, before it is e-mailed. Its e-mail state starts as
 * 'pending' until g2ml_contactMessageRecordEmail() is called.
 *
 * @param  string $name        The visitor's name.
 * @param  string $email       The visitor's e-mail address.
 * @param  string $subject     The subject; may be empty.
 * @param  string $message     The message.
 * @param  bool   $isLiveCopy  Whether the live copy of the site took it (D-029).
 * @return int|null            The message's number, or null when it was not saved.
 */
function g2ml_contactMessageSave(string $name, string $email, string $subject, string $message, bool $isLiveCopy): ?int // Declare the save.
{
    // Which copy of the site took the message; test copies share the database.
    $sourceCopy = 'test'; // Assume not live.

    // Only the live copy is labelled live.
    if ($isLiveCopy) // The live copy took it.
    {
        $sourceCopy = 'live'; // From the live site.
    }

    // A problem here must never stop the e-mail, so it is caught.
    try
    {
        // mb_scrub() replaces bytes that are not valid UTF-8, which the
        // database would refuse: https://www.php.net/manual/en/function.mb-scrub.php
        $messageUID = dbInsert( // Insert the row.
            'INSERT INTO `tblContactMessages` (`senderName`, `senderEmail`, `subject`, `messageText`, `sourceCopy`) VALUES (?, ?, ?, ?, ?)',
            'sssss', // Five text values.
            [mb_scrub($name, 'UTF-8'), mb_scrub($email, 'UTF-8'), mb_scrub($subject, 'UTF-8'), mb_scrub($message, 'UTF-8'), $sourceCopy] // Cleaned text, in column order.
        );
    }
    catch (\Throwable $e) // Any fault at all.
    {
        // The kind of fault only: its text could quote what the visitor typed.
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_contactMessageSave failed (' . get_class($e) . ').');

        return null; // Not saved.
    }

    // dbInsert() answers the new row's number when it worked.
    if (!is_int($messageUID)) // Anything else is a failure.
    {
        return null; // Not saved.
    }

    return $messageUID; // Saved.
}

/**
 * Record whether the saved message was e-mailed to the team.
 *
 * @param  int  $messageUID  The message.
 * @param  bool $sent        What the mail function answered.
 * @return bool              Whether this was recorded.
 */
function g2ml_contactMessageRecordEmail(int $messageUID, bool $sent): bool // Declare the update.
{
    // The word stored.
    $status = 'failed'; // Assume it failed.

    // The mail function accepted it.
    if ($sent) // Choose the word.
    {
        $status = 'sent'; // Handed to the mail server.
    }

    // dbUpdate() answers false when the statement failed.
    $affected = dbUpdate( // Write it to the row.
        'UPDATE `tblContactMessages` SET `emailStatus` = ? WHERE `messageUID` = ?',
        'si', // Text, then number.
        [$status, $messageUID] // The values.
    );

    return ($affected !== false); // True unless it failed.
}

/**
 * How many messages are saved.
 *
 * @return int|null  null when the table cannot be read.
 */
function g2ml_contactMessageCount(): ?int // Declare the count.
{
    // One row with the count.
    $row = dbSelectOne('SELECT COUNT(*) AS `total` FROM `tblContactMessages`'); // Count every row.

    // false or null means it could not be read.
    if (!is_array($row)) // Not read.
    {
        return null; // Unknown.
    }

    return (int) $row['total']; // The count.
}

/**
 * One page of the list, newest first. The message text is not read.
 *
 * @param  int $page  1 for the newest.
 * @return array<int, array<string, mixed>>|false  false when it cannot be read.
 */
function g2ml_contactMessageList(int $page): array|false // Declare the list.
{
    // How many newer messages come before this page.
    $offset = (max(1, $page) - 1) * G2ML_CONTACT_MESSAGES_PER_PAGE; // Pages start at 1.

    // Read just this page.
    return dbSelect(
        'SELECT `messageUID`, `senderName`, `senderEmail`, `subject`, `emailStatus`, `sourceCopy`, `receivedAt`, `handledAt` FROM `tblContactMessages` ORDER BY `receivedAt` DESC, `messageUID` DESC LIMIT ? OFFSET ?',
        'ii', // Two whole numbers.
        [G2ML_CONTACT_MESSAGES_PER_PAGE, $offset] // How many, and how many to skip.
    );
}

/**
 * One whole message, with the e-mail address of the staff member who marked it
 * handled.
 *
 * @param  int $messageUID  The message.
 * @return array<string, mixed>|null  null when there is none, or it cannot be read.
 */
function g2ml_contactMessageGet(int $messageUID): ?array // Declare the single read.
{
    // The message and, where there is one, who handled it.
    $row = dbSelectOne(
        'SELECT `m`.`messageUID`, `m`.`senderName`, `m`.`senderEmail`, `m`.`subject`, `m`.`messageText`, `m`.`emailStatus`, `m`.`sourceCopy`, `m`.`receivedAt`, `m`.`handledAt`, `u`.`email` AS `handledByEmail` FROM `tblContactMessages` AS `m` LEFT JOIN `tblUsers` AS `u` ON `u`.`userUID` = `m`.`handledByUserUID` WHERE `m`.`messageUID` = ?',
        'i', // One whole number.
        [$messageUID] // The message.
    );

    // false or null means there is nothing to show.
    if (!is_array($row)) // Not found or not read.
    {
        return null; // None.
    }

    return $row; // The message.
}

/**
 * Make one change a staff member asked for: mark a message handled, or delete
 * it. The change is written to the activity log with the message's number only.
 *
 * @param  int    $messageUID  The message.
 * @param  string $change      'handled' or 'delete'.
 * @param  int    $staffUID    Who made the change.
 * @return array{success: bool, errorCode: string, logged: bool}  errorCode: 'invalid', 'no_change' or 'failed'.
 */
function g2ml_contactMessageApply(int $messageUID, string $change, int $staffUID): array // Declare the change.
{
    // Mark it handled, only once, keeping who did it first.
    if ($change === 'handled') // Handled was asked for.
    {
        $affected = dbUpdate(
            'UPDATE `tblContactMessages` SET `handledAt` = UTC_TIMESTAMP(), `handledByUserUID` = ? WHERE `messageUID` = ? AND `handledAt` IS NULL',
            'ii', // Two whole numbers.
            [$staffUID, $messageUID] // Who, and which message.
        );
    }
    // Delete it for good.
    elseif ($change === 'delete') // Delete was asked for.
    {
        $affected = dbDelete('DELETE FROM `tblContactMessages` WHERE `messageUID` = ?', 'i', [$messageUID]); // Remove the row.
    }
    else
    {
        return ['success' => false, 'errorCode' => 'invalid', 'logged' => false]; // Not a change we know.
    }

    // false, or a number below 0, means the statement failed.
    if ($affected === false || $affected < 0) // Failed.
    {
        return ['success' => false, 'errorCode' => 'failed', 'logged' => false]; // Say so.
    }

    // No row changed: it was already handled, or is gone.
    if ($affected === 0) // Nothing matched.
    {
        return ['success' => false, 'errorCode' => 'no_change', 'logged' => false]; // Nothing done.
    }

    // Record who did it. The two names are written out so that a test can find
    // each one and see that it is always kept (activity_logger.php).
    $context = ['userUID' => $staffUID, 'logData' => ['messageUID' => $messageUID]]; // Number only, never the words.

    if ($change === 'handled') // Which record to write.
    {
        $logged = logActivity('contact_message_handled', 'success', null, $context); // Marked handled.
    }
    else
    {
        $logged = logActivity('contact_message_deleted', 'success', null, $context); // Deleted.
    }

    return ['success' => true, 'errorCode' => '', 'logged' => $logged]; // Done.
}

/**
 * PURE — whether a saved message came from this e-mail address. The whole
 * address must be the same, ignoring only capital letters A to Z and spaces
 * around it. The database's own comparison also treats accented and plain
 * letters as equal, so it is never relied on alone: that could hand one
 * person's message to another.
 *
 * @param  string $senderEmail   The address on the message.
 * @param  string $accountEmail  The account's address.
 * @return bool
 */
function g2ml_contactMessageIsFrom(string $senderEmail, string $accountEmail): bool // Declare the test.
{
    // The account's address, in one form.
    $wanted = strtolower(trim($accountEmail));

    // An empty address matches nothing.
    if ($wanted === '') // Nothing to compare with.
    {
        return false; // No match.
    }

    return (strtolower(trim($senderEmail)) === $wanted); // Byte for byte.
}
