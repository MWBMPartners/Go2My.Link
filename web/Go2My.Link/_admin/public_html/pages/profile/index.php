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
 * 👤 Go2My.Link — User Profile (Admin Dashboard)
 * ============================================================================
 *
 * User profile page with personal info editing and password change sections.
 * Each section has its own CSRF-protected form.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.5.0
 * @since      Phase 4
 * ============================================================================
 */

// Choose the page title: the translated text when translations are loaded, else English.
if (function_exists('__')) {
    $pageTitle = __('profile.title');
} else {
    $pageTitle = 'Profile';
}
if (function_exists('__')) {
    $pageDesc = __('profile.description');
} else {
    $pageDesc = 'Manage your account settings.';
}

// Find out who is signed in, because only their own profile may be shown or changed.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];

// Fetch full user data from DB (session may not have everything)
$userData = dbSelectOne(
    "SELECT userUID, firstName, lastName, displayName, email, timezone, avatarPath,
            createdAt
     FROM tblUsers WHERE userUID = ? LIMIT 1",
    'i',
    [$userUID]
);

// No row (or a database failure): show a plain message and stop the page here.
if ($userData === null || $userData === false)
{
    echo '<div class="container py-5"><div class="alert alert-danger" role="alert">User data not found.</div></div>';
    return;
}

// ============================================================================
// Handle profile info update
// ============================================================================

// Show "Profile updated" when the last change was saved just before the redirect.
$infoSuccess = !empty($GLOBALS['_g2ml_saved']['info']);
$infoError   = '';
// True when a save was refused, so the boxes keep what was typed (#337, WCAG 3.3.7).
$keepInfo = false; // Nothing to keep.
// The profile form's fields that may be put back after a refusal (D-094).
$refillFields = ['first_name', 'last_name', 'display_name', 'timezone', 'form_type'];

// A visit after signing in again: what was typed into the profile form when
// the sign-in ran out is put back, once, for the same account (D-094).
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$infoSuccess && g2ml_formRefillPosted($refillFields, ['form_type' => 'profile_info']))
{
    $keepInfo  = true; // The boxes show what was typed.
    $infoError = g2ml_formRefillNotice(); // Says what happened.
}

// The profile form was sent: check the security token, then validate and save.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_type']) && $_POST['form_type'] === 'profile_info')
{
    // Take the security token from the form; an empty one will fail the check below.
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // The token the form carried.
    }
    else
    {
        $csrfToken = ''; // The form carried none.
    }

    // Refuse the change when the token is wrong or missing.
    if (!g2ml_validateCSRFToken($csrfToken, 'profile_info_form'))
    {
        // Put back what passes the checks in form_refill.php (D-094).
        $keepInfo = g2ml_formRefillPosted($refillFields, ['form_type' => 'profile_info']);

        if ($keepInfo) // Put back: say so.
        {
            $infoError = g2ml_formRefillNotice();
        }
        else // Not put back: the usual words.
        {
            $infoError = g2ml_words('form.error_session', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        // The token is good; keep the typing until a save works.
        $keepInfo = true; // Switched on.

        // Take each typed value from the form; a box that was not sent counts as empty.
        if (isset($_POST['first_name']))
        {
            $postedFirstName = $_POST['first_name']; // As sent.
        }
        else
        {
            $postedFirstName = ''; // Not sent.
        }
        if (isset($_POST['last_name']))
        {
            $postedLastName = $_POST['last_name']; // As sent.
        }
        else
        {
            $postedLastName = ''; // Not sent.
        }
        if (isset($_POST['display_name']))
        {
            $postedDisplayName = $_POST['display_name']; // As sent.
        }
        else
        {
            $postedDisplayName = ''; // Not sent.
        }
        if (isset($_POST['timezone']))
        {
            $postedTimezone = $_POST['timezone']; // As sent.
        }
        else
        {
            $postedTimezone = 'UTC'; // Not sent: the default zone.
        }

        // Remove HTML tags and blank characters from the ends of each value.
        $firstName   = trim(g2ml_sanitiseInput($postedFirstName));
        $lastName    = trim(g2ml_sanitiseInput($postedLastName));
        $displayName = trim(g2ml_sanitiseInput($postedDisplayName));
        $timezone    = trim(g2ml_sanitiseInput($postedTimezone));

        // The full list, plus whatever is already stored, so that saving the
        // form never changes a zone the person did not touch (#293).
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true) && $timezone !== (string) $userData['timezone'])
        {
            $infoError = g2ml_words('errors.timezone', 'Choose a time zone from the list.');
        }
        elseif ($firstName === '' || $lastName === '')
        {
            // Shown above the form when either name is left empty.
            $infoError = g2ml_words('profile.error_name_required', 'First name and last name are required.');
        }
        else
        {
            // An empty display name defaults to the first and last name.
            if ($displayName === '')
            {
                $displayName = $firstName . ' ' . $lastName;
            }

            // Save the new values for this account.
            $result = dbUpdate(
                "UPDATE tblUsers SET firstName = ?, lastName = ?, displayName = ?, timezone = ? WHERE userUID = ?",
                'ssssi',
                [$firstName, $lastName, $displayName, $timezone, $userUID]
            );

            // The save worked: refresh the session and the page's own copy. Otherwise show an error.
            if ($result !== false)
            {
                // Update session
                $_SESSION['user_first_name']   = $firstName;
                $_SESSION['user_last_name']    = $lastName;
                $_SESSION['user_display_name'] = $displayName;
                $_SESSION['user_timezone']     = $timezone;

                // Refresh local data
                $userData['firstName']   = $firstName;
                $userData['lastName']    = $lastName;
                $userData['displayName'] = $displayName;
                $userData['timezone']    = $timezone;

                $infoSuccess = true;
                // Saved, so the boxes show what is stored.
                $keepInfo = false; // Nothing to keep.
                $GLOBALS['_g2ml_after_save'] = ['info' => true];

                logActivity('update_profile', 'success', 200, ['userUID' => $userUID]); // Record the change in the activity log.
            }
            else
            {
                $infoError = g2ml_words('errors.profile_update', 'Your profile changes were not saved. Please try again. If it keeps happening, contact us.');
            }
        }
    }
}

// ============================================================================
// Handle password change
// ============================================================================

// Show "Password changed" when the last change was saved just before the redirect.
$pwSuccess = !empty($GLOBALS['_g2ml_saved']['password']);
$pwError   = '';
$confirmError = '';

// The password form was sent: check the security token, then change the password.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_type']) && $_POST['form_type'] === 'change_password')
{
    // Take the security token from the form; an empty one will fail the check below.
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // The token the form carried.
    }
    else
    {
        $csrfToken = ''; // The form carried none.
    }

    // Refuse the change when the token is wrong or missing.
    if (!g2ml_validateCSRFToken($csrfToken, 'change_password_form'))
    {
        $pwError = 'Session expired. Please try again.';
    }
    else
    {
        // Take the three typed passwords from the form; a box that was not sent counts as empty.
        if (isset($_POST['current_password']))
        {
            $currentPassword = $_POST['current_password']; // As sent.
        }
        else
        {
            $currentPassword = ''; // Not sent.
        }
        if (isset($_POST['new_password']))
        {
            $newPassword = $_POST['new_password']; // As sent.
        }
        else
        {
            $newPassword = ''; // Not sent.
        }
        if (isset($_POST['confirm_password']))
        {
            $confirmPassword = $_POST['confirm_password']; // As sent.
        }
        else
        {
            $confirmPassword = ''; // Not sent.
        }

        // The two new passwords must match before anything is changed.
        if ($newPassword !== $confirmPassword)
        {
            $pwError      = g2ml_words('register.error_password_mismatch', 'Passwords do not match.');
            $confirmError = $pwError;
        }
        else
        {
            // Try the change; it checks the current password itself.
            $result = changePassword($userUID, $currentPassword, $newPassword);

            // Say it worked, or show the reason it did not.
            if ($result['success'])
            {
                $pwSuccess = true;
                $GLOBALS['_g2ml_after_save'] = ['password' => true];
            }
            else
            {
                $pwError = $result['error'];
            }
        }
    }
}
// ============================================================================
// What the "Personal Information" boxes show (#337, WCAG 3.3.7)
// ============================================================================
// Normally the stored profile; after a refused save, what was typed. Passwords
// are never put back into a page.
$shown = [ // The stored values.
    'firstName'   => (string) $userData['firstName'], // First name.
    'lastName'    => (string) $userData['lastName'], // Last name.
    'displayName' => (string) $userData['displayName'], // Display name, or empty.
    'timezone'    => (string) $userData['timezone'], // Time zone.
];

if ($keepInfo) // A refused save.
{
    $shown['firstName']   = g2ml_postedText('first_name'); // As typed.
    $shown['lastName']    = g2ml_postedText('last_name'); // As typed.
    $shown['displayName'] = g2ml_postedText('display_name'); // As typed.

    // A zone that is not in the list cannot be shown as chosen, so the stored one stays.
    if (in_array(g2ml_postedText('timezone'), DateTimeZone::listIdentifiers(), true)) // A real zone.
    {
        $shown['timezone'] = g2ml_postedText('timezone'); // The choice made.
    }
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="profile-heading">
    <div class="container">
        <h1 id="profile-heading" class="h2 mb-4">
            <i class="fas fa-user-cog" aria-hidden="true"></i>
            <?php /* Page heading, translated when possible. */ if (function_exists('__')) { echo __('profile.heading'); } else { echo 'Profile Settings'; } ?>
        </h1>

        <div class="row g-4">
            <!-- ============================================================== -->
            <!-- Personal Information                                            -->
            <!-- ============================================================== -->
            <div class="col-lg-6">
                <div class="card shadow-sm h-100">
                    <div class="card-header">
                        <h2 class="h5 mb-0">
                            <i class="fas fa-id-card" aria-hidden="true"></i> Personal Information
                        </h2>
                    </div>
                    <div class="card-body">

                        <?php /* Show the success note only after a save. */ if ($infoSuccess) { ?>
                        <div class="alert alert-success" role="status">
                            <i class="fas fa-check-circle" aria-hidden="true"></i> Profile updated.
                        </div>
                        <?php } ?>

                        <?php /* Show the error note only when there is an error. */ if ($infoError !== '') { ?>
                        <div class="alert alert-danger" role="alert">
                            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput($infoError); ?>
                        </div>
                        <?php } ?>

                        <form action="/profile" method="POST" novalidate>
                            <?php echo g2ml_csrfField('profile_info_form'); // The hidden security token for this form. ?>
                            <input type="hidden" name="form_type" value="profile_info">

                            <div class="row">
                                <div class="col-md-6">
                                    <?php
                                    echo formField([
                                        'id'           => 'first-name',
                                        'name'         => 'first_name',
                                        'label'        => 'First Name',
                                        'type'         => 'text',
                                        'required'     => true,
                                        'autocomplete' => 'given-name',
                                        'value'        => $shown['firstName'], // Stored, or as typed.
                                    ]);
                                    ?>
                                </div>
                                <div class="col-md-6">
                                    <?php
                                    echo formField([
                                        'id'           => 'last-name',
                                        'name'         => 'last_name',
                                        'label'        => 'Last Name',
                                        'type'         => 'text',
                                        'required'     => true,
                                        'autocomplete' => 'family-name',
                                        'value'        => $shown['lastName'], // Stored, or as typed.
                                    ]);
                                    ?>
                                </div>
                            </div>

                            <?php
                            echo formField([
                                'id'       => 'display-name',
                                'name'     => 'display_name',
                                'label'    => 'Display Name',
                                'autocomplete' => 'nickname', // What the box is for (1.3.5).
                                'type'     => 'text',
                                'required' => false,
                                'helpText' => 'How your name appears to others. Defaults to First + Last name.',
                                'value'    => $shown['displayName'], // Stored, or as typed.
                            ]);
                            ?>

                            <!-- Email (read-only) -->
                            <div class="mb-3">
                                <label for="email-address" class="form-label">Email Address</label>
                                <input type="email" class="form-control" id="email-address" value="<?php echo g2ml_sanitiseOutput($userData['email']); // The address, shown but not editable. ?>" readonly disabled>
                                <!-- Only a confirmed address can be signed in (#350). -->
                                <small class="text-success"><i class="fas fa-check-circle" aria-hidden="true"></i> Verified</small>
                            </div>

                            <!-- Timezone -->
                            <div class="mb-3">
                                <label for="timezone" class="form-label">Timezone</label>
                                <select class="form-select" id="timezone" name="timezone" aria-describedby="timezone-help">
                                    <?php
                                    // The list of zones, then the zone stored for this person (empty when none).
                                    $timezones      = DateTimeZone::listIdentifiers();
                                    if (isset($userData['timezone']))
                                    {
                                        $storedTimezoneValue = $userData['timezone']; // The stored zone.
                                    }
                                    else
                                    {
                                        $storedTimezoneValue = ''; // None stored.
                                    }
                                    $storedTimezone = (string) $storedTimezoneValue; // Always text.

                                    // A stored zone that is not in the list is added at the top, so saving never changes it.
                                    if ($storedTimezone !== '' && !in_array($storedTimezone, $timezones, true)) {
                                        array_unshift($timezones, $storedTimezone);
                                    }

                                    // One option for each zone.
                                    foreach ($timezones as $tz) {
                                    ?>
                                    <option value="<?php echo g2ml_sanitiseOutput($tz); ?>" <?php if ($shown['timezone'] === $tz) { echo 'selected'; } // Stored, or as chosen. ?>>
                                        <?php echo g2ml_sanitiseOutput($tz); ?>
                                    </option>
                                    <?php } ?>
                                </select>
                                <div id="timezone-help" class="form-text"><?php echo g2ml_sanitiseOutput(g2ml_words('profile.timezone_help', 'Used for the dates and times shown on your dashboard, and for the ones you type there. Daily statistics, downloaded files, the API and e-mails use UTC.')); // What the setting does (#353). ?></div>
                            </div>

                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save" aria-hidden="true"></i> Save Changes
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- ============================================================== -->
            <!-- Change Password                                                 -->
            <!-- ============================================================== -->
            <div class="col-lg-6">
                <div class="card shadow-sm">
                    <div class="card-header">
                        <h2 class="h5 mb-0">
                            <i class="fas fa-key" aria-hidden="true"></i> Change Password
                        </h2>
                    </div>
                    <div class="card-body">

                        <?php /* Show the success note only after a change. */ if ($pwSuccess) { ?>
                        <div class="alert alert-success" role="status">
                            <i class="fas fa-check-circle" aria-hidden="true"></i> Password changed. Other sessions have been signed out.
                        </div>
                        <?php } ?>

                        <?php /* Show the error note only when there is an error. */ if ($pwError !== '') { ?>
                        <div class="alert alert-danger" role="alert">
                            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput($pwError); ?>
                        </div>
                        <?php } ?>

                        <form action="/profile" method="POST" novalidate>
                            <?php echo g2ml_csrfField('change_password_form'); // The hidden security token for this form. ?>
                            <input type="hidden" name="form_type" value="change_password">

                            <?php
                            // The three password boxes: current, new and the new one again.
                            echo formField([
                                'id'           => 'current-password',
                                'name'         => 'current_password',
                                'label'        => 'Current Password',
                                'type'         => 'password',
                                'required'     => true,
                                'autocomplete' => 'current-password',
                            ]);

                            // The box for the new password, with the rule it must meet.
                            echo formField([
                                'id'           => 'new-password',
                                'name'         => 'new_password',
                                'label'        => 'New Password',
                                'type'         => 'password',
                                'required'     => true,
                                'autocomplete' => 'new-password',
                                'helpText'     => 'Minimum 8 characters with at least one uppercase letter, one lowercase letter, and one number.',
                            ]);

                            // The box for typing the new password again, with any mismatch error.
                            echo formField([
                                'id'           => 'confirm-password',
                                'error'        => $confirmError,
                                'name'         => 'confirm_password',
                                'label'        => 'Confirm New Password',
                                'type'         => 'password',
                                'required'     => true,
                                'autocomplete' => 'new-password',
                            ]);
                            ?>

                            <button type="submit" class="btn btn-warning">
                                <i class="fas fa-key" aria-hidden="true"></i> Change Password
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Sessions Link Card -->
                <div class="card shadow-sm mt-4">
                    <div class="card-body d-flex justify-content-between align-items-center">
                        <div>
                            <h3 class="h6 mb-1"><i class="fas fa-desktop" aria-hidden="true"></i> Active Sessions</h3>
                            <p class="text-body-secondary small mb-0">View and manage devices signed in to your account.</p>
                        </div>
                        <a href="/profile/sessions" class="btn btn-outline-primary btn-sm">
                            Manage <i class="fas fa-arrow-right" aria-hidden="true"></i>
                        </a>
                    </div>
                </div>

                <!-- Display Settings Link Card (#354) -->
                <div class="card shadow-sm mt-4">
                    <div class="card-body d-flex justify-content-between align-items-center">
                        <div>
                            <h3 class="h6 mb-1"><i class="fas fa-circle-half-stroke" aria-hidden="true"></i> <?php echo g2ml_sanitiseOutput(g2ml_words('profile.display_heading', 'Display settings')); // The card's title. ?></h3>
                            <p class="text-body-secondary small mb-0"><?php echo g2ml_sanitiseOutput(g2ml_words('profile.display_text', 'Choose light or dark colours, contrast, colour-blind friendly colours and how much the pages move.')); // What the page does. ?></p>
                        </div>
                        <a href="/display" class="btn btn-outline-primary btn-sm">
                            <?php echo g2ml_sanitiseOutput(g2ml_words('profile.display_button', 'Change')); // The button. ?> <i class="fas fa-arrow-right" aria-hidden="true"></i>
                        </a>
                    </div>
                </div>

                <!-- Account Info -->
                <div class="card shadow-sm mt-4">
                    <div class="card-body">
                        <h3 class="h6 mb-2"><i class="fas fa-info-circle" aria-hidden="true"></i> Account Info</h3>
                        <p class="text-body-secondary small mb-1">
                            <strong>Member since:</strong>
                            <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($userData['createdAt'])); // UTC, marked as UTC. ?>">
                                <?php echo g2ml_sanitiseOutput(g2ml_userDate($userData['createdAt'])); // In the person's time zone (#353). ?>
                            </time>
                        </p>
                        <p class="text-body-secondary small mb-0">
                            <strong>Account Types:</strong>
                            <?php
                            // The account types this person holds, when that function is loaded.
                            if (function_exists('getUserAccountTypes'))
                            {
                                $profileTypes = getUserAccountTypes($currentUser['userUID'], $currentUser['orgHandle']);
                            }
                            else
                            {
                                $profileTypes = [];
                            }

                            // Show the account type names when there are any, otherwise the role.
                            if (!empty($profileTypes))
                            {
                                $typeNames = array_column($profileTypes, 'accountTypeName');
                                echo g2ml_sanitiseOutput(implode(', ', $typeNames));
                            }
                            else
                            {
                                echo g2ml_sanitiseOutput($currentUser['role']);
                            }
                            ?>
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
