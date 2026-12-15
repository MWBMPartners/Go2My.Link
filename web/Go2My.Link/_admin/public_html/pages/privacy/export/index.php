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
 * 🔒 Go2My.Link — Data Export (Admin Dashboard)
 * ============================================================================
 *
 * Allows the user to request a portable copy of their data, as provided under
 * GDPR Articles 15 and 20 and CCPA (Right to Know). The page lists what the
 * file holds and what it leaves out (#366, D-096).
 *
 * The export is generated as a JSON file and made available for download
 * for a limited time (default 48 hours).
 *
 * @package    Go2My.Link
 * @subpackage AdminDashboard
 * @version    0.7.0
 * @since      Phase 6
 * ============================================================================
 */

requireAuth(); // Only a signed-in person may ask for their data.

// Choose the page title: the translated text when translations are loaded, else English.
if (function_exists('__')) {
    $pageTitle = __('export.title');
} else {
    $pageTitle = 'Export Your Data';
}
if (function_exists('__')) {
    $pageDesc = __('export.description');
} else {
    $pageDesc = 'Request a copy of your personal data.';
}

// Find out who is signed in, because only their own data may be exported.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];

// ============================================================================
// Handle export request (POST)
// ============================================================================

// False on a test copy: no file is made or sent there (#371).
$downloadsAllowed = g2ml_dataDownloadsAllowed();

// Start with the message kept from the last change (shown after the redirect), if there is one.
if (isset($GLOBALS['_g2ml_saved']['message']))
{
    $exportSavedMessage = $GLOBALS['_g2ml_saved']['message']; // The message kept from the last change.
}
else
{
    $exportSavedMessage = ''; // Nothing was kept, so there is no message.
}
$actionSuccess = (string) $exportSavedMessage; // Always text, never null.
$actionError   = '';

// A submitted form: check the security token, then make the export.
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

    if (!$downloadsAllowed) // A form sent again, or from an old page (#371).
    {
        // The notice below says why, so only this is said here.
        $actionError = g2ml_words('export.nothing_done', 'Nothing was done.');
    }
    elseif (!g2ml_validateCSRFToken($csrfToken, 'data_export'))
    {
        if (function_exists('__')) {
            $actionError = __('export.error_csrf');
        } else {
            $actionError = 'Session expired. Please try again.';
        }
    }
    else
    {
        $result = g2ml_requestDataExport($userUID); // Make the export for this person.

        // Say it worked, or show why it did not.
        if ($result['success'])
        {
            if (function_exists('__')) {
                $actionSuccess = __('export.success');
            } else {
                $actionSuccess = 'Your data export has been generated. You can download it below.';
            }
        }
        else
        {
            $errorMsg = g2ml_words('errors.data_export', 'Your data export was not made. Please try again later. If it keeps happening, contact us.');
            // Show the reason the export gave; when it gave none, show the general message above.
            if (isset($result['error']))
            {
                $exportErrorText = $result['error']; // The reason the export gave.
            }
            else
            {
                $exportErrorText = $errorMsg; // No reason given, so the general message.
            }
            $actionError = g2ml_sanitiseOutput($exportErrorText); // Made safe for the page.
        }
    }
}

// The change worked: redirect, so a reload does not send the form again (#293).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $actionSuccess !== '' && $actionError === '')
{
    $GLOBALS['_g2ml_after_save'] = ['message' => $actionSuccess];
}

// ============================================================================
// Handle a failed download redirect (GET ?export_error=1) — #162
// ============================================================================
// The actual ?download=<requestUID> handler runs in the router, BEFORE this
// page file (or header.php/nav.php) is ever required — see
// web/Go2My.Link/_admin/public_html/index.php Step 5b and
// g2ml_handleDataExportDownloadRequest() in web/_functions/data_rights.php.
// Every rejection reason there (not found, wrong owner, wrong status,
// expired, unreadable file) redirects back here with the SAME generic flag,
// so this page never reveals which reason applied.
// ============================================================================

// Where downloads are refused, the notice below says why instead.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['export_error']) && $downloadsAllowed)
{
    if (function_exists('__')) {
        $actionError = __('export.error_download_unavailable');
    } else {
        $actionError = 'That download link is unavailable. It may be invalid or expired — you can request a new export below.';
    }
}

// ============================================================================
// Fetch existing data requests (filtered to export type)
// ============================================================================

// Read the person's data requests, when that function is loaded.
if (function_exists('g2ml_getUserDataRequests')) {
    $allRequests = g2ml_getUserDataRequests($userUID);
} else {
    $allRequests = [];
}

// Keep only the export requests; a row with no kind is not one. Keys are kept, as before.
$exportRequests = array_filter($allRequests, function (array $r) // Called once for each request.
{
    if (isset($r['requestType']) && $r['requestType'] === 'export') // The row says it is an export.
    {
        return true; // Keep it.
    }

    return false; // Not an export, or no kind given.
});

// Check for a pending or processing export
$pendingExport = null;

// Look for the first export that is still waiting or being made.
foreach ($exportRequests as $req)
{
    // The request's status; blank when the row has none.
    if (isset($req['status']))
    {
        $reqStatusValue = $req['status']; // The status in the row.
    }
    else
    {
        $reqStatusValue = ''; // The row has none.
    }

    // Remember the first one found and stop looking.
    if (in_array($reqStatusValue, ['pending', 'processing'], true))
    {
        $pendingExport = $req;
        break;
    }
}

// Check for a completed export with a valid download link
$downloadableExport = null;

// Look for the first finished export whose download link has not run out.
foreach ($exportRequests as $req)
{
    if (isset($req['status']) && $req['status'] === 'completed'
        && !empty($req['exportExpiresAt'])
        && strtotime($req['exportExpiresAt']) > time())
    {
        $downloadableExport = $req;
        break;
    }
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="export-heading">
    <div class="container">

        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/privacy"><?php /* Breadcrumb text, translated when possible. */ if (function_exists('__')) { echo __('export.breadcrumb_privacy'); } else { echo 'Privacy & Data'; } ?></a></li>
                <li class="breadcrumb-item active" aria-current="page"><?php if (function_exists('__')) { echo __('export.breadcrumb_export'); } else { echo 'Export Your Data'; } ?></li>
            </ol>
        </nav>

        <h1 id="export-heading" class="h2 mb-4">
            <i class="fas fa-download" aria-hidden="true"></i>
            <?php /* Page heading, translated when possible. */ if (function_exists('__')) { echo __('export.heading'); } else { echo 'Export Your Data'; } ?>
        </h1>

        <p class="text-body-secondary mb-4">
            <?php /* Introduction. */ echo g2ml_sanitiseOutput(g2ml_words('export.intro_v2', 'Under data protection laws such as GDPR and CCPA, you can ask for a copy of the personal data held about you. This page makes a JSON file, a format other programs can read, holding the items listed below. It does not hold everything: what is left out is listed under "What\'s Not Included".')); ?>
        </p>

        <!-- Alerts -->
        <?php /* Show the success message only when there is one. */ if ($actionSuccess !== '') { ?>
        <div class="alert alert-success alert-dismissible fade show" role="status">
            <i class="fas fa-check-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionSuccess); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?php if (function_exists('__')) { echo __('export.close'); } else { echo 'Close'; } ?>"></button>
        </div>
        <?php } ?>

        <?php /* Show the error message only when there is one. */ if ($actionError !== '') { ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionError); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?php if (function_exists('__')) { echo __('export.close'); } else { echo 'Close'; } ?>"></button>
        </div>
        <?php } ?>

        <!-- ============================================================== -->
        <!-- What's Included                                                 -->
        <!-- ============================================================== -->
        <div class="card shadow-sm mb-4">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-file-alt" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('export.whats_included'); } else { echo 'What\'s Included'; } ?>
                </h2>
            </div>
            <div class="card-body">
                <?php /* #366: keep this list, and the one below it, in step with g2ml_requestDataExport(). */ ?>
                <ul class="mb-0">
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.includes_account', 'Your account: user name, name and display name, email address and when it was confirmed, picture address, language, time zone, display choice, role, organisation handle, whether the account is active or suspended, when you accepted the Terms and which version, when you last changed your password, whether two-step sign-in is switched on, your last sign-in time and internet (IP) address, and account dates.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.includes_links_v3', 'Every short link you created: code, destination, title, your private notes, category, tags, campaign tags (UTM), QR code references, settings, whether it is on, the date of any block by our staff, start, end and other dates, and click counts. The counts cover the period your plan shows, which is the last 30 days on the Free plan.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.includes_linkspages_v2', 'Your LinksPages, including your own HTML and CSS code, and the links on them (title, bio, avatar address, colours, font, social links, and each link\'s title, address, description, icon, order and age check).')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.includes_consent_v2', 'Your cookie choices (type, decision, method, region, version, dates, internet address and browser details).')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.includes_sessions_v2', 'Your sign-in records that are still stored: device and browser details, internet addresses and dates. Sign-in codes are left out.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.includes_account_records', 'Your earlier download and deletion requests (with any reason you gave), your API keys (name, permissions and dates, never the key itself) and your account types.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.includes_organisation', 'Your organisation\'s name and handle. If you are its only active member, also its details, web addresses and link categories.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.includes_messages', 'If your email address is confirmed: contact form messages sent from it, and organisation invitations sent to it.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.includes_test_sites', 'The test sites you are named for, and when you were added.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.file_times_utc', 'Dates and times inside the file are in UTC, not your profile time zone.')); // The file is not converted (#353). ?></li>
                </ul>
                <p class="text-body-secondary small mt-2 mb-0">
                    <i class="fas fa-info-circle" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('export.format_note'); } else { echo 'The export is provided as a JSON file. Download links expire after 48 hours for security.'; } ?>
                </p>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- What's Not Included (#366)                                      -->
        <!-- ============================================================== -->
        <div class="card shadow-sm mb-4">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-ban" aria-hidden="true"></i>
                    <?php /* Card heading. */ echo g2ml_sanitiseOutput(g2ml_words('export.left_out_heading', 'What\'s Not Included')); ?>
                </h2>
            </div>
            <div class="card-body">
                <p><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_intro', 'The file does not hold everything kept about you or your account. These are left out:')); ?></p>
                <ul>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_secrets', 'Secrets that protect your account: your password, the codes that keep you signed in, confirm your email address, reset your password or carry an invitation, any two-step sign-in secrets, and your API keys themselves.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_security', 'Security details: counts of failed sign-ins, account locks, forced password changes, domain checking codes, where download files are stored on our server, the short-lived records that limit repeated use of forms, and the one-time records that carry a sign-in between test site addresses.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_logs', 'Activity records (such as sign-ins, changes, emails sent to you and links you opened while signed in), error records, and the records of requests made with API keys. These can include internet addresses and browser details.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_statistics', 'Visitor statistics about your links and pages: the record of each visit, the time of the last click, daily totals, and clicks older than the period your plan shows.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_staff', 'Notes and reasons written by our staff, such as why an account was suspended or a link blocked, and which staff member did something.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_others', 'Details about other people, such as other members of your organisation, links they created, invitations you sent, and records of changes you made to other accounts, including as staff.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_organisation', 'Organisation records beyond those listed above: its settings, links and pages your account did not create, special plan arrangements, subscriptions and payments, and, if others are active in it, everything except its name and handle.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_unconfirmed', 'Contact form messages and invitations for an email address that is not confirmed on this account, including any other address you use.')); ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_elsewhere', 'Copies kept outside this account\'s records: emails already sent or received, web server records, backups, other download files, and anything still held by our previous service.')); ?></li>
                </ul>
                <p class="mb-0"><a href="<?php echo g2ml_sanitiseOutput(g2ml_mainSiteURL('/contact')); ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('export.left_out_ask', 'To ask about anything left out, contact us.')); ?></a></p>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- Export Actions                                                  -->
        <!-- ============================================================== -->
        <div class="card shadow-sm mb-4">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-cloud-download-alt" aria-hidden="true"></i>
                    <?php /* Card heading, translated when possible. */ if (function_exists('__')) { echo __('export.action_heading'); } else { echo 'Request or Download'; } ?>
                </h2>
            </div>
            <div class="card-body">

                <?php if (!$downloadsAllowed) { // A test copy (#371). ?>
                <!-- No downloads on this copy: no request button and no download link -->
                <div class="alert alert-info mb-0" role="status">
                    <i class="fas fa-info-circle" aria-hidden="true"></i>
                    <?php if (g2ml_dataDownloadsRefusedOnTestCopy()) { // Points to the live site. ?>
                    <?php echo g2ml_sanitiseOutput(g2ml_dataDownloadsRefusedText()); // Where to go instead. ?>
                    <?php } else { // A copy nothing identifies: contact us. ?>
                    <a class="alert-link" href="<?php echo g2ml_sanitiseOutput(g2ml_mainSiteURL('/contact')); ?>"><?php echo g2ml_sanitiseOutput(g2ml_dataDownloadsRefusedText()); // The sentence, as a link. ?></a>
                    <?php } // End of the two notices. ?>
                </div>

                <?php } elseif ($pendingExport !== null) { ?>
                <!-- Pending export -->
                <div class="alert alert-info mb-0" role="status">
                    <i class="fas fa-spinner fa-spin" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('export.pending_message'); } else { echo 'Your data export is currently being prepared. Please check back shortly.'; } ?>
                    <br>
                    <small class="text-body-secondary">
                        <?php if (function_exists('__')) { echo __('export.requested_at'); } else { echo 'Requested'; } ?>:
                        <?php if (!empty($pendingExport['createdAt'])) { ?>
                        <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($pendingExport['createdAt'])); // UTC, marked as UTC. ?>">
                            <?php echo g2ml_sanitiseOutput(g2ml_userDateTime($pendingExport['createdAt'])); // In the person's time zone (#353). ?>
                        </time>
                        <?php } ?>
                    </small>
                </div>

                <?php /* A finished export that can still be downloaded. */ } elseif ($downloadableExport !== null) { ?>
                <!-- Download available -->
                <div class="alert alert-success mb-3" role="status">
                    <i class="fas fa-check-circle" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('export.download_ready'); } else { echo 'Your data export is ready for download.'; } ?>
                </div>

                <div class="d-flex flex-column flex-sm-row align-items-start gap-3">
                    <a href="/privacy/export?download=<?php echo (int) $downloadableExport['requestUID']; ?>"
                       class="btn btn-success">
                        <i class="fas fa-download" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('export.download_button'); } else { echo 'Download Export'; } ?>
                    </a>
                    <div class="text-body-secondary small">
                        <p class="mb-1">
                            <strong><?php if (function_exists('__')) { echo __('export.generated'); } else { echo 'Generated'; } ?>:</strong>
                            <?php if (!empty($downloadableExport['processedAt'])) { ?>
                            <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($downloadableExport['processedAt'])); // UTC, marked as UTC. ?>">
                                <?php echo g2ml_sanitiseOutput(g2ml_userDateTime($downloadableExport['processedAt'])); // In the person's time zone (#353). ?>
                            </time>
                            <?php } ?>
                        </p>
                        <p class="mb-0">
                            <i class="fas fa-clock" aria-hidden="true"></i>
                            <strong><?php if (function_exists('__')) { echo __('export.expires'); } else { echo 'Expires'; } ?>:</strong>
                            <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($downloadableExport['exportExpiresAt'])); // UTC, marked as UTC. ?>">
                                <?php echo g2ml_sanitiseOutput(g2ml_userDateTime($downloadableExport['exportExpiresAt'])); // In the person's time zone (#353). ?>
                            </time>
                        </p>
                    </div>
                </div>

                <hr>

                <!-- Allow requesting a new export even if one exists -->
                <p class="text-body-secondary small mb-2">
                    <?php /* Short note above the button, translated when possible. */ if (function_exists('__')) { echo __('export.request_new_note'); } else { echo 'Need a fresh copy? You can request a new export below.'; } ?>
                </p>
                <form action="/privacy/export" method="POST" class="d-inline">
                    <?php echo g2ml_csrfField('data_export'); ?>
                    <button type="submit" class="btn btn-outline-primary btn-sm">
                        <i class="fas fa-redo" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('export.request_new'); } else { echo 'Request New Export'; } ?>
                    </button>
                </form>

                <?php /* No export yet: offer the request button. */ } else { ?>
                <!-- No export — show request button -->
                <p class="mb-3">
                    <?php echo g2ml_sanitiseOutput(g2ml_words('export.no_export_message_v2', 'You have not requested a data export yet. Click the button below to make a copy of the items listed above.')); ?>
                </p>
                <form action="/privacy/export" method="POST">
                    <?php echo g2ml_csrfField('data_export'); ?>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-download" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('export.request_button'); } else { echo 'Request Export'; } ?>
                    </button>
                </form>
                <?php } ?>

            </div>
        </div>

        <!-- ============================================================== -->
        <!-- Export Request History                                           -->
        <!-- ============================================================== -->
        <div class="card shadow-sm">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-history" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('export.history_heading'); } else { echo 'Export History'; } ?>
                </h2>
            </div>
            <div class="card-body p-0">
                <?php if (empty($exportRequests)) { ?>
                <div class="p-4 text-center text-body-secondary">
                    <i class="fas fa-inbox fa-2x mb-2" aria-hidden="true"></i>
                    <p class="mb-0">
                        <?php if (function_exists('__')) { echo __('export.no_history'); } else { echo 'No export requests yet.'; } ?>
                    </p>
                </div>
                <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-hover table-sm mb-0" aria-label="<?php if (function_exists('__')) { echo __('export.history_table_label'); } else { echo 'Export request history'; } ?>">
                        <thead>
                            <tr>
                                <th scope="col"><?php if (function_exists('__')) { echo __('export.col_status'); } else { echo 'Status'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('export.col_requested'); } else { echo 'Requested'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('export.col_completed'); } else { echo 'Completed'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('export.col_expires'); } else { echo 'Expires'; } ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($exportRequests as $request) { ?>
                            <tr>
                                <td>
                                    <?php
                                    // The request's status; blank when the row has none.
                                    if (isset($request['status']))
                                    {
                                        $requestStatusText = $request['status']; // The status in the row.
                                    }
                                    else
                                    {
                                        $requestStatusText = ''; // The row has none.
                                    }

                                    // Each known status has its own coloured badge; any other is shown as stored, made safe.
                                    if ($requestStatusText === 'pending')
                                    {
                                        echo '<span class="badge bg-warning text-dark">Pending</span>'; // Waiting to be made.
                                    }
                                    elseif ($requestStatusText === 'processing')
                                    {
                                        echo '<span class="badge bg-info text-dark">Processing</span>'; // Being made now.
                                    }
                                    elseif ($requestStatusText === 'completed')
                                    {
                                        echo '<span class="badge bg-success">Completed</span>'; // Ready.
                                    }
                                    elseif ($requestStatusText === 'rejected')
                                    {
                                        echo '<span class="badge bg-secondary">Cancelled</span>'; // Stopped.
                                    }
                                    else
                                    {
                                        echo '<span class="badge bg-secondary">' . g2ml_sanitiseOutput($requestStatusText) . '</span>'; // Anything else.
                                    }
                                    ?>
                                </td>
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
                                <td>
                                    <?php if (!empty($request['exportExpiresAt'])) { ?>
                                    <?php
                                    $isExpired = strtotime($request['exportExpiresAt']) < time();
                                    ?>
                                    <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($request['exportExpiresAt'])); // UTC, marked as UTC. ?>"
                                          class="<?php if ($isExpired) { echo 'text-body-secondary text-decoration-line-through'; } ?>">
                                        <?php echo g2ml_sanitiseOutput(g2ml_userDateTime($request['exportExpiresAt'])); // In the person's time zone (#353). ?>
                                    </time>
                                    <?php if ($isExpired) { ?>
                                    <span class="badge bg-secondary ms-1"><?php if (function_exists('__')) { echo __('export.expired'); } else { echo 'Expired'; } ?></span>
                                    <?php } ?>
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
                <?php /* Label of the back link. */ if (function_exists('__')) { echo __('export.back_privacy'); } else { echo 'Back to Privacy & Data'; } ?>
            </a>
        </div>
    </div>
</section>
