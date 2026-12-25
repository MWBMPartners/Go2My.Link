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
 * 🏢 Go2My.Link — Organisation Overview (Admin Dashboard)
 * ============================================================================
 *
 * Shows the user's current organisation details, stats, and quick links
 * to management pages. Users in [default] org see a "Create Organisation" CTA.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.6.0
 * @since      Phase 5
 * ============================================================================
 */

// Use the translated page title and description when translation is available, otherwise plain ones.
if (function_exists('__')) {
    $pageTitle = __('org.title');
} else {
    $pageTitle = 'Organisation';
}
if (function_exists('__')) {
    $pageDesc = __('org.description');
} else {
    $pageDesc = 'Manage your organisation settings and members.';
}

// Find the signed-in person, their organisation, and whether they may manage it.
$currentUser = getCurrentUser();
$orgHandle   = $currentUser['orgHandle'];
$isDefault   = ($orgHandle === '[default]');
$isAdmin     = canManageOrg($orgHandle);
?>

<section class="py-4" aria-labelledby="org-heading">
    <div class="container">

        <?php if ($isDefault) { // A person in no organisation sees the invitation to create one. ?>
        <!-- ================================================================ -->
        <!-- No Organisation — Create CTA                                      -->
        <!-- ================================================================ -->
        <div class="text-center py-5">
            <i class="fas fa-building fa-4x text-body-secondary mb-4" aria-hidden="true"></i>
            <h1 id="org-heading" class="h2 mb-3">
                <?php if (function_exists('__')) { echo __('org.no_org_heading'); } else { echo 'No Organisation'; } ?>
            </h1>
            <p class="text-body-secondary mb-4" style="max-width:500px; margin:0 auto;">
                <?php if (function_exists('__')) { echo __('org.no_org_desc'); } else { echo 'You\'re not currently part of an organisation. Create one to manage team members, custom domains, and branded short links.'; } ?>
            </p>
            <a href="/org/create" class="btn btn-primary btn-lg">
                <i class="fas fa-plus-circle" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('org.create_btn'); } else { echo 'Create Organisation'; } ?>
            </a>
        </div>

        <?php } else { // Otherwise show the organisation's overview. ?>
        <!-- ================================================================ -->
        <!-- Organisation Overview                                             -->
        <!-- ================================================================ -->
        <?php
        $failedReads = dbFailedReadCount(); // Before asking.
        $org         = getOrganisation($orgHandle);

        // Show an error and stop when the organisation cannot be found or read.
        if ($org === null)
        {
            g2ml_renderOrganisationUnavailable(dbFailedReadCount() !== $failedReads); // "Not found" or "try again" (#451).
            return;
        }

        $memberCount    = getOrgMemberCount($orgHandle);
        $domains        = getOrgDomains($orgHandle);
        $shortDomains   = getOrgShortDomains($orgHandle);
        $linkCount      = dbSelectOne(
            "SELECT COUNT(*) AS cnt FROM tblShortURLs WHERE orgHandle = ? AND " . g2ml_linkNotErasedSQL(), // Erased links are not counted (#447).
            's',
            [$orgHandle]
        );
        // The number of links, or 0 when the count could not be read.
        $totalLinks = 0;
        if (isset($linkCount['cnt']))
        {
            $totalLinks = (int) $linkCount['cnt']; // The count the database gave.
        }

        // The tier's name when it has one, otherwise its identifier.
        if (isset($org['tierName']))
        {
            $tierLabel = $org['tierName']; // The readable tier name.
        }
        else
        {
            $tierLabel = $org['tierID']; // No name: fall back to the identifier.
        }
        ?>

        <h1 id="org-heading" class="h2 mb-4">
            <i class="fas fa-building" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($org['orgName']); // The organisation's name. ?>
        </h1>

        <!-- Stats Cards -->
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-lg-3">
                <div class="card shadow-sm text-center">
                    <div class="card-body">
                        <i class="fas fa-users fa-2x text-primary mb-2" aria-hidden="true"></i>
                        <h2 class="h4 mb-0"><?php echo number_format($memberCount); // How many members the organisation has. ?></h2>
                        <p class="text-body-secondary small mb-0">Members</p>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="card shadow-sm text-center">
                    <div class="card-body">
                        <i class="fas fa-link fa-2x text-success mb-2" aria-hidden="true"></i>
                        <h2 class="h4 mb-0"><?php echo number_format($totalLinks); ?></h2>
                        <p class="text-body-secondary small mb-0">Short Links</p>
                    </div>
                </div>
            </div>
            <?php if (count($domains) > 0) { ?>
            <div class="col-sm-6 col-lg-3">
                <div class="card shadow-sm text-center">
                    <div class="card-body">
                        <i class="fas fa-globe fa-2x text-info mb-2" aria-hidden="true"></i>
                        <h2 class="h4 mb-0"><?php echo number_format(count($domains)); ?></h2>
                        <p class="text-body-secondary small mb-0">Custom Domains (Legacy)</p>
                    </div>
                </div>
            </div>
            <?php } ?>
            <div class="col-sm-6 col-lg-3">
                <div class="card shadow-sm text-center">
                    <div class="card-body">
                        <i class="fas fa-bolt fa-2x text-warning mb-2" aria-hidden="true"></i>
                        <h2 class="h4 mb-0"><?php echo number_format(count($shortDomains)); ?></h2>
                        <p class="text-body-secondary small mb-0">Short Domains</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Organisation Details Card -->
        <div class="row g-4">
            <div class="col-lg-6">
                <div class="card shadow-sm h-100">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h5 mb-0">
                            <i class="fas fa-info-circle" aria-hidden="true"></i> Details
                        </h2>
                        <?php if ($isAdmin) { // Only a manager sees the link to the settings. ?>
                        <a href="/org/settings" class="btn btn-outline-primary btn-sm">
                            <i class="fas fa-cog" aria-hidden="true"></i> Settings
                        </a>
                        <?php } ?>
                    </div>
                    <div class="card-body">
                        <dl class="row mb-0">
                            <dt class="col-sm-4">Handle</dt>
                            <dd class="col-sm-8"><code><?php echo g2ml_sanitiseOutput($org['orgHandle']); ?></code></dd>

                            <dt class="col-sm-4">Tier</dt>
                            <dd class="col-sm-8">
                                <span class="badge bg-secondary"><?php echo g2ml_sanitiseOutput($tierLabel); // The tier name or identifier. ?></span>
                            </dd>

                            <?php if (!empty($org['orgURL'])) { // Show the website only when the organisation has one. ?>
                            <dt class="col-sm-4">Website</dt>
                            <dd class="col-sm-8">
                                <a href="<?php echo g2ml_sanitiseOutput($org['orgURL']); ?>" target="_blank" rel="noopener noreferrer" class="text-break">
                                    <?php echo g2ml_sanitiseOutput($org['orgURL']); ?><?php echo newTabNotice(); ?>
                                </a>
                            </dd>
                            <?php } ?>

                            <?php if (!empty($org['orgDescription'])) { // Show the description only when the organisation has one. ?>
                            <dt class="col-sm-4">Description</dt>
                            <dd class="col-sm-8"><?php echo g2ml_sanitiseOutput($org['orgDescription']); ?></dd>
                            <?php } ?>

                            <dt class="col-sm-4">Created</dt>
                            <dd class="col-sm-8">
                                <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($org['createdAt'])); // UTC, marked as UTC. ?>">
                                    <?php echo g2ml_sanitiseOutput(g2ml_userDate($org['createdAt'])); // In the person's time zone (#353). ?>
                                </time>
                            </dd>
                        </dl>
                    </div>
                </div>
            </div>

            <!-- Quick Links -->
            <div class="col-lg-6">
                <div class="card shadow-sm h-100">
                    <div class="card-header">
                        <h2 class="h5 mb-0">
                            <i class="fas fa-th-large" aria-hidden="true"></i> Management
                        </h2>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php if ($isAdmin) { ?>
                        <a href="/org/members" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                            <span><i class="fas fa-users fa-fw" aria-hidden="true"></i> Members</span>
                            <span class="badge bg-primary rounded-pill"><?php echo number_format($memberCount); ?></span>
                        </a>
                        <a href="/org/short-domains" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                            <span><i class="fas fa-bolt fa-fw" aria-hidden="true"></i> Short Domains</span>
                            <span class="badge bg-primary rounded-pill"><?php echo number_format(count($shortDomains)); ?></span>
                        </a>
                        <?php
                        // The old "Custom Domains" page routes nothing. It is
                        // offered only while there is an old row to look at or
                        // remove (#293).
                        if (count($domains) > 0) { ?>
                        <a href="/org/domains" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                            <span><i class="fas fa-globe fa-fw" aria-hidden="true"></i> Custom Domains <span class="badge bg-secondary ms-1">Legacy</span></span>
                            <span class="badge bg-primary rounded-pill"><?php echo number_format(count($domains)); ?></span>
                        </a>
                        <?php } ?>
                        <a href="/api-keys" class="list-group-item list-group-item-action">
                            <i class="fas fa-key fa-fw" aria-hidden="true"></i> API Keys
                        </a>
                        <a href="/org/settings" class="list-group-item list-group-item-action">
                            <i class="fas fa-cog fa-fw" aria-hidden="true"></i> Organisation Settings
                        </a>
                        <?php } else { ?>
                        <div class="list-group-item text-body-secondary">
                            <i class="fas fa-lock fa-fw" aria-hidden="true"></i>
                            Organisation management requires Admin permissions.
                        </div>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </div>

        <?php } ?>

    </div>
</section>
