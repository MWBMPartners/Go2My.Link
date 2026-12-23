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
 * 🔗 Go2My.Link — Short Domain Management (Admin Dashboard)
 * ============================================================================
 *
 * Add, verify (via DNS TXT ownership proof), remove, and set the default
 * short URL domain for an organisation. A VERIFIED domain may also be
 * pointed at one of the org's own PUBLISHED LinksPages (#46) — the page
 * rendered at that domain's root, or for a path that does not resolve to a
 * short code, instead of a 404 (see web/G2My.Link/_functions/
 * linkspage_fallback.php for the redirect hot-path's consuming side).
 *
 * 🔒 #91 — a newly added domain is UNVERIFIED and NOT routable
 * (verificationStatus='pending', isActive=0) until its owner proves DNS
 * control via the Verify action, which calls verifyOrgShortDomain().
 * See docs/CUSTOM_DOMAINS.md for the full partner-facing walkthrough.
 *
 * 🔒 #46 IDOR defence — the LinksPage designation picker below only ever
 * LISTS this org's own published pages (getOrgPublishedLinksPages()), but the
 * actual security boundary is setShortDomainLinksPage() (web/_functions/
 * org.php) re-verifying server-side, at write time, that the submitted
 * pageUID belongs to THIS org and is published — a tampered form value
 * naming another org's page is rejected outright.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.8.0
 * @since      Phase 5 (ownership verification added v1.1.0 / #91; custom-domain
 *             LinksPage designation added v1.2.0 / #46)
 * ============================================================================
 */

// Use the translated page title and description when translation is available, otherwise plain ones.
if (function_exists('__')) {
    $pageTitle = __('org.short_domains_title');
} else {
    $pageTitle = 'Short Domains';
}
if (function_exists('__')) {
    $pageDesc = __('org.short_domains_description');
} else {
    $pageDesc = 'Manage your organisation\'s short URL domains.';
}

// Find the signed-in person and their organisation.
$currentUser = getCurrentUser();
$orgHandle   = $currentUser['orgHandle'];

// Refuse anyone outside an organisation or without the right to manage it.
if ($orgHandle === '[default]' || !canManageOrg($orgHandle))
{
    if (function_exists('__')) {
        $deniedMessage = __('org.short_domains_error_forbidden');
    } else {
        $deniedMessage = 'You do not have permission to manage short domains.';
    }
    g2ml_renderOrgAccessDenied($orgHandle, $deniedMessage);
    return;
}

$actionSuccess  = '';
if (isset($GLOBALS['_g2ml_saved']['message']))
{
    $actionSuccess = (string) $GLOBALS['_g2ml_saved']['message']; // The message saved before the redirect.
}
$actionError    = '';
// The domain typed in a refused add, so it need not be typed again (#337, WCAG 3.3.7).
$keptShortDomain = ''; // Empty until an add is refused.
$newDnsRecords  = null;
$newDomainName  = '';

if (isset($GLOBALS['_g2ml_saved']['dnsRecords']))
{
    $newDnsRecords = $GLOBALS['_g2ml_saved']['dnsRecords'];
    // The domain name saved with the records, or an empty one when none was saved.
    if (isset($GLOBALS['_g2ml_saved']['domainName']))
    {
        $newDomainName = (string) $GLOBALS['_g2ml_saved']['domainName']; // The domain just added.
    }
}

// A visit after signing in again: the domain typed into the add form when the
// sign-in ran out is put back, once, for the same account (D-094).
if ($_SERVER['REQUEST_METHOD'] === 'GET')
{
    $typedBack = g2ml_formTypedBack(['short_domain', 'action_type'], ['action_type' => 'add_short_domain']);

    if ($typedBack !== null) // Put back: say so.
    {
        $keptShortDomain = g2ml_formRefillText($typedBack, 'short_domain'); // As typed.
        $actionError     = g2ml_formRefillNotice(); // Says what happened.
    }
}

// ============================================================================
// Handle POST actions
// ============================================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The security token, the action and the domain number, each empty or 0 when not sent.
    $csrfToken     = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked below.
    }
    $actionType    = '';
    if (isset($_POST['action_type']))
    {
        $actionType = $_POST['action_type']; // Compared with the known actions below.
    }
    $postedDomainUIDRaw = 0;
    if (isset($_POST['domain_uid']))
    {
        $postedDomainUIDRaw = $_POST['domain_uid']; // Made a whole number wherever it is used.
    }
    $postDomainUID = (int) $postedDomainUIDRaw;

    // Per-row actions use a CSRF form name namespaced by the domain UID so that
    // a page rendering many rows does not push earlier rows' tokens out of the
    // few kept for one shared name (see #147 and #291). The add form keeps its
    // own stable name.
    if ($actionType === 'add_short_domain')
    {
        $csrfFormName = 'org_short_domains_add';
    }
    elseif ($actionType === 'verify_short_domain')
    {
        $csrfFormName = 'verify_short_domain_' . $postDomainUID;
    }
    elseif ($actionType === 'set_default')
    {
        $csrfFormName = 'set_default_short_domain_' . $postDomainUID;
    }
    elseif ($actionType === 'remove_short_domain')
    {
        $csrfFormName = 'remove_short_domain_' . $postDomainUID;
    }
    elseif ($actionType === 'set_domain_linkspage')
    {
        // Per-row action, namespaced by domain UID — see #147 note above.
        $csrfFormName = 'set_domain_linkspage_' . $postDomainUID;
    }
    else
    {
        $csrfFormName = 'org_short_domains_form';
    }

    if (!g2ml_validateCSRFToken($csrfToken, $csrfFormName))
    {
        // Only the add form has typing to put back (form_refill.php, D-094).
        $typedBack = g2ml_formTypedBack(['short_domain'], ['action_type' => 'add_short_domain']);

        if ($typedBack !== null) // Put back: say so.
        {
            $keptShortDomain = g2ml_formRefillText($typedBack, 'short_domain'); // As typed.
            $actionError     = g2ml_formRefillNotice(); // Says what happened.
        }
        else // Not put back: the usual words.
        {
            $actionError = g2ml_words('form.error_session', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        switch ($actionType)
        {
            case 'add_short_domain':
                // The domain as typed, or an empty one when it was not sent.
                $postedShortDomain = '';
                if (isset($_POST['short_domain']))
                {
                    $postedShortDomain = $_POST['short_domain']; // Cleaned and lower-cased just below.
                }
                $domain = strtolower(trim(g2ml_sanitiseInput($postedShortDomain)));
                $result = addOrgShortDomain($orgHandle, $domain);
                if ($result['success'])
                {
                    $actionSuccess = 'Short domain added. Set the DNS records below, then click Verify.';
                    $newDnsRecords = $result['dnsRecords'];
                    $newDomainName = $domain;
                }
                else
                {
                    $actionError = $result['error'];
                    $keptShortDomain = g2ml_postedText('short_domain'); // Shown again (#337).
                }
                break;

            case 'verify_short_domain':
                $domainUID = (int) $postedDomainUIDRaw;
                $result    = verifyOrgShortDomain($domainUID, $orgHandle);
                if ($result['verified'])
                {
                    $actionSuccess = 'Domain verified — it is now live and routable.';
                }
                else
                {
                    // Show the reason given, or the usual words when none was given.
                    if (isset($result['error']))
                    {
                        $actionError = $result['error']; // The reason given.
                    }
                    else
                    {
                        $actionError = 'Verification failed.';
                    }
                }
                break;

            // Make the chosen domain the default.
            case 'set_default':
                $domainUID = (int) $postedDomainUIDRaw;
                $result    = setDefaultShortDomain($domainUID, $orgHandle);
                if ($result['success']) { $actionSuccess = 'Default short domain updated.'; }
                else { $actionError = $result['error']; }
                break;

            // Remove the chosen domain.
            case 'remove_short_domain':
                $domainUID = (int) $postedDomainUIDRaw;
                $result    = removeOrgShortDomain($domainUID, $orgHandle);
                if ($result['success']) { $actionSuccess = 'Short domain removed.'; }
                else { $actionError = $result['error']; }
                break;

            // Set which LinksPage the chosen domain shows as its fallback.
            case 'set_domain_linkspage':
                $domainUID = (int) $postedDomainUIDRaw;

                // Type-check BEFORE any string coercion — a crafted array
                // value (links_page_uid[]=x) is treated as absent rather than
                // triggering an "Array to string conversion" warning.
                if (isset($_POST['links_page_uid']) && is_string($_POST['links_page_uid']))
                {
                    $linksPageRaw = trim($_POST['links_page_uid']);
                }
                else
                {
                    $linksPageRaw = '';
                }

                // "" (the "None" option) clears the designation. A submitted
                // pageUID is re-verified server-side inside
                // setShortDomainLinksPage() — this raw (int) cast is NEVER
                // trusted as proof of ownership on its own (#46 IDOR defence).
                if ($linksPageRaw === '')
                {
                    $selectedLinksPageUID = null;
                }
                else
                {
                    $selectedLinksPageUID = (int) $linksPageRaw;
                }

                // Save the designation; setShortDomainLinksPage() checks again that the page is a published one of this organisation.
                $result = setShortDomainLinksPage($domainUID, $orgHandle, $selectedLinksPageUID);

                // Show a success message, or the reason the save was refused.
                if ($result['success'])
                {
                    $actionSuccess = 'LinksPage designation updated.';
                }
                else
                {
                    $actionError = $result['error'];
                }
                break;
        }
    }
}

// The change worked: redirect, so a reload does not send the form again (#293).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $actionSuccess !== '' && $actionError === '')
{
    $GLOBALS['_g2ml_after_save'] = [
        'message'    => $actionSuccess,
        'dnsRecords' => $newDnsRecords,
        'domainName' => $newDomainName,
    ];
}

// Load data
$shortDomains         = getOrgShortDomains($orgHandle);
$dnsPrefix            = getSetting('org.dns_verify_prefix', '_g2ml-verify');
$orgPublishedLinksPages = getOrgPublishedLinksPages($orgHandle);
?>

<section class="py-4" aria-labelledby="short-domains-heading">
    <div class="container">

        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/org">Organisation</a></li>
                <li class="breadcrumb-item active" aria-current="page">Short Domains</li>
            </ol>
        </nav>

        <h1 id="short-domains-heading" class="h2 mb-4">
            <i class="fas fa-bolt" aria-hidden="true"></i> Short Domains
        </h1>

        <?php if ($actionSuccess !== '') { // Show the success message when there is one. ?>
        <div class="alert alert-success" role="status">
            <i class="fas fa-check-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionSuccess); ?>
        </div>
        <?php } ?>

        <?php if ($actionError !== '') { // Show the error message when there is one. ?>
        <div class="alert alert-danger" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionError); ?>
        </div>
        <?php } ?>

        <!-- Info -->
        <div class="alert alert-info mb-4" role="status">
            <i class="fas fa-info-circle" aria-hidden="true"></i>
            Short domains are used in your shortened URLs (e.g., <code>yourdomain.link/abc123</code>).
            A domain only starts routing traffic once its ownership is <strong>verified</strong> below —
            see the full step-by-step guide at
            <a href="<?php echo g2ml_mainSiteURL('/help/custom-domains'); // The help page's address on the main site. ?>">Help &rarr; Using your own short domain</a>.
        </div>

        <?php if ($newDnsRecords !== null) { // Show the records to set only straight after a domain was added. ?>
        <!-- ================================================================ -->
        <!-- Just-added domain — DNS records to set right now                  -->
        <!-- ================================================================ -->
        <div class="card shadow-sm mb-4 border-warning">
            <div class="card-header bg-warning-subtle">
                <h2 class="h5 mb-0">
                    <i class="fas fa-globe" aria-hidden="true"></i>
                    DNS records for <?php echo g2ml_sanitiseOutput($newDomainName); ?>
                </h2>
            </div>
            <div class="card-body">
                <p>Add these two records at your domain registrar's DNS panel, then come back and click <strong>Verify</strong>.</p>
                <div class="table-responsive mb-2">
                    <table class="table table-sm table-bordered mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Purpose</th>
                                <th scope="col">Type</th>
                                <th scope="col">Host / Name</th>
                                <th scope="col">Value</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>Ownership proof</td>
                                <td><code>TXT</code></td>
                                <td><code><?php echo g2ml_sanitiseOutput($newDnsRecords['txt']['host']); ?></code></td>
                                <td><code class="small"><?php echo g2ml_sanitiseOutput($newDnsRecords['txt']['value']); ?></code></td>
                            </tr>
                            <tr>
                                <td>Routing</td>
                                <td><code><?php echo g2ml_sanitiseOutput($newDnsRecords['routing']['type']); ?></code></td>
                                <td><code><?php echo g2ml_sanitiseOutput($newDnsRecords['routing']['host']); ?></code></td>
                                <td><code class="small"><?php echo g2ml_sanitiseOutput($newDnsRecords['routing']['value']); ?></code></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <?php echo g2ml_dnsProviderHintsHTML(); ?>
            </div>
        </div>
        <?php } ?>

        <!-- ================================================================ -->
        <!-- Short Domains Table                                               -->
        <!-- ================================================================ -->
        <div class="card shadow-sm mb-4">
            <div class="card-header">
                <h2 class="h5 mb-0">Your Short Domains (<?php echo count($shortDomains); // How many short domains the organisation has. ?>)</h2>
            </div>

            <?php if (empty($shortDomains)) { // Show the empty-state card when there are no short domains. ?>
            <div class="card-body text-center text-body-secondary py-4">
                <i class="fas fa-bolt fa-2x mb-2" aria-hidden="true"></i>
                <p class="mb-0">No short domains configured yet.</p>
            </div>
            <?php } else { ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Domain</th>
                            <th scope="col">Verification</th>
                            <th scope="col">Routing</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($shortDomains as $sd) { ?>
                        <tr>
                            <td>
                                <strong><?php echo g2ml_sanitiseOutput($sd['shortDomain']); ?></strong>
                                <?php if ((int) $sd['isDefault']) { ?>
                                <span class="badge bg-primary ms-1">Default</span>
                                <?php } ?>
                            </td>
                            <td>
                                <?php
                                $shortDomainStatusBadgeClass = 'bg-secondary';
                                if ($sd['verificationStatus'] === 'verified') { $shortDomainStatusBadgeClass = 'bg-success'; }
                                else if ($sd['verificationStatus'] === 'pending') { $shortDomainStatusBadgeClass = 'bg-warning text-dark'; }
                                else if ($sd['verificationStatus'] === 'failed') { $shortDomainStatusBadgeClass = 'bg-danger'; }
                                ?>
                                <span class="badge <?php echo $shortDomainStatusBadgeClass; ?>">
                                    <?php echo g2ml_sanitiseOutput(ucfirst($sd['verificationStatus'])); ?>
                                </span>
                            </td>
                            <td>
                                <?php if ((int) $sd['isActive']) { ?>
                                <span class="badge bg-success">Routing live</span>
                                <?php } else { ?>
                                <span class="badge bg-secondary">Not routing</span>
                                <?php } ?>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    <?php if ($sd['verificationStatus'] !== 'verified') { ?>
                                    <form action="/org/short-domains" method="POST" class="d-inline">
                                        <?php echo g2ml_csrfField('verify_short_domain_' . (int) $sd['shortDomainUID']); ?>
                                        <input type="hidden" name="action_type" value="verify_short_domain">
                                        <input type="hidden" name="domain_uid" value="<?php echo (int) $sd['shortDomainUID']; ?>">
                                        <button type="submit" class="btn btn-outline-success btn-sm" title="Check DNS and verify ownership">
                                            <i class="fas fa-check" aria-hidden="true"></i> Verify
                                        </button>
                                    </form>
                                    <?php } ?>

                                    <?php if (!(int) $sd['isDefault'] && $sd['verificationStatus'] === 'verified') { // Offer "Set Default" only for a verified domain that is not already the default. ?>
                                    <form action="/org/short-domains" method="POST" class="d-inline">
                                        <?php echo g2ml_csrfField('set_default_short_domain_' . (int) $sd['shortDomainUID']); ?>
                                        <input type="hidden" name="action_type" value="set_default">
                                        <input type="hidden" name="domain_uid" value="<?php echo (int) $sd['shortDomainUID']; ?>">
                                        <button type="submit" class="btn btn-outline-primary btn-sm" title="Set as default">
                                            <i class="fas fa-star" aria-hidden="true"></i> Set Default
                                        </button>
                                    </form>
                                    <?php } ?>

                                    <?php if (!(int) $sd['isDefault']) { // Offer "Remove" only for a domain that is not the default. ?>
                                    <form action="/org/short-domains" method="POST" class="d-inline"
                                          onsubmit="return confirm('Remove this short domain?');">
                                        <?php echo g2ml_csrfField('remove_short_domain_' . (int) $sd['shortDomainUID']); ?>
                                        <input type="hidden" name="action_type" value="remove_short_domain">
                                        <input type="hidden" name="domain_uid" value="<?php echo (int) $sd['shortDomainUID']; ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm"
                                                title="Remove" aria-label="Remove <?php echo g2ml_sanitiseOutput($sd['shortDomain']); ?>">
                                            <i class="fas fa-trash" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                    <?php } ?>
                                </div>

                                <?php if ($sd['verificationStatus'] === 'verified') { // Offer the LinksPage fallback only for a verified domain. ?>
                                <!-- ============================================================ -->
                                <!-- Custom-domain LinksPage fallback designation (Component C.4, #46) -->
                                <!-- Only offered for a VERIFIED domain — an unverified domain routes -->
                                <!-- no traffic at all (#91), so a designation would be meaningless. -->
                                <!-- ============================================================ -->
                                <form action="/org/short-domains" method="POST" class="mt-2 d-flex flex-wrap align-items-end gap-2">
                                    <?php echo g2ml_csrfField('set_domain_linkspage_' . (int) $sd['shortDomainUID']); ?>
                                    <input type="hidden" name="action_type" value="set_domain_linkspage">
                                    <input type="hidden" name="domain_uid" value="<?php echo (int) $sd['shortDomainUID']; ?>">
                                    <div>
                                        <label for="links-page-<?php echo (int) $sd['shortDomainUID']; ?>" class="form-label small mb-1">
                                            LinksPage fallback
                                        </label>
                                        <select id="links-page-<?php echo (int) $sd['shortDomainUID']; ?>" name="links_page_uid" class="form-select form-select-sm">
                                            <option value="">None (show 404 as normal)</option>
                                            <?php foreach ($orgPublishedLinksPages as $lp) { ?>
                                            <option value="<?php echo (int) $lp['pageUID']; ?>"
                                                <?php if ($sd['linksPageUID'] !== null && (int) $sd['linksPageUID'] === (int) $lp['pageUID']) { echo ' selected'; } ?>>
                                                <?php echo g2ml_sanitiseOutput($lp['pageTitle'] . ' (/' . $lp['slug'] . ')'); ?>
                                            </option>
                                            <?php } ?>
                                        </select>
                                    </div>
                                    <button type="submit" class="btn btn-outline-secondary btn-sm">
                                        <i class="fas fa-save" aria-hidden="true"></i> Save
                                    </button>
                                </form>
                                <?php if (empty($orgPublishedLinksPages)) { ?>
                                <p class="small text-body-secondary mt-1 mb-0">
                                    You have no published LinksPages yet — publish one from
                                    <a href="/linkspage">LinksPage management</a> to offer it here.
                                </p>
                                <?php } ?>
                                <?php } ?>

                                <?php if ($sd['verificationStatus'] !== 'verified' && $sd['verificationToken'] !== null) { // Show the DNS records while the domain is unverified and has a token. ?>
                                <details class="mt-2">
                                    <summary class="small text-body-secondary" style="cursor: pointer;">Show DNS records</summary>
                                    <div class="table-responsive mt-1">
                                        <table class="table table-sm table-bordered mb-0">
                                            <tbody>
                                                <tr>
                                                    <th scope="row" class="small">TXT host</th>
                                                    <td><code class="small"><?php echo g2ml_sanitiseOutput($dnsPrefix . '.' . $sd['shortDomain']); ?></code></td>
                                                </tr>
                                                <tr>
                                                    <th scope="row" class="small">TXT value</th>
                                                    <td><code class="small"><?php echo g2ml_sanitiseOutput($sd['verificationToken']); ?></code></td>
                                                </tr>
                                                <tr>
                                                    <th scope="row" class="small">Routing</th>
                                                    <td><code class="small">CNAME → g2my.link (subdomain) or A/ALIAS → your Dreamhost server IP (apex/root)</code></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </details>
                                <?php } ?>
                            </td>
                        </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php } ?>
        </div>

        <!-- ================================================================ -->
        <!-- Add Short Domain Form                                             -->
        <!-- ================================================================ -->
        <div class="card shadow-sm mb-4">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-plus-circle" aria-hidden="true"></i> Add Short Domain
                </h2>
            </div>
            <div class="card-body">
                <form action="/org/short-domains" method="POST" novalidate>
                    <?php echo g2ml_csrfField('org_short_domains_add'); // The hidden security token for the add form. ?>
                    <input type="hidden" name="action_type" value="add_short_domain">

                    <div class="row g-3">
                        <div class="col-md-8">
                            <?php
                            echo formField([
                                'id'       => 'short-domain',
                                'name'     => 'short_domain',
                                'label'    => 'Short Domain',
                                'type'     => 'text',
                                'required' => true,
                                'value'    => $keptShortDomain, // What was typed, after a refused add (#337).
                                'helpText' => 'e.g., mylinks.co — you will be shown DNS records to verify ownership after adding.',
                            ]);
                            ?>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary mb-3 w-100">
                                <i class="fas fa-plus" aria-hidden="true"></i> Add
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- ================================================================ -->
        <!-- DNS provider hints (reference)                                    -->
        <!-- ================================================================ -->
        <div class="card shadow-sm">
            <div class="card-header">
                <h2 class="h5 mb-0"><i class="fas fa-book" aria-hidden="true"></i> DNS Provider Reference</h2>
            </div>
            <div class="card-body">
                <?php echo g2ml_dnsProviderHintsHTML(); // Hints for the common DNS providers. ?>
                <p class="text-body-secondary small mb-0">
                    HTTPS (the padlock in the address bar) is currently set up by hand for each
                    domain — see
                    <a href="<?php echo g2ml_mainSiteURL('/help/custom-domains#cd-s9'); ?>">Help &rarr; Using your own short domain</a>,
                    or <a href="<?php echo g2ml_mainSiteURL('/contact'); ?>">get in touch</a> and we will arrange it
                    with you.
                </p>
            </div>
        </div>

    </div>
</section>
