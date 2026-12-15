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
 * 🏢 Go2My.Link — Create Organisation (Admin Dashboard)
 * ============================================================================
 *
 * Form for creating a new organisation. Only available to users currently
 * in the [default] organisation.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.6.0
 * @since      Phase 5
 * ============================================================================
 */

// Use the translated page title and description when translation is available, otherwise plain ones.
if (function_exists('__')) {
    $pageTitle = __('org.create_title');
} else {
    $pageTitle = 'Create Organisation';
}
if (function_exists('__')) {
    $pageDesc = __('org.create_description');
} else {
    $pageDesc = 'Set up a new organisation for your team.';
}

// Find the signed-in person.
$currentUser = getCurrentUser();

// Set after a redirect that followed creating the organisation (#293): the
// person is in it by now, and is still to be told that it worked.
$createdHandle = '';
if (isset($GLOBALS['_g2ml_saved']['createdHandle']))
{
    $createdHandle = (string) $GLOBALS['_g2ml_saved']['createdHandle']; // The handle of the organisation just made.
}

// Must be in [default] org
if ($currentUser['orgHandle'] !== '[default]' && $createdHandle === '')
{
    echo '<div class="container py-5"><div class="alert alert-warning" role="alert">';
    echo '<i class="fas fa-exclamation-triangle" aria-hidden="true"></i> ';
    echo 'You are already a member of an organisation. <a href="/org">View your organisation</a>.';
    echo '</div></div>';
    return;
}

// Work out whether the form is already done, and start with no error.
$formSuccess  = ($createdHandle !== '');
$formError    = '';
$newOrgHandle = $createdHandle;

// ============================================================================
// Handle form submission
// ============================================================================

// The form's fields that may be put back after a refusal (D-094).
$refillFields = ['org_name', 'org_handle', 'org_url', 'org_description'];

// A visit after signing in again: what was typed when the sign-in ran out is
// put back, once, for the same account (form_refill.php, D-094). Nothing is
// saved: the person checks it and sends the form again.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$formSuccess && g2ml_formRefillPosted($refillFields))
{
    $formError = g2ml_formRefillNotice(); // Says what happened.
}

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The security token sent with the form, or an empty one when none was sent.
    $csrfToken = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked just below.
    }

    if (!g2ml_validateCSRFToken($csrfToken, 'create_org_form'))
    {
        // Put back what passes the checks in form_refill.php (D-094); the
        // rest of what was posted is removed, so nothing from another website
        // is shown.
        if (g2ml_formRefillPosted($refillFields))
        {
            $formError = g2ml_formRefillNotice(); // Says what happened.
        }
        else // Not put back: the usual words.
        {
            $formError = g2ml_words('form.error_session', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        // Each field as sent, or an empty one when it was not sent.
        $postedOrgName = '';
        if (isset($_POST['org_name']))
        {
            $postedOrgName = $_POST['org_name']; // Cleaned just below.
        }
        $postedOrgHandle = '';
        if (isset($_POST['org_handle']))
        {
            $postedOrgHandle = $_POST['org_handle']; // Cleaned and lower-cased just below.
        }
        $postedOrgURL = '';
        if (isset($_POST['org_url']))
        {
            $postedOrgURL = $_POST['org_url']; // Trimmed just below.
        }
        $postedOrgDesc = '';
        if (isset($_POST['org_description']))
        {
            $postedOrgDesc = $_POST['org_description']; // Cleaned just below.
        }
        $orgName = trim(g2ml_sanitiseInput($postedOrgName));
        $orgHandle = strtolower(trim(g2ml_sanitiseInput($postedOrgHandle)));
        $orgURL = trim($postedOrgURL);
        $orgDesc = trim(g2ml_sanitiseInput($postedOrgDesc));

        // Refuse a form with no name or no handle; otherwise try to create the organisation.
        if ($orgName === '')
        {
            $formError = 'Organisation name is required.';
        }
        elseif ($orgHandle === '')
        {
            $formError = 'Organisation handle is required.';
        }
        else
        {
            if ($orgURL !== '') {
                $orgURLVal = $orgURL;
            } else {
                $orgURLVal = null;
            }
            if ($orgDesc !== '') {
                $orgDescVal = $orgDesc;
            } else {
                $orgDescVal = null;
            }

            // Create the organisation; the website address and description are passed on only when given.
            $result = createOrganisation($orgName, $orgHandle, [
                'orgURL'         => $orgURLVal,
                'orgDescription' => $orgDescVal,
            ]);

            // On success remember the new handle for the redirect; otherwise show the reason it gave.
            if ($result['success'])
            {
                $formSuccess  = true;
                $newOrgHandle = $result['orgHandle'];
                $GLOBALS['_g2ml_after_save'] = ['createdHandle' => $newOrgHandle];
            }
            else
            {
                $formError = $result['error'];
            }
        }
    }
}
?>

<section class="py-4" aria-labelledby="create-org-heading">
    <div class="container" style="max-width:700px;">

        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/org">Organisation</a></li>
                <li class="breadcrumb-item active" aria-current="page">Create</li>
            </ol>
        </nav>

        <h1 id="create-org-heading" class="h2 mb-4">
            <i class="fas fa-plus-circle" aria-hidden="true"></i>
            <?php if (function_exists('__')) { echo __('org.create_heading'); } else { echo 'Create Organisation'; } // The heading, translated when translation is available. ?>
        </h1>

        <?php if ($formSuccess) { // Show the success card once the organisation exists. ?>
        <!-- Success -->
        <div class="card shadow-sm border-success">
            <div class="card-body text-center py-5">
                <i class="fas fa-check-circle fa-3x text-success mb-3" aria-hidden="true"></i>
                <h2 class="h4">Organisation Created!</h2>
                <p class="text-body-secondary">
                    Your organisation has been set up and you've been assigned as Admin.
                </p>
                <a href="/org" class="btn btn-primary">
                    <i class="fas fa-building" aria-hidden="true"></i> View Organisation
                </a>
            </div>
        </div>

        <?php } else { // Otherwise show the form. ?>
        <!-- Form -->
        <div class="card shadow-sm">
            <div class="card-body">

                <?php if ($formError !== '') { // Show the error message when there is one. ?>
                <div class="alert alert-danger" role="alert">
                    <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                    <?php echo g2ml_sanitiseOutput($formError); ?>
                </div>
                <?php } ?>

                <form action="/org/create" method="POST" novalidate>
                    <?php echo g2ml_csrfField('create_org_form'); // The hidden security token for this form. ?>

                    <?php
                    echo formField([
                        'id'       => 'org-name',
                        'name'     => 'org_name',
                        'label'    => 'Organisation Name',
                        'type'     => 'text',
                        'required' => true,
                        'value'    => g2ml_postedText('org_name'),
                        'autocomplete' => 'organization', // What the box is for (1.3.5).
                        'helpText' => 'The display name for your organisation.',
                    ]);

                    // Organisation handle box.
                    echo formField([
                        'id'       => 'org-handle',
                        'name'     => 'org_handle',
                        'label'    => 'Handle / Slug',
                        'type'     => 'text',
                        'required' => true,
                        'value'    => g2ml_postedText('org_handle'),
                        'helpText' => 'Lowercase letters, numbers, and hyphens only (3–50 characters). This is your unique identifier.',
                    ]);

                    echo formField([
                        'id'       => 'org-url',
                        'name'     => 'org_url',
                        'label'    => 'Website URL',
                        'type'     => 'url',
                        'required' => false,
                        'value'    => g2ml_postedText('org_url'),
                        'autocomplete' => 'url', // What the box is for (1.3.5).
                        'helpText' => 'Your organisation\'s primary website (optional).',
                    ]);

                    // Description box.
                    echo formField([
                        'id'       => 'org-description',
                        'name'     => 'org_description',
                        'label'    => 'Description',
                        'type'     => 'textarea',
                        'required' => false,
                        'value'    => g2ml_postedText('org_description'),
                        'helpText' => 'A brief description of your organisation (optional).',
                    ]);
                    ?>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-plus-circle" aria-hidden="true"></i> Create Organisation
                        </button>
                        <a href="/org" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
        <?php } ?>

    </div>
</section>
