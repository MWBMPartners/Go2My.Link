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
 * 🔗 Go2My.Link — Links to Main-Site Pages
 * ============================================================================
 *
 * The shared page layout (web/_includes/nav.php and footer.php) is used by
 * the main site (go2my.link) and by the dashboard (admin.go2my.link). Pages
 * such as /about, /pricing, /login and /legal/terms exist only on the main
 * site, so a plain "/about" link works there but gives a "page not found"
 * on the dashboard.
 *
 * It also holds the one list of our sites' addresses for each copy, so that
 * the alpha, beta and release-candidate copies link to and e-mail their own
 * addresses instead of the live ones (#294).
 *
 * g2ml_mainSiteURLForComponent() decides what a link to one of those pages
 * should look like. It is kept in its own small file, taking the component
 * as a plain argument, so that the unit tests can run it without loading
 * page_init.php (which needs a database and a session).
 * g2ml_mainSiteURL() in page_init.php is the one the layout files call. It
 * adds the current component and passes the rest on.
 *
 * Dependencies: none.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      v1.2.0 — Dashboard fixes (#279)
 * ============================================================================
 */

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

/**
 * Build a link to a page that lives only on the main site (go2my.link).
 *
 * On the main site (component 'A') the path is returned unchanged, so the
 * link stays relative. On any other component the path is joined to the main
 * site's address, because that component does not have the page. Only the
 * main site and the dashboard use the shared layout today, so in practice
 * this means the dashboard.
 *
 * @param  string $path       Where the page lives on the main site. Must
 *                            start with a slash, for example '/about'.
 * @param  string $component  Component code: 'A', 'B', 'C' or 'Admin'.
 * @return string
 */
function g2ml_mainSiteURLForComponent(string $path, string $component, string $environment = 'production'): string
{
    if ($component === 'A')
    {
        return $path;
    }

    return g2ml_siteBaseURL('main', $environment) . $path;
}

/**
 * PURE — the address of one of our own sites on the copy that is running.
 *
 * The live site and the test copies have their own addresses: a test copy puts
 * its name in front (alpha.go2my.link, alpha.admin.go2my.link,
 * alpha.lnks.page; see docs/DEPLOYMENT.md). Anything that is not alpha, beta
 * or rc, local addresses included, gets the live address.
 *
 * The short-link domain is deliberately not offered here: a short link is the
 * same stored link on every copy, so it keeps the address it was made with.
 *
 * @param  string $site         'main', 'admin' (the dashboard) or 'linkspage'.
 * @param  string $environment  'production', 'alpha', 'beta', 'rc' or 'local'.
 * @return string               No trailing slash.
 */
function g2ml_siteBaseURL(string $site, string $environment): string
{
    $hosts = [
        'main'      => 'go2my.link',
        'admin'     => 'admin.go2my.link',
        'linkspage' => 'lnks.page',
    ];

    if (isset($hosts[$site])) // This is one of the known sites.
    {
        $host = $hosts[$site]; // Use its address.
    }
    else // Unknown site name.
    {
        $host = 'go2my.link'; // Fall back to the main site.
    }

    // A test copy puts its name in front of the address (alpha.go2my.link and so on).
    if (in_array($environment, ['alpha', 'beta', 'rc'], true))
    {
        $host = $environment . '.' . $host;
    }

    return 'https://' . $host;
}

/**
 * g2ml_siteBaseURL() for the copy that is running now, with a path added. The
 * environment comes from page_init.php; without it the live address is used.
 * Safe for e-mails: the result is always one of our own addresses, whatever
 * Host header a request carried.
 *
 * @param  string $site  'main', 'admin' or 'linkspage'.
 * @param  string $path  Starting with a slash, or '' for the site itself.
 * @return string
 */
function g2ml_currentSiteURL(string $site, string $path = ''): string
{
    $environment = 'production';

    // Use the environment page start-up has worked out, when there is one.
    if (defined('G2ML_ENVIRONMENT'))
    {
        $environment = (string) constant('G2ML_ENVIRONMENT');
    }

    return g2ml_siteBaseURL($site, $environment) . $path;
}

/**
 * PURE — where a signed-in person is sent from the sign-in page, the sign-up
 * page and the password pages when nothing else was asked for (#158, D-057).
 *
 * The live site (and anything that is not a test copy) sends them to its
 * dashboard, as before. A test copy keeps them on the test copy: its main
 * address's /test-sites page, which hands the sign-in over to the copy's own
 * dashboard (each test address has its own sign-in, #357). It never names a
 * live address.
 *
 * @param  string $environment    'production', 'alpha', 'beta', 'rc' or 'local'.
 * @param  string $dashboardPath  The dashboard page the live site sends them
 *                                to, starting with a slash: '/' or '/profile'.
 * @return string                 A full address.
 */
function g2ml_afterSignInAddressFor(string $environment, string $dashboardPath = '/'): string
{
    // A test copy: its own page of addresses.
    if (in_array($environment, ['alpha', 'beta', 'rc'], true))
    {
        return g2ml_siteBaseURL('main', $environment) . '/test-sites'; // For example https://alpha.go2my.link/test-sites.
    }

    // Anything else: the dashboard, for example https://admin.go2my.link/ (unchanged).
    return g2ml_siteBaseURL('admin', $environment) . $dashboardPath;
}

/**
 * g2ml_afterSignInAddressFor() for the copy that is running now.
 *
 * @param  string $dashboardPath  As for g2ml_afterSignInAddressFor().
 * @return string
 */
function g2ml_afterSignInAddress(string $dashboardPath = '/'): string
{
    // The live site, unless page_init.php says otherwise.
    $environment = 'production';

    // Worked out by page_init.php.
    if (defined('G2ML_ENVIRONMENT'))
    {
        $environment = (string) constant('G2ML_ENVIRONMENT'); // Which copy.
    }

    // The address for that copy.
    return g2ml_afterSignInAddressFor($environment, $dashboardPath);
}

/**
 * PURE — the address an e-mailed account link (confirming an e-mail address,
 * setting a new password) must open, for the copy that sends it.
 *
 * The test copies (alpha, beta, rc) send people to the LIVE main site: their
 * gate (#357) lets only signed-in, named people through, so somebody who is
 * not confirmed or has lost their password could never use such a link on a
 * test address. The test copies share the live database (D-029), so the live
 * site holds the same account and the same token. Every other environment
 * keeps its own address.
 *
 * @param  string $environment  'production', 'alpha', 'beta', 'rc' or 'local'.
 * @return string               No trailing slash.
 */
function g2ml_accountLinkBaseURL(string $environment): string
{
    // A test copy: the live main site.
    if (in_array($environment, ['alpha', 'beta', 'rc'], true))
    {
        return g2ml_siteBaseURL('main', 'production'); // https://go2my.link
    }

    // Anything else: its own main site, as for other e-mailed links.
    return g2ml_siteBaseURL('main', $environment);
}

/**
 * g2ml_accountLinkBaseURL() for the copy that is running now, with a path
 * added. Used for the confirmation and password-reset e-mails.
 *
 * @param  string $path  Starting with a slash.
 * @return string
 */
function g2ml_accountLinkURL(string $path): string
{
    // The live site, unless page_init.php says otherwise.
    $environment = 'production';

    // Worked out by page_init.php.
    if (defined('G2ML_ENVIRONMENT'))
    {
        $environment = (string) constant('G2ML_ENVIRONMENT'); // Which copy.
    }

    // The address and the path.
    return g2ml_accountLinkBaseURL($environment) . $path;
}

/**
 * PURE — the main site's own address for the environment the code runs in,
 * for links that leave the site (e-mails, for example) and so cannot be
 * relative. The test sites share the production database (D-029), so the
 * address cannot be a database setting; it follows the environment that
 * web/_includes/page_init.php works out from the host name instead.
 *
 *   production → https://go2my.link
 *   alpha      → https://alpha.go2my.link
 *   beta       → https://beta.go2my.link
 *   rc         → https://rc.go2my.link
 *   local      → http://<the host being used>, when one is known
 *
 * @param  string      $environment  'production', 'alpha', 'beta', 'rc' or 'local'.
 * @param  string|null $localHost    The host name in use, for 'local'.
 * @return string                    No trailing slash.
 */
function g2ml_mainSiteBaseURL(string $environment, ?string $localHost = null): string
{
    if ($environment === 'local' && $localHost !== null && preg_match('/^[a-z0-9.\-]+(:[0-9]+)?$/i', $localHost) === 1)
    {
        return 'http://' . $localHost;
    }

    return g2ml_siteBaseURL('main', $environment);
}
