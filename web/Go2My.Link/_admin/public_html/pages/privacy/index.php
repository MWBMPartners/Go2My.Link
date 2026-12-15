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
 * 🔒 Go2My.Link — Privacy & Data Dashboard (Admin Dashboard)
 * ============================================================================
 *
 * Privacy dashboard overview page. Shows cookie consent status, data export
 * option, and account deletion option as card summaries. Below the cards,
 * a "Recent Requests" table lists the user's data subject requests.
 *
 * @package    Go2My.Link
 * @subpackage AdminDashboard
 * @version    0.7.0
 * @since      Phase 6
 * ============================================================================
 */

requireAuth(); // Only a signed-in person may see their privacy settings.

// Choose the page title: the translated text when translations are loaded, else English.
if (function_exists('__')) {
    $pageTitle = __('privacy.title');
} else {
    $pageTitle = 'Privacy & Data';
}
if (function_exists('__')) {
    $pageDesc = __('privacy.description');
} else {
    $pageDesc = 'Manage your privacy settings, cookie preferences, and data rights.';
}

// Find out who is signed in, because the data requests shown below are theirs.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];

// ============================================================================
// Fetch consent summary and recent data requests
// ============================================================================

// Read this browser's cookie answers and the person's data requests, when those functions are loaded.
if (function_exists('g2ml_getConsentSummary')) {
    $consentSummary = g2ml_getConsentSummary();
} else {
    $consentSummary = [];
}
if (function_exists('g2ml_getUserDataRequests')) {
    $dataRequests = g2ml_getUserDataRequests($userUID);
} else {
    $dataRequests = [];
}

/**
 * Helper: format a consent status value into a human-readable badge.
 *
 * @param  bool|null $status  true = consented, false = refused, null = not set
 * @return string             HTML badge markup
 */
function _privacyConsentBadge(?bool $status): string
{
    if ($status === true)
    {
        if (function_exists('__')) {
            $consentLabel = __('privacy.consent_granted');
        } else {
            $consentLabel = 'Granted';
        }
        return '<span class="badge bg-success"><i class="fas fa-check-circle" aria-hidden="true"></i> '
            . $consentLabel . '</span>';
    }

    // The person said no: a grey "Refused" badge.
    if ($status === false)
    {
        if (function_exists('__')) {
            $consentLabel = __('privacy.consent_refused');
        } else {
            $consentLabel = 'Refused';
        }
        return '<span class="badge bg-secondary"><i class="fas fa-times-circle" aria-hidden="true"></i> '
            . $consentLabel . '</span>';
    }

    // No answer has been given yet: a yellow "Not Set" badge.
    if (function_exists('__')) {
        $consentLabel = __('privacy.consent_not_set');
    } else {
        $consentLabel = 'Not Set';
    }
    return '<span class="badge bg-warning text-dark"><i class="fas fa-question-circle" aria-hidden="true"></i> '
        . $consentLabel . '</span>';
}

/**
 * Helper: format a data request status into a coloured badge.
 *
 * @param  string $status  Request status from tblDataDeletionRequests
 * @return string          HTML badge markup
 */
function _privacyRequestStatusBadge(string $status): string
{
    // Each known status has its own coloured badge, checked in this order.
    if ($status === 'pending')
    {
        return '<span class="badge bg-warning text-dark">Pending</span>'; // Waiting to be handled.
    }
    elseif ($status === 'processing')
    {
        return '<span class="badge bg-info text-dark">Processing</span>'; // Being handled now.
    }
    elseif ($status === 'completed')
    {
        return '<span class="badge bg-success">Completed</span>'; // Finished.
    }
    elseif ($status === 'rejected')
    {
        return '<span class="badge bg-secondary">Cancelled</span>'; // Stopped without being carried out.
    }

    // Any other status is shown as it is, made safe for the page.
    return '<span class="badge bg-secondary">' . g2ml_sanitiseOutput($status) . '</span>';
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-heading">
    <div class="container">
        <h1 id="privacy-heading" class="h2 mb-4">
            <i class="fas fa-shield-alt" aria-hidden="true"></i>
            <?php /* Page heading, translated when possible. */ if (function_exists('__')) { echo __('privacy.heading'); } else { echo 'Privacy & Data'; } ?>
        </h1>

        <p class="text-body-secondary mb-4">
            <?php /* Introduction, translated when possible. */ if (function_exists('__')) { echo __('privacy.intro'); } else { echo 'Manage your cookie preferences, request a copy of your data, or delete your account. These rights are provided under applicable data protection laws including GDPR and CCPA.'; } ?>
        </p>

        <!-- ============================================================== -->
        <!-- Privacy Action Cards                                            -->
        <!-- ============================================================== -->
        <div class="row g-4 mb-5" role="group" aria-label="<?php /* Name of the group of cards. */ if (function_exists('__')) { echo __('privacy.actions_label'); } else { echo 'Privacy actions'; } ?>">

            <!-- Card 1: Cookie Preferences -->
            <div class="col-md-4">
                <div class="card shadow-sm h-100">
                    <div class="card-body">
                        <h2 class="h5 mb-3">
                            <i class="fas fa-cookie-bite text-primary" aria-hidden="true"></i>
                            <?php /* Card heading, translated when possible. */ if (function_exists('__')) { echo __('privacy.cookies_title'); } else { echo 'Cookie Preferences'; } ?>
                        </h2>
                        <p class="text-body-secondary small mb-3">
                            <?php if (function_exists('__')) { echo __('privacy.cookies_desc'); } else { echo 'Control which types of cookies you allow on this site.'; } ?>
                        </p>

                        <?php /* Show the list only when there are answers to show. */ if (!empty($consentSummary)) { ?>
                        <ul class="list-unstyled small mb-3">
                            <li class="mb-1">
                                <strong><?php if (function_exists('__')) { echo __('privacy.essential'); } else { echo 'Essential'; } ?>:</strong>
                                <?php
                                // Essential cookies always count as allowed when no answer is held.
                                if (isset($consentSummary['essential']))
                                {
                                    $essentialStatus = $consentSummary['essential']; // The answer held.
                                }
                                else
                                {
                                    $essentialStatus = true; // No answer held, so allowed.
                                }
                                echo _privacyConsentBadge($essentialStatus); // Show the badge.
                                ?>
                            </li>
                            <li class="mb-1">
                                <strong><?php if (function_exists('__')) { echo __('privacy.analytics'); } else { echo 'Analytics'; } ?>:</strong>
                                <?php
                                // Analytics cookies show "Not Set" when no answer is held.
                                if (isset($consentSummary['analytics']))
                                {
                                    $analyticsStatus = $consentSummary['analytics']; // The answer held.
                                }
                                else
                                {
                                    $analyticsStatus = null; // No answer held.
                                }
                                echo _privacyConsentBadge($analyticsStatus); // Show the badge.
                                ?>
                            </li>
                            <li class="mb-1">
                                <strong><?php if (function_exists('__')) { echo __('privacy.functional'); } else { echo 'Functional'; } ?>:</strong>
                                <?php
                                // Functional cookies show "Not Set" when no answer is held.
                                if (isset($consentSummary['functional']))
                                {
                                    $functionalStatus = $consentSummary['functional']; // The answer held.
                                }
                                else
                                {
                                    $functionalStatus = null; // No answer held.
                                }
                                echo _privacyConsentBadge($functionalStatus); // Show the badge.
                                ?>
                            </li>
                            <li class="mb-1">
                                <strong><?php if (function_exists('__')) { echo __('privacy.marketing'); } else { echo 'Marketing'; } ?>:</strong>
                                <?php
                                // Marketing cookies show "Not Set" when no answer is held.
                                if (isset($consentSummary['marketing']))
                                {
                                    $marketingStatus = $consentSummary['marketing']; // The answer held.
                                }
                                else
                                {
                                    $marketingStatus = null; // No answer held.
                                }
                                echo _privacyConsentBadge($marketingStatus); // Show the badge.
                                ?>
                            </li>
                        </ul>
                        <?php } ?>

                        <a href="/privacy/consent" class="btn btn-outline-primary btn-sm">
                            <?php /* Label of the link. */ if (function_exists('__')) { echo __('privacy.manage_cookies'); } else { echo 'Manage Cookies'; } ?>
                            <i class="fas fa-arrow-right ms-1" aria-hidden="true"></i>
                        </a>
                    </div>
                </div>
            </div>

            <!-- Card 2: Data Export -->
            <div class="col-md-4">
                <div class="card shadow-sm h-100">
                    <div class="card-body">
                        <h2 class="h5 mb-3">
                            <i class="fas fa-download text-primary" aria-hidden="true"></i>
                            <?php /* Card heading, translated when possible. */ if (function_exists('__')) { echo __('privacy.export_title'); } else { echo 'Data Export'; } ?>
                        </h2>
                        <p class="text-body-secondary small mb-3">
                            <?php echo g2ml_sanitiseOutput(g2ml_words('privacy.export_desc_v2', 'Download a copy of your account data, links, LinksPages and other records as a JSON file. Some records are left out; the export page lists them.')); // Not "all" (#366). ?>
                        </p>
                        <a href="/privacy/export" class="btn btn-outline-primary btn-sm">
                            <?php if (function_exists('__')) { echo __('privacy.request_export'); } else { echo 'Request Export'; } ?>
                            <i class="fas fa-arrow-right ms-1" aria-hidden="true"></i>
                        </a>
                    </div>
                </div>
            </div>

            <!-- Card 3: Delete Account -->
            <div class="col-md-4">
                <div class="card shadow-sm h-100 border-danger">
                    <div class="card-body">
                        <h2 class="h5 mb-3 text-danger">
                            <i class="fas fa-trash-alt" aria-hidden="true"></i>
                            <?php /* Card heading, translated when possible. */ if (function_exists('__')) { echo __('privacy.delete_title'); } else { echo 'Delete Account'; } ?>
                        </h2>
                        <p class="text-body-secondary small mb-3">
                            <?php if (function_exists('__')) { echo __('privacy.delete_desc_links'); } else { echo 'You can ask for your account to be erased, and choose whether your short links are switched off or keep working. This cannot be undone after the grace period.'; } ?>
                        </p>
                        <a href="/privacy/delete" class="btn btn-outline-danger btn-sm">
                            <?php if (function_exists('__')) { echo __('privacy.delete_account'); } else { echo 'Delete Account'; } ?>
                            <i class="fas fa-arrow-right ms-1" aria-hidden="true"></i>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- Recent Data Requests                                            -->
        <!-- ============================================================== -->
        <div class="card shadow-sm">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-history" aria-hidden="true"></i>
                    <?php /* Card heading, translated when possible. */ if (function_exists('__')) { echo __('privacy.recent_requests'); } else { echo 'Recent Requests'; } ?>
                </h2>
            </div>
            <div class="card-body p-0">
                <?php /* Show a friendly note when there are no requests. */ if (empty($dataRequests)) { ?>
                <div class="p-4 text-center text-body-secondary">
                    <i class="fas fa-inbox fa-2x mb-2" aria-hidden="true"></i>
                    <p class="mb-0">
                        <?php if (function_exists('__')) { echo __('privacy.no_requests'); } else { echo 'You have not made any data requests yet.'; } ?>
                    </p>
                </div>
                <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0" aria-label="<?php if (function_exists('__')) { echo __('privacy.requests_table_label'); } else { echo 'Data requests'; } ?>">
                        <thead>
                            <tr>
                                <th scope="col"><?php if (function_exists('__')) { echo __('privacy.col_type'); } else { echo 'Type'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('privacy.col_status'); } else { echo 'Status'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('privacy.col_requested'); } else { echo 'Requested'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('privacy.col_processed'); } else { echo 'Processed'; } ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($dataRequests as $request) { ?>
                            <tr>
                                <td>
                                    <?php
                                    if (function_exists('__')) {
                                        $labelExport = __('privacy.type_export');
                                        $labelDeletion = __('privacy.type_deletion');
                                    } else {
                                        $labelExport = 'Data Export';
                                        $labelDeletion = 'Account Deletion';
                                    }
                                    // Take the kind of request from the row; blank when the row has none.
                                    if (isset($request['requestType']))
                                    {
                                        $requestTypeValue = $request['requestType']; // The kind named in the row.
                                    }
                                    else
                                    {
                                        $requestTypeValue = ''; // The row names none.
                                    }

                                    // Pick the label: the two known kinds, else the stored text made safe, or "Unknown".
                                    if ($requestTypeValue === 'export')
                                    {
                                        $typeLabel = $labelExport; // A data export request.
                                    }
                                    elseif ($requestTypeValue === 'deletion')
                                    {
                                        $typeLabel = $labelDeletion; // An account deletion request.
                                    }
                                    else
                                    {
                                        // Any other kind is shown as stored; a row with no kind shows "Unknown".
                                        if (isset($request['requestType']))
                                        {
                                            $typeLabelSource = $request['requestType']; // The stored kind.
                                        }
                                        else
                                        {
                                            $typeLabelSource = 'Unknown'; // The row names none.
                                        }
                                        $typeLabel = g2ml_sanitiseOutput($typeLabelSource); // Made safe for the page.
                                    }
                                    echo $typeLabel; // Show the label.
                                    ?>
                                </td>
                                <td><?php
                                    // The request's status; "unknown" when the row has none.
                                    if (isset($request['status']))
                                    {
                                        $requestStatusValue = $request['status']; // The status in the row.
                                    }
                                    else
                                    {
                                        $requestStatusValue = 'unknown'; // The row has none.
                                    }
                                    echo _privacyRequestStatusBadge($requestStatusValue); // Show the badge.
                                ?></td>
                                <td>
                                    <?php if (!empty($request['createdAt'])) { ?>
                                    <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($request['createdAt'])); // UTC, marked as UTC. ?>">
                                        <?php echo g2ml_sanitiseOutput(g2ml_userDateTime($request['createdAt'])); // In the person's time zone (#353). ?>
                                    </time>
                                    <?php } else { ?>
                                    &mdash;
                                    <?php } ?>
                                </td>
                                <td>
                                    <?php if (!empty($request['processedAt'])) { ?>
                                    <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($request['processedAt'])); // UTC, marked as UTC. ?>">
                                        <?php echo g2ml_sanitiseOutput(g2ml_userDateTime($request['processedAt'])); // In the person's time zone (#353). ?>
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
            <a href="/" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left" aria-hidden="true"></i>
                <?php /* Label of the back link. */ if (function_exists('__')) { echo __('privacy.back_dashboard'); } else { echo 'Back to Dashboard'; } ?>
            </a>
        </div>
    </div>
</section>
