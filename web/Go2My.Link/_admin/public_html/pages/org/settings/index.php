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
 * ⚙️ Go2My.Link — Organisation Settings (Admin Dashboard)
 * ============================================================================
 *
 * Edit organisation details. Basic settings for Admin+, admin-only settings
 * (tier, verification, status) for GlobalAdmin.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.6.0
 * @since      Phase 5
 * ============================================================================
 */

// Use the translated page title and description when translation is available, otherwise plain ones.
if (function_exists('__')) {
    $pageTitle = __('org.settings_title');
} else {
    $pageTitle = 'Organisation Settings';
}
if (function_exists('__')) {
    $pageDesc = __('org.settings_description');
} else {
    $pageDesc = 'Update your organisation details.';
}

// Find the signed-in person and their organisation.
$currentUser = getCurrentUser();
$orgHandle   = $currentUser['orgHandle'];

// Must be in a real organisation (not [default]) and be Admin or GlobalAdmin
if ($orgHandle === '[default]' || !canManageOrg($orgHandle))
{
    if (function_exists('__')) {
        $deniedMessage = __('org.settings_error_forbidden');
    } else {
        $deniedMessage = 'You do not have permission to manage organisation settings.';
    }
    g2ml_renderOrgAccessDenied($orgHandle, $deniedMessage);
    return;
}

// Stop with an error when the organisation cannot be found or read.
$failedReads = dbFailedReadCount(); // Before asking.
$org         = getOrganisation($orgHandle);
if ($org === null)
{
    g2ml_renderOrganisationUnavailable(dbFailedReadCount() !== $failedReads); // "Not found" or "try again" (#451).
    return;
}

// Work out whether the person is a global administrator.
$isGlobalAdmin = hasMinimumRole($currentUser['role'], 'GlobalAdmin');

// ============================================================================
// Handle basic settings update
// ============================================================================

$basicSuccess = !empty($GLOBALS['_g2ml_saved']['basic']);
$basicError   = '';
// True when a save was refused, so the boxes keep what was typed (#337, WCAG 3.3.7).
$keepBasic = false; // Nothing to keep.
// The basic form's fields that may be put back after a refusal (D-094).
$basicRefillFields = ['org_name', 'org_url', 'org_description', 'org_fallback_url', 'form_type'];

// A visit after signing in again: what was typed into the basic form when the
// sign-in ran out is put back, once, for the same account (D-094).
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$basicSuccess && g2ml_formRefillPosted($basicRefillFields, ['form_type' => 'basic_settings']))
{
    $keepBasic  = true; // The boxes show what was typed.
    $basicError = g2ml_formRefillNotice(); // Says what happened.
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_type']) && $_POST['form_type'] === 'basic_settings')
{
    // The security token sent with the form, or an empty one when none was sent.
    $csrfToken = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked just below.
    }

    if (!g2ml_validateCSRFToken($csrfToken, 'org_basic_settings'))
    {
        // Put back what passes the checks in form_refill.php (D-094).
        $keepBasic = g2ml_formRefillPosted($basicRefillFields, ['form_type' => 'basic_settings']);

        if ($keepBasic) // Put back: say so.
        {
            $basicError = g2ml_formRefillNotice();
        }
        else // Not put back: the usual words.
        {
            $basicError = g2ml_words('form.error_session', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        // The token is good; keep the typing until a save works.
        $keepBasic = true; // Switched on.

        // Each field as sent, or an empty one when it was not sent.
        $postedOrgName = '';
        if (isset($_POST['org_name']))
        {
            $postedOrgName = $_POST['org_name']; // Cleaned below.
        }
        $postedOrgURL = '';
        if (isset($_POST['org_url']))
        {
            $postedOrgURL = $_POST['org_url']; // Trimmed below.
        }
        $postedOrgDescription = '';
        if (isset($_POST['org_description']))
        {
            $postedOrgDescription = $_POST['org_description']; // Cleaned below.
        }
        $postedOrgFallbackURL = '';
        if (isset($_POST['org_fallback_url']))
        {
            $postedOrgFallbackURL = $_POST['org_fallback_url']; // Trimmed below.
        }
        $updateData = [
            'orgName'        => trim(g2ml_sanitiseInput($postedOrgName)),
            'orgURL'         => trim($postedOrgURL),
            'orgDescription' => trim(g2ml_sanitiseInput($postedOrgDescription)),
            'orgFallbackURL' => trim($postedOrgFallbackURL),
        ];

        if ($updateData['orgName'] === '')
        {
            $basicError = 'Organisation name is required.';
        }
        else
        {
            // Empty strings → null for optional fields
            if ($updateData['orgURL'] === '') {
                $updateData['orgURL'] = null;
            }
            if ($updateData['orgDescription'] === '') {
                $updateData['orgDescription'] = null;
            }
            if ($updateData['orgFallbackURL'] === '') {
                $updateData['orgFallbackURL'] = null;
            }

            // Save the changes to the organisation and keep the answer.
            $result = updateOrganisation($orgHandle, $updateData);

            if ($result['success'])
            {
                $basicSuccess = true;
                // Saved, so the boxes show what is stored.
                $keepBasic = false; // Nothing to keep.
                $GLOBALS['_g2ml_after_save'] = ['basic' => true];
                // Refresh org data; keep what was loaded if it cannot be read again (#451).
                $orgNow = getOrganisation($orgHandle);
                if ($orgNow !== null) // It was read.
                {
                    $org = $orgNow; // The newest values.
                }
            }
            else
            {
                $basicError = $result['error'];
            }
        }
    }
}

// ============================================================================
// Handle admin settings update (GlobalAdmin only)
// ============================================================================

$adminSuccess = !empty($GLOBALS['_g2ml_saved']['admin']);
$adminError   = '';
// The same for the administrator's form (#337).
$keepAdmin = false; // Nothing to keep.
// The administrator's form fields that may be put back after a refusal (D-094).
$adminRefillFields = ['tier_id', 'is_verified', 'is_active', 'org_notes', 'form_type'];

// A visit after signing in again: the same for the administrator's form, and
// only for a global administrator, who alone is shown it (D-094).
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$adminSuccess && $isGlobalAdmin && g2ml_formRefillPosted($adminRefillFields, ['form_type' => 'admin_settings']))
{
    $keepAdmin  = true; // The boxes show what was typed.
    $adminError = g2ml_formRefillNotice(); // Says what happened.
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_type']) && $_POST['form_type'] === 'admin_settings' && $isGlobalAdmin)
{
    // The security token sent with the form, or an empty one when none was sent.
    $csrfToken = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked just below.
    }

    if (!g2ml_validateCSRFToken($csrfToken, 'org_admin_settings'))
    {
        // Put back what passes the checks in form_refill.php (D-094).
        $keepAdmin = g2ml_formRefillPosted($adminRefillFields, ['form_type' => 'admin_settings']);

        if ($keepAdmin) // Put back: say so.
        {
            $adminError = g2ml_formRefillNotice();
        }
        else // Not put back: the usual words.
        {
            $adminError = g2ml_words('form.error_session', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        // The token is good; keep the typing until a save works.
        $keepAdmin = true; // Switched on.
        if (isset($_POST['is_verified'])) {
            $isVerifiedVal = 1;
        } else {
            $isVerifiedVal = 0;
        }
        if (isset($_POST['is_active'])) {
            $isActiveVal = 1;
        } else {
            $isActiveVal = 0;
        }

        // The plan and the notes as sent, or empty ones when they were not sent.
        $postedTierID = '';
        if (isset($_POST['tier_id']))
        {
            $postedTierID = $_POST['tier_id']; // Cleaned below.
        }
        $postedOrgNotes = '';
        if (isset($_POST['org_notes']))
        {
            $postedOrgNotes = $_POST['org_notes']; // Cleaned below.
        }
        $adminData = [
            'tierID'     => trim(g2ml_sanitiseInput($postedTierID)),
            'isVerified' => $isVerifiedVal,
            'isActive'   => $isActiveVal,
            'orgNotes'   => trim(g2ml_sanitiseInput($postedOrgNotes)),
        ];

        // Store no notes at all (null), rather than an empty string, when none were typed.
        if ($adminData['orgNotes'] === '') {
            $adminData['orgNotes'] = null;
        }

        // Save the administrator's changes and keep the answer.
        $result = updateOrganisation($orgHandle, $adminData);

        if ($result['success'])
        {
            $adminSuccess = true;
            // Saved, so the boxes show what is stored.
            $keepAdmin = false; // Nothing to keep.
            $GLOBALS['_g2ml_after_save'] = ['admin' => true];
            // Keep what was loaded if it cannot be read again, or the save switched the organisation off (#451).
            $orgNow = getOrganisation($orgHandle);
            if ($orgNow !== null) // It was read.
            {
                $org = $orgNow; // The newest values.
            }
        }
        else
        {
            $adminError = $result['error'];
        }
    }
}

// ============================================================================
// What the boxes show (#337, WCAG 3.3.7 Redundant Entry)
// ============================================================================
// Normally the stored organisation. After a refused save, what was typed in
// that form. formField() and the template escape each value once.
$shown = [ // The stored values.
    'orgName'        => (string) $org['orgName'], // Name.
    'orgURL'         => (string) $org['orgURL'], // Website, or empty.
    'orgDescription' => (string) $org['orgDescription'], // Description, or empty.
    'orgFallbackURL' => (string) $org['orgFallbackURL'], // Fallback address, or empty.
    'tierID'         => (string) $org['tierID'], // Plan.
    'isVerified'     => ((int) $org['isVerified'] === 1), // Verified box.
    'isActive'       => ((int) $org['isActive'] === 1), // Active box.
    'orgNotes'       => '', // Filled below when stored.
];

if (isset($org['orgNotes'])) // Notes may be missing or empty.
{
    $shown['orgNotes'] = (string) $org['orgNotes']; // The stored notes.
}

if ($keepBasic) // The basic form was refused.
{
    $shown['orgName']        = g2ml_postedText('org_name'); // As typed.
    $shown['orgURL']         = g2ml_postedText('org_url'); // As typed.
    $shown['orgDescription'] = g2ml_postedText('org_description'); // As typed.
    $shown['orgFallbackURL'] = g2ml_postedText('org_fallback_url'); // As typed.
}

if ($keepAdmin) // The administrator's form was refused.
{
    $shown['tierID']     = g2ml_postedText('tier_id'); // The plan chosen.
    $shown['isVerified'] = isset($_POST['is_verified']); // An unticked box sends nothing.
    $shown['isActive']   = isset($_POST['is_active']); // An unticked box sends nothing.
    $shown['orgNotes']   = g2ml_postedText('org_notes'); // As typed.
}

// Load subscription tiers for dropdown
$tiers = [];
if ($isGlobalAdmin)
{
    $result = dbSelect("SELECT tierID, tierName FROM tblSubscriptionTiers ORDER BY tierUID ASC", '', []);
    if ($result) {
        $tiers = g2ml_testCopyOverlayRows('plan', $result, 'tierID'); // A test copy's own plan names (#158).
    } else {
        $tiers = [];
    }
}
?>

<section class="py-4" aria-labelledby="org-settings-heading">
    <div class="container">

        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/org">Organisation</a></li>
                <li class="breadcrumb-item active" aria-current="page">Settings</li>
            </ol>
        </nav>

        <h1 id="org-settings-heading" class="h2 mb-4">
            <i class="fas fa-cog" aria-hidden="true"></i>
            <?php if (function_exists('__')) { echo __('org.settings_heading'); } else { echo 'Organisation Settings'; } // The heading, translated when translation is available. ?>
        </h1>

        <div class="row g-4">
            <!-- ============================================================ -->
            <!-- Basic Settings                                                -->
            <!-- ============================================================ -->
            <div class="col-lg-6">
                <div class="card shadow-sm h-100">
                    <div class="card-header">
                        <h2 class="h5 mb-0">
                            <i class="fas fa-id-card" aria-hidden="true"></i> Basic Information
                        </h2>
                    </div>
                    <div class="card-body">

                        <?php if ($basicSuccess) { // Show the success message when the basic form was saved. ?>
                        <div class="alert alert-success" role="status">
                            <i class="fas fa-check-circle" aria-hidden="true"></i> Organisation updated.
                        </div>
                        <?php } ?>

                        <?php if ($basicError !== '') { // Show the error message when there is one. ?>
                        <div class="alert alert-danger" role="alert">
                            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput($basicError); ?>
                        </div>
                        <?php } ?>

                        <form action="/org/settings" method="POST" novalidate>
                            <?php echo g2ml_csrfField('org_basic_settings'); // The hidden security token for the basic form. ?>
                            <input type="hidden" name="form_type" value="basic_settings">

                            <!-- Handle (read-only) -->
                            <div class="mb-3">
                                <label for="org-handle" class="form-label">Handle</label>
                                <input type="text" class="form-control" id="org-handle" value="<?php echo g2ml_sanitiseOutput($org['orgHandle']); // The organisation's handle, shown but not editable. ?>" readonly disabled>
                            </div>

                            <?php
                            echo formField([
                                'id'       => 'org-name',
                                'name'     => 'org_name',
                                'label'    => 'Organisation Name',
                                'autocomplete' => 'organization', // What the box is for (1.3.5).
                                'type'     => 'text',
                                'required' => true,
                                'value'    => $shown['orgName'], // Stored, or as typed.
                            ]);

                            echo formField([
                                'id'       => 'org-url',
                                'name'     => 'org_url',
                                'label'    => 'Website URL',
                                'autocomplete' => 'url', // What the box is for (1.3.5).
                                'type'     => 'url',
                                'required' => false,
                                'value'    => $shown['orgURL'], // Stored, or as typed.
                            ]);

                            echo formField([
                                'id'       => 'org-description',
                                'name'     => 'org_description',
                                'label'    => 'Description',
                                'type'     => 'textarea',
                                'required' => false,
                                'value'    => $shown['orgDescription'], // Stored, or as typed.
                            ]);

                            echo formField([
                                'id'       => 'org-fallback-url',
                                'name'     => 'org_fallback_url',
                                'label'    => 'Fallback URL',
                                'type'     => 'url',
                                'required' => false,
                                'value'    => $shown['orgFallbackURL'], // Stored, or as typed.
                                'helpText' => 'URL to redirect to when a short link is not found or has expired.',
                            ]);
                            ?>

                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save" aria-hidden="true"></i> Save Changes
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <?php if ($isGlobalAdmin) { // Only a global administrator sees the admin settings. ?>
            <!-- ============================================================ -->
            <!-- Admin Settings (GlobalAdmin only)                             -->
            <!-- ============================================================ -->
            <div class="col-lg-6">
                <div class="card shadow-sm">
                    <div class="card-header bg-warning-subtle">
                        <h2 class="h5 mb-0">
                            <i class="fas fa-shield-alt" aria-hidden="true"></i> Admin Settings
                            <span class="badge bg-warning text-dark ms-2">GlobalAdmin</span>
                        </h2>
                    </div>
                    <div class="card-body">

                        <?php if ($adminSuccess) { // Show the success message when the admin form was saved. ?>
                        <div class="alert alert-success" role="status">
                            <i class="fas fa-check-circle" aria-hidden="true"></i> Admin settings updated.
                        </div>
                        <?php } ?>

                        <?php if ($adminError !== '') { // Show the error message when there is one. ?>
                        <div class="alert alert-danger" role="alert">
                            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput($adminError); ?>
                        </div>
                        <?php } ?>

                        <form action="/org/settings" method="POST" novalidate>
                            <?php echo g2ml_csrfField('org_admin_settings'); // The hidden security token for the admin form. ?>
                            <input type="hidden" name="form_type" value="admin_settings">

                            <!-- Tier -->
                            <div class="mb-3">
                                <label for="tier-id" class="form-label">Subscription Tier</label>
                                <select class="form-select" id="tier-id" name="tier_id">
                                    <?php foreach ($tiers as $tier) { ?>
                                    <option value="<?php echo g2ml_sanitiseOutput($tier['tierID']); ?>"
                                        <?php if ($shown['tierID'] === (string) $tier['tierID']) { echo 'selected'; } // Stored, or as chosen. ?>>
                                        <?php echo g2ml_sanitiseOutput($tier['tierName']); ?>
                                    </option>
                                    <?php } ?>
                                </select>
                            </div>

                            <!-- Verified -->
                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" id="is-verified" name="is_verified" value="1"
                                       <?php if ($shown['isVerified']) { echo 'checked'; } // Stored, or as left. ?>>
                                <label class="form-check-label" for="is-verified">Verified Organisation</label>
                            </div>

                            <!-- Active -->
                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" id="is-active" name="is_active" value="1"
                                       <?php if ($shown['isActive']) { echo 'checked'; } // Stored, or as left. ?>>
                                <label class="form-check-label" for="is-active">Active</label>
                            </div>

                            <?php
                            echo formField([
                                'id'       => 'org-notes',
                                'name'     => 'org_notes',
                                'label'    => 'Admin Notes',
                                'type'     => 'textarea',
                                'required' => false,
                                'value'    => $shown['orgNotes'], // Stored, or as typed.
                                'helpText' => 'Internal notes (not visible to org members).',
                            ]);
                            ?>

                            <button type="submit" class="btn btn-warning">
                                <i class="fas fa-shield-alt" aria-hidden="true"></i> Update Admin Settings
                            </button>
                        </form>
                    </div>
                </div>
            </div>
            <?php } ?>
        </div>

    </div>
</section>
