<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🧪 Unit tests — accepting the Terms at the next sign-in (#365, D-095)
 * ============================================================================
 *
 * The parts that need no database: which place a request is for (worked out
 * as the page router does), which places stay open, the address to come back
 * to, the English fallback, the order of the checks in page_init.php, that the
 * seed holds every new sentence with the code's own English, the API's answer
 * for a paused key, and that the new code uses no shorthand. The behaviour
 * with real requests and a real database is in
 * tests/integration/terms_next_sign_in_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #365
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/security.php'; // Words and escaping.
require_once dirname(__DIR__, 2) . '/web/_functions/terms.php'; // The code under test.

/**
 * One file of the project, as text.
 *
 * @param  string $path  Relative to the repository's top folder.
 * @return string
 */
function g2mlTermsTest_read(string $path): string
{
    // The whole file.
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
}

/**
 * Every shorthand token in PHP source: ??, ??=, match, the alternative syntax
 * endings and a ternary "?". The same rule as the #368 tests.
 *
 * @param  string $source  PHP source, with its opening tag.
 * @return array<int, string>  One line per shorthand found.
 */
function g2mlTermsTest_shorthand(string $source): array
{
    $found    = []; // What was found.
    $previous = ''; // The last token that is not space or a comment.

    foreach (token_get_all($source) as $token) // Each token.
    {
        if (is_array($token)) // A token with text.
        {
            if (in_array($token[0], [T_COALESCE, T_COALESCE_EQUAL, T_MATCH, T_ENDIF, T_ENDFOREACH, T_ENDWHILE, T_ENDFOR, T_ENDSWITCH], true)) // Banned.
            {
                $found[] = token_name($token[0]) . ' on line ' . $token[2]; // Recorded.
            }

            if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG, T_CLOSE_TAG], true)) // Meaningful.
            {
                $previous = $token[1]; // Remembered.
            }
        }
        else
        {
            // A "?" after "(", "," or ":" starts a nullable type such as ?int; anywhere else it is a ternary.
            if ($token === '?' && !in_array($previous, ['(', ',', ':'], true))
            {
                $found[] = 'a ternary "?" after ' . $previous; // Recorded.
            }

            $previous = $token; // Remembered.
        }
    }

    return $found; // Everything found.
}

test('#365: the place is worked out exactly as the page router does, never from the address bar', function (): void
{
    assert_same('route:', g2ml_termsGatePlace(true, false, null)); // No route: the home page.
    assert_same('route:', g2ml_termsGatePlace(true, false, '')); // Empty: the home page.
    assert_same('route:', g2ml_termsGatePlace(true, false, '/ ')); // Trimmed to nothing.
    assert_same('route:privacy/export', g2ml_termsGatePlace(true, false, 'privacy/export')); // A page.
    assert_same('route:privacy/export', g2ml_termsGatePlace(true, false, '/privacy/export/')); // Slashes trimmed.
    assert_same('route:privacy/export', g2ml_termsGatePlace(true, false, 'priv.acy/ex<port')); // Cleaned as the router cleans.
    assert_same('route:#invalid', g2ml_termsGatePlace(true, false, 'legal/../links')); // ".." finds no page.
    assert_same('route:#invalid', g2ml_termsGatePlace(true, false, 'legal//terms')); // An empty part finds no page.
    assert_same('route:#invalid', g2ml_termsGatePlace(true, false, ['legal'])); // A list is not a route.
    assert_same('script:closed', g2ml_termsGatePlace(false, false, 'legal/terms')); // Not the router: the route is ignored.
    assert_same('script:open', g2ml_termsGatePlace(false, true, 'links')); // A script that declares itself open.
    assert_same('route:links', g2ml_termsGatePlace(true, true, 'links')); // The router's own page decides, not the open mark.

    // The router keeps the LAST "route" value, so "/legal/terms?route=links"
    // runs the links page; the check reads the same value the router uses.
    assert_same('route:links', g2ml_termsGatePlace(true, false, 'links')); // As PHP hands it over.
});

test('#365: only the listed places stay open, on each site', function (): void
{
    $mainOpen = ['accept-terms', 'logout', 'organisation-choice', 'legal', 'legal/terms', 'legal/privacy', 'legal/cookies', 'forgot-password', 'reset-password', 'verify-email', 'resend-verification', 'about', 'features', 'pricing', 'help', 'help/api', 'contact', 'display', 'errors/404', 'errors/500']; // The main site.

    foreach ($mainOpen as $route) // Each open page.
    {
        assert_true(g2ml_termsGatePlaceAllowed('A', 'route:' . $route), $route . ' should be open on the main site'); // Open.
    }

    $mainClosed = ['', 'login', 'register', 'invite', 'info', 'test-sites', '#invalid', 'privacy', 'legalx', 'errors', 'helpdesk']; // The main site.

    foreach ($mainClosed as $route) // Each closed page.
    {
        assert_false(g2ml_termsGatePlaceAllowed('A', 'route:' . $route), $route . ' should be closed on the main site'); // Closed.
    }

    $adminOpen = ['accept-terms', 'privacy', 'privacy/export', 'privacy/delete', 'privacy/consent', 'profile', 'profile/sessions', 'display', 'logout', 'errors/403']; // The dashboard; its own sign-out page since #372.

    foreach ($adminOpen as $route) // Each open page.
    {
        assert_true(g2ml_termsGatePlaceAllowed('Admin', 'route:' . $route), $route . ' should be open on the dashboard'); // Open.
    }

    $adminClosed = ['', 'links', 'links/create', 'links/edit', 'linkspage', 'linkspage/preview', 'analytics', 'org', 'org/members/invite', 'profile/edit', 'api-keys', 'staff/links', 'staff/test-access', 'security/breach-response', 'privacy/exports', 'legal/terms', 'logoutx', '#invalid']; // The dashboard.

    foreach ($adminClosed as $route) // Each closed page.
    {
        assert_false(g2ml_termsGatePlaceAllowed('Admin', 'route:' . $route), $route . ' should be closed on the dashboard'); // Closed.
    }

    assert_true(g2ml_termsGatePlaceAllowed('A', 'script:open'), 'An open script on the main site'); // Open.
    assert_true(g2ml_termsGatePlaceAllowed('Admin', 'script:open'), 'An open script on the dashboard'); // Open.
    assert_false(g2ml_termsGatePlaceAllowed('A', 'script:closed'), 'Another script on the main site'); // Closed.
    assert_false(g2ml_termsGatePlaceAllowed('Admin', 'script:closed'), 'Another script on the dashboard'); // Closed.

    assert_false(g2ml_termsGatePlaceAllowed('B', 'route:accept-terms'), 'An unknown site opens nothing'); // Closed.
});

test('#365: every open dashboard page exists, and every other dashboard page is closed', function (): void
{
    $pages  = dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/pages'; // The dashboard's pages.
    $open   = []; // Routes found open.
    $closed = 0; // How many were found closed.

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pages, FilesystemIterator::SKIP_DOTS)); // Every file.

    foreach ($files as $file) // Each file.
    {
        if ($file->getFilename() !== 'index.php') // Pages are folders with an index.php.
        {
            continue; // Not a page.
        }

        $route = trim(str_replace('\\', '/', substr(dirname($file->getPathname()), strlen($pages))), '/'); // Its route.

        if (g2ml_termsGatePlaceAllowed('Admin', g2ml_termsGatePlace(true, false, $route))) // Open.
        {
            $open[] = $route; // Recorded.
        }
        else
        {
            $closed++; // Counted.
        }
    }

    sort($open); // In order.
    assert_same(['accept-terms', 'display', 'logout', 'privacy', 'privacy/consent', 'privacy/delete', 'privacy/export', 'profile', 'profile/sessions'], $open, 'Only these dashboard pages may be open'); // Exactly these; logout since #372.
    assert_true($closed >= 20, 'Only ' . $closed . ' closed pages were found'); // The rest are closed.
    assert_false(g2ml_termsGatePlaceAllowed('Admin', g2ml_termsGatePlace(true, false, '')), 'The dashboard home page'); // Closed.

    foreach (['accept-terms', 'logout', 'organisation-choice', 'legal/terms', 'legal/privacy', 'forgot-password', 'reset-password', 'verify-email', 'resend-verification', 'contact', 'display'] as $route) // Main-site pages that stay open.
    {
        assert_true(is_file(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/pages/' . $route . '/index.php'), $route . ' has no page'); // It exists.
    }
});

test('#365: the address to come back to stays on this site and never loops', function (): void
{
    assert_same('/links', g2ml_termsSafeReturnPath('/links')); // A page.
    assert_same('/links/edit?id=4&x=%20', g2ml_termsSafeReturnPath('/links/edit?id=4&x=%20')); // With its query.
    assert_same('/', g2ml_termsSafeReturnPath('/')); // The home page.

    foreach (['', 'links', '//evil.example', '/\\evil.example', 'https://evil.example/', '/a b', "/a\tb", "/a\nb", '/accept-terms', '/accept-terms?redirect=/links', '/index.php?route=accept-terms', '/logout', '/index.php?route=logout', '/' . str_repeat('a', 1001),
        '/accept-terms/', '/%61ccept-terms', '/accept%2Dterms', '/x/../logout', '/./logout', '/links/..//accept-terms', '/links?route=logout', '/index.php?route=links&route=accept-terms', '/index.php?route=%61ccept-terms', '/acc.ept-terms'] as $bad) // Each refused value, also after the tidying the server does.
    {
        assert_same('', g2ml_termsSafeReturnPath($bad), 'Should be refused: ' . $bad); // Refused.
    }

    assert_same('/links/../privacy', g2ml_termsSafeReturnPath('/links/../privacy')); // Tidied only to decide; kept as given.
    assert_same('/index.php?route=accept-terms&route=links', g2ml_termsSafeReturnPath('/index.php?route=accept-terms&route=links')); // The last route wins, as in PHP.
    assert_same('/logoutx', g2ml_termsSafeReturnPath('/logoutx')); // Another page.
    assert_same('/a/b', g2ml_termsTidyPath('/a/./c/../b//')); // Dots and empty parts.
    assert_same('/', g2ml_termsTidyPath('/../..')); // Never above the top.
    assert_same('/accept-terms', g2ml_termsTidyPath('/%61ccept-terms')); // Escapes decoded once.
    assert_same('', g2ml_termsSafeReturnPath(['/links'])); // A list.
    assert_same('', g2ml_termsSafeReturnPath(null)); // Nothing.
});

test('#365: words fall back to the English, with their places filled', function (): void
{
    if (function_exists('__')) // The translation functions are loaded by another test file.
    {
        assert_true(true); // The fallback cannot be seen from here.
        return; // Nothing more to check.
    }

    assert_same('Accept the Terms', g2ml_termsText('terms_accept.nav_link', 'Accept the Terms')); // As written.
    assert_same('I accept the T and have read the P', g2ml_termsText('terms_accept.accept_terms', 'I accept the {terms} and have read the {privacy}', ['terms' => 'T', 'privacy' => 'P'])); // Places filled.
});

test('#365: nothing is held back when the acceptance cannot be read', function (): void
{
    assert_same('unknown', g2ml_termsAcceptanceState(0)); // No account.
    assert_same('unknown', g2ml_termsAcceptanceState(-4)); // No account.
    assert_false(g2ml_termsPending(), 'Nobody is pending before the check has run'); // Not set.
});

test('#365: page_init.php runs the check after the sign-in check, the cookie rebuild and the test gate', function (): void
{
    $init = g2mlTermsTest_read('web/_includes/page_init.php'); // The start-up file.

    $order = ['validateUserSession()', 'g2ml_signInRebuild()', 'g2ml_testGateEnforce(); //', 'g2ml_termsGateEnforce(); //']; // In this order.
    $last  = 0; // Where the previous one was.

    foreach ($order as $step) // Each step.
    {
        $where = strpos($init, $step, $last); // Where it is, after the previous one.
        assert_true($where !== false, $step . ' is missing or out of order'); // Found in order.
        $last = (int) $where; // Next.
    }

    $session = g2mlTermsTest_read('web/_functions/session.php'); // The sign-in code.
    assert_contains('g2ml_termsGateEnforce()', $session); // The cookie's notes say where the check is.
    assert_false(str_contains($session, 'WHEN EITHER IS'), 'The old "not yet built" note is gone'); // Replaced.
});

test('#365: the menu offers only the open places while the Terms are not accepted', function (): void
{
    $nav = g2mlTermsTest_read('web/_includes/nav.php'); // The menu.

    $start = strpos($nav, 'if ($g2mlNavTermsPending) {'); // The short menu.
    $else  = strpos($nav, '} else { // The full menu.'); // The full menu.
    $end   = strpos($nav, '} // End of the full menu.'); // Its end.

    assert_true($start !== false && $else !== false && $end !== false && $start < $else && $else < $end, 'The menu has no short version'); // Both versions.

    $short = substr($nav, (int) $start, (int) $else - (int) $start); // The short menu.
    assert_contains('href="/accept-terms"', $short); // The acceptance page.
    assert_contains("'/privacy'", $short); // Privacy and data.
    assert_contains("'/profile'", $short); // The profile (D-109).
    assert_false(str_contains($short, "'/links'") || str_contains($short, "'/api-keys'") || str_contains($short, "'/analytics'") || str_contains($short, "'/org'"), 'The short menu offers closed pages'); // Nothing closed.

    $logout = strpos($nav, '<form method="post" action="/logout" class="m-0">'); // Signing out, as a form to this site's own page (#372).
    assert_true($logout !== false && $logout > $end, 'Signing out is offered in both menus'); // After both.
});

test('#365: seed 120 holds every new sentence with the same English as the code', function (): void
{
    $seed = g2mlTermsTest_read('web/_sql/seeds/120_terms_next_sign_in_words.sql'); // The seed.

    preg_match_all("~^\\('en-GB', '([a-z0-9_.]+)', '((?:[^']|'')*)',~m", $seed, $rows, PREG_SET_ORDER); // Each row.

    $seeded = []; // Key to English.

    foreach ($rows as $row) // Each row.
    {
        $seeded[$row[1]] = str_replace("''", "'", $row[2]); // Undo the doubled quote.
    }

    $files = [
        'web/_includes/terms_accept_page.php', // The page.
        'web/Go2My.Link/public_html/pages/accept-terms/index.php', // Its title on the main site.
        'web/Go2My.Link/_admin/public_html/pages/accept-terms/index.php', // Its title on the dashboard.
        'web/_includes/nav.php', // The menu.
        'web/_functions/terms.php', // The JSON answer.
        'web/Go2My.Link/_admin/public_html/pages/api-keys/index.php', // The paused key's label.
    ];

    $used = []; // Keys found in the code.

    foreach ($files as $file) // Each file.
    {
        preg_match_all("~g2ml_termsText\\('([a-z0-9_.]+)', '((?:[^'\\\\]|\\\\.)*)'~", g2mlTermsTest_read($file), $calls, PREG_SET_ORDER); // Its sentences.

        foreach ($calls as $call) // Each sentence.
        {
            assert_true(isset($seeded[$call[1]]), $call[1] . ' has no row in seed 120'); // Seeded.
            assert_same($seeded[$call[1]], stripslashes($call[2]), $call[1] . ' differs between ' . $file . ' and seed 120'); // The same words.
            $used[$call[1]] = true; // Seen.
        }
    }

    assert_contains("\$english = '" . $seeded['api.error_key_terms'] . "';", g2mlTermsTest_read('web/_functions/api_auth.php')); // The API's English matches.
    $used['api.error_key_terms'] = true; // Seen.

    assert_same(array_keys($seeded), array_keys(array_intersect_key($seeded, $used)), 'Seed 120 has rows the code does not use'); // No unused rows.
    assert_true(count($seeded) >= 25, 'Only ' . count($seeded) . ' rows'); // All of them.
    assert_contains('INSERT IGNORE INTO `tblTranslations`', $seed); // Safe to run again.
});

test('#365: a paused API key says why, in the code, the manual and the keys page', function (): void
{
    $auth = g2mlTermsTest_read('web/_functions/api_auth.php'); // Key checks.
    $v1   = g2mlTermsTest_read('web/Go2My.Link/public_html/api/v1/index.php'); // The API's front door.
    $yaml = g2mlTermsTest_read('web/Go2My.Link/public_html/api/openapi.yaml'); // The published manual.
    $page = g2mlTermsTest_read('web/Go2My.Link/_admin/public_html/pages/api-keys/index.php'); // The keys page.

    assert_contains("\$refusalReason = 'terms_pending';", $auth); // The reason is given.
    assert_contains("=== 'pending')", $auth); // Only a certain "not accepted" pauses a key.
    assert_contains("\$g2mlApiRefusalReason === 'terms_pending'", $v1); // The front door uses it.
    assert_contains('g2ml_apiKeyTermsMessage()', $v1); // With its sentence.
    assert_contains('This API key is paused until the account that owns it accepts the Terms.', $yaml); // The manual says so.
    assert_contains('termsPendingOwnerKey:', $yaml); // With an example.
    assert_contains("\$keyRow['ownerTermsPending']", $page); // The keys page shows it.

    $verify = substr($auth, (int) strpos($auth, 'function g2ml_apiVerifyKey(')); // The check itself.
    assert_true(strpos($verify, "'password_reset'") < strpos($verify, "'terms_pending'") && strpos($verify, "'terms_pending'") < strpos($verify, "'test_copy'"), 'The Terms pause comes after the password pause and before the test-site check'); // In order.
});

// This test checks the new and changed code in several files for shorthand.
test('#365: the new and changed code uses no shorthand', function (): void
{
    $parts = [
        'terms.php'                => g2mlTermsTest_read('web/_functions/terms.php'),
        'terms_accept_page.php'    => g2mlTermsTest_read('web/_includes/terms_accept_page.php'),
        'main accept-terms page'   => g2mlTermsTest_read('web/Go2My.Link/public_html/pages/accept-terms/index.php'),
        'dashboard accept-terms'   => g2mlTermsTest_read('web/Go2My.Link/_admin/public_html/pages/accept-terms/index.php'),
        'g2ml_apiKeyTermsMessage'  => '<?php ' . (string) preg_replace('/\A.*?(function g2ml_apiKeyTermsMessage\(.*?\n}\n).*\z/s', '$1', g2mlTermsTest_read('web/_functions/api_auth.php')),
    ];

    foreach ($parts as $label => $source) // Each part.
    {
        assert_same([], g2mlTermsTest_shorthand($source), $label); // None.
    }

    foreach (['web/_functions/terms.php', 'web/_includes/terms_accept_page.php'] as $file) // Database code.
    {
        foreach (explode("\n", g2mlTermsTest_read($file)) as $line) // Each line.
        {
            if (preg_match('/(SELECT|UPDATE) .*FROM|UPDATE `?tbl/', $line) === 1) // A statement.
            {
                assert_true(preg_match('/(FROM|UPDATE) `/', $line) === 1, 'Names must be in backticks: ' . trim($line)); // Backticks.
            }
        }
    }
});

test('#365 review: the place comes from markers the entry points set, never from SCRIPT_NAME', function (): void
{
    $base = 'web/Go2My.Link/'; // The main site and dashboard folders.

    foreach (['public_html/index.php', '_admin/public_html/index.php'] as $router) // The two page routers.
    {
        $source = g2mlTermsTest_read($base . $router); // The file.
        $marker = strpos($source, "define('G2ML_PAGE_ROUTER', true);"); // The marker.
        assert_true($marker !== false && $marker < strpos($source, "'page_init.php'"), $router . ' must mark itself before page_init.php'); // Before.
        assert_false(str_contains($source, 'G2ML_TERMS_GATE_OPEN'), $router . ' must not call itself open'); // Not open.
    }

    foreach (['public_html/api/consent/index.php', 'public_html/api/display/index.php', 'public_html/offline.php', '_admin/public_html/offline.php', '_admin/public_html/cron.php'] as $open) // The open scripts.
    {
        $source = g2mlTermsTest_read($base . $open); // The file.
        $marker = strpos($source, "define('G2ML_TERMS_GATE_OPEN', true);"); // The marker.
        assert_true($marker !== false && $marker < strpos($source, "'page_init.php'"), $open . ' must mark itself open before page_init.php'); // Before.
    }

    foreach (['public_html/api/create/index.php', '_admin/public_html/analytics-export.php', 'public_html/api/v1/index.php'] as $closed) // Scripts that stay closed.
    {
        assert_false(str_contains(g2mlTermsTest_read($base . $closed), 'G2ML_TERMS_GATE_OPEN'), $closed . ' must not be open'); // Closed.
    }

    foreach (token_get_all(g2mlTermsTest_read('web/_functions/terms.php')) as $token) // Every token of the code.
    {
        if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) // A quoted string in the code (comments are other tokens).
        {
            assert_false(str_contains($token[1], 'SCRIPT_NAME'), 'terms.php reads SCRIPT_NAME on line ' . $token[2]); // Never read.
        }
    }
});
