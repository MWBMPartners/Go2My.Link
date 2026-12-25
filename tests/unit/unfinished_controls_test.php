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
 * 🧪 Unit tests — controls that looked finished but were not (#293, #294)
 * ============================================================================
 *
 * What can be checked without a database. The pages themselves are driven by
 * tests/integration/unfinished_controls_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/security.php';
require_once dirname(__DIR__, 2) . '/web/_functions/session.php';
require_once dirname(__DIR__, 2) . '/web/_functions/main_site_url.php';
require_once dirname(__DIR__, 2) . '/web/_functions/analytics.php';
require_once dirname(__DIR__, 2) . '/web/_functions/form_rate_limit.php';

/**
 * Read a file in the repository and give back its text; fail the test when it cannot be read.
 */
function _g2mlUnfinishedRead(string $path): string
{
    $text = file_get_contents(dirname(__DIR__, 2) . '/' . $path);

    // Fail when the file could not be read; otherwise give back its text.
    assert_true($text !== false, 'Could not read ' . $path);

    return (string) $text;
}

// Test: #294: each test copy has its own site addresses; anything else gets the live ones
test('#294: each test copy has its own site addresses; anything else gets the live ones', function (): void
{
    foreach (array('alpha', 'beta', 'rc') as $copy)
    {
        assert_same('https://' . $copy . '.go2my.link', g2ml_siteBaseURL('main', $copy));
        assert_same('https://' . $copy . '.admin.go2my.link', g2ml_siteBaseURL('admin', $copy));
        assert_same('https://' . $copy . '.lnks.page', g2ml_siteBaseURL('linkspage', $copy));
        assert_same('https://' . $copy . '.go2my.link', g2ml_mainSiteBaseURL($copy));
        assert_same('https://' . $copy . '.go2my.link/about', g2ml_mainSiteURLForComponent('/about', 'Admin', $copy));
    }

    // For each environment name, check the admin address and the main site link are the live ones.
    foreach (array('production', 'local', 'something') as $environment)
    {
        assert_same('https://admin.go2my.link', g2ml_siteBaseURL('admin', $environment));
        assert_same('https://go2my.link/about', g2ml_mainSiteURLForComponent('/about', 'Admin', $environment));
    }

    // Check the main site link for the alpha environment.
    assert_same('/about', g2ml_mainSiteURLForComponent('/about', 'A', 'alpha'));
});

// Test: #294: e-mails and menus build their addresses from the running copy
test('#294: e-mails and menus build their addresses from the running copy', function (): void
{
    $files = array(
        'web/_functions/auth.php',
        'web/_functions/org.php',
        'web/_functions/breach_response.php',
        'web/_functions/data_rights.php',
        'web/_functions/email.php',
        'web/_includes/nav.php',
        'web/Go2My.Link/public_html/pages/register/index.php',
    );

    foreach ($files as $file)
    {
        // Code only: comments may still give a live address as an example.
        $text = (string) preg_replace('~^\s*(\*|//).*$~m', '', _g2mlUnfinishedRead($file));

        // Check the page has no fixed live addresses for e-mail links, the dashboard or the site address.
        assert_same(0, preg_match('~[\'"]https://(admin\.)?go2my\.link/(verify-email|reset-password\?token|invite\?token|privacy)~', $text), $file . ' names the live address');
        assert_same(0, preg_match('~href="https://admin\.go2my\.link~', $text), $file . ' links to the live dashboard');
        assert_false(strpos($text, "['siteURL'] = 'https://go2my.link'") !== false, $file . ' sets the live site address');
    }

    // Check the forced-reset redirect and the signed-out redirect are as before.
    assert_contains("header('Location: /reset-password?forced=1');", _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/login/index.php'));
    assert_contains("return '/?logged_out=1'; // As before #372.", _g2mlUnfinishedRead('web/_functions/auth.php'));
});

// Test: #293: the sign-in page has no "Remember me" box
test('#293: the sign-in page has no "Remember me" box', function (): void
{
    $page = _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/login/index.php');

    // Check the page has no "remember me" field.
    assert_false(strpos($page, 'remember_me') !== false);
    assert_false(strpos($page, 'remember-me') !== false);
});

// Test: #293: the category field appears only when there is a category to choose
test('#293: the category field appears only when there is a category to choose', function (): void
{
    foreach (array('create', 'edit') as $name)
    {
        $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/links/' . $name . '/index.php');

        // Check the category field is only shown when there is a category.
        assert_same(1, preg_match('~if \(!empty\(\$categories\)\) \{ \?>\s*<!-- Category Dropdown -->~', $page), $name);
    }
});

// Test: #293: the Members page keeps no handler that no control sends
test('#293: the Members page keeps no handler that no control sends', function (): void
{
    $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/org/members/index.php');

    // Check the handlers that no control sends are gone.
    assert_false(strpos($page, "case 'add_account_type'") !== false);
    assert_false(strpos($page, "case 'remove_account_type'") !== false);
    assert_false(strpos($page, 'revokeAccountType(') !== false);
});

// Test: #293: the old Custom Domains page is linked only while old rows exist
test('#293: the old Custom Domains page is linked only while old rows exist', function (): void
{
    $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/org/index.php');

    // Check the Custom Domains link is only shown when there are old rows.
    assert_same(1, preg_match('~if \(count\(\$domains\) > 0\) \{ \?>\s*<a href="/org/domains"~', $page));
});

// Test: #293: after-save redirects only a successful POST, to a path on this site, and is read once
test('#293: after-save redirects only a successful POST, to a path on this site, and is read once', function (): void
{
    $saved = $_SESSION;

    // Set up a clean session and an after-save note, and always tidy up afterwards.
    try
    {
        $_SESSION                   = array();
        $GLOBALS['_g2ml_after_save'] = array('info' => true);

        // Check a GET request gives no redirect address.
        assert_same('', g2ml_afterSaveRedirectAddress('GET', '/profile'));

        // Check unsafe addresses give no redirect address.
        foreach (array('', 'profile', '//evil.example/x', '/\\evil.example', "/a\r\nb", 'https://evil.example/') as $bad)
        {
            assert_same('', g2ml_afterSaveRedirectAddress('POST', $bad), json_encode($bad));
        }

        // Check a safe address is given back, and that the note is read only once, on a GET to the same address.
        assert_same('/links/edit?id=abc', g2ml_afterSaveRedirectAddress('POST', '/links/edit?id=abc'));
        assert_same(array(), g2ml_afterSaveTake('GET', '/links/edit?id=other'));
        assert_same(array(), g2ml_afterSaveTake('POST', '/links/edit?id=abc'));
        assert_same(array('info' => true), g2ml_afterSaveTake('GET', '/links/edit?id=abc'));
        assert_same(array(), g2ml_afterSaveTake('GET', '/links/edit?id=abc'));

        // Check that with no note there is no redirect address.
        unset($GLOBALS['_g2ml_after_save']);
        assert_same('', g2ml_afterSaveRedirectAddress('POST', '/profile'));
    }
    finally
    {
        unset($GLOBALS['_g2ml_after_save']);
        $_SESSION = $saved;
    }
});

// Test: #293: the dashboard sends the after-save redirect, and API key creation never uses it
test('#293: the dashboard sends the after-save redirect, and API key creation never uses it', function (): void
{
    $router = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/index.php');

    // Check the router uses the after-save address and sends a 303 redirect.
    assert_contains('g2ml_afterSaveRedirectAddress(', $router);
    assert_contains("header('Location: ' . \$afterSaveAddress, true, 303);", $router);

    // Read the API keys page.
    $keys = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/api-keys/index.php');

    // Check only revoking sets a redirect note.
    assert_same(1, substr_count($keys, "\$GLOBALS['_g2ml_after_save'] ="), 'Only revoking redirects');
    assert_contains("\$GLOBALS['_g2ml_after_save'] = ['revoked' => true];", $keys);
});

// Test: #293: the analytics page is told when the period asked for cannot be shown
test('#293: the analytics page is told when the period asked for cannot be shown', function (): void
{
    assert_same(array(), g2ml_analyticsDashboardRangeProblems(null, null, null));
    assert_same(array(), g2ml_analyticsDashboardRangeProblems('7', '', ''));
    assert_same(array(), g2ml_analyticsDashboardRangeProblems(null, '2026-01-01', '2026-01-31'));
    assert_same(array('preset_unknown'), g2ml_analyticsDashboardRangeProblems('365', null, null));
    assert_same(array('dates_unusable'), g2ml_analyticsDashboardRangeProblems(null, '2026-02-01', '2026-01-01'));
    assert_same(array('dates_unusable'), g2ml_analyticsDashboardRangeProblems(null, '2026-02-01', null));
    assert_same(array('dates_unusable'), g2ml_analyticsDashboardRangeProblems(null, '2026-02-30', '2026-03-01'));
    assert_same(array('dates_shortened'), g2ml_analyticsDashboardRangeProblems(null, '2024-01-01', '2026-01-01'));

    // Read the analytics page.
    $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/analytics/index.php');

    // Check the page holds each notice by its id.
    foreach (array('analytics-dates-unusable', 'analytics-dates-shortened', 'analytics-preset-unknown', 'analytics-link-not-found') as $id)
    {
        assert_contains('id="' . $id . '"', $page);
    }
});

// Test: #293: a field with an error is described, marked invalid and given the focus
test('#293: a field with an error is described, marked invalid and given the focus', function (): void
{
    require_once dirname(__DIR__, 2) . '/web/_includes/accessibility.php';

    // Make one field with an error and one without.
    $bad  = formField(array('id' => 'x', 'name' => 'x', 'label' => 'X', 'error' => 'Wrong'));
    $good = formField(array('id' => 'x', 'name' => 'x', 'label' => 'X'));

    // Check the field with an error is marked invalid, focused and described, and the other has no autofocus.
    assert_contains('aria-invalid="true" autofocus', $bad);
    assert_contains('id="x-error"', $bad);
    assert_false(strpos($good, 'autofocus') !== false);

    // Check each of these pages passes an error to its form fields.
    foreach (array('contact', 'forgot-password', 'register', 'resend-verification') as $name)
    {
        assert_contains("'error'", _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/' . $name . '/index.php'), $name);
    }
});

// Test: #293: the profile page offers every time zone PHP knows
test('#293: the profile page offers every time zone PHP knows', function (): void
{
    $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/profile/index.php');

    // Check the profile page lists every time zone PHP knows.
    assert_contains('$timezones      = DateTimeZone::listIdentifiers();', $page);
});

// Test: #293: asking for a new confirmation link is a limited form of its own
test('#293: asking for a new confirmation link is a limited form of its own', function (): void
{
    assert_true(g2ml_formRateLimitKeyIsValid('verify_resend'));
    assert_contains('href="/resend-verification"', _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/verify-email/index.php'));

    // Read the resend-verification page.
    $page = _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/resend-verification/index.php');

    // Check the page uses its own limited form, with a per-address limit, and calls the resend function in the expected place.
    assert_contains("'verify_resend'", $page);
    assert_contains('security.verify_resend_max_per_ip_per_hour', $page);
    assert_contains("                        g2ml_resendVerification(\$email);\n", $page, 'The public page must not look at the result');
});

// Test: #293: no dead-end "Failed to ..." or "Unknown action." message is left in the dashboard
test('#293: no dead-end "Failed to ..." or "Unknown action." message is left in the dashboard', function (): void
{
    $root  = dirname(__DIR__, 2) . '/web/';
    $files = array_merge(
        glob($root . 'Go2My.Link/_admin/public_html/pages/*/index.php'),
        glob($root . 'Go2My.Link/_admin/public_html/pages/*/*/index.php'),
        glob($root . 'Go2My.Link/_admin/public_html/pages/*/*/*/index.php'),
        array($root . '_functions/org.php', $root . '_functions/account_types.php', $root . '_functions/api_auth.php')
    );

    // Check enough dashboard files were found.
    assert_true(count($files) > 15);

    foreach ($files as $file)
    {
        // Messages only: the clipboard scripts have their own full sentences.
        assert_same(0, preg_match('~(=>|\s=|\?\?)\s+\'(Failed to [^\']*|Unknown action\.|Invalid session\.)\'~', (string) file_get_contents($file)), $file);
    }
});

// Test: #293: seed 093 holds every new text, word for word as the code writes it
test('#293: seed 093 holds every new text, word for word as the code writes it', function (): void
{
    $seed = _g2mlUnfinishedRead('web/_sql/seeds/093_unfinished_controls.sql');

    // Read every English wording row from the seed file.
    preg_match_all("/\\('en-GB', '([a-z0-9_.]+)', '((?:[^']|'')*)',/", $seed, $matches, PREG_SET_ORDER);

    // Start an empty list of rows.
    $rows = array();

    // Store each row by key, undoing the doubled quotes.
    foreach ($matches as $match)
    {
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // Check enough rows were found and that the resend limit row is seeded.
    assert_true(count($rows) >= 40);
    assert_contains("'security.verify_resend_max_per_ip_per_hour', 'System'", $seed);

    // Walk through the PHP files under the web folder and start the list of keys used.
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/web', FilesystemIterator::SKIP_DOTS));
    $used     = array();

    // Go through every file, skipping any that is not PHP.
    foreach ($iterator as $entry)
    {
        if ($entry->getExtension() !== 'php')
        {
            continue;
        }

        // Find every call that asks for a wording by key.
        preg_match_all("/g2ml_words\\(\\s*'([a-z0-9_.]+)',\\s*'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($entry->getPathname()), $calls, PREG_SET_ORDER);

        // Remember each key as used.
        foreach ($calls as $call)
        {
            $used[$call[1]] = true;

            // Check the wording written in the code is the same as the seeded one.
            if (isset($rows[$call[1]]))
            {
                assert_same($rows[$call[1]], str_replace("\\'", "'", $call[2]), $call[1] . ' in ' . $entry->getFilename());
            }
        }
    }

    // Check every seeded key is used by some call.
    foreach (array_keys($rows) as $key)
    {
        assert_true(isset($used[$key]), $key . ' is seeded but nothing asks for it');
    }
});

// Test: #293: the page that sends a new link counts as the person's own when their data is erased
test('#293: the page that sends a new link counts as the person\'s own when their data is erased', function (): void
{
    require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php';

    // Check the full address and the path with a query both count as the person's own signed-out page.
    assert_true(g2ml_erasureIsOwnSignedOutPage('https://go2my.link/resend-verification'));
    assert_true(g2ml_erasureIsOwnSignedOutPage('/resend-verification/?x=1'));
});

// Test: #293: the deployment guide counts the seeds in its table correctly
test('#293: the deployment guide counts the seeds in its table correctly', function (): void
{
    $guide = _g2mlUnfinishedRead('docs/DEPLOYMENT.md');
    $part  = explode('safe to run more than once', explode('Seeds that must also be applied to an EXISTING database', $guide)[1]);

    // Read the file names from the table in the guide.
    preg_match_all('/^\| `([0-9]{3}_[a-z0-9_]+\.sql)` \|/m', $part[0], $rows);

    // Start the list of seeds that update rows and the count of plain ones.
    $updating = array();
    $plain    = 0;

    // Read each seed with its comment lines removed.
    foreach ($rows[1] as $name)
    {
        $sql = (string) preg_replace('/^--.*$/m', '', _g2mlUnfinishedRead('web/_sql/seeds/' . $name));

        // Note a seed that updates on duplicate; count one that is not an update, delete or replace as plain.
        if (str_contains($sql, 'ON DUPLICATE KEY UPDATE'))
        {
            $updating[] = substr($name, 0, 3);
        }
        elseif (preg_match('/^(UPDATE|DELETE|REPLACE)\b/m', $sql) !== 1)
        {
            $plain++;
        }
    }

    // The two numbers written in words below the table.
    assert_same(84, count($rows[1])); // 147 (#467). 146 (#466). 145 (#441, an UPDATE, so not a plain one). Seeds 132 (#379), 134 (#356, #373), 135 (#351), 136 (#341), 137 (#321), 138 (#315), 139 (#369), 140 (#447), 141 (#456), 142 (#457) and 143 (D-174) added; 144 (#438).
    assert_same(66, $plain); // 147 (#467). 146 (#466). 141, 143 and 144 added.
    assert_same(array('057', '074', '080', '092', '093', '097', '103', '107', '116', '117', '140'), $updating); // 140 keeps a chosen limit.
    assert_contains('All eighty-four are safe to run more than once', $guide); // The count in words.
    assert_contains('Sixty-six are plain `INSERT IGNORE`. `057`, `074`, `080`, `092`, `093`, `097`, `103`, `107`, `116`, `117` and `140`', $guide); // Which ones update.
});

test('#293: the unusable-dates notice does not say which period is shown instead', function (): void
{
    // A ?range= preset still applies when the dates are unusable.
    $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/analytics/index.php');

    // Check the notice text is on the page.
    assert_contains("'Those dates could not be used, so the figures below do not use them.", $page);
});
