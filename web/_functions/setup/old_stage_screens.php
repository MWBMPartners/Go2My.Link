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
 * Go2My.Link — The setup wizard's old-data stage: the screens (O1 to O9)
 * (work item L7 of the live-import plan, #389 and #383)
 * ============================================================================
 *
 * Plain forms with buttons; no script is needed. Every value shown is escaped.
 * The old password field is never filled in again. Which screen shows is worked
 * out on every request from the private note of the run (old_stage.php).
 *
 * Uses g2ml_setupE() and g2ml_setupForm() from the wizard's page.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W8), #389 (L7)
 * ============================================================================
 */

// Direct access guard: compare the real resolved paths (#198).
$g2mlGuardScriptPath = ''; // No script path yet.

if (isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])) // The server names the script being run.
{
    $g2mlGuardScriptPath = $_SERVER['SCRIPT_FILENAME']; // Its path.
}

// https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for itself.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing.
}

unset($g2mlGuardScriptPath); // Not needed again.

require_once __DIR__ . DIRECTORY_SEPARATOR . 'old_stage.php'; // What each button does.

/**
 * A list of rows as a table that can be scrolled by keyboard.
 *
 * @param  string                           $heading What the list is.
 * @param  array<int, array<string, mixed>> $rows
 * @return string Escaped HTML.
 */
function g2ml_oldStageTable(string $heading, array $rows): string
{
    if (count($rows) === 0) // Nothing in it.
    {
        return '<p>' . g2ml_setupE($heading . ': none.') . '</p>'; // Said.
    }

    $html = '<div class="scroll" tabindex="0" role="region" aria-label="' . g2ml_setupE($heading) . '"><table><caption>' . g2ml_setupE($heading . ' (' . count($rows) . ')') . '</caption><thead><tr>'; // The head.

    foreach (array_keys($rows[0]) as $column) // Each column.
    {
        $html .= '<th scope="col">' . g2ml_setupE((string) $column) . '</th>'; // Its name.
    }

    $html .= '</tr></thead><tbody>'; // The body.

    foreach ($rows as $row) // Each row.
    {
        $html .= '<tr>'; // Start.

        foreach ($row as $value) // Each value.
        {
            if ($value === null) // Empty.
            {
                $value = '(none)'; // Said.
            }

            $html .= '<td>' . g2ml_setupE((string) $value) . '</td>'; // Escaped.
        }

        $html .= '</tr>'; // End.
    }

    return $html . '</tbody></table></div>'; // Done.
}

/**
 * Every result list of a check or verification.
 *
 * @param  array<int, array<int, array<string, mixed>>> $resultSets
 * @return string Escaped HTML.
 */
function g2ml_oldStageResultTables(array $resultSets): string
{
    $html = ''; // The lists.

    foreach ($resultSets as $rows) // Each list.
    {
        if (count($rows) === 0) // Nothing.
        {
            continue;
        }

        $heading = (string) reset($rows[0]); // Its first value names it.
        $trimmed = array(); // Rows without the repeated label.

        foreach ($rows as $row) // Each row.
        {
            if (array_key_exists('section', $row)) // The label column.
            {
                unset($row['section']); // Already the heading.
            }

            // Keep the row, now without the label column, for this list.
            $trimmed[] = $row;
        }

        if (count($trimmed[0]) === 0) // Only a label.
        {
            $html .= '<p>' . g2ml_setupE($heading) . '</p>'; // Said.
            continue;
        }

        $html .= g2ml_oldStageTable($heading, $trimmed); // Shown.
    }

    return $html; // All.
}

/**
 * The accounts that may own the old links with no organisation or administrator: the global
 * administrators who can sign in.
 *
 * @param  mysqli $db The site.
 * @return list<string> User names.
 */
function g2ml_oldStageOwners(mysqli $db): array
{
    $names  = array(); // None yet.
    $result = $db->query('SELECT `u`.`username` FROM `tblUsers` AS `u` WHERE ' . g2ml_effectiveRoleSQL('u') . " = 'GlobalAdmin' AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 AND `u`.`passwordHash` <> '' ORDER BY `u`.`username` LIMIT 100"); // Fixed statement.

    if (!($result instanceof mysqli_result)) // Could not be read.
    {
        return $names; // Nobody to choose, so nothing can move.
    }

    while (true)
    {
        $row = $result->fetch_row(); // The next.

        if (!is_array($row)) // No more.
        {
            break;
        }

        $names[] = (string) $row[0]; // Its name.
    }

    $result->free(); // Freed.

    return $names; // The names.
}

/**
 * The old password field, shown only when the password is not held.
 *
 * @param  array<string, mixed> $context
 * @param  string               $id      A unique id on the page.
 * @return string
 */
function g2ml_oldStagePasswordField(array $context, string $id): string
{
    if (g2ml_oldStagePasswordHeld($context)) // Held for now.
    {
        return ''; // Not asked again.
    }

    return '<label for="' . g2ml_setupE($id) . '">Old database password</label>'
        . '<input type="password" id="' . g2ml_setupE($id) . '" name="old_password" value="" required="required" autocomplete="off">';
}

/**
 * A tick box with its label.
 *
 * @param  string $name  The field.
 * @param  string $value What is sent when ticked.
 * @param  string $label Plain text.
 * @return string
 */
function g2ml_oldStageTick(string $name, string $value, string $label): string
{
    return '<label><input type="checkbox" name="' . g2ml_setupE($name) . '" value="' . g2ml_setupE($value) . '"> ' . g2ml_setupE($label) . '</label>';
}

/**
 * O1 and O2: what this does, and where the old database is.
 *
 * @param  array<string, mixed> $context Key post.
 * @param  array<string, mixed> $saved   Earlier settings, to fill the form.
 * @param  string               $tempDb  Earlier temporary database name.
 * @return string
 */
function g2ml_oldStageDetailsForm(array $context, array $saved, string $tempDb): string
{
    $values = array('old_host' => '', 'old_port' => '3306', 'old_database' => 'mwtools_mwlink', 'old_user' => '', 'temp_db' => $tempDb); // To start with.
    $map    = array('old_host' => 'host', 'old_port' => 'port', 'old_database' => 'database', 'old_user' => 'user'); // Saved names.

    foreach ($map as $field => $name) // Earlier values.
    {
        if (isset($saved[$name]) && is_string($saved[$name]))
        {
            $values[$field] = $saved[$name];
        }
    }

    foreach (array_keys($values) as $field) // What was just typed wins.
    {
        $typed = g2ml_installField($context['post'], $field);

        // Only a value that was actually typed replaces the earlier one.
        if ($typed !== '')
        {
            $values[$field] = $typed;
        }
    }

    $encryption = g2ml_installField($context['post'], 'old_encryption'); // The choice made.
    $options    = ''; // The choices.
    $choices    = array( // Value => words.
        G2ML_OLD_SOURCE_ENCRYPTION_VERIFY   => 'Encrypted, and the server\'s certificate is checked (recommended)',
        G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY => 'Encrypted, but the certificate is not checked',
        G2ML_OLD_SOURCE_ENCRYPTION_NONE     => 'Not encrypted (only for a private network)',
    );

    if (!isset($choices[$encryption])) // None sent.
    {
        $encryption = G2ML_OLD_SOURCE_ENCRYPTION_VERIFY; // The safe one.
    }

    foreach ($choices as $value => $words) // Each radio button.
    {
        $checked = '';

        // Tick the radio button that matches the choice made.
        if ($value === $encryption)
        {
            $checked = ' checked="checked"';
        }

        // Add this radio button to the list of choices.
        $options .= '<label><input type="radio" name="old_encryption" value="' . g2ml_setupE($value) . '"' . $checked . '> ' . g2ml_setupE($words) . '</label>';
    }

    // Build the form fields: the connection details, the protection choices and the temporary database name.
    $fields = g2ml_installInput('old_host', 'Old database server', 'text', $values['old_host'], 'off')
        . g2ml_installInput('old_port', 'Port', 'text', $values['old_port'], 'off')
        . g2ml_installInput('old_database', 'Old database name', 'text', $values['old_database'], 'off')
        . g2ml_installInput('old_user', 'Old database user name (one that may only read, if you can make one)', 'text', $values['old_user'], 'off')
        . g2ml_installInput('old_password', 'Old database password', 'password', '', 'off')
        . '<fieldset><legend>Protection of the connection</legend>' . $options
        . g2ml_oldStageTick('old_ack_noverify', '1', 'I understand that an unchecked certificate means another computer could pretend to be the old server and receive the password.')
        . g2ml_oldStageTick('old_private', '1', 'The old database is on this hosting\'s private network.')
        . '</fieldset>'
        . g2ml_installInput('temp_db', 'Temporary database (an empty one you made for this, on the new server)', 'text', $values['temp_db'], 'off');

    // Offered only during an installation: a working, locked site is never held closed from here (D-127 allows no
    // pause without a limit on a live site). Ticked to start with, unless this person has already said no.
    if (g2ml_oldImportLockState($context['lockFile']) === 'absent') // Still installing.
    {
        $holdChecked = ' checked="checked"'; // Ticked.

        if (isset($_SESSION[G2ML_MAINTENANCE_DECLINED_KEY])) // They said no.
        {
            $holdChecked = ''; // Left as they left it.
        }

        // Add the tick box that asks for the main site to be held closed during the import.
        $fields .= '<label><input type="checkbox" name="hold_site" value="1"' . $holdChecked . '> ' . g2ml_setupE(g2ml_wizardText('setup.hold_in_stage', 'Keep the main site and dashboard closed until the old data has been checked (short links keep working).')) . '</label>';
    }

    return '<p>The new database user must be added to the temporary database. The old server must allow this server to connect (the message will name the address if it does not).</p>'
        . g2ml_setupForm('old_test', $fields, 'Test and check (changes nothing)');
}

/**
 * O1: what is copied, what is not, where it goes and how long it stays.
 *
 * @return string
 */
function g2ml_oldStageIntro(): string
{
    return '<p>This reads the old service\'s database as it is now and brings the records into this site.</p>'
        . '<ul><li>Copied: organisations, accounts (without passwords), categories, links, settings and the whole activity history, including IP addresses, browser details and old API keys inside the history.</li>'
        . '<li>Never copied: old passwords, the old API key, licence and QR code tables.</li>'
        . '<li>The records go over the connection you choose into a temporary database on this server, then into the site. The temporary database is emptied when you finish.</li>'
        . '<li>The old database is only read. Nothing in it changes.</li>'
        . '<li>You need: the old database\'s details, this server allowed to connect to it, and an empty temporary database.</li></ul>'
        . '<p>You can skip this now and do it later: sign in to this wizard as a global administrator.</p>';
}

/**
 * The report of O3, and the button that starts the copy.
 *
 * @param  array<string, mixed> $context
 * @param  array<string, mixed> $state
 * @return string
 */
function g2ml_oldStageReport(array $context, array $state): string
{
    $report = $state['report']; // Names and numbers only.
    $html   = '<h3>What was found (nothing has been changed)</h3>';
    $line   = 'The connection is not encrypted.';

    // Say whether the connection to the old server is encrypted.
    if ($report['encrypted'] === true)
    {
        $line = 'The connection is encrypted.';
    }

    // Show the old server's version and the encryption sentence, then open the list of findings.
    $html .= '<p>' . g2ml_setupE('Old server version ' . $report['server_version'] . '. ' . $line) . '</p><ul>';

    foreach (array_merge($report['fit'], $report['lengths'], $report['problems']) as $sentence) // Each finding.
    {
        $html .= '<li>' . g2ml_setupE((string) $sentence) . '</li>';
    }

    // Close the list of findings.
    $html .= '</ul>';

    if (count($report['tables']) > 0) // Counts.
    {
        $rows    = array();
        $history = 0;

        // Make one row for each old table, and remember how many history rows there are.
        foreach ($report['tables'] as $table => $count)
        {
            $rows[] = array('Old table' => $table, 'Rows' => $count);

            // The history table's count decides how many batches the copy needs.
            if ($table === G2ML_OLD_COPY_HISTORY_TABLE)
            {
                $history = (int) $count;
            }
        }

        // Show the table of row counts and the estimate of how long the history takes.
        $html .= g2ml_oldStageTable('Rows to copy', $rows)
            . '<p>' . g2ml_setupE('The history takes about ' . (int) ceil($history / G2ML_OLD_COPY_BATCH_MAX_ROWS) . ' batches to copy, and about as many again to move.') . '</p>';
    }

    if (count($report['switch']) > 0) // Columns to look at.
    {
        $fields = '';

        // Offer one tick box for each column the person must look at before it is left behind.
        foreach (array_values($report['switch']) as $number => $name)
        {
            $fields .= g2ml_oldStageTick('accept_' . $number, $name, 'I have looked at ' . $name . '; it is safe to leave it behind.');
        }

        // Add the form that records what the person accepted and runs the check again.
        $html .= g2ml_setupForm('old_accept', $fields . g2ml_oldStagePasswordField($context, 'old-password-accept'), 'Check again');
    }

    if ($report['fit_ok'] === true && $report['lengths_ok'] === true && count($report['problems']) === 0) // Ready.
    {
        $fields = '';

        // The old database user may do more than read (or its rights could not be read), so warn about it and ask for the person's agreement.
        if ($report['can_write'] === true)
        {
            $html   .= '<div class="problem"><p>The old database user may do more than read (or its rights could not be read). The wizard only reads, but a user that may only read is safer.</p></div>';
            $fields .= g2ml_oldStageTick('ack_write', '1', 'Carry on with this user all the same.');
        }

        if (isset($report['earlier_copy']) && $report['earlier_copy'] === true) // A copy from an earlier run is still there.
        {
            $html   .= '<div class="problem"><p>The temporary database still holds a copy from an earlier run. It may be out of date, so it is not used: copying starts again from nothing.</p></div>';
            $fields .= g2ml_oldStageTick('fresh_copy', '1', 'Throw away the earlier copy and copy again.');
        }

        // Everything checked out, so add the form that starts the copy.
        $html .= g2ml_setupForm('old_copy', $fields . g2ml_oldStagePasswordField($context, 'old-password-copy'), 'Copy the old records');
    }

    return $html . '<details><summary>Change the old database details</summary>' . g2ml_oldStageDetailsForm($context, $state['settings'], (string) $state['temp_db']) . '</details>';
}

/**
 * The check after moving, part way: how far it has got, and the button that
 * carries on.
 *
 * @param  array<string, mixed> $context
 * @param  array<string, mixed> $state
 * @return string Escaped HTML.
 */
function g2ml_oldStageVerifyingScreen(array $context, array $state): string
{
    $html = '<h3>Checking the result</h3>'; // The heading.

    if ($context['db'] instanceof mysqli && isset($state['verify_run']) && is_string($state['verify_run'])) // The saved answers can be counted.
    {
        $report = g2ml_oldVerifyReport($context['db'], $state['temp_db'], $state['verify_run']); // Reads only.

        if ($report['ok'] === true) // Read.
        {
            $html .= '<p>' . g2ml_setupE($report['done'] . ' parts of the check are done.') . '</p>'; // How far.
        }
    }

    return $html . '<p>Each press checks as much as fits in one request, and keeps what it found. You can close this page and carry on later.</p>'
        . g2ml_setupForm('old_verify', '', 'Continue checking');
}

/**
 * The finished check after moving: the result, every list (read from the
 * temporary database each time the page is shown), the boxes that accept the
 * lists, and the buttons that finish or check again.
 *
 * @param  array<string, mixed> $context
 * @param  array<string, mixed> $state
 * @return string Escaped HTML.
 */
function g2ml_oldStageVerifiedScreen(array $context, array $state): string
{
    $verdict = (string) $state['verdict']; // The word kept in the note.
    $runID   = ''; // The run shown.
    $html    = '<h3>' . g2ml_setupE('Result of the check: ' . $verdict) . '</h3>'; // The verdict.

    if (isset($state['verify_run']) && is_string($state['verify_run'])) // There is one.
    {
        $runID = $state['verify_run']; // Its number.
    }

    if (isset($state['verify_newer']) && is_string($state['verify_newer']) && $state['verify_newer'] !== '') // How far behind the copy was.
    {
        $html .= '<p>' . g2ml_setupE($state['verify_newer']) . '</p>'; // Said.
    }

    $report = array('ok' => false, 'complete' => false); // Until it is read.

    if ($context['db'] instanceof mysqli && $runID !== '') // The saved answers can be read.
    {
        $report = g2ml_oldVerifyReport($context['db'], $state['temp_db'], $runID); // Reads only.
    }

    $shown = false; // Whether the lists are on this page.

    if ($report['ok'] === true && $report['complete'] === true) // Every list is there.
    {
        $html .= g2ml_oldStageResultTables($report['resultSets']); // Sections 1 to 5, in full.

        foreach ($report['taken'] as $list) // What was left behind, and ten links.
        {
            $html .= g2ml_oldStageTable((string) $list['heading'], $list['rows']); // Shown.
        }

        $_SESSION[G2ML_WIZARD_SESSION_KEY]['old_lists_shown'] = $runID; // This person has been shown this run's lists.
        $shown = true; // On the page.
    }
    else
    {
        unset($_SESSION[G2ML_WIZARD_SESSION_KEY]['old_lists_shown']); // Nothing shown, so nothing can be accepted.
        $html .= '<div class="problem" role="status"><p>The lists of this check are no longer in the temporary database, so they cannot be shown or accepted. Press "Check the result again" to make them again.</p></div>';
    }

    // The check passed, so offer to finish the import.
    if ($verdict === 'PASS' || $verdict === 'PASS (accepted)')
    {
        $html .= '<p>Finishing empties the temporary database and forgets the old database details. If g2my.link has not switched yet, bring newer records after it does, before finishing.</p>'
            . g2ml_setupForm('old_finish', '', 'Finish the old-data import');
    }

    if ($shown === true) // The lists can be accepted.
    {
        $fields = '<input type="hidden" name="verify_run" value="' . g2ml_setupE($runID) . '">' // The run whose lists were read.
            . g2ml_oldStageTick('accept_links', '1', 'I have read the link lists above (sections 2 and 3) and accept them as they are.')
            . g2ml_oldStageTick('accept_history', '1', 'I have read the history questions above (section 4) and accept them as they are.');
        $html  .= g2ml_setupForm('old_accept_lists', $fields, 'Accept what is ticked');
    }

    return $html . g2ml_setupForm('old_verify', '', 'Check the result again', 'secondary'); // A new run, from the beginning.
}

/**
 * The stage, for the page: the screen that fits where the run has got to.
 *
 * @param  array<string, mixed> $context Keys copyRoot, lockFile, creds, db, https, testCopy, post, now, cookiePath.
 * @param  bool                 $open    Whether to show the first form opened out (during an installation).
 * @return string Escaped HTML.
 */
function g2ml_oldStageBody(array $context, bool $open): string
{
    $driver  = new mysqli_driver(); // Error settings.
    $oldMode = $driver->report_mode;
    mysqli_report(MYSQLI_REPORT_OFF); // Answers, not exceptions.

    try
    {
        return g2ml_oldStageScreen($context, $open); // The screen.
    }
    finally
    {
        mysqli_report($oldMode); // Put back.
    }
}

/**
 * The work of g2ml_oldStageBody().
 *
 * @param  array<string, mixed> $context
 * @param  bool                 $open
 * @return string
 */
function g2ml_oldStageScreen(array $context, bool $open): string
{
    $html   = '<h2>Old data from the old service</h2>'; // The heading.
    $access = g2ml_oldStageAccess($context); // No import screen without the gate.

    if ($access['ok'] !== true)
    {
        if ($access['reason'] !== 'password_not_fresh') // Not something a password would cure.
        {
            return $html . '<p>' . g2ml_setupE($access['message']) . '</p>';
        }

        // Ask the person to type their own password again, because it is no longer fresh.
        return $html . '<p>To see or carry on with the old-data import, type your own password again.</p>'
            . g2ml_setupForm('old_reauth', '<label for="old-admin-password">Your password</label><input type="password" id="old-admin-password" name="admin_password" value="" required="required" autocomplete="current-password">', 'Confirm password');
    }

    $state = g2ml_oldStageLoad($context); // Where the run is.
    $phase = $state['phase'];

    // No run is under way (none yet, finished, or the note was unreadable): show the introduction and the details form.
    if ($phase === 'none' || $phase === 'finished' || $phase === 'unreadable')
    {
        if ($phase === 'finished')
        {
            $html .= '<p>The old data was brought across and the import finished. You can run it again to bring anything added since; records already here are skipped.</p>';
            $open  = false;
        }

        // Tell the person when the note of an earlier run could not be read.
        if ($phase === 'unreadable')
        {
            $html .= '<div class="problem" role="alert"><p>The note of an earlier run could not be read. Type the details again.</p></div>';
        }

        // By default the details section starts closed.
        $tag = '<details>';

        // Open the details section when the caller asked for it open.
        if ($open === true)
        {
            $tag = '<details open="open">';
        }

        // Show the details section with the introduction and the form for the old database's details.
        return $html . $tag . '<summary>Bring the old data across</summary>' . g2ml_oldStageIntro() . g2ml_oldStageDetailsForm($context, array(), '') . '</details>';
    }

    // Remind the person which old and temporary databases this run uses.
    $html .= '<p>' . g2ml_setupE('Old database "' . $state['settings']['database'] . '" on "' . $state['settings']['host'] . '", temporary database "' . $state['temp_db'] . '".') . '</p>';

    if ($phase === 'tested')
    {
        $html .= g2ml_oldStageReport($context, $state);
    }
    elseif ($phase === 'copy')
    {
        $progress = g2ml_oldCopyProgress($context['db'], $state['temp_db']); // Reads only.
        $html    .= '<h3>Copying the old records</h3><p>' . g2ml_setupE($progress['percent'] . '% copied.') . '</p>'
            . '<p><progress max="100" value="' . (int) $progress['percent'] . '" aria-label="Old records copied">' . (int) $progress['percent'] . '%</progress></p>'
            . '<p>Each press copies as much as fits in one request. You can close this page and carry on later.</p>'
            . g2ml_setupForm('old_copy', g2ml_oldStagePasswordField($context, 'old-password-copy'), 'Continue');
    }
    elseif ($phase === 'copied')
    {
        $fields = g2ml_oldStageTick('accept_request_data', '1', 'If the check counts history rows with password-like words: I accept that they are copied exactly.');
        $html  .= '<h3>Check before moving</h3><p>The copy is complete. This check reads it and changes nothing.</p>'
            . g2ml_setupForm('old_check', $fields, 'Run the check before moving');
    }
    elseif ($phase === 'checked')
    {
        $options = '<option value="">Choose an account</option>';

        // List each account that may own the old links that belong to no organisation.
        foreach (g2ml_oldStageOwners($context['db']) as $name)
        {
            $options .= '<option value="' . g2ml_setupE($name) . '">' . g2ml_setupE($name) . '</option>';
        }

        // Show the screen for moving the records, with the owner choice and a button to run the check again.
        $html .= '<h3>Move the records</h3><p>The check before moving passed.</p>'
            . '<p>Old links of an organisation go to that organisation\'s administrator. Choose who gets the rest.</p>'
            . g2ml_setupForm('old_move', '<label for="links_owner">Who owns old links that belong to no organisation, or to an organisation with no administrator? Choose the account of the old service\'s owner. This cannot be changed by moving again.</label><select id="links_owner" name="links_owner" required="required">' . $options . '</select>', 'Move the records into the site')
            . g2ml_setupForm('old_check', '', 'Run the check again', 'secondary');
    }
    elseif ($phase === 'move')
    {
        $total = count(g2ml_move_files());
        $html .= '<h3>Moving the records</h3><p>' . g2ml_setupE((int) $state['move_index'] . ' of ' . $total . ' steps are done.') . '</p>'
            . '<p><progress max="' . (int) $total . '" value="' . (int) $state['move_index'] . '" aria-label="Move steps done">' . (int) $state['move_index'] . '</progress></p>';

        // Say how many history rows are still to be moved, once that number is known.
        if ($state['history_left'] !== null)
        {
            $html .= '<p>' . g2ml_setupE((int) $state['history_left'] . ' history rows are still to move.') . '</p>';
        }

        // Add the button that carries on with the move.
        $html .= g2ml_setupForm('old_move', '', 'Continue');
    }
    elseif ($phase === 'moved')
    {
        $html .= '<h3>Check the result</h3><p>The records are moved.</p>' . g2ml_setupForm('old_verify', '', 'Check the result');
    }
    elseif ($phase === 'verifying')
    {
        $html .= g2ml_oldStageVerifyingScreen($context, $state);
    }
    elseif ($phase === 'verified')
    {
        $html .= g2ml_oldStageVerifiedScreen($context, $state);
    }

    // Once a copy exists, let the person bring newer records.
    if (in_array($phase, array('copied', 'checked', 'move', 'moved', 'verifying', 'verified'), true))
    {
        $html .= g2ml_setupForm('old_newer', g2ml_oldStagePasswordField($context, 'old-password-newer'), 'Bring newer records', 'secondary');
    }

    // When the old database password is being held, offer to forget it.
    if (g2ml_oldStagePasswordHeld($context))
    {
        $html .= g2ml_setupForm('old_forget', '', 'Forget the old database password', 'secondary');
    }

    // Say so when throwing the copy away would also open a site held closed for this import.
    $discardText = 'Empty the temporary database and forget the details. Records already moved stay in the site.';
    $held        = g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($context['copyRoot']), time()); // The switch.

    if ($held['state'] === 'on' && $held['reason'] === 'old-import') // Discard reopens it.
    {
        $discardText .= ' This also opens the main site and dashboard to visitors again.';
    }

    return $html . '<details><summary>Throw away this copy and start again</summary>'
        . g2ml_setupForm('old_discard', g2ml_oldStageTick('sure', '1', $discardText), 'Throw away the copy', 'secondary')
        . '</details>';
}
