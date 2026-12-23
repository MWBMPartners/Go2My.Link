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
 * 🏷️ Go2My.Link — Account Type Management Functions
 * ============================================================================
 *
 * Functions for managing multiple account types per user, org-scoped.
 * Works alongside the existing role system (tblUsers.role + hasMinimumRole)
 * for full backward compatibility.
 *
 * Architecture:
 *   - tblAccountTypes: reference table defining available types
 *   - tblUserAccountTypes: junction table (user ↔ type, org-scoped)
 *   - tblUsers.role: cached "effective role" = highest-privilege type held
 *   - syncEffectiveRole(): keeps tblUsers.role in sync after any change
 *
 * Dependencies: db_query.php (dbSelect, dbSelectOne, dbInsert, dbUpdate),
 *               auth.php (hasMinimumRole, getCurrentUser),
 *               activity_logger.php (logActivity)
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.1.0
 * @since      Phase 7
 *
 * 📖 References:
 *     - tblAccountTypes schema: web/_sql/schema/015_account_types.sql
 *     - tblUserAccountTypes schema: web/_sql/schema/015_account_types.sql
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// The role that counts now, not just the stored one (#382)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php';

// ============================================================================
// 🔍 Query Functions
// ============================================================================

/**
 * Get all active account types assigned to a user.
 *
 * Returns an array of account type records with metadata from the reference
 * table (display name, role level, etc.). Filters out expired and inactive
 * assignments.
 *
 * @param  int         $userUID    The user's UID
 * @param  string|null $orgHandle  If provided, filter to this org only; NULL = all orgs
 * @return array                   Array of account type assignment records
 */
function getUserAccountTypes(int $userUID, ?string $orgHandle = null): array
{
    if ($orgHandle !== null)
    {
        $rows = dbSelect(
            "SELECT uat.userAccountTypeUID, uat.accountTypeID, uat.orgHandle,
                    uat.grantedByUserUID, uat.grantedAt, uat.expiresAt, uat.isActive,
                    at.accountTypeName, at.accountTypeDescription, at.roleLevel, at.roleName,
                    at.isSystemType, at.sortOrder
             FROM tblUserAccountTypes uat
             JOIN tblAccountTypes at ON uat.accountTypeID = at.accountTypeID
             WHERE uat.userUID = ? AND uat.orgHandle = ?
               AND uat.isActive = 1
               AND (uat.expiresAt IS NULL OR uat.expiresAt > NOW())
               AND at.isActive = 1
             ORDER BY at.sortOrder ASC, at.accountTypeName ASC",
            'is',
            [$userUID, $orgHandle]
        );
    }
    else
    {
        $rows = dbSelect(
            "SELECT uat.userAccountTypeUID, uat.accountTypeID, uat.orgHandle,
                    uat.grantedByUserUID, uat.grantedAt, uat.expiresAt, uat.isActive,
                    at.accountTypeName, at.accountTypeDescription, at.roleLevel, at.roleName,
                    at.isSystemType, at.sortOrder
             FROM tblUserAccountTypes uat
             JOIN tblAccountTypes at ON uat.accountTypeID = at.accountTypeID
             WHERE uat.userUID = ?
               AND uat.isActive = 1
               AND (uat.expiresAt IS NULL OR uat.expiresAt > NOW())
               AND at.isActive = 1
             ORDER BY at.sortOrder ASC, at.accountTypeName ASC",
            'i',
            [$userUID]
        );
    }

    // Return the rows found, or an empty list when there are none or the query failed.
    if ($rows)
    {
        return $rows;
    }
    else
    {
        return [];
    }
}

/**
 * Check if a user has a specific account type (active and non-expired).
 *
 * @param  int         $userUID        The user's UID
 * @param  string      $accountTypeID  The account type slug to check
 * @param  string|null $orgHandle      If provided, check within this org only
 * @return bool
 */
function hasAccountType(int $userUID, string $accountTypeID, ?string $orgHandle = null): bool
{
    if ($orgHandle !== null)
    {
        $row = dbSelectOne(
            "SELECT uat.userAccountTypeUID
             FROM tblUserAccountTypes uat
             JOIN tblAccountTypes at ON uat.accountTypeID = at.accountTypeID
             WHERE uat.userUID = ? AND uat.accountTypeID = ? AND uat.orgHandle = ?
               AND uat.isActive = 1
               AND (uat.expiresAt IS NULL OR uat.expiresAt > NOW())
               AND at.isActive = 1
             LIMIT 1",
            'iss',
            [$userUID, $accountTypeID, $orgHandle]
        );
    }
    else
    {
        $row = dbSelectOne(
            "SELECT uat.userAccountTypeUID
             FROM tblUserAccountTypes uat
             JOIN tblAccountTypes at ON uat.accountTypeID = at.accountTypeID
             WHERE uat.userUID = ? AND uat.accountTypeID = ?
               AND uat.isActive = 1
               AND (uat.expiresAt IS NULL OR uat.expiresAt > NOW())
               AND at.isActive = 1
             LIMIT 1",
            'is',
            [$userUID, $accountTypeID]
        );
    }

    return ($row !== null && $row !== false);
}

/**
 * Determine the effective (highest-privilege) role for a user.
 *
 * Queries the junction table for the account type with the highest roleLevel
 * and returns the corresponding legacy roleName. Falls back to 'User' if
 * no active account types are found.
 *
 * Defense-in-depth: a GlobalAdmin-level assignment (roleName = 'GlobalAdmin')
 * is only honoured when it lives in the '[default]' org. This means that
 * even if a 'global-admin' row somehow ends up attached to a tenant org
 * (bypassing canGrantAccountType(), e.g. via a future caller or direct SQL),
 * it cannot silently promote tblUsers.role — the platform-wide GlobalAdmin
 * type is only ever meaningful in the shared '[default]' org, matching how
 * the installer bootstraps the very first GlobalAdmin.
 *
 * @param  int         $userUID    The user's UID
 * @param  string|null $orgHandle  If provided, consider types in this org only
 * @return string                  Legacy role name: 'GlobalAdmin', 'Admin', 'User', or 'Anonymous'
 */
function getEffectiveRole(int $userUID, ?string $orgHandle = null): string
{
    if ($orgHandle !== null)
    {
        $row = dbSelectOne(
            "SELECT at.roleName
             FROM tblUserAccountTypes uat
             JOIN tblAccountTypes at ON uat.accountTypeID = at.accountTypeID
             WHERE uat.userUID = ? AND uat.orgHandle = ?
               AND uat.isActive = 1
               AND (uat.expiresAt IS NULL OR uat.expiresAt > NOW())
               AND at.isActive = 1
               AND (at.roleName != 'GlobalAdmin' OR uat.orgHandle = '[default]')
             ORDER BY at.roleLevel DESC
             LIMIT 1",
            'is',
            [$userUID, $orgHandle]
        );
    }
    else
    {
        $row = dbSelectOne(
            "SELECT at.roleName
             FROM tblUserAccountTypes uat
             JOIN tblAccountTypes at ON uat.accountTypeID = at.accountTypeID
             WHERE uat.userUID = ?
               AND uat.isActive = 1
               AND (uat.expiresAt IS NULL OR uat.expiresAt > NOW())
               AND at.isActive = 1
               AND (at.roleName != 'GlobalAdmin' OR uat.orgHandle = '[default]')
             ORDER BY at.roleLevel DESC
             LIMIT 1",
            'i',
            [$userUID]
        );
    }

    // Return the role name of the highest type found. When no row came back, or the query failed, the code below falls back to User.
    if ($row !== null && $row !== false)
    {
        return $row['roleName'];
    }

    return 'User';
}

// ============================================================================
// 🔒 Privilege-Ceiling Guard
// ============================================================================

/**
 * Determine whether an acting user is permitted to grant or revoke a given
 * account type within an org context.
 *
 * This is the hard privilege ceiling that closes the org-Admin-self-escalates
 * -to-GlobalAdmin path: a non-GlobalAdmin must NEVER be able to grant (or
 * revoke) the GlobalAdmin-level account type ('global-admin'), in ANY org —
 * including an org they created and legitimately manage. GlobalAdmins may
 * always grant/revoke any account type.
 *
 * A NULL $actingUserUID means the assignment is a trusted system-internal
 * grant (registration bootstrap, membership-removal reset to the base
 * 'user' type) where there is no external actor to check — these call sites
 * never carry attacker-controlled data and are always permitted.
 *
 * The acting user's role is read fresh from the database, as it counts now
 * (effective_role.php, #382), never from $_SESSION, because the acting user is
 * not always the current session
 * user — for example acceptInvitation() passes the original inviter's UID
 * as the granter, not the invitee who is actually making the request.
 *
 * Called at the top of assignAccountType() and revokeAccountType() so the
 * ceiling holds even if a future caller forgets to check it directly.
 *
 * @param  int|null $actingUserUID  UID of the user performing the grant/revoke, or NULL for a system-internal grant
 * @param  string   $accountTypeID  Account type slug being granted/revoked
 * @param  string   $orgHandle      Organisation context (reserved for future org-scoped rules)
 * @return bool                     True if the action is permitted
 */
function canGrantAccountType(?int $actingUserUID, string $accountTypeID, string $orgHandle): bool
{
    if ($actingUserUID === null)
    {
        return true;
    }

    // Look up the type being granted, to see whether it is a known active one.
    $targetType = getAccountType($accountTypeID);

    if ($targetType === null)
    {
        // Unknown or inactive type — let the caller's own validation
        // (getAccountType() check in assignAccountType()) reject it.
        return true;
    }

    $actingUserRow = dbSelectOne(
        // The role that counts now: an expired administrator can grant nothing (#382).
        'SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? LIMIT 1',
        'i',
        [$actingUserUID]
    );

    if ($actingUserRow === null || $actingUserRow === false)
    {
        // Acting user does not exist — fail closed.
        return false;
    }

    // The level of GlobalAdmin, used if the role table is not loaded.
    $globalAdminLevel = 3;

    // 'GlobalAdmin' is a fixed key in the G2ML_ROLE_LEVELS literal (see
    // auth.php), so once the constant is defined the offset is always
    // present — only the defined() guard (for the case this constant's
    // defining file wasn't loaded) is meaningful here.
    if (defined('G2ML_ROLE_LEVELS'))
    {
        $globalAdminLevel = G2ML_ROLE_LEVELS['GlobalAdmin'];
    }

    // Start with level 0, so a role that is not in the table has no power.
    $actingRoleLevel = 0;

    // Take the acting person's level from the role table when it is loaded and lists their role.
    if (defined('G2ML_ROLE_LEVELS'))
    {
        if (isset(G2ML_ROLE_LEVELS[$actingUserRow['role']]))
        {
            $actingRoleLevel = G2ML_ROLE_LEVELS[$actingUserRow['role']];
        }
    }

    // A GlobalAdmin may grant or revoke any account type, in any org.
    if ($actingRoleLevel >= $globalAdminLevel)
    {
        return true;
    }

    // No non-GlobalAdmin may ever grant or revoke the GlobalAdmin-level
    // account type. Without this, any org Admin (a role any user gets for
    // free by creating their own organisation) could mint themselves — or
    // any other user — a platform-wide GlobalAdmin.
    if ((int) $targetType['roleLevel'] >= $globalAdminLevel)
    {
        return false;
    }

    return true;
}

// ============================================================================
// 🔧 Management Functions
// ============================================================================

/**
 * Assign an account type to a user within an org context.
 *
 * If the assignment already exists but was previously revoked (isActive = 0),
 * or has expired (#382), it is re-activated with the new expiry. After
 * assignment, syncEffectiveRole() is called to update the cached tblUsers.role
 * column.
 *
 * @param  int         $userUID          The user's UID
 * @param  string      $accountTypeID    Account type slug to assign
 * @param  string      $orgHandle        Organisation context
 * @param  int|null    $grantedByUserUID Who is assigning this type (NULL = system)
 * @param  string|null $expiresAt        Optional expiry datetime (NULL = permanent)
 * @return array                         ['success' => bool, 'error' => string|null]
 */
function assignAccountType(
    int $userUID,
    string $accountTypeID,
    string $orgHandle,
    ?int $grantedByUserUID = null,
    ?string $expiresAt = null
): array {
    // Privilege-ceiling guard — must run before any other logic so it holds
    // even for callers that would otherwise skip straight to the DB writes.
    if (!canGrantAccountType($grantedByUserUID, $accountTypeID, $orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to grant this account type.'];
    }

    // Validate the account type exists and is active
    $accountType = getAccountType($accountTypeID);
    if ($accountType === null)
    {
        return ['success' => false, 'error' => 'Account type not found or inactive.'];
    }

    // Check if an assignment already exists (active or inactive)
    $existing = dbSelectOne(
        // "hasExpired" is 1 when the grant has run out, by the database clock (#382).
        'SELECT `userAccountTypeUID`, `isActive`, (`expiresAt` IS NOT NULL AND `expiresAt` <= NOW()) AS `hasExpired`
         FROM `tblUserAccountTypes`
         WHERE `userUID` = ? AND `orgHandle` = ? AND `accountTypeID` = ?
         LIMIT 1',
        'iss',
        [$userUID, $orgHandle, $accountTypeID]
    );

    if ($existing !== null && $existing !== false)
    {
        // An expired grant gives nothing, so it is renewed, not treated as held (#382).
        $hasExpired = (isset($existing['hasExpired']) && (int) $existing['hasExpired'] === 1);

        if ((int) $existing['isActive'] === 1 && !$hasExpired)
        {
            // Already assigned, active and in date — nothing to do
            return ['success' => true, 'error' => null];
        }

        // Re-activate (or renew) the existing assignment
        $result = dbUpdate(
            "UPDATE tblUserAccountTypes
             SET isActive = 1, grantedByUserUID = ?, grantedAt = NOW(), expiresAt = ?
             WHERE userAccountTypeUID = ?",
            'isi',
            [$grantedByUserUID, $expiresAt, $existing['userAccountTypeUID']]
        );
    }
    else
    {
        // Create new assignment
        $result = dbInsert(
            "INSERT INTO tblUserAccountTypes
                (userUID, orgHandle, accountTypeID, grantedByUserUID, grantedAt, expiresAt, isActive)
             VALUES (?, ?, ?, ?, NOW(), ?, 1)",
            'issis',
            [$userUID, $orgHandle, $accountTypeID, $grantedByUserUID, $expiresAt]
        );
    }

    // Tell the caller the save failed, in words a person can read.
    if ($result === false)
    {
        return ['success' => false, 'error' => g2ml_words('errors.account_type_assign', 'The account type was not given. Please try again. If it keeps happening, contact us.')];
    }

    // Sync the effective role
    syncEffectiveRole($userUID);

    // Who to record as the actor: the person who granted it, or 0 when the system did.
    if (isset($grantedByUserUID)) // A person granted it.
    {
        $loggedActorUID = $grantedByUserUID; // Record that person.
    }
    else // The system granted it.
    {
        $loggedActorUID = 0; // Record 0 for the system.
    }

    // Log activity
    logActivity('assign_account_type', 'success', 200, [
        'userUID' => $loggedActorUID,
        'logData' => [
            'targetUserUID'  => $userUID,
            'accountTypeID'  => $accountTypeID,
            'orgHandle'      => $orgHandle,
        ],
    ]);

    return ['success' => true, 'error' => null];
}

/**
 * Revoke an account type from a user (soft-delete via isActive = 0).
 *
 * Prevents revoking the last account type — a user must always retain
 * at least the base 'user' type. After revocation, syncEffectiveRole()
 * is called to update the cached tblUsers.role column.
 *
 * @param  int    $userUID        The user's UID
 * @param  string $accountTypeID  Account type slug to revoke
 * @param  string $orgHandle      Organisation context
 * @return array                  ['success' => bool, 'error' => string|null]
 */
function revokeAccountType(int $userUID, string $accountTypeID, string $orgHandle): array
{
    // Resolve the acting user (the current session user is who is actually
    // performing this revoke) for the privilege-ceiling guard below. Also
    // reused for activity logging further down instead of re-fetching.
    $actingUser    = getCurrentUser();
    $actingUserUID = null;

    // Remember who is doing the revoke, when someone is signed in.
    if ($actingUser !== null)
    {
        $actingUserUID = $actingUser['userUID'];
    }

    // Privilege-ceiling guard — must run before any other logic so it holds
    // even for callers that would otherwise skip straight to the DB writes.
    if (!canGrantAccountType($actingUserUID, $accountTypeID, $orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to revoke this account type.'];
    }

    // Check the assignment exists and is active
    $existing = dbSelectOne(
        "SELECT userAccountTypeUID
         FROM tblUserAccountTypes
         WHERE userUID = ? AND orgHandle = ? AND accountTypeID = ? AND isActive = 1
         LIMIT 1",
        'iss',
        [$userUID, $orgHandle, $accountTypeID]
    );

    // Refuse when no active assignment was found, or the lookup failed.
    if ($existing === null || $existing === false)
    {
        return ['success' => false, 'error' => 'Account type assignment not found.'];
    }

    // Count remaining active types for this user across all orgs
    $activeCount = dbSelectOne(
        "SELECT COUNT(*) AS cnt
         FROM tblUserAccountTypes
         WHERE userUID = ? AND isActive = 1
           AND (expiresAt IS NULL OR expiresAt > NOW())",
        'i',
        [$userUID]
    );

    // How many active types this user holds. No row or a database failure counts as 0.
    if (isset($activeCount['cnt'])) // The count came back.
    {
        $activeTypeCount = $activeCount['cnt']; // Use it.
    }
    else // No row, or the query failed.
    {
        $activeTypeCount = 0; // Treat it as none.
    }

    // The last active type cannot be removed, so nobody ends up with none.
    if ((int) $activeTypeCount <= 1)
    {
        return ['success' => false, 'error' => 'Cannot revoke the last account type. A user must always have at least one active type.'];
    }

    // Soft-delete the assignment
    $result = dbUpdate(
        "UPDATE tblUserAccountTypes SET isActive = 0 WHERE userAccountTypeUID = ?",
        'i',
        [$existing['userAccountTypeUID']]
    );

    // Tell the caller the revoke could not be saved, in words a person can read.
    if ($result === false)
    {
        return ['success' => false, 'error' => g2ml_words('errors.account_type_revoke', 'The account type was not removed. Please try again. If it keeps happening, contact us.')];
    }

    // Sync the effective role
    syncEffectiveRole($userUID);

    // Log activity
    $loggedByUserUID = 0;

    // Record the person doing the revoke, instead of 0, when someone is signed in.
    if ($actingUserUID !== null)
    {
        $loggedByUserUID = $actingUserUID;
    }

    // Write the revoke to the activity log.
    logActivity('revoke_account_type', 'success', 200, [
        'userUID' => $loggedByUserUID,
        'logData' => [
            'targetUserUID'  => $userUID,
            'accountTypeID'  => $accountTypeID,
            'orgHandle'      => $orgHandle,
        ],
    ]);

    return ['success' => true, 'error' => null];
}

// ============================================================================
// 🔄 Sync Functions
// ============================================================================

/**
 * Recalculate and update the cached effective role in tblUsers.role.
 *
 * Writes the roleName of the highest-privilege account type the user holds now
 * to tblUsers.role ('User' when there is none), in one statement, so a database
 * fault changes nothing and never demotes anybody (#382). A global
 * administrator with no global-administrator grant row at all (a role set
 * straight in the database) keeps the role. Also updates
 * $_SESSION['user_role'] if this is the current user.
 *
 * This function is called automatically by assignAccountType() and
 * revokeAccountType(). It ensures that hasMinimumRole() continues to
 * work without any changes. A grant that runs out by itself is handled
 * elsewhere (effective_role.php).
 *
 * @param  int  $userUID  The user's UID
 * @return bool           True on success, false on failure
 */
function syncEffectiveRole(int $userUID): bool
{
    // The highest role among the grants that count now; GlobalAdmin only from [default].
    $fromGrants = "COALESCE((SELECT `at`.`roleName` FROM `tblUserAccountTypes` AS `uat`"
        . ' INNER JOIN `tblAccountTypes` AS `at` ON `at`.`accountTypeID` = `uat`.`accountTypeID`' // Each grant's type.
        . ' WHERE `uat`.`userUID` = `u`.`userUID` AND `uat`.`isActive` = 1'                      // This account's, switched on.
        . ' AND (`uat`.`expiresAt` IS NULL OR `uat`.`expiresAt` > NOW()) AND `at`.`isActive` = 1' // In date, of an active type.
        . " AND (`at`.`roleName` <> 'GlobalAdmin' OR `uat`.`orgHandle` = '[default]')"           // As getEffectiveRole() counts.
        . " ORDER BY `at`.`roleLevel` DESC LIMIT 1), 'User')";                                   // The highest, or User.

    // A directly set global administrator (no such grant row at all) is kept.
    $updated = dbUpdate(
        "UPDATE `tblUsers` AS `u` SET `u`.`role` = (CASE WHEN `u`.`role` = 'GlobalAdmin' AND NOT "
        . g2ml_roleGrantExistsSQL('u', 'GlobalAdmin', '') // Any row, on or off.
        . " THEN 'GlobalAdmin' ELSE " . $fromGrants . ' END) WHERE `u`.`userUID` = ?',
        'i',
        [$userUID]
    );

    // Refused: nothing changed, in the database or the session.
    if ($updated === false)
    {
        return false; // Say so.
    }

    // What is stored now.
    $stored = dbSelectOne('SELECT `role` FROM `tblUsers` WHERE `userUID` = ? LIMIT 1', 'i', [$userUID]);

    // Not read: the next request reads it; nothing is guessed here.
    if (!is_array($stored))
    {
        return true; // The write worked.
    }

    // The role as written.
    $effectiveRole = (string) $stored['role'];

    // If this user is currently logged in, update their session
    if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] === $userUID)
    {
        $_SESSION['user_role'] = $effectiveRole;
    }

    // A new global administrator has a shorter sign-in (D-101): their running
    // sign-ins are cut back at once, not only when next used (#368 review).
    if ($effectiveRole === 'GlobalAdmin' && function_exists('g2ml_signInCapAccount'))
    {
        g2ml_signInCapAccount($userUID, $effectiveRole); // Never lengthens; a refusal is logged by the database layer.
    }

    return true; // Worked.
}

/**
 * Refresh the account types stored in the current user's session.
 *
 * Should be called after any account type change that affects the current user
 * (or the user identified by $userUID).
 *
 * @param  int    $userUID    The user's UID
 * @param  string $orgHandle  Organisation context
 * @return void
 */
function refreshSessionAccountTypes(int $userUID, string $orgHandle): void
{
    if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] === $userUID)
    {
        $_SESSION['user_account_types'] = getUserAccountTypes($userUID, $orgHandle);
    }
}

// ============================================================================
// 📋 Reference Table Functions
// ============================================================================

/**
 * Get all account types from the reference table.
 *
 * @param  bool  $activeOnly  If true, only return active types (default: true)
 * @return array               Array of account type records
 */
function getAllAccountTypes(bool $activeOnly = true): array
{
    if ($activeOnly)
    {
        $rows = dbSelect(
            "SELECT accountTypeUID, accountTypeID, accountTypeName, accountTypeDescription,
                    roleLevel, roleName, isSystemType, sortOrder, isActive,
                    createdAt, updatedAt
             FROM tblAccountTypes
             WHERE isActive = 1
             ORDER BY sortOrder ASC, accountTypeName ASC",
            '',
            []
        );
    }
    else
    {
        $rows = dbSelect(
            "SELECT accountTypeUID, accountTypeID, accountTypeName, accountTypeDescription,
                    roleLevel, roleName, isSystemType, sortOrder, isActive,
                    createdAt, updatedAt
             FROM tblAccountTypes
             ORDER BY sortOrder ASC, accountTypeName ASC",
            '',
            []
        );
    }

    // Return the rows found, or an empty list when there are none or the query failed.
    if ($rows)
    {
        return $rows;
    }
    else
    {
        return [];
    }
}

/**
 * Get a single account type by its slug ID.
 *
 * @param  string     $accountTypeID  The account type slug
 * @return array|null                  Account type record, or null if not found/inactive
 */
function getAccountType(string $accountTypeID): ?array
{
    $row = dbSelectOne(
        "SELECT accountTypeUID, accountTypeID, accountTypeName, accountTypeDescription,
                roleLevel, roleName, isSystemType, sortOrder, isActive,
                createdAt, updatedAt
         FROM tblAccountTypes
         WHERE accountTypeID = ? AND isActive = 1
         LIMIT 1",
        's',
        [$accountTypeID]
    );

    // No row, or a database failure, means the type is not available.
    if ($row === null || $row === false)
    {
        return null;
    }

    return $row;
}

// ============================================================================
// 🔍 Session Convenience Functions
// ============================================================================

/**
 * Check if the current session user has a specific account type.
 *
 * This is a fast check against the session-cached account types array,
 * avoiding a database query. The session is populated during login.
 *
 * @param  string $accountTypeID  The account type slug to check
 * @return bool
 */
function hasAccountTypeInSession(string $accountTypeID): bool
{
    // The account types saved in the session at sign-in, or an empty list when none were saved.
    if (isset($_SESSION['user_account_types'])) // The session holds a list.
    {
        $types = $_SESSION['user_account_types']; // Use it.
    }
    else // Nothing saved.
    {
        $types = []; // Start with an empty list.
    }

    // Look through the saved types for the one asked about.
    foreach ($types as $type)
    {
        if (isset($type['accountTypeID']) && $type['accountTypeID'] === $accountTypeID)
        {
            return true;
        }
    }

    return false;
}
