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
 * 🔢 Go2My.Link — The limit on switched-on links (#327, decision D-024)
 * ============================================================================
 *
 * Every place that adds to the number of switched-on links asks here first:
 * createShortURL() and the dashboard's edit page. The API creates links only
 * through createShortURL() and has no way to switch a link back on.
 *
 * WHO IS COUNTED
 *   - A link in an organisation counts against that organisation's plan,
 *     shared by its members.
 *   - A link in no organisation (the '[default]' organisation) that has an
 *     owner counts against that person alone, and the number is the Free
 *     plan's. "The Free plan" is the plan an unknown organisation falls back
 *     to (the lowest sort order among active plans), so no plan name is written
 *     here and the pricing engine's switch is honoured either way.
 *   - Nobody is counted for a link with no owner: shortening on the home page
 *     without an account is unchanged. An organisation member's signed-in
 *     home-page link goes outside the organisation, so it counts against that
 *     member's own allowance (D-035).
 *   - Global administrators are not limited: neither while one is signed in
 *     and acting, nor for any link a global administrator owns, in an
 *     organisation or not (which covers the API, where nobody is signed in).
 *
 * "Switched on" is isActive = 1, so a link past its end date still counts. A new
 * link is refused at the limit even if it is to be created switched off.
 *
 * TWO REQUESTS AT ONCE
 *   Counting and writing happen while holding a database lock named after the
 *   person or organisation, so two requests cannot both take the last place.
 *   A request that cannot get the lock within a few seconds is refused with a
 *   "try again" message. Nothing is locked for a plan with no limit.
 *
 * WHEN SOMETHING CANNOT BE LOOKED UP (D-037)
 *   If the plan, the owner or the count cannot be read, the link is ALLOWED and
 *   a line is written to the server's error log. This is the same rule for
 *   people and for organisations, and the house rule from #146: a fault in plan
 *   checking does not stop a legitimate action. A failed lock query is also
 *   logged, but does not by itself allow the link: the count is still made,
 *   without the lock, and the link is refused if the limit is reached.
 *
 * WHAT IS NOT CHECKED HERE
 *   Removing a staff block (#325) puts a link back as it was (D-026) without
 *   counting, so it can leave an owner above the limit (D-036).
 *
 * Dependencies: db_query.php, entitlements.php (and pricing.php when loaded)
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    1.0.0
 * @since      v1.0.0 — Launch (#327)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported, for example when run from the command line in some set-ups.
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
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'effective_role.php';

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php';

/**
 * How long a request waits for another one to finish, in seconds.
 */
const G2ML_LINK_LOCK_WAIT_SECONDS = 5;

/**
 * The database lock's name, worked out in SQL from one bound value. It includes
 * the database's name because lock names are shared by the whole database
 * server, and it is hashed to stay within the 64-character limit.
 */
const G2ML_LINK_LOCK_NAME_SQL = "CONCAT('g2ml_links_', LEFT(SHA2(CONCAT(DATABASE(), '|', ?), 256), 40))";

/**
 * Ask whether one more switched-on link is allowed, and hold the place.
 *
 * When 'allowed' is true, write the link and then ALWAYS call
 * g2ml_linkLimitClose() with the same answer.
 *
 * @param  string   $orgHandle     The organisation the link belongs to.
 * @param  int|null $ownerUserUID  The person who owns the link; null for none.
 * @return array{allowed: bool, reason: string, limit: int|null, personal: bool, lockScope: string}
 *         reason is '', 'limit' (the limit is reached) or 'busy' (another
 *         request held the lock for too long).
 */
#[\NoDiscard('the link must not be written unless this says allowed')]
function g2ml_linkLimitOpen(string $orgHandle, ?int $ownerUserUID): array
{
    $gate = [
        'allowed'   => true,
        'reason'    => '',
        'limit'     => null,
        'personal'  => false,
        'lockScope' => '',
    ];

    // Without the plan functions the limit cannot be checked, so the link is allowed (fail open) and the log says why.
    if (!function_exists('g2ml_getOrgTier') || !function_exists('g2ml_checkLimit'))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: link limit — entitlements.php is not loaded, so the limit was not checked for org: ' . $orgHandle);

        // Hand back the allowed answer with no place held.
        return $gate;
    }

    // A link with no owner outside any organisation is not counted at all.
    $hasOwner = ($ownerUserUID !== null && $ownerUserUID > 0);

    // A link with no owner and no organisation is allowed straight away, with no place held.
    if ($orgHandle === '[default]' && !$hasOwner)
    {
        return $gate;
    }

    // A global administrator's links are never limited, wherever they are.
    // Looked up from the owner because the API has no signed-in session.
    if ($hasOwner)
    {
        $ownerRow = dbSelectOne(
            // The role that counts now: an expired grant is limited again (#382).
            'SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? LIMIT 1',
            'i',
            [$ownerUserUID]
        );

        // The owner could not be read (no row or a database failure), so allow the link rather than block it.
        if ($ownerRow === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: link limit — could not look up user ' . $ownerUserUID . ' — allowing the link (fail OPEN).');

            // Nothing is held, so hand back the allowed answer.
            return $gate;
        }

        // A global administrator has no limit, so allow the link with no place held.
        if (is_array($ownerRow) && $ownerRow['role'] === 'GlobalAdmin')
        {
            return $gate;
        }
    }

    // Choose the plan and the lock name: a personal link is counted per owner, an organisation link per organisation.
    if ($orgHandle === '[default]')
    {
        $gate['personal'] = true;

        // '' is no organisation at all, which resolves to the Free plan.
        $planHandle = '';
        $lockScope  = 'user|' . $ownerUserUID;
    }
    else
    {
        $planHandle = $orgHandle;
        $lockScope  = 'org|' . strtolower($orgHandle);
    }

    // Look up the limits of that plan.
    $tier = g2ml_getOrgTier($planHandle);

    if (!isset($tier['maxLinks']))
    {
        // No limit on this plan, a global administrator is acting, or the plan
        // could not be read (entitlements.php has then logged why).
        return $gate;
    }

    // Remember the plan's limit in the answer.
    $gate['limit'] = (int) $tier['maxLinks'];

    // Ask the database for the lock, waiting up to the longest wait set above.
    $lockRow = dbSelectOne(
        'SELECT GET_LOCK(' . G2ML_LINK_LOCK_NAME_SQL . ', ?) AS `gotLock`',
        'si',
        [$lockScope, G2ML_LINK_LOCK_WAIT_SECONDS]
    );

    // Work out what the lock answer means: the query failed, the lock was got, or the wait timed out.
    if (!is_array($lockRow) || $lockRow['gotLock'] === null)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: link limit — the database lock query failed for ' . $lockScope . ' — checking without it.');
    }
    elseif ((int) $lockRow['gotLock'] === 1)
    {
        $gate['lockScope'] = $lockScope;
    }
    else
    {
        g2ml_serverLog('[Go2My.Link] WARNING: link limit — timed out waiting for the lock for ' . $lockScope . '.');

        // The wait timed out: refuse the link as 'busy'.
        $gate['allowed'] = false;
        $gate['reason']  = 'busy';

        // Return the refusal; no lock is held.
        return $gate;
    }

    // Count the switched-on links that use up the limit: the owner's own for a personal link, otherwise the whole organisation's.
    if ($gate['personal'] === true)
    {
        $countRow = dbSelectOne(
            "SELECT COUNT(*) AS `cnt` FROM `tblShortURLs` WHERE `createdByUserUID` = ? AND `orgHandle` = '[default]' AND `isActive` = 1",
            'i',
            [$ownerUserUID]
        );
    }
    else
    {
        $countRow = dbSelectOne(
            'SELECT COUNT(*) AS `cnt` FROM `tblShortURLs` WHERE `orgHandle` = ? AND `isActive` = 1',
            's',
            [$orgHandle]
        );
    }

    // Use the count; if it could not be read (no row or a database failure) count none and allow (fail open).
    if (is_array($countRow))
    {
        $activeCount = (int) $countRow['cnt'];
    }
    else
    {
        g2ml_serverLog('[Go2My.Link] WARNING: link limit — could not count switched-on links for ' . $lockScope . ' — treating as 0 (fail OPEN).');
        $activeCount = 0;
    }

    // Ask whether one more link would fit under the limit.
    $check = g2ml_checkLimit($planHandle, 'maxLinks', $activeCount);

    // Over the limit: let go of the lock and refuse the link.
    if ($check['allowed'] === false)
    {
        g2ml_linkLimitClose($gate);

        // Mark the answer as refused because of the limit, with no lock held.
        $gate['allowed']   = false;
        $gate['reason']    = 'limit';
        $gate['lockScope'] = '';
    }

    return $gate;
}

/**
 * Let go of the place held by g2ml_linkLimitOpen(). Safe to call when nothing
 * is held.
 *
 * @param  array $gate  The answer from g2ml_linkLimitOpen() or
 *                      g2ml_linkLimitOpenForSwitchOn().
 * @return void
 */
function g2ml_linkLimitClose(array $gate): void
{
    // The place held, if the answer names one.
    if (isset($gate['lockScope'])) // The answer carries a lock name.
    {
        $rawLockScope = $gate['lockScope']; // Use that name.
    }
    else // No lock name in the answer.
    {
        $rawLockScope = ''; // Treat it as no place held.
    }
    $lockScope = (string) $rawLockScope; // Always text for the comparison below.

    // With no lock held there is nothing to let go of.
    if ($lockScope === '')
    {
        return;
    }

    // Let go of the named database lock.
    dbSelectOne(
        'SELECT RELEASE_LOCK(' . G2ML_LINK_LOCK_NAME_SQL . ') AS `released`',
        's',
        [$lockScope]
    );
}

/**
 * Ask whether one existing link may be switched back on.
 *
 * Only a link that is switched off now, and not blocked by staff, can need a
 * place. 'switchOn' is true only then and only when the limit allows it: the
 * caller must change isActive to 1 only when 'switchOn' is true, so a link that
 * looked switched on (and so was not counted) is never switched on by a save
 * that arrives after somebody switched it off. Always call
 * g2ml_linkLimitClose() with the answer afterwards.
 *
 * @param  int $urlUID
 * @return array{allowed: bool, reason: string, limit: int|null, personal: bool, lockScope: string, switchOn: bool}
 */
#[\NoDiscard('the link may be switched on only when switchOn is true')]
function g2ml_linkLimitOpenForSwitchOn(int $urlUID): array
{
    $nothingToDo = [
        'allowed'   => true,
        'reason'    => '',
        'limit'     => null,
        'personal'  => false,
        'lockScope' => '',
        'switchOn'  => false,
    ];

    // Read the link's organisation, owner, on/off state and staff block.
    $linkSQL = 'SELECT `orgHandle`, `createdByUserUID`, `isActive`, `staffDisabledAt` FROM `tblShortURLs` WHERE `urlUID` = ? LIMIT 1';
    $link    = dbSelectOne($linkSQL, 'i', [$urlUID]);

    // The row could not be read (a database failure), so allow the switch-on (fail open).
    if ($link === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: link limit — could not read link ' . $urlUID . ' — allowing it to be switched on (fail OPEN).');

        // Say the link may be switched on.
        $nothingToDo['switchOn'] = true;

        // Hand back that answer.
        return $nothingToDo;
    }

    // No such link, already switched on, or blocked by staff: nothing to switch on.
    if ($link === null || (int) $link['isActive'] === 1 || $link['staffDisabledAt'] !== null)
    {
        return $nothingToDo;
    }

    // Start with no owner, in case the link has none.
    $ownerUserUID = null;

    // Use the owner stored on the link when there is one.
    if ($link['createdByUserUID'] !== null)
    {
        $ownerUserUID = (int) $link['createdByUserUID'];
    }

    // Ask for a place as for a new link, and switch on only when that is allowed.
    $gate             = g2ml_linkLimitOpen((string) $link['orgHandle'], $ownerUserUID);
    $gate['switchOn'] = $gate['allowed'];

    // Read again: another request may have changed the link while this one
    // waited for the lock.
    $linkNow = dbSelectOne($linkSQL, 'i', [$urlUID]);

    // If the link was switched on by another request in the meantime, let go of the place and do nothing.
    if (is_array($linkNow) && (int) $linkNow['isActive'] === 1)
    {
        g2ml_linkLimitClose($gate);

        // Report that there is nothing to switch on.
        return $nothingToDo;
    }

    return $gate;
}

/**
 * The words shown when a link may not be created or switched on.
 *
 * @param  array  $gate    A refused answer from one of the functions above.
 * @param  string $action  'create' or 'switch_on'.
 * @return string          Plain text, not escaped.
 */
function g2ml_linkLimitMessage(array $gate, string $action): string
{
    // The plan's limit as text, or empty when the plan has none.
    if (isset($gate['limit'])) // The answer carries a limit.
    {
        $limitText = (string) $gate['limit']; // Show it as text.
    }
    else // No limit in the answer.
    {
        $limitText = ''; // Leave the word out.
    }
    $replacements = ['limit' => $limitText]; // The value that replaces {limit} in the message.

    if ($gate['reason'] === 'busy')
    {
        if ($action === 'switch_on')
        {
            $key     = 'edit_link.error_switch_on_busy';
            $english = 'Your other changes were saved, but the link was not switched on: other links were being saved at the same moment. Please try again.';
        }
        else
        {
            $key     = 'links.error_limit_busy';
            $english = 'The link was not created: other links were being saved at the same moment. Please try again.';
        }
    }
    elseif ($action === 'switch_on')
    {
        if ($gate['personal'] === true)
        {
            $key     = 'edit_link.error_switch_on_limit_personal';
            $english = 'Your other changes were saved, but the link was not switched on. You have reached the Free plan\'s limit of {limit} switched-on links of your own. To make room, switch off a link you no longer need. Paid plans are coming and cannot be bought yet.';
        }
        else
        {
            $key     = 'edit_link.error_switch_on_limit_org';
            $english = 'Your other changes were saved, but the link was not switched on. Your organisation has reached its plan\'s limit of {limit} switched-on links. To make room, switch off a link that is no longer needed. Paid plans are coming and cannot be bought yet.';
        }
    }
    elseif ($gate['personal'] === true)
    {
        $key     = 'links.error_personal_limit';
        $english = 'You have reached the Free plan\'s limit of {limit} switched-on links of your own. To make room, switch off a link you no longer need (a link past its end date still counts until it is switched off). Paid plans are coming and cannot be bought yet.';
    }
    else
    {
        // The organisation message from seed 082 (#209).
        $key     = 'links.error_plan_limit';
        $english = 'You have reached your plan\'s link limit. To make room, turn off a link that is no longer needed (a link past its end date still counts until it is turned off). Paid plans are coming and cannot be bought yet.';
    }

    $liveNote = ''; // Extra words for a test copy.

    if ($gate['reason'] === 'limit' && function_exists('g2ml_testCopyLiveNote')) // A limit refused.
    {
        $liveNote = g2ml_testCopyLiveNote('maxLinks'); // Said when it was live's (D-086).
    }

    // Use the translated text when the translator is loaded.
    if (function_exists('__'))
    {
        return __($key, $replacements) . $liveNote;
    }

    return str_replace('{limit}', $replacements['limit'], $english) . $liveNote;
}
