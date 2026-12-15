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
 * 🧪 Unit tests — #247 the pieces of account erasure that need no database
 * ============================================================================
 *
 * Covers the functions in web/_functions/data_rights.php that find and replace
 * a person's email address in log text (the database side is covered by
 * tests/integration/erasure_complete_test.php), and checks that seed 080 holds
 * exactly the words the two pages fall back to.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.2.0 — Phase 8 (#247)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php';
require_once dirname(__DIR__, 2) . '/web/_functions/main_site_url.php';

/**
 * Read a repository file.
 */
function g2ml_erasureUnitTest_read(string $relativePath): string
{
    $text = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);

    // Stop with a clear message when the file cannot be read.
    if ($text === false)
    {
        throw new RuntimeException('Cannot read ' . $relativePath);
    }

    return $text;
}

// ============================================================================
// Search terms
// ============================================================================

test('erasure (#247): the search terms are the address and its web-address form, in lower case', function (): void
{
    // The two written forms, then the masked stand-ins newer logs hold (#347).
    assert_same(
        array_merge(['salem874+links@example.com', 'salem874%2blinks%40example.com'], g2ml_logEmailTokens('salem874+links@example.com')),
        g2ml_erasureSearchTerms('  Salem874+Links@Example.COM ')
    );
});

// An empty text, text with no @ and an address already erased must give no search terms.
test('erasure (#247): nothing is searched for when there is no real address', function (): void
{
    assert_same([], g2ml_erasureSearchTerms(''), 'Empty');
    assert_same([], g2ml_erasureSearchTerms('no-at-sign'), 'No @');
    assert_same([], g2ml_erasureSearchTerms('deleted_12@anonymised.go2my.link'), 'An account already erased');
});

// ============================================================================
// Replacing the address in text
// ============================================================================

// The address must be replaced wherever it stands on its own, whatever its capitals.
test('erasure (#247): the address is replaced wherever it stands on its own, whatever its capitals', function (): void
{
    $terms = g2ml_erasureSearchTerms('bob@example.com');

    // Replace in different surroundings: capitals, quotes, a full stop, a web address form and repeated use.
    assert_same('[erased]', g2ml_erasureScrubText('BOB@Example.com', $terms));
    assert_same("Duplicate entry '[erased]' for key", g2ml_erasureScrubText("Duplicate entry 'bob@example.com' for key", $terms));
    assert_same('Sent to [erased].', g2ml_erasureScrubText('Sent to bob@example.com.', $terms), 'A full stop after it ends the address');
    assert_same('/login?email=[erased]&x=1', g2ml_erasureScrubText('/login?email=bob%40example.com&x=1', $terms), 'The web-address form');
    assert_same('[erased], [erased]', g2ml_erasureScrubText('bob@example.com, bob@example.com', $terms), 'Every occurrence');
});

// A different address that merely contains this one must be left alone.
test('erasure (#247): a different address that contains it is left alone', function (): void
{
    $terms = g2ml_erasureSearchTerms('bob@example.com');

    // Each of these other addresses must come back unchanged.
    foreach (['jimbob@example.com', 'jim.bob@example.com', 'bob@example.com.au', 'bob@example.community', 'bob@example.com-mail.net', 'x+bob@example.com'] as $other)
    {
        assert_same($other, g2ml_erasureScrubText($other, $terms), $other . ' is somebody else');
    }
});

// An address that differs only by a character allowed before the @ is somebody else.
test('erasure (#247): an address that only differs by a character allowed before the @ is somebody else (review)', function (): void
{
    $terms = g2ml_erasureSearchTerms('bob@example.com');

    // Every character PHP's FILTER_VALIDATE_EMAIL accepts before the @,
    // apart from letters and digits, put in front of the address. The
    // apostrophe is checked separately below, because it doubles as a quote.
    foreach (str_split('!#$%&*+/=?^_`{|}~.-') as $character)
    {
        $other = $character . 'bob@example.com';
        assert_true(filter_var('x' . $other, FILTER_VALIDATE_EMAIL) !== false, 'x' . $other . ' is a valid address (checks the test itself)');
        assert_same($other, g2ml_erasureScrubText($other, $terms), $other . ' is somebody else');
        assert_same("Duplicate entry '" . $other . "'", g2ml_erasureScrubText("Duplicate entry '" . $other . "'", $terms), $other . ' inside quotes is somebody else');
    }

    assert_same("o'bob@example.com", g2ml_erasureScrubText("o'bob@example.com", $terms), "o'bob is somebody else");
    assert_same("Duplicate entry 'o'bob@example.com'", g2ml_erasureScrubText("Duplicate entry 'o'bob@example.com'", $terms), "o'bob inside quotes is somebody else");
    assert_same("x'bob@example.com", g2ml_erasureScrubText("x'bob@example.com", $terms), "x'bob is somebody else");
    // The known, documented trade-off: an apostrophe with nothing before it
    // is read as an opening quote.
    assert_same("'[erased]", g2ml_erasureScrubText("'bob@example.com", $terms), 'A leading apostrophe is read as a quote');
    assert_same("\xc3\xa9bob@example.com", g2ml_erasureScrubText("\xc3\xa9bob@example.com", $terms), 'A non-ASCII letter before it makes another address');
    assert_same('bob@example.com' . "\xc3\xa9", g2ml_erasureScrubText('bob@example.com' . "\xc3\xa9", $terms), 'A non-ASCII letter after it makes another domain');
});

// Characters that cannot be part of an address must still end it, so it is replaced.
test('erasure (#247): characters that cannot be part of an address still end it, so the address is replaced', function (): void
{
    $terms = g2ml_erasureSearchTerms('bob@example.com');

    // Each of these surroundings must have the address replaced and everything else left as it was.
    foreach (['<bob@example.com>', 'mailto:bob@example.com', '"bob@example.com"', '(bob@example.com)', 'to: bob@example.com!', "'bob@example.com'", 'bob@example.com_'] as $text)
    {
        assert_same(str_replace('bob@example.com', '[erased]', $text), g2ml_erasureScrubText($text, $terms), $text);
    }
});

// The web-address form must be replaced after = or &, but not inside another encoded address.
test('erasure (#247): the web-address form is replaced after = or &, but not inside another encoded address', function (): void
{
    $terms = g2ml_erasureSearchTerms('bob@example.com');

    // Check one case after "&", and two cases where another character comes first and must stay.
    assert_same('/x?a=1&email=[erased]', g2ml_erasureScrubText('/x?a=1&email=bob%40example.com', $terms));
    assert_same('/x?email=o%27bob%40example.com', g2ml_erasureScrubText('/x?email=o%27bob%40example.com', $terms), "o'bob, encoded, is somebody else");
    assert_same('/x?email=x.bob%40example.com', g2ml_erasureScrubText('/x?email=x.bob%40example.com', $terms));
});

// A page address on Lnks.Page must be removed from a web address, only as a whole.
test('erasure (#247): a LinksPage address is removed from a lnks.page web address, only as a whole', function (): void
{
    assert_same('/[erased]', g2ml_erasureScrubPagePath('/salem874', 'salem874'));
    assert_same('/[erased]?utm_source=bio', g2ml_erasureScrubPagePath('/Salem874?utm_source=bio', 'salem874'), 'Capitals and a query');
    assert_same('/[erased]/', g2ml_erasureScrubPagePath('/salem874/', 'salem874'));
    assert_same('/?slug=[erased]&x=1', g2ml_erasureScrubPagePath('/?slug=salem874&x=1', 'salem874'), 'The ?slug= form');
    assert_same('/salem8745', g2ml_erasureScrubPagePath('/salem8745', 'salem874'), 'A longer address is somebody else');
    assert_same('/other?ref=salem874', g2ml_erasureScrubPagePath('/other?ref=salem874', 'salem874'), 'Only the page address itself');
    assert_same('/salem874', g2ml_erasureScrubPagePath('/salem874', ''), 'An empty slug changes nothing');
});

// Characters that mean something in a pattern must be matched literally.
test('erasure (#247): an address with characters that mean something in a pattern is matched literally', function (): void
{
    $terms = g2ml_erasureSearchTerms('a.b+c@ex-ample.com');

    // The plain address is replaced, and a dot is not treated as a wildcard.
    assert_same('[erased]', g2ml_erasureScrubText('a.b+c@ex-ample.com', $terms));
    assert_same('aXb+c@ex-ample.com', g2ml_erasureScrubText('aXb+c@ex-ample.com', $terms), 'The dot is not a wildcard');
});

// Text that is not valid UTF-8 must still be handled.
test('erasure (#247): text that is not valid UTF-8 is still handled', function (): void
{
    $terms = g2ml_erasureSearchTerms('bob@example.com');

    // The bytes that are not valid text must be kept and the address between them replaced.
    assert_same("\xff [erased] \xfe", g2ml_erasureScrubText("\xff bob@example.com \xfe", $terms));
});

// ============================================================================
// JSON log data
// ============================================================================

// JSON values must be cleaned at any depth, with the keys and shape kept.
test('erasure (#247): JSON values are cleaned at any depth, keys and shape are kept', function (): void
{
    $terms = g2ml_erasureSearchTerms('bob@example.com');

    // Clean a JSON text with the address at several depths.
    $result = g2ml_erasureScrubJSONText('{"email":"bob@example.com","empty":{},"list":[1,"to bob@example.com"],"n":{"deep":"BOB@example.com"}}', $terms);

    // Every occurrence must be replaced and nothing else changed.
    assert_same('{"email":"[erased]","empty":{},"list":[1,"to [erased]"],"n":{"deep":"[erased]"}}', $result);
});

// JSON with nothing to change must come back exactly as it was.
test('erasure (#247): JSON with nothing to change is returned exactly as it was', function (): void
{
    $terms = g2ml_erasureSearchTerms('bob@example.com');
    $json  = '{"email": "jimbob@example.com", "n": 1.50}';

    // An unchanged text comes back as it was, and null stays null.
    assert_same($json, g2ml_erasureScrubJSONText($json, $terms));
    assert_same(null, g2ml_erasureScrubJSONText(null, $terms));
});

// The search condition must have one placeholder for each term.
test('erasure (#247): the search condition has one placeholder per term', function (): void
{
    $condition = g2ml_erasureMentionCondition('`x`', 2);

    // Two terms must give two placeholders.
    assert_same('(INSTR(LOWER(`x`), ?) > 0 OR INSTR(LOWER(`x`), ?) > 0)', $condition);
});

// ============================================================================
// Seed 080 and the pages' own English
// ============================================================================

// The %40 form must be found after another %-encoded character, without touching other addresses.
test('erasure (#247): the %40 form is found after another %-encoded character, without touching other addresses (review)', function (): void
{
    $terms = g2ml_erasureSearchTerms('bob@example.com');

    // After these encoded punctuation characters the address is still its own, so it is replaced.
    foreach (['%22', '%2C', '%3C', '%20', '%0A'] as $encoded)
    {
        assert_same('/x?to=' . $encoded . '[erased]%22', g2ml_erasureScrubText('/x?to=' . $encoded . 'bob%40example.com%22', $terms), $encoded . ' before it');
        assert_same('/x/' . $encoded . '[erased]', g2ml_erasureScrubText('/x/' . $encoded . 'bob@example.com', $terms), $encoded . ' before the plain form');
    }

    // After these encoded characters the address belongs to a different one, so it is left alone.
    foreach (['%41', '%2B', '%2b', '%2E', '%5F', '%21', 'o%27'] as $encoded)
    {
        $text = '/x?to=' . $encoded . 'bob%40example.com';
        assert_same($text, g2ml_erasureScrubText($text, $terms), $encoded . ' before it makes another address');
    }

    // An encoded dot carries the domain on, and an encoded comma ends the address.
    assert_same('/x?to=bob%40example.com%2Eau', g2ml_erasureScrubText('/x?to=bob%40example.com%2Eau', $terms), 'An encoded dot carrying the domain on');
    assert_same('/x?to=[erased]%2C', g2ml_erasureScrubText('/x?to=bob%40example.com%2C', $terms), 'An encoded comma after it ends it');
});

// In a web address, "+", "=" and "/" after a name character belong to another address, and "?", "&" and "#" separate.
test('erasure (#247): in a web address, "+", "=" and "/" after a name character belong to another address; "?", "&" and "#" separate (review round 2)', function (): void
{
    $terms = g2ml_erasureSearchTerms('sam@example.com');

    // Those three characters before the name make it another address, so it stays.
    foreach (['jim+', 'x=', 'a/', "o'"] as $before)
    {
        assert_same('/x?' . $before . 'sam@example.com', g2ml_erasureScrubText('/x?' . $before . 'sam@example.com', $terms, true), $before . 'sam@ is somebody else');
    }

    // These three characters separate, so the address is replaced.
    foreach (['?', '&', '#'] as $before)
    {
        assert_same('/x' . $before . '[erased]', g2ml_erasureScrubText('/x' . $before . 'sam@example.com', $terms, true), $before . ' separates');
    }

    // A "/" with nothing before it is not part of an address, and a space ends one.
    assert_same('/[erased]', g2ml_erasureScrubText('/sam@example.com', $terms, true), 'A "/" with nothing before it is not part of an address');
    assert_same('/x?q=a [erased]', g2ml_erasureScrubText('/x?q=a sam@example.com', $terms, true), 'After a space');

    // The %40 form: "=" "&" "+" written as themselves are separators, because
    // an address's own special characters would be %-encoded too.
    assert_same('/x?email=[erased]&y=1', g2ml_erasureScrubText('/x?email=sam%40example.com&y=1', $terms, true));
    assert_same('/x?to=jim%2Bsam%40example.com', g2ml_erasureScrubText('/x?to=jim%2Bsam%40example.com', $terms, true), 'jim+sam encoded is somebody else');

    // Known, documented cost: an address typed as itself straight after
    // "key=" or a path segment is not found.
    assert_same('/x?email=sam@example.com', g2ml_erasureScrubText('/x?email=sam@example.com', $terms, true), 'Not found after key= (documented)');
    assert_same('{"route":"/u/sam@example.com","to":"[erased]"}', g2ml_erasureScrubJSONText('{"route":"/u/sam@example.com","to":"sam@example.com"}', $terms), 'In JSON, a web-address value follows the web rules');
});

// A signed-out row is the person's own only for their own actions naming them.
test('erasure (#247): a signed-out row is the person\'s own only for their own actions naming them', function (): void
{
    $email = 'sam@example.com';

    // Their own sign-up and e-mail rows count, and rows for other kinds of action or other addresses do not.
    assert_true(g2ml_erasureIsOwnSignedOutAction('register', '{"email":"sam@example.com"}', $email));
    assert_true(g2ml_erasureIsOwnSignedOutAction('send_email', '{"recipient":"SAM@example.com","template":"verify_email"}', $email));
    assert_false(g2ml_erasureIsOwnSignedOutAction('redirect', '{"email":"sam@example.com"}', $email), 'A click is somebody else\'s statistics');
    assert_false(g2ml_erasureIsOwnSignedOutAction('login', '{"note":"sam@example.com"}', $email), 'Only the email or recipient value counts');
    assert_false(g2ml_erasureIsOwnSignedOutAction('login', '{"email":"jimsam@example.com"}', $email));
    assert_false(g2ml_erasureIsOwnSignedOutAction('login', null, $email));

    // Only the sign-up and password-reset pages count as the person's own pages.
    assert_true(g2ml_erasureIsOwnSignedOutPage('/register?x=1'));
    assert_true(g2ml_erasureIsOwnSignedOutPage('https://go2my.link/Forgot-Password/'));
    assert_false(g2ml_erasureIsOwnSignedOutPage('/api/v1/urls'));
    assert_false(g2ml_erasureIsOwnSignedOutPage(null));
});

// Null stays null, a short value stays whole, and a long one is cut by characters or by bytes as the column needs.
test('erasure (#247): a value that grows is shortened to fit its column', function (): void
{
    assert_same(null, g2ml_erasureFit(null, 5));
    assert_same('abc', g2ml_erasureFit('abc', 5));
    assert_same('ab', g2ml_erasureFit('abc', 2));
    assert_same("\u{00e9}\u{00e9}", g2ml_erasureFit("\u{00e9}\u{00e9}\u{00e9}", 2), 'Characters, not bytes, for a VARCHAR column');
    assert_same("\u{00e9}", g2ml_erasureFit("\u{00e9}\u{00e9}", 3, true), 'Bytes for a TEXT column, never splitting a character');

    // A path that fills its column must still fit after the longer placeholder replaces the address.
    $terms = g2ml_erasureSearchTerms('a@b.co');
    $path  = '/' . str_repeat('x', 492) . '#a@b.co';
    assert_same(500, strlen($path), 'The test path fills the column');
    $scrubbed = g2ml_erasureFit(g2ml_erasureScrubText($path, $terms, true), 500);
    assert_same(500, mb_strlen($scrubbed), 'Still fits after the longer placeholder');
    assert_false(strpos($scrubbed, 'a@b.co') !== false, 'The address is gone');
});

// JSON that cannot be decoded must still be cleaned, and must never stop the erasure.
test('erasure (#247): JSON that cannot be decoded is still cleaned, never stops the erasure', function (): void
{
    $terms = g2ml_erasureSearchTerms('bob@example.com');
    $deep  = str_repeat('[', 600) . '"bob@example.com"' . str_repeat(']', 600);

    // Clean it: the result must be text, hold no address and still be valid JSON.
    $result = g2ml_erasureScrubJSONText($deep, $terms);
    assert_true(is_string($result) && strpos($result, 'bob@example.com') === false, 'Too deep for PHP, cleaned as text');
    assert_true(json_validate($result, 2147483647), 'Still JSON');
});

// The e-mailed link must use the main site of the environment it runs in.
test('erasure (#247): the e-mailed link uses the main site of the environment it runs in (review round 3)', function (): void
{
    assert_same('https://go2my.link', g2ml_mainSiteBaseURL('production'));
    assert_same('https://alpha.go2my.link', g2ml_mainSiteBaseURL('alpha', 'alpha.admin.go2my.link'));
    assert_same('https://beta.go2my.link', g2ml_mainSiteBaseURL('beta'));
    assert_same('http://g2ml.local:8080', g2ml_mainSiteBaseURL('local', 'g2ml.local:8080'));
    assert_same('https://go2my.link', g2ml_mainSiteBaseURL('local', 'bad host/x'), 'A strange host name is not used');
});

// Only "remove" and "keep" are organisation answers.
test('erasure (#247): only "remove" and "keep" are organisation answers', function (): void
{
    assert_true(g2ml_isValidOrgChoice('remove'));
    assert_true(g2ml_isValidOrgChoice('keep'));
    assert_false(g2ml_isValidOrgChoice(null));
    assert_false(g2ml_isValidOrgChoice('Remove'));
    assert_false(g2ml_isValidOrgChoice(''));
    assert_same('remove', G2ML_ORG_CHOICE_DEFAULT, 'A missing answer counts as remove');
});

// ============================================================================
// Seed 080 and the pages' own English
// ============================================================================

// Seed 080 must hold exactly the new keys, be safe to run twice and match the English where each is used.
test('seed 080 (#247): holds exactly the new keys, safe to run twice, matching the English where each is used', function (): void
{
    $seed = g2ml_erasureUnitTest_read('web/_sql/seeds/080_erasure_complete_translations.sql');

    // Find every English text in the seed, with its key.
    preg_match_all("~\('en-GB', '([a-z0-9_.]+)', '((?:[^']|'')*)'~", $seed, $matches, PREG_SET_ORDER);

    // Collect the English texts by key.
    $rows = [];

    // Keep each text with its quotes written the ordinary way.
    foreach ($matches as $match)
    {
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // Sort the keys found, so they can be compared with the expected list.
    $keys = array_keys($rows);
    sort($keys);

    // The keys that the seed must hold.
    $expectedKeys = [
        'delete.links_address_note', 'delete.org_domains_note', 'delete.org_error_invalid', 'delete.org_help',
        'delete.org_legend', 'delete.org_option_keep', 'delete.org_option_remove', 'delete.org_recheck_note',
        'delete.org_summary_keep', 'delete.org_summary_remove', 'delete.warning_kept_records', 'delete.warning_org_later',
        'legal.privacy_s7_account_notes_erasure', 'legal.privacy_s7_urls_erasure_addresses',
        'org_choice.deadline_note', 'org_choice.description', 'org_choice.done_keep', 'org_choice.done_remove',
        'org_choice.done_remove_later', 'org_choice.done_team',
        'org_choice.email_button', 'org_choice.email_copy_link', 'org_choice.email_expiry', 'org_choice.email_heading',
        'org_choice.email_intro', 'org_choice.email_subject', 'org_choice.error_csrf', 'org_choice.error_expired',
        'org_choice.error_invalid', 'org_choice.error_rate_limit', 'org_choice.form_heading', 'org_choice.heading',
        'org_choice.intro', 'org_choice.submit', 'org_choice.title',
    ];
    sort($expectedKeys);
    assert_same($expectedKeys, $keys);
    assert_contains("('gdpr.org_choice_wait_days', 'System', NULL, '30', '30',", $seed, 'The waiting period setting, 30 days');
    assert_contains("('security.org_choice_max_per_ip_per_hour', 'System', NULL, '10', '10',", $seed, 'The page limit setting');
    assert_contains("('gdpr.org_choice_send_retry_days', 'System', NULL, '7', '7',", $seed, 'The e-mail retry setting, 7 days (D-047)');
    assert_contains('INSERT IGNORE INTO `tblTranslations`', $seed);
    assert_contains('ON DUPLICATE KEY UPDATE', $seed, 'The settings keep a value already chosen');

    // The English written in the PHP source, with its quotes escaped.
    $inSource = function (string $key) use ($rows): string
    {
        return str_replace("'", "\\'", $rows[$key]);
    };

    // Read the privacy policy page.
    $privacy = g2ml_erasureUnitTest_read('web/Go2My.Link/public_html/pages/legal/privacy/index.php');

    // Since #253 the account row is filled from the settings (its wording is
    // compared with this seed in legal_facts_test.php).
    assert_contains("g2ml_privacyRetentionText('legal.privacy_retention_account_notes_v2'", $privacy); // Worded again by seed 134 (#356).

    // Check one key against the privacy policy page.
    $key = 'legal.privacy_s7_urls_erasure_addresses';
    assert_contains("__('" . $key . "')", $privacy);
    assert_contains("echo '" . $inSource($key) . "';", $privacy, 'The Privacy Policy\'s English differs from the seed for ' . $key);

    // The two old sentences must not be used any more.
    assert_false(strpos($privacy, "__('legal.privacy_s7_account_notes_links')") !== false, 'The old, untrue sentence is no longer used');
    assert_false(strpos($privacy, "__('legal.privacy_s7_urls_erasure')") !== false, 'The old short-links sentence is no longer used');

    // Read the Delete Account page.
    $delete = g2ml_erasureUnitTest_read('web/Go2My.Link/_admin/public_html/pages/privacy/delete/index.php');

    // The page must call each of these keys and hold the same English as the seed.
    foreach (['delete.links_address_note', 'delete.org_help', 'delete.org_domains_note', 'delete.org_recheck_note'] as $key)
    {
        assert_contains("__('" . $key . "')", $delete);
        assert_contains("echo '" . $inSource($key) . "';", $delete, 'The Delete Account page\'s English differs from the seed for ' . $key);
    }

    // #356: the two sentences about what is kept and anonymised are worded again by seed 134, under new names; the page and the seed must agree.
    $newer = g2ml_erasureUnitTest_read('web/_sql/seeds/134_erasure_and_contact_wording.sql');

    // The two newer sentences must match seed 134.
    foreach (['delete.warning_kept_records_v2', 'delete.warning_analytics_v2'] as $key)
    {
        assert_same(1, preg_match("/\\('en-GB', '" . preg_quote($key, '/') . "', '((?:[^']|'')*)',/", $newer, $found), 'Seed 134 has ' . $key);
        $english = str_replace("''", "'", $found[1]);
        assert_contains("__('" . $key . "')", $delete);
        assert_contains("echo '" . str_replace("'", "\\'", $english) . "';", $delete, 'The Delete Account page\'s English differs from seed 134 for ' . $key);
        assert_false(str_contains($english, 'nothing that identifies you'), $key);
        assert_contains('Records of things other people did to you, such as a role change or being removed from an organisation, keep your account number among their details.', $english);
    }
    assert_false(str_contains($delete, "__('delete.warning_kept_records')"), 'The old sentence is no longer used');
    assert_false(str_contains($delete, "__('delete.warning_analytics')"), 'The old sentence is no longer used');

    // The Delete Account page must hold the two choices and their wording from the seed.
    assert_contains("'remove' => '" . $inSource('delete.org_option_remove') . "'", $delete);
    assert_contains("'keep'   => '" . $inSource('delete.org_option_keep') . "'", $delete);
    assert_contains("__('delete.org_legend'", $delete);
    assert_contains("__('delete.warning_org_later'", $delete);

    // Read the organisation-choice page.
    $page = g2ml_erasureUnitTest_read('web/Go2My.Link/public_html/pages/organisation-choice/index.php');

    // done_remove_later and error_expired are no longer shown: their sentences left out the checks of #379 (D-119); see seed 122.
    foreach (['org_choice.deadline_note', 'org_choice.submit', 'org_choice.done_remove', 'org_choice.done_team', 'org_choice.done_keep', 'org_choice.error_invalid', 'org_choice.error_rate_limit', 'org_choice.error_csrf', 'org_choice.form_heading', 'delete.org_domains_note'] as $key)
    {
        assert_contains("__('" . $key . "')", $page);
        assert_contains("'" . $inSource($key) . "'", $page, 'The organisation-choice page\'s English differs from the seed for ' . $key);
    }

    // Read the e-mail template.
    $mail = g2ml_erasureUnitTest_read('web/_includes/email_templates/org_choice_request.php');

    // Each e-mail text must match the seed.
    foreach (['org_choice.email_heading', 'org_choice.email_button', 'org_choice.email_copy_link'] as $key)
    {
        assert_contains("= '" . $inSource($key) . "';", $mail, 'The e-mail\'s English differs from the seed for ' . $key);
    }

    // Read the data rights functions file.
    $functions = g2ml_erasureUnitTest_read('web/_functions/data_rights.php');
    assert_contains("'remove' => '" . $inSource('delete.org_summary_remove') . "'", $functions);
    assert_contains("'keep'   => '" . $inSource('delete.org_summary_keep') . "'", $functions);
    assert_contains("'error' => '" . $inSource('delete.org_error_invalid') . "'", $functions);

    // No other seed file may define the same keys.
    foreach (glob(dirname(__DIR__, 2) . '/web/_sql/seeds/*.sql') as $other)
    {
        if (basename($other) === '080_erasure_complete_translations.sql')
        {
            continue;
        }

        // Check each key in the other seed file.
        foreach ($keys as $key)
        {
            assert_false(strpos((string) file_get_contents($other), "'en-GB', '" . $key . "'") !== false, basename($other) . ' also defines ' . $key);
        }
    }
});
