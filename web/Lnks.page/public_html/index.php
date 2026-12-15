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
 * 📋 Go2My.Link — LinksPage Entry Point (Component C)
 * ============================================================================
 *
 * Entry point for lnks.page — the LinkTree-like link listing service.
 * Routes requests via ?slug= (set by .htaccess) to render user/organisation
 * LinksPages.
 *
 * Flow:
 *   1. Bootstrap (auth_creds, component constants, page_init).
 *   2. Load the LinksPage resolver, renderer and shared visitor steps
 *      (web/Lnks.page/_functions/).
 *   3. No slug — show the (self-contained) home page.
 *   4. A slug is present:
 *      a. Validate its charset/length BEFORE ever touching the database
 *         (g2ml_linkspageIsValidSlug()).
 *      b. Resolve it (g2ml_resolveLinksPage()) — published + active page,
 *         its SYSTEM template, and its active items, ordered by sortOrder.
 *      c. Not found / unpublished / malformed → branded 404 (404.php),
 *         never a raw stack trace.
 *      d. Age gate (C.5, #50): if ANY active item on the page is flagged
 *         requiresAgeGate = 1, the WHOLE page is gated behind a good-faith
 *         interstitial until a valid signed g2ml_agegate cookie is present —
 *         see g2ml_linkspageApplyAgeGate() (linkspage_public.php), which the
 *         custom-domain route calls too (#229). A same-origin,
 *         CSRF-protected POST confirms and redirects back (Post/Redirect/Get).
 *      e. Found (and not gated, or already confirmed) → render
 *         (g2ml_renderLinksPage()) and emit the HTML.
 *
 * 🔒 SECURITY: customHTML/customCSS (Component C.6, #49) are consumed ONLY
 *    through the resolver's GATED path (operator kill-switch + premium
 *    hasCustomHTML entitlement), sanitised on input AND output, and — see
 *    Step 9.5 — served under a strict `script-src 'none'` CSP. A page with no
 *    permitted custom HTML falls back to the escaped SYSTEM-template render
 *    unchanged. See web/_functions/adult_content.php for the age-gate cookie's
 *    signing/verification and the "no DOB, ever" privacy posture.
 *
 * @package    Go2My.Link
 * @subpackage ComponentC
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.5.0
 * @since      Phase 2 (renderer built Phase 8 / #45; age gate v1.2.0 / #50)
 * ============================================================================
 */

// Show no PHP errors on screen, even if this file stops before the application
// has started. A signed-in global administrator gets them back later (#319).
if (function_exists('ini_set'))
{
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}

// Do not name the PHP version in the response headers either.
if (function_exists('header_remove'))
{
    header_remove('X-Powered-By');
}

// ============================================================================
// 📦 Step 1: Load Component Auth Credentials
// ============================================================================

// The path of this component's own credentials file.
$componentAuthPath = dirname(__DIR__)
    . DIRECTORY_SEPARATOR . '.auth'
    . DIRECTORY_SEPARATOR . 'auth_creds.php';

if (file_exists($componentAuthPath))
{
    require_once $componentAuthPath;
}
else
{
    // Plain error_log(): the application is not loaded yet, and the line holds no personal data (#347).
    error_log('[Go2My.Link] CRITICAL: Component C auth_creds.php not found at: ' . $componentAuthPath);
}

// ============================================================================
// 🏷️ Step 2: Define Component Constants
// ============================================================================

// Name this component: C, LinksPage, on lnks.page.
define('G2ML_COMPONENT',        'C');
define('G2ML_COMPONENT_NAME',   'LinksPage');
define('G2ML_COMPONENT_DOMAIN', 'lnks.page');

// Define G2ML_ROOT before page_init.php (web/ directory)
define('G2ML_ROOT', dirname(__DIR__, 2));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

// ============================================================================
// 🚀 Step 3: Bootstrap the Application
// ============================================================================

require_once G2ML_ROOT
    . DIRECTORY_SEPARATOR . '_includes'
    . DIRECTORY_SEPARATOR . 'page_init.php';

// ============================================================================
// 🧯 Step 3b: Apache ErrorDocument Dispatch (#114)
// ============================================================================
// Some errors (e.g. a Require-denied 403 on a blocked directory such as
// .auth/, or a PHP fatal 500 with no output) are generated by Apache itself
// and never reach the slug resolver below — no request runs through this
// file first. The ErrorDocument directives in .htaccess route those straight
// back here via ?http_error=, so G2ML_COMPONENT and page_init.php (above) are
// already in place before the branded pages' Direct Access Guard runs.
// Whitelisted to a fixed set of codes only; anything else (including normal
// ?slug= requests) falls straight through to Step 4 below untouched.
// ============================================================================

// The error code the web server passed on, if there is one.
if (isset($_GET['http_error'])) // An error code is in the address.
{
    $httpErrorCode = $_GET['http_error']; // Use it.
}
else // None, or null.
{
    $httpErrorCode = ''; // Treat it as no error code.
}

// Only the three known error codes are served here; anything else carries on below.
if ($httpErrorCode === '403' || $httpErrorCode === '404' || $httpErrorCode === '500')
{
    if ($httpErrorCode === '403')
    {
        http_response_code(403);
        require __DIR__ . DIRECTORY_SEPARATOR . '403.php';
    }
    elseif ($httpErrorCode === '500')
    {
        http_response_code(500);
        require __DIR__ . DIRECTORY_SEPARATOR . '500.php';
    }
    else
    {
        http_response_code(404);
        require __DIR__ . DIRECTORY_SEPARATOR . '404.php';
    }

    // Stop here: the branded error page is the whole answer.
    exit;
}

// ============================================================================
// 📦 Step 4: Load Component C Function Files
// ============================================================================

// The folder that holds this component's own function files.
$componentFunctionsDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions';

// The colours that follow the visitor's device (#354, D-079).
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'device_display.php'; // Shared rules.

require_once $componentFunctionsDir
    . DIRECTORY_SEPARATOR . 'linkspage_resolver.php';

require_once $componentFunctionsDir
    . DIRECTORY_SEPARATOR . 'linkspage_renderer.php';

require_once $componentFunctionsDir
    . DIRECTORY_SEPARATOR . 'linkspage_public.php';

// ============================================================================
// 📋 Step 5: Read & Trim the Slug
// ============================================================================

// The page name from the address, taken as empty text when there is none.
if (isset($_GET['slug'])) // A name is in the address.
{
    $slug = $_GET['slug']; // Use it.
}
else // None, or null.
{
    $slug = ''; // Treat it as no name.
}

// A list in the address instead of text is treated as no name.
if (!is_string($slug))
{
    $slug = '';
}

// A slash on the end is not part of the name: lnks.page/yourname/ shows the
// same page as lnks.page/yourname (#290).
$slug = rtrim(trim($slug), '/');

// ============================================================================
// 🏠 Step 6: No Slug — Self-Contained Home Page
// ============================================================================
// Says what Lnks.Page does and where to make a page (#320, D-012). Every
// statement on it must be true of the code: if the dashboard or the public
// renderer changes, change these words with it. The words are in seed
// web/_sql/seeds/075_linkspage_announcement_translations.sql.
//
// Deliberately self-contained (no external CDN scripts/stylesheets, and no
// script at all) so it renders correctly under this component's strict
// Content-Security-Policy (see web/Lnks.page/public_html/.htaccess). With no
// script there is no theme switch: dark mode follows the visitor's device.
// ============================================================================

// With no name, show the Lnks.Page home page below and stop.
if ($slug === '')
{
    $lpHeading = g2ml_linkspageTranslate(
        'linkspage.home.heading',
        'Lnks.Page'
    );
    $lpPageTitle = g2ml_linkspageTranslate(
        'linkspage.home.page_title',
        'Lnks.Page — one page for all your links'
    );
    $lpDescription = g2ml_linkspageTranslate(
        'linkspage.home.meta_description',
        'Make one page that lists all your links, in a ready-made design. Included with a free Go2My.Link account.'
    );
    $lpSubtitle = g2ml_linkspageTranslate(
        'linkspage.home.subtitle',
        'One page for all your links'
    );
    $lpIntro = g2ml_linkspageTranslate(
        'linkspage.home.intro',
        'Lnks.Page gives you one web address that lists your links. Share it in a social media profile, an email signature or on printed material.'
    );
    $lpFeaturesHeading = g2ml_linkspageTranslate(
        'linkspage.home.features_heading',
        'What you can do'
    );
    $lpFeatureAddress = g2ml_linkspageTranslate(
        'linkspage.home.feature_address',
        'Choose your own ending for the address, such as lnks.page/yourname, if nobody else has taken it.'
    );
    $lpFeatureLinks = g2ml_linkspageTranslate(
        'linkspage.home.feature_links',
        'Add your Go2My.Link short links or any other web address, and change their order or hide them later.'
    );
    $lpFeatureDesigns = g2ml_linkspageTranslate(
        'linkspage.home.feature_designs',
        'Pick one of five ready-made designs and the font you like.'
    );
    $lpFeatureProfile = g2ml_linkspageTranslate(
        'linkspage.home.feature_profile',
        'Add a title, a short description, a picture that is already online, and links to your social media profiles.'
    );
    $lpFeaturePublish = g2ml_linkspageTranslate(
        'linkspage.home.feature_publish',
        'Preview your page, and publish or unpublish it whenever you like.'
    );
    $lpFeatureAgeGate = g2ml_linkspageTranslate(
        'linkspage.home.feature_age_gate',
        'Mark a link as adult content, and visitors must confirm they are 18 or older before they see the page.'
    );
    $lpStartHeading = g2ml_linkspageTranslate(
        'linkspage.home.start_heading',
        'Make your page'
    );
    $lpStartText = g2ml_linkspageTranslate(
        'linkspage.home.start_text',
        'Lnks.Page is part of Go2My.Link. Create a free account, then open LinksPage in your dashboard.'
    );
    $lpRegisterLabel = g2ml_linkspageTranslate(
        'linkspage.home.register',
        'Create a free account'
    );
    $lpDashboardLabel = g2ml_linkspageTranslate(
        'linkspage.home.dashboard',
        'Already have an account? Open your dashboard'
    );
    $lpAboutLabel = g2ml_linkspageTranslate(
        'linkspage.home.about_link',
        'Visit Go2My.Link'
    );

    // The page's language comes from the locale function when it is loaded; otherwise British English is used.
    $lpLocale = 'en-GB';

    if (function_exists('getLocale'))
    {
        $lpLocale = getLocale();
    }
    ?>
    <!DOCTYPE html>
    <html lang="<?php echo g2ml_linkspageEscape($lpLocale); ?>">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <meta name="robots" content="index, follow">
        <meta name="color-scheme" content="light dark">
        <title><?php echo g2ml_linkspageEscape($lpPageTitle); ?></title>
        <meta name="description" content="<?php echo g2ml_linkspageEscape($lpDescription); ?>">
        <link rel="canonical" href="https://lnks.page/">
        <meta property="og:type" content="website">
        <meta property="og:title" content="<?php echo g2ml_linkspageEscape($lpPageTitle); ?>">
        <meta property="og:description" content="<?php echo g2ml_linkspageEscape($lpDescription); ?>">
        <meta property="og:url" content="https://lnks.page/">
        <meta property="og:site_name" content="<?php echo g2ml_linkspageEscape($lpHeading); ?>">
        <meta property="og:image" content="https://go2my.link/img/og-image.png">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta property="og:image:alt" content="Go2My.Link">
        <meta name="twitter:card" content="summary_large_image">
        <link rel="icon" type="image/x-icon" href="/favicon.ico">
        <link rel="icon" type="image/png" href="/favicon.png">
        <link rel="manifest" href="/manifest.json">
        <style>
<?php echo g2ml_devicePlatformPageCSS(); // Light, dark, contrast, movement and forced colours (D-079). ?>

            body {
                margin: 0;
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                background: var(--g2ml-lp-background);
                color: var(--g2ml-lp-text);
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                line-height: 1.5;
                overflow-wrap: anywhere;
            }
            .lp-home-container {
                box-sizing: border-box;
                width: 100%;
                max-width: 600px;
                padding: 2rem 1.25rem;
                text-align: center;
            }
            .lp-home-title {
                font-size: 2rem;
                font-weight: 800;
                margin: 0 0 0.25rem;
            }
            .lp-home-subtitle {
                font-size: 1.15rem;
                font-weight: 600;
                color: var(--g2ml-lp-text);
                margin: 0 0 1rem;
            }
            .lp-home-heading {
                font-size: 1.25rem;
                margin: 2rem 0 0.75rem;
            }
            .lp-home-message {
                color: var(--g2ml-lp-muted);
                margin: 0 0 1rem;
            }
            .lp-home-features {
                color: var(--g2ml-lp-muted);
                margin: 0;
                padding-left: 1.25rem;
                text-align: left;
            }
            .lp-home-features li {
                margin-bottom: 0.5rem;
            }
            .lp-home-cta {
                display: inline-block;
                padding: 0.65rem 1.5rem;
                /* The shared colours keep at least 4.5:1, also under the pointer. */
                background: var(--g2ml-lp-button);
                color: var(--g2ml-lp-button-text);
                text-decoration: none;
                border-radius: 8px;
                font-weight: 600;
            }
            .lp-home-cta:hover,
            .lp-home-cta:focus {
                background: var(--g2ml-lp-button-hover);
            }
            .lp-home-link {
                color: var(--g2ml-lp-link);
            }
        </style>
    </head>
    <body>
        <main class="lp-home-container">
            <h1 class="lp-home-title"><?php echo g2ml_linkspageEscape($lpHeading); // The heading, escaped for HTML. ?></h1>
            <p class="lp-home-subtitle"><?php echo g2ml_linkspageEscape($lpSubtitle); ?></p>
            <p class="lp-home-message"><?php echo g2ml_linkspageEscape($lpIntro); ?></p>

            <section aria-labelledby="lp-home-features-heading">
                <h2 class="lp-home-heading" id="lp-home-features-heading"><?php echo g2ml_linkspageEscape($lpFeaturesHeading); // The heading, escaped for HTML. ?></h2>
                <ul class="lp-home-features">
                    <li><?php echo g2ml_linkspageEscape($lpFeatureAddress); ?></li>
                    <li><?php echo g2ml_linkspageEscape($lpFeatureLinks); ?></li>
                    <li><?php echo g2ml_linkspageEscape($lpFeatureDesigns); ?></li>
                    <li><?php echo g2ml_linkspageEscape($lpFeatureProfile); ?></li>
                    <li><?php echo g2ml_linkspageEscape($lpFeaturePublish); ?></li>
                    <li><?php echo g2ml_linkspageEscape($lpFeatureAgeGate); ?></li>
                </ul>
            </section>

            <section aria-labelledby="lp-home-start-heading">
                <h2 class="lp-home-heading" id="lp-home-start-heading"><?php echo g2ml_linkspageEscape($lpStartHeading); // The heading, escaped for HTML. ?></h2>
                <p class="lp-home-message"><?php echo g2ml_linkspageEscape($lpStartText); ?></p>
                <p><a class="lp-home-cta" href="<?php echo g2ml_currentSiteURL('main', '/register'); ?>"><?php echo g2ml_linkspageEscape($lpRegisterLabel); ?></a></p>
                <p><a class="lp-home-link" href="<?php echo g2ml_currentSiteURL('admin', '/linkspage'); ?>"><?php echo g2ml_linkspageEscape($lpDashboardLabel); ?></a></p>
                <p><a class="lp-home-link" href="<?php echo g2ml_currentSiteURL('main', '/'); ?>"><?php echo g2ml_linkspageEscape($lpAboutLabel); ?></a></p>
            </section>
        </main>
    </body>
    </html>
    <?php
    exit;
}

// ============================================================================
// 🔤 Step 7: Validate the Slug Shape BEFORE Touching the Database
// ============================================================================

// A name of the wrong shape is logged and answered as not found, without any database lookup.
if (!g2ml_linkspageIsValidSlug($slug))
{
    logActivity('linkspage_view', 'invalid_slug', 404, [
        'logData' => ['slug' => $slug],
    ]);

    // Answer 404 with the branded page and stop.
    http_response_code(404);
    require __DIR__ . DIRECTORY_SEPARATOR . '404.php';
    exit;
}

// ============================================================================
// 📞 Step 8: Resolve the Slug
// ============================================================================

// Look the page up by its name.
$pageModel = g2ml_resolveLinksPage($slug);

// No visible page was found (none exists, the lookup failed or the service is off): log it and answer not found.
if ($pageModel === null)
{
    logActivity('linkspage_view', 'not_found', 404, [
        'logData' => ['slug' => $slug],
    ]);

    // Answer 404 with the branded page and stop.
    http_response_code(404);
    require __DIR__ . DIRECTORY_SEPARATOR . '404.php';
    exit;
}

// ============================================================================
// 🔞 Step 8.5: Age Verification Gate (Component C.5, #50)
// ============================================================================
// The step itself is in _functions/linkspage_public.php, shared with the
// custom-domain route so that both addresses behave the same (#229). Anything
// other than 'open' means the answer to this request has already been sent.
// ============================================================================

// The request method, taken as GET when the web server did not report one.
if (isset($_SERVER['REQUEST_METHOD'])) // The web server reported a method.
{
    $g2mlRequestMethod = $_SERVER['REQUEST_METHOD']; // Use it.
}
else // Not reported, or null.
{
    $g2mlRequestMethod = 'GET'; // Treat it as a plain page request.
}

// Run the age check; anything it answers itself is already sent.
$ageGateOutcome = g2ml_linkspageApplyAgeGate(
    $pageModel,
    $slug,
    '/' . rawurlencode($slug),
    $g2mlRequestMethod // The request method worked out just above.
);

// Anything other than 'open' means the age check has already answered: stop.
if ($ageGateOutcome !== 'open')
{
    exit;
}

// ============================================================================
// ✅ Step 9: Render the Resolved Page
// ============================================================================

// The organisation handle for the log stays null unless the page has one as text.
$pageOrgHandle = null;

// Take it only when it is text.
if (isset($pageModel['page']['orgHandle']) && is_string($pageModel['page']['orgHandle']))
{
    $pageOrgHandle = $pageModel['page']['orgHandle'];
}

// The page's number for the log stays null unless the page has one.
if (isset($pageModel['page']['pageUID'])) // The page entry has a number.
{
    $pageLogUID = $pageModel['page']['pageUID']; // Use it.
}
else // No number, or it is null.
{
    $pageLogUID = null; // Log null.
}

// Log the successful view.
logActivity('linkspage_view', 'success', 200, [
    'orgHandle' => $pageOrgHandle,
    'logData'   => [
        'slug'    => $slug,
        'pageUID' => $pageLogUID, // The page's number, or null.
    ],
]);

// ============================================================================
// 🧨 Step 9.5: Strict CSP backstop for a custom-HTML page (Component C.6, #49)
// ============================================================================
// When this page renders owner-supplied custom HTML (the resolver only puts it
// in the model when the kill-switch is on AND the org's tier permits it), serve
// it under a strict per-response Content-Security-Policy whose `script-src
// 'none'` guarantees NO inline/external script and NO inline event handler can
// execute even if a payload slipped past the DOM allowlist sanitiser. This is
// set from PHP so it AUTHORITATIVELY overrides the component's baseline .htaccess
// policy for this response only (the .htaccess CSP uses `Header setifempty`, so
// a PHP-set header wins) — no other page is weakened.
if (function_exists('g2ml_linkspageModelUsesCustomHTML')
    && function_exists('g2ml_linkspageCustomHtmlCSP')
    && g2ml_linkspageModelUsesCustomHTML($pageModel))
{
    header('Content-Security-Policy: ' . g2ml_linkspageCustomHtmlCSP());
    header('X-Content-Type-Options: nosniff');
}

// nosemgrep: g2ml-request-echoed-unescaped -- the page builder escapes text and checks every link
echo g2ml_renderLinksPage($pageModel);
exit;
