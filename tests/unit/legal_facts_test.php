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
 * 🧪 Unit tests — the Privacy Policy's retention wording (#253)
 * ============================================================================
 *
 * Every choice of wording, the numbers put into it, and checks on the source
 * text: the seed holds the same English as the code, the page uses the new
 * keys, and a new install has the clean-up switched off.
 *
 * WHAT THESE CANNOT DO: read settings or show the page. That is done in
 * tests/integration/retention_launch_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #253
 * ============================================================================
 */

// Types are checked strictly.
declare(strict_types=1);

// The functions under test.
require_once dirname(__DIR__, 2) . '/web/_functions/legal_facts.php';

/**
 * Read a file given relative to the repository root.
 */
function g2mlLegalUnit_read(string $relativePath): string
{
    // The full path of the file.
    $path = dirname(__DIR__, 2) . '/' . $relativePath;

    // A missing file is a failure, not an empty text.
    assert_true(is_file($path), 'File not found: ' . $relativePath);

    // The whole file.
    return (string) file_get_contents($path);
}

/**
 * The facts as they are at launch, with any of them replaced.
 */
function g2mlLegalUnit_facts(array $changes = []): array
{
    // array_merge() lets the later list win.
    return array_merge([
        'enforcementOn' => true,
        'timerOn'       => true,
        'pageLoadOn'    => true,
        'erasureOn'     => true,
        'ipDays'        => 90,
        'purgeDays'     => 0,
        'graceDays'     => 30,
        'exportHours'   => 48,
        'apiDays'       => 30,
        'geoOn'         => false,
        // The three periods of #346, at their defaults.
        'errorDays'      => 90,
        // Invitations.
        'invitationDays' => 30,
        // Cookie choices.
        'consentYears'   => 6,
        // Months saved contact messages are kept (#352).
        'contactMonths'  => 12,
    ], $changes);
}

/**
 * The key chosen for a base name (without the shared start) and some changes.
 */
function g2mlLegalUnit_key(string $base, array $changes = []): string
{
    // The start every new key shares.
    $start = 'legal.privacy_retention_';

    // The chosen key with that start taken off again.
    return substr(g2ml_privacyRetentionKey($start . $base, g2mlLegalUnit_facts($changes)), strlen($start));
}

test('retention wording (#253): the numbers come from the facts', function (): void
{
    // Unusual numbers, so a typed-in one would be noticed.
    $facts = g2mlLegalUnit_facts(['ipDays' => 7, 'purgeDays' => 400, 'graceDays' => 14, 'exportHours' => 12, 'apiDays' => 5, 'errorDays' => 3, 'invitationDays' => 4, 'consentYears' => 2, 'contactMonths' => 11]);

    // The result must equal what is expected.
    assert_same(
        ['ip_days' => 7, 'purge_days' => 400, 'grace_days' => 14, 'export_hours' => 12, 'api_days' => 5, 'error_days' => 3, 'invitation_days' => 4, 'consent_years' => 2, 'contact_months' => 11],
        g2ml_privacyRetentionReplacements($facts)
    );
    // Deletion switched on shows its own number of days.
    assert_same('About 400 days', g2ml_privacyRetentionText('legal.privacy_retention_activity_period', $facts));
    // This text must be present.
    assert_contains('Duration of account + at least 14 days', g2ml_privacyRetentionText('legal.privacy_retention_account_period', $facts));
});

test('retention wording (#253): the click rows say enforced, switched off, kept or deleted', function (): void
{
    // Take each value in turn.
    foreach (['clicks_period', 'clicks_notes'] as $base)
    {
        // The result must equal what is expected.
        assert_same($base, g2mlLegalUnit_key($base));
        // The result must equal what is expected.
        assert_same($base . '_pending', g2mlLegalUnit_key($base, ['enforcementOn' => false]));
        // No period: kept with no time limit, whether or not the job runs.
        assert_same($base . '_kept', g2mlLegalUnit_key($base, ['enforcementOn' => false, 'ipDays' => 0]));
        // No period, but whole records are deleted.
        assert_same($base . '_purged', g2mlLegalUnit_key($base, ['ipDays' => 0, 'purgeDays' => 200]));
        // Switched on, but neither a timer nor a page visit may start it.
        assert_same($base . '_pending', g2mlLegalUnit_key($base, ['timerOn' => false, 'pageLoadOn' => false]));
        // Either one of the two is enough.
        assert_same($base, g2mlLegalUnit_key($base, ['timerOn' => false]));
        // The result must equal what is expected.
        assert_same($base, g2mlLegalUnit_key($base, ['pageLoadOn' => false]));
        // The result must equal what is expected.
        assert_same($base . '_kept', g2mlLegalUnit_key($base, ['ipDays' => 0]));
    }
});

test('retention wording (#253): the activity log rows say deleted only when the delete step really runs', function (): void
{
    // Take each value in turn.
    foreach (['activity_period', 'activity_notes_v2'] as $base)
    {
        // The result must equal what is expected.
        assert_same($base . '_kept', g2mlLegalUnit_key($base));
        // The result must equal what is expected.
        assert_same($base . '_purged', g2mlLegalUnit_key($base, ['purgeDays' => 365]));
        // The same number of days as for IP addresses is allowed.
        assert_same($base . '_purged', g2mlLegalUnit_key($base, ['purgeDays' => 90]));
        // Shorter: the job skips the step.
        assert_same($base . '_kept', g2mlLegalUnit_key($base, ['purgeDays' => 89]));
        // The result must equal what is expected.
        assert_false(str_ends_with(g2mlLegalUnit_key($base, ['purgeDays' => 365, 'enforcementOn' => false]), '_purged'));
        // Page visits never run the delete step (#256).
        assert_same($base . '_kept', g2mlLegalUnit_key($base, ['purgeDays' => 365, 'timerOn' => false]));
    }

    // Nothing removed by age: the note says IP address and browser details stay.
    foreach ([['ipDays' => 0], ['enforcementOn' => false]] as $changes)
    {
        // The "everything kept" note.
        assert_same('activity_notes_v2_kept_all', g2mlLegalUnit_key('activity_notes_v2', $changes));
    }
});

test('retention wording (#253): the IP address line, export files and other records', function (): void
{
    // Removed by age, without and with the location sentence.
    assert_same('ip_collected_nogeo', g2mlLegalUnit_key('ip_collected'));
    // With it.
    assert_same('ip_collected', g2mlLegalUnit_key('ip_collected', ['geoOn' => true]));
    // A period is set but the job is off.
    assert_same('ip_collected_pending_nogeo', g2mlLegalUnit_key('ip_collected', ['enforcementOn' => false]));
    // With the location sentence.
    assert_same('ip_collected_pending', g2mlLegalUnit_key('ip_collected', ['enforcementOn' => false, 'geoOn' => true]));
    // No period.
    assert_same('ip_collected_kept_nogeo', g2mlLegalUnit_key('ip_collected', ['ipDays' => 0]));
    // With the location sentence.
    assert_same('ip_collected_kept', g2mlLegalUnit_key('ip_collected', ['ipDays' => 0, 'geoOn' => true]));
    // No period, whole records deleted.
    assert_same('ip_collected_purged_nogeo', g2mlLegalUnit_key('ip_collected', ['ipDays' => 0, 'purgeDays' => 200]));
    // With the location sentence.
    assert_same('ip_collected_purged', g2mlLegalUnit_key('ip_collected', ['ipDays' => 0, 'purgeDays' => 200, 'geoOn' => true]));
    // The result must equal what is expected.
    assert_same('exports_notes', g2mlLegalUnit_key('exports_notes'));
    // Export files are deleted even when the IP period is 0.
    assert_same('exports_notes', g2mlLegalUnit_key('exports_notes', ['ipDays' => 0]));
    // The result must equal what is expected.
    assert_same('exports_notes_pending', g2mlLegalUnit_key('exports_notes', ['enforcementOn' => false]));
    // The result must equal what is expected.
    assert_same('network_notes', g2mlLegalUnit_key('network_notes'));
    // The result must equal what is expected.
    assert_same('network_notes_api_kept', g2mlLegalUnit_key('network_notes', ['apiDays' => 0]));
    // The result must equal what is expected.
    assert_same('urls', g2mlLegalUnit_key('urls', ['enforcementOn' => false]));
});

test('retention wording (#253): only true, 1 and "1" switch the location sentence on', function (): void
{
    // Take each value in turn.
    foreach ([true, 1, '1'] as $on)
    {
        // This must be so.
        assert_true(g2ml_privacyRetentionSwitchIsOn($on));
    }

    // Take each value in turn.
    foreach ([false, 0, '0', null, 'true', 2] as $off)
    {
        // This must not be so.
        assert_false(g2ml_privacyRetentionSwitchIsOn($off));
    }
});

test('retention wording (#253): every choice has a text, and no {name} place is left unfilled', function (): void
{
    // Set $texts for the checks below.
    $texts = g2ml_privacyRetentionTexts();
    // Every base name the page asks for.
    $page = g2mlLegalUnit_read('web/Go2My.Link/public_html/pages/legal/privacy/index.php');
    // Collect every match from the text.
    preg_match_all("/g2ml_privacyRetentionText\\('([a-z0-9_.]+)'/", $page, $found);
    // This must be so.
    assert_true(count($found[1]) >= 18);
    // Set $used for the checks below.
    $used = [];

    // Every combination of the switches and the edge values.
    foreach ([true, false] as $enforcement)
    {
        // Take each value in turn.
        foreach ([true, false] as $timer)
        {
            // Take each value in turn.
            foreach ([0, 90] as $ipDays)
            {
                // Take each value in turn.
                foreach ([0, 365] as $other)
                {
                    // Take each value in turn.
                    foreach ([true, false] as $geo)
                    {
                        // Set $facts for the checks below.
                        $facts = g2mlLegalUnit_facts(['enforcementOn' => $enforcement, 'timerOn' => $timer, 'pageLoadOn' => false, 'erasureOn' => $timer, 'ipDays' => $ipDays, 'purgeDays' => $other, 'apiDays' => $other, 'geoOn' => $geo, 'errorDays' => $other, 'invitationDays' => $other, 'consentYears' => $ipDays, 'contactMonths' => $other]);

                        // Take each value in turn.
                        foreach ($found[1] as $base)
                        {
                            // Set $key for the checks below.
                            $key = g2ml_privacyRetentionKey($base, $facts);
                            // Every chosen key has a text.
                            assert_true(isset($texts[$key]), 'No text for ' . $key);
                            // Remember that this text can be shown.
                            $used[$key] = true;
                            // No {name} place may be left in the text.
                            assert_same(0, preg_match('/\{[a-z_]+\}/', g2ml_privacyRetentionText($base, $facts)), $key);
                        }
                    }
                }
            }
        }
    }

    // Every text for "nothing is removed" says there is no time limit.
    foreach (['ip_collected_kept', 'ip_collected_pending', 'clicks_notes_kept', 'clicks_notes_pending', 'activity_notes_v2_kept_all'] as $name)
    {
        // The plain statement.
        assert_contains('with no time limit', $texts['legal.privacy_retention_' . $name]);
        // About both kinds of detail.
        assert_contains('IP address', $texts['legal.privacy_retention_' . $name]);
        // The second kind.
        assert_contains('browser details', $texts['legal.privacy_retention_' . $name]);
    }

    // No text is written that nothing can show.
    assert_same([], array_values(array_diff(array_keys($texts), array_keys($used))));
});

test('retention wording (#253): seed 094 holds exactly the texts in the code', function (): void
{
    // Set $seed for the checks below.
    $seed = g2mlLegalUnit_read('web/_sql/seeds/094_privacy_retention_translations.sql');
    // Collect every match from the text.
    preg_match_all("/\\('en-GB', '([a-z0-9_.]+)', '((?:[^']|'')*)',/", $seed, $matches, PREG_SET_ORDER);
    // Set $rows for the checks below.
    $rows = [];

    // Take each value in turn.
    foreach ($matches as $match)
    {
        // Keep this row.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // The rows #346 added are in seed 098.
    preg_match_all("/\\('en-GB', '(legal\\.privacy_retention_[a-z0-9_]+)', '((?:[^']|'')*)',/", g2mlLegalUnit_read('web/_sql/seeds/098_old_record_periods.sql'), $later, PREG_SET_ORDER);

    // Take each value in turn.
    foreach ($later as $match)
    {
        // No row may be in both seeds.
        assert_false(isset($rows[$match[1]]), 'In both seeds: ' . $match[1]);
        // Keep this row.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // The rows #352 added are in seed 099.
    preg_match_all("/\\('en-GB', '(legal\\.privacy_retention_[a-z0-9_]+)', '((?:[^']|'')*)',/", g2mlLegalUnit_read('web/_sql/seeds/099_contact_messages.sql'), $contact, PREG_SET_ORDER);

    // Take each value in turn.
    foreach ($contact as $match)
    {
        // No row may be in two seeds.
        assert_false(isset($rows[$match[1]]), 'In two seeds: ' . $match[1]);
        // Keep this row.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // Seed 103 (#347) replaces the words of some of those rows.
    preg_match_all("/\\('en-GB', '(legal\\.privacy_retention_[a-z0-9_]+)', '((?:[^']|'')*)',/", g2mlLegalUnit_read('web/_sql/seeds/103_masked_log_address_words.sql'), $replaced, PREG_SET_ORDER);

    // Take each value in turn.
    foreach ($replaced as $match)
    {
        // It must replace a row that exists.
        assert_true(isset($rows[$match[1]]), 'Not an earlier row: ' . $match[1]);
        // Keep the newer words.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // Seed 107 (#348) replaces the words of the activity log rows again.
    preg_match_all("/\\('en-GB', '(legal\\.privacy_retention_[a-z0-9_]+)', '((?:[^']|'')*)',?/", g2mlLegalUnit_read('web/_sql/seeds/107_security_record_words.sql'), $newest, PREG_SET_ORDER);

    // All three of those rows.
    assert_same(3, count($newest));

    // Take each value in turn.
    foreach ($newest as $match)
    {
        // It must replace a row that exists.
        assert_true(isset($rows[$match[1]]), 'Not an earlier row: ' . $match[1]);
        // Keep the newer words.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // #346 replaced these two rows of seed 094; they are left there, unused.
    unset($rows['legal.privacy_retention_other_notes'], $rows['legal.privacy_retention_other_notes_api_kept']);

    // Seed 134 (#356, #373) has new wording under new "_v2" names; the eight older rows stay in the database, unused.
    preg_match_all("/\\('en-GB', '(legal\\.privacy_retention_[a-z0-9_]+)', '((?:[^']|'')*)',/", g2mlLegalUnit_read('web/_sql/seeds/134_erasure_and_contact_wording.sql'), $v2, PREG_SET_ORDER);

    // The eight rows: two for the account text, three for the activity log text, three for the contact messages text.
    assert_same(8, count($v2));

    // Take each value in turn.
    foreach ($v2 as $match)
    {
        // It must be a new name, not a replacement.
        assert_false(isset($rows[$match[1]]), 'Not a new name: ' . $match[1]);
        // Keep the new words.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
        // The old key it replaces is no longer in the code.
        unset($rows[str_replace('_v2', '', $match[1])]);
    }
    // The order the texts are written in does not matter.
    $texts = g2ml_privacyRetentionTexts();
    // Sort both by key: https://www.php.net/manual/en/function.ksort.php
    ksort($texts);
    // The same for the seeds.
    ksort($rows);
    // The result must equal what is expected.
    assert_same($texts, $rows);
    // This text must be present.
    assert_contains('INSERT IGNORE INTO `tblTranslations`', $seed);
});

test('retention wording (#253, #356): both account texts keep the statements of the #247 text about organisations and links, and say what erasure keeps', function (): void
{
    // Set $seed for the checks below.
    $seed = g2mlLegalUnit_read('web/_sql/seeds/080_erasure_complete_translations.sql');
    // The older row must be found exactly once.
    assert_same(1, preg_match("/\\('en-GB', 'legal\\.privacy_s7_account_notes_erasure', '((?:[^']|'')*)',/", $seed, $match));
    // The older English.
    $old = str_replace("''", "'", $match[1]);
    // Everything from the organisation statement onwards.
    $tail = substr($old, (int) strpos($old, 'If you are the only member of an organisation'));

    // Both wordings.
    foreach (['legal.privacy_retention_account_notes_v2', 'legal.privacy_retention_account_notes_v2_waiting'] as $key)
    {
        // Set $text for the checks below.
        $text = g2ml_privacyRetentionTexts()[$key];
        // The text must end with the same statements.
        assert_true(str_ends_with($text, $tail), $key);
        // The untrue promise is gone (#356).
        assert_false(str_contains($text, 'only with everything that identifies you removed'), $key);
        // What the code keeps is said: the account number on records of things done to other people's accounts.
        assert_contains("except on records of things you did to other people's accounts, memberships or links", $text);
        // The details written with each record are kept.
        assert_contains('The details of what was done, written inside each record (for example which link, organisation or role), are kept.', $text);
        // So is the account number inside records of things other people did to the person.
        assert_contains('Records of things other people did to you, such as changing your role in an organisation or removing you from one, also keep your account number among their details.', $text);
        // The overstatement is gone.
        assert_false(str_contains($text, 'The other details written with each record are kept.'), $key);
        // The click sentence names everything a click keeps.
        assert_contains('the type of device, the page you came from, how the link was reached (such as a QR code scan) and any tracking tags', $text);
        // The cookie choice and erasure request records still carry the account number.
        assert_contains('with your account number but without your IP address or browser details', $text);
        assert_contains('the record of your request to be erased, with your account number', $text);
    }
});

test('retention wording (#356): the activity log rows point to the account data row instead of promising removal', function (): void
{
    // Every wording of the row.
    foreach (['_kept', '_kept_all', '_purged'] as $ending)
    {
        // Set $text for the checks below.
        $text = g2ml_privacyRetentionTexts()['legal.privacy_retention_activity_notes_v2' . $ending];
        // The promise is gone.
        assert_false(str_contains($text, 'the details that identify you are removed'), $ending);
        // The pointer is there.
        assert_contains('If your account is erased, what is removed from these records and what is kept is described in the account data row.', $text);
    }
});

test('retention wording (#373): the contact messages row says the activity records hold the IP address', function (): void
{
    // Every ending.
    foreach (['', '_pending', '_kept'] as $ending)
    {
        // Set $text for the checks below.
        $text = g2ml_privacyRetentionTexts()['legal.privacy_retention_messages_notes_v2' . $ending];
        // The flat denial is gone.
        assert_false(str_contains($text, 'We do not store your IP address or browser details with it.'), $ending);
        // The saved message holds none, and the activity records do.
        assert_contains('The saved message itself holds no IP address or browser details. Sending the form also writes records in our activity log, which do hold them;', $text);
        assert_contains('Section 2.7', $text);
    }
});

test('retention wording (#253): erasure is promised only when the job really erases', function (): void
{
    // The three texts about erasure.
    foreach (['account_period', 'account_notes_v2', 'deletion'] as $base)
    {
        // Really erasing.
        assert_same($base, g2mlLegalUnit_key($base));
        // Not really erasing.
        assert_same($base . '_waiting', g2mlLegalUnit_key($base, ['erasureOn' => false]));
        // Whatever the wording, no promise to finish within the grace period.
        assert_false(str_contains(g2ml_privacyRetentionTexts()['legal.privacy_retention_' . $base], 'within {grace_days}'));
    }

    // The waiting texts say nobody is being erased.
    assert_contains('not being erased automatically', g2ml_privacyRetentionTexts()['legal.privacy_retention_account_notes_v2_waiting']);
    // The same for requests.
    assert_contains('not being carried out automatically', g2ml_privacyRetentionTexts()['legal.privacy_retention_deletion_waiting']);
});

test('retention wording (#253): what can run needs a token and every erasure setting', function (): void
{
    // Everything in place.
    assert_same(['timerOn' => true, 'pageLoadOn' => true, 'erasureOn' => true], g2ml_privacyRetentionAbilities(true, true, 500, 'live', true));
    // No token: no timer, so no erasure; page visits still clean up.
    assert_same(['timerOn' => false, 'pageLoadOn' => true, 'erasureOn' => false], g2ml_privacyRetentionAbilities(true, false, 500, 'live', true));
    // Timed jobs off.
    assert_false(g2ml_privacyRetentionAbilities(false, true, 500, 'live', true)['timerOn']);
    // Page visits closed.
    assert_false(g2ml_privacyRetentionAbilities(true, true, 0, 'live', true)['pageLoadOn']);

    // Erasure off, and practice mode, erase nobody.
    foreach (['disabled', 'dry-run'] as $mode)
    {
        // No erasure.
        assert_false(g2ml_privacyRetentionAbilities(true, true, 500, $mode, true)['erasureOn']);
    }

    // No usable account recorded.
    assert_false(g2ml_privacyRetentionAbilities(true, true, 500, 'live', false)['erasureOn']);
});

test('retention numbers (#253): the waiting period is limited in one place', function (): void
{
    // Value => days.
    foreach ([['30', 30], [14, 14], [365, 365], [0, 30], [-1, 30], [366, 30], ['x', 30], [null, 30]] as $case)
    {
        // The shared function.
        assert_same($case[1], g2ml_retentionGraceDays($case[0]));
        // The job reads it the same way.
        assert_same($case[1], g2ml_cronEffectiveGraceDays($case[0]));
    }

    // The request, the Delete Account page and the policy use it.
    foreach (['web/_functions/data_rights.php', 'web/Go2My.Link/_admin/public_html/pages/privacy/delete/index.php', 'web/_functions/legal_facts.php'] as $file)
    {
        // Each calls the shared function.
        assert_contains('g2ml_retentionGraceDays(', g2mlLegalUnit_read($file));
    }
});

test('retention wording (#253): a token counts only when a call could match it', function (): void
{
    // A hash made on the staff screen.
    assert_true(g2ml_privacyRetentionTokenUsable(str_repeat('a', 64), null));
    // An older token of 32 characters.
    assert_true(g2ml_privacyRetentionTokenUsable(null, str_repeat('b', 32)));
    // Nothing stored.
    assert_false(g2ml_privacyRetentionTokenUsable(null, null));
    // Too short.
    assert_false(g2ml_privacyRetentionTokenUsable(null, 'short'));
    // A damaged hash refuses everyone, even with an older token present.
    assert_false(g2ml_privacyRetentionTokenUsable('damaged', str_repeat('b', 32)));
});

test('retention numbers (#253): API record days and export hours are limited in one place', function (): void
{
    // Value => days.
    foreach ([['30', 30], [0, 0], [-5, 0], [99999, 3650], ['x', 30], [null, 30]] as $case)
    {
        // The limited number.
        assert_same($case[1], g2ml_retentionApiLogDays($case[0]));
    }

    // Value => hours.
    foreach ([['48', 48], [0, 1], [-5, 1], [99999, 8760], ['x', 48], [null, 48]] as $case)
    {
        // The limited number.
        assert_same($case[1], g2ml_retentionExportHours($case[0]));
    }

    // The acting code and the page use the shared functions.
    assert_contains("g2ml_retentionApiLogDays(getSetting('api.request_log_retention_days'", g2mlLegalUnit_read('web/_functions/api_ratelimit.php'));

    // The place that acts on the export hours calls the shared function. The
    // clean-up goes by each row's stored expiry time; stray files with no row
    // have their own fixed age (#366).
    assert_contains("g2ml_retentionExportHours(getSetting('compliance.data_export_expiry_hours'", g2mlLegalUnit_read('web/_functions/data_rights.php'));

    // The page's reader does too.
    $facts = g2mlLegalUnit_read('web/_functions/legal_facts.php');
    // Days.
    assert_contains('g2ml_retentionApiLogDays(', $facts);
    // Hours.
    assert_contains('g2ml_retentionExportHours(', $facts);
});

test('retention wording (#253): the page no longer uses the old typed-in sentences', function (): void
{
    // Set $page for the checks below.
    $page = g2mlLegalUnit_read('web/Go2My.Link/public_html/pages/legal/privacy/index.php');
    // This text must be present.
    assert_contains("'legal.privacy_retention_clicks_notes'", $page);

    // Set $old for the checks below.
    $old = ['s2_usage_ip', 's7_account_period', 's7_account_notes_erasure', 's7_urls_period', 's7_urls_notes', 's7_clicks_period', 's7_clicks_notes', 's7_activity_period', 's7_activity_notes', 's7_deletion'];

    // Take each value in turn.
    foreach ($old as $name)
    {
        // This must not be so.
        assert_false(str_contains($page, "'legal.privacy_" . $name . "'"), 'The old key is still used: ' . $name);
    }
});

test('retention (#253): a new install has the clean-up off, nothing anonymised by age or deleted', function (): void
{
    // Set $seed for the checks below.
    $seed = g2mlLegalUnit_read('web/_sql/seeds/020_cron_gdpr_settings.sql');
    // This text must be present.
    assert_contains("('retention.enforcement_enabled', 'System', NULL, '0', '0',", $seed);
    // This text must be present.
    assert_contains("('retention.activity_log_anonymise_days', 'System', NULL, '0', '0',", $seed);
    // This text must be present.
    assert_contains("('retention.activity_log_purge_days', 'System', NULL, '0', '0',", $seed);
    // The other switches are still off.
    assert_contains("('cron.enabled', 'System', NULL, '0', '0',", $seed);
    // This text must be present.
    assert_contains("('gdpr.deletion_job_enabled', 'System', NULL, '0', '0',", $seed);
    // Re-applying the seed never changes a value already chosen.
    assert_contains("ON DUPLICATE KEY UPDATE\n    `settingDescription` = VALUES(`settingDescription`);", $seed);
});

test('retention numbers (#346): 0, a missing value and anything unreadable mean never', function (): void
{
    // Value => period.
    foreach ([['90', 90], [30, 30], [0, 0], ['0', 0], [-1, 0], ['x', 0], ['', 0], [null, 0], [true, 0], [99999, 3650]] as $case)
    {
        // The limited number.
        assert_same($case[1], g2ml_retentionPeriod($case[0], G2ML_RETENTION_MAX_DAYS));
    }

    // Years have their own limit.
    assert_same(100, g2ml_retentionPeriod(5000, G2ML_RETENTION_MAX_YEARS));
});

test('retention wording (#346): each of the three rows is right with the clean-up on, off, impossible to start, and at 0', function (): void
{
    // Row name => the fact holding its period.
    foreach (['faults' => 'errorDays', 'invitations' => 'invitationDays', 'consent' => 'consentYears', 'messages' => 'contactMonths'] as $row => $fact)
    {
        // The messages row words its note cell as messages_notes_v2; the others use _notes.
        if ($row === 'messages') // The messages row.
        {
            $noteCell = $row . '_notes_v2'; // Its note cell has the second wording.
        }
        else // Any other row.
        {
            $noteCell = $row . '_notes'; // Its note cell has the plain name.
        }

        // Both cells of the row.
        foreach ([$row . '_period', $noteCell] as $base) // Seed 134 (#373) worded the messages note again, as messages_notes_v2.
        {
            // Deleted: by timer, by page visit, or both.
            assert_same($base, g2mlLegalUnit_key($base));
            // Page visits alone are enough.
            assert_same($base, g2mlLegalUnit_key($base, ['timerOn' => false]));
            // A timer alone is enough.
            assert_same($base, g2mlLegalUnit_key($base, ['pageLoadOn' => false]));
            // Switched off.
            assert_same($base . '_pending', g2mlLegalUnit_key($base, ['enforcementOn' => false]));
            // Nothing can start it.
            assert_same($base . '_pending', g2mlLegalUnit_key($base, ['timerOn' => false, 'pageLoadOn' => false]));
            // 0 means never, running or not.
            assert_same($base . '_kept', g2mlLegalUnit_key($base, [$fact => 0]));
            // The same when switched off.
            assert_same($base . '_kept', g2mlLegalUnit_key($base, [$fact => 0, 'enforcementOn' => false]));
        }
    }

    // The printed periods carry the numbers set.
    assert_same('Days kept: 7', g2ml_privacyRetentionText('legal.privacy_retention_faults_period', g2mlLegalUnit_facts(['errorDays' => 7])));
    // Invitations.
    assert_same('Days kept after expiry: 8', g2ml_privacyRetentionText('legal.privacy_retention_invitations_period', g2mlLegalUnit_facts(['invitationDays' => 8])));
    // Contact messages (#352).
    assert_same('Months kept: 10', g2ml_privacyRetentionText('legal.privacy_retention_messages_period', g2mlLegalUnit_facts(['contactMonths' => 10])));
    // Cookie choices.
    assert_same('Years kept: 9', g2ml_privacyRetentionText('legal.privacy_retention_consent_period', g2mlLegalUnit_facts(['consentYears' => 9])));
});

test('retention (#346): seed 098 holds the defaults of D-062 and never overwrites a chosen period', function (): void
{
    // The seed.
    $seed = g2mlLegalUnit_read('web/_sql/seeds/098_old_record_periods.sql');

    // Setting => default.
    foreach (['error_log_days' => '90', 'dead_invitation_days' => '30', 'consent_record_years' => '6'] as $name => $default)
    {
        // The row.
        assert_contains("('retention." . $name . "', 'System', NULL, '" . $default . "', '" . $default . "',", $seed);
    }

    // Safe to run again.
    assert_contains('INSERT IGNORE INTO `tblSettings`', $seed);
    // The switch is not touched.
    assert_false(str_contains($seed, "('retention.enforcement_enabled'"));
});

test('seed 134 (#356, #373): eleven new words, each written in the page that shows it, INSERT IGNORE, listed in the steps', function (): void
{
    // The seed.
    $seed = g2mlLegalUnit_read('web/_sql/seeds/134_erasure_and_contact_wording.sql');
    // Never replaces a row somebody edited.
    assert_contains('INSERT IGNORE INTO `tblTranslations`', $seed);
    assert_false(str_contains($seed, 'ON DUPLICATE KEY UPDATE'));
    // Every row.
    preg_match_all("/\\('en-GB', '([a-z0-9_.]+)', '((?:[^']|'')*)',/", $seed, $matches, PREG_SET_ORDER);
    // Eight rows.
    assert_same(11, count($matches));

    // Take each value in turn.
    foreach ($matches as $match)
    {
        // Every one is a new name.
        assert_true(str_contains($match[1], '_v2'), $match[1]);
    }

    // The banner shows the new refused sentence, with the same English as the seed.
    $banner = g2mlLegalUnit_read('web/_includes/cookie_banner.php');
    // The key.
    assert_contains("'cookie.current_refused_v2'", $banner);
    // The old key is gone from the banner.
    assert_false(str_contains($banner, "'cookie.current_refused'"));
    // The English.
    $english = '';
    // Find it in the seed rows.
    foreach ($matches as $match)
    {
        // The row for the banner.
        if ($match[1] === 'cookie.current_refused_v2')
        {
            // Unescape the SQL quotes.
            $english = str_replace("''", "'", $match[2]);
        }
    }
    // The banner holds the same words.
    assert_contains("'" . $english . "'", $banner);
    // It says the account keeps a signed-in display choice.
    assert_contains('A display choice you save while signed in is still kept on your account.', $english);

    // The steps file lists the seed.
    assert_contains('seeds/134_erasure_and_contact_wording.sql', g2mlLegalUnit_read('web/_sql/steps.json'));
});
