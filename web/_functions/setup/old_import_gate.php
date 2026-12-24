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
 * Go2My.Link — Who may run the old-data import? (owner decision D-134)
 * ============================================================================
 *
 * The import of the old MWlink data (the copy, the move, "bring newer
 * records" and the finish) may run only:
 *
 *   (a) on a FIRST INSTALL: the site has no global administrator yet, and the
 *       install lock file (web/_auth_keys/.installed) is not there; or
 *   (b) afterwards, for a signed-in GLOBAL ADMINISTRATOR who typed their
 *       password again within the last few minutes (15 unless told otherwise).
 *
 * Everybody else is refused: ordinary staff, organisation owners, a suspended,
 * switched-off or erased account, a stale or missing password check.
 *
 * THE RULE FAILS CLOSED. A database error, a missing table, a lock file that
 * cannot be told apart from "not there", an odd answer: any doubt refuses.
 * The refusal sentence is fixed and names nothing sensitive (no user name, no
 * hint about which test failed). The reason code is for tests and logs only.
 *
 * THE FUNCTIONS
 *   g2ml_oldImportDecide($facts)            PURE. The decision table.
 *   g2ml_oldImportGatherFacts(...)          Reads the facts. Changes nothing.
 *   g2ml_oldImportAllowed(...)              THE ENTRY POINT. The wizard calls it
 *                                           before EVERY import step (start,
 *                                           copy batch, resume, bring newer,
 *                                           move, finish) and the command-line
 *                                           program calls it before it writes
 *                                           anything. It reads, never writes.
 *   g2ml_oldImportReauthenticate(...)       Checks a re-typed password and gives
 *                                           back the time to keep in the session.
 *
 * NOT CHECKED HERE: two-step sign-in (2FA) and "must change password". The
 * wizard must check both. The command-line gate is a second line of defence:
 * whoever can run it already holds the database credentials.
 *
 * Passwords are checked only with the project's own g2ml_verifyPassword()
 * (security.php, Argon2id with the bcrypt fallback). The password is never
 * stored, logged or put in a message here. The wizard must also rate-limit
 * wrong passwords itself (this file writes nothing, so it cannot count them).
 *
 * Dependencies: security.php (g2ml_verifyPassword), effective_role.php
 *               (g2ml_effectiveRoleSQL).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383, #389 (D-134)
 * ============================================================================
 */

// Direct access guard: compare the real resolved paths (#198).
$g2mlGuardScriptPath = ''; // No script path yet.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The server names the script being run.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Its path.
}

// https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for itself.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing.
}

unset($g2mlGuardScriptPath); // Not needed again.

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'security.php'; // g2ml_verifyPassword().
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'effective_role.php'; // g2ml_effectiveRoleSQL().

// How many minutes a typed-again password stays fresh, unless the caller says otherwise.
if (!defined('G2ML_OLD_IMPORT_REAUTH_MINUTES'))
{
    define('G2ML_OLD_IMPORT_REAUTH_MINUTES', 15);
}

// The longest a run may be kept going by renewals, counted from the typed password (hours).
if (!defined('G2ML_OLD_IMPORT_MAX_HOURS'))
{
    define('G2ML_OLD_IMPORT_MAX_HOURS', 8);
}

// The one sentence every refusal shows. It names nothing sensitive.
if (!defined('G2ML_OLD_IMPORT_REFUSAL'))
{
    define('G2ML_OLD_IMPORT_REFUSAL', 'The old-data import can only be run during the first install, or by a signed-in global administrator who has just typed their password again.');
}

// A hash that matches no password, checked when the account is not found so a missing account takes about as long as a real one.
if (!defined('G2ML_OLD_IMPORT_DUMMY_HASH'))
{
    define('G2ML_OLD_IMPORT_DUMMY_HASH', '$argon2id$v=19$m=65536,t=4,p=1$ZHVtbXlzYWx0Zm9ydGhpcw$dummyhashvaluetopreventtimingleaksinthisproject0000');
}

/**
 * PURE. The decision table. It looks at nothing but the facts it is given.
 *
 * Facts (every key is optional; a missing or odd one counts as "doubt"):
 *   database_ok    bool  The connection is on the site's own database.
 *   lock_state     'absent' | 'present' | 'unknown'  The install lock file.
 *   other_rows     int|null  Account rows that are neither global administrators
 *                  nor brought in by the import (any state counts: erased and
 *                  suspended rows too); null when that could not be read.
 *   channel        'command_line' | 'web'  (default 'web', the stricter).
 *   install_token_ok, https, test_copy   bool  Web only: the installer token was
 *                  checked, the request is https, the site is a test copy.
 *   user           array|null  The account that is asking, or null: keys
 *                  'is_global_admin', 'is_active', 'is_suspended', 'is_erased',
 *                  'is_locked_out' (all bool).
 *   ignore_sign_in_lock bool  The setup wizard asks for the sign-in page's lock
 *                  not to be looked at (#455). Only a real true does that.
 *   password_ok    bool  A password typed just now matched this account.
 *   reauth_at      int   When the window was last renewed (Unix time), 0 for never.
 *   typed_at       int   When the password was last typed (Unix time), 0 for never.
 *   now            int   The time now (Unix time). g2ml_oldImportGatherFacts() always sets it to time().
 *   max_minutes    int   How long the window stays open without a step (15 at most).
 *
 * @param  array<string, mixed> $facts
 * @return array{allowed: bool, mode: string, reason: string, message: string, reauth_at: int, typed_at: int}
 *         mode is 'first_install', 'global_admin' or 'refused'. For
 *         'global_admin' reauth_at (now) and typed_at are the times the caller
 *         must store. reason is a short code for tests and logs.
 */
function g2ml_oldImportDecide(array $facts): array
{
    $refused = ['allowed' => false, 'mode' => 'refused', 'reason' => '', 'message' => G2ML_OLD_IMPORT_REFUSAL, 'reauth_at' => 0, 'typed_at' => 0];

    // The connection must be on the site's own database.
    if (!isset($facts['database_ok']) || $facts['database_ok'] !== true)
    {
        $refused['reason'] = 'wrong_database';
        return $refused;
    }

    // The lock file must be known for certain, either way.
    $lockState = '';

    // Take the lock state from the facts when it is given as text.
    if (isset($facts['lock_state']) && is_string($facts['lock_state']))
    {
        $lockState = $facts['lock_state'];
    }

    // Refuse when the lock state is neither "absent" nor "present", because the site cannot be told apart from an unfinished install.
    if ($lockState !== 'absent' && $lockState !== 'present')
    {
        $refused['reason'] = 'lock_unknown';
        return $refused;
    }

    // The number of other account rows must be known for certain too.
    if (!isset($facts['other_rows']) || !is_int($facts['other_rows']) || $facts['other_rows'] < 0)
    {
        $refused['reason'] = 'rows_unknown';
        return $refused;
    }

    // The way the request came in: the command line, or the web (the default and stricter).
    $channel = 'web';

    // Take the channel from the facts when it is given as text.
    if (isset($facts['channel']) && is_string($facts['channel']))
    {
        $channel = $facts['channel'];
    }

    // Assume the request has not proved itself until a check below says it has.
    $channelOk = false;

    // A command-line run counts as proved; a web run counts only with the install token, HTTPS and a live (not test) copy.
    if ($channel === 'command_line')
    {
        $channelOk = true;
    }
    elseif ($channel === 'web')
    {
        if (isset($facts['install_token_ok'], $facts['https'], $facts['test_copy']) && $facts['install_token_ok'] === true && $facts['https'] === true && $facts['test_copy'] === false)
        {
            $channelOk = true;
        }
    }

    // A first install: no lock file, nothing but administrators and imported accounts, and a web request that proved itself.
    if ($lockState === 'absent' && $facts['other_rows'] === 0 && $channelOk)
    {
        return ['allowed' => true, 'mode' => 'first_install', 'reason' => 'first_install', 'message' => '', 'reauth_at' => 0, 'typed_at' => 0];
    }

    // Anything else is a site in use: only a fresh, signed-in global administrator.
    if (!isset($facts['user']) || !is_array($facts['user']))
    {
        $refused['reason'] = 'no_account';
        return $refused;
    }

    // The account that is asking.
    $user = $facts['user'];

    // Each of these must be exactly the safe value; a missing key is doubt.
    if (!isset($user['is_global_admin']) || $user['is_global_admin'] !== true)
    {
        $refused['reason'] = 'not_global_admin';
        return $refused;
    }

    // Refuse an account that is erased (or whose state is not stated), because an erased account is only an empty shell.
    if (!isset($user['is_erased']) || $user['is_erased'] !== false)
    {
        $refused['reason'] = 'erased';
        return $refused;
    }

    // Refuse an account that is not active (or whose state is not stated).
    if (!isset($user['is_active']) || $user['is_active'] !== true)
    {
        $refused['reason'] = 'inactive';
        return $refused;
    }

    // Refuse an account that is suspended (or whose state is not stated).
    if (!isset($user['is_suspended']) || $user['is_suspended'] !== false)
    {
        $refused['reason'] = 'suspended';
        return $refused;
    }

    // The setup wizard counts its own wrong guesses, and a stranger must not be able to shut the owner out of it
    // by locking the account on the sign-in page (#455, D-137).
    $lockIgnored = (isset($facts['ignore_sign_in_lock']) && $facts['ignore_sign_in_lock'] === true); // Only the wizard asks.

    // Refuse an account that is locked out (or whose state is not stated).
    if (!$lockIgnored && (!isset($user['is_locked_out']) || $user['is_locked_out'] !== false))
    {
        $refused['reason'] = 'locked_out';
        return $refused;
    }

    // Start with no clock, no earlier step and no typed password, and the longest window allowed.
    $now        = 0;
    $reauthAt   = 0;
    $typedAt    = 0;
    $maxMinutes = G2ML_OLD_IMPORT_REAUTH_MINUTES;

    // Take the time from the facts when it is a whole number.
    if (isset($facts['now']) && is_int($facts['now']))
    {
        $now = $facts['now'];
    }

    // Take the time of the last step from the facts when it is a whole number.
    if (isset($facts['reauth_at']) && is_int($facts['reauth_at']))
    {
        $reauthAt = $facts['reauth_at'];
    }

    // Take the time the password was typed from the facts when it is a whole number.
    if (isset($facts['typed_at']) && is_int($facts['typed_at']))
    {
        $typedAt = $facts['typed_at'];
    }

    // The window can be made shorter, never longer.
    if (isset($facts['max_minutes']) && is_int($facts['max_minutes']) && $facts['max_minutes'] > 0 && $facts['max_minutes'] < G2ML_OLD_IMPORT_REAUTH_MINUTES)
    {
        $maxMinutes = $facts['max_minutes'];
    }

    // Without a clock there is no window to renew.
    if ($now <= 0)
    {
        $refused['reason'] = 'password_not_fresh';
        return $refused;
    }

    // Assume the password is not fresh until one of the two cases below shows it is.
    $fresh = false;

    if (isset($facts['password_ok']) && $facts['password_ok'] === true)
    {
        // A password typed in this very request opens a new window.
        $fresh   = true;
        $typedAt = $now;
    }
    elseif ($reauthAt > 0 && $typedAt > 0 && $reauthAt <= $now && $typedAt <= $now && ($now - $reauthAt) <= ($maxMinutes * 60) && ($now - $typedAt) <= (G2ML_OLD_IMPORT_MAX_HOURS * 3600))
    {
        // The last step was recent, and the password itself is not too old.
        $fresh = true;
    }

    // Refuse when the password is not fresh.
    if (!$fresh)
    {
        $refused['reason'] = 'password_not_fresh';
        return $refused;
    }

    return ['allowed' => true, 'mode' => 'global_admin', 'reason' => 'global_admin', 'message' => '', 'reauth_at' => $now, 'typed_at' => $typedAt];
}

/**
 * Say whether the install lock file is there. 'unknown' when it cannot be told
 * (the folder cannot be read, or the path is odd): that refuses.
 *
 * @param  string $lockFile  The full path of the lock file (web/_auth_keys/.installed).
 * @return string  'absent', 'present' or 'unknown'.
 */
function g2ml_oldImportLockState(string $lockFile): string
{
    if ($lockFile === '')
    {
        return 'unknown';
    }

    // Anything at that path, even a link that leads nowhere, counts as the lock.
    if (file_exists($lockFile) || is_link($lockFile))
    {
        return 'present';
    }

    // Not there is believed only when its folder can be looked into.
    $folder = dirname($lockFile);

    // Report "unknown" when the lock file's folder cannot be looked into.
    if (!is_dir($folder) || !is_readable($folder) || !is_executable($folder))
    {
        return 'unknown';
    }

    return 'absent';
}

/**
 * Read one number with a prepared-free statement that holds no outside value.
 *
 * @param  mysqli $db
 * @param  string $sql  A fixed statement returning one number.
 * @return int|null     null when the statement failed.
 */
function g2ml_oldImportCount(mysqli $db, string $sql): ?int
{
    $result = $db->query($sql);

    // Report no number when the query did not give a result.
    if (!($result instanceof mysqli_result))
    {
        return null;
    }

    // Read the single value of the answer, then free the result.
    $row = $result->fetch_row();
    $result->free();

    // Report no number when no value came back.
    if (!is_array($row) || !isset($row[0]))
    {
        return null;
    }

    return (int) $row[0];
}

/**
 * PURE. The channel a request may claim. 'command_line' is believed only when
 * PHP really runs on the command line; anything else is the web, the stricter
 * channel (no first install without the installer's proofs).
 *
 * @param  string $asked  The channel the caller claims.
 * @param  string $sapi   PHP_SAPI (a parameter so a test can try other values).
 * @return string  'command_line' or 'web'.
 */
function g2ml_oldImportChannel(string $asked, string $sapi): string
{
    if ($asked === 'command_line' && $sapi === 'cli')
    {
        return 'command_line';
    }

    return 'web';
}

/**
 * Read the facts the decision needs. Reads only; nothing is written. A
 * database fault gives null (or false) for the fact it affected, which refuses.
 *
 * The request holds what the caller knows:
 *   site_database    string  The site's own database name (required).
 *   channel          string  'command_line' or 'web' (default 'web').
 *   install_token_ok, https, test_copy  bool  Web only, for a first install.
 *   user_uid         int     The account number (a signed-in session), or
 *   username         string  the user name (the command line);
 *   password         string  A password typed just now (checked here), or
 *   reauth_at, typed_at  int  the times kept from the last allowed step.
 *                    THESE TWO COME ONLY FROM THE WIZARD'S SERVER-SIDE SESSION,
 *                    never from a form, a cookie or an address.
 *   now              int     Ignored: the clock is always time(), so a caller
 *                    cannot move it.
 *   max_minutes      int     May only make the 15 minute window shorter.
 *
 * @param  mysqli               $db        The NEW site's database.
 * @param  string               $lockFile  The install lock file's path.
 * @param  array<string, mixed> $request
 * @return array<string, mixed>  The facts for g2ml_oldImportDecide().
 */
function g2ml_oldImportGatherFacts(mysqli $db, string $lockFile, array $request): array
{
    // The clock is the server's own. A 'now' in the request is not believed.
    $now = time();

    // Start with the facts "unknown", so any fault later leaves the request refused.
    $facts = [
        'database_ok' => false,
        'lock_state'  => g2ml_oldImportLockState($lockFile),
        'other_rows'  => null,
        'channel'     => 'web',
        'user'        => null,
        'password_ok' => false,
        'reauth_at'   => 0,
        'typed_at'    => 0,
        'now'         => $now,
        'max_minutes' => G2ML_OLD_IMPORT_REAUTH_MINUTES,
    ];

    // Take the yes/no proofs from the request, only when each is a real true or false.
    foreach (['install_token_ok', 'https', 'test_copy', 'ignore_sign_in_lock'] as $key)
    {
        if (isset($request[$key]) && is_bool($request[$key]))
        {
            $facts[$key] = $request[$key];
        }
    }

    // Work out the channel from the request and the way PHP is running.
    if (isset($request['channel']) && is_string($request['channel']))
    {
        $facts['channel'] = g2ml_oldImportChannel($request['channel'], PHP_SAPI);
    }

    // Take the time values from the request, only when each is a whole number.
    foreach (['reauth_at', 'typed_at', 'max_minutes'] as $key)
    {
        if (isset($request[$key]) && is_int($request[$key]))
        {
            $facts[$key] = $request[$key];
        }
    }

    try
    {
        // The connection must be on the site's own database.
        $siteDatabase = '';

        // The name of the site's own database, as the request gave it.
        if (isset($request['site_database']) && is_string($request['site_database']))
        {
            $siteDatabase = $request['site_database'];
        }

        // Ask the connection which database it is using.
        $current = $db->query('SELECT DATABASE()');

        // Stop with the facts as they are when that question got no answer.
        if (!($current instanceof mysqli_result))
        {
            return $facts;
        }

        // Read the database name and free the result.
        $currentRow = $current->fetch_row();
        $current->free();

        if (!is_array($currentRow) || !isset($currentRow[0]) || !is_string($currentRow[0]) || $siteDatabase === '' || $currentRow[0] !== $siteDatabase)
        {
            return $facts; // database_ok stays false: refused.
        }

        // The connection is on the site's own database, so it can be trusted.
        $facts['database_ok'] = true;

        // Is the import's own record table there? (None means no account came from the import.)
        $mapTables = g2ml_oldImportCount($db, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportMap'");

        // Stop when the number of record tables could not be read.
        if ($mapTables === null)
        {
            return $facts;
        }

        // Rows that are neither global administrators nor brought in by the import.
        // The role in effect now counts, not the stored one: an administrator whose grant has run out is an ordinary row.
        $sql = 'SELECT COUNT(*) FROM `tblUsers` AS `u` WHERE ' . g2ml_effectiveRoleSQL('u') . " <> 'GlobalAdmin'";

        if ($mapTables > 0)
        {
            // Exact (binary) matches only.
            $sql .= " AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` AS `m` WHERE `m`.`legacyTable` = 'tblCustomers' COLLATE utf8mb4_bin AND `m`.`newKey` = CAST(`u`.`userUID` AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin)";
        }

        // Count the accounts that are neither global administrators nor brought in by the import.
        $facts['other_rows'] = g2ml_oldImportCount($db, $sql);

        // Stop when that count could not be read.
        if ($facts['other_rows'] === null)
        {
            return $facts;
        }

        // A first install needs nobody asked about.
        if ($facts['lock_state'] === 'absent' && $facts['other_rows'] === 0)
        {
            $channelOk = ($facts['channel'] === 'command_line');

            // A first install may be allowed by the web proofs as well as by the command line.
            if (!$channelOk && isset($facts['install_token_ok'], $facts['https'], $facts['test_copy']) && $facts['install_token_ok'] === true && $facts['https'] === true && $facts['test_copy'] === false)
            {
                $channelOk = true;
            }

            // A first install that has proved itself needs no account, so stop here.
            if ($channelOk)
            {
                return $facts;
            }
        }

        // The account to look up, by number or by name.
        $userUID  = 0;
        $username = '';

        // Take the account number from the request when it is a whole number.
        if (isset($request['user_uid']) && is_int($request['user_uid']))
        {
            $userUID = $request['user_uid'];
        }

        // Take the user name from the request when it is text.
        if (isset($request['username']) && is_string($request['username']))
        {
            $username = $request['username'];
        }

        if ($userUID <= 0 && $username === '')
        {
            return $facts; // Nobody named: refused.
        }

        // Build the query that reads the account and its state.
        $sql = 'SELECT `u`.`userUID`, `u`.`username`, `u`.`passwordHash`, `u`.`isActive`, `u`.`isSuspended`, '
            . g2ml_effectiveRoleSQL('u') . ' AS `effectiveRole`, (`u`.`lockedUntil` IS NOT NULL AND `u`.`lockedUntil` > NOW()) AS `lockedNow`'
            . ' FROM `tblUsers` AS `u` WHERE ';

        // Look the account up by number when one was given, otherwise by name.
        if ($userUID > 0)
        {
            $sql .= '`u`.`userUID` = ? LIMIT 1';
        }
        else
        {
            $sql .= '`u`.`username` = ? LIMIT 1';
        }

        // Prepare the query.
        $statement = $db->prepare($sql);

        // Stop when the query could not be prepared.
        if (!($statement instanceof mysqli_stmt))
        {
            return $facts;
        }

        // Bind the number or the name.
        if ($userUID > 0)
        {
            $statement->bind_param('i', $userUID);
        }
        else
        {
            $statement->bind_param('s', $username);
        }

        // Run the query, and stop when it fails.
        if ($statement->execute() !== true)
        {
            $statement->close();
            return $facts;
        }

        // Get the result.
        $found = $statement->get_result();

        // Stop when there is no result.
        if (!($found instanceof mysqli_result))
        {
            $statement->close();
            return $facts;
        }

        // Read the account and free what the query used.
        $account = $found->fetch_assoc();
        $found->free();
        $statement->close();

        // Use a dummy hash unless a real account is found, so a missing account takes as long to check as a real one.
        $hash = G2ML_OLD_IMPORT_DUMMY_HASH;

        if (is_array($account))
        {
            // An erased account is an empty shell: no password and a "[erased-N]" name.
            $erased = ((string) $account['passwordHash'] === '' || str_starts_with((string) $account['username'], '[erased-'));

            // Record what is known about the account.
            $facts['user'] = [
                'is_global_admin' => ((string) $account['effectiveRole'] === 'GlobalAdmin'),
                'is_active'       => ((int) $account['isActive'] === 1),
                'is_suspended'    => ((int) $account['isSuspended'] === 1),
                'is_erased'       => $erased,
                'is_locked_out'   => ((int) $account['lockedNow'] === 1),
            ];

            // Only an account that is not erased has a password hash to check against.
            if (!$erased)
            {
                $hash = (string) $account['passwordHash'];
            }
        }

        // A password typed now is checked here, always (a missing account takes as long as a real one).
        if (isset($request['password']) && is_string($request['password']) && $request['password'] !== '')
        {
            $matches = g2ml_verifyPassword($request['password'], $hash);

            if ($matches === true && is_array($account) && $hash !== G2ML_OLD_IMPORT_DUMMY_HASH)
            {
                $facts['password_ok'] = true;
            }
        }
    }
    catch (\Throwable $problem)
    {
        // Any fault is doubt. The message is not shown: it could hold a server detail.
        // (database_ok is left as it was: it is only ever true after the database was confirmed, and
        // the rows below are what the decision then lacks.)
        $facts['other_rows']  = null;
        $facts['user']        = null;
        $facts['password_ok'] = false;
    }

    return $facts;
}

/**
 * THE ENTRY POINT. Call it before EVERY step of the old-data import. It reads
 * and decides; it writes nothing, so a refusal leaves the database as it was.
 * On an allowed global-administrator step the result carries the new
 * 'reauth_at' and 'typed_at' for the caller to store (the sliding window).
 *
 * @param  mysqli               $db        The NEW site's database.
 * @param  string               $lockFile  The install lock file's path (web/_auth_keys/.installed).
 * @param  array<string, mixed> $request   See g2ml_oldImportGatherFacts(); 'site_database' is required.
 *                                         'reauth_at' and 'typed_at' must come from the server-side
 *                                         session only. 'now' is ignored (the clock is time()).
 * @return array{allowed: bool, mode: string, reason: string, message: string, reauth_at: int, typed_at: int}
 */
function g2ml_oldImportAllowed(mysqli $db, string $lockFile, array $request): array
{
    return g2ml_oldImportDecide(g2ml_oldImportGatherFacts($db, $lockFile, $request));
}

/**
 * Check a re-typed password for the wizard. On success the wizard keeps the
 * two returned times in the session (never the password) and passes them back
 * as 'reauth_at' and 'typed_at' on every later step.
 *
 * @param  mysqli $db            The NEW site's database.
 * @param  string $lockFile      The install lock file's path.
 * @param  string $siteDatabase  The site's own database name.
 * @param  int    $userUID       The signed-in account.
 * @param  string $password      What was just typed.
 * @return array{ok: bool, reauth_at: int, typed_at: int, message: string}
 */
function g2ml_oldImportReauthenticate(mysqli $db, string $lockFile, string $siteDatabase, int $userUID, string $password): array
{
    // The web channel with no first-install proof: only the global-administrator route can say yes.
    // Only the wizard calls this, so the sign-in page's lock is not looked at (#455, D-137).
    $decision = g2ml_oldImportAllowed($db, $lockFile, ['site_database' => $siteDatabase, 'channel' => 'web', 'user_uid' => $userUID, 'password' => $password, 'ignore_sign_in_lock' => true]);

    // Allow it only when the global-administrator route said yes.
    if ($decision['allowed'] === true && $decision['mode'] === 'global_admin')
    {
        return ['ok' => true, 'reauth_at' => $decision['reauth_at'], 'typed_at' => $decision['typed_at'], 'message' => ''];
    }

    return ['ok' => false, 'reauth_at' => 0, 'typed_at' => 0, 'message' => G2ML_OLD_IMPORT_REFUSAL];
}
