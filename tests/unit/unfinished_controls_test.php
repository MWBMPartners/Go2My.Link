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

function _g2mlUnfinishedRead(string $path): string
{
    $text = file_get_contents(dirname(__DIR__, 2) . '/' . $path);

    assert_true($text !== false, 'Could not read ' . $path);

    return (string) $text;
}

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

    foreach (array('production', 'local', 'something') as $environment)
    {
        assert_same('https://admin.go2my.link', g2ml_siteBaseURL('admin', $environment));
        assert_same('https://go2my.link/about', g2ml_mainSiteURLForComponent('/about', 'Admin', $environment));
    }

    assert_same('/about', g2ml_mainSiteURLForComponent('/about', 'A', 'alpha'));
});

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

        assert_same(0, preg_match('~[\'"]https://(admin\.)?go2my\.link/(verify-email|reset-password\?token|invite\?token|privacy)~', $text), $file . ' names the live address');
        assert_same(0, preg_match('~href="https://admin\.go2my\.link~', $text), $file . ' links to the live dashboard');
        assert_false(strpos($text, "['siteURL'] = 'https://go2my.link'") !== false, $file . ' sets the live site address');
    }

    assert_contains("header('Location: /reset-password?forced=1');", _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/login/index.php'));
    assert_contains("header('Location: /?logged_out=1');", _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/logout/index.php'));
});

test('#293: the sign-in page has no "Remember me" box', function (): void
{
    $page = _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/login/index.php');

    assert_false(strpos($page, 'remember_me') !== false);
    assert_false(strpos($page, 'remember-me') !== false);
});

test('#293: the category field appears only when there is a category to choose', function (): void
{
    foreach (array('create', 'edit') as $name)
    {
        $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/links/' . $name . '/index.php');

        assert_same(1, preg_match('~if \(!empty\(\$categories\)\) \{ \?>\s*<!-- Category Dropdown -->~', $page), $name);
    }
});

test('#293: the Members page keeps no handler that no control sends', function (): void
{
    $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/org/members/index.php');

    assert_false(strpos($page, "case 'add_account_type'") !== false);
    assert_false(strpos($page, "case 'remove_account_type'") !== false);
    assert_false(strpos($page, 'revokeAccountType(') !== false);
});

test('#293: the old Custom Domains page is linked only while old rows exist', function (): void
{
    $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/org/index.php');

    assert_same(1, preg_match('~if \(count\(\$domains\) > 0\) \{ \?>\s*<a href="/org/domains"~', $page));
});

test('#293: after-save redirects only a successful POST, to a path on this site, and is read once', function (): void
{
    $saved = $_SESSION;

    try
    {
        $_SESSION                   = array();
        $GLOBALS['_g2ml_after_save'] = array('info' => true);

        assert_same('', g2ml_afterSaveRedirectAddress('GET', '/profile'));

        foreach (array('', 'profile', '//evil.example/x', '/\\evil.example', "/a\r\nb", 'https://evil.example/') as $bad)
        {
            assert_same('', g2ml_afterSaveRedirectAddress('POST', $bad), json_encode($bad));
        }

        assert_same('/links/edit?id=abc', g2ml_afterSaveRedirectAddress('POST', '/links/edit?id=abc'));
        assert_same(array(), g2ml_afterSaveTake('GET', '/links/edit?id=other'));
        assert_same(array(), g2ml_afterSaveTake('POST', '/links/edit?id=abc'));
        assert_same(array('info' => true), g2ml_afterSaveTake('GET', '/links/edit?id=abc'));
        assert_same(array(), g2ml_afterSaveTake('GET', '/links/edit?id=abc'));

        unset($GLOBALS['_g2ml_after_save']);
        assert_same('', g2ml_afterSaveRedirectAddress('POST', '/profile'));
    }
    finally
    {
        unset($GLOBALS['_g2ml_after_save']);
        $_SESSION = $saved;
    }
});

test('#293: the dashboard sends the after-save redirect, and API key creation never uses it', function (): void
{
    $router = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/index.php');

    assert_contains('g2ml_afterSaveRedirectAddress(', $router);
    assert_contains("header('Location: ' . \$afterSaveAddress, true, 303);", $router);

    $keys = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/api-keys/index.php');

    assert_same(1, substr_count($keys, "\$GLOBALS['_g2ml_after_save'] ="), 'Only revoking redirects');
    assert_contains("\$GLOBALS['_g2ml_after_save'] = ['revoked' => true];", $keys);
});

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

    $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/analytics/index.php');

    foreach (array('analytics-dates-unusable', 'analytics-dates-shortened', 'analytics-preset-unknown', 'analytics-link-not-found') as $id)
    {
        assert_contains('id="' . $id . '"', $page);
    }
});

test('#293: a field with an error is described, marked invalid and given the focus', function (): void
{
    require_once dirname(__DIR__, 2) . '/web/_includes/accessibility.php';

    $bad  = formField(array('id' => 'x', 'name' => 'x', 'label' => 'X', 'error' => 'Wrong'));
    $good = formField(array('id' => 'x', 'name' => 'x', 'label' => 'X'));

    assert_contains('aria-invalid="true" autofocus', $bad);
    assert_contains('id="x-error"', $bad);
    assert_false(strpos($good, 'autofocus') !== false);

    foreach (array('contact', 'forgot-password', 'register', 'resend-verification') as $name)
    {
        assert_contains("'error'", _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/' . $name . '/index.php'), $name);
    }
});

test('#293: the profile page offers every time zone PHP knows', function (): void
{
    $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/profile/index.php');

    assert_contains('$timezones      = DateTimeZone::listIdentifiers();', $page);
});

test('#293: asking for a new confirmation link is a limited form of its own', function (): void
{
    assert_true(g2ml_formRateLimitKeyIsValid('verify_resend'));
    assert_contains('href="/resend-verification"', _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/verify-email/index.php'));

    $page = _g2mlUnfinishedRead('web/Go2My.Link/public_html/pages/resend-verification/index.php');

    assert_contains("'verify_resend'", $page);
    assert_contains('security.verify_resend_max_per_ip_per_hour', $page);
    assert_contains("                    g2ml_resendVerification(\$email);\n", $page, 'The public page must not look at the result');
});

test('#293: no dead-end "Failed to ..." or "Unknown action." message is left in the dashboard', function (): void
{
    $root  = dirname(__DIR__, 2) . '/web/';
    $files = array_merge(
        glob($root . 'Go2My.Link/_admin/public_html/pages/*/index.php'),
        glob($root . 'Go2My.Link/_admin/public_html/pages/*/*/index.php'),
        glob($root . 'Go2My.Link/_admin/public_html/pages/*/*/*/index.php'),
        array($root . '_functions/org.php', $root . '_functions/account_types.php', $root . '_functions/api_auth.php')
    );

    assert_true(count($files) > 15);

    foreach ($files as $file)
    {
        // Messages only: the clipboard scripts have their own full sentences.
        assert_same(0, preg_match('~(=>|\s=|\?\?)\s+\'(Failed to [^\']*|Unknown action\.|Invalid session\.)\'~', (string) file_get_contents($file)), $file);
    }
});

test('#293: seed 093 holds every new text, word for word as the code writes it', function (): void
{
    $seed = _g2mlUnfinishedRead('web/_sql/seeds/093_unfinished_controls.sql');

    preg_match_all("/\\('en-GB', '([a-z0-9_.]+)', '((?:[^']|'')*)',/", $seed, $matches, PREG_SET_ORDER);

    $rows = array();

    foreach ($matches as $match)
    {
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    assert_true(count($rows) >= 40);
    assert_contains("'security.verify_resend_max_per_ip_per_hour', 'System'", $seed);

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/web', FilesystemIterator::SKIP_DOTS));
    $used     = array();

    foreach ($iterator as $entry)
    {
        if ($entry->getExtension() !== 'php')
        {
            continue;
        }

        preg_match_all("/g2ml_words\\(\\s*'([a-z0-9_.]+)',\\s*'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($entry->getPathname()), $calls, PREG_SET_ORDER);

        foreach ($calls as $call)
        {
            $used[$call[1]] = true;

            if (isset($rows[$call[1]]))
            {
                assert_same($rows[$call[1]], str_replace("\\'", "'", $call[2]), $call[1] . ' in ' . $entry->getFilename());
            }
        }
    }

    foreach (array_keys($rows) as $key)
    {
        assert_true(isset($used[$key]), $key . ' is seeded but nothing asks for it');
    }
});

test('#293: the page that sends a new link counts as the person\'s own when their data is erased', function (): void
{
    require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php';

    assert_true(g2ml_erasureIsOwnSignedOutPage('https://go2my.link/resend-verification'));
    assert_true(g2ml_erasureIsOwnSignedOutPage('/resend-verification/?x=1'));
});

test('#293: the deployment guide counts the seeds in its table correctly', function (): void
{
    $guide = _g2mlUnfinishedRead('docs/DEPLOYMENT.md');
    $part  = explode('safe to run more than once', explode('Seeds that must also be applied to an EXISTING database', $guide)[1]);

    preg_match_all('/^\| `([0-9]{3}_[a-z0-9_]+\.sql)` \|/m', $part[0], $rows);

    $updating = array();
    $plain    = 0;

    foreach ($rows[1] as $name)
    {
        $sql = (string) preg_replace('/^--.*$/m', '', _g2mlUnfinishedRead('web/_sql/seeds/' . $name));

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
    assert_same(34, count($rows[1]));
    assert_same(27, $plain);
    assert_same(array('057', '074', '080', '092', '093'), $updating);
    assert_contains('All thirty-four are safe to run more than once', $guide);
    assert_contains('Twenty-seven are plain `INSERT IGNORE`. `057`, `074`, `080`, `092` and `093`', $guide);
});

test('#293: the unusable-dates notice does not say which period is shown instead', function (): void
{
    // A ?range= preset still applies when the dates are unusable.
    $page = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/analytics/index.php');

    assert_contains("'Those dates could not be used, so the figures below do not use them.", $page);
});

test('#293: the new-link button is outside the profile details form, and its messages are translated', function (): void
{
    $page    = _g2mlUnfinishedRead('web/Go2My.Link/_admin/public_html/pages/profile/index.php');
    $resend  = strpos($page, 'id="resend-verification-form"');
    $details = strpos($page, 'value="profile_info"');

    assert_true($resend !== false && $details !== false && $resend < $details);
    assert_false(strpos($page, 'form="resend-verification-form"') !== false);
    assert_contains("\$resendError = g2ml_words('resend.error_csrf',", $page);
});
