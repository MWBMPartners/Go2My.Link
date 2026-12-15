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
 * 📋 Go2My.Link — LinksPage Resolver (Component C)
 * ============================================================================
 *
 * Resolves a public lnks.page/<slug> request into a structured, render-ready
 * page model: the published page row, its SYSTEM template, and its active
 * items — or null when the slug does not resolve to a publicly visible page.
 *
 * 🔒 SECURITY:
 *   - customHTML / customCSS are deliberately NEVER selected here. They are
 *     the C.6 / #49 stored-XSS surface (WYSIWYG + HTML upload) and are out of
 *     scope for this renderer — deferred until that work ships its own
 *     sanitiser and security review.
 *   - Only SYSTEM templates (isSystem = 1, isActive = 1) are ever consumed. A
 *     page whose templateUID is NULL, or points at a non-system/inactive
 *     template row, silently falls back to the configured default system
 *     template rather than ever touching a user-authored template.
 *   - Every query is a prepared statement (MySQLi via dbSelect()/dbSelectOne()) —
 *     the slug is bound as a parameter, never interpolated.
 *
 * 🔒 SECURITY (C.3, #47 — owner-only page preview):
 *   - g2ml_linkspageBuildOwnerPreviewModel() is the "adjusted renderer entry"
 *     the admin dashboard's preview route (pages/linkspage/preview/index.php)
 *     uses to show an owner their OWN page — including an UNPUBLISHED draft —
 *     through this SAME rendering pipeline. It deliberately takes an
 *     ALREADY ownership-verified $pageRow/$itemRows pair (from
 *     web/_functions/linkspage_manage.php's g2ml_linkspageManageGetPageForOwner()
 *     / g2ml_linkspageManageListItemsForPage(), both scoped by `userUID = ?`
 *     in SQL) and NEVER itself queries tblLinksPages — so it can never be
 *     used to loosen g2ml_resolveLinksPage()'s public `isPublished = 1`
 *     filter above. Ownership enforcement is entirely the CALLER's
 *     responsibility; this function only resolves the template and shapes
 *     the page model, reusing g2ml_linkspageLoadSystemTemplate() /
 *     g2ml_linkspageLoadDefaultSystemTemplate() rather than duplicating that
 *     lookup.
 *
 * 🔒 SECURITY (C.4, #46 — custom-domain LinksPage fallback):
 *   - g2ml_resolveLinksPageByUID() is the second PUBLIC entry point, used by
 *     web/G2My.Link/_functions/linkspage_fallback.php (Component B's redirect
 *     hot path) to render an org's designated LinksPage at a verified custom
 *     domain's root, or when a requested path does not resolve to a short
 *     code, instead of a 404. It applies the EXACT SAME `isPublished = 1 AND
 *     isActive = 1` filter as g2ml_resolveLinksPage() — a designated but
 *     unpublished/inactive page can NEVER be surfaced through a custom
 *     domain, even though the caller already trusts the pageUID came from
 *     tblOrgShortDomains.linksPageUID (itself only ever settable by
 *     setShortDomainLinksPage() in web/_functions/org.php, which re-verifies
 *     ownership + isPublished at write time — this is deliberate
 *     defence-in-depth against a page being unpublished AFTER it was
 *     designated). Both public entry points share one internal model builder
 *     (_g2ml_linkspageBuildPublicModelFromRow()) so the template-resolution
 *     and items-lookup logic is written once, not duplicated.
 *
 * 🔗 CORRECTNESS — reserved slugs (#218):
 *   - g2ml_linkspageIsValidSlug() now also refuses this file's OWN copy of
 *     the reserved-word list, G2ML_LINKSPAGE_RESOLVER_RESERVED_SLUGS. Six
 *     of those words ("index", "403", "404", "500", "icons", "img") the
 *     real web server (web/Lnks.page/public_html/.htaccess) already routes
 *     to a real file or directory before index.php?slug=... is ever
 *     reached, so a page saved under one of them could never be viewed by
 *     anyone — for those six, refusing to resolve one really is a check on
 *     a row that could never have rendered anyway. The other eleven
 *     ("robots" through "css") are reserved ahead of time and, until this
 *     fix, resolved and rendered normally; for those, this function's
 *     refusal is a genuine change in what gets shown, not a check on an
 *     already-dead row — see this constant's own docblock below,
 *     "Consequence worth stating plainly", for what that means for a page
 *     that already exists under one of those words. Before this fix, the
 *     management layer (web/_functions/linkspage_manage.php) could still
 *     SAVE any of the 17 words — it looked like a normal successful
 *     create.
 *   - CORRECTED after review round 1: this constant used to share the exact
 *     NAME "G2ML_LINKSPAGE_RESERVED_SLUGS" with the one in
 *     linkspage_manage.php, both guarded by `if (!defined(...))`. That is
 *     wrong when both files load into the SAME PHP process, which is
 *     exactly what happens in production: page_init.php (loaded by every
 *     component's index.php, including this one — see its Step 3) requires
 *     linkspage_manage.php unconditionally, and only afterwards does this
 *     component's own index.php (Step 4) require THIS file. So in
 *     production, linkspage_manage.php's `define()` always runs first and
 *     wins; this file's own `if (!defined(...))` block never executes, and
 *     this file has been silently reading linkspage_manage.php's array the
 *     whole time — the two lists could drift apart with nothing to notice,
 *     because there was really only ever one array in memory. Renaming this
 *     file's constant gives each file an array that is genuinely its own in
 *     every load order, and a unit test (tests/unit/linkspage_manage_test.php)
 *     now asserts the two arrays' CONTENTS stay identical, which is the
 *     actual parity guarantee this feature needs.
 *
 * Functions:
 *   - g2ml_linkspageIsValidSlug()                 — charset/length guard for the URL slug
 *   - g2ml_linkspageDefaultTemplateSlug()          — the operator-configured fallback template slug
 *   - g2ml_linkspageLoadSystemTemplate()           — load ONE system template row by templateUID
 *   - g2ml_linkspageLoadDefaultSystemTemplate()    — load the default (or first active) system template
 *   - g2ml_linkspageServiceEnabled()                — the linkspage.enabled operator kill-switch check
 *   - _g2ml_linkspageBuildPublicModelFromRow()      — shared template+items model builder (internal)
 *   - g2ml_resolveLinksPage()                       — the main PUBLIC resolver, by slug (DB-touching)
 *   - g2ml_resolveLinksPageByUID()                  — C.4/#46 PUBLIC resolver, by pageUID (DB-touching)
 *   - g2ml_linkspageBuildOwnerPreviewModel()         — C.3/#47 OWNER PREVIEW model builder (pre-verified input only)
 *   - g2ml_linkspageHasAgeGatedItems()                — C.5/#50 whole-page age-gate detector (pure, DB-free)
 *
 * Dependencies: web/_functions/db_query.php (dbSelect()/dbSelectOne()) and
 *               web/_functions/settings.php (getSetting()) — both already
 *               loaded via page_init.php before this file is required.
 *
 * @package    Go2My.Link
 * @subpackage ComponentC
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.4.1
 * @since      Phase 8 (#45; by-pageUID public resolver added v1.2.0 / #46; age gate v1.2.0 / #50; reserved-slug fix v1.2.0 / #218, corrected in #218 review round 1: own constant name, leading-underscore rejection, honest reasons)
 * ============================================================================
 */

declare(strict_types=1);

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'test_copy.php'; // A test copy's own designs (#158).

// ============================================================================
// 🔤 Slug validation
// ============================================================================

/**
 * Slugs that can NEVER resolve to a LinksPage on the real web server, because
 * web/Lnks.page/public_html/.htaccess serves a real file or directory for
 * these paths BEFORE its slug-rewrite rule ever runs (the rewrite is guarded
 * by "RewriteCond %{REQUEST_FILENAME} !-f" / "!-d"), OR because it is
 * reserved ahead of time to avoid future confusion. Each word's TRUE reason
 * — corrected after review round 1 found the previous comment overstating
 * several of them, which the house rule treats as worse than no comment:
 *
 *   - 'index', '403', '404', '500' — a REAL .php file with that exact name
 *     exists in web/Lnks.page/public_html/ (index.php, 403.php, 404.php,
 *     500.php). The .htaccess "Clean URLs — .php extension removal" rule
 *     rewrites a request for the bare word straight to that file
 *     (`RewriteCond %{REQUEST_FILENAME}.php -f` / `RewriteRule ^(.+)$
 *     $1.php`), so it never reaches the slug-routing rule below it.
 *   - 'icons', 'img' — REAL, COMMITTED directories in
 *     web/Lnks.page/public_html/ today (not a folder the component "might
 *     grow into" — they are already there). Apache's `!-d` guard on the
 *     slug rewrite refuses to route a request for an existing directory.
 *   - 'robots', 'sitemap', 'favicon', 'manifest', 'sw', 'api', 'admin',
 *     'static', 'assets', 'js', 'css' — NOT currently blocked by anything
 *     on the server. The real static files are robots.txt, sitemap.xml,
 *     favicon.ico and manifest.json, not files literally named 'robots' or
 *     'favicon' with no extension, and 'sw' has no matching file at all
 *     (only sw.js, which the .php-removal rule does not touch). A request
 *     for lnks.page/robots today falls all the way through to the slug rule
 *     and resolves as slug "robots", exactly like any other page. These
 *     words are reserved AHEAD OF TIME — so a future static file, folder or
 *     management route with one of these names can be added without ever
 *     colliding with an existing owner's page — not because they are
 *     already unreachable.
 *
 * ⚠️ Consequence worth stating plainly: because 11 of these 17 words
 * ('robots' through 'css' above) are reserved ahead of time rather than
 * already unreachable, this function's refusal to RESOLVE one is not a
 * belt-and-braces check on an already-dead row. If a page had ever been
 * saved with one of those 11 words as its slug — which was possible before
 * this fix — this function now hides it from every viewer where it used to
 * render normally. LinksPage has not launched (the database cutover is
 * still pending — see the project handoff), so today that risk is
 * theoretical, but it is a real trade-off, not a formality, and whoever
 * turns the service on should check for exactly that before doing so.
 *
 * A leading underscore ('_uploads', '_sql', and so on) is refused
 * separately, by g2ml_linkspageIsValidSlug() itself below, rather than
 * being listed here — see that check's own comment for why.
 *
 * 🔗 Cross-reference: this exact list of 17 words is mirrored in
 * web/_functions/linkspage_manage.php's G2ML_LINKSPAGE_RESERVED_SLUGS — see
 * that constant's docblock for the save-time half of this story. The two
 * files are NOT require'd into one another as independent deployable trees
 * — Component A's admin surface and Component C's public renderer ship
 * separately — but CORRECTED after review round 1: linkspage_manage.php
 * lives in the SHARED web/_functions/ folder and IS loaded into every
 * component, this one included, via page_init.php — linkspage_manage.php's
 * OWN header says so: "only web/_functions/* is shared across all 3
 * components". This file keeps its OWN, separately-named constant
 * (G2ML_LINKSPAGE_RESOLVER_RESERVED_SLUGS, not
 * G2ML_LINKSPAGE_RESERVED_SLUGS) purely so this file keeps working
 * correctly when loaded on its own, with no page_init.php and no
 * linkspage_manage.php anywhere in the process — exactly how
 * tests/unit/linkspage_render_test.php loads it. Comparisons against it are
 * always case-INsensitive, the same way the slug REGEX just below already
 * is (see this file's header, and linkspage_manage.php's "SECURITY —
 * validation parity with the PUBLIC renderer").
 */
if (!defined('G2ML_LINKSPAGE_RESOLVER_RESERVED_SLUGS'))
{
    define('G2ML_LINKSPAGE_RESOLVER_RESERVED_SLUGS', [
        'index', '403', '404', '500', 'icons', 'img', 'robots', 'sitemap',
        'favicon', 'manifest', 'sw', 'api', 'admin', 'static', 'assets',
        'js', 'css',
    ]);
}

/**
 * Validate a LinksPage slug's shape BEFORE it ever reaches a database query.
 *
 * Deliberately restrictive: URL-safe characters only, 1–100 characters,
 * matching the UNIQUE `slug` column's VARCHAR(100) width — and (added
 * together with G2ML_LINKSPAGE_RESOLVER_RESERVED_SLUGS above) never a
 * reserved word or a leading underscore. A slug that fails this check is
 * treated as not-found without ever touching the database.
 *
 * 🔗 Leading underscore (#218 review round 1): every folder
 * web/Lnks.page/public_html/.htaccess 403-blocks under "Block Private
 * Directories" — _includes, _functions, _libraries, _uploads, _backups,
 * _sql, _schemas — starts with an underscore, and the slug charset above
 * allows a leading underscore through. Listing each blocked folder name by
 * hand would need updating here every time a new one is added there; a slug
 * cannot legitimately need a leading underscore (it is not part of any
 * normal handle or word), so refusing the whole shape is the fix that
 * cannot fail quietly if another such folder is added later without this
 * file being remembered.
 *
 * @param  string $slug
 * @return bool
 */
function g2ml_linkspageIsValidSlug(string $slug): bool
{
    if ($slug === '')
    {
        return false;
    }

    // A slug with anything but letters, digits, underscores and hyphens, or longer than 100 characters, is refused.
    if (preg_match('/^[A-Za-z0-9_-]{1,100}$/', $slug) !== 1)
    {
        return false;
    }

    // A leading underscore is refused: every blocked private folder starts with one.
    if (str_starts_with($slug, '_'))
    {
        return false;
    }

    // A reserved word is refused, whatever its capital letters.
    if (in_array(strtolower($slug), G2ML_LINKSPAGE_RESOLVER_RESERVED_SLUGS, true))
    {
        return false;
    }

    return true;
}

// ============================================================================
// 🎨 System template resolution
// ============================================================================

/**
 * The operator-configured default SYSTEM template slug, used whenever a page
 * has no templateUID, or its templateUID does not resolve to an active
 * SYSTEM template row.
 *
 * Reads the 'linkspage.default_template' setting (seeded as 'default' in
 * web/_sql/seeds/003_default_settings.sql). Falls back to the literal string
 * 'default' when settings are unavailable or the value is empty.
 *
 * @return string
 */
function g2ml_linkspageDefaultTemplateSlug(): string
{
    if (function_exists('getSetting'))
    {
        $configured = getSetting('linkspage.default_template', 'default');

        // Use the setting only when it is text with something other than blank characters in it; trim() removes those blanks from both ends.
        if (is_string($configured) && trim($configured) !== '')
        {
            return trim($configured);
        }
    }

    return 'default';
}

/**
 * Load ONE active SYSTEM template row by templateUID.
 *
 * Deliberately requires isSystem = 1 AND isActive = 1 — a page that points at
 * a non-system or deactivated template row is treated exactly like a page
 * with no template at all by the caller (g2ml_resolveLinksPage()), which then
 * falls back to the configured default system template.
 *
 * customHTML/customCSS do not exist on this table — templateHTML/templateCSS
 * here are the SYSTEM (trusted, isSystem = 1) template body, not user content.
 *
 * @param  int $templateUID
 * @return array|null
 */
function g2ml_linkspageLoadSystemTemplate(int $templateUID): ?array
{
    if (g2ml_testCopyHasDifferences('linkspage_design')) // Only a test copy that changed a design (#158).
    {
        return _g2ml_linkspageTestCopyTemplate('templateUID', (string) $templateUID); // From this copy's view.
    }

    // Read the one active system template with this number.
    $row = dbSelectOne(
        "SELECT templateUID, templateSlug, templateName, templateHTML, templateCSS
         FROM tblLinksPageTemplates
         WHERE templateUID = ? AND isSystem = 1 AND isActive = 1
         LIMIT 1",
        'i',
        [$templateUID]
    );

    // No row or a database failure: there is no such template.
    if ($row === null || $row === false)
    {
        return null;
    }

    return $row;
}

/**
 * One design as a test copy that changed designs sees it (#158).
 *
 * @param  string|null $column  Column to match, or null for the first in order.
 * @param  string      $value   Value to match, ignoring capitals as the database does.
 * @return array|null           The same columns the live queries return.
 */
function _g2ml_linkspageTestCopyTemplate(?string $column, string $value): ?array
{
    $rows = g2ml_testCopySystemTemplates(); // Overlaid, filtered and sorted.

    if ($rows === false) // The query failed.
    {
        return null; // As the live queries do.
    }

    foreach ($rows as $row) // In display order.
    {
        if ($column === null || strcasecmp((string) $row[$column], $value) === 0) // A match.
        {
            return array_intersect_key($row, array_flip(['templateUID', 'templateSlug', 'templateName', 'templateHTML', 'templateCSS'])); // Those columns.
        }
    }

    return null; // None.
}

/**
 * Load the operator-configured default SYSTEM template by slug, falling back
 * to the FIRST active system template (by sortOrder) if even the configured
 * default slug cannot be found — so a render is always possible as long as at
 * least one active system template row exists in the database.
 *
 * @return array|null
 */
function g2ml_linkspageLoadDefaultSystemTemplate(): ?array
{
    $defaultSlug = g2ml_linkspageDefaultTemplateSlug();

    if (g2ml_testCopyHasDifferences('linkspage_design')) // Only a test copy that changed a design (#158).
    {
        $chosen = _g2ml_linkspageTestCopyTemplate('templateSlug', $defaultSlug); // The configured default.

        if ($chosen === null) // Not there or switched off.
        {
            $chosen = _g2ml_linkspageTestCopyTemplate(null, ''); // The first switched-on design.
        }

        return $chosen; // May still be null.
    }

    // Look for the active system template that has the configured default name.
    $row = dbSelectOne(
        "SELECT templateUID, templateSlug, templateName, templateHTML, templateCSS
         FROM tblLinksPageTemplates
         WHERE templateSlug = ? AND isSystem = 1 AND isActive = 1
         LIMIT 1",
        's',
        [$defaultSlug]
    );

    // A row came back: use it.
    if ($row !== null && $row !== false)
    {
        return $row;
    }

    // The default name matched nothing: take the first active system template in sort order instead.
    $fallbackRows = dbSelect(
        "SELECT templateUID, templateSlug, templateName, templateHTML, templateCSS
         FROM tblLinksPageTemplates
         WHERE isSystem = 1 AND isActive = 1
         ORDER BY sortOrder ASC, templateUID ASC
         LIMIT 1"
    );

    // A database failure or no active system template at all: there is nothing to return.
    if ($fallbackRows === false || count($fallbackRows) === 0)
    {
        return null;
    }

    return $fallbackRows[0];
}

// ============================================================================
// 🔌 Operator kill-switch
// ============================================================================

/**
 * The linkspage.enabled operator kill-switch — mirrors the
 * cuercode.integration_enabled pattern used elsewhere in the codebase: when
 * off, EVERY page (by slug or by pageUID) behaves as not-found rather than
 * partially working. Shared by BOTH public resolvers below.
 *
 * @return bool
 */
function g2ml_linkspageServiceEnabled(): bool
{
    if (!function_exists('getSetting'))
    {
        return true;
    }

    // Read the switch; the service counts as on unless the setting says off.
    $serviceEnabled = getSetting('linkspage.enabled', true);

    // The setting is false, the text '0' or the number 0: the service is switched off.
    if ($serviceEnabled === false || $serviceEnabled === '0' || $serviceEnabled === 0)
    {
        return false;
    }

    return true;
}

// ============================================================================
// 🧨 Gated custom-HTML fetch (Component C.6, #49)
// ============================================================================

/**
 * Load the SANITISED customHTML/customCSS for a page — ONLY through this
 * explicitly gated function, so the codebase keeps the auditable property that
 * the public resolver's main SELECT never touches customHTML.
 *
 * The caller has already decided the org is permitted
 * (g2ml_linkspageCustomHtmlAllowedForOrg()); this function performs the
 * separate, targeted read. Returns ['customHTML' => string, 'customCSS' =>
 * string|null] or null when there is no usable custom HTML.
 *
 * @param  int $pageUID
 * @return array|null
 */
function g2ml_linkspageLoadCustomHtmlForPage(int $pageUID): ?array
{
    if ($pageUID <= 0)
    {
        return null;
    }

    // Read the stored custom HTML and CSS for this page.
    $row = dbSelectOne(
        "SELECT customHTML, customCSS FROM tblLinksPages WHERE pageUID = ? LIMIT 1",
        'i',
        [$pageUID]
    );

    // No row or a database failure: there is nothing to attach.
    if ($row === null || $row === false)
    {
        return null;
    }

    // The custom HTML is missing, is not text, or holds only blank characters: nothing usable.
    if (!isset($row['customHTML']) || !is_string($row['customHTML']) || trim($row['customHTML']) === '')
    {
        return null;
    }

    // The CSS is optional, so it stays null unless the row holds it as text.
    $customCSS = null;

    // Keep the stored CSS only when it is text.
    if (isset($row['customCSS']) && is_string($row['customCSS']))
    {
        $customCSS = $row['customCSS'];
    }

    return [
        'customHTML' => $row['customHTML'],
        'customCSS'  => $customCSS,
    ];
}

/**
 * If (and only if) the page's org is permitted to use custom HTML right now
 * (operator kill-switch on AND premium tier), attach the stored, sanitised
 * customHTML/customCSS onto the page model so the renderer (C.6) renders it
 * INSTEAD OF the system template. When not permitted, or unavailable, the
 * model is returned untouched and the system-template path (C.1) renders.
 *
 * @param  array $pageModel  A model shaped like _g2ml_linkspageBuildPublicModelFromRow()'s return.
 * @return array  The same model, possibly with page.customHTML/page.customCSS added.
 */
function _g2ml_linkspageMaybeAttachCustomHtml(array $pageModel): array
{
    // The page entry of the model; an empty list when the model has none.
    if (isset($pageModel['page'])) // The model has a page entry.
    {
        $page = $pageModel['page']; // Use it.
    }
    else // No page entry, or it is null.
    {
        $page = []; // Start from an empty list.
    }

    // A page entry that is not a list of values cannot be used, so the model is left as it is.
    if (!is_array($page))
    {
        return $pageModel;
    }

    // The gate lives in web/_functions/html_sanitiser.php (loaded application-
    // wide via page_init.php). Guarded so this file stays require-able in
    // isolation (unit tests) — with the gate absent, custom HTML is simply
    // never attached (safe default).
    if (!function_exists('g2ml_linkspageCustomHtmlAllowedForOrg'))
    {
        return $pageModel;
    }

    // The organisation's handle stays null unless the page has one as text.
    $orgHandle = null;

    // Take the handle only when it is text.
    if (isset($page['orgHandle']) && is_string($page['orgHandle']))
    {
        $orgHandle = $page['orgHandle'];
    }

    // An organisation that is not allowed custom HTML keeps the system template.
    if (!g2ml_linkspageCustomHtmlAllowedForOrg($orgHandle))
    {
        return $pageModel;
    }

    // The page number is 0 unless the page entry has one.
    $pageUID = 0;

    // The page entry has a number: use it as a whole number.
    if (isset($page['pageUID']))
    {
        $pageUID = (int) $page['pageUID'];
    }

    // Read the stored custom HTML and CSS for this page.
    $custom = g2ml_linkspageLoadCustomHtmlForPage($pageUID);

    // Nothing usable is stored: leave the model as it is.
    if ($custom === null)
    {
        return $pageModel;
    }

    // Put the custom HTML and CSS on the page entry, then put the entry back in the model.
    $page['customHTML']    = $custom['customHTML'];
    $page['customCSS']     = $custom['customCSS'];
    $pageModel['page']     = $page;

    return $pageModel;
}

// ============================================================================
// 🧱 Shared public-model builder (template + items) — internal
// ============================================================================

/**
 * Resolve the template + items for an ALREADY-fetched, ALREADY publicly
 * visible (isPublished = 1 AND isActive = 1) tblLinksPages row, and shape the
 * complete page model g2ml_renderLinksPage() expects.
 *
 * Shared by g2ml_resolveLinksPage() (by slug) and g2ml_resolveLinksPageByUID()
 * (by pageUID, #46) so the template-resolution and items-lookup logic is
 * written exactly once. This function does NOT itself enforce the
 * isPublished/isActive filter — both callers already applied it in their own
 * tblLinksPages SELECT before calling this.
 *
 * @param  array $pageRow  A row shaped like g2ml_resolveLinksPage()'s own
 *                          SELECT (pageUID, userUID, orgHandle, slug,
 *                          pageTitle, pageDescription, avatarPath, templateUID,
 *                          themeColour, backgroundColour, fontFamily,
 *                          showSocialIcons, socialLinks).
 * @return array|null    ['page' => array, 'template' => array, 'items' => array],
 *                        or null when no usable active SYSTEM template exists
 *                        at all (a misconfigured install).
 */
function _g2ml_linkspageBuildPublicModelFromRow(array $pageRow): ?array
{
    $templateRow = null;

    // isset() already excludes null, so a separate !== null check is redundant.
    if (isset($pageRow['templateUID']))
    {
        $templateRow = g2ml_linkspageLoadSystemTemplate((int) $pageRow['templateUID']);
    }

    // The page's own template did not load, or it has none: use the configured default.
    if ($templateRow === null)
    {
        $templateRow = g2ml_linkspageLoadDefaultSystemTemplate();
    }

    if ($templateRow === null)
    {
        // No usable system template exists at all (a misconfigured install
        // with an empty/deactivated tblLinksPageTemplates) — the page cannot
        // be rendered safely, so treat it as not-found rather than emitting
        // a broken/empty page.
        if (isset($pageRow['pageUID'])) // The row has a page number.
        {
            $logPageUID = (string) $pageRow['pageUID']; // Name it in the log line.
        }
        else // No page number on the row, or it is null.
        {
            $logPageUID = '?'; // Show a question mark instead.
        }
        g2ml_serverLog('[Go2My.Link] ERROR: _g2ml_linkspageBuildPublicModelFromRow — no active system template available for pageUID: ' . $logPageUID); // Log the failure.
        return null;
    }

    // Read the page's active links in display order.
    $itemRows = dbSelect(
        "SELECT itemUID, itemTitle, itemURL, itemDescription, itemIcon, faviconCacheURL, requiresAgeGate
         FROM tblLinksPageItems
         WHERE pageUID = ? AND isActive = 1
         ORDER BY sortOrder ASC, itemUID ASC",
        'i',
        [(int) $pageRow['pageUID']]
    );

    // A database failure is treated as a page with no links.
    if ($itemRows === false)
    {
        $itemRows = [];
    }

    // Put the page, its template and its links together as the model the renderer expects.
    $model = [
        'page'     => $pageRow,
        'template' => $templateRow,
        'items'    => $itemRows,
    ];

    // 🧨 C.6 (#49): attach permitted custom HTML/CSS (kill-switch + premium
    // gated). A no-op for the overwhelming majority of pages (feature off by
    // default), so the system-template path stays the norm.
    return _g2ml_linkspageMaybeAttachCustomHtml($model);
}

// ============================================================================
// 📋 Main resolver — by slug (public lnks.page/<slug>)
// ============================================================================

/**
 * Resolve a public lnks.page/<slug> request into a structured page model.
 *
 * @param  string $slug  The ALREADY shape-validated slug — see
 *                        g2ml_linkspageIsValidSlug(). Callers should reject an
 *                        invalid shape before ever calling this function.
 * @return array|null    ['page' => array, 'template' => array, 'items' => array],
 *                        or null when the slug does not resolve to a publicly
 *                        visible page (missing, unpublished, inactive, or the
 *                        service is administratively disabled).
 */
function g2ml_resolveLinksPage(string $slug): ?array
{
    if ($slug === '')
    {
        return null;
    }

    // A switched-off service answers as not found.
    if (!g2ml_linkspageServiceEnabled())
    {
        return null;
    }

    // 🔒 customHTML / customCSS are deliberately NEVER selected — see the file
    // header. Only the columns the renderer actually needs are read.
    $pageRow = dbSelectOne(
        "SELECT pageUID, userUID, orgHandle, slug, pageTitle, pageDescription, avatarPath,
                templateUID, themeColour, backgroundColour, fontFamily, showSocialIcons, socialLinks
         FROM tblLinksPages
         WHERE slug = ? AND isPublished = 1 AND isActive = 1
         LIMIT 1",
        's',
        [$slug]
    );

    // No row or a database failure: the page is not found.
    if ($pageRow === null || $pageRow === false)
    {
        return null;
    }

    return _g2ml_linkspageBuildPublicModelFromRow($pageRow);
}

// ============================================================================
// 📋 Second public resolver — by pageUID (C.4, #46 — custom-domain fallback)
// ============================================================================

/**
 * Resolve a page model BY pageUID, for the custom-domain LinksPage fallback
 * (web/G2My.Link/_functions/linkspage_fallback.php, Component B). The
 * pageUID comes from tblOrgShortDomains.linksPageUID — a value only ever
 * written by setShortDomainLinksPage() (web/_functions/org.php), which itself
 * re-verifies the page belongs to the requesting org AND is published at
 * write time. This function independently re-applies the SAME
 * `isPublished = 1 AND isActive = 1` filter g2ml_resolveLinksPage() uses
 * regardless — defence-in-depth against a page being unpublished (or
 * deactivated) AFTER it was designated, which must instantly stop it from
 * being rendered here even though the domain's designation row still points
 * at it.
 *
 * 🔒 This is a PUBLIC, org-agnostic read — it deliberately does NOT check
 * which org owns the page. That is safe ONLY because the caller already
 * restricts pageUID to one drawn from a specific tblOrgShortDomains row (a
 * value nothing here lets a visitor supply directly) — this function itself
 * performs no ownership check beyond isPublished/isActive, exactly mirroring
 * how g2ml_resolveLinksPage() is like public "by slug" reads.
 *
 * @param  int $pageUID
 * @return array|null    ['page' => array, 'template' => array, 'items' => array],
 *                        or null when the pageUID does not resolve to a
 *                        publicly visible page (missing, unpublished,
 *                        inactive, or the service is administratively
 *                        disabled).
 */
function g2ml_resolveLinksPageByUID(int $pageUID): ?array
{
    if ($pageUID <= 0)
    {
        return null;
    }

    // A switched-off service answers as not found.
    if (!g2ml_linkspageServiceEnabled())
    {
        return null;
    }

    // 🔒 customHTML / customCSS are deliberately NEVER selected — see the file
    // header. Same column set as g2ml_resolveLinksPage()'s own SELECT.
    $pageRow = dbSelectOne(
        "SELECT pageUID, userUID, orgHandle, slug, pageTitle, pageDescription, avatarPath,
                templateUID, themeColour, backgroundColour, fontFamily, showSocialIcons, socialLinks
         FROM tblLinksPages
         WHERE pageUID = ? AND isPublished = 1 AND isActive = 1
         LIMIT 1",
        'i',
        [$pageUID]
    );

    // No row or a database failure: the page is not found.
    if ($pageRow === null || $pageRow === false)
    {
        return null;
    }

    return _g2ml_linkspageBuildPublicModelFromRow($pageRow);
}

// ============================================================================
// 👁️ Owner-only page preview model (Component C.3, #47)
// ============================================================================

/**
 * Build a render-ready page model for an OWNER PREVIEW of a page that has
 * ALREADY been fetched and verified as belonging to the acting user —
 * including an UNPUBLISHED draft, which g2ml_resolveLinksPage() above would
 * never return (its `isPublished = 1` filter is deliberately never touched
 * or bypassed by this function).
 *
 * 🔒 This function does NOT query tblLinksPages or tblLinksPageItems at all —
 * it trusts $pageRow/$itemRows completely. The caller MUST have obtained
 * both via an ownership-scoped lookup (web/_functions/linkspage_manage.php's
 * g2ml_linkspageManageGetPageForOwner() / g2ml_linkspageManageListItemsForPage(),
 * both of which bind `userUID = ?` in SQL — a pageUID belonging to another
 * user returns null/empty from those, identically to a pageUID that does not
 * exist). Passing an un-verified $pageRow here would be an IDOR bug in the
 * CALLER, not something this function can detect or prevent.
 *
 * Template resolution mirrors g2ml_resolveLinksPage() exactly — the same
 * templateUID -> g2ml_linkspageLoadSystemTemplate() -> (on miss)
 * g2ml_linkspageLoadDefaultSystemTemplate() fallback chain, so an owner's
 * preview always matches what the public page would actually show once
 * published, using the identical SYSTEM (isSystem = 1) template resolution —
 * REUSED here, not reimplemented.
 *
 * @param  array $pageRow   An ownership-verified row shaped like
 *                           g2ml_linkspageManageGetPageForOwner()'s return
 *                           (pageUID, pageTitle, pageDescription, avatarPath,
 *                           templateUID, themeColour, backgroundColour,
 *                           fontFamily, showSocialIcons, socialLinks, ...).
 *                           customHTML/customCSS are irrelevant even if
 *                           present — g2ml_renderLinksPage() never reads them.
 * @param  array $itemRows  Rows shaped like
 *                           g2ml_linkspageManageListItemsForPage()'s return.
 * @return array|null  ['page' => array, 'template' => array, 'items' => array]
 *                      ready for g2ml_renderLinksPage(), or null when no
 *                      usable active SYSTEM template exists at all (a
 *                      misconfigured install — mirrors g2ml_resolveLinksPage()'s
 *                      own "cannot render safely" outcome).
 */
function g2ml_linkspageBuildOwnerPreviewModel(array $pageRow, array $itemRows): ?array
{
    $templateRow = null;

    // isset() already excludes null, so a separate !== null check is redundant.
    if (isset($pageRow['templateUID']) && $pageRow['templateUID'] !== '')
    {
        $templateRow = g2ml_linkspageLoadSystemTemplate((int) $pageRow['templateUID']);
    }

    // The page's own template did not load, or it has none: use the configured default.
    if ($templateRow === null)
    {
        $templateRow = g2ml_linkspageLoadDefaultSystemTemplate();
    }

    // Not even a default template exists: the preview cannot be built.
    if ($templateRow === null)
    {
        if (isset($pageRow['pageUID'])) // The row has a page number.
        {
            $logPageUID = (string) $pageRow['pageUID']; // Name it in the log line.
        }
        else // No page number on the row, or it is null.
        {
            $logPageUID = '?'; // Show a question mark instead.
        }
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_linkspageBuildOwnerPreviewModel — no active system template available for pageUID: ' . $logPageUID); // Log the failure.
        return null;
    }

    // 🧨 C.6 (#49): the preview must show EXACTLY what a visitor would see. If
    // the org is NOT (or no longer) permitted to use custom HTML (kill-switch
    // off, or a downgraded tier), strip any stored customHTML/customCSS from
    // the preview model so it falls back to the system template — identical to
    // what the PUBLIC resolver would do. Only keep custom HTML when permitted.
    $customAllowed = false;

    // The permission check exists only when the sanitiser file has been loaded; without it custom HTML is not allowed.
    if (function_exists('g2ml_linkspageCustomHtmlAllowedForOrg'))
    {
        $previewOrgHandle = null;

        // The organisation's handle counts only when it is text.
        if (isset($pageRow['orgHandle']) && is_string($pageRow['orgHandle']))
        {
            $previewOrgHandle = $pageRow['orgHandle'];
        }

        // Ask whether this organisation may use custom HTML.
        $customAllowed = g2ml_linkspageCustomHtmlAllowedForOrg($previewOrgHandle);
    }

    // Not allowed: remove any stored custom HTML and CSS so the preview matches the public page.
    if ($customAllowed !== true)
    {
        unset($pageRow['customHTML']);
        unset($pageRow['customCSS']);
    }

    return [
        'page'     => $pageRow,
        'template' => $templateRow,
        'items'    => $itemRows,
    ];
}

// ============================================================================
// 🔞 Whole-page age-gate detector (Component C.5, #50)
// ============================================================================

/**
 * Determine whether ANY item on an already-resolved page model is flagged
 * requiresAgeGate = 1.
 *
 * 🔒 WHOLE-PAGE GATING CHOICE (documented per the task's "your call" note):
 * if a page has AT LEAST ONE gated item, the ENTIRE page is gated behind the
 * good-faith interstitial (web/Lnks.page/_functions/linkspage_renderer.php's
 * g2ml_linkspageRenderAgeGateInterstitial()) rather than attempting a
 * per-item reveal. A per-item reveal would need JavaScript to intercept a
 * click and swap in the real href afterwards — this component's CSP
 * (script-src 'self', no inline/external scripts — see
 * web/Lnks.page/public_html/.htaccess) forbids that outright, and the task
 * explicitly requires the flow to work with NO JavaScript. Gating the whole
 * page is the simplest mechanism that satisfies "gated item hrefs are never
 * emitted before confirmation" without any script at all — see
 * g2ml_linkspageApplyAgeGate() (linkspage_public.php) for where this is used.
 *
 * @param  array $items  The page model's 'items' array (already isActive = 1
 *                        filtered by the resolver above).
 * @return bool
 */
function g2ml_linkspageHasAgeGatedItems(array $items): bool
{
    foreach ($items as $item)
    {
        if (!is_array($item))
        {
            continue;
        }

        // A link flagged as age-gated means the whole page is gated.
        if (isset($item['requiresAgeGate']) && (int) $item['requiresAgeGate'] === 1)
        {
            return true;
        }
    }

    return false;
}
