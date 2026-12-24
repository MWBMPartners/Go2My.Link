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
 * Go2My.Link — The setup wizard's old-data stage: what each button does
 * (work item L7 of the live-import plan, wizard stage W8, #389 and #383)
 * ============================================================================
 *
 * The stage copies the old MWlink tables, read live from the old server, into
 * an empty temporary database on the new server, then runs the existing check,
 * move and verification on that copy (D-131). The screens are in
 * old_stage_screens.php. This file does the work.
 *
 * WHO MAY RUN IT. Only a signed-in global administrator, on a live copy, over
 * HTTPS. Before every step g2ml_oldStageAccess() reads the account again
 * (two-step sign-in and a due password change refuse) and calls
 * g2ml_oldImportAllowed() (D-134, D-135). The wizard never claims the gate's
 * "first install" mode: a password typed in the last 15 minutes (renewed by
 * each step, 8 hours at most) is always needed, on a first install too.
 *
 * WHAT IS REMEMBERED. A small private file, web/_auth_keys/.old_import_state.json,
 * holds how far the run has got and the old server's details WITHOUT the
 * password, so a closed browser or a killed request can be carried on from. The
 * old password is only ever held encrypted in the wizard's server-side session,
 * with its key in a cookie (old_source.php); it is never written to a file,
 * printed or logged.
 *
 * ONE STEP AT A TIME. A named database lock stops two requests working on the
 * same import. A request does as many batches as fit its time budget and then
 * answers; the next press carries on. No script is needed.
 *
 * Dependencies: install_screens.php and wizard_access.php (loaded by the page),
 * old_source*.php, old_import_gate.php and web/_sql/move_old_data.php.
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

if (!defined('G2ML_MOVE_FUNCTIONS_ONLY')) // The move program must not run itself.
{
    define('G2ML_MOVE_FUNCTIONS_ONLY', true); // Only its functions are wanted.
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'old_source_copy.php'; // The read-only doorway, the fit check and the copier.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'old_import_gate.php'; // Who may run the import.
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'move_old_data.php'; // The check, move and verification.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'old_verify.php'; // The check after moving, in short pieces.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'maintenance.php'; // Keeping the site closed meanwhile (W5).

// The private note of how far the run has got.
if (!defined('G2ML_OLD_STAGE_STATE_FILE'))
{
    define('G2ML_OLD_STAGE_STATE_FILE', '.old_import_state.json'); // In web/_auth_keys.
}

// The private count of connection tries in a day.
if (!defined('G2ML_OLD_STAGE_TRIES_FILE'))
{
    define('G2ML_OLD_STAGE_TRIES_FILE', '.old_source_tries'); // In web/_auth_keys.
}

/**
 * The full path of one private file of the stage.
 *
 * @param  array<string, mixed> $context Key copyRoot.
 * @param  string               $name    The file's name.
 * @return string
 */
function g2ml_oldStagePath(array $context, string $name): string
{
    return $context['copyRoot'] . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . $name; // Beside the credentials.
}

/**
 * The saved note of the run.
 *
 * @param  array<string, mixed> $context Key copyRoot.
 * @return array<string, mixed> Key 'phase' is always set: 'none' when there is no note, 'unreadable' when it cannot be used.
 */
function g2ml_oldStageLoad(array $context): array
{
    $file = g2ml_oldStagePath($context, G2ML_OLD_STAGE_STATE_FILE); // Where it is.
    clearstatcache(true, $file); // Ask the disk, not PHP's memory.

    if (!file_exists($file) && !is_link($file)) // Nothing saved.
    {
        return array('phase' => 'none'); // Not started.
    }

    if (is_link($file) || !is_file($file)) // Not a plain file.
    {
        return array('phase' => 'unreadable'); // Not used.
    }

    $state = json_decode((string) file_get_contents($file), true); // Read it.

    if (!is_array($state) || !isset($state['phase']) || !is_string($state['phase'])) // Damaged.
    {
        return array('phase' => 'unreadable'); // Not used.
    }

    return $state; // The note.
}

/**
 * Save the note of the run.
 *
 * @param  array<string, mixed> $context Key copyRoot.
 * @param  array<string, mixed> $state   Never holds the old password.
 * @return bool
 */
function g2ml_oldStageSave(array $context, array $state): bool
{
    $text = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE); // As text.

    if (!is_string($text)) // Could not be written as text.
    {
        return false; // Not saved.
    }

    return g2ml_installWritePrivate(g2ml_oldStagePath($context, G2ML_OLD_STAGE_STATE_FILE), $text); // Private and whole, or not at all.
}

/**
 * Whether the site's database is built (so there is somewhere to move to).
 *
 * @param  array<string, mixed> $context Keys copyRoot, db.
 * @return bool
 */
function g2ml_oldStageSiteBuilt(array $context): bool
{
    if (!($context['db'] instanceof mysqli)) // No database.
    {
        return false; // No.
    }

    $state = g2ml_planDetectState($context['db'], $context['copyRoot']); // Reads only.

    return ($state['ok'] === true && ($state['state'] === 'tracked' || $state['state'] === 'adoptable') && $state['installing'] === false); // Built.
}

/**
 * Whether the signed-in person may run an import step now. Call it before EVERY
 * step and before showing any import screen. On a yes the password window slides.
 *
 * @param  array<string, mixed> $context Keys db, lockFile, creds, https, testCopy.
 * @return array{ok: bool, reason: string, message: string}
 */
function g2ml_oldStageAccess(array $context): array
{
    $refused = array('ok' => false, 'reason' => 'refused', 'message' => G2ML_OLD_IMPORT_REFUSAL); // Until every test passes.

    if ($context['testCopy'] !== false || $context['https'] !== true) // A test copy, or not secure.
    {
        return $refused; // Refused.
    }

    if (!($context['db'] instanceof mysqli) || $context['creds']['state'] !== 'ready') // No database.
    {
        return $refused; // Refused.
    }

    if (!isset($_SESSION[G2ML_WIZARD_SESSION_KEY]) || !is_array($_SESSION[G2ML_WIZARD_SESSION_KEY])) // Not in the wizard.
    {
        return $refused; // Refused.
    }

    $grant = $_SESSION[G2ML_WIZARD_SESSION_KEY]; // How this person came in.

    // Only a sign-in has an account. An 'unlocked', 'install' or 'recovery' session never passes.
    if (!isset($grant['mode'], $grant['user_uid']) || $grant['mode'] !== 'signin' || !is_int($grant['user_uid']) || $grant['user_uid'] <= 0)
    {
        return $refused; // Refused.
    }

    $account = g2ml_wizardAccountFacts($context['db'], '', '', $grant['user_uid']); // Read again.

    // Two-step sign-in, a due password change, or an account no longer allowed.
    if ($account['error'] !== false || g2ml_wizardSignInDecide($account, false) !== '')
    {
        return $refused; // Refused.
    }

    $reauthAt = 0; // When the window was last renewed.
    $typedAt  = 0; // When the password was last typed.

    if (isset($grant['password_typed_at']) && is_int($grant['password_typed_at'])) // The sign-in itself was a typed password.
    {
        $reauthAt = $grant['password_typed_at']; // Its time.
        $typedAt  = $grant['password_typed_at']; // Its time.
    }

    if (isset($grant['old_reauth_at'], $grant['old_typed_at']) && is_int($grant['old_reauth_at']) && is_int($grant['old_typed_at'])) // A later step or retyping.
    {
        $reauthAt = $grant['old_reauth_at']; // Newer.
        $typedAt  = $grant['old_typed_at']; // Newer.
    }

    $decision = g2ml_oldImportAllowed($context['db'], $context['lockFile'], array( // The gate.
        'site_database'    => $context['creds']['name'], // The site's own database.
        'channel'          => 'web',                     // A web page.
        'install_token_ok' => false,                     // So the "first install" shortcut is never used here.
        'https'            => true,                      // Checked above.
        'test_copy'        => false,                     // Checked above.
        'user_uid'         => $grant['user_uid'],        // The account.
        'reauth_at'        => $reauthAt,                 // From the server-side session only.
        'typed_at'         => $typedAt,                  // From the server-side session only.
        'ignore_sign_in_lock' => true,                   // The sign-in page's lock does not apply here (#455).
    ));

    if ($decision['allowed'] !== true || $decision['mode'] !== 'global_admin') // No.
    {
        return array('ok' => false, 'reason' => $decision['reason'], 'message' => G2ML_OLD_IMPORT_REFUSAL); // The fixed sentence.
    }

    $_SESSION[G2ML_WIZARD_SESSION_KEY]['old_reauth_at'] = $decision['reauth_at']; // The window slides.
    $_SESSION[G2ML_WIZARD_SESSION_KEY]['old_typed_at']  = $decision['typed_at']; // Kept.

    return array('ok' => true, 'reason' => 'global_admin', 'message' => ''); // Yes.
}

/**
 * The key half of the held password, from the browser's cookie.
 *
 * @return string|null
 */
function g2ml_oldStageCookieKey(): ?string
{
    if (isset($_COOKIE[G2ML_OLD_SOURCE_COOKIE_NAME]) && is_string($_COOKIE[G2ML_OLD_SOURCE_COOKIE_NAME])) // Sent.
    {
        return $_COOKIE[G2ML_OLD_SOURCE_COOKIE_NAME]; // It.
    }

    return null; // Not sent.
}

/**
 * Whether the old password is held and this browser has its key.
 *
 * @param  array<string, mixed> $context Key now.
 * @return bool
 */
function g2ml_oldStagePasswordHeld(array $context): bool
{
    return (g2ml_oldStageCookieKey() !== null && g2ml_oldSourceSecretHeld($_SESSION, $context['now'])); // Both halves.
}

/**
 * Forget the held password, here and in the browser.
 *
 * @param  array<string, mixed> $context Key cookiePath.
 * @return void
 */
function g2ml_oldStageWipePassword(array $context): void
{
    g2ml_oldSourceSecretWipe($_SESSION); // The encrypted half.

    if (!headers_sent()) // A cookie can still be sent.
    {
        setcookie(G2ML_OLD_SOURCE_COOKIE_NAME, '', g2ml_oldSourceCookieWipeOptions($context['cookiePath'])); // The key half.
    }

    unset($_COOKIE[G2ML_OLD_SOURCE_COOKIE_NAME]); // And for the rest of this request.
}

/**
 * The connection settings from the saved note, in the library's shape.
 *
 * @param  array<string, mixed> $saved The note's 'settings'.
 * @return array<string, mixed>
 */
function g2ml_oldStageSettings(array $saved): array
{
    $settings = array('host' => '', 'port' => '3306', 'database' => '', 'user' => '', 'encryption' => G2ML_OLD_SOURCE_ENCRYPTION_VERIFY, 'private_network' => false); // To start with.

    foreach (array('host', 'port', 'database', 'user', 'encryption') as $name) // Text settings.
    {
        if (isset($saved[$name]) && is_string($saved[$name])) // Given.
        {
            $settings[$name] = $saved[$name]; // Used.
        }
    }

    if (isset($saved['private_network']) && $saved['private_network'] === true) // Ticked.
    {
        $settings['private_network'] = true; // Used.
    }

    return $settings; // The settings.
}

/**
 * Connect to the old database, with a password just typed or with the held one.
 *
 * @param  array<string, mixed> $context  Keys copyRoot, cookiePath, now.
 * @param  array<string, mixed> $settings From g2ml_oldStageSettings().
 * @param  string               $typed    The password just typed, or ''.
 * @return array<string, mixed> The library's answer: ok, link, message, encrypted, server_version, seen_address.
 */
function g2ml_oldStageOpenOld(array $context, array $settings, #[\SensitiveParameter] string $typed): array
{
    if ($typed === '') // Carry on with the held password.
    {
        return g2ml_oldSourceResume($settings, g2ml_oldStageCookieKey(), $_SESSION, null, $context['now']); // Not counted as a try.
    }

    $answer = g2ml_oldSourceOpen($settings, $typed, $_SESSION, g2ml_oldStagePath($context, G2ML_OLD_STAGE_TRIES_FILE), null, $context['now']); // Counted.

    if ($answer['ok'] !== true) // Refused or unreachable.
    {
        return $answer; // Nothing is held.
    }

    $key = g2ml_oldSourceSecretStore($_SESSION, $typed, $context['now']); // Encrypted, for the next requests.

    if ($key !== false && !headers_sent()) // Stored.
    {
        setcookie(G2ML_OLD_SOURCE_COOKIE_NAME, $key, g2ml_oldSourceCookieOptions($context['cookiePath'])); // The key goes to the browser only.
        $_COOKIE[G2ML_OLD_SOURCE_COOKIE_NAME] = $key; // And serves the rest of this request.
    }

    g2ml_wizardLog('old-data import: connected to the old database ' . g2ml_oldStageLogFacts($settings, $answer['encrypted'])); // Never the password.

    return $answer; // Connected.
}

/**
 * The connection facts that may be logged.
 *
 * @param  array<string, mixed> $settings
 * @param  bool                 $encrypted
 * @return string
 */
function g2ml_oldStageLogFacts(array $settings, bool $encrypted): string
{
    $parts = array(); // name=value.

    foreach (g2ml_oldSourceLogFacts($settings, $encrypted) as $name => $value) // The user name is already cut to one letter.
    {
        $parts[] = $name . '=' . preg_replace('/[^A-Za-z0-9._*-]/', '?', $value); // Nothing that could break a log line.
    }

    return '(' . implode(' ', $parts) . ')'; // One line.
}

/**
 * A fresh connection to the new site's database, for the copy and the move
 * (they change connection settings, so they do not share the page's one).
 *
 * @param  array<string, mixed> $context Key creds.
 * @return mysqli|null
 */
function g2ml_oldStageOpenNew(array $context): ?mysqli
{
    return g2ml_wizardConnect($context['creds']); // UTF-8 and UTC.
}

/**
 * One typed password field's value. Never trimmed, shown or logged.
 *
 * @param  array<string, mixed> $post The form.
 * @return string
 */
function g2ml_oldStageTypedPassword(array $post): string
{
    return g2ml_installField($post, 'old_password'); // As typed.
}

/**
 * The seconds this request may spend starting new pieces of work.
 *
 * @return float
 */
function g2ml_oldStageBudget(): float
{
    $budget = (float) G2ML_SETUP_BUDGET_SECONDS; // The wizard's usual.
    $limit  = (int) ini_get('max_execution_time'); // The host's limit (0: none).

    if ($limit > 0 && $limit / 2 < $budget) // A short limit.
    {
        $budget = (float) max(1, intdiv($limit, 2)); // Half of it.
    }

    return $budget; // Seconds.
}

/**
 * Whether another piece of work may start in this request.
 *
 * @param  float $started When the work began (microtime).
 * @param  int   $done    Pieces done so far.
 * @return bool
 */
function g2ml_oldStageMore(float $started, int $done): bool
{
    if (G2ML_SETUP_MAX_STEPS > 0 && $done >= G2ML_SETUP_MAX_STEPS) // A test asked for few.
    {
        return false; // No more.
    }

    return ((microtime(true) - $started) < g2ml_oldStageBudget()); // Time left.
}

/**
 * An answer to a form.
 *
 * @param  int    $status The HTTP status.
 * @param  string $error  A sentence for the person ('' for none).
 * @param  string $done   A notice to show after a redirect ('' to show this answer).
 * @param  string $extra  Escaped HTML to show above the stage (results).
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageAnswer(int $status, string $error, string $done = '', string $extra = ''): array
{
    return array('status' => $status, 'error' => $error, 'done' => $done, 'extra' => $extra); // The answer.
}

/**
 * Check a password typed again for the stage (counted like a sign-in guess).
 *
 * @param  array<string, mixed> $context Keys db, lockFile, creds, https, testCopy, post, now, attemptsFile, address.
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageReauth(array $context): array
{
    $grant = null; // The sign-in, if any.

    if (isset($_SESSION[G2ML_WIZARD_SESSION_KEY]['mode']) && $_SESSION[G2ML_WIZARD_SESSION_KEY]['mode'] === 'signin') // Signed in.
    {
        $grant = $_SESSION[G2ML_WIZARD_SESSION_KEY]; // It.
    }

    if ($grant === null || $context['testCopy'] !== false || !($context['db'] instanceof mysqli)) // Nobody who could.
    {
        return g2ml_oldStageAnswer(403, G2ML_OLD_IMPORT_REFUSAL); // Refused.
    }

    $password = g2ml_installField($context['post'], 'admin_password'); // Never logged.

    if ($password === '' || strlen($password) > 4096) // Not filled in.
    {
        return g2ml_oldStageAnswer(400, 'Type your password.'); // Said.
    }

    $reserved = g2ml_wizardAttemptsReserve($context['attemptsFile'], $context['address'], 'password', $context['now']); // Counted before it is checked.

    if ($reserved !== 'ok') // Too many, locked, or the count cannot be kept.
    {
        $message = g2ml_setupLimited($reserved); // The page's words; it sets the status.

        return g2ml_oldStageAnswer((int) http_response_code(), $message); // Said.
    }

    $account = g2ml_wizardAccountFacts($context['db'], (string) $grant['username'], $password, (int) $grant['user_uid']); // Look up and check.

    if ($account['error'] !== false) // The database failed.
    {
        return g2ml_oldStageAnswer(503, 'The password could not be checked just now. Please try again in a few minutes.'); // Said.
    }

    $verdict = g2ml_wizardSignInDecide($account, true); // 2FA and a due change refuse.

    if ($verdict !== '') // No.
    {
        g2ml_wizardLog('old-data import: a password typed again was not accepted'); // Logged.

        return g2ml_oldStageAnswer(401, 'That password is not right, or this account may not run the import.'); // Said.
    }

    $proof = g2ml_oldImportReauthenticate($context['db'], $context['lockFile'], $context['creds']['name'], (int) $grant['user_uid'], $password); // The gate's own check.

    if ($proof['ok'] !== true) // Refused.
    {
        return g2ml_oldStageAnswer(403, $proof['message']); // The fixed sentence.
    }

    $address = $context['address']; // For the closure.

    g2ml_wizardAttemptsUpdate($context['attemptsFile'], function (array $record) use ($address): array // Under the file lock.
    {
        return g2ml_wizardAttemptsClear($record, $address, 'password'); // That was not a wrong guess.
    }, $context['now']);

    $_SESSION[G2ML_WIZARD_SESSION_KEY]['old_reauth_at'] = $proof['reauth_at']; // The new window.
    $_SESSION[G2ML_WIZARD_SESSION_KEY]['old_typed_at']  = $proof['typed_at']; // When typed.

    return g2ml_oldStageAnswer(200, '', 'Password accepted. You can carry on with the old data.'); // Said.
}

/**
 * Handle one of the stage's forms (actions starting "old_").
 *
 * @param  array<string, mixed> $context Keys copyRoot, lockFile, creds, db, https, testCopy, post, now, cookiePath, attemptsFile, address.
 * @param  string               $action  The action.
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStagePost(array $context, string $action): array
{
    if ($action === 'old_reauth') // The password typed again.
    {
        return g2ml_oldStageReauth($context); // Checked on its own.
    }

    $access = g2ml_oldStageAccess($context); // Before anything at all.

    if ($access['ok'] !== true) // Refused: nothing is written.
    {
        return g2ml_oldStageAnswer(403, $access['message']); // The fixed sentence.
    }

    if ($action === 'old_forget') // Forget the password and stop.
    {
        g2ml_oldStageWipePassword($context); // Gone.

        return g2ml_oldStageAnswer(200, '', 'The old database password has been forgotten.'); // Said.
    }

    $steps = array( // Action => the function that does it.
        'old_test'    => 'g2ml_oldStageDoTest',
        'old_accept'  => 'g2ml_oldStageDoAccept',
        'old_copy'    => 'g2ml_oldStageDoCopy',
        'old_check'   => 'g2ml_oldStageDoCheck',
        'old_move'    => 'g2ml_oldStageDoMove',
        'old_verify'  => 'g2ml_oldStageDoVerify',
        'old_accept_lists' => 'g2ml_oldStageDoAcceptLists',
        'old_newer'   => 'g2ml_oldStageDoNewer',
        'old_finish'  => 'g2ml_oldStageDoFinish',
        'old_discard' => 'g2ml_oldStageDoDiscard',
    );

    if (!isset($steps[$action])) // Not one of the stage's.
    {
        return g2ml_oldStageAnswer(400, 'That cannot be done now. Nothing was done.'); // Said.
    }

    if (function_exists('set_time_limit')) // The host allows it.
    {
        @set_time_limit(300); // A long check may finish.
    }

    ignore_user_abort(true); // Closing the page does not stop a step half way.

    $driver  = new mysqli_driver(); // The request-wide error setting.
    $oldMode = $driver->report_mode; // As it was.
    mysqli_report(MYSQLI_REPORT_OFF); // The libraries read answers, not exceptions.

    $lockName = 'g2ml_oi_' . substr(sha1((string) $context['creds']['name']), 0, 40); // One per site database.
    $new      = g2ml_oldStageOpenNew($context); // A connection of its own; it also holds the lock.
    $answer   = g2ml_oldStageAnswer(503, 'The database could not be reached. Nothing was done.'); // Until it is.

    try
    {
        if ($new instanceof mysqli) // Connected.
        {
            $lock = $new->query("SELECT GET_LOCK('" . $lockName . "', 0)"); // Taken at once or not at all (the name is made here from hex only).

            if ($lock instanceof mysqli_result && (string) $lock->fetch_row()[0] === '1') // Ours.
            {
                $answer = $steps[$action]($context, $new, g2ml_oldStageLoad($context)); // Do it.
            }
            else
            {
                $answer = g2ml_oldStageAnswer(409, 'Another step of the old-data import is still running. Wait a moment, then reload this page.'); // Said.
            }
        }
    }
    finally
    {
        if ($new instanceof mysqli) // Closing releases the lock.
        {
            $new->close(); // Closed.
        }

        mysqli_report($oldMode); // Put back.
    }

    return $answer; // What happened.
}

/**
 * The answer for a button pressed at the wrong point.
 *
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageNotNow(): array
{
    return g2ml_oldStageAnswer(409, 'That cannot be done at this point of the import. Nothing was done.'); // Said.
}

/**
 * O3: test the connection and check the old database. Writes nothing into any
 * database; only the private note of the run.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageDoTest(array $context, mysqli $new, array $state): array
{
    if (!in_array($state['phase'], array('none', 'tested', 'finished', 'unreadable'), true)) // A copy is under way.
    {
        return g2ml_oldStageNotNow(); // Throw the copy away first.
    }

    $post  = $context['post']; // The form.
    $saved = array( // The details, without the password.
        'host'            => trim(g2ml_installField($post, 'old_host')),
        'port'            => trim(g2ml_installField($post, 'old_port')),
        'database'        => trim(g2ml_installField($post, 'old_database')),
        'user'            => trim(g2ml_installField($post, 'old_user')),
        'encryption'      => g2ml_installField($post, 'old_encryption'),
        'private_network' => (g2ml_installField($post, 'old_private') === '1'),
    );
    $tempDb  = trim(g2ml_installField($post, 'temp_db')); // The temporary database.
    $checked = g2ml_oldSourceCheckSettings($saved); // The library's rules.

    if ($checked['ok'] !== true) // Something cannot be right.
    {
        $sentences = array(); // One per problem.

        foreach ($checked['errors'] as $code) // Each.
        {
            $sentences[] = g2ml_oldSourceRuleSentence($code); // In plain words.
        }

        return g2ml_oldStageAnswer(422, implode(' ', $sentences)); // Said.
    }

    if ($saved['encryption'] === G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY && g2ml_installField($post, 'old_ack_noverify') !== '1') // The risk was not accepted.
    {
        return g2ml_oldStageAnswer(422, 'Tick the box that says you understand what an unchecked certificate means, or choose the checked connection.'); // Said.
    }

    $nameProblem = g2ml_oldCopyCheckTargetName($tempDb, (string) $context['creds']['name'], $saved['database']); // Not the site's, not the old one.

    if ($nameProblem !== '') // Refused.
    {
        return g2ml_oldStageAnswer(422, $nameProblem); // Why.
    }

    $typed = g2ml_oldStageTypedPassword($post); // Never logged.

    if ($typed === '') // Missing.
    {
        return g2ml_oldStageAnswer(400, 'Type the old database password.'); // Said.
    }

    $old = g2ml_oldStageOpenOld($context, $saved, $typed); // Counted, then held encrypted.

    if ($old['ok'] !== true) // Not connected.
    {
        g2ml_oldStageWipePassword($context); // Nothing is kept.
        $message = $old['message']; // The library's plain sentence.

        if ($old['seen_address'] !== '') // The old server named this server.
        {
            $message .= ' The old server saw this server as ' . $old['seen_address'] . ': add that to the old user\'s allowed hosts.'; // What to do.
        }

        return g2ml_oldStageAnswer(422, $message); // Said.
    }

    // Only an installation may hold the site: a locked, working site is never closed from here.
    $installing = (g2ml_oldImportLockState($context['lockFile']) === 'absent'); // No lock file yet.
    $wantsHold  = (g2ml_installField($post, 'hold_site') === '1'); // The box.

    if ($installing === true && $wantsHold === false) // Unticked: not to be held, also if the build screen closed it.
    {
        $_SESSION[G2ML_MAINTENANCE_DECLINED_KEY] = true; // Remembered.
        g2ml_maintenanceEndImportHold($context['copyRoot'], $context['db']); // Opened.
    }

    // Asked for: close the site before any old record is brought across. The settings pause test copies too.
    if ($installing === true && $wantsHold === true && g2ml_maintenanceStart($context['copyRoot'], $context['db'], 'old-import', 0, $context['now']) !== true) // Not done.
    {
        $old['link']->close(); // Done with the old server.
        g2ml_oldStageWipePassword($context); // Nothing is kept.

        return g2ml_oldStageAnswer(503, 'The wizard could not close the site, so nothing was started. Check that PHP may write in web/_auth_keys and that the database can be reached, then try again, or untick the box.'); // Said.
    }

    $state = array( // A new note.
        'phase'          => 'tested',
        'settings'       => $saved,
        'temp_db'        => $tempDb,
        'accept_columns' => array(),
        'started_by'     => (int) $_SESSION[G2ML_WIZARD_SESSION_KEY]['user_uid'],
        'started_at'     => $context['now'],
    );

    return g2ml_oldStageRunTest($context, $new, $old, $state); // The report.
}

/**
 * The checks of O3 on an open old connection, saved as the report.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $old    The library's answer.
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageRunTest(array $context, mysqli $new, array $old, array $state): array
{
    $link     = $old['link']; // The old connection.
    $database = $state['settings']['database']; // The old database's name.
    $tempDb   = $state['temp_db']; // The temporary one.
    $fit      = g2ml_oldSourceFitRun($link, $database, $state['accept_columns']); // Tables and columns.

    if ($fit['ok'] !== true) // Could not be checked.
    {
        return g2ml_oldStageAnswer(422, $fit['message']); // Why.
    }

    $check  = $fit['check']; // The result.
    $report = array( // What the screen shows: names and numbers only.
        'server_version' => preg_replace('/[^A-Za-z0-9._ +-]/', '', (string) $old['server_version']),
        'encrypted'      => ($old['encrypted'] === true),
        'fit'            => $check['sentences'],
        'fit_ok'         => ($check['ok'] === true),
        'switch'         => array(),
        'lengths'        => array(),
        'lengths_ok'     => false,
        'tables'         => array(),
        'problems'       => array(),
        'can_write'      => g2ml_oldStageCanWrite($link),
    );

    foreach ($check['switch_columns'] as $switch) // Columns a person must look at.
    {
        if ($switch['status'] !== 'accepted') // Not accepted yet.
        {
            $report['switch'][] = $switch['table'] . '.' . $switch['column']; // Offered as a tick.
        }
    }

    if ($check['ok'] === true) // Worth measuring.
    {
        $lengths = g2ml_oldSourceFitLengthsRun($link, $database, $new); // Does every value fit? Reads only.

        if ($lengths['ok'] !== true) // Could not be measured.
        {
            $report['problems'][] = $lengths['message']; // Said.
        }
        else
        {
            $report['lengths']    = $lengths['check']['sentences']; // Names and numbers only.
            $report['lengths_ok'] = ($lengths['check']['ok'] === true);
        }

        foreach (array_keys($check['allow_list']) as $table) // Exact row counts.
        {
            $count = g2ml_oldCopyOldCount($link, $database, (string) $table, null, null); // Reads only.

            if ($count['ok'] !== true) // Not counted.
            {
                $report['problems'][] = $count['message']; // Said.
            }
            else
            {
                $report['tables'][(string) $table] = $count['count']; // The number.
            }
        }
    }

    $exists = g2ml_oldCopyNewQuery($new, 'SELECT `SCHEMA_NAME` FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = ?', array($tempDb)); // Is the temporary database there?

    if ($exists['ok'] !== true || count($exists['rows']) === 0) // No.
    {
        $report['problems'][] = 'The temporary database ' . $tempDb . ' does not exist, or the new database user cannot see it. Make it in your hosting panel and add the new database user to it.'; // What to do.
    }
    elseif ($check['ok'] === true) // Is it safe to use?
    {
        $earlier = g2ml_oldStageEarlierCopy($new, $tempDb, $check['allow_list']); // Empty, or an earlier copy, or something else.

        if ($earlier['ok'] !== true) // Holds something else.
        {
            $report['problems'][] = $earlier['message']; // Said.
        }

        $report['earlier_copy'] = $earlier['found']; // Offered to be thrown away before copying.
    }

    $link->close(); // Done with the old server for now.

    $state['report']     = $report; // Kept for the screen.
    $state['allow_list'] = $check['allow_list']; // Names and types; the copier checks it again.

    if (g2ml_oldStageSave($context, $state) !== true) // Could not be kept.
    {
        return g2ml_oldStageAnswer(503, 'The wizard could not write its note in web/_auth_keys, so the import cannot go on. Check that PHP may write there.'); // Said.
    }

    return g2ml_oldStageAnswer(200, '', 'The old database was read. Nothing has been changed yet: look at the results below.'); // Said.
}

/**
 * Whether the old user may do more than read. Unknown counts as yes.
 *
 * @param  mysqli $link The old connection.
 * @return bool
 */
function g2ml_oldStageCanWrite(mysqli $link): bool
{
    $read = g2ml_oldCopyOldSelect($link, 'SHOW GRANTS'); // Its rights.

    if ($read['ok'] !== true || count($read['rows']) === 0) // Not known.
    {
        return true; // Warned.
    }

    foreach ($read['rows'] as $row) // Each line.
    {
        $line = strtoupper((string) reset($row)); // The text (never shown).

        // Anything but USAGE, SELECT and SHOW VIEW before " ON " counts as more than reading.
        if (preg_match('/^GRANT (?:USAGE|SELECT|SHOW VIEW)(?:, (?:SELECT|SHOW VIEW))* ON /', $line) !== 1 || str_contains($line, 'WITH GRANT OPTION'))
        {
            return true; // More.
        }
    }

    return false; // Reading only.
}

/**
 * O3 again, after the person ticked old columns they have looked at.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageDoAccept(array $context, mysqli $new, array $state): array
{
    if ($state['phase'] !== 'tested' || !isset($state['report']['switch'])) // No report.
    {
        return g2ml_oldStageNotNow(); // Refused.
    }

    foreach (array_values($state['report']['switch']) as $number => $name) // Each column offered.
    {
        if (g2ml_installField($context['post'], 'accept_' . $number) === $name) // Ticked (only names the report offered count).
        {
            $state['accept_columns'][] = $name; // Accepted.
        }
    }

    $old = g2ml_oldStageOpenOld($context, g2ml_oldStageSettings($state['settings']), g2ml_oldStageTypedPassword($context['post'])); // Connect again.

    if ($old['ok'] !== true) // Not connected.
    {
        return g2ml_oldStageAnswer(422, $old['message']); // Why.
    }

    return g2ml_oldStageRunTest($context, $new, $old, $state); // The report again.
}

/**
 * Whether the temporary database holds an earlier copy (any copied row, any
 * saved progress, or answers of a check). An empty database, or tables made by
 * a first press that copied nothing, is not one.
 *
 * @param  mysqli               $new
 * @param  string               $tempDb
 * @param  array<string, mixed> $allow
 * @return array{ok: bool, message: string, found: bool}
 */
function g2ml_oldStageEarlierCopy(mysqli $new, string $tempDb, array $allow): array
{
    $owned = g2ml_oldCopyCheckOwned($new, $tempDb, $allow, true); // Only the copier's own tables, or nothing.

    if ($owned['ok'] !== true) // Something else is there, or it could not be read.
    {
        return array('ok' => false, 'message' => $owned['message'], 'found' => false); // Why.
    }

    if ($owned['empty'] === true) // Nothing at all.
    {
        return array('ok' => true, 'message' => '', 'found' => false); // No copy.
    }

    if (in_array(G2ML_OLD_COPY_RESULTS_TABLE, $owned['tables'], true)) // A check ran on a copy here.
    {
        return array('ok' => true, 'message' => '', 'found' => true); // A copy.
    }

    $load = g2ml_oldCopyLoadStates($new, $tempDb); // The saved progress.

    if ($load['ok'] !== true) // Not read.
    {
        return array('ok' => false, 'message' => $load['message'], 'found' => false); // Why.
    }

    foreach ($load['states'] as $row) // Each table's progress.
    {
        if ($row['rowsCopied'] > 0 || $row['phase'] !== 'pending' || $row['takenAt'] !== null) // Something was copied.
        {
            return array('ok' => true, 'message' => '', 'found' => true); // A copy.
        }
    }

    return array('ok' => true, 'message' => '', 'found' => false); // Tables only, nothing in them.
}

/**
 * O4: copy the old tables into the temporary database, a few batches a request.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageDoCopy(array $context, mysqli $new, array $state): array
{
    if ($state['phase'] === 'tested') // The first press.
    {
        $report = $state['report']; // What was found.

        if ($report['fit_ok'] !== true || $report['lengths_ok'] !== true || count($report['problems']) > 0) // Not ready.
        {
            return g2ml_oldStageAnswer(409, 'The old data cannot be copied until the problems shown are dealt with.'); // Said.
        }

        if ($report['can_write'] === true && g2ml_installField($context['post'], 'ack_write') !== '1') // The warning was not accepted.
        {
            return g2ml_oldStageAnswer(422, 'Tick the box that says you know the old database user may do more than read.'); // Said.
        }

        // An earlier copy is never used again without being asked: it may be old, and a check run on it would describe old data.
        $earlier = g2ml_oldStageEarlierCopy($new, $state['temp_db'], $state['allow_list']); // Looked at again now.

        if ($earlier['ok'] !== true) // Holds something else, or could not be read.
        {
            return g2ml_oldStageAnswer(422, $earlier['message']); // Why; nothing was touched.
        }

        if ($earlier['found'] === true && g2ml_installField($context['post'], 'fresh_copy') !== '1') // Not agreed.
        {
            return g2ml_oldStageAnswer(409, 'The temporary database still holds an earlier copy of the old data. Tick the box to throw it away and copy again. Nothing was changed.'); // Said.
        }

        if ($earlier['found'] === true) // Agreed: emptied first, so the new copy starts from nothing.
        {
            $emptied = g2ml_oldCopyEmpty($new, $state['temp_db'], (string) $context['creds']['name'], $state['settings']['database'], $state['allow_list']); // Only this copier's tables.

            if ($emptied['ok'] !== true) // Not emptied.
            {
                return g2ml_oldStageAnswer(503, $emptied['message']); // Why.
            }

            g2ml_wizardLog('old-data import: an earlier copy was thrown away before copying again'); // Logged.
        }
    }
    elseif ($state['phase'] !== 'copy') // Not copying.
    {
        return g2ml_oldStageNotNow(); // Refused.
    }

    $old = g2ml_oldStageOpenOld($context, g2ml_oldStageSettings($state['settings']), g2ml_oldStageTypedPassword($context['post'])); // Connect.

    if ($old['ok'] !== true) // Not connected.
    {
        return g2ml_oldStageAnswer(422, $old['message']); // Why; the copy stays where it stopped.
    }

    $siteDb   = (string) $context['creds']['name']; // The site's database.
    $database = $state['settings']['database']; // The old one.
    $prepared = g2ml_oldCopyPrepareTarget($new, $state['temp_db'], $siteDb, $database, $state['allow_list']); // Tables, safely.

    if ($prepared['ok'] !== true) // Refused.
    {
        g2ml_oldStageWipePassword($context); // A person must act, so the password goes.

        return g2ml_oldStageAnswer(422, $prepared['message']); // Why.
    }

    $state['phase'] = 'copy'; // Under way.

    if (g2ml_oldStageSave($context, $state) !== true) // Kept before any row moves.
    {
        return g2ml_oldStageAnswer(503, 'The wizard could not write its note in web/_auth_keys, so nothing was copied.'); // Said.
    }

    $started = microtime(true); // The request's clock.
    $done    = 0; // Pieces done.

    while (true)
    {
        if ($done > 0 && g2ml_oldStageAccess($context)['ok'] !== true) // Asked before every step.
        {
            return g2ml_oldStageAnswer(403, G2ML_OLD_IMPORT_REFUSAL); // Stopped here.
        }

        $step = g2ml_oldCopyStep($old['link'], $new, $database, $state['temp_db'], $state['allow_list']); // One batch.
        $done = $done + 1; // Counted.

        if ($step['ok'] !== true) // Stopped.
        {
            g2ml_oldStageWipePassword($context); // A person must act.
            g2ml_wizardLog('old-data import: the copy stopped'); // Logged.

            return g2ml_oldStageAnswer(503, $step['message'] . ' What was copied before is kept; type the password again to carry on.'); // Said.
        }

        if ($step['done'] === true) // All copied.
        {
            $progress             = g2ml_oldCopyProgress($new, $state['temp_db']); // When it was taken.
            $state['phase']       = 'copied';
            $state['copy_taken']  = $progress['taken_at'];
            $old['link']->close(); // Done with the old server.

            if (g2ml_oldStageSave($context, $state) !== true) // Not kept: the next press finds the copy complete and tries again.
            {
                return g2ml_oldStageAnswer(503, 'The copy is complete, but the wizard could not write its note in web/_auth_keys. Check that PHP may write there, then press "Continue".'); // Said.
            }

            g2ml_wizardLog('old-data import: the copy is complete'); // Logged.

            return g2ml_oldStageAnswer(200, '', 'The copy is complete.'); // Said.
        }

        if (!g2ml_oldStageMore($started, $done)) // Enough for one request.
        {
            break; // The next press carries on.
        }
    }

    $old['link']->close(); // Closed.

    return g2ml_oldStageAnswer(200, '', 'Part of the old data is copied. Press "Continue" to carry on.'); // Said.
}

/**
 * O5: the check before moving, on the copy. Changes nothing.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageDoCheck(array $context, mysqli $new, array $state): array
{
    if (!in_array($state['phase'], array('copied', 'checked'), true)) // No finished copy.
    {
        return g2ml_oldStageNotNow(); // Refused.
    }

    $accept = (g2ml_installField($context['post'], 'accept_request_data') === '1'); // The history count accepted.

    if (isset($state['accept_request_data']) && $state['accept_request_data'] === true) // Accepted before.
    {
        $accept = true; // Still.
    }

    $result = g2ml_move_check($new, $context['copyRoot'] . DIRECTORY_SEPARATOR . '_sql', $state['temp_db'], implode(',', $state['accept_columns']), $accept); // dry_run.sql.
    $lists  = g2ml_oldStageResultTables($result['resultSets']); // Every list, in full.

    $state['accept_request_data'] = $accept; // Kept.
    $state['phase']               = 'copied'; // Until it passes.

    if ($result['ok'] === true) // Passed.
    {
        $state['phase'] = 'checked';
    }

    if (g2ml_oldStageSave($context, $state) !== true) // Not kept.
    {
        return g2ml_oldStageAnswer(503, 'The wizard could not write its note in web/_auth_keys, so the result of the check was not kept. Check that PHP may write there, then run the check again.', '', $lists); // Said, with the lists.
    }

    $outcome = 'stopped'; // Unless it passed.

    if ($result['ok'] === true) // It did.
    {
        $outcome = 'passed'; // Said.
    }

    g2ml_wizardLog('old-data import: the check before moving ' . $outcome); // Logged.

    if ($result['ok'] !== true) // Stopped.
    {
        return g2ml_oldStageAnswer(200, g2ml_oldStageStopSentence($result['error']), '', $lists); // Why, and the lists.
    }

    return g2ml_oldStageAnswer(200, '', '', '<div class="notice" role="status"><p>The check before moving passed. Read the lists, then move the records.</p></div>' . $lists); // Shown.
}

/**
 * The sentence for a stopped SQL file. Only the file's own "STOP:" words are
 * shown; other database messages can quote a stored value, so they are not.
 *
 * @param  string $error The database's message.
 * @return string
 */
function g2ml_oldStageStopSentence(string $error): string
{
    $found = array(); // The match.

    if (preg_match('/STOP: [A-Za-z0-9 ,.()_-]{1,160}/', $error, $found) === 1) // One of the files' own stops.
    {
        return 'The step stopped. ' . $found[0] . '. Nothing from the stopped file was changed.'; // Said.
    }

    return 'The database refused a statement, so the step stopped. Nothing from the stopped file was changed. The server\'s error log and docs/INSTALL.md say what to check.'; // Said.
}

/**
 * O6: move the copied records into the site, a few files or batches a request.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageDoMove(array $context, mysqli $new, array $state): array
{
    if ($state['phase'] === 'checked') // The first press.
    {
        $owner = g2ml_installField($context['post'], 'links_owner'); // Chosen on the screen (D-028, D-140).

        if ($owner === '' || !in_array($owner, g2ml_oldStageOwners($context['db']), true)) // Not one offered.
        {
            return g2ml_oldStageAnswer(422, 'Choose the account that will own the old links that belong to no organisation, or to an organisation with no administrator.'); // Said.
        }

        // Remember the chosen owner, start at the first file, clear the count of history rows still to move, and set the phase to "move".
        $state['links_owner'] = $owner;
        $state['move_index']  = 0;
        $state['history_left'] = null;
        $state['phase']       = 'move';

        if (g2ml_oldStageSave($context, $state) !== true) // Not kept.
        {
            return g2ml_oldStageAnswer(503, 'The wizard could not write its note in web/_auth_keys, so nothing was moved.'); // Said.
        }
    }
    elseif ($state['phase'] !== 'move') // Not moving.
    {
        return g2ml_oldStageNotNow(); // Refused.
    }

    $sqlDir  = $context['copyRoot'] . DIRECTORY_SEPARATOR . '_sql'; // The files.
    $files   = g2ml_move_files(); // In order.
    $started = microtime(true); // The request's clock.
    $done    = 0; // Files or batches run.

    if ($state['move_index'] === 0) // The check is run again just before the first change.
    {
        $check = g2ml_move_check($new, $sqlDir, $state['temp_db'], implode(',', $state['accept_columns']), ($state['accept_request_data'] === true));

        if ($check['ok'] !== true) // Something changed.
        {
            $state['phase'] = 'copied';

            if (g2ml_oldStageSave($context, $state) !== true) // Not kept: nothing was moved, and the next press runs the check again anyway.
            {
                return g2ml_oldStageAnswer(503, g2ml_oldStageStopSentence($check['error']) . ' The wizard could not write its note in web/_auth_keys either.'); // Said.
            }

            return g2ml_oldStageAnswer(409, g2ml_oldStageStopSentence($check['error'])); // Why.
        }
    }

    while ($state['move_index'] < count($files))
    {
        if ($done > 0 && g2ml_oldStageAccess($context)['ok'] !== true) // Asked before every step.
        {
            return g2ml_oldStageAnswer(403, G2ML_OLD_IMPORT_REFUSAL); // Stopped here.
        }

        // For migration 004; never part of the SQL text.
        $owner = g2ml_oldCopyNewQuery($new, 'SET @g2ml_move_links_owner = ?', array((string) $state['links_owner']));

        if ($owner['ok'] !== true) // Not set: migration 004 would stop on it, so nothing is run.
        {
            return g2ml_oldStageAnswer(503, 'The database could not be told who owns the old links, so nothing more was moved. Press "Continue" to try again.'); // Said.
        }

        $file   = $files[$state['move_index']]; // The next.
        $result = g2ml_move_run_file($new, $sqlDir, $file, $state['temp_db']); // One transaction.
        $done   = $done + 1; // Counted.

        if ($result['ok'] !== true) // Stopped; every file is safe to run again.
        {
            g2ml_wizardLog('old-data import: ' . basename($file) . ' stopped'); // Logged.

            return g2ml_oldStageAnswer(500, basename($file) . ': ' . g2ml_oldStageStopSentence($result['error'])); // Said.
        }

        if ($file === 'migrations/007_migrate_activity_log.sql') // The history, one batch at a time.
        {
            $report = g2ml_move_find($result['resultSets'], 'Old data move 007'); // Its count.

            if ($report === null || ((int) $report[0]['rowsLeft'] > 0 && (int) $report[0]['rowsCopied'] === 0)) // No progress.
            {
                return g2ml_oldStageAnswer(500, 'The history could not be moved any further. docs/INSTALL.md says what to check.'); // Said.
            }

            $state['history_left'] = (int) $report[0]['rowsLeft']; // Still to move.

            if ($state['history_left'] === 0) // All moved.
            {
                $state['move_index'] = $state['move_index'] + 1;
            }
        }
        else
        {
            $state['move_index'] = $state['move_index'] + 1; // The next file.
        }

        if (g2ml_oldStageSave($context, $state) !== true) // Not kept: the file ran, and running it again is safe.
        {
            return g2ml_oldStageAnswer(503, 'The wizard could not write its note in web/_auth_keys after ' . basename($file) . '. That step is safe to run again: check that PHP may write there, then press "Continue".'); // Said.
        }

        if ($state['move_index'] < count($files) && !g2ml_oldStageMore($started, $done)) // Enough for one request.
        {
            return g2ml_oldStageAnswer(200, '', 'Part of the records are moved. Press "Continue" to carry on.'); // Said.
        }
    }

    // All files are done, so record that the move has finished.
    $state['phase'] = 'moved';

    if (g2ml_oldStageSave($context, $state) !== true) // Not kept: the next press finds every file done and tries again.
    {
        return g2ml_oldStageAnswer(503, 'The records are moved, but the wizard could not write its note in web/_auth_keys. Check that PHP may write there, then press "Continue".'); // Said.
    }

    g2ml_wizardLog('old-data import: the move finished'); // Logged.

    return g2ml_oldStageAnswer(200, '', 'The records are moved. Now check the result.'); // Said.
}

/**
 * The sentence for a stopped piece of the check: the library's own sentences
 * as they are, a database's words only through g2ml_oldStageStopSentence().
 *
 * @param  array<string, mixed> $step The library's answer.
 * @return string
 */
function g2ml_oldStageVerifySentence(array $step): string
{
    if (isset($step['databaseError']) && $step['databaseError'] === true) // The database's own words, which may quote a stored value.
    {
        return g2ml_oldStageStopSentence((string) $step['message']); // Only a "STOP:" line is shown.
    }

    return (string) $step['message']; // A sentence written by the library.
}

/**
 * Start a new run of the check after moving, and keep its number in the note.
 * A new run is never accepted: the lists must be read again first.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{ok: bool, message: string, state: array<string, mixed>}
 */
function g2ml_oldStageVerifyStart(array $context, mysqli $new, array $state): array
{
    $sqlDir = $context['copyRoot'] . DIRECTORY_SEPARATOR . '_sql'; // The files.
    $start  = g2ml_oldVerifyStart($new, $sqlDir, $state['temp_db']); // A new run, with an empty results table.

    if ($start['ok'] !== true) // Not started.
    {
        return array('ok' => false, 'message' => $start['message'], 'state' => $state); // Why.
    }

    $state['phase']        = 'verifying'; // Under way.
    $state['verify_run']   = $start['runID']; // Its number.
    $state['verdict']      = ''; // No result yet.
    $state['verify_newer'] = ''; // Worked out at the end.

    if (g2ml_oldStageSave($context, $state) !== true) // Not kept.
    {
        return array('ok' => false, 'message' => 'The wizard could not write its note in web/_auth_keys, so the check did not start. Check that PHP may write there.', 'state' => $state); // Said.
    }

    unset($_SESSION[G2ML_WIZARD_SESSION_KEY]['old_lists_shown']); // No list of the new run has been shown yet.

    return array('ok' => true, 'message' => '', 'state' => $state); // Started.
}

/**
 * O7: the check after moving (web/_sql/verify_old_data_move.sql), run in short
 * pieces. Each press runs as many pieces as fit one request and saves their
 * answers in the temporary database, so a stopped request loses at most one
 * piece. When every piece is in, the result and the lists are shown on the
 * page, from the saved answers, every time it is opened. Changes nothing in
 * the site.
 *
 * On a finished check this starts a new run ("Check the result again").
 * Accepting the lists is a separate button (g2ml_oldStageDoAcceptLists()).
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageDoVerify(array $context, mysqli $new, array $state): array
{
    if (!in_array($state['phase'], array('moved', 'verifying', 'verified'), true)) // Nothing moved.
    {
        return g2ml_oldStageNotNow(); // Refused.
    }

    $restarted = ''; // Said when a run had to start again.

    if ($state['phase'] === 'verifying' && (!isset($state['verify_run']) || !is_string($state['verify_run']))) // A damaged note.
    {
        $state['phase'] = 'moved'; // Start again below.
    }

    if ($state['phase'] === 'verifying') // A run is under way: is it still about the same data?
    {
        $run = g2ml_oldVerifyLoad($new, $state['temp_db'], $state['verify_run']); // Its saved answers.

        if ($run['ok'] !== true) // Gone or damaged.
        {
            $restarted = 'The saved part of the check could not be used, so the check started again. '; // Said.
            $state['phase'] = 'moved'; // Start again below.
        }
        else
        {
            $same = g2ml_oldVerifySame($new, $state['temp_db'], $run['plan']); // The fingerprint.

            if ($same['ok'] !== true && $same['changed'] === true) // The copy or the moved records changed.
            {
                $restarted = 'The copy or the moved records changed since the check started, so it started again from the beginning. '; // Said.
                $state['phase'] = 'moved'; // Start again below.
            }
            elseif ($same['ok'] !== true) // Could not be read.
            {
                return g2ml_oldStageAnswer(503, $same['message']); // Why; nothing changed.
            }
        }
    }

    if ($state['phase'] !== 'verifying') // "Check the result", or "Check the result again".
    {
        $started = g2ml_oldStageVerifyStart($context, $new, $state); // A new run.

        if ($started['ok'] !== true) // Not started.
        {
            return g2ml_oldStageAnswer(503, $started['message']); // Why.
        }

        $state = $started['state']; // With its number.
        g2ml_wizardLog('old-data import: the check after moving started'); // Logged.
    }

    return g2ml_oldStageVerifyRun($context, $new, $state, $restarted); // As many pieces as fit.
}

/**
 * Run pieces of the check until the request's time is used, then save the
 * result when the last piece is in.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state     Phase 'verifying'.
 * @param  string               $restarted A sentence to put first ('' for none).
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageVerifyRun(array $context, mysqli $new, array $state, string $restarted): array
{
    $sqlDir  = $context['copyRoot'] . DIRECTORY_SEPARATOR . '_sql'; // The files.
    $started = microtime(true); // The request's clock.
    $done    = 0; // Pieces run.

    while (true)
    {
        if ($done > 0 && g2ml_oldStageAccess($context)['ok'] !== true) // Asked before every piece.
        {
            return g2ml_oldStageAnswer(403, G2ML_OLD_IMPORT_REFUSAL); // Stopped here; what was saved stays.
        }

        $step = g2ml_oldVerifyStep($new, $sqlDir, $state['temp_db'], $state['verify_run']); // One piece, saved at once.

        if ($step['ok'] !== true && $step['changed'] === true) // The data changed under the run.
        {
            $again = g2ml_oldStageVerifyStart($context, $new, $state); // From the beginning.

            if ($again['ok'] !== true) // Not started.
            {
                return g2ml_oldStageAnswer(503, $again['message']); // Why.
            }

            return g2ml_oldStageAnswer(200, '', 'The copy or the moved records changed while the check was running, so it started again from the beginning. Press "Continue checking" to carry on.'); // Said.
        }

        if ($step['ok'] !== true) // Stopped.
        {
            g2ml_wizardLog('old-data import: a piece of the check after moving stopped'); // Logged.

            return g2ml_oldStageAnswer(500, $restarted . g2ml_oldStageVerifySentence($step) . ' The parts already checked are kept; press "Continue checking" to try again.'); // Said.
        }

        if ($step['done'] === true) // Every piece is in.
        {
            return g2ml_oldStageVerifyEnd($context, $new, $state); // The result.
        }

        $done = $done + 1; // Counted.

        if (!g2ml_oldStageMore($started, $done)) // Enough for one request.
        {
            return g2ml_oldStageAnswer(200, '', $restarted . 'Part of the check is done. Press "Continue checking" to carry on.'); // Said.
        }
    }
}

/**
 * The end of a run: keep the verdict and the "newer rows" sentence in the note.
 * The lists stay in the temporary database and are shown from there.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageVerifyEnd(array $context, mysqli $new, array $state): array
{
    $report = g2ml_oldVerifyReport($new, $state['temp_db'], $state['verify_run']); // Put together from the saved answers.

    if ($report['ok'] !== true || $report['complete'] !== true) // Not whole.
    {
        return g2ml_oldStageAnswer(500, 'The answers of the check could not be put together. Press "Continue checking" to try again.'); // Said.
    }

    $state['phase']        = 'verified'; // Finished.
    $state['verdict']      = $report['verdict']; // Only the word is kept in the note, never a row.
    $state['verify_newer'] = g2ml_oldStageNewerSentence($context, $new, $state); // How far behind the copy is.

    if (g2ml_oldStageSave($context, $state) !== true) // Not kept.
    {
        return g2ml_oldStageAnswer(503, 'The check finished, but the wizard could not write its note in web/_auth_keys. Press "Continue checking" to try again.'); // Said; the next press saves it again.
    }

    g2ml_wizardLog('old-data import: verification result ' . preg_replace('/[^A-Za-z ()]/', '', $report['verdict'])); // Logged.
    g2ml_oldStageReleaseHold($context, $report['verdict']); // A passing check, or an acceptance that makes it pass, reopens the site (W5).

    return g2ml_oldStageAnswer(200, '', 'The check is finished. Result: ' . $report['verdict'] . '. Read the lists below.'); // Said.
}

/**
 * Reopen the site, if it was held for this import, once a check has passed.
 *
 * @param  array<string, mixed> $context Keys copyRoot, db.
 * @param  string               $verdict The check's overall word.
 * @return void
 */
function g2ml_oldStageReleaseHold(array $context, string $verdict): void
{
    if ($verdict === 'PASS' || $verdict === 'PASS (accepted)') // Passed.
    {
        g2ml_maintenanceEndImportHold($context['copyRoot'], $context['db']); // Open again.
    }
}

/**
 * The "Accept what is ticked" button of a finished check.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageDoAcceptLists(array $context, mysqli $new, array $state): array
{
    if ($state['phase'] !== 'verified') // No finished check.
    {
        return g2ml_oldStageNotNow(); // Refused.
    }

    $acceptLinks   = (g2ml_installField($context['post'], 'accept_links') === '1'); // Read and accepted.
    $acceptHistory = (g2ml_installField($context['post'], 'accept_history') === '1'); // Read and accepted.

    if ($acceptLinks !== true && $acceptHistory !== true) // Nothing ticked.
    {
        return g2ml_oldStageAnswer(422, 'Tick what you have read and accept, then press the button. Nothing was changed.'); // Said.
    }

    return g2ml_oldStageVerifyAccept($context, $new, $state, $acceptLinks, $acceptHistory); // Checked and worked out.
}

/**
 * Accept the link lists or the history questions of a finished check, and
 * work the overall line out again from the saved answers. Refused unless this
 * person's page has shown the lists of that very run.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state         Phase 'verified'.
 * @param  bool                 $acceptLinks
 * @param  bool                 $acceptHistory
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageVerifyAccept(array $context, mysqli $new, array $state, bool $acceptLinks, bool $acceptHistory): array
{
    $runID = ''; // The run of the page that was read.

    if (isset($state['verify_run']) && is_string($state['verify_run'])) // There is one.
    {
        $runID = $state['verify_run']; // Its number.
    }

    $shown = ''; // The run whose lists this person's page showed.

    if (isset($_SESSION[G2ML_WIZARD_SESSION_KEY]['old_lists_shown']) && is_string($_SESSION[G2ML_WIZARD_SESSION_KEY]['old_lists_shown'])) // Noted when the page showed them.
    {
        $shown = $_SESSION[G2ML_WIZARD_SESSION_KEY]['old_lists_shown']; // Its number.
    }

    // The form names the run its page showed; both must be this run.
    if ($runID === '' || g2ml_installField($context['post'], 'verify_run') !== $runID || $shown !== $runID)
    {
        return g2ml_oldStageAnswer(409, 'The lists can be accepted only from the page that shows them. Reload this page, read the lists, then tick the boxes again. Nothing was changed.'); // Said.
    }

    $sqlDir = $context['copyRoot'] . DIRECTORY_SEPARATOR . '_sql'; // The files.
    $accept = g2ml_oldVerifyAccept($new, $sqlDir, $state['temp_db'], $runID, $acceptLinks, $acceptHistory); // The overall line again.

    if ($accept['ok'] !== true && $accept['changed'] === true) // The data changed since the lists were made.
    {
        $state['phase'] = 'moved'; // The lists no longer describe the data.
        $again = g2ml_oldStageVerifyStart($context, $new, $state); // A new run.

        if ($again['ok'] !== true) // Not started.
        {
            return g2ml_oldStageAnswer(503, $again['message']); // Why.
        }

        return g2ml_oldStageAnswer(409, 'The copy or the moved records changed after the lists were made, so nothing was accepted and the check started again. Press "Continue checking", then read the new lists.'); // Said.
    }

    if ($accept['ok'] !== true) // Not worked out.
    {
        return g2ml_oldStageAnswer(500, $accept['message'] . ' Nothing was accepted.'); // Said.
    }

    $report = g2ml_oldVerifyReport($new, $state['temp_db'], $runID); // The new overall line.

    if ($report['ok'] !== true || $report['complete'] !== true) // Not whole.
    {
        return g2ml_oldStageAnswer(500, 'The answers of the check could not be put together. Nothing was accepted.'); // Said.
    }

    $state['verdict']        = $report['verdict']; // The new word.
    $state['accept_links']   = $acceptLinks; // What was accepted.
    $state['accept_history'] = $acceptHistory; // What was accepted.

    if (g2ml_oldStageSave($context, $state) !== true) // Not kept.
    {
        return g2ml_oldStageAnswer(503, 'The wizard could not write its note in web/_auth_keys, so the acceptance was not kept. Try again.'); // Said.
    }

    g2ml_wizardLog('old-data import: verification result ' . preg_replace('/[^A-Za-z ()]/', '', $report['verdict'])); // Logged.
    g2ml_oldStageReleaseHold($context, $report['verdict']); // A passing check, or an acceptance that makes it pass, reopens the site (W5).

    return g2ml_oldStageAnswer(200, '', 'Result of the check: ' . $report['verdict'] . '.'); // Said.
}

/**
 * "Copy taken at ... the old database had N rows newer than the copy."
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return string
 */
function g2ml_oldStageNewerSentence(array $context, mysqli $new, array $state): string
{
    $taken = 'Copy taken at ' . (string) $state['copy_taken'] . ' (UTC). '; // By the old server's clock.

    if (!g2ml_oldStagePasswordHeld($context)) // Cannot ask the old server.
    {
        return $taken . 'The old database password is no longer held, so how many newer rows the old database has was not checked. "Bring newer records" will ask for it.';
    }

    $old = g2ml_oldStageOpenOld($context, g2ml_oldStageSettings($state['settings']), ''); // The held password.

    if ($old['ok'] !== true) // Not connected.
    {
        return $taken . 'The old server could not be asked how many newer rows it has.';
    }

    $compare = g2ml_oldCopyCompare($old['link'], $new, $state['settings']['database'], $state['temp_db'], $state['allow_list']); // Reads only.
    $old['link']->close(); // Closed.

    if ($compare['ok'] !== true) // Not compared.
    {
        return $taken . 'The old server could not be asked how many newer rows it has.';
    }

    return $taken . 'At ' . $compare['old_time'] . ' (UTC) the old database had ' . $compare['newer_than_copy'] . ' history rows newer than the copy.';
}

/**
 * O8: bring newer records, then the check, move and verification run again.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageDoNewer(array $context, mysqli $new, array $state): array
{
    if (!in_array($state['phase'], array('copied', 'checked', 'move', 'moved', 'verifying', 'verified'), true)) // No finished copy.
    {
        return g2ml_oldStageNotNow(); // Refused.
    }

    if (!g2ml_oldStagePasswordHeld($context) && g2ml_oldStageTypedPassword($context['post']) === '') // Needed for the copy.
    {
        return g2ml_oldStageAnswer(400, 'Type the old database password.'); // Said.
    }

    $ready = g2ml_oldCopyBringNewer($new, $state['temp_db'], $state['allow_list']); // A new pass.

    if ($ready['ok'] !== true) // Refused.
    {
        return g2ml_oldStageAnswer(409, $ready['message']); // Why.
    }

    $state['phase']   = 'copy';
    $state['verdict'] = ''; // The old result no longer counts.

    if (g2ml_oldStageSave($context, $state) !== true) // Not kept.
    {
        return g2ml_oldStageAnswer(503, 'The wizard could not write its note in web/_auth_keys.'); // Said.
    }

    return g2ml_oldStageDoCopy($context, $new, $state); // The first batches now.
}

/**
 * O9: empty the temporary database and forget the connection details.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageDoFinish(array $context, mysqli $new, array $state): array
{
    if ($state['phase'] !== 'verified' || ($state['verdict'] !== 'PASS' && $state['verdict'] !== 'PASS (accepted)')) // Not passed.
    {
        return g2ml_oldStageAnswer(409, 'The import can be finished only after the check says PASS or PASS (accepted). Nothing was done.'); // Said.
    }

    $emptied = g2ml_oldCopyEmpty($new, $state['temp_db'], (string) $context['creds']['name'], $state['settings']['database'], $state['allow_list']); // Only this copier's tables.

    if ($emptied['ok'] !== true) // Not emptied.
    {
        return g2ml_oldStageAnswer(503, $emptied['message']); // Why.
    }

    g2ml_oldStageWipePassword($context); // Gone.

    if (g2ml_oldStageSave($context, array('phase' => 'finished', 'finished_at' => $context['now'])) !== true) // Not kept: the note still says "checked", so Finish can be pressed again.
    {
        return g2ml_oldStageAnswer(503, 'The temporary database was emptied, but the wizard could not write its note in web/_auth_keys. Check that PHP may write there, then press "Finish" again.'); // Said.
    }

    g2ml_wizardLog('old-data import: finished, temporary database emptied'); // Logged.
    g2ml_maintenanceEndImportHold($context['copyRoot'], $context['db']); // Open, if still held (W5).

    return g2ml_oldStageAnswer(200, '', 'The old data is in. Now: delete the temporary database in your hosting panel; delete or change the old read-only user and the old service\'s database user; remove this server from the old server\'s allowed hosts; and keep the old database for at least 30 days.'); // What is next.
}

/**
 * Throw the copy away and forget the details. Records already moved into the
 * site stay; running the import again skips them.
 *
 * @param  array<string, mixed> $context
 * @param  mysqli               $new
 * @param  array<string, mixed> $state
 * @return array{status: int, error: string, done: string, extra: string}
 */
function g2ml_oldStageDoDiscard(array $context, mysqli $new, array $state): array
{
    if (g2ml_installField($context['post'], 'sure') !== '1') // Not confirmed.
    {
        return g2ml_oldStageAnswer(422, 'Tick the box to confirm that the copy is to be thrown away.'); // Said.
    }

    $note = ''; // Anything more to say.

    if (isset($state['temp_db'], $state['allow_list'], $state['settings']['database']) && count($state['allow_list']) > 0) // There may be a copy.
    {
        $emptied = g2ml_oldCopyEmpty($new, $state['temp_db'], (string) $context['creds']['name'], $state['settings']['database'], $state['allow_list']); // Only this copier's tables.

        if ($emptied['ok'] !== true) // Left alone.
        {
            $note = ' The temporary database was not emptied: ' . $emptied['message']; // Said.
        }
    }

    g2ml_oldStageWipePassword($context); // Gone.
    $file = g2ml_oldStagePath($context, G2ML_OLD_STAGE_STATE_FILE); // The note.

    if (is_file($file) || is_link($file)) // There.
    {
        @unlink($file); // Removed.
    }

    g2ml_maintenanceEndImportHold($context['copyRoot'], $context['db']); // The stage is being skipped, so the site reopens (W5).

    return g2ml_oldStageAnswer(200, '', 'The old database details have been forgotten. Records already moved into the site stay there.' . $note); // Said.
}
