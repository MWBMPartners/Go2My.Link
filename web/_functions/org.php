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
 * 🏢 Go2My.Link — Organisation Management Functions
 * ============================================================================
 *
 * CRUD operations for organisations, member management, invitations,
 * custom domain verification, short domain management, and (#46) designating
 * a verified short domain's custom-domain LinksPage fallback.
 *
 * Dependencies: security.php (g2ml_generateToken, g2ml_sanitiseInput, g2ml_sanitiseOutput),
 *               db_query.php (dbSelect, dbSelectOne, dbInsert, dbUpdate, dbDelete),
 *               settings.php (getSetting),
 *               auth.php (getCurrentUser, hasMinimumRole),
 *               email.php (g2ml_sendEmail),
 *               activity_logger.php (logActivity)
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.7.0
 * @since      Phase 5 (custom-domain LinksPage designation added v1.2.0 / #46)
 *
 * 📖 References:
 *     - tblOrganisations schema: web/_sql/schema/012_core_organisations.sql
 *     - tblOrgInvitations schema: web/_sql/schema/014_org_invitations.sql
 *     - tblOrgShortDomains.linksPageUID: web/_sql/migrations/015_org_short_domain_linkspage.sql
 *     - DNS TXT records: https://www.php.net/manual/en/function.dns-get-record.php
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

// The addresses of our own sites on the copy that is running (#294).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'main_site_url.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_copy.php'; // A test copy's own values (#158).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // The server-log writer, used when a join fails (#379).

// ============================================================================
// 🔒 Permission Check
// ============================================================================

/**
 * Check if the current user can manage a given organisation.
 *
 * Returns true if the user is an Admin of the specified org or a GlobalAdmin.
 *
 * @param  string $orgHandle  Organisation handle to check against
 * @return bool
 */
function canManageOrg(string $orgHandle): bool
{
    $currentUser = getCurrentUser();

    // Nobody signed in cannot manage an organisation.
    if ($currentUser === null)
    {
        return false;
    }

    // GlobalAdmin can manage any org
    if (hasMinimumRole($currentUser['role'], 'GlobalAdmin'))
    {
        return true;
    }

    // Admin can manage their own org
    return $currentUser['orgHandle'] === $orgHandle
        && hasMinimumRole($currentUser['role'], 'Admin');
}

// ============================================================================
// 🚪 Access-Refused Block (dashboard organisation pages)
// ============================================================================

/**
 * Build the block a dashboard page shows when it refuses someone access.
 *
 * Two different people are refused by the same check, and they need
 * different words. Someone whose organisation handle is '[default]' (the
 * shared place every new account starts in) has not joined or created an
 * organisation yet, so they are told that and offered a button to create
 * one. Someone who does belong to an organisation, but is not allowed to
 * manage it, is told the page's own message. Any handle other than
 * '[default]', '' included, gets that "Access Denied" block.
 *
 * @param  string $orgHandle      The signed-in person's organisation handle.
 * @param  string $deniedMessage  What this page says to a refused member,
 *                                already translated. Escaped here.
 * @return string                 HTML to print.
 */
function g2ml_orgAccessDeniedHTML(string $orgHandle, string $deniedMessage): string
{
    if ($orgHandle === '[default]')
    {
        if (function_exists('__'))
        {
            $heading = __('access.not_in_org_heading');
        }
        else
        {
            $heading = 'You are not in an organisation yet';
        }

        // Use the translated words for the message when the translator is loaded, otherwise plain English.
        if (function_exists('__'))
        {
            $message = __('access.not_in_org_message');
        }
        else
        {
            $message = 'API keys, domains and members belong to an organisation. Create one to use this page.';
        }

        // Use the translated words for the button when the translator is loaded, otherwise plain English.
        if (function_exists('__'))
        {
            $buttonLabel = __('access.create_org_button');
        }
        else
        {
            $buttonLabel = 'Create an organisation';
        }

        // The colours, icon and link for the "no organisation yet" case.
        $alertClass = 'alert-warning';
        $iconClass  = 'fas fa-building';
        $buttonHref = '/org/create';
    }
    else
    {
        if (function_exists('__'))
        {
            $heading = __('access.denied_heading');
        }
        else
        {
            $heading = 'Access Denied';
        }

        // Show the page's own refusal message.
        $message = $deniedMessage;

        // Use the translated words for the button when the translator is loaded, otherwise plain English.
        if (function_exists('__'))
        {
            $buttonLabel = __('access.back_to_dashboard');
        }
        else
        {
            $buttonLabel = 'Back to Dashboard';
        }

        // The colours, icon and link for the refused-member case.
        $alertClass = 'alert-danger';
        $iconClass  = 'fas fa-lock';
        $buttonHref = '/';
    }

    return '<div class="container py-5">'
        . '<div class="alert ' . $alertClass . '" role="alert">'
        . '<h1 class="h3 alert-heading">'
        . '<i class="' . $iconClass . '" aria-hidden="true"></i> '
        . g2ml_sanitiseOutput($heading)
        . '</h1>'
        . '<p>' . g2ml_sanitiseOutput($message) . '</p>'
        . '<a href="' . $buttonHref . '" class="btn btn-primary">' . g2ml_sanitiseOutput($buttonLabel) . '</a>'
        . '</div>'
        . '</div>';
}

/**
 * Print the access-refused block and set the response status: 200 for a
 * person with no organisation yet, 403 Forbidden for anyone else.
 *
 * Each dashboard page that needs an organisation calls this and then
 * returns. The front controller runs each page into a buffer before any
 * HTML is sent, which is what lets this set the status code (#278).
 *
 * @param  string $orgHandle      The signed-in person's organisation handle.
 * @param  string $deniedMessage  The page's own refusal message, already
 *                                translated.
 * @return void
 */
function g2ml_renderOrgAccessDenied(string $orgHandle, string $deniedMessage): void
{
    // Having no organisation yet is an ordinary empty page with a next step,
    // so it answers 200; a 403 there showed as a red error in the browser
    // console for most new people (#294). A member who may not manage the
    // organisation is refused, with 403.
    if ($orgHandle === '[default]')
    {
        http_response_code(200);
    }
    else
    {
        http_response_code(403);
    }

    // Print the block that tells them why they were refused.
    echo g2ml_orgAccessDeniedHTML($orgHandle, $deniedMessage);
}

/**
 * Print the "Access Denied" block for a dashboard page that is not about an
 * organisation (for example one only GlobalAdmins may use), and mark the
 * response as 403 Forbidden.
 *
 * It is the same block, wording and "Back to Dashboard" button a refused
 * organisation member sees, shown inside the dashboard's normal page. Use it
 * instead of requireAuth() with a higher role: requireAuth()'s own refusal is
 * a bare page with no menu (#306). The page calls this and then returns.
 *
 * @param  string $deniedMessage  The page's own refusal message, already
 *                                translated. Escaped here.
 * @return void
 */
function g2ml_renderAccessDenied(string $deniedMessage): void
{
    http_response_code(403);

    // An empty handle is never '[default]', so this is the "Access Denied" block.
    echo g2ml_orgAccessDeniedHTML('', $deniedMessage);
}

// ============================================================================
// 🏢 Organisation CRUD
// ============================================================================

/**
 * The SQL test, used inside a WHERE, that an account is a global administrator
 * now: either it holds a 'global-admin' account type that is switched on, in
 * date and in the [default] organisation (as getEffectiveRole() counts it), or
 * it has no global-administrator account type row at all, switched on or off,
 * and its stored role says GlobalAdmin (a role set directly, #368 review).
 *
 * The stored role alone is not trusted when such a row exists (#376): a
 * revoked or expired 'global-admin' type leaves tblUsers.role saying
 * GlobalAdmin until the role is worked out again, and an organisation change
 * used to put that stale role back.
 *
 * It names the account three times, so it takes three '?' values, all the
 * account number, and expects tblUsers to be called `u`.
 *
 * @return string  A bracketed condition.
 */
function g2ml_orgGlobalAdminCondition(): string
{
    // A global-administrator type that counts now, as getEffectiveRole() counts it.
    $activeType = "EXISTS (SELECT 1 FROM `tblUserAccountTypes` `uat` JOIN `tblAccountTypes` `at` ON `at`.`accountTypeID` = `uat`.`accountTypeID` "
        . "WHERE `uat`.`userUID` = ? AND `at`.`roleName` = 'GlobalAdmin' AND `uat`.`orgHandle` = '[default]' AND `uat`.`isActive` = 1 "
        . "AND (`uat`.`expiresAt` IS NULL OR `uat`.`expiresAt` > NOW()) AND `at`.`isActive` = 1)";

    // No global-administrator type row of any kind.
    $noTypeRow = "NOT EXISTS (SELECT 1 FROM `tblUserAccountTypes` `uat2` JOIN `tblAccountTypes` `at2` ON `at2`.`accountTypeID` = `uat2`.`accountTypeID` "
        . "WHERE `uat2`.`userUID` = ? AND `at2`.`roleName` = 'GlobalAdmin')";

    // Either one, the second only with the stored role.
    return '(' . $activeType . ' OR (' . $noTypeRow . " AND `u`.`role` = 'GlobalAdmin' AND `u`.`userUID` = ?))";
}

/**
 * Whether an account is a global administrator now (#368 review, #376).
 *
 * A 'global-admin' account type that is switched on and in date always
 * counts. The stored role counts only for an account with no
 * global-administrator type row at all (one whose role was set directly), so
 * a revoked type is never brought back by a stale stored role. A database
 * fault answers false: a global administrator's role can be put back by hand,
 * but a wrong "yes" would hand out the highest role.
 *
 * @param  int $userUID  The account.
 * @return bool
 */
function g2ml_orgIsGlobalAdmin(int $userUID): bool
{
    // One question to the database (g2ml_orgGlobalAdminCondition()).
    $row = dbSelectOne(
        'SELECT COUNT(*) AS `found` FROM `tblUsers` `u` WHERE `u`.`userUID` = ? AND ' . g2ml_orgGlobalAdminCondition(),
        'iiii',
        [$userUID, $userUID, $userUID, $userUID]
    );

    // A global administrator only when the account was found and matched.
    return (is_array($row) && (int) $row['found'] === 1);
}

/**
 * The role to store when an organisation change gives an account an
 * organisation role. A global administrator's role is not an organisation
 * role, so joining, creating or leaving an organisation never lowers it
 * (#368 review: since #368 the role is read again on every request, so a
 * lowered role would take effect at once).
 *
 * @param  bool   $isGlobalAdmin  From g2ml_orgIsGlobalAdmin(), read before the change.
 * @param  string $orgRole        'Admin' or 'User'.
 * @return string
 */
function g2ml_orgRoleToStore(bool $isGlobalAdmin, string $orgRole): string
{
    // A global administrator stays one.
    if ($isGlobalAdmin)
    {
        return 'GlobalAdmin'; // Never lowered here.
    }

    // Anyone else gets the organisation role.
    return $orgRole;
}

/**
 * Put a global administrator's role back after the account-type changes of an
 * organisation change. Those changes work the role out again from the account
 * types (syncEffectiveRole()), which lowers a global administrator who holds
 * no 'global-admin' type row (for example one whose role was set directly).
 *
 * The flag read before the change is not enough on its own (#376): the
 * account is checked again inside the same UPDATE, so a 'global-admin' type
 * revoked in the meantime is never undone here. Because the account-type
 * changes may already have lowered the stored role, the check inside the
 * UPDATE trusts the earlier reading of the stored role only for an account
 * with no global-administrator type row at all.
 *
 * @param  int  $userUID        The account.
 * @param  bool $isGlobalAdmin  From g2ml_orgIsGlobalAdmin(), read before the change.
 * @return void
 */
function g2ml_orgKeepGlobalAdmin(int $userUID, bool $isGlobalAdmin): void
{
    // Nothing to keep.
    if (!$isGlobalAdmin)
    {
        return; // Done.
    }

    // Back to global administrator, only if something lowered it and the
    // account still counts as one: an active global-administrator type, or no
    // such type row at all (the earlier reading of its role stands).
    dbUpdate(
        "UPDATE `tblUsers` SET `role` = 'GlobalAdmin' WHERE `userUID` = ? AND `role` <> 'GlobalAdmin' AND ("
        . "EXISTS (SELECT 1 FROM `tblUserAccountTypes` `uat` JOIN `tblAccountTypes` `at` ON `at`.`accountTypeID` = `uat`.`accountTypeID` "
        . "WHERE `uat`.`userUID` = ? AND `at`.`roleName` = 'GlobalAdmin' AND `uat`.`orgHandle` = '[default]' AND `uat`.`isActive` = 1 "
        . "AND (`uat`.`expiresAt` IS NULL OR `uat`.`expiresAt` > NOW()) AND `at`.`isActive` = 1) "
        . "OR NOT EXISTS (SELECT 1 FROM `tblUserAccountTypes` `uat2` JOIN `tblAccountTypes` `at2` ON `at2`.`accountTypeID` = `uat2`.`accountTypeID` "
        . "WHERE `uat2`.`userUID` = ? AND `at2`.`roleName` = 'GlobalAdmin'))",
        'iii',
        [$userUID, $userUID, $userUID]
    );

    // The signed-in person's own session says what is stored now.
    if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] === $userUID)
    {
        // The stored role, read back, as it counts now (#382).
        $stored = dbSelectOne('SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? LIMIT 1', 'i', [$userUID]);

        // Only a role that was read is copied into the session.
        if (is_array($stored))
        {
            $_SESSION['user_role'] = (string) $stored['role']; // As stored.
        }
    }
}

/**
 * Create a new organisation.
 *
 * Validates the handle, creates the org record, and moves the creator
 * from the [default] org to the new org with Admin role.
 *
 * @param  string $name    Organisation display name
 * @param  string $handle  Organisation handle/slug (lowercase, alphanumeric + hyphens)
 * @param  array  $options Optional: orgURL, orgDescription
 * @return array  ['success' => bool, 'error' => string|null, 'orgHandle' => string|null]
 */
function createOrganisation(string $name, string $handle, array $options = []): array
{
    $currentUser = getCurrentUser();

    // Nobody signed in cannot create an organisation.
    if ($currentUser === null)
    {
        return ['success' => false, 'error' => 'You must be logged in to create an organisation.'];
    }

    // Must be in [default] org (not already in another org)
    if ($currentUser['orgHandle'] !== '[default]')
    {
        return ['success' => false, 'error' => 'You are already a member of an organisation.'];
    }

    // Check if org creation is allowed
    if ((int) getSetting('org.allow_creation', '1') !== 1)
    {
        return ['success' => false, 'error' => 'Organisation creation is currently disabled.'];
    }

    // Check email verification requirement
    if (isset($currentUser['emailVerified'])) // The user record says whether the address is verified.
    {
        $emailVerifiedRaw = $currentUser['emailVerified']; // Use it.
    }
    else // The record does not say.
    {
        $emailVerifiedRaw = 0; // Treat the address as not verified.
    }
    if ((int) getSetting('org.require_email_verified', '1') === 1 && (int) $emailVerifiedRaw !== 1)
    {
        return ['success' => false, 'error' => 'You must verify your email address before creating an organisation.'];
    }

    // Validate handle format
    $handleValidation = _g2ml_validateOrgHandle($handle);
    if ($handleValidation !== null)
    {
        return ['success' => false, 'error' => $handleValidation];
    }

    // Check handle uniqueness
    $existing = dbSelectOne(
        "SELECT orgHandle FROM tblOrganisations WHERE orgHandle = ? LIMIT 1",
        's',
        [$handle]
    );
    if ($existing !== null && $existing !== false)
    {
        return ['success' => false, 'error' => 'This handle is already taken. Please choose another.'];
    }

    // Create the organisation
    if (isset($options['orgURL'])) {
        $orgURL = g2ml_sanitiseURL($options['orgURL']);
    } else {
        $orgURL = null;
    }
    if (isset($options['orgDescription'])) // A description was given.
    {
        $orgDesc = $options['orgDescription']; // Use it.
    }
    else // No description given.
    {
        $orgDesc = null; // Store none.
    }

    // Store the address only when one is left after cleaning it; otherwise store nothing.
    if ($orgURL)
    {
        $orgURLForInsert = $orgURL;
    }
    else
    {
        $orgURLForInsert = null;
    }

    // Save the new organisation on the free plan, not verified and active.
    $insertResult = dbInsert(
        "INSERT INTO tblOrganisations (orgHandle, orgName, orgURL, orgDescription, tierID, isVerified, isActive)
         VALUES (?, ?, ?, ?, 'free', 0, 1)",
        'ssss',
        [$handle, $name, $orgURLForInsert, $orgDesc]
    );

    // Tell the caller the save failed, in words a person can read.
    if ($insertResult === false)
    {
        return ['success' => false, 'error' => g2ml_words('errors.org_create', 'Your organisation was not created. Please try again. If it keeps happening, contact us.')];
    }

    // Whether the creator is a global administrator, read before anything
    // changes: that role is never lowered here (#368 review).
    $creatorIsGlobalAdmin = g2ml_orgIsGlobalAdmin((int) $currentUser['userUID']);

    // Move creator to the new org and make them its Admin (a global
    // administrator keeps that role).
    $moveResult = dbUpdate(
        "UPDATE tblUsers SET orgHandle = ?, role = ? WHERE userUID = ?",
        'ssi',
        [$handle, g2ml_orgRoleToStore($creatorIsGlobalAdmin, 'Admin'), $currentUser['userUID']]
    );

    // Report that the organisation was created but its creator was not made its administrator.
    if ($moveResult === false)
    {
        return ['success' => false, 'error' => 'Organisation created but failed to assign you as admin.'];
    }

    // Update account types in junction table
    if (function_exists('revokeAccountType') && function_exists('assignAccountType'))
    {
        revokeAccountType($currentUser['userUID'], 'user', '[default]');
        assignAccountType($currentUser['userUID'], 'admin', $handle, $currentUser['userUID']);
    }

    // The account-type changes work the role out again; a global
    // administrator's role is put back if they lowered it.
    g2ml_orgKeepGlobalAdmin((int) $currentUser['userUID'], $creatorIsGlobalAdmin);

    // Update session data
    $_SESSION['user_org_handle'] = $handle;

    // The role as stored now, read after the keep step, so a global
    // administrator's session is not lowered to Admin (#376).
    $creatorRole = dbSelectOne('SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? LIMIT 1', 'i', [(int) $currentUser['userUID']]);

    // Read: as stored.
    if (is_array($creatorRole))
    {
        $_SESSION['user_role'] = (string) $creatorRole['role']; // Admin, or GlobalAdmin kept.
    }
    else
    {
        // Not read: the role written above.
        $_SESSION['user_role'] = g2ml_orgRoleToStore($creatorIsGlobalAdmin, 'Admin'); // The per-request check corrects it.
    }

    // Refresh the account types kept in the session when that function is loaded.
    if (function_exists('refreshSessionAccountTypes'))
    {
        refreshSessionAccountTypes($currentUser['userUID'], $handle);
    }

    // Write the creation to the activity log.
    logActivity('create_org', 'success', 201, [
        'userUID' => $currentUser['userUID'],
        'logData' => ['orgHandle' => $handle, 'orgName' => $name],
    ]);

    return ['success' => true, 'orgHandle' => $handle];
}

/**
 * Get organisation details with tier information.
 *
 * @param  string     $orgHandle
 * @return array|null  Org data array; null if not found or if it could not be
 *                     read (dbFailedReadCount() tells the two apart, #451)
 */
function getOrganisation(string $orgHandle): ?array
{
    $org = dbSelectOne(
        "SELECT o.*, t.tierName, t.maxLinks, t.maxCustomDomains, t.maxLinksPages
         FROM tblOrganisations o
         LEFT JOIN tblSubscriptionTiers t ON o.tierID = t.tierID
         WHERE o.orgHandle = ? AND o.isActive = 1
         LIMIT 1",
        's',
        [$orgHandle]
    );

    if (!is_array($org)) // Not found, or the read failed (#451).
    {
        return null; // Never false, which the return type refuses.
    }

    if (isset($org['tierName'])) // The organisation has a plan.
    {
        // A test copy's own plan values (#158). Only the plan's columns: the rest are the organisation's.
        $org = g2ml_testCopyOverlayRow('plan', (string) $org['tierID'], $org, ['tierName', 'maxLinks', 'maxCustomDomains', 'maxLinksPages']);
    }

    return $org; // As before.
}

/**
 * Say why a dashboard page could not load the organisation (#451).
 *
 * getOrganisation() answers null both when there is no such organisation and
 * when the database could not be read. The page tells the two apart with
 * dbFailedReadCount(), as the API's handler does.
 *
 * @param  bool $readFailed  True when a database read failed on the way.
 * @return void
 */
function g2ml_renderOrganisationUnavailable(bool $readFailed): void // Prints the alert.
{
    $key     = 'org.not_found'; // Its translation key.
    $message = 'Organisation not found.'; // There is no such organisation.

    if ($readFailed === true) // A fault, not a missing organisation.
    {
        http_response_code(503); // Temporary.
        $key     = 'org.unreadable'; // Its translation key.
        $message = 'The data could not be read just now. Please try again shortly.'; // Never says why.
    }

    if (function_exists('__')) // The translations are loaded.
    {
        $translated = __($key); // In the visitor's language.

        if ($translated !== '' && $translated !== $key) // A real translation, not the key handed back.
        {
            $message = $translated; // Use it; otherwise the English above stands.
        }
    }

    echo '<div class="container py-5"><div class="alert alert-danger" role="alert">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div></div>'; // Escaped.
}

/**
 * Update organisation details.
 *
 * @param  string $orgHandle
 * @param  array  $data  Associative array of fields to update
 * @return array  ['success' => bool, 'error' => string|null]
 */
function updateOrganisation(string $orgHandle, array $data): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to manage this organisation.'];
    }

    // The fields anyone who may manage the organisation can change (global administrators get more below), and who is signed in.
    $allowedFields = ['orgName', 'orgURL', 'orgDescription', 'orgFallbackURL'];
    $currentUser   = getCurrentUser();

    // GlobalAdmin can also edit admin-only fields
    if (hasMinimumRole($currentUser['role'], 'GlobalAdmin'))
    {
        $allowedFields = array_merge($allowedFields, ['tierID', 'isVerified', 'isActive', 'orgNotes']);
    }

    // Build the update from the fields given: the SQL pieces, their values and their types.
    $setClauses = [];
    $params     = [];
    $types      = '';

    // Go through the fields given and skip any that may not be changed.
    foreach ($data as $field => $value)
    {
        if (!in_array($field, $allowedFields, true))
        {
            continue;
        }

        // URL fields need sanitisation
        if (in_array($field, ['orgURL', 'orgFallbackURL'], true) && $value !== null && $value !== '')
        {
            $value = g2ml_sanitiseURL($value);
            if ($value === false)
            {
                return ['success' => false, 'error' => "Invalid URL provided for {$field}."];
            }
        }

        // Add the field to the update, as a whole number when it is one and as text otherwise.
        $setClauses[] = "`{$field}` = ?";
        $params[]     = $value;
        if (is_int($value)) {
            $types .= 'i';
        } else {
            $types .= 's';
        }
    }

    // Refuse when none of the fields given may be changed.
    if (empty($setClauses))
    {
        return ['success' => false, 'error' => 'No valid fields to update.'];
    }

    // Add the organisation handle, which picks the row to change.
    $params[] = $orgHandle;
    $types   .= 's';

    // Save the changes.
    $result = dbUpdate(
        "UPDATE tblOrganisations SET " . implode(', ', $setClauses) . " WHERE orgHandle = ?",
        $types,
        $params
    );

    // Tell the caller the save failed, in words a person can read.
    if ($result === false)
    {
        return ['success' => false, 'error' => g2ml_words('errors.org_update', 'Your changes to the organisation were not saved. Please try again. If it keeps happening, contact us.')];
    }

    // Write the change to the activity log.
    logActivity('update_org', 'success', 200, [
        'userUID' => $currentUser['userUID'],
        'logData' => ['orgHandle' => $orgHandle, 'fields' => array_keys($data)],
    ]);

    // A tierID change must never leave a stale entitlement decision cached for
    // the REST of this request (e.g. a GlobalAdmin reassigning a tier and then
    // immediately creating a link for that org) — see entitlements.php (#146).
    if (array_key_exists('tierID', $data) && function_exists('g2ml_clearOrgTierCache'))
    {
        g2ml_clearOrgTierCache($orgHandle);
    }

    return ['success' => true];
}

// ============================================================================
// 👥 Member Management
// ============================================================================

/**
 * Get all members of an organisation.
 *
 * @param  string $orgHandle
 * @return array  Array of user rows
 */
function getOrgMembers(string $orgHandle): array
{
    $rows = dbSelect(
        // The role shown, and used to decide which controls appear, is the one that counts now (#382).
        'SELECT `u`.`userUID`, `u`.`username`, `u`.`email`, `u`.`firstName`, `u`.`lastName`, `u`.`displayName`,
                ' . g2ml_effectiveRoleSQL('u') . ' AS `role`, `u`.`lastLoginAt`, `u`.`createdAt`, `u`.`isActive`, `u`.`isSuspended`
         FROM `tblUsers` AS `u`
         WHERE `u`.`orgHandle` = ? AND `u`.`orgHandle` != \'[default]\'
         ORDER BY `u`.`role` DESC, `u`.`displayName` ASC',
        's',
        [$orgHandle]
    );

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
 * Count active members in an organisation.
 *
 * @param  string $orgHandle
 * @return int
 */
function getOrgMemberCount(string $orgHandle): int
{
    $row = dbSelectOne(
        "SELECT COUNT(*) AS cnt FROM tblUsers WHERE orgHandle = ? AND isActive = 1",
        's',
        [$orgHandle]
    );

    if (isset($row['cnt'])) // The count came back.
    {
        $memberCountRaw = $row['cnt']; // Use it.
    }
    else // No row, or the query failed.
    {
        $memberCountRaw = 0; // Count none.
    }
    return (int) $memberCountRaw; // The count as a whole number.
}

/**
 * Remove a member from an organisation (move back to [default], set role to User).
 *
 * @param  string $orgHandle
 * @param  int    $userUID
 * @return array  ['success' => bool, 'error' => string|null]
 */
function removeMember(string $orgHandle, int $userUID): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to manage this organisation.'];
    }

    // Find who is signed in.
    $currentUser = getCurrentUser();

    // Can't remove yourself
    if ($currentUser['userUID'] === $userUID)
    {
        return ['success' => false, 'error' => 'You cannot remove yourself from the organisation.'];
    }

    // Verify user is actually in this org
    $member = dbSelectOne(
        // The role that counts now: an expired grant protects nobody (#382).
        'SELECT `u`.`userUID`, ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? AND `u`.`orgHandle` = ? LIMIT 1',
        'is',
        [$userUID, $orgHandle]
    );

    // Refuse when no such person belongs to this organisation, or the lookup failed.
    if ($member === null || $member === false)
    {
        return ['success' => false, 'error' => 'User is not a member of this organisation.'];
    }

    // Non-GlobalAdmin can't remove other Admins
    if (!hasMinimumRole($currentUser['role'], 'GlobalAdmin') && $member['role'] === 'Admin')
    {
        return ['success' => false, 'error' => 'Only a GlobalAdmin can remove other administrators.'];
    }

    // A global administrator removed from an organisation stays a global
    // administrator (#368 review).
    $memberIsGlobalAdmin = g2ml_orgIsGlobalAdmin($userUID);

    // Only a global administrator may remove a global administrator from an
    // organisation (#376): an organisation administrator could otherwise move
    // staff out of the organisation they are working in. Either the stored
    // role or the account types saying so is enough to refuse.
    if (!hasMinimumRole($currentUser['role'], 'GlobalAdmin') && ($member['role'] === 'GlobalAdmin' || $memberIsGlobalAdmin))
    {
        return ['success' => false, 'error' => g2ml_words('org.members_error_remove_global_admin', 'A global administrator can only be removed from an organisation by another global administrator.')];
    }

    // Move the member back to the default organisation, keeping a global administrator's role.
    $result = dbUpdate(
        "UPDATE tblUsers SET orgHandle = '[default]', role = ? WHERE userUID = ? AND orgHandle = ?",
        'sis',
        [g2ml_orgRoleToStore($memberIsGlobalAdmin, 'User'), $userUID, $orgHandle]
    );

    // Tell the caller the removal failed, in words a person can read.
    if ($result === false)
    {
        return ['success' => false, 'error' => g2ml_words('errors.member_remove', 'The member was not removed. Please try again. If it keeps happening, contact us.')];
    }

    // Deactivate all account types in the old org and assign base 'user' in [default]
    if (function_exists('assignAccountType'))
    {
        dbUpdate(
            "UPDATE tblUserAccountTypes SET isActive = 0 WHERE userUID = ? AND orgHandle = ?",
            'is',
            [$userUID, $orgHandle]
        );
        assignAccountType($userUID, 'user', '[default]');
    }

    // Put a global administrator's role back if the account types lowered it.
    g2ml_orgKeepGlobalAdmin($userUID, $memberIsGlobalAdmin);

    // Write the removal to the activity log.
    logActivity('remove_org_member', 'success', 200, [
        'userUID' => $currentUser['userUID'],
        'logData' => ['orgHandle' => $orgHandle, 'removedUserUID' => $userUID],
    ]);

    return ['success' => true];
}

/**
 * Change a member's role within an organisation.
 *
 * @param  string $orgHandle
 * @param  int    $userUID
 * @param  string $newRole   'User' or 'Admin'
 * @return array  ['success' => bool, 'error' => string|null]
 */
function changeMemberRole(string $orgHandle, int $userUID, string $newRole): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to manage this organisation.'];
    }

    // Refuse any role other than User or Admin.
    if (!in_array($newRole, ['User', 'Admin'], true))
    {
        return ['success' => false, 'error' => 'Invalid role. Must be User or Admin.'];
    }

    // Find who is signed in.
    $currentUser = getCurrentUser();

    // Can't change own role (prevents admin lockout)
    if ($currentUser['userUID'] === $userUID)
    {
        return ['success' => false, 'error' => 'You cannot change your own role.'];
    }

    // Verify user is in this org
    $member = dbSelectOne(
        // The role that counts now: an expired grant protects nobody (#382).
        'SELECT `u`.`userUID`, ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? AND `u`.`orgHandle` = ? LIMIT 1',
        'is',
        [$userUID, $orgHandle]
    );

    // Refuse when no such person belongs to this organisation, or the lookup failed.
    if ($member === null || $member === false)
    {
        return ['success' => false, 'error' => 'User is not a member of this organisation.'];
    }

    // A global administrator's role is not an organisation role: it comes from
    // the 'global-admin' account type, and changing it here would only leave
    // tblUsers saying something else (#328).
    $isGlobalAdministrator = ($member['role'] === 'GlobalAdmin');

    // When the stored role is not GlobalAdmin, ask the account types as well.
    if (!$isGlobalAdministrator && function_exists('getEffectiveRole'))
    {
        $isGlobalAdministrator = (getEffectiveRole($userUID) === 'GlobalAdmin');
    }

    // Refuse to change a global administrator's role, using the translated words when the translator is loaded.
    if ($isGlobalAdministrator)
    {
        if (function_exists('__'))
        {
            return ['success' => false, 'error' => __('org.members_error_global_admin_role')];
        }

        // Plain English for the same refusal.
        return ['success' => false, 'error' => 'A global administrator\'s role cannot be changed here.'];
    }

    // Whether the account type functions are all loaded, so account types can be used.
    $usesAccountTypes = function_exists('assignAccountType')
        && function_exists('revokeAccountType')
        && function_exists('syncEffectiveRole');

    // The account type the member holds now, taken from the role stored for them.
    if ($member['role'] === 'Admin')
    {
        $oldTypeID = 'admin';
    }
    else
    {
        $oldTypeID = 'user';
    }

    // The account type that goes with the new role.
    if ($newRole === 'Admin')
    {
        $newTypeID = 'admin';
    }
    else
    {
        $newTypeID = 'user';
    }

    // The new type is given BEFORE the old one is taken away, and nothing else
    // changes unless it was given. The other way round, a member holding only
    // one type could not have it revoked ("a user must always have at least
    // one"), and the role was then worked out from the old type again, so a
    // demotion silently undid itself (#328, D-033).
    if ($usesAccountTypes)
    {
        $assigned = assignAccountType($userUID, $newTypeID, $orgHandle, $currentUser['userUID']);

        if (!$assigned['success'])
        {
            if (isset($assigned['error'])) // The giving of the type said what went wrong.
            {
                $roleChangeError = $assigned['error']; // Pass that message on.
            }
            else // No message given.
            {
                $roleChangeError = g2ml_words('errors.member_role', 'The member\'s role was not changed. Please try again. If it keeps happening, contact us.'); // Use the standard words.
            }
            return ['success' => false, 'error' => $roleChangeError]; // Report the failure.
        }
    }

    // Save the new role.
    $result = dbUpdate(
        "UPDATE tblUsers SET role = ? WHERE userUID = ? AND orgHandle = ?",
        'sis',
        [$newRole, $userUID, $orgHandle]
    );

    // Tell the caller the change failed, in words a person can read.
    if ($result === false)
    {
        return ['success' => false, 'error' => g2ml_words('errors.member_role', 'The member\'s role was not changed. Please try again. If it keeps happening, contact us.')];
    }

    if ($usesAccountTypes)
    {
        if ($oldTypeID !== $newTypeID)
        {
            // A refusal here ("not found" is normal for a member who never had
            // the type) is judged by the role that results, checked below.
            revokeAccountType($userUID, $oldTypeID, $orgHandle);
        }

        // Always work the role out again: assigning a type the member already
        // holds does not, and revoking one can fail.
        syncEffectiveRole($userUID);

        // Read the role back, to check that it is now the one asked for.
        $after = dbSelectOne(
            'SELECT `role` FROM `tblUsers` WHERE `userUID` = ? LIMIT 1',
            'i',
            [$userUID]
        );

        // When the role did not become the one asked for, refuse and say why.
        if (!is_array($after) || $after['role'] !== $newRole)
        {
            if (function_exists('__'))
            {
                return ['success' => false, 'error' => __('org.members_error_role_unchanged')];
            }

            // Plain English for the same refusal.
            return ['success' => false, 'error' => 'The role was not changed: this person may still hold another account type that gives them a different role.'];
        }
    }

    // Write the role change to the activity log.
    logActivity('change_org_member_role', 'success', 200, [
        'userUID' => $currentUser['userUID'],
        'logData' => ['orgHandle' => $orgHandle, 'targetUserUID' => $userUID, 'newRole' => $newRole],
    ]);

    return ['success' => true];
}

// ============================================================================
// 📧 Invitations
// ============================================================================

/**
 * The most invitations that may be sent (#466): setting name => the number used
 * when the setting is missing, blank or not a whole number of 0 or more. Only 0
 * switches that one limit off. Seed 146 types these settings 'string', not
 * 'integer', on purpose: getSetting() turns a bad 'integer' value into 0, which
 * would switch the limit off.
 */
const G2ML_INVITATION_LIMIT_DEFAULTS = [
    'org.invitations_per_hour'              => 20, // One organisation, any 60 minutes.
    'org.invitations_per_day'               => 50, // One organisation, any 24 hours.
    'org.invitations_per_person_per_hour'   => 20, // One person, any 60 minutes, whatever the organisation.
    'org.invitations_per_person_per_day'    => 50, // One person, any 24 hours.
];

/**
 * How long a request waits for another one that is inviting, in seconds.
 */
const G2ML_INVITATION_LOCK_WAIT_SECONDS = 5;

/**
 * The database lock's name, worked out from one bound value. It includes the
 * database's name because lock names are shared by the whole server, and it is
 * hashed to stay within 64 characters.
 */
const G2ML_INVITATION_LOCK_NAME_SQL = "CONCAT('g2ml_invite_', LEFT(SHA2(CONCAT(DATABASE(), '|', ?), 256), 40))";

/**
 * Hold the organisation and the person while their invitations are counted and
 * one is written, so that several requests at once cannot all pass the count.
 * The organisation is always taken first, then the person.
 *
 * @param  string $orgHandle
 * @param  int    $userUID
 * @return array<int, string>|null  The locks held, or null when one could not be had (nothing is left held).
 */
function g2ml_invitationLock(string $orgHandle, int $userUID): ?array
{
    $held = []; // Nothing yet.

    foreach (['org|' . strtolower($orgHandle), 'user|' . $userUID] as $scope) // In this order.
    {
        $row = dbSelectOne('SELECT GET_LOCK(' . G2ML_INVITATION_LOCK_NAME_SQL . ', ?) AS `gotLock`', 'si', [$scope, G2ML_INVITATION_LOCK_WAIT_SECONDS]); // Wait our turn.

        if (!is_array($row) || (int) $row['gotLock'] !== 1) // Busy, or the query failed.
        {
            g2ml_serverLog('[Go2My.Link] WARNING: invitations: no lock for organisation ' . $orgHandle . ', so none was sent.'); // For the operator.
            g2ml_invitationUnlock($held); // Let go of any already taken.

            return null; // Not held.
        }

        $held[] = $scope; // Ours.
    }

    return $held; // Both.
}

/**
 * Let go of the locks g2ml_invitationLock() took.
 *
 * @param  array<int, string> $held
 * @return void
 */
function g2ml_invitationUnlock(array $held): void
{
    foreach ($held as $scope) // Each.
    {
        dbSelectOne('SELECT RELEASE_LOCK(' . G2ML_INVITATION_LOCK_NAME_SQL . ') AS `released`', 's', [$scope]); // Let go.
    }
}

/**
 * Why one more invitation may not be sent, or null when it may (#466). Counts
 * the rows in tblOrgInvitations made in the last hour and the last 24 hours, in
 * EVERY state, so cancelling an invitation does not give its place back. Rows
 * are only counted, never changed. When a count cannot be read nothing is sent,
 * because an invitation is e-mail to an address somebody typed.
 *
 * Call it between g2ml_invitationLock() and the insert.
 *
 * @param  string $orgHandle
 * @param  int    $userUID    Who is inviting.
 * @return string|null        The words for the person.
 */
function g2ml_invitationLimitRefusal(string $orgHandle, int $userUID): ?string
{
    // Setting, column counted, its value, its type, hours back, words' key, fallback words.
    $checks = [
        ['org.invitations_per_hour', 'orgHandle', $orgHandle, 's', 1, 'org.invite_limit_hour', 'Your organisation has sent as many invitations as it may in one hour ({limit}, counting cancelled ones). Please try again later.'],
        ['org.invitations_per_day', 'orgHandle', $orgHandle, 's', 24, 'org.invite_limit_day', 'Your organisation has sent as many invitations as it may in 24 hours ({limit}, counting cancelled ones). Please try again later.'],
        ['org.invitations_per_person_per_hour', 'invitedByUserUID', $userUID, 'i', 1, 'org.invite_limit_person_hour', 'You have sent as many invitations as you may in one hour ({limit}, counting cancelled ones). Please try again later.'],
        ['org.invitations_per_person_per_day', 'invitedByUserUID', $userUID, 'i', 24, 'org.invite_limit_person_day', 'You have sent as many invitations as you may in 24 hours ({limit}, counting cancelled ones). Please try again later.'],
    ];

    foreach ($checks as [$setting, $column, $value, $type, $hours, $key, $words]) // Each limit.
    {
        $limit = trim((string) getSetting($setting, (string) G2ML_INVITATION_LIMIT_DEFAULTS[$setting])); // The number asked for.

        if (!ctype_digit($limit)) // Not a whole number of 0 or more.
        {
            $limit = (string) G2ML_INVITATION_LIMIT_DEFAULTS[$setting]; // The built-in one.
        }

        if ((int) $limit === 0) // Switched off.
        {
            continue; // Nothing to count.
        }

        // $column is one of the two names written above, never anything typed.
        $row = dbSelectOne(
            'SELECT COUNT(*) AS `total` FROM `tblOrgInvitations` WHERE `' . $column . '` = ? AND `createdAt` > DATE_SUB(NOW(), INTERVAL ? HOUR)',
            $type . 'i',
            [$value, $hours]
        );

        if (!is_array($row)) // Could not be counted.
        {
            return g2ml_words('org.invite_limit_unchecked', 'We could not check how many invitations have been sent, so none was sent. Please try again shortly.');
        }

        if ((int) $row['total'] >= (int) $limit) // Full.
        {
            return g2ml_words($key, $words, ['limit' => (string) (int) $limit]); // Say which.
        }
    }

    return null; // Room for one more.
}

/**
 * Invite a user to join an organisation.
 *
 * Generates a tokenised invitation, stores the SHA-256 hash, and sends
 * an email with the accept link. How many may be sent in an hour and in a day
 * is limited for the organisation and for the person (#466).
 *
 * @param  string $orgHandle
 * @param  string $email     Invitee email address
 * @param  string $role      Role to assign on acceptance ('User' or 'Admin')
 * @return array  ['success' => bool, 'error' => string|null]
 */
function inviteMember(string $orgHandle, string $email, string $role = 'User'): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to invite members.'];
    }

    // Refuse any role other than User or Admin.
    if (!in_array($role, ['User', 'Admin'], true))
    {
        return ['success' => false, 'error' => 'Invalid role. Must be User or Admin.'];
    }

    // Tidy the address: lower case with the spaces trimmed off.
    $email = strtolower(trim($email));

    // Refuse an address that is not a valid e-mail address.
    if (!filter_var($email, FILTER_VALIDATE_EMAIL))
    {
        return ['success' => false, 'error' => 'Invalid email address.'];
    }

    // Check if user is already in this org
    $existingMember = dbSelectOne(
        "SELECT userUID FROM tblUsers WHERE email = ? AND orgHandle = ? LIMIT 1",
        'ss',
        [$email, $orgHandle]
    );

    // Refuse when someone with this address already belongs to the organisation.
    if ($existingMember !== null && $existingMember !== false)
    {
        return ['success' => false, 'error' => 'This user is already a member of your organisation.'];
    }

    // Check for existing pending invitation
    $existingInvite = dbSelectOne(
        "SELECT invitationUID FROM tblOrgInvitations
         WHERE orgHandle = ? AND email = ? AND status = 'pending' AND expiresAt > NOW()
         LIMIT 1",
        'ss',
        [$orgHandle, $email]
    );

    // Refuse when a pending invitation (one that has not expired) for this address already exists.
    if ($existingInvite !== null && $existingInvite !== false)
    {
        return ['success' => false, 'error' => 'A pending invitation already exists for this email address.'];
    }

    // Check max pending invitations
    $maxPending = (int) getSetting('org.max_pending_invitations', '50');
    $pendingCount = dbSelectOne(
        "SELECT COUNT(*) AS cnt FROM tblOrgInvitations
         WHERE orgHandle = ? AND status = 'pending' AND expiresAt > NOW()",
        's',
        [$orgHandle]
    );

    if (isset($pendingCount['cnt'])) // The count came back.
    {
        $pendingCountRaw = $pendingCount['cnt']; // Use it.
    }
    else // No row, or the query failed.
    {
        $pendingCountRaw = 0; // Count none.
    }
    if ((int) $pendingCountRaw >= $maxPending)
    {
        return ['success' => false, 'error' => 'Maximum number of pending invitations reached.'];
    }

    // Generate invitation token
    $token     = g2ml_generateToken(32);
    $tokenHash = hash('sha256', $token);
    $expiry    = date('Y-m-d H:i:s', time() + (int) getSetting('org.invitation_expiry', 604800));

    // Find who is signed in, to record as the inviter.
    $currentUser = getCurrentUser();

    // Hold the organisation and the person while the count and the new row are made (#466).
    $inviteLocks = g2ml_invitationLock($orgHandle, (int) $currentUser['userUID']);

    if ($inviteLocks === null) // Somebody else is inviting.
    {
        return ['success' => false, 'error' => g2ml_words('org.invite_limit_unchecked', 'We could not check how many invitations have been sent, so none was sent. Please try again shortly.')];
    }

    // Too many in the last hour or day, cancelled ones included (#466).
    $limitRefusal = g2ml_invitationLimitRefusal($orgHandle, (int) $currentUser['userUID']);

    if ($limitRefusal !== null)
    {
        g2ml_invitationUnlock($inviteLocks); // Let go.

        // Recorded, so that somebody pressing against the limit can be seen.
        logActivity('invite_org_member', 'refused', 429, [
            'userUID' => $currentUser['userUID'],
            'logData' => ['orgHandle' => $orgHandle, 'reason' => 'limit'],
        ]);

        // Refused: no row is written and nothing is sent.
        return ['success' => false, 'error' => $limitRefusal];
    }

    // Expire any previous pending invitations for this email+org
    dbUpdate(
        "UPDATE tblOrgInvitations SET status = 'expired'
         WHERE orgHandle = ? AND email = ? AND status = 'pending'",
        'ss',
        [$orgHandle, $email]
    );

    // Create invitation record
    $insertResult = dbInsert(
        "INSERT INTO tblOrgInvitations (orgHandle, email, role, invitationToken, invitedByUserUID, expiresAt)
         VALUES (?, ?, ?, ?, ?, ?)",
        'ssssss',
        [$orgHandle, $email, $role, $tokenHash, $currentUser['userUID'], $expiry]
    );

    // The row is written (or was not): let the next request count.
    g2ml_invitationUnlock($inviteLocks);

    // Tell the caller the invitation was not created, in words a person can read.
    if ($insertResult === false)
    {
        return ['success' => false, 'error' => g2ml_words('errors.invitation_create', 'The invitation was not created or sent. Please try again. If it keeps happening, contact us.')];
    }

    // Get org name for email
    $org = getOrganisation($orgHandle);
    if (isset($org['orgName'])) // The organisation has a name.
    {
        $orgName = $org['orgName']; // Use it.
    }
    else // Not found, or no name.
    {
        $orgName = $orgHandle; // Use its handle instead.
    }

    // Send invitation email
    // A test copy sends the live address: its gate would stop an invitee who is
    // not yet named for it, and the invitation is in the shared database, so
    // the live site accepts it (#368 review; main_site_url.php).
    $acceptURL = g2ml_accountLinkURL('/invite?token=' . urlencode($token));
    $subject   = str_replace('{orgName}', $orgName, getSetting(
        'org.invitation_email_subject',
        "You've been invited to join {orgName} on Go2My.Link"
    ));

    if (isset($currentUser['displayName'])) // The inviter has a display name.
    {
        $inviterName = $currentUser['displayName']; // Use it.
    }
    else // No display name.
    {
        $inviterName = $currentUser['firstName'] . ' ' . $currentUser['lastName']; // Use first and last name.
    }
    if (isset($currentUser['email'])) // The inviter has an e-mail address.
    {
        $inviterEmail = $currentUser['email']; // Use it.
    }
    else // No address stored.
    {
        $inviterEmail = ''; // Use empty text.
    }
    g2ml_sendEmail($email, $subject, 'org_invitation', [ // Send the invitation.
        'orgName'      => $orgName,
        'inviterName'  => $inviterName,
        'inviterEmail' => $inviterEmail,
        'role'         => $role,
        'acceptURL'    => $acceptURL,
        'expiryDays'   => round((int) getSetting('org.invitation_expiry', 604800) / 86400),
    ]);

    // Write the invitation to the activity log.
    logActivity('invite_org_member', 'success', 201, [
        'userUID' => $currentUser['userUID'],
        'logData' => ['orgHandle' => $orgHandle, 'email' => $email, 'role' => $role],
    ]);

    return ['success' => true];
}

/**
 * Say whether tblOrganisations has lastJoinedAt (migration 059, #379), the
 * time somebody last joined the organisation through an invitation. Asked
 * afresh each time.
 *
 * @param  mysqli $db
 * @return bool  False also when the question cannot be asked.
 */
function g2ml_orgLastJoinedColumnExists(mysqli $db): bool
{
    // A fault answers "no"; joining still works without the column.
    try
    {
        // The database's own list of columns.
        $result = $db->query(
            "SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS`
             WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrganisations' AND `COLUMN_NAME` = 'lastJoinedAt'"
        );
    }
    catch (\Throwable $e)
    {
        // Cannot tell.
        return false;
    }

    // One row when it is there.
    return (($result instanceof mysqli_result) && $result->num_rows === 1);
}

/**
 * Run one prepared statement for joining an organisation, and THROW on any
 * failure (#379): the usual helpers return false and carry on, which inside a
 * transaction could leave half a join. The error number is kept, so a
 * deadlock (1213) or a lock wait that ran out (1205) can be told apart.
 *
 * @param  mysqli            $db
 * @param  string            $sql     Fixed SQL with ? placeholders.
 * @param  string            $types   One letter per value.
 * @param  array<int, mixed> $params  The values.
 * @return mysqli_stmt                The executed statement (the caller closes it).
 */
function g2ml_orgJoinRun(mysqli $db, string $sql, string $types, array $params): mysqli_stmt
{
    // Prepared.
    $statement = $db->prepare($sql);

    // Refused.
    if ($statement === false)
    {
        // With the database's own number.
        throw new mysqli_sql_exception($db->error, $db->errno);
    }

    // The values, when there are any.
    if ($types !== '')
    {
        // Bound in order.
        $statement->bind_param($types, ...$params);
    }

    // Run; a failure is thrown with its number.
    if ($statement->execute() === false)
    {
        // The statement's own number.
        $errno = $statement->errno;
        // Its words.
        $error = $statement->error;
        // Released.
        $statement->close();
        // Thrown.
        throw new mysqli_sql_exception($error, $errno);
    }

    // Hand it back.
    return $statement;
}

/**
 * Accept an organisation invitation.
 *
 * Validates the token, moves the user to the org, and updates the invitation
 * status (#379). The join itself is all or nothing, in one transaction whose
 * every statement stops it on failure (g2ml_orgJoinRun()):
 *
 *   1. the organisation's row is locked and must not have been removed
 *      (removedAt);
 *   2. the invitation's row is locked and must still be pending and in date;
 *   3. the account is moved, only from the shared '[default]' organisation
 *      (exactly one row must change);
 *   4. the invitation is marked accepted (exactly one row must change);
 *   5. the time of the join is stamped on the organisation (lastJoinedAt, once
 *      migration 059 has run), so that a "remove" answer given by a person who
 *      has since left it is not carried out after anybody else has been in it
 *      (owner decision D-115).
 *
 * An organisation being removed locks its own row first too
 * (g2ml_organisationHasNoActiveMember() in data_rights.php), so a join either
 * finishes before the removal's checks, which then see it, or waits and is
 * refused because the organisation is marked removed and the invitation
 * cancelled. A deadlock is tried again, up to three times in all; a lock wait
 * that runs out, or any other fault, changes nothing and the person is asked
 * to try again.
 *
 * The account-type rows and a global administrator's role are brought in line
 * after the join is saved, as before: those helpers fail in ordinary cases
 * (for example when the default type is an account's only one) and do not stop
 * on a fault, so they cannot take part in an all-or-nothing transaction. A
 * failure there is written to the error log; the join itself stands.
 *
 * @param  string $token  Plaintext token from email link
 * @return array  ['success' => bool, 'error' => string|null, 'orgHandle' => string|null]
 */
function acceptInvitation(string $token): array
{
    $currentUser = getCurrentUser();

    // Nobody signed in cannot accept an invitation.
    if ($currentUser === null)
    {
        return ['success' => false, 'error' => 'You must be logged in to accept an invitation.'];
    }

    // User must be in [default] org
    if ($currentUser['orgHandle'] !== '[default]')
    {
        return ['success' => false, 'error' => 'You are already a member of another organisation. You must leave your current organisation first.'];
    }

    $tokenHash = hash('sha256', $token);
    // The words for an invitation that cannot be used.
    $invalidError = 'This invitation is invalid, has expired, or has already been used.';
    // The words for a join that did not happen: they ask the person to try again.
    $joinError = g2ml_words('errors.org_join', 'You have not joined the organisation. Please try again. If it keeps happening, contact us.');

    // Look up invitation (read again under lock below).
    $invitation = dbSelectOne(
        "SELECT i.*, o.orgName
         FROM tblOrgInvitations i
         JOIN tblOrganisations o ON i.orgHandle = o.orgHandle
         WHERE i.invitationToken = ? AND i.status = 'pending' AND i.expiresAt > NOW()
         LIMIT 1",
        's',
        [$tokenHash]
    );

    // Refuse when no pending invitation (one that has not expired) matches this token.
    if ($invitation === null || $invitation === false)
    {
        return ['success' => false, 'error' => $invalidError];
    }

    // Check email matches
    if (strtolower($currentUser['email']) !== strtolower($invitation['email']))
    {
        return ['success' => false, 'error' => 'This invitation was sent to a different email address.'];
    }

    // Whether the invitee is a global administrator, read before anything
    // changes: that role is never lowered by joining (#368 review).
    $inviteeIsGlobalAdmin = g2ml_orgIsGlobalAdmin((int) $currentUser['userUID']);

    // The role to store: the invitation's, unless a global administrator.
    $storedRole = g2ml_orgRoleToStore($inviteeIsGlobalAdmin, (string) $invitation['role']);

    // The connection the transaction runs on.
    $db = getDB();

    // No database.
    if ($db === null)
    {
        // Nothing changed.
        return ['success' => false, 'error' => $joinError];
    }

    // Whether the join stamp column exists, asked before the transaction.
    $stampJoin = g2ml_orgLastJoinedColumnExists($db);
    // The outcome of the transaction: '' until it is known.
    $joinOutcome = '';

    // Up to three tries, only a deadlock is tried again.
    for ($attempt = 1; $attempt <= 3 && $joinOutcome === ''; $attempt++)
    {
        // Every step, or none.
        try
        {
            // Start.
            $db->begin_transaction();

            // 1. The organisation first, locked, and not removed.
            $statement = g2ml_orgJoinRun($db, "SELECT `orgHandle` FROM `tblOrganisations` WHERE `orgHandle` = ? AND `removedAt` IS NULL FOR UPDATE", 's', [(string) $invitation['orgHandle']]);
            // Whether it is there.
            $organisationFound = ($statement->get_result()->num_rows === 1);
            // Released.
            $statement->close();

            // Removed, or gone.
            if (!$organisationFound)
            {
                // Undo the locks.
                $db->rollback();
                // The invitation cannot be used.
                $joinOutcome = 'invalid';
                // Stop here.
                break;
            }

            // 2. The invitation again, locked: still pending and in date.
            $statement = g2ml_orgJoinRun(
                $db,
                "SELECT `invitationUID` FROM `tblOrgInvitations` WHERE `invitationUID` = ? AND `status` = 'pending' AND `expiresAt` > NOW() FOR UPDATE",
                'i',
                [(int) $invitation['invitationUID']]
            );
            // Whether it is still usable.
            $invitationFound = ($statement->get_result()->num_rows === 1);
            // Released.
            $statement->close();

            // Used, cancelled or run out meanwhile.
            if (!$invitationFound)
            {
                // Undo the locks.
                $db->rollback();
                // Cannot be used.
                $joinOutcome = 'invalid';
                // Stop here.
                break;
            }

            // 3. The account moves, only from the shared organisation.
            $statement = g2ml_orgJoinRun(
                $db,
                "UPDATE `tblUsers` SET `orgHandle` = ?, `role` = ? WHERE `userUID` = ? AND `orgHandle` = '[default]'",
                'ssi',
                [(string) $invitation['orgHandle'], $storedRole, (int) $currentUser['userUID']]
            );
            // Exactly one account.
            $moved = ($statement->affected_rows === 1);
            // Released.
            $statement->close();

            // Not moved (no longer in the shared organisation).
            if (!$moved)
            {
                // Nothing changes.
                $db->rollback();
                // Not joined.
                $joinOutcome = 'failed';
                // Stop here.
                break;
            }

            // 4. The invitation is used.
            $statement = g2ml_orgJoinRun($db, "UPDATE `tblOrgInvitations` SET `status` = 'accepted', `acceptedAt` = NOW() WHERE `invitationUID` = ?", 'i', [(int) $invitation['invitationUID']]);
            // Exactly one.
            $marked = ($statement->affected_rows === 1);
            // Released.
            $statement->close();

            // Not marked.
            if (!$marked)
            {
                // Nothing changes.
                $db->rollback();
                // Not joined.
                $joinOutcome = 'failed';
                // Stop here.
                break;
            }

            // 5. When somebody last joined (D-115).
            if ($stampJoin)
            {
                // Stamped in the same transaction.
                g2ml_orgJoinRun($db, "UPDATE `tblOrganisations` SET `lastJoinedAt` = NOW() WHERE `orgHandle` = ?", 's', [(string) $invitation['orgHandle']])->close();
            }

            // All of it at once.
            $db->commit();
            // Joined.
            $joinOutcome = 'joined';
        }
        catch (\Throwable $e)
        {
            // None of it.
            $db->rollback();

            // A deadlock with something else: tried again, unless this was the last try.
            if ($e instanceof mysqli_sql_exception && $e->getCode() === 1213 && $attempt < 3)
            {
                // Next try.
                continue;
            }

            // Said in the error log (1205 is a lock wait that ran out).
            g2ml_serverLog('[Go2My.Link] ERROR: acceptInvitation did not complete (code ' . (string) $e->getCode() . '): ' . $e->getMessage());
            // Not joined; the person is asked to try again.
            $joinOutcome = 'failed';
        }
    }

    // The invitation could not be used.
    if ($joinOutcome === 'invalid')
    {
        // The usual words.
        return ['success' => false, 'error' => $invalidError];
    }

    // Anything but a join.
    if ($joinOutcome !== 'joined')
    {
        // Please try again.
        return ['success' => false, 'error' => $joinError];
    }

    // Update account types in junction table (after the join, as explained above).
    if (function_exists('revokeAccountType') && function_exists('assignAccountType'))
    {
        revokeAccountType($currentUser['userUID'], 'user', '[default]');

        // The account type that goes with the invited role.
        if ($invitation['role'] === 'Admin')
        {
            $typeID = 'admin';
        }
        else
        {
            $typeID = 'user';
        }

        // The type in the new organisation.
        $assigned = assignAccountType(
            $currentUser['userUID'],
            $typeID,
            $invitation['orgHandle'],
            (int) $invitation['invitedByUserUID']
        );

        // Not given: the join stands, and the error log says so.
        if (!isset($assigned['success']) || $assigned['success'] !== true)
        {
            // Without the address.
            g2ml_serverLog('[Go2My.Link] ERROR: acceptInvitation joined user ' . (string) $currentUser['userUID'] . ' but could not give the account type; check it on the staff pages.');
        }
    }

    // Put a global administrator's role back if the account types lowered it.
    g2ml_orgKeepGlobalAdmin((int) $currentUser['userUID'], $inviteeIsGlobalAdmin);

    // Update session
    $_SESSION['user_org_handle'] = $invitation['orgHandle'];
    $_SESSION['user_role']       = $storedRole;

    // Refresh the account types kept in the session when that function is loaded.
    if (function_exists('refreshSessionAccountTypes'))
    {
        refreshSessionAccountTypes($currentUser['userUID'], $invitation['orgHandle']);
    }

    // Write the joining to the activity log.
    logActivity('accept_org_invitation', 'success', 200, [
        'userUID' => $currentUser['userUID'],
        'logData' => [
            'orgHandle' => $invitation['orgHandle'],
            'role'      => $invitation['role'],
        ],
    ]);

    return [
        'success'   => true,
        'orgHandle' => $invitation['orgHandle'],
        'orgName'   => $invitation['orgName'],
    ];
}

/**
 * Cancel a pending invitation.
 *
 * @param  int    $invitationUID
 * @param  string $orgHandle
 * @return array  ['success' => bool, 'error' => string|null]
 */
function cancelInvitation(int $invitationUID, string $orgHandle): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to manage invitations.'];
    }

    // Cancel the invitation, but only while it is still pending and belongs to this organisation.
    $result = dbUpdate(
        "UPDATE tblOrgInvitations SET status = 'cancelled'
         WHERE invitationUID = ? AND orgHandle = ? AND status = 'pending'",
        'is',
        [$invitationUID, $orgHandle]
    );

    // Refuse when nothing was changed or the update failed: the invitation was not found or is not pending.
    if ($result === false || $result === 0)
    {
        return ['success' => false, 'error' => 'Invitation not found or already processed.'];
    }

    // Find who is signed in.
    $currentUser = getCurrentUser();

    // Write the cancellation to the activity log.
    logActivity('cancel_org_invitation', 'success', 200, [
        'userUID' => $currentUser['userUID'],
        'logData' => ['orgHandle' => $orgHandle, 'invitationUID' => $invitationUID],
    ]);

    return ['success' => true];
}

/**
 * Get pending invitations for an organisation.
 *
 * @param  string $orgHandle
 * @return array  Array of invitation rows
 */
function getPendingInvitations(string $orgHandle): array
{
    $rows = dbSelect(
        "SELECT i.invitationUID, i.email, i.role, i.expiresAt, i.createdAt,
                u.displayName AS inviterName
         FROM tblOrgInvitations i
         LEFT JOIN tblUsers u ON i.invitedByUserUID = u.userUID
         WHERE i.orgHandle = ? AND i.status = 'pending' AND i.expiresAt > NOW()
         ORDER BY i.createdAt DESC",
        's',
        [$orgHandle]
    );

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

// ============================================================================
// 🌐 Custom Domain Management (DEPRECATED — GT-6)
// ============================================================================
// ⚠️  This whole section (tblOrgDomains) is DEPRECATED as of the 2026-07-10
// GT-6 assessment (docs/LAUNCH_PLAN_2026-07-09.md §5, GitHub issue #91). It
// is Phase 5 (#32) legacy: an org registers a hostname here and proves
// ownership via THIS section's own DNS-TXT flow, tagged with a `domainType`
// including 'linkspage' — but NOTHING has ever routed off it. The redirect
// hot path, getOrgByDomain()/domain_resolver.php, and the Component C.4
// (#46) custom-domain LinksPage fallback all resolve exclusively via
// tblOrgShortDomains and its OWN, separate verification flow
// (verifyOrgShortDomain(), below, added by #91) plus
// tblOrgShortDomains.linksPageUID (added by migration 015, for #46).
//
// DO NOT use these functions for any new feature. The old function that added
// a domain here was removed (#364): nothing called it, and it read a plan limit
// of 0 as "no limit". Use addOrgShortDomain() to add a domain. What is left
// lets an organisation view, check and remove rows it already has. See
// web/_sql/migrations/018_deprecate_org_domains.sql for the full write-up
// and the owner-reviewed reconciliation path for any existing rows.
// ============================================================================

/**
 * Look up TXT records for a DNS host.
 *
 * Thin wrapper around dns_get_record(..., DNS_TXT) used by BOTH verifyDomain()
 * (tblOrgDomains — ⚠️ DEPRECATED, GT-6, gates no routing) and
 * verifyOrgShortDomain() (tblOrgShortDomains — the real, routing-gating
 * flow, #91) so the two share one tested DNS-lookup code path. This helper
 * itself is NOT deprecated — only its verifyDomain() caller is.
 *
 * Testability seam: integration tests cannot rely on real DNS propagation, so
 * a test may inject a fake resolver by setting
 * $GLOBALS['g2ml_dns_txt_lookup_override'] to a callable of shape
 * `(string $host): array|false`. When unset (the normal runtime case), this
 * always calls the real dns_get_record().
 *
 * @param  string $host  Fully-qualified host to query TXT records for
 * @return array|false   dns_get_record()-shaped result rows, or false on failure
 *
 * 📖 Reference: https://www.php.net/manual/en/function.dns-get-record.php
 */
function g2ml_lookupDnsTxtRecords(string $host): array|false
{
    if (isset($GLOBALS['g2ml_dns_txt_lookup_override']) && is_callable($GLOBALS['g2ml_dns_txt_lookup_override']))
    {
        $override = $GLOBALS['g2ml_dns_txt_lookup_override'];

        // Run the test's stand-in for the DNS lookup and return what it gives.
        return $override($host);
    }

    return @dns_get_record($host, DNS_TXT);
}

/**
 * Verify a custom domain via DNS TXT record lookup.
 *
 * Checks for a TXT record at _g2ml-verify.{domain} matching the stored token.
 *
 * ⚠️  DEPRECATED (GT-6) — see the section banner above. This flips
 * tblOrgDomains.verificationStatus only; it gates nothing routable. Use
 * verifyOrgShortDomain() for the real, routing-gating verification flow.
 *
 * @param  int    $domainUID
 * @param  string $orgHandle
 * @return array  ['success' => bool, 'verified' => bool, 'error' => string|null]
 *
 * 📖 Reference: https://www.php.net/manual/en/function.dns-get-record.php
 */
function verifyDomain(int $domainUID, string $orgHandle): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'verified' => false, 'error' => 'You do not have permission to verify domains.'];
    }

    // Look up the domain, but only inside this organisation.
    $domain = dbSelectOne(
        "SELECT * FROM tblOrgDomains WHERE domainUID = ? AND orgHandle = ? LIMIT 1",
        'is',
        [$domainUID, $orgHandle]
    );

    // Refuse when no such domain belongs to this organisation, or the lookup failed.
    if ($domain === null || $domain === false)
    {
        return ['success' => false, 'verified' => false, 'error' => 'Domain not found.'];
    }

    // The name where the verification record must be published.
    $prefix    = getSetting('org.dns_verify_prefix', '_g2ml-verify');
    $lookupHost = $prefix . '.' . $domain['domainName'];

    // Perform DNS TXT lookup
    $records = g2ml_lookupDnsTxtRecords($lookupHost);

    if ($records === false || empty($records))
    {
        // Update last checked timestamp
        dbUpdate(
            "UPDATE tblOrgDomains SET lastCheckedAt = NOW(), verificationStatus = 'pending' WHERE domainUID = ?",
            'i',
            [$domainUID]
        );

        // Report that no verification record was found yet.
        return ['success' => true, 'verified' => false, 'error' => 'No TXT record found. Please add the DNS record and try again.'];
    }

    // Check if any TXT record matches the verification token
    $verified = false;
    foreach ($records as $record)
    {
        if (isset($record['txt']) && $record['txt'] === $domain['verificationToken'])
        {
            $verified = true;
            break;
        }
    }

    // When a record matches, mark the domain as verified.
    if ($verified)
    {
        dbUpdate(
            "UPDATE tblOrgDomains SET verificationStatus = 'verified', verifiedAt = NOW(), lastCheckedAt = NOW()
             WHERE domainUID = ?",
            'i',
            [$domainUID]
        );

        // Write the verification to the activity log.
        $currentUser = getCurrentUser();
        logActivity('verify_org_domain', 'success', 200, [
            'userUID' => $currentUser['userUID'],
            'logData' => ['orgHandle' => $orgHandle, 'domain' => $domain['domainName']],
        ]);

        // Report that the domain is verified.
        return ['success' => true, 'verified' => true];
    }

    // Token mismatch
    dbUpdate(
        "UPDATE tblOrgDomains SET lastCheckedAt = NOW(), verificationStatus = 'failed' WHERE domainUID = ?",
        'i',
        [$domainUID]
    );

    return ['success' => true, 'verified' => false, 'error' => 'TXT record found but the value does not match. Please check the verification token.'];
}

/**
 * Remove a custom domain from an organisation.
 *
 * ⚠️  DEPRECATED (GT-6) — see the section banner above. Still used by the
 * deprecated org/domains/ admin page so an org can clean up any row it
 * already has; not for new work.
 *
 * @param  int    $domainUID
 * @param  string $orgHandle
 * @return array  ['success' => bool, 'error' => string|null]
 */
function removeOrgDomain(int $domainUID, string $orgHandle): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to manage domains.'];
    }

    // Delete the domain, but only inside this organisation.
    $result = dbDelete(
        "DELETE FROM tblOrgDomains WHERE domainUID = ? AND orgHandle = ?",
        'is',
        [$domainUID, $orgHandle]
    );

    // Refuse when nothing was deleted or the delete failed: the domain was not found.
    if ($result === false || $result === 0)
    {
        return ['success' => false, 'error' => 'Domain not found.'];
    }

    // Write the removal to the activity log.
    $currentUser = getCurrentUser();
    logActivity('remove_org_domain', 'success', 200, [
        'userUID' => $currentUser['userUID'],
        'logData' => ['orgHandle' => $orgHandle, 'domainUID' => $domainUID],
    ]);

    return ['success' => true];
}

/**
 * Get all custom domains for an organisation.
 *
 * ⚠️  DEPRECATED (GT-6) — see the section banner above. Still used by the
 * deprecated org/domains/ admin page and by the org overview dashboard's
 * "Custom Domains (Legacy)" count; not for new work — use
 * getOrgShortDomains() for anything routing-related.
 *
 * @param  string $orgHandle
 * @return array
 */
function getOrgDomains(string $orgHandle): array
{
    $rows = dbSelect(
        "SELECT * FROM tblOrgDomains WHERE orgHandle = ? ORDER BY createdAt ASC",
        's',
        [$orgHandle]
    );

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

// ============================================================================
// 🔗 Short Domain Management
// ============================================================================

/**
 * Add a custom short domain to an organisation.
 *
 * 🔒 #91 ownership-verification: the new row starts UNVERIFIED and NOT
 * routable (verificationStatus='pending', isActive=0) — sp_lookupShortURL /
 * getOrgByDomain both require verificationStatus='verified' AND isActive=1
 * before a Host header maps to this org, so simply adding a domain here can
 * never make it live; the org must prove DNS control via
 * verifyOrgShortDomain() first.
 *
 * @param  string $orgHandle
 * @param  string $domain     Short domain (e.g., "camsda.link")
 * @return array  ['success' => bool, 'error' => string|null,
 *                 'verificationToken' => string|null, 'dnsRecords' => array|null]
 */
function addOrgShortDomain(string $orgHandle, string $domain): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to manage short domains.'];
    }

    // Tidy the name, then refuse one that is not a valid domain name.
    $domain = strtolower(trim($domain));
    if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $domain))
    {
        return ['success' => false, 'error' => 'Invalid domain name format.'];
    }

    // Check uniqueness
    $existing = dbSelectOne(
        "SELECT shortDomainUID FROM tblOrgShortDomains WHERE shortDomain = ? LIMIT 1",
        's',
        [$domain]
    );

    // Refuse when a row was found, because this short domain is already registered.
    if ($existing !== null && $existing !== false)
    {
        return ['success' => false, 'error' => 'This short domain is already registered.'];
    }

    // ------------------------------------------------------------------------
    // Quota (wires the previously dead org.max_short_domains setting) AND the
    // "is this the org's first ever short domain" check share the same COUNT.
    // The count is over ALL of the org's rows (not just isActive=1) — a
    // pending/unverified domain still occupies a quota slot, and it is still
    // eligible to become "the" default once verified.
    // ------------------------------------------------------------------------
    $currentCount = dbSelectOne(
        "SELECT COUNT(*) AS cnt FROM tblOrgShortDomains WHERE orgHandle = ?",
        's',
        [$orgHandle]
    );
    if (isset($currentCount['cnt'])) // The count came back.
    {
        $currentCountRaw = $currentCount['cnt']; // Use it.
    }
    else // No row, or the query failed.
    {
        $currentCountRaw = 0; // Count none.
    }
    $existingDomainCount = (int) $currentCountRaw; // The count as a whole number.

    // ------------------------------------------------------------------------
    // Quota reconciliation (#146): the effective cap is the TIGHTER of the
    // org's subscription tier (tblSubscriptionTiers.maxCustomDomains) and the
    // operator-configured org.max_short_domains setting (#91) — whichever
    // number is smaller wins. NULL (tier = unlimited) and 0 (setting = no
    // cap, the setting's own pre-#146 convention) are both ignored when
    // combining; if BOTH sources are uncapped, custom domains are unlimited.
    // GlobalAdmin / '[default]' / an unlimited tier always resolve
    // maxCustomDomains to NULL (see entitlements.php — g2ml_getOrgTier(),
    // which already fails OPEN — i.e. NULL — on any lookup error), so for
    // those the setting alone (if any) is the only possible cap.
    // ------------------------------------------------------------------------
    $tierMaxCustomDomains = null;

    if (function_exists('g2ml_getOrgTier'))
    {
        $orgTier              = g2ml_getOrgTier($orgHandle);
        if (isset($orgTier['maxCustomDomains'])) // The tier sets a cap.
        {
            $tierMaxCustomDomains = $orgTier['maxCustomDomains']; // Use it.
        }
        else // No cap: unlimited.
        {
            $tierMaxCustomDomains = null; // Keep it unlimited.
        }
    }

    // The cap set in the settings; 0 means no cap.
    $maxShortDomains = (int) getSetting('org.max_short_domains', '0');

    // A cap of 0 or less in the settings counts as no cap.
    if ($maxShortDomains > 0)
    {
        $settingMaxCustomDomains = $maxShortDomains;
    }
    else
    {
        $settingMaxCustomDomains = null;
    }

    // Use the tighter of the plan's cap and the setting's cap, or no cap when neither is set.
    if ($tierMaxCustomDomains !== null && $settingMaxCustomDomains !== null)
    {
        $effectiveMaxCustomDomains = min($tierMaxCustomDomains, $settingMaxCustomDomains);
    }
    elseif ($tierMaxCustomDomains !== null)
    {
        $effectiveMaxCustomDomains = $tierMaxCustomDomains;
    }
    elseif ($settingMaxCustomDomains !== null)
    {
        $effectiveMaxCustomDomains = $settingMaxCustomDomains;
    }
    else
    {
        $effectiveMaxCustomDomains = null;
    }

    if ($effectiveMaxCustomDomains !== null && $existingDomainCount >= $effectiveMaxCustomDomains)
    {
        if (isset($orgTier)) // The plan was read.
        {
            g2ml_testCopyNoteTierRefusal($orgTier, 'maxCustomDomains', $existingDomainCount); // A test copy says when live refused (D-086).
        }

        // Refuse, saying how many short domains are allowed (from the plan or the org.max_short_domains setting).
        return ['success' => false, 'error' => "Your plan allows a maximum of {$effectiveMaxCustomDomains} short domains." . g2ml_testCopyLiveNote('maxCustomDomains')];
    }

    // The first short domain of an organisation becomes its default.
    if ($existingDomainCount === 0)
    {
        $isDefault = 1;
    }
    else
    {
        $isDefault = 0;
    }

    // Per-domain, unguessable verification token (32 random bytes → 64 hex chars).
    $verificationToken = g2ml_generateToken(32);

    // Save the new domain, not yet active and waiting for verification.
    $insertResult = dbInsert(
        "INSERT INTO tblOrgShortDomains
            (orgHandle, shortDomain, isDefault, isActive, verificationStatus, verificationToken)
         VALUES (?, ?, ?, 0, 'pending', ?)",
        'ssis',
        [$orgHandle, $domain, $isDefault, $verificationToken]
    );

    // Tell the caller the domain was not added, in words a person can read.
    if ($insertResult === false)
    {
        return ['success' => false, 'error' => g2ml_words('errors.short_domain_add', 'The short domain was not added. Please try again. If it keeps happening, contact us.')];
    }

    // Write the addition to the activity log.
    $currentUser = getCurrentUser();
    logActivity('add_org_short_domain', 'success', 201, [
        'userUID' => $currentUser['userUID'],
        'logData' => ['orgHandle' => $orgHandle, 'shortDomain' => $domain],
    ]);

    // The name where the verification record must be published.
    $dnsPrefix = getSetting('org.dns_verify_prefix', '_g2ml-verify');

    return [
        'success'           => true,
        'verificationToken' => $verificationToken,
        'dnsRecords'        => [
            'txt' => [
                'type'  => 'TXT',
                'host'  => $dnsPrefix . '.' . $domain,
                'value' => $verificationToken,
            ],
            'routing' => [
                'type'  => 'CNAME (subdomain) or A/ALIAS (apex/root)',
                'host'  => $domain,
                'value' => 'g2my.link (CNAME) — or your Dreamhost server IP for an apex/root domain (A/ALIAS)',
            ],
        ],
    ];
}

/**
 * Verify a custom short domain's ownership via DNS TXT record lookup.
 *
 * Org-scoped: only ever verifies a domain that belongs to $orgHandle. On
 * success this is the ONLY code path (besides migration 013's one-time
 * grandfather backfill) that ever flips isActive back to 1 for a domain added
 * through addOrgShortDomain() — it is the actual gate the redirect hot path
 * (sp_lookupShortURL) and getOrgByDomain() rely on before routing a Host
 * header into this org's namespace.
 *
 * @param  int    $shortDomainUID
 * @param  string $orgHandle
 * @return array  ['success' => bool, 'verified' => bool, 'error' => string|null]
 *
 * 📖 Reference: https://www.php.net/manual/en/function.dns-get-record.php
 */
function verifyOrgShortDomain(int $shortDomainUID, string $orgHandle): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'verified' => false, 'error' => 'You do not have permission to verify short domains.'];
    }

    // Look up the domain, but only inside this organisation.
    $domain = dbSelectOne(
        "SELECT * FROM tblOrgShortDomains WHERE shortDomainUID = ? AND orgHandle = ? LIMIT 1",
        'is',
        [$shortDomainUID, $orgHandle]
    );

    // Refuse when no such domain belongs to this organisation, or the lookup failed.
    if ($domain === null || $domain === false)
    {
        return ['success' => false, 'verified' => false, 'error' => 'Short domain not found.'];
    }

    // A blocked address (#247, D-039) is kept only so it answers "not found"
    // and nobody can claim it; it must never be verified, changed or deleted.
    if (isset($domain['blockedAt'])) // The address has a block time, so it is blocked.
    {
        return ['success' => false, 'verified' => false, 'error' => 'Short domain not found.'];
    }

    // Refuse when the domain has no verification token stored.
    if ($domain['verificationToken'] === null || $domain['verificationToken'] === '')
    {
        return [
            'success'  => false,
            'verified' => false,
            'error'    => 'This domain has no verification token on record. Remove and re-add it to generate one.',
        ];
    }

    // The name where the verification record must be published.
    $prefix     = getSetting('org.dns_verify_prefix', '_g2ml-verify');
    $lookupHost = $prefix . '.' . $domain['shortDomain'];

    // Perform DNS TXT lookup (injectable seam — see g2ml_lookupDnsTxtRecords()).
    $records = g2ml_lookupDnsTxtRecords($lookupHost);

    // When no records were found, set the domain back to pending.
    if ($records === false || empty($records))
    {
        dbUpdate(
            "UPDATE tblOrgShortDomains SET verificationStatus = 'pending' WHERE shortDomainUID = ?",
            'i',
            [$shortDomainUID]
        );

        // Report that no verification record was found yet.
        return [
            'success'  => true,
            'verified' => false,
            'error'    => 'No TXT record found. Please add the DNS record and try again.',
        ];
    }

    // Check if any TXT record matches the verification token
    $verified = false;
    foreach ($records as $record)
    {
        if (isset($record['txt']) && $record['txt'] === $domain['verificationToken'])
        {
            $verified = true;
            break;
        }
    }

    // When a record matches, mark the domain verified and active.
    if ($verified)
    {
        dbUpdate(
            "UPDATE tblOrgShortDomains
             SET verificationStatus = 'verified', isActive = 1, verifiedAt = NOW()
             WHERE shortDomainUID = ?",
            'i',
            [$shortDomainUID]
        );

        // Write the verification to the activity log.
        $currentUser = getCurrentUser();
        logActivity('verify_org_short_domain', 'success', 200, [
            'userUID' => $currentUser['userUID'],
            'logData' => ['orgHandle' => $orgHandle, 'shortDomain' => $domain['shortDomain']],
        ]);

        // Report that the domain is verified.
        return ['success' => true, 'verified' => true, 'error' => null];
    }

    // Token mismatch — mark failed. Deliberately does NOT touch isActive: a
    // domain that was previously verified and is merely failing a
    // re-verification check stays exactly as routable as it was before this
    // call; only a fresh, never-verified domain (isActive already 0) is
    // affected by this branch in practice today.
    dbUpdate(
        "UPDATE tblOrgShortDomains SET verificationStatus = 'failed' WHERE shortDomainUID = ?",
        'i',
        [$shortDomainUID]
    );

    return [
        'success'  => true,
        'verified' => false,
        'error'    => 'TXT record found but the value does not match. Please check the verification token.',
    ];
}

/**
 * Remove a custom short domain.
 *
 * @param  int    $shortDomainUID
 * @param  string $orgHandle
 * @return array  ['success' => bool, 'error' => string|null]
 */
function removeOrgShortDomain(int $shortDomainUID, string $orgHandle): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to manage short domains.'];
    }

    // Can't remove the default short domain
    $domain = dbSelectOne(
        "SELECT * FROM tblOrgShortDomains WHERE shortDomainUID = ? AND orgHandle = ? LIMIT 1",
        'is',
        [$shortDomainUID, $orgHandle]
    );

    // Refuse when no such domain belongs to this organisation, or the lookup failed.
    if ($domain === null || $domain === false)
    {
        return ['success' => false, 'error' => 'Short domain not found.'];
    }

    // A blocked address (#247, D-039) is kept only so it answers "not found"
    // and nobody can claim it; it must never be verified, changed or deleted.
    if (isset($domain['blockedAt'])) // The address has a block time, so it is blocked.
    {
        return ['success' => false, 'error' => 'Short domain not found.'];
    }

    // The default domain cannot be removed, so the organisation always has one.
    if ((int) $domain['isDefault'] === 1)
    {
        return ['success' => false, 'error' => 'Cannot remove the default short domain. Set another domain as default first.'];
    }

    // Delete the domain, but only inside this organisation.
    $result = dbDelete(
        "DELETE FROM tblOrgShortDomains WHERE shortDomainUID = ? AND orgHandle = ?",
        'is',
        [$shortDomainUID, $orgHandle]
    );

    // Tell the caller the removal failed, in words a person can read.
    if ($result === false || $result === 0)
    {
        return ['success' => false, 'error' => g2ml_words('errors.short_domain_remove', 'The short domain was not removed. Please try again. If it keeps happening, contact us.')];
    }

    // Write the removal to the activity log.
    $currentUser = getCurrentUser();
    logActivity('remove_org_short_domain', 'success', 200, [
        'userUID' => $currentUser['userUID'],
        'logData' => ['orgHandle' => $orgHandle, 'shortDomain' => $domain['shortDomain']],
    ]);

    return ['success' => true];
}

/**
 * Set a short domain as the default for an organisation.
 *
 * @param  int    $shortDomainUID
 * @param  string $orgHandle
 * @return array  ['success' => bool, 'error' => string|null]
 */
function setDefaultShortDomain(int $shortDomainUID, string $orgHandle): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to manage short domains.'];
    }

    // Verify domain belongs to this org
    $domain = dbSelectOne(
        "SELECT * FROM tblOrgShortDomains WHERE shortDomainUID = ? AND orgHandle = ? LIMIT 1",
        'is',
        [$shortDomainUID, $orgHandle]
    );

    // Refuse when no such domain belongs to this organisation, or the lookup failed.
    if ($domain === null || $domain === false)
    {
        return ['success' => false, 'error' => 'Short domain not found.'];
    }

    // A blocked address (#247, D-039) is kept only so it answers "not found"
    // and nobody can claim it; it must never be verified, changed or deleted.
    if (isset($domain['blockedAt'])) // The address has a block time, so it is blocked.
    {
        return ['success' => false, 'error' => 'Short domain not found.'];
    }

    // Unset all defaults for this org
    dbUpdate(
        "UPDATE tblOrgShortDomains SET isDefault = 0 WHERE orgHandle = ?",
        's',
        [$orgHandle]
    );

    // Set new default
    dbUpdate(
        "UPDATE tblOrgShortDomains SET isDefault = 1 WHERE shortDomainUID = ?",
        'i',
        [$shortDomainUID]
    );

    // Write the change of default to the activity log.
    $currentUser = getCurrentUser();
    logActivity('set_default_short_domain', 'success', 200, [
        'userUID' => $currentUser['userUID'],
        'logData' => ['orgHandle' => $orgHandle, 'shortDomain' => $domain['shortDomain']],
    ]);

    return ['success' => true];
}

/**
 * Get all short domains for an organisation, regardless of verification
 * status — deliberately NOT filtered to isActive=1 (#91), otherwise a newly
 * added domain (isActive=0 until verified) would never appear in the admin
 * list for the org to click "Verify" on.
 *
 * @param  string $orgHandle
 * @return array
 */
function getOrgShortDomains(string $orgHandle): array
{
    $rows = dbSelect(
        "SELECT * FROM tblOrgShortDomains WHERE orgHandle = ? ORDER BY isDefault DESC, createdAt ASC",
        's',
        [$orgHandle]
    );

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

// ============================================================================
// 📄 Custom-Domain LinksPage Fallback Designation (Component C.4, #46)
// ============================================================================

/**
 * List an organisation's own PUBLISHED, active LinksPages — populates the
 * short-domain "point this domain at a LinksPage" designation picker (#46).
 *
 * Deliberately scoped to isPublished = 1 AND isActive = 1: an unpublished
 * draft must never be offered here. This is purely a convenience listing for
 * the picker — the actual security boundary is enforced independently by
 * setShortDomainLinksPage() (below) at WRITE time, and again by
 * g2ml_resolveLinksPageByUID() (web/Lnks.page/_functions/linkspage_resolver.php)
 * at every READ, so even if this listing were ever stale it could not itself
 * cause a draft/other-org page to be designated or rendered.
 *
 * @param  string $orgHandle
 * @return array  Rows: pageUID, slug, pageTitle.
 */
function getOrgPublishedLinksPages(string $orgHandle): array
{
    $rows = dbSelect(
        "SELECT pageUID, slug, pageTitle
         FROM tblLinksPages
         WHERE orgHandle = ? AND isPublished = 1 AND isActive = 1
         ORDER BY pageTitle ASC",
        's',
        [$orgHandle]
    );

    // On a database failure return an empty list.
    if ($rows === false)
    {
        return [];
    }

    return $rows;
}

/**
 * Point (or clear) a VERIFIED custom short domain's designated LinksPage
 * (#46) — the page rendered at that domain's root, or when a requested path
 * does not resolve to a short code, instead of a 404. See
 * web/G2My.Link/_functions/linkspage_fallback.php for the redirect
 * hot-path's consuming side.
 *
 * 🔒 SECURITY — IDOR:
 *   - canManageOrg($orgHandle) is checked first, exactly like every other
 *     short-domain mutation in this file.
 *   - The domain row itself is looked up scoped to `orgHandle = ?` — a
 *     shortDomainUID belonging to another org is rejected as "not found",
 *     identically to one that does not exist.
 *   - Only a VERIFIED domain may be given a designation — an
 *     unverified/claimed domain never routes any traffic at all (#91), so
 *     designating one would be meaningless and confusing in the UI.
 *   - When $linksPageUID is non-null it is RE-VERIFIED here, scoped to
 *     `orgHandle = ? AND isPublished = 1 AND isActive = 1` against
 *     tblLinksPages — a pageUID belonging to ANOTHER organisation, or one
 *     that is not published/active, is rejected outright with the SAME
 *     generic "not found" message as a pageUID that does not exist at all.
 *     The client-supplied pageUID is NEVER trusted beyond this check — this
 *     is the actual IDOR defence, not merely the picker in
 *     getOrgPublishedLinksPages() only listing an org's own pages.
 *
 * @param  int      $shortDomainUID
 * @param  string   $orgHandle
 * @param  int|null $linksPageUID    The page to designate, or null to clear
 *                                    the domain's designation ("None" — the
 *                                    existing 404 behaviour is then unchanged).
 * @return array  ['success' => bool, 'error' => string|null]
 */
function setShortDomainLinksPage(int $shortDomainUID, string $orgHandle, ?int $linksPageUID): array
{
    if (!canManageOrg($orgHandle))
    {
        return ['success' => false, 'error' => 'You do not have permission to manage short domains.'];
    }

    // Look up the domain, but only inside this organisation.
    $domain = dbSelectOne(
        "SELECT * FROM tblOrgShortDomains WHERE shortDomainUID = ? AND orgHandle = ? LIMIT 1",
        'is',
        [$shortDomainUID, $orgHandle]
    );

    // Refuse when no such domain belongs to this organisation, or the lookup failed.
    if ($domain === null || $domain === false)
    {
        return ['success' => false, 'error' => 'Short domain not found.'];
    }

    // A blocked address (#247, D-039) is kept only so it answers "not found"
    // and nobody can claim it; it must never be verified, changed or deleted.
    if (isset($domain['blockedAt'])) // The address has a block time, so it is blocked.
    {
        return ['success' => false, 'error' => 'Short domain not found.'];
    }

    // Only a verified domain may be pointed at a LinksPage.
    if ($domain['verificationStatus'] !== 'verified')
    {
        return ['success' => false, 'error' => 'Only a verified domain can be pointed at a LinksPage.'];
    }

    if ($linksPageUID !== null)
    {
        // 🔒 IDOR defence — re-verify server-side; NEVER trust the client's
        // pageUID beyond this check. A page belonging to another org, or one
        // that is not published/active, is treated exactly like a page that
        // does not exist at all — the caller learns nothing about WHY it was
        // rejected beyond a single generic message.
        $ownedPage = dbSelectOne(
            "SELECT pageUID FROM tblLinksPages
             WHERE pageUID = ? AND orgHandle = ? AND isPublished = 1 AND isActive = 1
             LIMIT 1",
            'is',
            [$linksPageUID, $orgHandle]
        );

        // Refuse when the page was not found, is not published or is not this organisation's, or the lookup failed.
        if ($ownedPage === null || $ownedPage === false)
        {
            return ['success' => false, 'error' => 'That LinksPage was not found, is not published, or does not belong to your organisation.'];
        }
    }

    // Save the chosen page, or clear it when none was chosen.
    $updateResult = dbUpdate(
        "UPDATE tblOrgShortDomains SET linksPageUID = ? WHERE shortDomainUID = ? AND orgHandle = ?",
        'iis',
        [$linksPageUID, $shortDomainUID, $orgHandle]
    );

    // Tell the caller the choice was not saved, in words a person can read.
    if ($updateResult === false)
    {
        return ['success' => false, 'error' => g2ml_words('errors.short_domain_linkspage', 'The LinksPage choice for this domain was not saved. Please try again. If it keeps happening, contact us.')];
    }

    // Write the change to the activity log.
    $currentUser = getCurrentUser();
    logActivity('set_short_domain_linkspage', 'success', 200, [
        'userUID' => $currentUser['userUID'],
        'logData' => [
            'orgHandle'    => $orgHandle,
            'shortDomain'  => $domain['shortDomain'],
            'linksPageUID' => $linksPageUID,
        ],
    ]);

    return ['success' => true, 'error' => null];
}

/**
 * Render a static, provider-specific "how to add these DNS records" reference
 * block for the short-domain admin UI (#91). Pure presentation — no user
 * input, no database access — so every string here is a hardcoded literal and
 * needs no output escaping.
 *
 * @return string  Self-contained Bootstrap HTML fragment
 */
function g2ml_dnsProviderHintsHTML(): string
{
    return '<div class="accordion mb-2" id="dnsProviderHintsAccordion">'
        . '<div class="accordion-item">'
        . '<h3 class="accordion-header" id="dnsHintCloudflareHeading">'
        . '<button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" '
        . 'data-bs-target="#dnsHintCloudflare" aria-expanded="false" aria-controls="dnsHintCloudflare">'
        . 'Cloudflare</button></h3>'
        . '<div id="dnsHintCloudflare" class="accordion-collapse collapse" role="region" aria-labelledby="dnsHintCloudflareHeading">'
        . '<div class="accordion-body small">DNS → Records → Add record. Set <strong>Type</strong> to TXT or '
        . 'CNAME/A as shown above, <strong>Name</strong> to the Host value (Cloudflare appends your zone '
        . 'automatically — enter just the prefix, e.g. <code>_g2ml-verify</code>, not the full domain), and '
        . '<strong>Content</strong> to the Value. For the routing CNAME, set <strong>Proxy status</strong> to '
        . '"DNS only" (grey cloud) unless you are deliberately using Cloudflare-for-SaaS.</div></div></div>'
        . '<div class="accordion-item">'
        . '<h3 class="accordion-header" id="dnsHintGoDaddyHeading">'
        . '<button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" '
        . 'data-bs-target="#dnsHintGoDaddy" aria-expanded="false" aria-controls="dnsHintGoDaddy">'
        . 'GoDaddy</button></h3>'
        . '<div id="dnsHintGoDaddy" class="accordion-collapse collapse" role="region" aria-labelledby="dnsHintGoDaddyHeading">'
        . '<div class="accordion-body small">My Products → DNS → Add New Record. GoDaddy also wants just the '
        . 'Host prefix (not the full domain) in the <strong>Name</strong> field. Leave TTL at its default (1 '
        . 'hour) unless you need faster propagation while testing.</div></div></div>'
        . '<div class="accordion-item">'
        . '<h3 class="accordion-header" id="dnsHintNamecheapHeading">'
        . '<button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" '
        . 'data-bs-target="#dnsHintNamecheap" aria-expanded="false" aria-controls="dnsHintNamecheap">'
        . 'Namecheap</button></h3>'
        . '<div id="dnsHintNamecheap" class="accordion-collapse collapse" role="region" aria-labelledby="dnsHintNamecheapHeading">'
        . '<div class="accordion-body small">Domain List → Manage → Advanced DNS → Add New Record. For an apex '
        . '(root) domain, Namecheap does not support CNAME — use their "ALIAS" or "URL Redirect" record type '
        . 'pointed at the routing value instead, or use a subdomain (e.g. <code>links.yourdomain.com</code>) '
        . 'which supports a plain CNAME.</div></div></div>'
        . '</div>';
}

// ============================================================================
// 🔧 Internal Helpers
// ============================================================================

/**
 * Validate an organisation handle/slug.
 *
 * @param  string      $handle
 * @return string|null  Error message, or null if valid
 */
function _g2ml_validateOrgHandle(string $handle): ?string
{
    $minLen = (int) getSetting('org.handle_min_length', '3');
    $maxLen = (int) getSetting('org.handle_max_length', '50');

    // Refuse a handle shorter than the setting allows.
    if (strlen($handle) < $minLen)
    {
        return "Handle must be at least {$minLen} characters.";
    }

    // Refuse a handle longer than the setting allows.
    if (strlen($handle) > $maxLen)
    {
        return "Handle must be no more than {$maxLen} characters.";
    }

    // Lowercase alphanumeric + hyphens, must start and end with alphanumeric
    if (!preg_match('/^[a-z0-9][a-z0-9-]*[a-z0-9]$/', $handle) && strlen($handle) >= 2)
    {
        return 'Handle must contain only lowercase letters, numbers, and hyphens, and must start and end with a letter or number.';
    }

    // A single character must be a lowercase letter or a number.
    if (strlen($handle) === 1 && !preg_match('/^[a-z0-9]$/', $handle))
    {
        return 'Handle must contain only lowercase letters and numbers.';
    }

    // Check reserved words
    $reserved = array_map('trim', explode(',', getSetting('org.reserved_handles', 'admin,api,app,default,system,support,help,www,mail,ftp,test,demo,null,undefined')));
    if (in_array($handle, $reserved, true))
    {
        return 'This handle is reserved. Please choose another.';
    }

    // Disallow [default] handle
    if ($handle === '[default]')
    {
        return 'This handle is reserved.';
    }

    return null;
}
