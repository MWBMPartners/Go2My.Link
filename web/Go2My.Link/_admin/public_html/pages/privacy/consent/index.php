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
 * 🔒 Go2My.Link — Cookie Consent Preferences (Admin Dashboard)
 * ============================================================================
 *
 * Allows the user to view and update their cookie consent preferences for
 * each category (essential, analytics, functional, marketing). Essential
 * cookies are always enabled and cannot be toggled off.
 *
 * Below the form, a consent history table shows the full audit trail of
 * all consent decisions.
 *
 * @package    Go2My.Link
 * @subpackage AdminDashboard
 * @version    0.7.0
 * @since      Phase 6
 * ============================================================================
 */

requireAuth(); // Only a signed-in person may change their cookie choices.

// Choose the page title: the translated text when translations are loaded, else English.
if (function_exists('__')) {
    $pageTitle = __('consent.title');
} else {
    $pageTitle = 'Cookie Preferences';
}
if (function_exists('__')) {
    $pageDesc = __('consent.description');
} else {
    $pageDesc = 'Manage your cookie consent preferences.';
}

// Find out who is signed in, because the history shown below is theirs.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];

// ============================================================================
// Handle consent preference update (POST)
// ============================================================================

// Start with the message kept from the last change (shown after the redirect), if there is one.
if (isset($GLOBALS['_g2ml_saved']['message']))
{
    $consentSavedMessage = $GLOBALS['_g2ml_saved']['message']; // The message kept from the last change.
}
else
{
    $consentSavedMessage = ''; // Nothing was kept, so there is no message.
}
$actionSuccess = (string) $consentSavedMessage; // Always text, never null.
$actionError   = '';

// A submitted form: check the security token, then record each answer.
if ($_SERVER['REQUEST_METHOD'] === 'POST')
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
    if (!g2ml_validateCSRFToken($csrfToken, 'consent_prefs'))
    {
        if (function_exists('__')) {
            $actionError = __('consent.error_csrf');
        } else {
            $actionError = 'Session expired. Please try again.';
        }
    }
    else
    {
        // The three optional kinds of cookie; essential cookies cannot be turned off.
        $categories = ['analytics', 'functional', 'marketing'];
        $choices    = []; // The answers, to put into effect in this browser.
        $updated    = 0;
        $errors     = 0;

        // Go through each optional kind of cookie and record the answer for it.
        foreach ($categories as $category)
        {
            $isEnabled = isset($_POST['consent_' . $category]) && $_POST['consent_' . $category] === '1';

            // Remember this answer for the consent cookie.
            $choices[$category] = $isEnabled;

            // A ticked box is saved as consent given; an unticked one as consent withdrawn.
            if ($isEnabled)
            {
                $result = g2ml_recordConsent($category, true, 'settings');
            }
            else
            {
                $result = g2ml_revokeConsent($category);
            }

            // Count the answers that were saved and the ones that failed.
            if ($result)
            {
                $updated++;
            }
            else
            {
                $errors++;
            }
        }

        // The consent cookie and the optional cookies follow the choice (#345).
        g2ml_applyConsentChoice($choices); // Writes the cookies.

        // Every answer was saved: say so and log it. Otherwise warn that the history is incomplete.
        if ($errors === 0)
        {
            if (function_exists('__')) {
                $actionSuccess = __('consent.success_updated');
            } else {
                $actionSuccess = 'Cookie preferences updated successfully.';
            }

            if (function_exists('logActivity'))
            {
                logActivity('consent_preferences_updated', 'success', 200, [
                    'userUID' => $userUID,
                ]);
            }
        }
        else
        {
            if (function_exists('__')) {
                $actionError = __('consent.error_history'); // The choice applies; the history is incomplete.
            } else {
                // The same message in English.
                $actionError = 'Your choice now applies in this browser, but we could not save all of it to your consent history. Please try again.';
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
// Fetch current consent summary and history
// ============================================================================

// Read the current answers and the history, when the consent functions are loaded.
if (function_exists('g2ml_getConsentSummary')) {
    $consentSummary = g2ml_getConsentSummary();
} else {
    $consentSummary = [];
}
if (function_exists('g2ml_getConsentHistory')) {
    $consentHistory = g2ml_getConsentHistory($userUID);
} else {
    $consentHistory = [];
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="consent-heading">
    <div class="container">

        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/privacy"><?php /* Breadcrumb text, translated when possible. */ if (function_exists('__')) { echo __('consent.breadcrumb_privacy'); } else { echo 'Privacy & Data'; } ?></a></li>
                <li class="breadcrumb-item active" aria-current="page"><?php if (function_exists('__')) { echo __('consent.breadcrumb_consent'); } else { echo 'Cookie Preferences'; } ?></li>
            </ol>
        </nav>

        <h1 id="consent-heading" class="h2 mb-4">
            <i class="fas fa-sliders-h" aria-hidden="true"></i>
            <?php /* Page heading, translated when possible. */ if (function_exists('__')) { echo __('consent.heading'); } else { echo 'Cookie Preferences'; } ?>
        </h1>

        <p class="text-body-secondary mb-4">
            <?php // The choice belongs to the browser, not the account (#345), and the words say so. ?>
            <?php if (function_exists('__')) { echo __('consent.intro_browser'); } else { echo 'Choose which types of cookies you allow in this browser. Other browsers and devices keep their own choice. Essential cookies are required for the site to function and cannot be disabled. A browser that asks not to be tracked keeps optional cookies off whatever you choose here.'; } ?>
        </p>

        <!-- Alerts -->
        <?php /* Show the success message only when there is one. */ if ($actionSuccess !== '') { ?>
        <div class="alert alert-success alert-dismissible fade show" role="status">
            <i class="fas fa-check-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionSuccess); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?php if (function_exists('__')) { echo __('consent.close'); } else { echo 'Close'; } ?>"></button>
        </div>
        <?php } ?>

        <?php /* Show the error message only when there is one. */ if ($actionError !== '') { ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionError); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?php if (function_exists('__')) { echo __('consent.close'); } else { echo 'Close'; } ?>"></button>
        </div>
        <?php } ?>

        <!-- ============================================================== -->
        <!-- Consent Preferences Form                                        -->
        <!-- ============================================================== -->
        <div class="card shadow-sm mb-4">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-cookie" aria-hidden="true"></i>
                    <?php /* Card heading, translated when possible. */ if (function_exists('__')) { echo __('consent.preferences_heading'); } else { echo 'Your Preferences'; } ?>
                </h2>
            </div>
            <div class="card-body">
                <form action="/privacy/consent" method="POST" novalidate>
                    <?php echo g2ml_csrfField('consent_prefs'); ?>

                    <!-- Essential (always on, disabled) -->
                    <div class="form-check form-switch mb-3 pb-3 border-bottom">
                        <input class="form-check-input" type="checkbox" role="switch"
                               id="consent-essential" checked disabled
                               aria-describedby="consent-essential-desc">
                        <label class="form-check-label fw-bold" for="consent-essential">
                            <i class="fas fa-lock text-secondary" aria-hidden="true"></i>
                            <?php /* Label for the always-on switch. */ if (function_exists('__')) { echo __('consent.essential_label'); } else { echo 'Essential Cookies'; } ?>
                            <span class="badge bg-secondary ms-1"><?php if (function_exists('__')) { echo __('consent.always_on'); } else { echo 'Always On'; } ?></span>
                        </label>
                        <div id="consent-essential-desc" class="form-text">
                            <?php if (function_exists('__')) { echo __('consent.essential_desc'); } else { echo 'Required for the site to function. Includes session management, CSRF protection, and authentication cookies.'; } ?>
                        </div>
                    </div>

                    <!-- Analytics -->
                    <div class="form-check form-switch mb-3 pb-3 border-bottom">
                        <input class="form-check-input" type="checkbox" role="switch"
                               id="consent-analytics" name="consent_analytics" value="1"
                               <?php /* Tick the box when analytics are already allowed. */ if (isset($consentSummary['analytics']) && $consentSummary['analytics'] === true) { echo 'checked'; } ?>
                               aria-describedby="consent-analytics-desc">
                        <label class="form-check-label fw-bold" for="consent-analytics">
                            <i class="fas fa-chart-bar text-primary" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('consent.analytics_label'); } else { echo 'Analytics Cookies'; } ?>
                        </label>
                        <div id="consent-analytics-desc" class="form-text">
                            <?php if (function_exists('__')) { echo __('consent.analytics_desc'); } else { echo 'Help us understand how visitors interact with the site by collecting anonymous usage statistics.'; } ?>
                        </div>
                    </div>

                    <!-- Functional -->
                    <div class="form-check form-switch mb-3 pb-3 border-bottom">
                        <input class="form-check-input" type="checkbox" role="switch"
                               id="consent-functional" name="consent_functional" value="1"
                               <?php /* Tick the box when functional cookies are already allowed. */ if (isset($consentSummary['functional']) && $consentSummary['functional'] === true) { echo 'checked'; } ?>
                               aria-describedby="consent-functional-desc">
                        <label class="form-check-label fw-bold" for="consent-functional">
                            <i class="fas fa-cogs text-primary" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('consent.functional_label'); } else { echo 'Functional Cookies'; } ?>
                        </label>
                        <div id="consent-functional-desc" class="form-text">
                            <?php if (function_exists('__')) { echo __('consent.functional_desc'); } else { echo 'Enable enhanced functionality and personalisation, such as remembering your preferences and settings.'; } ?>
                        </div>
                    </div>

                    <!-- Marketing -->
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch"
                               id="consent-marketing" name="consent_marketing" value="1"
                               <?php /* Tick the box when marketing cookies are already allowed. */ if (isset($consentSummary['marketing']) && $consentSummary['marketing'] === true) { echo 'checked'; } ?>
                               aria-describedby="consent-marketing-desc">
                        <label class="form-check-label fw-bold" for="consent-marketing">
                            <i class="fas fa-bullhorn text-primary" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('consent.marketing_label'); } else { echo 'Marketing Cookies'; } ?>
                        </label>
                        <div id="consent-marketing-desc" class="form-text">
                            <?php if (function_exists('__')) { echo __('consent.marketing_desc'); } else { echo 'Used to deliver relevant advertisements and measure their effectiveness. May be shared with third-party advertising partners.'; } ?>
                        </div>
                    </div>

                    <div class="mt-4">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save" aria-hidden="true"></i>
                            <?php /* Label of the save button. */ if (function_exists('__')) { echo __('consent.save_preferences'); } else { echo 'Save Preferences'; } ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- Consent History                                                 -->
        <!-- ============================================================== -->
        <div class="card shadow-sm">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-history" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('consent.history_heading'); } else { echo 'Consent History'; } ?>
                </h2>
            </div>
            <div class="card-body p-0">
                <?php if (empty($consentHistory)) { ?>
                <div class="p-4 text-center text-body-secondary">
                    <i class="fas fa-inbox fa-2x mb-2" aria-hidden="true"></i>
                    <p class="mb-0">
                        <?php if (function_exists('__')) { echo __('consent.no_history'); } else { echo 'No consent history recorded yet.'; } ?>
                    </p>
                </div>
                <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-hover table-sm mb-0" aria-label="<?php if (function_exists('__')) { echo __('consent.history_table_label'); } else { echo 'Consent history'; } ?>">
                        <thead>
                            <tr>
                                <th scope="col"><?php if (function_exists('__')) { echo __('consent.col_type'); } else { echo 'Category'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('consent.col_decision'); } else { echo 'Decision'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('consent.col_method'); } else { echo 'Method'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('consent.col_date'); } else { echo 'Date'; } ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($consentHistory as $record) { ?>
                            <tr>
                                <td>
                                    <?php
                                    // The kind of cookie the answer was about; blank when the row has none.
                                    if (isset($record['consentType']))
                                    {
                                        $consentTypeText = $record['consentType']; // The kind named in the row.
                                    }
                                    else
                                    {
                                        $consentTypeText = ''; // The row names none.
                                    }
                                    echo g2ml_sanitiseOutput(ucfirst($consentTypeText)); // Show it with a capital first letter.
                                    ?>
                                </td>
                                <td>
                                    <?php /* A missing value counts as refused. */ if (isset($record['consentGiven']) && (int) $record['consentGiven'] === 1) { ?>
                                    <span class="badge bg-success">
                                        <i class="fas fa-check" aria-hidden="true"></i>
                                        <?php if (function_exists('__')) { echo __('consent.granted'); } else { echo 'Granted'; } ?>
                                    </span>
                                    <?php } else { ?>
                                    <span class="badge bg-secondary">
                                        <i class="fas fa-times" aria-hidden="true"></i>
                                        <?php if (function_exists('__')) { echo __('consent.refused'); } else { echo 'Refused'; } ?>
                                    </span>
                                    <?php } ?>
                                </td>
                                <td>
                                    <?php
                                    // How the answer was given (for example the settings page); blank when unknown.
                                    if (isset($record['consentMethod']))
                                    {
                                        $consentMethodText = $record['consentMethod']; // The way recorded in the row.
                                    }
                                    else
                                    {
                                        $consentMethodText = ''; // The row records none.
                                    }
                                    echo g2ml_sanitiseOutput(ucfirst($consentMethodText)); // Show it with a capital first letter.
                                    ?>
                                </td>
                                <td>
                                    <?php if (!empty($record['createdAt'])) { ?>
                                    <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($record['createdAt'])); // UTC, marked as UTC. ?>">
                                        <?php echo g2ml_sanitiseOutput(g2ml_userDateTime($record['createdAt'])); // In the person's time zone (#353). ?>
                                    </time>
                                    <?php } else { ?>
                                    &mdash;
                                    <?php } ?>
                                </td>
                            </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
                <?php } ?>
            </div>
        </div>

        <!-- Back link -->
        <div class="mt-4">
            <a href="/privacy" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left" aria-hidden="true"></i>
                <?php /* Label of the back link. */ if (function_exists('__')) { echo __('consent.back_privacy'); } else { echo 'Back to Privacy & Data'; } ?>
            </a>
        </div>
    </div>
</section>
