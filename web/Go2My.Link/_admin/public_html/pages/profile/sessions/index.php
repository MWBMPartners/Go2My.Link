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
 * 🖥️ Go2My.Link — Active Sessions (Admin Dashboard)
 * ============================================================================
 *
 * Session management page. Lists all active sessions with device info, IP,
 * and last activity. Users can revoke individual sessions or all other sessions.
 *
 * Every message is translatable (#372). On a test site the page lists and
 * signs out only the sign-ins made on that test site, never the live ones
 * (#380, session.php → g2ml_signInDevicesScope()).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.6.0
 * @since      Phase 4
 * ============================================================================
 */

// Choose the page title: the translated text when translations are loaded, else English.
if (function_exists('__')) {
    $pageTitle = __('sessions.title');
} else {
    $pageTitle = 'Active Sessions';
}
if (function_exists('__')) {
    $pageDesc = __('sessions.description');
} else {
    $pageDesc = 'View and manage your active sessions.';
}

// Find out who is signed in, because only their own sign-ins may be listed or ended.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];

// Which sign-ins this copy may list and end (#380).
$sessionsScope = g2ml_signInDevicesScopeNow()['scope'];

// Whether this is a test site, whose page shows only its own sign-ins (#380).
$sessionsOnTestSite = ($sessionsScope !== 'all');

// A test site without migration 058 cannot tell its own sign-ins from the live
// ones, so it shows and ends none, and says why (#382).
$sessionsCannotTell = ($sessionsScope === 'none');
$sessionsCannotTellText = g2ml_words('sessions.test_site_cannot_tell', 'This test site cannot yet tell its own sign-ins from those on the live site, because a database update (number 058) has not been applied. So it lists none and signs none out, and nothing was changed. To see or sign out your devices, use this page on the live site.');

// ============================================================================
// Handle session revocation (POST)
// ============================================================================

// Start with the message kept from the last change (shown after the redirect), if there is one.
if (isset($GLOBALS['_g2ml_saved']['message']))
{
    $sessionsSavedMessage = $GLOBALS['_g2ml_saved']['message']; // The message kept from the last change.
}
else
{
    $sessionsSavedMessage = ''; // Nothing was kept, so there is no message.
}
$actionSuccess = (string) $sessionsSavedMessage; // Always text, never null.
$actionError   = '';

// A submitted form: work out which button was pressed and check its security token.
if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // Take the security token, the action and the session number from the form; a missing one counts as empty (or zero).
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // The token the form carried.
    }
    else
    {
        $csrfToken = ''; // The form carried none.
    }
    if (isset($_POST['action']))
    {
        $action = $_POST['action']; // The button pressed.
    }
    else
    {
        $action = ''; // None sent.
    }
    if (isset($_POST['session_uid']))
    {
        $postedSessionUID = $_POST['session_uid']; // The session the button was for.
    }
    else
    {
        $postedSessionUID = 0; // None sent.
    }
    $sessionUID = (int) $postedSessionUID; // Always a whole number.

    // ========================================================================
    // 🔒 #147 — CSRF form-name namespacing
    // ========================================================================
    // "Revoke" is rendered once PER ROW (one form per session), so its CSRF
    // token must be namespaced by the row's own sessionUID. Otherwise
    // g2ml_generateCSRFToken() (which keeps only the newest few tokens per
    // form name, see security.php) pushes out earlier rows' tokens as the
    // loop renders later rows' forms. Before #291 it kept only ONE token per
    // name, so only the LAST-rendered row's action would validate — which
    // also meant "Sign Out All Others" (rendered above the list) always
    // failed as soon as the list below it rendered any session row, because
    // that row's token silently replaced its own. "Sign Out
    // All Others" now keeps its own distinct, stable form name instead of
    // sharing one with every row.
    // ========================================================================

    // Work out the name of the form's security token from the action.
    if ($action === 'revoke_one')
    {
        $csrfFormName = 'session_revoke_' . $sessionUID;
    }
    elseif ($action === 'revoke_all_others')
    {
        $csrfFormName = 'sessions_revoke_all_others';
    }
    else
    {
        $csrfFormName = '';
    }

    // Refuse the action when it cannot work here, is unknown, or has a bad token; otherwise carry it out.
    if ($sessionsCannotTell)
    {
        // Nothing can be ended here, and "try again" would never help (#382).
        $actionError = $sessionsCannotTellText;
    }
    elseif ($csrfFormName === '')
    {
        $actionError = g2ml_words('errors.unknown_action', 'That action was not recognised, so nothing was changed. Reload the page and try again.');
    }
    elseif (!g2ml_validateCSRFToken($csrfToken, $csrfFormName))
    {
        // The token was old, used or missing (#372: was English only).
        $actionError = g2ml_words('sessions.error_expired', 'This page had been open too long, so nothing was changed. Please try again.');
    }
    else
    {
        // --------------------------------------------------------------------
        // Revoke a single session
        // --------------------------------------------------------------------
        if ($action === 'revoke_one')
        {
            // $sessionUID was already parsed above to build the namespaced
            // CSRF form name for this row; reused here unchanged.
            if ($sessionUID <= 0)
            {
                $actionError = g2ml_words('errors.session_unknown', 'That device could not be identified. Reload this page and try again.');
            }
            else
            {
                // On a test site, only a sign-in made there can be ended (#380).
                $revoked = revokeSession($sessionUID, $userUID, true);

                if ($revoked)
                {
                    // Said in words that can be translated (#372).
                    $actionSuccess = g2ml_words('sessions.revoked_one', 'That device has been signed out.');

                    // Record the sign-out in the activity log.
                    logActivity('revoke_session', 'success', 200, [
                        'userUID' => $userUID,
                        'logData' => ['sessionUID' => $sessionUID],
                    ]);
                }
                else
                {
                    $actionError = g2ml_words('errors.session_revoke', 'That device was not signed out. It may already have been signed out: reload this page to check.');
                }
            }
        }

        // --------------------------------------------------------------------
        // Revoke all other sessions
        // --------------------------------------------------------------------
        elseif ($action === 'revoke_all_others')
        {
            // This device's own sign-in token; blank when there is none.
            if (isset($_SESSION['session_token']))
            {
                $currentToken = $_SESSION['session_token']; // The token held.
            }
            else
            {
                $currentToken = ''; // None held.
            }

            // Without it, the other devices cannot be told apart from this one.
            if ($currentToken === '')
            {
                // This device's sign-in cannot be told apart (#372: was English only).
                $actionError = g2ml_words('sessions.error_no_current', 'This device\'s sign-in could not be identified, so nothing was changed. Sign out, sign in again and try once more.');
            }
            else
            {
                // On a test site, only the sign-ins made there are ended (#380).
                $count = revokeAllOtherSessions($userUID, $currentToken, true);

                // The database refused, so those devices are still signed in (#351).
                if ($count === false)
                {
                    // Say so.
                    $actionError = g2ml_words('errors.sessions_revoke_all', 'Your other devices were not signed out. Please try again. If it keeps happening, contact us.');

                    // Record the failure.
                    logActivity('revoke_all_sessions', 'failed', 500, [
                        // Whose account.
                        'userUID' => $userUID,
                    ]);
                }
                // Otherwise.
                else
                {
                    // Say how many were signed out, or that there were none (#372: was English only).
                    if ($count > 1) {
                        // More than one.
                        $actionSuccess = g2ml_words('sessions.revoked_many', '{count} other devices were signed out.', ['count' => (string) $count]);
                    } elseif ($count === 1) {
                        // Exactly one.
                        $actionSuccess = g2ml_words('sessions.revoked_other_one', '1 other device was signed out.');
                    } else {
                        // None were signed in.
                        $actionSuccess = g2ml_words('sessions.revoked_none', 'No other device was signed in.');
                    }

                    // This device gets a new sign-in token, so a copy of its
                    // "Keep me signed in" cookie stops working too (#368).
                    g2ml_signInRotateToken();

                    // Record the sign-out.
                    logActivity('revoke_all_sessions', 'success', 200, [
                        // Whose account.
                        'userUID' => $userUID,
                        // How many were ended.
                        'logData' => ['revoked_count' => $count],
                    ]);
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
// Fetch active sessions
// ============================================================================

// On a test site, only the sign-ins made there (#380).
$sessions = listUserSessions($userUID, true);

// The questions the two kinds of button ask before sending, as JavaScript text (#372).
$revokeAllQuestion = (string) json_encode(g2ml_words('sessions.revoke_all_confirm', 'Sign out of all other devices? You will stay signed in on this device.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$revokeOneQuestion = (string) json_encode(g2ml_words('sessions.revoke_one_confirm', 'Sign this device out?'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="sessions-heading">
    <div class="container">

        <!-- Breadcrumb -->
        <nav aria-label="<?php echo g2ml_sanitiseOutput(g2ml_words('sessions.breadcrumb_label', 'Where you are')); // The trail's name. ?>" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/profile"><?php echo g2ml_sanitiseOutput(g2ml_words('sessions.breadcrumb_profile', 'Profile')); // The profile page. ?></a></li>
                <li class="breadcrumb-item active" aria-current="page"><?php echo g2ml_sanitiseOutput(g2ml_words('sessions.breadcrumb_here', 'Signed-in devices')); // This page. ?></li>
            </ol>
        </nav>

        <div class="d-flex justify-content-between align-items-center mb-4">
            <h1 id="sessions-heading" class="h2 mb-0">
                <i class="fas fa-desktop" aria-hidden="true"></i>
                <?php /* Page heading, translated when possible. */ if (function_exists('__')) { echo __('sessions.heading'); } else { echo 'Active Sessions'; } ?>
            </h1>

            <?php /* Offer "sign out all others" only when there are others. */ if (count($sessions) > 1) { ?>
            <!-- Revoke All Others button -->
            <form action="/profile/sessions" method="POST" class="d-inline"
                  onsubmit="return confirm(<?php echo g2ml_sanitiseOutput($revokeAllQuestion); // JavaScript text, made safe for the attribute. ?>);">
                <?php echo g2ml_csrfField('sessions_revoke_all_others'); ?>
                <input type="hidden" name="action" value="revoke_all_others">
                <button type="submit" class="btn btn-outline-danger btn-sm">
                    <i class="fas fa-sign-out-alt" aria-hidden="true"></i> <?php echo g2ml_sanitiseOutput(g2ml_words('sessions.revoke_all_button', 'Sign out all other devices')); // The button's words. ?>
                </button>
            </form>
            <?php } ?>
        </div>

        <p class="text-body-secondary mb-4">
            <?php /* Introduction, translated when possible. */ if (function_exists('__')) { echo __('sessions.intro'); } else { echo 'These are the devices currently signed in to your account. If you see a device you don\'t recognise, revoke it and change your password.'; } ?>
        </p>

        <?php if ($sessionsCannotTell) { // A test site that cannot tell: say why nothing is listed (#382). ?>
        <div class="alert alert-warning" role="status"><?php echo g2ml_sanitiseOutput($sessionsCannotTellText); // The reason. ?></div>
        <?php } elseif ($sessionsOnTestSite) { // A test site: say what it leaves out (#380). ?>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_words('sessions.test_site_note', 'This is a test site, so only the sign-ins made on this test site are shown and signed out here. To see or sign out your other devices, use this page on the live site.')); // Why the list is shorter. ?></p>
        <?php } // End of the test-site note. ?>

        <!-- Alerts -->
        <?php /* Show the success message only when there is one. */ if ($actionSuccess !== '') { ?>
        <div class="alert alert-success" role="status">
            <i class="fas fa-check-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionSuccess); ?>
        </div>
        <?php } ?>

        <?php if ($actionError !== '' && $actionError !== $sessionsCannotTellText) { // The "cannot tell" reason is already shown. ?>
        <div class="alert alert-danger" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionError); ?>
        </div>
        <?php } ?>

        <!-- ============================================================== -->
        <!-- Sessions List                                                   -->
        <!-- ============================================================== -->

        <?php if ($sessionsCannotTell) { // The reason is given above; "none found" would be untrue (#382). ?>

        <?php /* No sign-ins found: say so plainly. */ } elseif (empty($sessions)) { ?>
        <div class="alert alert-info" role="status">
            <i class="fas fa-info-circle" aria-hidden="true"></i> <?php echo g2ml_sanitiseOutput(g2ml_words('sessions.none', 'No signed-in devices were found.')); // Said plainly. ?>
        </div>

        <?php /* There are sign-ins to list: one card for each. */ } else { ?>
        <div class="row g-3">
            <?php foreach ($sessions as $session) { ?>
            <div class="col-12">
                <div class="card shadow-sm <?php if ($session['isCurrent']) { echo 'border-primary'; } ?>">
                    <div class="card-body">
                        <div class="row align-items-center">

                            <!-- Device icon + info -->
                            <div class="col-md-6">
                                <div class="d-flex align-items-start">
                                    <div class="me-3 text-body-secondary" style="font-size: 1.5rem;">
                                        <?php
                                        // Choose icon based on device info
                                        if (isset($session['deviceInfo']))
                                        {
                                            $deviceInfo = $session['deviceInfo']; // The description saved for the device.
                                        }
                                        else
                                        {
                                            $deviceInfo = ''; // None saved.
                                        }
                                        $deviceIcon = 'fa-desktop';

                                        // iOS or Android gets the phone icon; otherwise iPad or Tablet gets the tablet icon; anything else keeps the desktop icon.
                                        if (stripos($deviceInfo, 'iOS') !== false || stripos($deviceInfo, 'Android') !== false)
                                        {
                                            $deviceIcon = 'fa-mobile-alt';
                                        }
                                        elseif (stripos($deviceInfo, 'iPad') !== false || stripos($deviceInfo, 'Tablet') !== false)
                                        {
                                            $deviceIcon = 'fa-tablet-alt';
                                        }

                                        // Show the saved description, or a plain "Unknown device" when there is none.
                                        if ($deviceInfo)
                                        {
                                            $deviceInfoDisplay = $deviceInfo;
                                        }
                                        else
                                        {
                                            // No description was saved (#372: was English only).
                                            $deviceInfoDisplay = g2ml_words('sessions.unknown_device', 'Unknown device');
                                        }
                                        ?>
                                        <i class="fas <?php echo $deviceIcon; ?>" aria-hidden="true"></i>
                                    </div>
                                    <div>
                                        <h2 class="h6 mb-1">
                                            <?php echo g2ml_sanitiseOutput($deviceInfoDisplay); ?>
                                            <?php if ($session['isCurrent']) { ?>
                                            <span class="badge bg-primary ms-1"><?php echo g2ml_sanitiseOutput(g2ml_words('sessions.this_device', 'This device')); // The badge. ?></span>
                                            <?php } ?>
                                        </h2>
                                        <p class="text-body-secondary small mb-0">
                                            <i class="fas fa-map-marker-alt fa-fw" aria-hidden="true"></i>
                                            <?php echo g2ml_sanitiseOutput(g2ml_words('sessions.address', 'Internet address: {address}', ['address' => (string) $session['ipMasked']])); // Part of the address only. ?>
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <!-- Activity info -->
                            <div class="col-md-3">
                                <p class="small text-body-secondary mb-1">
                                    <strong><?php echo g2ml_sanitiseOutput(g2ml_words('sessions.last_active', 'Last used:')); // The label. ?></strong><br>
                                    <?php
                                    // Say how long ago the device was last used, or "Unknown" when that is not recorded.
                                    if ($session['lastActivityAt'])
                                    {
                                        $lastActive = strtotime($session['lastActivityAt']);
                                        $diff = time() - $lastActive;

                                        if ($diff < 60)
                                        {
                                            // Within the last minute.
                                            echo g2ml_sanitiseOutput(g2ml_words('sessions.just_now', 'Just now'));
                                        }
                                        elseif ($diff < 3600)
                                        {
                                            // Minutes ago.
                                            echo g2ml_sanitiseOutput(g2ml_words('sessions.minutes_ago', '{count} min ago', ['count' => (string) floor($diff / 60)]));
                                        }
                                        elseif ($diff < 86400)
                                        {
                                            // Hours ago.
                                            echo g2ml_sanitiseOutput(g2ml_words('sessions.hours_ago', '{count} hr ago', ['count' => (string) floor($diff / 3600)]));
                                        }
                                        else
                                        {
                                            // In the person's time zone (#353).
                                            echo g2ml_sanitiseOutput(g2ml_userDateTime($session['lastActivityAt']));
                                        }
                                    }
                                    else
                                    {
                                        // Not recorded.
                                        echo g2ml_sanitiseOutput(g2ml_words('sessions.unknown', 'Unknown'));
                                    }
                                    ?>
                                </p>
                                <p class="small text-body-secondary mb-0">
                                    <strong><?php echo g2ml_sanitiseOutput(g2ml_words('sessions.signed_in', 'Signed in:')); // The label. ?></strong><br>
                                    <?php /* The date and time of sign-in, or "Unknown". */ if ($session['createdAt']) { echo g2ml_sanitiseOutput(g2ml_userDateTime($session['createdAt'])); /* In the person's time zone (#353). */ } else { echo g2ml_sanitiseOutput(g2ml_words('sessions.unknown', 'Unknown')); /* Not recorded. */ } ?>
                                </p>
                            </div>

                            <!-- Actions -->
                            <div class="col-md-3 text-md-end mt-2 mt-md-0">
                                <?php if ($session['isCurrent']) { ?>
                                <span class="text-body-secondary small">
                                    <i class="fas fa-check-circle text-success" aria-hidden="true"></i> <?php echo g2ml_sanitiseOutput(g2ml_words('sessions.current', 'You are using this one')); // The current device. ?>
                                </span>
                                <?php /* Any other device gets its own sign-out button. */ } else { ?>
                                <form action="/profile/sessions" method="POST" class="d-inline"
                                      onsubmit="return confirm(<?php echo g2ml_sanitiseOutput($revokeOneQuestion); // JavaScript text, made safe for the attribute. ?>);">
                                    <?php echo g2ml_csrfField('session_revoke_' . (int) $session['sessionUID']); ?>
                                    <input type="hidden" name="action" value="revoke_one">
                                    <input type="hidden" name="session_uid" value="<?php echo (int) $session['sessionUID']; ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm">
                                        <i class="fas fa-times" aria-hidden="true"></i> <?php echo g2ml_sanitiseOutput(g2ml_words('sessions.revoke_button', 'Sign out')); // The button's words. ?>
                                    </button>
                                </form>
                                <?php } ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <?php } ?>
        </div>

        <p class="text-body-secondary small mt-3">
            <i class="fas fa-info-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput(g2ml_words('sessions.count', 'Signed-in devices shown: {count}.', ['count' => (string) count($sessions)])); // How many. ?>
            <?php echo g2ml_sanitiseOutput(g2ml_words('sessions.expiry_note', 'A sign-in ends by itself when it is not used for a while.')); // What happens to old ones. ?>
        </p>
        <?php } ?>

        <!-- Back to profile -->
        <div class="mt-4">
            <a href="/profile" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> <?php echo g2ml_sanitiseOutput(g2ml_words('sessions.back', 'Back to your profile')); // The way back. ?>
            </a>
        </div>
    </div>
</section>
