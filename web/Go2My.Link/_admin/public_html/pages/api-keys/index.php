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
 * 🔑 Go2My.Link — API Key Management (Admin Dashboard)
 * ============================================================================
 *
 * Create, list, and revoke public API keys (/api/v1/*) for the caller's
 * organisation. All heavy lifting — key minting, hashing, listing, and
 * org-scoped revocation — is delegated to the already-tested backend in
 * web/_functions/api_auth.php (#38); this page only handles the form/CSRF/
 * authz plumbing and rendering.
 *
 * The plaintext key returned by g2ml_apiGenerateKey() is shown immediately
 * after creation, in a dedicated "copy it now" panel. It is never written in
 * readable form to the session, a cookie, a log, or the database (only its
 * SHA-256 hash is persisted, by the backend). Loading this page again
 * cannot bring it back.
 *
 * One exception, for a form sent twice (#291): a double click sends the
 * create form twice with the same security token. The first request makes
 * the key; the second used to fail with "Session expired", and as the
 * browser shows the LAST response, the new key was never seen and a stray
 * key was left behind. Now, for two minutes, an ENCRYPTED copy of the result
 * is kept in the session, locked with a key worked out from that form's own
 * token and from the signed-in user and organisation
 * (g2ml_csrfRememberResult() in security.php). If the same token comes back
 * from the same user in the same organisation, the page shows the same key
 * again and does not make another one. Nothing that lacks the token the
 * browser sent can read the copy, and a different user cannot find it.
 *
 * Authorisation matches the org/domains page exactly: the caller must belong
 * to a real organisation (not the shared "[default]" org) and must pass
 * canManageOrg() (org Admin or GlobalAdmin). This is a deliberate
 * least-privilege default for the first cut of this page — ordinary org
 * members cannot mint or revoke API keys yet. If the product wants to let
 * regular members create their own read-only keys later, that would need a
 * separate, narrower authz path (and probably per-member key ownership
 * checks in addition to org scoping).
 *
 * Plans (#328, owner decision D-025): API access is only part of some plans.
 * When g2ml_apiPlanAccess() does not answer 'allowed' for the signed-in
 * person, the page still opens (200) but says why in place of the create form,
 * and offers a next step. Existing keys stay listed so they can be revoked; a
 * key that the API would now refuse for its plan, or because its owner has
 * left the organisation or is no longer an administrator (D-033), is not shown
 * as "Active". The refusal
 * itself is enforced by g2ml_apiGenerateKey() and by the API, not by this page.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    1.1.0
 * @since      v1.1.0 — Phase 7 (#40)
 *
 * 📖 References:
 *     - Backend:       web/_functions/api_auth.php (#38)
 *     - Schema:        web/_sql/schema/031_api.sql
 *     - Modelled on:   web/Go2My.Link/_admin/public_html/pages/org/domains/index.php
 * ============================================================================
 */

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php'; // Loaded here too.
// g2ml_apiKeyTell(): records and e-mails a key made or withdrawn (#438).
require_once dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'api_key_notices.php'; // The page loads it itself.

// Use the translated page title and description when translation is available, otherwise plain ones.
if (function_exists('__')) {
    $pageTitle = __('apikeys.title');
} else {
    $pageTitle = 'API Keys';
}
if (function_exists('__')) {
    $pageDesc = __('apikeys.description');
} else {
    $pageDesc = 'Create and manage API keys for your organisation.';
}

// Find the signed-in person and their organisation.
$currentUser = getCurrentUser();
$orgHandle   = $currentUser['orgHandle'];

// Turn away anyone who may not manage this organisation's keys (and the shared default organisation), then stop drawing this page.
if ($orgHandle === '[default]' || !canManageOrg($orgHandle))
{
    if (function_exists('__')) {
        $deniedMessage = __('apikeys.error_forbidden');
    } else {
        $deniedMessage = 'You do not have permission to manage API keys.';
    }
    g2ml_renderOrgAccessDenied($orgHandle, $deniedMessage);
    return;
}

// No result to report yet, and no new key to show.
$actionSuccess       = '';
$actionError         = '';
$createdKeyPlaintext = null;
$createdKeyPrefix    = null;
$createdKeyName      = null;

// Set after the redirect that follows revoking a key (#293). Creating a key
// does not redirect: the new key is shown once and is not kept for another
// request.
if (!empty($GLOBALS['_g2ml_saved']['revoked']))
{
    $actionSuccess = 'API key revoked.';
}

// ============================================================================
// 🏷️ Scope catalogue for the "create key" checkboxes
// ============================================================================
// The values come from g2ml_apiValidScopesList() (the single source of truth
// shared with the input-validation helper below) — only the human-readable
// labels are local to this page.
// ============================================================================

// domains:read and domains:write had labels here until #208 removed them
// from g2ml_apiValidScopesList() — no route or handler enforced either one,
// so a key ticking them got nothing. $availableScopes below no longer
// includes them, so this array simply has no entry to offer for them.
$scopeLabels = [
    'urls:read'      => 'View short links',
    'urls:write'     => 'Create & edit short links',
    'urls:delete'    => 'Delete short links',
    'analytics:read' => 'View analytics',
    'org:read'       => 'View organisation details',
    'account:read'   => 'View account details',
    'qr:link'        => 'Link dynamic QR codes (CueRCode)',
];

// Erasing for good (#447). It cannot be undone, so it says so, and like every
// permission here it is only given when somebody ticks it.
$eraseScopeLabel = 'Permanently erase short links (cannot be undone)'; // When there is no translation.

if (function_exists('__') && __('api_keys.scope_urls_erase') !== 'api_keys.scope_urls_erase') // A translation exists.
{
    $eraseScopeLabel = __('api_keys.scope_urls_erase'); // Use it.
}

$scopeLabels['urls:erase'] = $eraseScopeLabel; // Shown with the others.

// The permissions a key may be given.
$availableScopes = g2ml_apiValidScopesList();

// Who a remembered "key created" result belongs to (#291): this user in this
// organisation. Someone else signing in on the same browser cannot get the
// result back, even with the old form (see g2ml_csrfRememberResult()).
$createResultOwner = 'user:' . (int) $currentUser['userUID'] . '|org:' . (string) $orgHandle;

// ============================================================================
// Handle POST actions
// ============================================================================

// Handle a form sent from this page.
if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The security token and the action as sent; each is empty when not sent.
    $csrfToken = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked below.
    }
    $actionType = '';
    if (isset($_POST['action_type']))
    {
        $actionType = $_POST['action_type']; // Compared with the known actions below.
    }

    // ========================================================================
    // 🔒 #147 — CSRF form-name namespacing
    // ========================================================================
    // The "revoke" action is rendered once PER ROW (one form per API key), so
    // its CSRF token must be namespaced by the row's own apiKeyUID. Otherwise
    // g2ml_generateCSRFToken() (which keeps only the newest few tokens per
    // form name, see security.php) would push out earlier rows' tokens as the
    // loop renders later rows' forms, and on a long list the first rows'
    // revoke actions would fail. The "create" action has exactly one form on
    // the page, so it keeps its own distinct, stable form name.
    // ========================================================================

    // Computed unconditionally (rather than only inside the "revoke_key"
    // branch below) so it is always a defined int by the time the switch
    // below reaches its own "revoke_key" case — that case only runs when
    // $actionType === 'revoke_key', i.e. exactly the same condition used
    // here, but phpstan cannot correlate the two separate control-flow
    // constructs. The cast itself has no side effects, so computing it
    // unconditionally does not change behaviour for the "create_key" path.
    $apiKeyUID = 0;
    if (isset($_POST['api_key_uid']))
    {
        $apiKeyUID = (int) $_POST['api_key_uid']; // Made a whole number.
    }

    // Name the security form after the key being revoked; the create form has its own name.
    if ($actionType === 'revoke_key')
    {
        $csrfFormName = 'revoke_key_' . $apiKeyUID;
    }
    else
    {
        $csrfFormName = 'api_keys_create';
    }

    // Check the form's security token against that name.
    $csrfIsValid = g2ml_validateCSRFToken($csrfToken, $csrfFormName);

    // ========================================================================
    // 🔁 #291 — the create form sent twice
    // ========================================================================
    // A refused token on the create form may be the second copy of a form
    // that has just made a key (a double click). If a result was remembered
    // for this exact token, show that same key again instead of "Session
    // expired", and do not make another key. See the file header.
    $recalledCreate = null;

    // When the create form's token is refused, look for a result remembered for the same token.
    if (!$csrfIsValid && $actionType === 'create_key')
    {
        $recalledJSON = g2ml_csrfRecallResult($csrfToken, 'api_keys_create', $createResultOwner);

        // Use the remembered result when there is one.
        if ($recalledJSON !== null)
        {
            $recalledCreate = json_decode($recalledJSON, true);
        }
    }

    // If a complete remembered result was found, show that same key again.
    if (is_array($recalledCreate)
        && isset($recalledCreate['plaintextKey'], $recalledCreate['apiKeyPrefix'], $recalledCreate['keyName'])
        && is_string($recalledCreate['plaintextKey'])
        && is_string($recalledCreate['apiKeyPrefix'])
        && is_string($recalledCreate['keyName']))
    {
        $createdKeyPlaintext = $recalledCreate['plaintextKey'];
        $createdKeyPrefix    = $recalledCreate['apiKeyPrefix'];
        $createdKeyName      = $recalledCreate['keyName'];
        $actionSuccess       = 'API key created.';
    }
    elseif (!$csrfIsValid)
    {
        $actionError = 'Session expired. Please try again.';
    }
    else
    {
        switch ($actionType)
        {
            case 'create_key':

                // The name typed for the key, with tags and surrounding blanks removed.
                $keyNameSent = ''; // The name as sent, or empty when none was sent.
                if (isset($_POST['key_name']))
                {
                    $keyNameSent = $_POST['key_name']; // Tags and surrounding blanks are removed just below.
                }
                $keyName = trim(g2ml_sanitiseInput($keyNameSent));

                // The permissions ticked, or none when none were sent.
                $requestedScopes = []; // None, unless some were sent.
                if (isset($_POST['scopes']))
                {
                    $requestedScopes = $_POST['scopes']; // Checked just below.
                }

                // Anything that is not a list means no permissions.
                if (!is_array($requestedScopes))
                {
                    $requestedScopes = [];
                }

                // Keep only the permissions this page knows about.
                $validScopes = g2ml_apiValidateScopesInput($requestedScopes);

                // The expiry date typed (empty when none), and no expiry problem yet.
                $expiresAtSent = ''; // The date as sent, or empty when none was sent.
                if (isset($_POST['expires_at']))
                {
                    $expiresAtSent = $_POST['expires_at']; // Tags and surrounding blanks are removed just below.
                }
                $expiresAtRaw   = trim(g2ml_sanitiseInput($expiresAtSent));
                $expiresAtValue = null;
                $expiryError    = '';

                // The zone the form was drawn with (#353).
                $postedZone = null; // Unknown until read.

                if (isset($_POST['date_zone'])) // The form sent it.
                {
                    // Sent by the form's hidden box.
                    $postedZone = $_POST['date_zone'];
                }

                $expiryZone = g2ml_userFormZone($postedZone); // Falls back to the profile's zone.

                if ($expiresAtRaw !== '') // A date was typed.
                {
                    // The last second of that day in the person's zone, as UTC. Null for a bad date.
                    $expiryUtc = g2ml_userEndOfDay($expiresAtRaw, $expiryZone);

                    if ($expiryUtc === null) // Unreadable.
                    {
                        // Not a real date.
                        $expiryError = g2ml_words('api_keys.expiry_invalid', 'Invalid expiry date.');
                    }
                    elseif ($expiresAtRaw < g2ml_userToday($expiryZone, time())) // Y-m-d texts compare in date order.
                    {
                        // The day is already over where the person is.
                        $expiryError = g2ml_words('api_keys.expiry_past', 'Expiry date must be in the future.');
                    }
                    else
                    {
                        // Stored in UTC.
                        $expiresAtValue = $expiryUtc;
                    }
                }

                // Check the name, the permissions and the expiry date in turn, and make the key only when all are fine.
                if ($keyName === '')
                {
                    $actionError = 'Please enter a name for this key.';
                }
                elseif (mb_strlen($keyName) > 255)
                {
                    $actionError = 'Key name must be 255 characters or fewer.';
                }
                elseif (count($validScopes) === 0)
                {
                    $actionError = 'Please select at least one permission.';
                }
                elseif ($expiryError !== '')
                {
                    $actionError = $expiryError;
                }
                else
                {
                    $created = g2ml_apiGenerateKey(
                        $currentUser['userUID'],
                        $orgHandle,
                        $keyName,
                        $validScopes,
                        $expiresAtValue
                    );

                    // On success keep the new key's details to show once; otherwise show why it was not made.
                    if ($created['success'])
                    {
                        $createdKeyPlaintext = $created['plaintextKey'];
                        $createdKeyPrefix    = $created['apiKeyPrefix'];
                        $createdKeyName      = $keyName;
                        $actionSuccess       = 'API key created.';

                        // Remember this result, encrypted, for a second copy
                        // of the same form (#291, see the file header). If it
                        // cannot be stored, the key is still shown here; only
                        // the double-click rescue is lost.
                        $rememberedJSON = json_encode([
                            'plaintextKey' => $createdKeyPlaintext,
                            'apiKeyPrefix' => $createdKeyPrefix,
                            'keyName'      => $createdKeyName,
                        ]);

                        // Remember the result for a repeated form, when it could be turned into text.
                        if (is_string($rememberedJSON))
                        {
                            $rememberedStored = g2ml_csrfRememberResult($csrfToken, 'api_keys_create', $createResultOwner, $rememberedJSON);

                            // Write a warning to the log when the result could not be remembered.
                            if (!$rememberedStored)
                            {
                                g2ml_serverLog('[Go2My.Link] WARNING: could not remember a new API key result for a repeated form (#291).');
                            }
                        }

                        // Record it and tell the administrators (#438). Only here: a repeated form, above, makes nothing.
                        if (isset($created['apiKeyUID']))
                        {
                            g2ml_apiKeyTell('created', (int) $created['apiKeyUID'], $orgHandle, (int) $currentUser['userUID']); // Never stops the page.
                        }
                    }
                    else
                    {
                        // Use the reason that came back, or the usual words when none did.
                        if (isset($created['error']))
                        {
                            $actionError = $created['error']; // The reason given.
                        }
                        else
                        {
                            $actionError = g2ml_words('errors.api_key_create', 'The API key was not created. Please try again. If it keeps happening, contact us.');
                        }
                    }
                }
                break;

            // Revoke one key.
            case 'revoke_key':

                // $apiKeyUID was already parsed above to build the namespaced
                // CSRF form name for this row; reused here unchanged.
                if ($apiKeyUID <= 0)
                {
                    $actionError = 'Invalid API key.';
                }
                else
                {
                    $revoked = g2ml_apiRevokeKey($apiKeyUID, $orgHandle, (int) $currentUser['userUID']);

                    // On success say so and ask for a redirect; otherwise say the key could not be found.
                    if ($revoked)
                    {
                        $actionSuccess = 'API key revoked.';
                        $GLOBALS['_g2ml_after_save'] = ['revoked' => true];

                        // Record it and tell the administrators (#438). A second withdrawal gets no further than the line above.
                        g2ml_apiKeyTell('revoked', $apiKeyUID, $orgHandle, (int) $currentUser['userUID']); // Never stops the page.
                    }
                    else
                    {
                        $actionError = 'That key could not be found, or it does not belong to your organisation.';
                    }
                }
                break;
        }
    }
}

// ============================================================================
// ✏️ Keep what was typed after a failed "create key" (#286)
// ============================================================================
// If the create attempt failed (a missing name, no permission ticked, a bad
// expiry date, or an expired session), the form is shown again with the
// person's own entries still in it. After a successful create the form is
// left empty, so the same key is not made twice by accident. The values are
// kept raw here: formField() escapes the name once, and the expiry date is
// escaped where it is printed below. A box is re-ticked by matching the
// posted value against this page's own list of permissions, so no posted
// text is printed for the checkboxes.
$postedKeyName   = '';
$postedScopes    = [];
$postedExpiresAt = '';

// After a create that gave no key, keep what was typed so the form can show it again.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action_type'])
    && $_POST['action_type'] === 'create_key'
    && $createdKeyPlaintext === null)
{
    if (isset($_POST['key_name']) && is_string($_POST['key_name']))
    {
        $postedKeyName = $_POST['key_name'];
    }

    // Keep the ticked permissions that are text.
    if (isset($_POST['scopes']) && is_array($_POST['scopes']))
    {
        foreach ($_POST['scopes'] as $postedScopeValue)
        {
            if (is_string($postedScopeValue))
            {
                $postedScopes[] = $postedScopeValue;
            }
        }
    }

    // Keep the expiry date when it is text.
    if (isset($_POST['expires_at']) && is_string($_POST['expires_at']))
    {
        $postedExpiresAt = $_POST['expires_at'];
    }
}

// Load data
$apiKeys = g2ml_apiListKeys($orgHandle);

// May the signed-in person make a key here (#328)?
$createAccess = g2ml_apiPlanAccess((int) $currentUser['userUID'], (string) $orgHandle);

// Would the API accept each key? A key counts by its own owner (a global
// administrator's key works on any plan), so each owner is checked once.
$accessByOwner = [(int) $currentUser['userUID'] => $createAccess];

// Check once for each key owner whether the API would still accept their keys.
foreach ($apiKeys as $listedKey)
{
    $listedOwner = (int) $listedKey['userUID'];

    // Look an owner up only the first time they appear.
    if (!isset($accessByOwner[$listedOwner]))
    {
        $accessByOwner[$listedOwner] = g2ml_apiPlanAccess($listedOwner, (string) $orgHandle);
    }
}
?>

<section class="py-4" aria-labelledby="apikeys-heading">
    <div class="container">

        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/org">Organisation</a></li>
                <li class="breadcrumb-item active" aria-current="page">API Keys</li>
            </ol>
        </nav>

        <h1 id="apikeys-heading" class="h2 mb-4">
            <i class="fas fa-key" aria-hidden="true"></i> API Keys
        </h1>

        <?php if ($actionSuccess !== '' && $createdKeyPlaintext === null) { // Show the success message, unless the new key panel below is showing. ?>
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

        <?php if ($createdKeyPlaintext !== null) { // A key was just made, so show it this once. ?>
        <!-- ================================================================ -->
        <!-- One-time plaintext key panel — never shown again after this      -->
        <!-- ================================================================ -->
        <div class="card shadow-sm border-success mb-4">
            <div class="card-body p-4">
                <h2 class="h4 mb-3 text-success">
                    <i class="fas fa-check-circle" aria-hidden="true"></i>
                    API Key Created: <?php echo g2ml_sanitiseOutput($createdKeyName); ?>
                </h2>

                <div class="alert alert-warning" role="alert">
                    <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                    <strong>Copy this key now.</strong>
                    For your security, we only store a one-way hash of it — this is the
                    only time the full key will ever be displayed. If you lose it, you
                    will need to revoke this key and create a new one.
                </div>

                <label for="new-api-key" class="form-label">
                    Your new API key
                </label>
                <div class="input-group input-group-lg mb-2">
                    <input type="text" class="form-control font-monospace" id="new-api-key"
                           value="<?php echo g2ml_sanitiseOutput($createdKeyPlaintext); ?>" readonly
                           aria-label="Newly created API key">
                    <?php // After a click the button's words change to "Copied!", so its accessible name (aria-label) is changed to match. ?>
                    <button class="btn btn-primary" type="button" id="copy-key-btn"
                            aria-label="Copy API key to clipboard"
                            data-copied-text="<?php if (function_exists('__')) { echo htmlspecialchars(__('common.copied'), ENT_QUOTES, 'UTF-8'); } else { echo 'Copied!'; } ?>"
                            onclick="navigator.clipboard.writeText(document.getElementById('new-api-key').value).then(function(){var b=document.getElementById('copy-key-btn');var t=b.getAttribute('data-copied-text');b.textContent='\u2713 '+t;b.setAttribute('aria-label',t);var s=document.getElementById('global-status');if(s){s.textContent='API key copied to clipboard';}}).catch(function(){var s=document.getElementById('global-status');if(s){s.textContent='Failed to copy. Please select and copy manually.';}})">
                        <i class="fas fa-copy" aria-hidden="true"></i> Copy
                    </button>
                </div>
                <p class="text-body-secondary small mb-0">
                    Key prefix: <code><?php echo g2ml_sanitiseOutput($createdKeyPrefix); ?></code>
                    — use this prefix to identify the key in the list below once you navigate away.
                </p>
            </div>
        </div>
        <?php } ?>

        <?php if ($createAccess === 'not_included') { // The plan has no API access, so say why instead of offering the form. ?>
        <!-- ================================================================ -->
        <!-- This plan has no API access (#328)                                -->
        <!-- ================================================================ -->
        <div class="card shadow-sm mb-4">
            <div class="card-body p-4">
                <h2 class="h4 mb-3">
                    <i class="fas fa-circle-info" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('apikeys.plan_heading')); } else { echo 'API access is not part of your plan'; } ?>
                </h2>
                <p>
                    <?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('apikeys.plan_message')); } else { echo 'Your organisation&#039;s current plan does not include API access. New keys cannot be created, and the API refuses any key made earlier.'; } ?>
                </p>
                <p>
                    <?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('apikeys.plan_next_step')); } else { echo 'You can still create and manage your short links here in the dashboard. If you rely on an existing key, please contact us.'; } ?>
                </p>
                <a href="/links" class="btn btn-primary">
                    <?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('apikeys.plan_links_button')); } else { echo 'Go to My Links'; } ?>
                </a>
                <a href="<?php echo g2ml_sanitiseOutput(g2ml_mainSiteURL('/contact')); ?>" class="btn btn-outline-secondary">
                    <?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('apikeys.plan_contact_button')); } else { echo 'Contact us'; } ?>
                </a>
            </div>
        </div>
        <?php } elseif ($createAccess !== 'allowed') { ?>
        <div class="alert alert-warning" role="alert">
            <h2 class="h5">
                <?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('apikeys.plan_check_heading')); } else { echo 'We could not check your plan'; } ?>
            </h2>
            <p><?php echo g2ml_sanitiseOutput(g2ml_apiPlanMessage($createAccess)); ?></p>
            <a href="/api-keys" class="btn btn-primary">
                <?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('apikeys.plan_check_retry')); } else { echo 'Try again'; } ?>
            </a>
        </div>
        <?php } ?>

        <!-- ================================================================ -->
        <!-- API Keys Table                                                    -->
        <!-- ================================================================ -->
        <div class="card shadow-sm mb-4">
            <div class="card-header">
                <h2 class="h5 mb-0">Your API Keys (<?php echo count($apiKeys); // How many keys are listed. ?>)</h2>
            </div>

            <?php if (empty($apiKeys)) { // No keys yet, so say so. ?>
            <div class="card-body text-center text-body-secondary py-4">
                <i class="fas fa-key fa-2x mb-2" aria-hidden="true"></i>
                <p class="mb-0">No API keys created yet.</p>
                <?php if ($createAccess === 'allowed') { ?>
                <p class="mb-0 mt-2">
                    <a href="#create-api-key"><?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('apikeys.empty_next_step')); } else { echo 'Create your first key'; } ?></a>
                </p>
                <?php } ?>
            </div>
            <?php } else { ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">Key Prefix</th>
                            <th scope="col">Permissions</th>
                            <th scope="col">Created</th>
                            <th scope="col">Last Used</th>
                            <th scope="col">Expires</th>
                            <th scope="col">Status</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($apiKeys as $keyRow) { ?>
                        <?php
                        $isRevoked = ((int) $keyRow['isActive']) === 0;

                        // Same fail-safe rule as g2ml_apiVerifyKey() in api_auth.php: an
                        // expiresAt value strtotime() cannot read shows as Expired here
                        // too, not Active (#206). Named $rowExpiresAtValue, not
                        // $expiresAtValue, so it cannot be mistaken for the unrelated
                        // form-handling variable of that name earlier in this file.
                        $rowExpiresAtValue = null;

                        // Use the stored expiry date when there is one.
                        if ($keyRow['expiresAt'] !== null)
                        {
                            $rowExpiresAtValue = (string) $keyRow['expiresAt'];
                        }

                        // Work out whether the key has expired.
                        $isExpired = g2ml_apiKeyIsExpired($rowExpiresAtValue, time());

                        if ($isRevoked)
                        {
                            $statusLabel = 'Revoked';
                            $statusBadge = 'bg-secondary';
                        }
                        elseif ($isExpired)
                        {
                            $statusLabel = 'Expired';
                            $statusBadge = 'bg-warning text-dark';
                        }
                        elseif (isset($keyRow['ownerBelongs']) && (int) $keyRow['ownerBelongs'] === 0)
                        {
                            if (function_exists('__')) {
                                $statusLabel = __('apikeys.status_owner_left');
                            } else {
                                $statusLabel = 'Owner has left';
                            }
                            $statusBadge = 'bg-warning text-dark';
                        }
                        elseif (isset($keyRow['ownerIsAdmin']) && (int) $keyRow['ownerIsAdmin'] === 0)
                        {
                            if (function_exists('__')) {
                                $statusLabel = __('apikeys.status_owner_not_admin');
                            } else {
                                $statusLabel = 'Owner is not an administrator';
                            }
                            $statusBadge = 'bg-warning text-dark';
                        }
                        // The owner must confirm their address first (#350, D-063).
                        elseif (isset($keyRow['ownerEmailPending']) && (int) $keyRow['ownerEmailPending'] === 1)
                        {
                            // The words for a key paused for this reason.
                            $statusLabel = g2ml_words('apikeys.status_unconfirmed', 'Paused: email not confirmed');
                            // The warning colour, as for other keys that are refused for now.
                            $statusBadge = 'bg-warning text-dark';
                        }
                        // The owner must accept the Terms first (#365, D-095).
                        elseif (isset($keyRow['ownerTermsPending']) && (int) $keyRow['ownerTermsPending'] === 1)
                        {
                            // The words for a key paused for this reason.
                            $statusLabel = g2ml_termsText('apikeys.status_terms', 'Paused: Terms not accepted');
                            // The warning colour, as for other keys that are refused for now.
                            $statusBadge = 'bg-warning text-dark';
                        }
                        // The owner must set a new password first (#344, D-060).
                        elseif (isset($keyRow['ownerPasswordPending']) && (int) $keyRow['ownerPasswordPending'] === 1)
                        {
                            // The words for a paused key.
                            $statusLabel = g2ml_words('apikeys.status_paused', 'Paused: new password needed');
                            // The warning colour, as for other keys that are refused for now.
                            $statusBadge = 'bg-warning text-dark';
                        }
                        elseif ($accessByOwner[(int) $keyRow['userUID']] === 'not_included')
                        {
                            if (function_exists('__')) {
                                $statusLabel = __('apikeys.status_not_in_plan');
                            } else {
                                $statusLabel = 'Not in plan';
                            }
                            $statusBadge = 'bg-warning text-dark';
                        }
                        elseif ($accessByOwner[(int) $keyRow['userUID']] !== 'allowed')
                        {
                            if (function_exists('__')) {
                                $statusLabel = __('apikeys.status_not_checked');
                            } else {
                                $statusLabel = 'Not checked';
                            }
                            $statusBadge = 'bg-secondary';
                        }
                        else
                        {
                            $statusLabel = 'Active';
                            $statusBadge = 'bg-success';
                        }
                        ?>
                        <tr>
                            <td><strong><?php echo g2ml_sanitiseOutput($keyRow['keyName']); ?></strong></td>
                            <td><code><?php echo g2ml_sanitiseOutput($keyRow['apiKeyPrefix']); ?>&hellip;</code></td>
                            <td>
                                <?php
                                $rowScopes = $keyRow['permissions'];

                                // Show no permissions when they are not stored as a list.
                                if (!is_array($rowScopes))
                                {
                                    $rowScopes = [];
                                }

                                foreach ($rowScopes as $rowScope)
                                {
                                    if (!is_string($rowScope))
                                    {
                                        continue;
                                    }
                                    ?>
                                    <span class="badge bg-info text-dark me-1 mb-1"><?php echo g2ml_sanitiseOutput($rowScope); ?></span>
                                    <?php
                                }
                                ?>
                            </td>
                            <td>
                                <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute((string) $keyRow['createdAt'])); // UTC, marked as UTC. ?>">
                                    <?php echo g2ml_sanitiseOutput(g2ml_userDate((string) $keyRow['createdAt'])); // In the person's time zone (#353). ?>
                                </time>
                            </td>
                            <td>
                                <?php if ($keyRow['lastUsedAt'] !== null) { ?>
                                <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute((string) $keyRow['lastUsedAt'])); // UTC, marked as UTC. ?>">
                                    <?php echo g2ml_sanitiseOutput(g2ml_userDateTime((string) $keyRow['lastUsedAt'])); // In the person's time zone (#353). ?>
                                </time>
                                <?php } else { ?>
                                <span class="text-body-secondary">Never</span>
                                <?php } ?>
                            </td>
                            <td>
                                <?php if ($keyRow['expiresAt'] !== null) { ?>
                                <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute((string) $keyRow['expiresAt'])); // UTC, marked as UTC. ?>">
                                    <?php echo g2ml_sanitiseOutput(g2ml_userDateTime((string) $keyRow['expiresAt'])); // In the person's time zone (#353). ?>
                                </time>
                                <?php } else { ?>
                                <span class="text-body-secondary">Never</span>
                                <?php } ?>
                            </td>
                            <td>
                                <span class="badge <?php echo $statusBadge; ?>">
                                    <?php echo g2ml_sanitiseOutput($statusLabel); ?>
                                </span>
                            </td>
                            <td>
                                <?php if (!$isRevoked) { ?>
                                <form action="/api-keys" method="POST" class="d-inline"
                                      onsubmit="return confirm('Revoke this API key? Anything using it will stop working immediately. This cannot be undone.');">
                                    <?php echo g2ml_csrfField('revoke_key_' . (int) $keyRow['apiKeyUID']); ?>
                                    <input type="hidden" name="action_type" value="revoke_key">
                                    <input type="hidden" name="api_key_uid" value="<?php echo (int) $keyRow['apiKeyUID']; ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm"
                                            title="Revoke key" aria-label="Revoke <?php echo g2ml_sanitiseOutput($keyRow['keyName']); ?>">
                                        <i class="fas fa-ban" aria-hidden="true"></i> Revoke
                                    </button>
                                </form>
                                <?php } else { ?>
                                <span class="text-body-secondary small">&mdash;</span>
                                <?php } ?>
                            </td>
                        </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php } ?>
        </div>

        <?php if ($createAccess === 'allowed') { // Offer the create form only when the plan allows API access. ?>
        <!-- ================================================================ -->
        <!-- Create API Key Form                                               -->
        <!-- ================================================================ -->
        <div class="card shadow-sm" id="create-api-key">
            <div class="card-header">
                <h2 class="h5 mb-0">
                    <i class="fas fa-plus-circle" aria-hidden="true"></i> Create API Key
                </h2>
            </div>
            <div class="card-body">
                <form action="/api-keys" method="POST" novalidate>
                    <?php echo g2ml_csrfField('api_keys_create'); ?>
                    <input type="hidden" name="action_type" value="create_key">

                    <?php
                    // The key name box.
                    echo formField([
                        'id'       => 'key-name',
                        'name'     => 'key_name',
                        'label'    => 'Key Name',
                        'type'     => 'text',
                        'required' => true,
                        'value'    => $postedKeyName,
                        'helpText' => 'A label to help you recognise this key later, e.g. "CI pipeline" or "Zapier integration".',
                    ]);
                    ?>

                    <fieldset class="mb-3">
                        <legend class="form-label h6">
                            Permissions <span class="text-danger" aria-hidden="true">*</span>
                            <?php if (function_exists('srOnly')) { echo srOnly('(required, select at least one)'); } // Tell screen readers the field is required. ?>
                        </legend>
                        <div class="row">
                            <?php foreach ($availableScopes as $scopeValue) { ?>
                            <?php
                            if (isset($scopeLabels[$scopeValue]))
                            {
                                $scopeLabel = $scopeLabels[$scopeValue];
                            }
                            else
                            {
                                $scopeLabel = $scopeValue;
                            }

                            // Make an id for the box from the permission's name, turning anything but letters and numbers into hyphens.
                            $scopeInputID = 'scope-' . preg_replace('/[^a-zA-Z0-9]/', '-', $scopeValue);

                            // Tick again the boxes that were ticked in a failed attempt (#286).
                            if (in_array($scopeValue, $postedScopes, true))
                            {
                                $scopeCheckedAttribute = ' checked="checked"';
                            }
                            else
                            {
                                $scopeCheckedAttribute = '';
                            }
                            ?>
                            <div class="col-md-6">
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox"
                                           id="<?php echo g2ml_sanitiseOutput($scopeInputID); ?>"
                                           name="scopes[]"
                                           value="<?php echo g2ml_sanitiseOutput($scopeValue); ?>"<?php echo $scopeCheckedAttribute; ?>>
                                    <label class="form-check-label" for="<?php echo g2ml_sanitiseOutput($scopeInputID); ?>">
                                        <code><?php echo g2ml_sanitiseOutput($scopeValue); ?></code>
                                        &mdash; <?php echo g2ml_sanitiseOutput($scopeLabel); ?>
                                    </label>
                                </div>
                            </div>
                            <?php } ?>
                        </div>
                    </fieldset>

                    <div class="mb-3">
                        <label for="expires-at" class="form-label">Expiry Date (Optional)</label>
                        <?php
                        // The zone the date will be read in: the one posted when the form is shown again, else the profile's (#353).
                        $expiryFormZone = g2ml_userZoneName();

                        if ($postedExpiresAt !== '' && isset($_POST['date_zone']))
                        {
                            // Keep the zone the typed date belongs to.
                            $expiryFormZone = g2ml_userFormZone($_POST['date_zone']);
                        }
                        ?>
                        <input type="hidden" name="date_zone" value="<?php echo g2ml_sanitiseOutput($expiryFormZone); // Read back on save. ?>">
                        <input type="date" class="form-control" id="expires-at" name="expires_at"
                               value="<?php echo g2ml_sanitiseOutput($postedExpiresAt); ?>"
                               aria-describedby="expires-at-help" style="max-width:250px;">
                        <div id="expires-at-help" class="form-text">
                            <?php echo g2ml_sanitiseOutput(g2ml_words('api_keys.expiry_help_zone', 'Leave blank for a key that never expires. A key works until the end of the chosen day in your time zone: {zone}.', ['zone' => $expiryFormZone])); // Says whose day it is. ?>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-key" aria-hidden="true"></i> Create Key
                    </button>
                </form>
            </div>
        </div>
        <?php } ?>

    </div>
</section>
