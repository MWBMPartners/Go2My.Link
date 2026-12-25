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
 * 🏠 Go2My.Link — Dashboard Home (Admin)
 * ============================================================================
 *
 * Overview page showing link count, total clicks, recent links, and recent
 * activity for the authenticated user.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.5.0
 * @since      Phase 4
 * ============================================================================
 */

// Use the translated page title when translation is available, otherwise a plain one.
if (function_exists('__')) {
    $pageTitle = __('dashboard.title');
} else {
    $pageTitle = 'Dashboard';
}
// Use the translated page description when translation is available, otherwise a plain one.
if (function_exists('__')) {
    $pageDesc = __('dashboard.description');
} else {
    $pageDesc = 'Overview of your short links and activity.';
}

// Find the signed-in person and keep their user number for the queries below.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];

// ============================================================================
// Warnings about global administrator accounts (#456, D-172)
// ============================================================================
$adminRestores = []; // Restores of the last 30 days, for global administrators only.
$onlyOneAdmin  = false; // Whether to say that one global administrator is not enough.

// Only a global administrator is shown these.
if (hasMinimumRole((string) $currentUser['role'], 'GlobalAdmin'))
{
    require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'admin_account_events.php'; // What happened, and how many there are.

    $readRestores = g2ml_recentAdminRestores(); // Null when the log cannot be read.

    // Show them when they could be read.
    if (is_array($readRestores))
    {
        $adminRestores = $readRestores;
    }

    $usableAdmins = g2ml_usableGlobalAdminCount(); // Null when not known.
    $onlyOneAdmin = ($usableAdmins !== null && $usableAdmins <= 1); // Say nothing when not known.
}

// ============================================================================
// Fetch dashboard stats
// ============================================================================

// Total links created by this user
$linkCountRow = dbSelectOne(
    "SELECT COUNT(*) AS cnt FROM tblShortURLs WHERE createdByUserUID = ?",
    'i',
    [$userUID]
);
// Count the links, or use 0 when the query found no row or failed.
if (($linkCountRow !== null && $linkCountRow !== false)) {
    $totalLinks = (int) $linkCountRow['cnt'];
} else {
    $totalLinks = 0;
}

// Clicks across all the user's links. A plan with a statistics window (#259)
// is shown the clicks inside it; the links' all-time counters are statistics
// too, so they are used only when there is no limit.
// Find the statistics window for this plan and the earliest moment it allows.
$windowDays  = g2ml_analyticsWindowDays((string) $currentUser['orgHandle'], (int) $userUID);
$windowSince = g2ml_analyticsEarliestAllowed($windowDays, time());

// With a statistics window, count the clicks inside it; without one, add up the links' own counters.
if ($windowSince !== null)
{
    $totalClicks = g2ml_analyticsUserClicksSince((int) $userUID, $windowSince);
}
else
{
    $clickCountRow = dbSelectOne(
        "SELECT COALESCE(SUM(clickCount), 0) AS total FROM tblShortURLs WHERE createdByUserUID = ?",
        'i',
        [$userUID]
    );
    // Use the summed clicks, or 0 when the query found no row or failed.
    if (($clickCountRow !== null && $clickCountRow !== false)) {
        $totalClicks = (int) $clickCountRow['total'];
    } else {
        $totalClicks = 0;
    }
}

// Active links
$activeCountRow = dbSelectOne(
    "SELECT COUNT(*) AS cnt FROM tblShortURLs WHERE createdByUserUID = ? AND isActive = 1",
    'i',
    [$userUID]
);
// Count the active links, or use 0 when the query found no row or failed.
if (($activeCountRow !== null && $activeCountRow !== false)) {
    $activeLinks = (int) $activeCountRow['cnt'];
} else {
    $activeLinks = 0;
}

// Recent links (last 5)
$recentLinks = dbSelect(
    "SELECT urlUID, shortCode, destinationURL, clickCount, isActive, createdAt
     FROM tblShortURLs
     WHERE createdByUserUID = ?
     ORDER BY createdAt DESC
     LIMIT 5",
    'i',
    [$userUID]
);

// If the query failed, show an empty list.
if ($recentLinks === false)
{
    $recentLinks = [];
}

// With a statistics window, replace each recent link's click count with the clicks inside the window.
if ($windowSince !== null)
{
    // Look up the clicks inside the window for all five links at once.
    $recentClicks = g2ml_analyticsLinkClicksSince(array_map('intval', array_column($recentLinks, 'urlUID')), $windowSince);

    // Go through each recent link in turn.
    foreach (array_keys($recentLinks) as $recentIndex)
    {
        // Work out the link number once, to look its clicks up.
        $recentClickKey = (int) $recentLinks[$recentIndex]['urlUID'];

        // Use the clicks found for this link, or 0 when none were found.
        if (isset($recentClicks[$recentClickKey]))
        {
            $recentLinks[$recentIndex]['clickCount'] = $recentClicks[$recentClickKey];
        }
        else
        {
            $recentLinks[$recentIndex]['clickCount'] = 0;
        }
    }
}

// Choose the labels for the click figures: translated when possible, and longer when a window applies.
if (function_exists('__')) {
    $clicksStatLabel   = __('dashboard.stat_total_clicks');
    $clicksColumnLabel = __('dashboard.col_clicks');
    if ($windowDays !== null) {
        $clicksStatLabel   = __('dashboard.stat_clicks_window', ['days' => $windowDays]);
        $clicksColumnLabel = __('links.col_clicks_window', ['days' => $windowDays]);
    }
} else {
    $clicksStatLabel   = 'Total Clicks';
    $clicksColumnLabel = 'Clicks';
    if ($windowDays !== null) {
        $clicksStatLabel   = 'Clicks in the last ' . $windowDays . ' days';
        $clicksColumnLabel = 'Clicks (last ' . $windowDays . ' days)';
    }
}

// Get default short domain for building full URLs
if (function_exists('getDefaultShortDomain')) {
    $shortDomain = getDefaultShortDomain($currentUser['orgHandle']);
} else {
    $shortDomain = 'g2my.link';
}
?>

<!-- ====================================================================== -->
<!-- Dashboard Header                                                        -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="dashboard-heading">
    <div class="container">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h1 id="dashboard-heading" class="h2 mb-1">
                    <i class="fas fa-tachometer-alt" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('dashboard.heading'); } else { echo 'Dashboard'; } // The page heading, translated when possible. ?>
                </h1>
                <p class="text-body-secondary mb-0">
                    <?php if (function_exists('__')) { echo __('dashboard.welcome'); } else { echo 'Welcome back, ' . g2ml_sanitiseOutput($currentUser['firstName']) . '!'; } ?>
                </p>
            </div>
            <a href="/links/create" class="btn btn-primary">
                <i class="fas fa-plus" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('dashboard.create_link'); } else { echo 'Create Link'; } ?>
            </a>
        </div>

        <?php foreach ($adminRestores as $adminRestore) { // One notice for each restore of the last 30 days (#456). ?>
        <div class="alert alert-warning" role="note">
            <?php echo g2ml_sanitiseOutput(g2ml_words('dashboard.admin_restored', 'On {date} somebody used the setup wizard to ask for a password reset link for the global administrator account {name}. If you did not expect this, change the server\'s passwords and check that account.', ['date' => g2ml_userDate($adminRestore['createdAt']), 'name' => $adminRestore['username']])); // When and which. ?>
        </div>
        <?php } // End of the restores. ?>
        <?php if ($onlyOneAdmin) { // Losing this one account would lock staff out. ?>
        <div class="alert alert-warning" role="note">
            <?php echo g2ml_sanitiseOutput(g2ml_words('dashboard.one_global_admin', 'Fewer than two global administrators can be relied on: able to sign in, with no end date on the role, and not waiting to be erased. If that goes to none, the server\'s files are the only way back in. Add one on the staff page: account menu, "Staff: global administrators".')); // What to do. ?>
        </div>
        <?php } // End of the warning. ?>

        <!-- ============================================================== -->
        <!-- Stats Cards                                                     -->
        <!-- ============================================================== -->
        <div class="row g-4 mb-4">
            <div class="col-md-4">
                <div class="card shadow-sm h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-link fa-2x text-primary mb-2" aria-hidden="true"></i>
                        <p class="display-6 fw-bold mb-0"><?php echo number_format($totalLinks); // How many links the person has made. ?></p>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('dashboard.stat_total_links'); } else { echo 'Total Links'; } ?>
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card shadow-sm h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-mouse-pointer fa-2x text-success mb-2" aria-hidden="true"></i>
                        <p class="display-6 fw-bold mb-0"><?php echo number_format($totalClicks); ?></p>
                        <p class="text-body-secondary mb-0">
                            <?php echo g2ml_sanitiseOutput($clicksStatLabel); ?>
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card shadow-sm h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-check-circle fa-2x text-info mb-2" aria-hidden="true"></i>
                        <p class="display-6 fw-bold mb-0"><?php echo number_format($activeLinks); ?></p>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('dashboard.stat_active_links'); } else { echo 'Active Links'; } ?>
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- Recent Links                                                    -->
        <!-- ============================================================== -->
        <div class="card shadow-sm">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h5 mb-0">
                    <i class="fas fa-clock" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('dashboard.recent_links'); } else { echo 'Recent Links'; } ?>
                </h2>
                <a href="/links" class="btn btn-sm btn-outline-primary">
                    <?php if (function_exists('__')) { echo __('dashboard.view_all'); } else { echo 'View All'; } ?>
                </a>
            </div>
            <div class="card-body p-0">
                <?php if (count($recentLinks) === 0) { ?>
                <div class="p-4 text-center text-body-secondary">
                    <i class="fas fa-link fa-2x mb-2" aria-hidden="true"></i>
                    <p class="mb-2"><?php if (function_exists('__')) { echo __('dashboard.no_links'); } else { echo 'No links yet.'; } ?></p>
                    <a href="/links/create" class="btn btn-primary btn-sm">
                        <i class="fas fa-plus" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('dashboard.create_first'); } else { echo 'Create Your First Link'; } ?>
                    </a>
                </div>
                <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0" aria-label="<?php if (function_exists('__')) { echo __('dashboard.recent_links'); } else { echo 'Recent Links'; } ?>">
                        <thead>
                            <tr>
                                <th scope="col"><?php if (function_exists('__')) { echo __('dashboard.col_short_url'); } else { echo 'Short URL'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('dashboard.col_destination'); } else { echo 'Destination'; } ?></th>
                                <th scope="col" class="text-center"><?php echo g2ml_sanitiseOutput($clicksColumnLabel); ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('dashboard.col_status'); } else { echo 'Status'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('dashboard.col_created'); } else { echo 'Created'; } ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentLinks as $link) { ?>
                            <tr>
                                <td>
                                    <a href="https://<?php echo g2ml_sanitiseOutput($shortDomain . '/' . $link['shortCode']); ?>"
                                       target="_blank" rel="noopener noreferrer" class="fw-bold text-decoration-none">
                                        <?php echo g2ml_sanitiseOutput($shortDomain . '/' . $link['shortCode']); ?><?php echo newTabNotice(); ?>
                                    </a>
                                </td>
                                <td class="text-truncate" style="max-width:250px;" title="<?php echo g2ml_sanitiseOutput($link['destinationURL']); ?>">
                                    <?php echo g2ml_sanitiseOutput($link['destinationURL']); ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-secondary"><?php echo number_format((int) $link['clickCount']); ?></span>
                                </td>
                                <td>
                                    <?php if ((int) $link['isActive']) { ?>
                                    <span class="badge bg-success"><?php if (function_exists('__')) { echo __('dashboard.active'); } else { echo 'Active'; } ?></span>
                                    <?php } else { ?>
                                    <span class="badge bg-secondary"><?php if (function_exists('__')) { echo __('dashboard.inactive'); } else { echo 'Inactive'; } ?></span>
                                    <?php } ?>
                                </td>
                                <td>
                                    <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($link['createdAt'])); // UTC, marked as UTC. ?>">
                                        <?php echo g2ml_sanitiseOutput(g2ml_userDate($link['createdAt'])); // In the person's time zone (#353). ?>
                                    </time>
                                </td>
                            </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
                <?php } ?>
            </div>
        </div>
    </div>
</section>
