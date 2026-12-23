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
 * Go2My.Link — URL Info / Preview Page (Component A)
 * ============================================================================
 *
 * Displays public information about a short URL. Accepts a short code
 * via the ?code= parameter (set by .htaccess rewrite from /info/CODE)
 * or via a search form, which takes a short URL or just the code (#284).
 *
 * Anonymous view shows: short URL, destination domain (masked path), status,
 * creation date, category, and a prompt to log in for the full destination.
 * An authenticated viewer sees the FULL destination URL instead of the masked
 * domain (FG-003 / #23). Analytics remain a later phase.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.4.0
 * @since      Phase 3
 * ============================================================================
 */

// Kept out of search results (#282).
$pageRobots = 'noindex, nofollow';

// The page title and description for the browser: the translated words, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('info.title');
} else {
    $pageTitle = 'Link Info';
}
if (function_exists('__')) {
    $pageDesc = __('info.description');
} else {
    $pageDesc = 'Preview and inspect a Go2My.Link short URL before visiting.';
}

// ============================================================================
// Determine the short code to look up
// ============================================================================
// Accepts:
//   /info/CODE          — from .htaccess rewrite (?code=CODE)
//   /info?url=g2my.link/CODE — parses the short code from a pasted URL
//   /info?url=CODE      — a bare short code typed into the form (#284)
//   /info?code=CODE     — direct query parameter
// ============================================================================

// Start with no short code, no link, no error and no domain of an organisation's own.
$shortCode  = '';
$linkData   = null;
$infoError  = '';

// #289: the short domain of a pasted address (lower case), when one was
// pasted. '' means g2my.link, or a bare code, or /info/CODE — all of which
// are looked up in the shared g2my.link codes, like the redirect does.
$infoLookupDomain = '';

// Priority 1: ?code= parameter (from .htaccess rewrite or direct)
if (isset($_GET['code']) && is_string($_GET['code']) && $_GET['code'] !== '')
{
    // A custom short code may contain '-' and '_' (G2ML_CUSTOM_CODE_PATTERN
    // in shorturl_create.php). g2ml_infoNormaliseShortCode() REJECTS a code
    // outside that alphabet instead of stripping it — stripping used to turn
    // 'spring-sale' into 'springsale', a lookup for a different link (#204).
    // An invalid code is treated as no code at all: $shortCode stays '' and
    // the page falls back to its existing "no code given" state below.
    $normalisedCode = g2ml_infoNormaliseShortCode((string) $_GET['code']);

    if ($normalisedCode !== null)
    {
        $shortCode = $normalisedCode;
    }
}
// Priority 2: ?url= parameter (parse code from a pasted short URL)
elseif (isset($_GET['url']) && is_string($_GET['url']) && $_GET['url'] !== '')
{
    $inputURL = trim(g2ml_sanitiseInput($_GET['url']));

    // Strip protocol
    $inputURL = preg_replace('#^https?://#i', '', $inputURL);

    // Known short domains
    $shortDomains = ['g2my.link', 'www.g2my.link'];

    // Also add custom org domains from DB
    $customDomains = dbSelect(
        "SELECT shortDomain FROM tblOrgShortDomains WHERE isActive = 1",
        '',
        []
    );

    // dbSelect() only ever returns array|false, so once false is
    // eliminated the remaining value is guaranteed to be an array — no
    // separate is_array() check is needed.
    if ($customDomains !== false)
    {
        foreach ($customDomains as $row)
        {
            $shortDomains[] = strtolower($row['shortDomain']);
        }
    }

    // Try to match domain/code pattern
    foreach ($shortDomains as $domain)
    {
        if (stripos($inputURL, $domain . '/') === 0)
        {
            $codePart = substr($inputURL, strlen($domain) + 1);
            // Extract just the code (stop at ? or # or /)
            $codePart = strtok($codePart, '?#/');

            // Validate against the same alphabet a custom code is created
            // with (letters, digits, '-', '_') instead of stripping other
            // characters out — stripping used to turn 'spring-sale' into
            // 'springsale', a lookup for a different link (#204). An invalid
            // code leaves $shortCode at '', which the check just below this
            // loop already reports as the existing "invalid URL" error.
            $normalisedCodePart = g2ml_infoNormaliseShortCode($codePart);

            // Keep the code only if it passes the character check, and remember an organisation's own domain so the lookup uses that organisation's links.
            if ($normalisedCodePart !== null)
            {
                $shortCode = $normalisedCodePart;

                // Remember an organisation's own domain, so the code is
                // looked up among that organisation's links (#289).
                if ($domain !== 'g2my.link' && $domain !== 'www.g2my.link')
                {
                    $infoLookupDomain = $domain;
                }
            }
            break;
        }
    }

    // A bare short code, as the help text invites ("or just the short code"),
    // has no domain and no slash (#284).
    if ($shortCode === '' && strpos($inputURL, '/') === false && strpos($inputURL, '.') === false)
    {
        $normalisedBareCode = g2ml_infoNormaliseShortCode($inputURL);

        // Keep the bare code only if it passes the character check.
        if ($normalisedBareCode !== null)
        {
            $shortCode = $normalisedBareCode;
        }
    }

    // No usable code was found in what was typed: say so.
    if ($shortCode === '')
    {
        if (function_exists('__')) {
            $infoError = __('info.error_invalid_url');
        } else {
            $infoError = 'Could not extract a short code from that URL. Please enter a valid Go2My.Link short URL.';
        }
    }
}

// ============================================================================
// Look up the short URL if we have a code
// ============================================================================

if ($shortCode !== '')
{
    // The page shown is the one for this code, whichever way it was asked
    // for, so its og:url is /info/CODE rather than the empty form at /info
    // (#282). $shortCode only ever holds letters, digits, "-" and "_".
    $pageURLPath = '/info/' . $shortCode;

    // #289: the same link the address would open — the shared g2my.link
    // codes, whoever owns the link, or an organisation's own verified
    // domain. See g2ml_findLinkForInfo() in shorturl_create.php.
    $linkData = null;

    // Look the link up when the lookup helper is loaded; without it nothing is found.
    if (function_exists('g2ml_findLinkForInfo'))
    {
        $linkData = g2ml_findLinkForInfo($shortCode, $infoLookupDomain);
    }

    // Nothing was found for that code: say so.
    if ($linkData === null)
    {
        if (function_exists('__')) {
            $infoError = __('info.error_not_found');
        } else {
            $infoError = 'No link found with that short code.';
        }
        $linkData = null;
    }
}

// ============================================================================
// Destination display — public-vs-authenticated view (FG-003 / #23)
// ============================================================================
// A short URL redirects publicly, so its destination is not a secret. Anonymous
// viewers see the destination domain with the path masked for privacy; a
// signed-in viewer sees the FULL destination — the documented, intended
// behaviour. The decision lives in the pure, unit-tested helper
// g2ml_infoDisplayDestination() (web/Go2My.Link/_functions/info_display.php),
// so it can be verified without a session. The returned string is escaped as
// text at the point of output below.
// ============================================================================

// Treat the viewer as not signed in until the check below says otherwise.
$isViewerAuthenticated = false;

// Ask whether the viewer is signed in, when the helper is loaded.
if (function_exists('isAuthenticated'))
{
    $isViewerAuthenticated = isAuthenticated();
}

// The destination text to show; empty until it is worked out.
$destinationDisplay = '';

// A link staff have switched off (#325, D-027): its destination is not shown to
// anybody, signed in or not, and neither is its title, which the owner wrote
// and which may repeat the address.
$staffBlocked = ($linkData !== null && !empty($linkData['staffDisabledAt']));

// A link switched off by staff shows no destination or title to anybody; any other link shows what this viewer may see.
if ($staffBlocked)
{
    $linkData['destinationURL'] = null;
    $linkData['title']          = null;

    // The words for a link switched off by staff: translated, or built-in English when translation is not loaded.
    if (function_exists('__'))
    {
        $destinationDisplay = __('info.staff_blocked_destination');
    }
    else
    {
        $destinationDisplay = 'Go2My.Link staff have switched this link off, so its destination is not shown.';
    }
}
elseif ($linkData !== null && function_exists('g2ml_infoDisplayDestination'))
{
    $destinationDisplay = g2ml_infoDisplayDestination($linkData, $isViewerAuthenticated);
}

// ============================================================================
// Destination check (#308) — only when redirect.enforce_destination_check is on
// ============================================================================
// When the setting is on and the stored destination fails the link check, the
// link will not open, so the page says so instead of showing the destination.
// With the setting off (the default) nothing here runs and nothing is logged:
// the follow path writes the log line. Same "on" rule as
// g2ml_destinationCheckIsOn() in the redirect component: true, 1 or '1'.
// ============================================================================

// Treat the destination as acceptable until the check below says otherwise.
$destinationRefused = false;

// Only a plain address link is checked here. An alias link keeps its real
// address elsewhere (the redirect follows the alias), so its own destination
// column may be empty or old and says nothing about whether the link opens.
// An empty destination is also left alone: it showed nothing before.
$destinationType = 'url';

// Use the link's own destination type when it has a text one.
if ($linkData !== null && isset($linkData['destinationType']) && is_string($linkData['destinationType']))
{
    $destinationType = $linkData['destinationType'];
}

// The address to check; empty unless the link has one.
$destinationToCheck = '';

// Use the link's own destination address when it is text.
if ($linkData !== null && isset($linkData['destinationURL']) && is_string($linkData['destinationURL']))
{
    $destinationToCheck = $linkData['destinationURL'];
}

// Check the destination only for a plain address link that has an address, when the settings and checking helpers are loaded.
if ($linkData !== null && $destinationType !== 'alias' && $destinationToCheck !== ''
    && function_exists('getSetting') && function_exists('g2ml_destinationProblem'))
{
    $enforceValue = getSetting('redirect.enforce_destination_check', '0');

    // When checking is switched on and the destination fails it, the link will not open, so the page says so.
    if (($enforceValue === true || $enforceValue === 1 || $enforceValue === '1')
        && g2ml_destinationProblem($destinationToCheck) !== null)
    {
        $destinationRefused = true;

        // The words for a refused destination: translated, or built-in English when translation is not loaded.
        if (function_exists('__'))
        {
            $destinationDisplay = __('info.destination_refused');
        }
        else
        {
            $destinationDisplay = 'This link\'s destination address is not valid, so the link will not open.';
        }
    }
}

// ============================================================================
// Determine link status for display
// ============================================================================

// The label and colour for the link's status; empty until worked out.
$statusBadge = '';
$statusClass = '';

// Work out the status label and colour; there is none without a link.
if ($linkData !== null)
{
    $now = time();

    // In this order: switched off by staff, inactive, past its end date, not yet started, otherwise active.
    if ($staffBlocked)
    {
        if (function_exists('__')) {
            $statusBadge = __('info.status_staff_blocked');
        } else {
            $statusBadge = 'Switched off by staff';
        }
        $statusClass = 'bg-danger text-wrap';
    }
    elseif (!$linkData['isActive'])
    {
        if (function_exists('__')) {
            $statusBadge = __('info.status_inactive');
        } else {
            $statusBadge = 'Inactive';
        }
        $statusClass = 'bg-secondary';
    }
    elseif ($linkData['endDate'] !== null && strtotime($linkData['endDate']) < $now)
    {
        if (function_exists('__')) {
            $statusBadge = __('info.status_expired');
        } else {
            $statusBadge = 'Expired';
        }
        $statusClass = 'bg-warning text-dark';
    }
    elseif ($linkData['startDate'] !== null && strtotime($linkData['startDate']) > $now)
    {
        if (function_exists('__')) {
            $statusBadge = __('info.status_scheduled');
        } else {
            $statusBadge = 'Scheduled';
        }
        $statusClass = 'bg-info';
    }
    else
    {
        if (function_exists('__')) {
            $statusBadge = __('info.status_active');
        } else {
            $statusBadge = 'Active';
        }
        $statusClass = 'bg-success';
    }
}

// Build the full short URL for display
$shortURL = '';
if ($linkData !== null)
{
    // The domain the link was found on (#289): g2my.link for the shared
    // codes, or the organisation's own domain that was pasted.
    $shortDomain = 'g2my.link';

    if (isset($linkData['shortDomain']) && is_string($linkData['shortDomain']) && $linkData['shortDomain'] !== '')
    {
        $shortDomain = $linkData['shortDomain'];
    }
    // nosemgrep: php.lang.security.injection.tainted-url-host.tainted-url-host -- only a verified short domain from the database reaches this
    $shortURL = 'https://' . $shortDomain . '/' . $linkData['shortCode'];
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center" aria-labelledby="info-heading">
    <div class="container">
        <h1 id="info-heading" class="display-4 fw-bold">
            <?php if (function_exists('__')) { echo __('info.heading'); } else { echo 'Link Info'; } // The page heading: translated, or built-in English when translation is not loaded. ?>
        </h1>
        <p class="lead text-body-secondary">
            <?php if (function_exists('__')) { echo __('info.subtitle'); } else { echo 'Preview a short link before visiting.'; } ?>
        </p>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Search Form                                                             -->
<!-- ====================================================================== -->
<section class="pb-4" aria-labelledby="search-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h2 id="search-heading" class="h5 mb-3">
                            <i class="fas fa-search" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('info.search_heading'); } else { echo 'Look Up a Link'; } // The search heading: translated, or built-in English when translation is not loaded. ?>
                        </h2>

                        <form action="/info" method="GET" id="info-search-form">
                            <?php
                                // The search field's label, help text and starting value (the address or code typed), then the field itself.
                                if (function_exists('__')) {
                                    $fieldLabel = __('info.search_label');
                                } else {
                                    $fieldLabel = 'Short URL or Code';
                                }
                                if (function_exists('__')) {
                                    $fieldHelpText = __('info.search_help');
                                } else {
                                    $fieldHelpText = 'Enter a Go2My.Link short URL or just the short code.';
                                }
                                if (isset($_GET['url']) && is_string($_GET['url'])) {
                                    $fieldValue = $_GET['url'];
                                } else {
                                    $fieldValue = '';
                                }
                            echo formField([
                                'id'          => 'info-url',
                                'name'        => 'url',
                                'label' => $fieldLabel,
                                'type'        => 'text',
                                'placeholder' => 'g2my.link/abc123',
                                'required'    => true,
                                'helpText' => $fieldHelpText,
                                'value' => $fieldValue,
                            ]);
                            ?>

                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-search" aria-hidden="true"></i>
                                    <?php if (function_exists('__')) { echo __('info.search_button'); } else { echo 'Look Up'; } // The search button's words: translated, or built-in English. ?>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php if ($infoError !== '') { // The error for a lookup that failed, when there is one. ?>
<!-- ====================================================================== -->
<!-- Error Message                                                           -->
<!-- ====================================================================== -->
<section class="pb-5" aria-label="Error">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="alert alert-warning" role="alert">
                    <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                    <?php echo g2ml_sanitiseOutput($infoError); ?>
                </div>
            </div>
        </div>
    </div>
</section>
<?php } ?>

<?php if ($linkData !== null) { // The card of link details, shown when a link was found. ?>
<!-- ====================================================================== -->
<!-- Link Information Card                                                   -->
<!-- ====================================================================== -->
<section class="pb-5" aria-labelledby="link-info-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h2 id="link-info-heading" class="h5 mb-4">
                            <i class="fas fa-info-circle" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('info.details_heading'); } else { echo 'Link Details'; } ?>
                        </h2>

                        <dl class="row mb-0">
                            <!-- Short URL -->
                            <dt class="col-sm-4 text-body-secondary">
                                <?php if (function_exists('__')) { echo __('info.label_short_url'); } else { echo 'Short URL'; } // The label for the short address. ?>
                            </dt>
                            <dd class="col-sm-8">
                                <a href="<?php echo g2ml_sanitiseOutput($shortURL); ?>"
                                   target="_blank" rel="noopener noreferrer"
                                   class="fw-bold">
                                    <?php echo g2ml_sanitiseOutput($shortURL); ?><?php echo newTabNotice(); ?>
                                </a>
                            </dd>

                            <!-- Destination -->
                            <dt class="col-sm-4 text-body-secondary">
                                <?php if (function_exists('__')) { echo __('info.label_destination'); } else { echo 'Destination'; } // The label for the destination. ?>
                            </dt>
                            <dd class="col-sm-8">
                                <i class="fas fa-external-link-alt text-body-secondary" aria-hidden="true"></i>
                                <span class="text-break"><?php echo g2ml_sanitiseOutput($destinationDisplay); ?></span>
                                <?php if (!$isViewerAuthenticated && $destinationDisplay !== '' && !$destinationRefused && !$staffBlocked) { ?>
                                <div class="small mt-1">
                                    <a href="/login">
                                        <i class="fas fa-lock" aria-hidden="true"></i>
                                        <?php if (function_exists('__')) { echo __('info.login_for_full'); } else { echo 'Log in to see the full destination'; } ?>
                                    </a>
                                </div>
                                <?php } ?>
                            </dd>

                            <!-- Status -->
                            <dt class="col-sm-4 text-body-secondary">
                                <?php if (function_exists('__')) { echo __('info.label_status'); } else { echo 'Status'; } // The label for the status. ?>
                            </dt>
                            <dd class="col-sm-8">
                                <span class="badge <?php echo $statusClass; ?>">
                                    <?php echo g2ml_sanitiseOutput($statusBadge); ?>
                                </span>
                            </dd>

                            <!-- Title (if set) -->
                            <?php if (!empty($linkData['title'])) { // The title, when the link has one. ?>
                            <dt class="col-sm-4 text-body-secondary">
                                <?php if (function_exists('__')) { echo __('info.label_title'); } else { echo 'Title'; } ?>
                            </dt>
                            <dd class="col-sm-8">
                                <?php echo g2ml_sanitiseOutput($linkData['title']); ?>
                            </dd>
                            <?php } ?>

                            <!-- Category (if set) -->
                            <?php if (!empty($linkData['categoryName'])) { // The category, when the link has one. ?>
                            <dt class="col-sm-4 text-body-secondary">
                                <?php if (function_exists('__')) { echo __('info.label_category'); } else { echo 'Category'; } ?>
                            </dt>
                            <dd class="col-sm-8">
                                <?php echo g2ml_sanitiseOutput($linkData['categoryName']); ?>
                            </dd>
                            <?php } ?>

                            <!-- Created Date -->
                            <dt class="col-sm-4 text-body-secondary">
                                <?php if (function_exists('__')) { echo __('info.label_created'); } else { echo 'Created'; } ?>
                            </dt>
                            <dd class="col-sm-8">
                                <time datetime="<?php /* The stored time, marked as UTC (#353). */ echo g2ml_sanitiseOutput(g2ml_userTimeAttribute($linkData['createdAt'])); ?>">
                                    <?php echo g2ml_sanitiseOutput(
                                        g2ml_words('time.date_utc', '{date} (UTC)', ['date' => date('j M Y', strtotime($linkData['createdAt']))]) // Public pages stay in UTC (#353).
                                    ); ?>
                                </time>
                            </dd>

                            <!-- Date Range (if set) -->
                            <?php if (!empty($linkData['startDate']) || !empty($linkData['endDate'])) { ?>
                            <dt class="col-sm-4 text-body-secondary">
                                <?php if (function_exists('__')) { echo __('info.label_active_period'); } else { echo 'Active Period'; } ?>
                            </dt>
                            <dd class="col-sm-8">
                                <?php
                                if (!empty($linkData['startDate'])) {
                                    $start = date('j M Y', strtotime($linkData['startDate']));
                                } else {
                                    $start = '...';
                                }
                                if (!empty($linkData['endDate'])) {
                                    $end = date('j M Y', strtotime($linkData['endDate']));
                                } else {
                                    $end = '...';
                                }
                                // Public pages stay in UTC, and say so (#353).
                                echo g2ml_sanitiseOutput(g2ml_words('time.date_utc', '{date} (UTC)', ['date' => $start . ' — ' . $end]));
                                ?>
                            </dd>
                            <?php } ?>
                        </dl>
                    </div>

                    <!-- Action Footer -->
                    <div class="card-footer bg-transparent text-center py-3">
<?php // The button that opens the short link in a new tab. ?>
                        <a href="<?php echo g2ml_sanitiseOutput($shortURL); ?>"
                           class="btn btn-primary"
                           target="_blank" rel="noopener noreferrer">
                            <i class="fas fa-external-link-alt" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('info.visit_link'); } else { echo 'Visit Link'; } ?><?php echo newTabNotice(); ?>
                        </a>
                        <a href="/" class="btn btn-outline-primary ms-2">
                            <i class="fas fa-plus" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('info.create_link'); } else { echo 'Create a Short Link'; } ?>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
<?php } ?>

<?php if ($shortCode === '' && $infoError === '') { // The "how it works" explanation, shown only before any lookup was made. ?>
<!-- ====================================================================== -->
<!-- How It Works (shown when no search has been performed)                   -->
<!-- ====================================================================== -->
<section class="py-5 bg-body-tertiary" aria-labelledby="how-heading">
    <div class="container">
        <h2 id="how-heading" class="h3 text-center mb-4">
            <?php if (function_exists('__')) { echo __('info.how_heading'); } else { echo 'How It Works'; } ?>
        </h2>
        <div class="row text-center g-4">
            <div class="col-md-4">
                <div class="p-3">
                    <i class="fas fa-paste fa-2x text-primary mb-3" aria-hidden="true"></i>
                    <h3 class="h6"><?php if (function_exists('__')) { echo __('info.how_step1'); } else { echo '1. Paste a Short URL'; } ?></h3>
                    <p class="text-body-secondary small mb-0">
                        <?php if (function_exists('__')) { echo __('info.how_step1_desc'); } else { echo 'Enter any Go2My.Link short URL in the search box above.'; } ?>
                    </p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-3">
                    <i class="fas fa-eye fa-2x text-success mb-3" aria-hidden="true"></i>
                    <h3 class="h6"><?php if (function_exists('__')) { echo __('info.how_step2'); } else { echo '2. Preview the Destination'; } ?></h3>
                    <p class="text-body-secondary small mb-0">
                        <?php if (function_exists('__')) { echo __('info.how_step2_desc'); } else { echo 'See where the link goes before clicking — the destination domain is displayed.'; } ?>
                    </p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-3">
                    <i class="fas fa-shield-alt fa-2x text-danger mb-3" aria-hidden="true"></i>
                    <h3 class="h6"><?php if (function_exists('__')) { echo __('info.how_step3'); } else { echo '3. Visit Safely'; } ?></h3>
                    <p class="text-body-secondary small mb-0">
                        <?php if (function_exists('__')) { echo __('info.how_step3_desc'); } else { echo 'If the link looks safe, click to visit. If not, close the tab and stay protected.'; } ?>
                    </p>
                </div>
            </div>
        </div>
    </div>
</section>
<?php } ?>
