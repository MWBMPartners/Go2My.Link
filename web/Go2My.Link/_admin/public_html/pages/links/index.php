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
 * 🔗 Go2My.Link — Links List (Admin Dashboard)
 * ============================================================================
 *
 * Paginated list of the user's short links with search, filter, and
 * delete actions.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.5.0
 * @since      Phase 4
 * ============================================================================
 */

// Use the translated page title when translation is available, otherwise a plain one.
if (function_exists('__')) {
    $pageTitle = __('links.title');
} else {
    $pageTitle = 'My Links';
}
// Use the translated page description when translation is available, otherwise a plain one.
if (function_exists('__')) {
    $pageDesc = __('links.description');
} else {
    $pageDesc = 'Manage your short links.';
}

// Find the signed-in person and keep their user number for the queries below.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];

// ============================================================================
// Handle delete action (POST)
// ============================================================================

// The message to show after a delete that worked (kept across the redirect), and no delete error yet.
$deleteMessage = '';
if (isset($GLOBALS['_g2ml_saved']['message']))
{
    $deleteMessage = (string) $GLOBALS['_g2ml_saved']['message']; // Left by the redirect that followed a change that worked.
}
$deleteError   = '';

// Handle a delete request sent with the form.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete')
{
    // The security token sent with the form, or an empty one when none was sent.
    $csrfToken = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked below.
    }

    // ========================================================================
    // 🔒 #147 — CSRF form-name namespacing
    // ========================================================================
    // This delete form is rendered once PER ROW (one form per short link), so
    // its CSRF token must be namespaced by the row's own urlUID. Otherwise
    // g2ml_generateCSRFToken() (which keeps only the newest few tokens per
    // form name, see security.php) pushes out earlier rows' tokens as the
    // loop renders later rows' forms, and the first rows would fail with
    // "Session expired". (Before #291 it kept only one, so every row except
    // the LAST-rendered one failed.)
    // ========================================================================

    // The link number sent with the form, or 0 when none was sent.
    $urlUID = 0;
    if (isset($_POST['url_uid']))
    {
        $urlUID = (int) $_POST['url_uid']; // Made a whole number.
    }

    // Refuse the delete when the form's security token is not valid.
    if (!g2ml_validateCSRFToken($csrfToken, 'delete_link_' . $urlUID))
    {
        $deleteError = 'Session expired. Please try again.';
    }
    else
    {
        // The short code sent with the form, or an empty one when none was sent.
        $deleteCodeRaw = '';
        if (isset($_POST['short_code']))
        {
            $deleteCodeRaw = $_POST['short_code']; // Tags and surrounding blanks are removed just below.
        }
        $deleteCode = g2ml_sanitiseInput($deleteCodeRaw);

        // Ownership check + soft delete (set isActive = 0). On a link staff
        // have blocked, it also stays off when the block is removed (D-026).
        $result = dbUpdate(
            "UPDATE tblShortURLs SET isActive = 0,
                `staffPreviousIsActive` = IF(`staffDisabledAt` IS NULL, NULL, 0)
             WHERE shortCode = ? AND createdByUserUID = ? AND urlUID = ?",
            'sii',
            // urlUID too: one person can own the same code in two organisations (D-140).
            [$deleteCode, $userUID, $urlUID]
        );

        // Report success when a row was changed; no row changed, or a database failure, counts as a failure.
        if ($result !== false && $result > 0)
        {
            logActivity('delete_link', 'success', 200, [
                'userUID'   => $userUID,
                'shortCode' => $deleteCode,
            ]);
            $deleteMessage = 'Link deactivated successfully.';
            $GLOBALS['_g2ml_after_save'] = ['message' => $deleteMessage];
        }
        else
        {
            $deleteError = 'Could not deactivate link. It may not exist or you may not own it.';
        }
    }
}

// ============================================================================
// Search, filter, pagination parameters
// ============================================================================

$searchRaw = ''; // The search words from the address, if any.
if (isset($_GET['search']))
{
    $searchRaw = $_GET['search']; // Tags and surrounding blanks are removed just below.
}
$filterRaw = ''; // The status filter from the address, if any.
if (isset($_GET['filter']))
{
    $filterRaw = $_GET['filter']; // Tags and surrounding blanks are removed just below.
}
$pageRaw = 1; // The page number from the address, or the first page.
if (isset($_GET['page']))
{
    $pageRaw = $_GET['page']; // Made a whole number just below.
}
$search     = g2ml_sanitiseInput($searchRaw);
$filter     = g2ml_sanitiseInput($filterRaw); // 'active', 'inactive', or ''
$page       = max(1, (int) $pageRaw);
$perPage    = 20;
$offset     = ($page - 1) * $perPage;

// Build query
$whereConditions = ['s.createdByUserUID = ?'];
$whereTypes      = 'i';
$whereParams     = [$userUID];

// Add the search words to the query when there are any.
if ($search !== '')
{
    $whereConditions[] = '(s.shortCode LIKE ? OR s.destinationURL LIKE ? OR s.title LIKE ?)';
    $searchWild        = '%' . $search . '%';
    $whereTypes       .= 'sss';
    $whereParams[]     = $searchWild;
    $whereParams[]     = $searchWild;
    $whereParams[]     = $searchWild;
}

// Add the status filter to the query when one was chosen.
if ($filter === 'active')
{
    $whereConditions[] = 's.isActive = 1';
}
elseif ($filter === 'inactive')
{
    $whereConditions[] = 's.isActive = 0';
}

// Join the conditions into one SQL condition.
$whereSQL = implode(' AND ', $whereConditions);

// Get total count for pagination
$countRow = dbSelectOne(
    "SELECT COUNT(*) AS cnt FROM tblShortURLs s WHERE " . $whereSQL,
    $whereTypes,
    $whereParams
);
if (($countRow !== null && $countRow !== false)) {
    $totalCount = (int) $countRow['cnt'];
} else {
    $totalCount = 0;
}
$totalPages = max(1, (int) ceil($totalCount / $perPage));

// Fetch links for current page
$linksParams   = $whereParams;
$linksTypes    = $whereTypes . 'ii';
$linksParams[] = $perPage;
$linksParams[] = $offset;

// Fetch this page of links, with their category names.
$links = dbSelect(
    "SELECT s.urlUID, s.shortCode, s.destinationURL, s.title, s.clickCount,
            s.isActive, s.createdAt, s.startDate, s.endDate,
            s.`staffDisabledAt`,
            c.categoryName
     FROM tblShortURLs s
     LEFT JOIN tblCategories c ON s.categoryID = c.categoryID AND c.orgHandle = s.orgHandle
     WHERE " . $whereSQL . "
     ORDER BY s.createdAt DESC
     LIMIT ? OFFSET ?",
    $linksTypes,
    $linksParams
);

// If the query failed, show no links.
if ($links === false)
{
    $links = [];
}

// ============================================================================
// 🗓️ Click figures inside the plan's statistics window (#259)
// ============================================================================
// A link's all-time counter is a statistic, so a plan with a window sees only
// the clicks inside it. The stored counter is not changed.
$windowDays        = g2ml_analyticsWindowDays((string) $currentUser['orgHandle'], (int) $userUID);
$windowSince       = g2ml_analyticsEarliestAllowed($windowDays, time());
$clicksColumnLabel = 'Clicks';

// With a statistics window, replace each link's click count with the clicks inside the window.
if ($windowSince !== null)
{
    $windowClicks = g2ml_analyticsLinkClicksSince(array_map('intval', array_column($links, 'urlUID')), $windowSince);

    // Go through each link on the page.
    foreach (array_keys($links) as $linkIndex)
    {
        // The link number, worked out once, to look its clicks up.
        $windowClickKey = (int) $links[$linkIndex]['urlUID'];

        // Use the clicks found for this link, or 0 when none were found.
        if (isset($windowClicks[$windowClickKey]))
        {
            $links[$linkIndex]['clickCount'] = $windowClicks[$windowClickKey];
        }
        else
        {
            $links[$linkIndex]['clickCount'] = 0;
        }
    }

    // Use the translated column title when translation is available, otherwise a plain one.
    if (function_exists('__')) {
        $clicksColumnLabel = __('links.col_clicks_window', ['days' => $windowDays]);
    } else {
        $clicksColumnLabel = 'Clicks (last ' . $windowDays . ' days)';
    }
}

// ============================================================================
// 🏷️ Tags for the listed links (FG-002)
// ============================================================================
// Fetch every tag for the links on this page in ONE query (avoids an N+1 loop)
// by binding the page's urlUIDs into a dynamically sized IN (...) clause. The
// placeholder count is derived from the number of rows on the page (structure,
// not user data); every bound value is still a prepared-statement parameter, so
// no value is interpolated into SQL. Results are grouped into $tagsByURL keyed
// by urlUID for O(1) lookup while rendering.
//
// 📖 Reference: web/_sql/schema/020_shorturls_categories_tags.sql (tblShortURLTags, tblTags)
// ============================================================================
$tagsByURL = [];

// When there are links on the page, fetch all their tags in one query.
if (count($links) > 0)
{
    $urlUIDs = [];

    // Collect the link numbers on this page.
    foreach ($links as $link)
    {
        $urlUIDs[] = (int) $link['urlUID'];
    }

    // Make one question mark and one type letter for each link number.
    $tagPlaceholders = implode(', ', array_fill(0, count($urlUIDs), '?'));
    $tagTypes        = str_repeat('i', count($urlUIDs));

    // Fetch every tag for these links.
    $tagRows = dbSelect(
        "SELECT st.urlUID, t.tagName, t.tagSlug
         FROM tblShortURLTags st
         INNER JOIN tblTags t ON st.tagUID = t.tagUID
         WHERE st.urlUID IN (" . $tagPlaceholders . ")
         ORDER BY t.tagName ASC",
        $tagTypes,
        $urlUIDs
    );

    // Group the tags by link number when the query worked; a failed query leaves them empty.
    if ($tagRows !== false)
    {
        foreach ($tagRows as $tagRow)
        {
            $ownerUID = (int) $tagRow['urlUID'];

            // Start the list for this link number when it has none yet.
            if (!isset($tagsByURL[$ownerUID]))
            {
                $tagsByURL[$ownerUID] = [];
            }

            // Add this tag's name to the link's list.
            $tagsByURL[$ownerUID][] = $tagRow['tagName'];
        }
    }
}

// Get default short domain
if (function_exists('getDefaultShortDomain')) {
    $shortDomain = getDefaultShortDomain($currentUser['orgHandle']);
} else {
    $shortDomain = 'g2my.link';
}
?>

<!-- ====================================================================== -->
<!-- Links Header                                                            -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="links-heading">
    <div class="container">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h1 id="links-heading" class="h2 mb-0">
                <i class="fas fa-link" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('links.heading'); } else { echo 'My Links'; } // The page heading, translated when possible. ?>
                <span class="badge bg-secondary fs-6"><?php echo number_format($totalCount); ?></span>
            </h1>
            <a href="/links/create" class="btn btn-primary">
                <i class="fas fa-plus" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('links.create_new'); } else { echo 'Create Link'; } ?>
            </a>
        </div>

        <?php if ($deleteMessage !== '') { // Show the success message when there is one. ?>
        <div class="alert alert-success alert-dismissible fade show" role="status">
            <i class="fas fa-check-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($deleteMessage); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php } ?>

        <?php if ($deleteError !== '') { // Show the error message when there is one. ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($deleteError); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php } ?>

        <!-- ============================================================== -->
        <!-- Search & Filter Bar                                             -->
        <!-- ============================================================== -->
        <div class="card shadow-sm mb-4">
            <div class="card-body py-3">
                <form action="/links" method="GET" class="row g-2 align-items-end">
                    <div class="col-md-6">
                        <label for="search-input" class="form-label visually-hidden">Search</label>
                        <input type="text" class="form-control" id="search-input" name="search"
                               placeholder="<?php if (function_exists('__')) { echo __('links.search_placeholder'); } else { echo 'Search by short code, URL, or title...'; } // The hint text, translated when possible. ?>"
                               value="<?php echo g2ml_sanitiseOutput($search); ?>">
                    </div>
                    <div class="col-md-3">
                        <label for="filter-select" class="form-label visually-hidden">Filter</label>
                        <select class="form-select" id="filter-select" name="filter">
                            <option value="" <?php if ($filter === '') { echo 'selected'; } ?>>All Links</option>
                            <option value="active" <?php if ($filter === 'active') { echo 'selected'; } ?>>Active Only</option>
                            <option value="inactive" <?php if ($filter === 'inactive') { echo 'selected'; } ?>>Inactive Only</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button type="submit" class="btn btn-outline-primary w-100">
                            <i class="fas fa-search" aria-hidden="true"></i> Search
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- Links Table                                                     -->
        <!-- ============================================================== -->
        <div class="card shadow-sm">
            <div class="card-body p-0">
                <?php if (count($links) === 0) { ?>
                <div class="p-4 text-center text-body-secondary">
                    <i class="fas fa-link fa-2x mb-2" aria-hidden="true"></i>
                    <p class="mb-0"><?php if (function_exists('__')) { echo __('links.no_links'); } else { echo 'No links found.'; } ?></p>
                </div>
                <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0" aria-label="<?php if (function_exists('__')) { echo __('links.heading'); } else { echo 'My Links'; } ?>">
                        <thead>
                            <tr>
                                <th scope="col">Short URL</th>
                                <th scope="col">Destination</th>
                                <th scope="col" class="text-center"><?php echo g2ml_sanitiseOutput($clicksColumnLabel); ?></th>
                                <th scope="col">Status</th>
                                <th scope="col">Created</th>
                                <th scope="col" class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($links as $link) { ?>
                            <tr>
                                <td>
                                    <a href="https://<?php echo g2ml_sanitiseOutput($shortDomain . '/' . $link['shortCode']); ?>"
                                       target="_blank" rel="noopener noreferrer" class="fw-bold text-decoration-none">
                                        <?php echo g2ml_sanitiseOutput($link['shortCode']); ?><?php echo newTabNotice(); ?>
                                    </a>
                                    <?php if (!empty($link['title'])) { ?>
                                    <br><small class="text-body-secondary"><?php echo g2ml_sanitiseOutput($link['title']); ?></small>
                                    <?php } ?>
                                    <?php
                                        // This link's tag names, or none when it has no tags.
                                        $rowTagKey = (int) $link['urlUID']; // Worked out once.
                                        $rowTags   = [];
                                        if (isset($tagsByURL[$rowTagKey]))
                                        {
                                            $rowTags = $tagsByURL[$rowTagKey]; // The tag names found for it.
                                        }
                                        // Show the tag list only when there is at least one tag.
                                    if (count($rowTags) > 0) {
                                    ?>
                                    <div class="mt-1 d-flex flex-wrap gap-1" role="list"
                                         aria-label="<?php if (function_exists('__')) { echo __('links.tags_label'); } else { echo 'Tags'; } ?>">
                                        <?php foreach ($rowTags as $rowTag) { ?>
                                        <span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis border" role="listitem">
                                            <i class="fas fa-tag" aria-hidden="true"></i>
                                            <?php echo g2ml_sanitiseOutput($rowTag); ?>
                                        </span>
                                        <?php } ?>
                                    </div>
                                    <?php } ?>
                                </td>
                                <td class="text-truncate" style="max-width:200px;" title="<?php echo g2ml_sanitiseOutput($link['destinationURL']); ?>">
                                    <?php echo g2ml_sanitiseOutput($link['destinationURL']); ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-secondary"><?php echo number_format((int) $link['clickCount']); ?></span>
                                </td>
                                <td>
                                    <?php
                                    // A switched-on link whose start date has not arrived, or
                                    // whose end date has passed, does not redirect, so it is
                                    // not shown as "Active" (#284). Same checks, in the same
                                    // order, as sp_lookupShortURL, which compares the dates
                                    // with the database's UTC clock.
                                    $linkStatus = 'inactive';
                                    if ((int) $link['isActive'] === 1)
                                    {
                                        $linkStatus = 'active';
                                        $nowUtc     = gmdate('Y-m-d H:i:s');
                                        if (!empty($link['startDate']) && $link['startDate'] > $nowUtc)
                                        {
                                            $linkStatus = 'scheduled';
                                        }
                                        elseif (!empty($link['endDate']) && $link['endDate'] < $nowUtc)
                                        {
                                            $linkStatus = 'expired';
                                        }
                                    }
                                    // Staff switched it off (#325).
                                    if (!empty($link['staffDisabledAt']))
                                    {
                                        $linkStatus = 'staff_disabled';
                                    }
                                    ?>
                                    <?php if ($linkStatus === 'staff_disabled') { ?>
                                    <span class="badge bg-danger text-wrap"><?php if (function_exists('__')) { echo __('links.status_staff_disabled'); } else { echo 'Switched off by staff'; } ?></span>
                                    <?php } elseif ($linkStatus === 'active') { ?>
                                    <span class="badge bg-success">Active</span>
                                    <?php } elseif ($linkStatus === 'expired') { ?>
                                    <span class="badge bg-warning text-dark"><?php if (function_exists('__')) { echo __('links.status_expired'); } else { echo 'Expired'; } ?></span>
                                    <?php } elseif ($linkStatus === 'scheduled') { ?>
                                    <span class="badge bg-info text-dark"><?php if (function_exists('__')) { echo __('links.status_scheduled'); } else { echo 'Scheduled'; } ?></span>
                                    <?php } else { ?>
                                    <span class="badge bg-secondary">Inactive</span>
                                    <?php } ?>
                                </td>
                                <td>
                                    <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($link['createdAt'])); // UTC, marked as UTC. ?>">
                                        <?php echo g2ml_sanitiseOutput(g2ml_userDate($link['createdAt'])); // In the person's time zone (#353). ?>
                                    </time>
                                </td>
                                <td class="text-end">
                                    <a href="/links/edit?id=<?php echo urlencode($link['shortCode']); ?>&amp;uid=<?php echo (int) $link['urlUID']; ?>"
                                       class="btn btn-sm btn-outline-primary"
                                       title="Edit" aria-label="Edit <?php echo g2ml_sanitiseOutput($link['shortCode']); ?>">
                                        <i class="fas fa-edit" aria-hidden="true"></i>
                                    </a>
                                    <form action="/links" method="POST" class="d-inline"
                                          onsubmit="return confirm('Deactivate this link?');">
                                        <?php echo g2ml_csrfField('delete_link_' . (int) $link['urlUID']); ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="url_uid" value="<?php echo (int) $link['urlUID']; ?>">
                                        <input type="hidden" name="short_code" value="<?php echo g2ml_sanitiseOutput($link['shortCode']); ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger"
                                                title="Deactivate" aria-label="Deactivate <?php echo g2ml_sanitiseOutput($link['shortCode']); ?>">
                                            <i class="fas fa-trash" aria-hidden="true"></i>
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

            <?php if ($totalPages > 1) { // Show the page links only when there is more than one page. ?>
            <!-- Pagination -->
            <div class="card-footer">
                <nav aria-label="Links pagination">
                    <ul class="pagination justify-content-center mb-0">
                        <?php if ($page <= 1) { ?>
                        <li class="page-item disabled">
                            <span class="page-link" aria-disabled="true">&laquo; <?php if (function_exists('__')) { echo __('links.page_prev'); } else { echo 'Prev'; } ?></span>
                        </li>
                        <?php } else { ?>
                        <li class="page-item">
                            <a class="page-link" href="?page=<?php echo $page - 1; ?>&search=<?php echo urlencode($search); ?>&filter=<?php echo urlencode($filter); ?>">
                                &laquo; <?php if (function_exists('__')) { echo __('links.page_prev'); } else { echo 'Prev'; } ?>
                            </a>
                        </li>
                        <?php } ?>

                        <?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++) { // One link for each page number near this one. ?>
                        <li class="page-item <?php if ($i === $page) { echo 'active'; } ?>">
                            <a class="page-link" href="?page=<?php echo $i; ?>&search=<?php echo urlencode($search); ?>&filter=<?php echo urlencode($filter); ?>">
                                <?php echo $i; ?>
                            </a>
                        </li>
                        <?php } ?>

                        <?php if ($page >= $totalPages) { // There is no next page after the last one. ?>
                        <li class="page-item disabled">
                            <span class="page-link" aria-disabled="true"><?php if (function_exists('__')) { echo __('links.page_next'); } else { echo 'Next'; } ?> &raquo;</span>
                        </li>
                        <?php } else { ?>
                        <li class="page-item">
                            <a class="page-link" href="?page=<?php echo $page + 1; ?>&search=<?php echo urlencode($search); ?>&filter=<?php echo urlencode($filter); ?>">
                                <?php if (function_exists('__')) { echo __('links.page_next'); } else { echo 'Next'; } ?> &raquo;
                            </a>
                        </li>
                        <?php } ?>
                    </ul>
                </nav>
            </div>
            <?php } ?>
        </div>
    </div>
</section>
