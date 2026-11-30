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
 * 👥 Go2My.Link — Member Management (Admin Dashboard)
 * ============================================================================
 *
 * List org members, change roles, remove members, and view pending invitations.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.6.0
 * @since      Phase 5
 * ============================================================================
 */

if (function_exists('__')) {
    $pageTitle = __('org.members_title');
} else {
    $pageTitle = 'Members';
}
if (function_exists('__')) {
    $pageDesc = __('org.members_description');
} else {
    $pageDesc = 'Manage your organisation members.';
}

$currentUser = getCurrentUser();
$orgHandle   = $currentUser['orgHandle'];

if ($orgHandle === '[default]' || !canManageOrg($orgHandle))
{
    if (function_exists('__')) {
        $deniedMessage = __('org.members_error_forbidden');
    } else {
        $deniedMessage = 'You do not have permission to manage members.';
    }
    g2ml_renderOrgAccessDenied($orgHandle, $deniedMessage);
    return;
}

$org = getOrganisation($orgHandle);
$actionSuccess = (string) ($GLOBALS['_g2ml_saved']['message'] ?? '');
$actionError   = '';

// ============================================================================
// Handle POST actions (role change, remove, cancel invitation)
// ============================================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    $csrfToken  = $_POST['_csrf_token'] ?? '';
    $actionType = $_POST['action_type'] ?? '';
    $targetUID  = (int) ($_POST['user_uid'] ?? 0);
    $invUID     = (int) ($_POST['invitation_uid'] ?? 0);

    // ========================================================================
    // 🔒 #147 — CSRF form-name namespacing
    // ========================================================================
    // change_role, remove_member and cancel_invitation are each rendered
    // once PER ROW (one form per member, or per invitation for "cancel"),
    // so each row's CSRF token must be namespaced by the row's own id.
    // Otherwise g2ml_generateCSRFToken() (which keeps only the newest few
    // tokens per form name, see security.php) pushes out earlier rows' tokens
    // as the loop renders later rows' forms, and on a long list the first
    // rows' actions would fail. (Before #291 it kept only one, so only the
    // LAST-rendered row worked.)
    //
    // This page used to also accept add_account_type and remove_account_type,
    // although no control ever sent them. Both were removed (#293): code that
    // changes what somebody may do should not sit here unused.
    // ========================================================================

    if ($actionType === 'change_role')
    {
        $csrfFormName = 'org_member_change_role_' . $targetUID;
    }
    elseif ($actionType === 'remove_member')
    {
        $csrfFormName = 'org_member_remove_' . $targetUID;
    }
    elseif ($actionType === 'cancel_invitation')
    {
        $csrfFormName = 'org_invite_cancel_' . $invUID;
    }
    else
    {
        $csrfFormName = '';
    }

    if ($csrfFormName === '')
    {
        $actionError = g2ml_words('errors.unknown_action', 'That action was not recognised, so nothing was changed. Reload the page and try again.');
    }
    elseif (!g2ml_validateCSRFToken($csrfToken, $csrfFormName))
    {
        $actionError = 'Session expired. Please try again.';
    }
    else
    {
        switch ($actionType)
        {
            case 'change_role':
                // $targetUID was already parsed above to build the
                // namespaced CSRF form name for this row; reused here
                // unchanged.
                $newRole = $_POST['new_role'] ?? '';
                $result  = changeMemberRole($orgHandle, $targetUID, $newRole);
                if ($result['success']) { $actionSuccess = 'Member role updated.'; }
                else { $actionError = $result['error']; }
                break;

            case 'remove_member':
                // $targetUID was already parsed above; reused here
                // unchanged.
                $result = removeMember($orgHandle, $targetUID);
                if ($result['success']) { $actionSuccess = 'Member removed from organisation.'; }
                else { $actionError = $result['error']; }
                break;

            case 'cancel_invitation':
                // $invUID was already parsed above; reused here unchanged.
                $result = cancelInvitation($invUID, $orgHandle);
                if ($result['success']) { $actionSuccess = 'Invitation cancelled.'; }
                else { $actionError = $result['error']; }
                break;
        }
    }
}

// The change worked: redirect, so a reload does not send the form again (#293).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $actionSuccess !== '' && $actionError === '')
{
    $GLOBALS['_g2ml_after_save'] = ['message' => $actionSuccess];
}

// Load data
$members     = getOrgMembers($orgHandle);
$invitations = getPendingInvitations($orgHandle);

// ============================================================================
// 🏷️ Text for the "Change role" control (#286)
// ============================================================================
// The role dropdown used to send the form the moment it changed, with no
// button and no question asked, and it did nothing without JavaScript. It now
// has its own "Change role" button and a confirm box. The text is the same
// for every row, so it is looked up once here, outside the loop.
if (function_exists('__')) {
    $changeRoleButtonText = __('org.members_change_role_button');
} else {
    $changeRoleButtonText = 'Change role';
}
if (function_exists('__')) {
    $newRoleLabelText = __('org.members_new_role_label');
} else {
    $newRoleLabelText = 'New role';
}
if (function_exists('__')) {
    $changeRoleConfirmText = __('org.members_change_role_confirm');
} else {
    $changeRoleConfirmText = 'Change the role of this member? Their access to the organisation changes as soon as you confirm.';
}

// The confirm text sits inside a JavaScript string, inside an HTML attribute.
// json_encode() makes it a safe JavaScript string (the JSON_HEX flags turn
// quotes, angle brackets and ampersands into escapes), and htmlspecialchars()
// then makes the whole handler safe to put in the attribute.
$changeRoleConfirmJson = json_encode(
    $changeRoleConfirmText,
    JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
);

if ($changeRoleConfirmJson === false)
{
    $changeRoleConfirmJson = '""';
}

$changeRoleConfirmAttr = htmlspecialchars('return confirm(' . $changeRoleConfirmJson . ');', ENT_QUOTES, 'UTF-8');
?>

<section class="py-4" aria-labelledby="members-heading">
    <div class="container">

        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/org">Organisation</a></li>
                <li class="breadcrumb-item active" aria-current="page">Members</li>
            </ol>
        </nav>

        <div class="d-flex justify-content-between align-items-center mb-4">
            <h1 id="members-heading" class="h2 mb-0">
                <i class="fas fa-users" aria-hidden="true"></i> Members
            </h1>
            <a href="/org/members/invite" class="btn btn-primary">
                <i class="fas fa-user-plus" aria-hidden="true"></i> Invite Member
            </a>
        </div>

        <?php if ($actionSuccess !== '') { ?>
        <div class="alert alert-success" role="status">
            <i class="fas fa-check-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionSuccess); ?>
        </div>
        <?php } ?>

        <?php if ($actionError !== '') { ?>
        <div class="alert alert-danger" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionError); ?>
        </div>
        <?php } ?>

        <!-- ================================================================ -->
        <!-- Members Table                                                     -->
        <!-- ================================================================ -->
        <div class="card shadow-sm mb-4">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-user-friends" aria-hidden="true"></i>
                    Active Members (<?php echo count($members); ?>)
                </h2>
            </div>

            <?php if (empty($members)) { ?>
            <div class="card-body text-center text-body-secondary py-4">
                <i class="fas fa-user-slash fa-2x mb-2" aria-hidden="true"></i>
                <p class="mb-0">No members found.</p>
            </div>
            <?php } else { ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">Email</th>
                            <th scope="col">Role</th>
                            <th scope="col">Last Login</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($members as $member) { ?>
                        <tr>
                            <td>
                                <?php echo g2ml_sanitiseOutput($member['displayName'] ?? ($member['firstName'] . ' ' . $member['lastName'])); ?>
                                <?php if ((int) $member['userUID'] === $currentUser['userUID']) { ?>
                                <span class="badge bg-info text-dark">You</span>
                                <?php } ?>
                                <?php if ((int) $member['isSuspended']) { ?>
                                <span class="badge bg-danger">Suspended</span>
                                <?php } ?>
                            </td>
                            <td><?php echo g2ml_sanitiseOutput($member['email']); ?></td>
                            <td>
                                <?php
                                if (function_exists('getUserAccountTypes'))
                                {
                                    $memberTypes = getUserAccountTypes((int) $member['userUID'], $orgHandle);
                                }
                                else
                                {
                                    $memberTypes = [];
                                }

                                if (!empty($memberTypes))
                                {
                                    foreach ($memberTypes as $mType)
                                    {
                                        $typeBadge = match($mType['roleName'] ?? '')
                                        {
                                            'GlobalAdmin' => 'bg-danger',
                                            'Admin'       => 'bg-warning text-dark',
                                            default       => 'bg-secondary',
                                        };
                                        echo '<span class="badge ' . $typeBadge . ' me-1">'
                                           . g2ml_sanitiseOutput($mType['accountTypeName'])
                                           . '</span>';
                                    }
                                }
                                else
                                {
                                    // Fallback to legacy single role
                                    $roleBadge = match($member['role'])
                                    {
                                        'GlobalAdmin' => 'bg-danger',
                                        'Admin'       => 'bg-warning text-dark',
                                        default       => 'bg-secondary',
                                    };
                                    echo '<span class="badge ' . $roleBadge . '">'
                                       . g2ml_sanitiseOutput($member['role'])
                                       . '</span>';
                                }
                                ?>
                            </td>
                            <td>
                                <?php if ($member['lastLoginAt']) { ?>
                                <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($member['lastLoginAt'])); // UTC, marked as UTC. ?>">
                                    <?php echo g2ml_sanitiseOutput(g2ml_userDate($member['lastLoginAt'])); // In the person's time zone (#353). ?>
                                </time>
                                <?php } else { ?>
                                <span class="text-body-secondary">Never</span>
                                <?php } ?>
                            </td>
                            <td>
                                <?php if ((int) $member['userUID'] !== $currentUser['userUID'] && $member['role'] !== 'GlobalAdmin') { ?>
                                <?php
                                // The member's name, used only in text read aloud by screen readers,
                                // so that rows with the same "Change role" button can be told apart.
                                $memberLabelName = (string) ($member['displayName'] ?? $member['firstName']);

                                if (trim($memberLabelName) === '')
                                {
                                    $memberLabelName = (string) $member['email'];
                                }
                                ?>
                                <div class="d-flex flex-wrap align-items-center gap-1">
                                    <!-- Role Change: a dropdown plus its own button and confirm, so a role
                                         never changes by accident and the form works without JavaScript (#286). -->
                                    <form action="/org/members" method="POST" class="d-inline-flex align-items-center gap-1"
                                          onsubmit="<?php echo $changeRoleConfirmAttr; ?>">
                                        <?php echo g2ml_csrfField('org_member_change_role_' . (int) $member['userUID']); ?>
                                        <input type="hidden" name="action_type" value="change_role">
                                        <input type="hidden" name="user_uid" value="<?php echo (int) $member['userUID']; ?>">
                                        <label for="new-role-<?php echo (int) $member['userUID']; ?>" class="visually-hidden"><?php echo g2ml_sanitiseOutput($newRoleLabelText); ?>: <?php echo g2ml_sanitiseOutput($memberLabelName); ?></label>
                                        <select id="new-role-<?php echo (int) $member['userUID']; ?>" name="new_role"
                                                class="form-select form-select-sm d-inline-block" style="width:auto;">
                                            <option value="User" <?php if (($member['role'] === 'User')) { echo 'selected'; } ?>>User</option>
                                            <option value="Admin" <?php if (($member['role'] === 'Admin')) { echo 'selected'; } ?>>Admin</option>
                                        </select>
                                        <button type="submit" class="btn btn-outline-primary btn-sm"><?php echo g2ml_sanitiseOutput($changeRoleButtonText); ?><span class="visually-hidden">: <?php echo g2ml_sanitiseOutput($memberLabelName); ?></span></button>
                                    </form>

                                    <!-- Remove -->
                                    <form action="/org/members" method="POST" class="d-inline"
                                          onsubmit="return confirm('Remove this member from the organisation?');">
                                        <?php echo g2ml_csrfField('org_member_remove_' . (int) $member['userUID']); ?>
                                        <input type="hidden" name="action_type" value="remove_member">
                                        <input type="hidden" name="user_uid" value="<?php echo (int) $member['userUID']; ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm"
                                                title="Remove member"
                                                aria-label="Remove <?php echo g2ml_sanitiseOutput($member['displayName'] ?? $member['firstName']); ?>">
                                            <i class="fas fa-user-minus" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                </div>
                                <?php } else { ?>
                                <span class="text-body-secondary">—</span>
                                <?php } ?>
                            </td>
                        </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php } ?>
        </div>

        <!-- ================================================================ -->
        <!-- Pending Invitations                                               -->
        <!-- ================================================================ -->
        <div class="card shadow-sm">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-envelope-open-text" aria-hidden="true"></i>
                    Pending Invitations (<?php echo count($invitations); ?>)
                </h2>
            </div>

            <?php if (empty($invitations)) { ?>
            <div class="card-body text-center text-body-secondary py-4">
                <p class="mb-0">No pending invitations.</p>
            </div>
            <?php } else { ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Email</th>
                            <th scope="col">Role</th>
                            <th scope="col">Invited By</th>
                            <th scope="col">Expires</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($invitations as $inv) { ?>
                        <tr>
                            <td><?php echo g2ml_sanitiseOutput($inv['email']); ?></td>
                            <td><span class="badge bg-secondary"><?php echo g2ml_sanitiseOutput($inv['role']); ?></span></td>
                            <td><?php echo g2ml_sanitiseOutput($inv['inviterName'] ?? 'Unknown'); ?></td>
                            <td>
                                <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($inv['expiresAt'])); // UTC, marked as UTC. ?>">
                                    <?php echo g2ml_sanitiseOutput(g2ml_userDate($inv['expiresAt'])); // In the person's time zone (#353). ?>
                                </time>
                            </td>
                            <td>
                                <form action="/org/members" method="POST" class="d-inline"
                                      onsubmit="return confirm('Cancel this invitation?');">
                                    <?php echo g2ml_csrfField('org_invite_cancel_' . (int) $inv['invitationUID']); ?>
                                    <input type="hidden" name="action_type" value="cancel_invitation">
                                    <input type="hidden" name="invitation_uid" value="<?php echo (int) $inv['invitationUID']; ?>">
                                    <button type="submit" class="btn btn-outline-secondary btn-sm">
                                        <i class="fas fa-times" aria-hidden="true"></i> Cancel
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php } ?>
        </div>

    </div>
</section>
