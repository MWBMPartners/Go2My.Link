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
 * 🧪 Unit tests — the cookie choice is real (#345, D-061)
 * ============================================================================
 *
 * The permission rule and the consent cookie are run in a separate PHP
 * process with stand-in settings. theme.js is run in node where it is
 * installed.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#345)
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

/**
 * Run PHP that has the consent and Do Not Track functions loaded, and return
 * the value it puts in $answer.
 *
 * @param  string $body  PHP statements that set $answer.
 * @return mixed
 */
function g2mlCookieChoiceTest_run(string $body): mixed
{
    // The repository's top folder.
    $root = dirname(__DIR__, 2);
    // Stand-in settings: a global array the body may change.
    $code  = '<?php' . "\n" . '$settings = array();' . "\n";
    $code .= 'function getSetting($key, $default = null) { global $settings; if (isset($settings[$key])) { return $settings[$key]; } return $default; }' . "\n"; // The settings function the real code calls.
    // Where the environment rule lives, for the test that needs it.
    $code .= 'define("ENVIRONMENT_FILE", ' . var_export($root . '/web/_functions/environment.php', true) . ');' . "\n";
    // The two real function files.
    $code .= 'require ' . var_export($root . '/web/_functions/cookie_consent.php', true) . ';' . "\n";
    $code .= 'require ' . var_export($root . '/web/_functions/dnt.php', true) . ';' . "\n"; // The Do Not Track functions.
    // The test's own statements, then the answer as JSON.
    $code .= $body . "\n" . 'echo json_encode($answer);' . "\n";
    // A temporary file to run.
    $file = tempnam(sys_get_temp_dir(), 'g2mlck');
    file_put_contents($file, $code); // Write the script out.
    // Collect the output and the exit code.
    $lines = array();
    $exit  = -1; // Replaced by the real exit code.
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $lines, $exit); // Run it with the same PHP.
    // Tidy up.
    unlink($file);
    // A failed run fails the test with its output.
    assert_same(0, $exit, implode("\n", $lines));

    return json_decode(implode("\n", $lines), true); // The decoded answer.
}

test('cookie choice #345: nothing optional before a choice; the choice, DNT and GPC are followed', function (): void // The permission rule in each situation.
{
    // Ask the permission rule in each situation, in one process.
    $answer = g2mlCookieChoiceTest_run(<<<'PHP'
$answer = array(); // One entry per situation.
// No choice, from a country that used to be "allowed until refused".
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'en-US';
$answer['none'] = g2ml_isCookieAllowed('functional'); // Before any choice.
$answer['essential'] = g2ml_isCookieAllowed('essential'); // Essential cookies.
$_COOKIE['g2ml_consent'] = '1.0:f1:a0:m0'; // Accept preferences only.
$answer['accepted'] = g2ml_isCookieAllowed('functional'); // The accepted category.
$answer['analytics'] = g2ml_isCookieAllowed('analytics'); // A category not accepted.
$_SERVER['HTTP_DNT'] = '1'; // Turn Do Not Track on.
$answer['dnt'] = g2ml_isCookieAllowed('functional'); // The signal wins.
unset($_SERVER['HTTP_DNT']); // Turn it off.
$_SERVER['HTTP_SEC_GPC'] = '1'; // Turn Global Privacy Control on.
$answer['gpc'] = g2ml_isCookieAllowed('functional'); // That signal wins too.
unset($_SERVER['HTTP_SEC_GPC']); // Turn it off.
$_COOKIE['g2ml_consent'] = '1.0:f0:a0:m0'; // Refuse everything.
$answer['refused'] = g2ml_isCookieAllowed('functional'); // The refusal holds.
$settings['compliance.cookie_consent_enabled'] = false; // Switch the banner off.
$answer['refusedBannerOff'] = g2ml_isCookieAllowed('functional'); // A refusal still holds.
unset($_COOKIE['g2ml_consent']); // Forget the choice.
$answer['noneBannerOff'] = g2ml_isCookieAllowed('functional'); // No choice and no banner.
PHP);

    assert_same( // Compare every situation at once.
        array('none' => false, 'essential' => true, 'accepted' => true, 'analytics' => false, 'dnt' => false, 'gpc' => false, 'refused' => false, 'refusedBannerOff' => false, 'noneBannerOff' => true), // The expected answers.
        $answer // What the script said.
    );
});

test('cookie choice #345: the consent cookie is remembered without a session, and checked strictly', function (): void // The cookie's format and checks.
{
    // Encode, read back, then try bad and out-of-date values.
    $answer = g2mlCookieChoiceTest_run(<<<'PHP'
$value = g2ml_encodeConsentCookie('1.0', array('functional' => true, 'analytics' => false)); // Encode a choice.
$answer = array('value' => $value); // Keep the value.
$_COOKIE['g2ml_consent'] = $value; // Send it back as the browser would.
$answer['known'] = g2ml_hasValidConsent(); // It counts as a choice.
$settings['compliance.consent_version'] = '2.0'; // Raise the policy version.
$answer['oldVersion'] = g2ml_hasValidConsent(); // The old choice no longer counts.
unset($settings['compliance.consent_version']); // Put the version back.
$answer['bad'] = array(); // One answer per bad value.
foreach (array('', 'yes', '1.0:f2:a0:m0', '1.0:f1', $value . "\n", array('x')) as $bad) // Each malformed value.
{
    $_COOKIE['g2ml_consent'] = $bad; // Send it.
    $answer['bad'][] = g2ml_hasValidConsent(); // Record whether it counted.
}
$answer['paths'] = array( // Three return addresses.
    g2ml_withoutCookiePreferencesRequest('/legal/cookies?cookie_preferences=1'), // The only parameter.
    g2ml_withoutCookiePreferencesRequest('/a?cookie_preferences=1&lang=es'), // The first of two.
    g2ml_withoutCookiePreferencesRequest('/a?lang=es&cookie_preferences=1'), // The last of two.
);
PHP);

    assert_same('1.0:f1:a0:m0', $answer['value']); // The value's shape.
    assert_true($answer['known']); // Remembered.
    assert_false($answer['oldVersion']); // Out of date.
    assert_same(array(false, false, false, false, false, false), $answer['bad']); // All refused.
    assert_same(array('/legal/cookies', '/a?lang=es', '/a?lang=es'), $answer['paths']); // The cleaned addresses.
});

test('cookie choice #345: "Manage Cookie Preferences" is a working link, and the dead script call is gone', function (): void // The Cookie Policy page's button.
{
    // The Cookie Policy page's source.
    $page = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/pages/legal/cookies/index.php');

    assert_contains('href="/legal/cookies?cookie_preferences=1"', $page); // It is a real link.
    assert_false(str_contains($page, 'G2MLCookieConsent'), 'The call to a script object that does not exist is still there'); // The old call has gone.
});

test('cookie choice #345: theme.js stores nothing without permission, removes on refusal, saves on acceptance (skipped without node)', function (): void // Run the real theme script.
{
    // Find node.
    $found = array();
    $exit  = -1; // Replaced by the real exit code.
    exec('command -v node 2>/dev/null', $found, $exit); // Ask the shell for node.

    if ($exit !== 0 || count($found) === 0) // Node is missing.
    {
        echo 'SKIPPED: node is not installed' . PHP_EOL; // Say so.
        return; // Nothing to run.
    }

    // A stand-in page with storage, cookies and the toggle button.
    $script = <<<'JS'
var store = { 'g2ml-theme': 'dark' }; // An earlier saved theme.
var jar = {}; // The cookies held.
var attributes = { 'data-g2ml-optional': 'refused', 'data-g2ml-consent-cookie': 'g2ml_consent' }; // The page element's marks.
var click = null; // The toggle's click handler.
global.localStorage = { // Stand-in local storage.
    getItem: function (k) { if (k in store) { return store[k]; } return null; }, // Read an item.
    setItem: function (k, v) { store[k] = v; }, // Save an item.
    removeItem: function (k) { delete store[k]; } // Delete an item.
};
global.window = {}; // An empty window object.
global.document = { // Stand-in page.
    readyState: 'complete', // It has finished loading.
    documentElement: { // The page element.
        getAttribute: function (n) { return attributes[n]; }, // Read a mark.
        setAttribute: function (n, v) { attributes[n] = v; } // Write a mark.
    },
    getElementById: function (id) { // Only the toggle button exists.
        if (id === 'g2ml-theme-toggle') { // The button asked for.
            return { addEventListener: function (n, h) { click = h; }, setAttribute: function () {} }; // Capture its handler.
        }
        return null; // Anything else is missing.
    },
    get cookie() { return Object.keys(jar).map(function (k) { return k + '=' + jar[k]; }).join('; '); }, // The cookies as one string.
    set cookie(text) { // Writing a cookie.
        var pair = text.split(';')[0].split('='); // Split name and value.
        if (text.indexOf('1970') !== -1) { delete jar[pair[0]]; } else { jar[pair[0]] = pair[1]; } // A 1970 date deletes; anything else saves.
    }
};
JS;
    // The real script, then three steps.
    $script .= "\n" . (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/js/theme.js') . "\n";
    // The steps and their results.
    $script .= <<<'JS'
var result = {}; // What each step saw.
function snapshot() { return { store: Object.keys(store).length, cookie: Object.keys(jar).length, shown: attributes['data-bs-theme'] }; } // Count what is stored and what is shown.
function themeCookie() { if ('g2ml_theme' in jar) { return jar['g2ml_theme']; } return null; } // The saved theme cookie, or null.
result.start = snapshot(); // On load.
click({ preventDefault: function () {} }); // Toggle while refused.
result.refused = snapshot(); // What happened.
attributes['data-g2ml-optional'] = 'allowed'; // The visitor accepts.
G2ML_Theme.applyStorageChoice(); // The page tells the script.
result.accepted = snapshot(); // What happened.
jar['g2ml_consent'] = '1.0%3Af0%3Aa0%3Am0'; // Another tab refuses.
click({ preventDefault: function () {} }); // Toggle again.
result.otherTab = { store: Object.keys(store).length, theme: themeCookie(), shown: attributes['data-bs-theme'] }; // What happened.
console.log(JSON.stringify(result)); // Hand the results back.
JS;

    $file = tempnam(sys_get_temp_dir(), 'g2mljs') . '.js'; // A temporary script file.
    file_put_contents($file, $script); // Write it.
    $lines = array(); // Its output lines.
    exec(escapeshellarg(trim($found[0])) . ' ' . escapeshellarg($file) . ' 2>&1', $lines, $exit); // Run it.
    unlink($file); // Tidy up.
    assert_same(0, $exit, implode("\n", $lines)); // It must run cleanly.
    $result = json_decode(implode("\n", $lines), true); // Decode the results.

    assert_same(array('store' => 0, 'cookie' => 0, 'shown' => 'light'), $result['start'], 'An old stored theme must be removed'); // Load.
    assert_same(array('store' => 0, 'cookie' => 0, 'shown' => 'light'), $result['refused'], 'The toggle works (auto to light) and stores nothing'); // Refused.
    assert_same(array('store' => 1, 'cookie' => 1, 'shown' => 'light'), $result['accepted'], 'Accepting saves the theme chosen on this page'); // Accepted.
    assert_same(array('store' => 0, 'theme' => null, 'shown' => 'dark'), $result['otherTab'], 'A refusal in another tab stops storing, and the toggle still works'); // Refused elsewhere.
});

test('cookie choice #345: the cookie is "Secure" by the sign-in cookie\'s rule', function (): void // The Secure flag in each environment.
{
    // Ask with each environment, using stand-ins for the two environment functions.
    $answer = g2mlCookieChoiceTest_run(<<<'PHP'
require ENVIRONMENT_FILE; // The real rule.
function g2ml_getEnvironment() { return $GLOBALS['env']; } // The copy being pretended.
$answer = array(); // One answer per case.
$env = 'local'; $answer[] = g2ml_consentCookieSecure(); // A local copy over plain HTTP.
$env = 'production'; $answer[] = g2ml_consentCookieSecure(); // The live site.
$env = 'alpha'; $answer[] = g2ml_consentCookieSecure(); // A test copy over plain HTTP.
$_SERVER['HTTPS'] = 'on'; $answer[] = g2ml_consentCookieSecure(); // A test copy over HTTPS.
PHP);

    // Local no, live yes, test copy only over HTTPS.
    assert_same(array(false, true, false, true), $answer);
});

test('cookie choice #345: script addresses carry a version that follows the file', function (): void // The version on each script address.
{
    // A stand-in web root with one script in it.
    $root = sys_get_temp_dir() . '/g2mlasset' . bin2hex(random_bytes(6));
    mkdir($root . '/js', 0700, true); // The scripts folder.
    file_put_contents($root . '/js/a.js', 'one'); // The first contents.
    require_once dirname(__DIR__, 2) . '/web/_functions/cache_headers.php'; // The real helper.
    $before = null; // The test run's own web root, if it has one.
    if (isset($_SERVER['DOCUMENT_ROOT'])) // There is one to keep.
    {
        $before = $_SERVER['DOCUMENT_ROOT']; // Kept to put back.
    }
    $_SERVER['DOCUMENT_ROOT'] = $root; // Point the helper at the stand-in.
    $first = g2ml_assetURL('/js/a.js'); // The first address.
    file_put_contents($root . '/js/a.js', 'two'); // The file changes.
    $second  = g2ml_assetURL('/js/a.js'); // The address afterwards.
    $missing = g2ml_assetURL('/js/missing.js'); // No such file.
    $_SERVER['DOCUMENT_ROOT'] = $before; // Put the web root back.
    unlink($root . '/js/a.js'); // Tidy the file.
    rmdir($root . '/js'); // Tidy the folder.
    rmdir($root); // Tidy the root.

    assert_true(preg_match('~^/js/a\.js\?v=[0-9a-f]{12}$~', $first) === 1, $first); // The expected shape.
    assert_true($first !== $second, 'A changed file kept its old address'); // New contents, new address.
    assert_same('/js/missing.js', $missing); // The plain address is kept.

    // Both templates ask the helper for their script.
    $header = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_includes/header.php'); // The page head.
    $footer = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_includes/footer.php'); // The page end.
    assert_contains("g2ml_assetURL('/js/theme.js')", $header); // The theme script.
    assert_contains("g2ml_assetURL('/js/cookie-consent.js')", $footer); // The banner script.
});

test('cookie choice #345: removing the reopen request keeps the #fragment', function (): void // The address rewrite in the script.
{
    // The banner script's source (the dashboard copy is checked to match elsewhere).
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/js/cookie-consent.js');

    assert_contains('address.pathname + address.search + address.hash', $script); // All three parts are kept.
});
