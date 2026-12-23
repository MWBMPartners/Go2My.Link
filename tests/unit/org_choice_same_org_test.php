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
 * 🧪 Unit tests — #379 an organisation answer is about one organisation
 * ============================================================================
 *
 * The rule that decides whether a stored answer applies
 * (g2ml_orgChoiceAppliesTo()), and seed 122 against the English written in
 * the pages, the schema and migration 059. The behaviour against a real
 * database is in tests/integration/org_choice_same_org_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #379
 * ============================================================================
 */

declare(strict_types=1);

// The code under test.
require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php';

/**
 * Read a file from the repository.
 *
 * @param  string $relativePath  From the repository's top folder.
 * @return string
 */
function g2ml_oc379UnitTest_read(string $relativePath): string
{
    // The whole file.
    $text = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);

    // Missing is a failure, not an empty text.
    if ($text === false)
    {
        // Stop the case.
        throw new RuntimeException('Cannot read ' . $relativePath);
    }

    // Hand it back.
    return $text;
}

test('org choice #379: an answer applies only to the organisation it was given about', function (): void
{
    // About this organisation.
    assert_same('remove', g2ml_orgChoiceAppliesTo('remove', 'acme', 'acme'), 'Remove about this one');
    assert_same('keep', g2ml_orgChoiceAppliesTo('keep', 'acme', 'acme'), 'Keep about this one');
    // About another.
    assert_same(null, g2ml_orgChoiceAppliesTo('remove', 'acme', 'other'), 'Remove about another one is not used');
    assert_same(null, g2ml_orgChoiceAppliesTo('keep', 'acme', 'other'), 'Keep about another one is not used either');
});

test('org choice #379: an answer with no organisation recorded is read the safest way', function (): void
{
    // Keeping removes nothing, whichever organisation it was about.
    assert_same('keep', g2ml_orgChoiceAppliesTo('keep', null, 'acme'), 'Keep is used');
    // Removing might hit the wrong one.
    assert_same(null, g2ml_orgChoiceAppliesTo('remove', null, 'acme'), 'Remove is not used');
    // No answer, or a made-up one.
    assert_same(null, g2ml_orgChoiceAppliesTo(null, 'acme', 'acme'), 'No answer');
    assert_same(null, g2ml_orgChoiceAppliesTo('Remove', 'acme', 'acme'), 'Not a real answer');
});

/**
 * Seed 122's rows: key => English, quotes as stored.
 *
 * @return array<string, string>
 */
function g2ml_oc379UnitTest_seed(): array
{
    // The seed.
    $seed = g2ml_oc379UnitTest_read('web/_sql/seeds/122_org_choice_organisation_words.sql');
    // Its rows.
    preg_match_all("~\('en-GB', '([a-z0-9_.]+)', '((?:[^']|'')*)'~", $seed, $matches, PREG_SET_ORDER);
    // Key => English.
    $rows = [];

    // One row at a time.
    foreach ($matches as $match)
    {
        // Quotes as written in the database.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // Hand them back.
    return $rows;
}

test('seed 122 (#379, D-113, D-114): holds exactly the new words, safe to run twice, matching the English in the pages', function (): void
{
    // The rows.
    $rows = g2ml_oc379UnitTest_seed();
    // The keys, in order.
    $keys = array_keys($rows);
    sort($keys);
    assert_same([
        'delete.org_moved_note', 'delete.org_not_stored', 'delete.org_summary_left_keep', 'delete.org_summary_left_remove',
        'delete.org_summary_left_silence', 'delete.org_summary_not_used', 'delete.org_summary_remove_checked', 'org_choice.done_blocked',
        'org_choice.done_later_unconfirmed', 'org_choice.done_left_later', 'org_choice.done_moved', 'org_choice.done_remove_later_checked',
        'org_choice.done_unconfirmed', 'org_choice.error_expired_blocked', 'org_choice.error_expired_later', 'org_choice.error_expired_removed',
        'org_choice.error_expired_unconfirmed',
    ], $keys);

    // Every sentence promising a removal says it happens only if that can be confirmed (#379).
    foreach (['delete.org_moved_note', 'delete.org_summary_left_remove', 'delete.org_summary_remove_checked', 'org_choice.done_left_later', 'org_choice.done_remove_later_checked', 'org_choice.error_expired_later'] as $key)
    {
        // The condition is stated.
        assert_contains('if that cannot be confirmed, nothing is removed', $rows[$key], $key);
    }
    // Safe to run twice.
    assert_contains('INSERT IGNORE INTO `tblTranslations`', g2ml_oc379UnitTest_read('web/_sql/seeds/122_org_choice_organisation_words.sql'));

    // D-114: no promise of staff action, and the person is told how to ask.
    foreach (['org_choice.done_unconfirmed', 'org_choice.error_expired_unconfirmed'] as $key)
    {
        // Says to contact us.
        assert_contains('please contact us', $rows[$key], $key);
        // Promises nothing.
        assert_false(stripos($rows[$key], 'staff') !== false, $key . ' must not promise staff action');
    }

    // The English as written in PHP source, with its quotes escaped.
    $inSource = function (string $key) use ($rows): string
    {
        // Escaped single quotes.
        return str_replace("'", "\\'", $rows[$key]);
    };

    // The Delete Account page.
    $delete = g2ml_oc379UnitTest_read('web/Go2My.Link/_admin/public_html/pages/privacy/delete/index.php');
    assert_contains("echo '" . $inSource('delete.org_moved_note') . "';", $delete, 'The note differs from the seed');
    assert_contains("g2ml_words('delete.org_not_stored', '" . $inSource('delete.org_not_stored') . "')", $delete, 'The not-saved sentence differs from the seed');
    // It sends which organisation it asked about.
    assert_contains('name="org_choice_org"', $delete, 'The page says which organisation it asked about');
    assert_contains('$postedOrgHandle', $delete, 'And passes it on');
    assert_contains('g2ml_orgChoicePendingSummary(', $delete, 'A waiting request says what will really happen');

    // The summary sentences in the code.
    $functions = g2ml_oc379UnitTest_read('web/_functions/data_rights.php');

    // Each one.
    foreach (['delete.org_summary_left_remove', 'delete.org_summary_left_keep', 'delete.org_summary_left_silence', 'delete.org_summary_not_used', 'delete.org_summary_remove_checked'] as $key)
    {
        // The same English.
        assert_true(preg_match('~' . preg_quote("'" . $key . "'", '~') . '\s+=> ' . preg_quote("'" . $inSource($key) . "'", '~') . '~', $functions) === 1, 'The code\'s English differs from the seed for ' . $key);
    }

    // The answer page.
    $page = g2ml_oc379UnitTest_read('web/Go2My.Link/public_html/pages/organisation-choice/index.php');

    // The outcomes shown in a box.
    foreach (['org_choice.done_moved', 'org_choice.done_unconfirmed', 'org_choice.done_left_later', 'org_choice.done_remove_later_checked', 'org_choice.done_blocked', 'org_choice.done_later_unconfirmed'] as $key)
    {
        // Looked up, with the same English as a fallback.
        assert_contains("__('" . $key . "')", $page);
        assert_contains("echo '" . $inSource($key) . "';", $page, 'The answer page\'s English differs from the seed for ' . $key);
    }

    // The expired ones, as errors.
    foreach (['org_choice.error_expired_unconfirmed', 'org_choice.error_expired_later', 'org_choice.error_expired_blocked', 'org_choice.error_expired_removed'] as $key)
    {
        // The same English.
        assert_contains("g2ml_words('" . $key . "', '" . $inSource($key) . "')", $page, 'The answer page\'s English differs from the seed for ' . $key);
    }

    // A database fault asks the person to try again, in words that already exist.
    assert_contains("g2ml_words('form.error_unavailable'", $page, 'Try again on a fault');
});

test('org choice #379, D-113: a waiting request\'s sentences say what the erasure will really do', function (): void
{
    // The seed's English, or the key where translations are loaded without a database.
    $rows = g2ml_oc379UnitTest_seed();
    // One sentence, as the code returns it in this test run.
    $said = function (string $key) use ($rows): string
    {
        // Translations loaded by an earlier test file answer with the key itself.
        if (function_exists('__'))
        {
            // The translated text.
            return __($key);
        }

        // The English.
        return $rows[$key];
    };

    // No answer: nothing.
    assert_same([], g2ml_orgChoicePendingSummary(['orgChoice' => null], 'acme'), 'Nothing to say');
    // About the organisation they are in: "remove" with its condition (D-119).
    assert_same([$said('delete.org_summary_remove_checked')], g2ml_orgChoicePendingSummary(['orgChoice' => 'remove', 'orgChoiceOrgHandle' => 'acme', 'orgChoiceLeftOrgs' => null], 'acme'), 'Remove, with its condition');
    assert_same([g2ml_orgChoiceSummary('keep')], g2ml_orgChoicePendingSummary(['orgChoice' => 'keep', 'orgChoiceOrgHandle' => 'acme', 'orgChoiceLeftOrgs' => null], 'acme'), 'Usual keep');
    // About one they left: a "remove" they gave, and one from the deadline (no answer time).
    assert_same([$said('delete.org_summary_left_remove')], g2ml_orgChoicePendingSummary(['orgChoice' => 'remove', 'orgChoiceOrgHandle' => 'acme', 'orgChoiceAnsweredAt' => '2026-01-01 00:00:00', 'orgChoiceLeftOrgs' => null], 'other'), 'Remove they gave about a left organisation (D-113)');
    assert_same([$said('delete.org_summary_left_silence')], g2ml_orgChoicePendingSummary(['orgChoice' => 'remove', 'orgChoiceOrgHandle' => 'acme', 'orgChoiceAnsweredAt' => null, 'orgChoiceLeftOrgs' => null], 'other'), 'Silence about a left organisation is not called a request (D-116)');
    assert_same([$said('delete.org_summary_left_keep')], g2ml_orgChoicePendingSummary(['orgChoice' => 'keep', 'orgChoiceOrgHandle' => 'acme', 'orgChoiceLeftOrgs' => null], 'other'), 'Keep about a left organisation');
    // Listed while they are asked about a new one.
    $listed = g2ml_orgChoiceLeftListText([['orgHandle' => 'acme', 'since' => '2026-01-01 00:00:00']]);
    assert_same([$said('delete.org_summary_left_remove')], g2ml_orgChoicePendingSummary(['orgChoice' => null, 'orgChoiceOrgHandle' => null, 'orgChoiceLeftOrgs' => $listed], 'other'), 'Listed');
    assert_same([], g2ml_orgChoicePendingSummary(['orgChoice' => null, 'orgChoiceOrgHandle' => null, 'orgChoiceLeftOrgs' => $listed], 'ACME'), 'Back in it (whatever the capital letters): nothing said about it');
    // About the organisation they are in, with different capital letters.
    assert_same([$said('delete.org_summary_remove_checked')], g2ml_orgChoicePendingSummary(['orgChoice' => 'remove', 'orgChoiceOrgHandle' => 'Acme', 'orgChoiceLeftOrgs' => null], 'acme'), 'Compared as the database does');
    // Old answers.
    assert_same([$said('delete.org_summary_not_used')], g2ml_orgChoicePendingSummary(['orgChoice' => 'remove'], 'acme'), 'An old remove is not used');
    assert_same([g2ml_orgChoiceSummary('keep')], g2ml_orgChoicePendingSummary(['orgChoice' => 'keep'], 'acme'), 'An old keep is kept');
});

test('org choice #379: handles are compared as the database compares them', function (): void
{
    // Capital letters and trailing spaces make no difference.
    assert_true(g2ml_orgHandlesMatch('acme', 'ACME '), 'The same organisation');
    // Different organisations.
    assert_false(g2ml_orgHandlesMatch('acme', 'acme-2'), 'Different');
    // Missing.
    assert_false(g2ml_orgHandlesMatch(null, 'acme'), 'Nothing matches a missing handle');
    // The answer rule uses it.
    assert_same('remove', g2ml_orgChoiceAppliesTo('remove', 'ACME', 'acme'), 'An answer about the same organisation applies');
});

test('org choice #379: an answer on the Delete Account form is stored only with the organisation the form showed, and only if that is still the person\'s', function (): void
{
    // The form showed the organisation they are the only member of: stored, tied to it.
    assert_same(
        ['orgChoice' => 'remove', 'orgHandle' => 'acme', 'notStored' => false],
        g2ml_orgChoiceFromForm('remove', 'acme', 'acme'),
        'Remove about their own organisation is stored with it'
    );
    // Compared as the database compares, and stored with the handle as the database holds it.
    assert_same(
        ['orgChoice' => 'keep', 'orgHandle' => 'acme', 'notStored' => false],
        g2ml_orgChoiceFromForm('keep', 'ACME', 'acme'),
        'Keep is stored the same way'
    );
    // The form showed another organisation: not stored, and the page is told.
    assert_same(
        ['orgChoice' => null, 'orgHandle' => null, 'notStored' => true],
        g2ml_orgChoiceFromForm('remove', 'other', 'acme'),
        'An answer about another organisation is not stored'
    );
    // The form did not say which organisation it showed (a page opened before this change, or a
    // hand-made request): it may have been another one, so it is not stored either.
    assert_same(
        ['orgChoice' => null, 'orgHandle' => null, 'notStored' => true],
        g2ml_orgChoiceFromForm('remove', null, 'acme'),
        'Remove without the organisation is not stored'
    );
    // D-160: a "keep" with no organisation named is stored against the organisation they belong to now.
    assert_same(
        ['orgChoice' => 'keep', 'orgHandle' => 'acme', 'notStored' => false],
        g2ml_orgChoiceFromForm('keep', null, 'acme'),
        'Keep without the organisation is stored against the current one (D-160)'
    );
    // A blank name counts as not named.
    assert_same(
        ['orgChoice' => 'keep', 'orgHandle' => 'acme', 'notStored' => false],
        g2ml_orgChoiceFromForm('keep', '  ', 'acme'),
        'Keep with a blank organisation is stored against the current one (D-160)'
    );
    // A blank "remove" is still not stored.
    assert_same(
        ['orgChoice' => null, 'orgHandle' => null, 'notStored' => true],
        g2ml_orgChoiceFromForm('remove', '', 'acme'),
        'Remove with a blank organisation is still not stored'
    );
    // A keep that names ANOTHER organisation is still not stored (it was about that one).
    assert_same(
        ['orgChoice' => null, 'orgHandle' => null, 'notStored' => true],
        g2ml_orgChoiceFromForm('keep', 'other', 'acme'),
        'Keep about another organisation is not stored'
    );
    // No answer given: nothing stored, and nothing to tell the page.
    assert_same(
        ['orgChoice' => null, 'orgHandle' => null, 'notStored' => false],
        g2ml_orgChoiceFromForm(null, 'acme', 'acme'),
        'No answer, nothing stored'
    );
    // Not the only member of an organisation: the question does not apply, nothing stored.
    assert_same(
        ['orgChoice' => null, 'orgHandle' => null, 'notStored' => false],
        g2ml_orgChoiceFromForm('remove', 'acme', null),
        'No organisation to ask about'
    );

    // The request uses this rule, rather than storing an answer whenever no organisation was sent.
    $functions = g2ml_oc379UnitTest_read('web/_functions/data_rights.php');
    assert_contains('g2ml_orgChoiceFromForm($orgChoice, $shownOrgHandle,', $functions, 'g2ml_requestDataDeletion() decides with the rule');
    assert_false(str_contains($functions, '$shownOrgHandle !== null && !g2ml_orgHandlesMatch('), 'The old rule, which stored any answer sent without its organisation, "remove" included, is gone');

    // Seed 132: the page's sentence for an answer sent without its organisation, the same English as the page.
    $seed = g2ml_oc379UnitTest_read('web/_sql/seeds/132_org_choice_unnamed_words.sql');
    // Safe to run twice.
    assert_contains('INSERT IGNORE INTO `tblTranslations`', $seed, 'Seed 132 never changes a row already there');
    // The row.
    assert_true(preg_match("~\\('en-GB', 'delete\\.org_not_stored_unnamed', '((?:[^']|'')*)'~", $seed, $match) === 1, 'Seed 132 holds the sentence');
    // As PHP source writes it.
    $english = str_replace("'", "\\'", str_replace("''", "'", $match[1]));
    // The page uses the same English as its fallback.
    $delete = g2ml_oc379UnitTest_read('web/Go2My.Link/_admin/public_html/pages/privacy/delete/index.php');
    assert_contains("g2ml_words('delete.org_not_stored_unnamed', '" . $english . "')", $delete, 'The page\'s English differs from seed 132');
    // And seed 132 is a step of the upgrade.
    assert_contains('"file": "seeds/132_org_choice_unnamed_words.sql"', g2ml_oc379UnitTest_read('web/_sql/steps.json'), 'Seed 132 is listed in steps.json');
});

test('org choice #379, D-113: the list of left organisations keeps each one once, newest answer winning, and survives bad text', function (): void
{
    // Two organisations.
    $list = g2ml_orgChoiceLeftListAdd([], 'acme', '2026-01-01 00:00:00');
    $list = g2ml_orgChoiceLeftListAdd($list, 'other', '2026-01-02 00:00:00');
    // The first again, answered later, with other capital letters.
    $list = g2ml_orgChoiceLeftListAdd($list, 'ACME', '2026-01-03 00:00:00');
    assert_same([['orgHandle' => 'other', 'since' => '2026-01-02 00:00:00'], ['orgHandle' => 'ACME', 'since' => '2026-01-03 00:00:00']], $list, 'Each once; the newer answer wins');
    // Stored and read back.
    assert_same($list, g2ml_orgChoiceLeftList(g2ml_orgChoiceLeftListText($list)), 'The same after storing');
    // Taken off.
    assert_same([['orgHandle' => 'other', 'since' => '2026-01-02 00:00:00']], g2ml_orgChoiceLeftListRemove($list, 'acme'), 'Removed whatever the capital letters');
    // Empty is stored as nothing.
    assert_same(null, g2ml_orgChoiceLeftListText([]), 'Nothing stored');
    // Bad text gives nothing, so nothing is removed on it.
    assert_same([], g2ml_orgChoiceLeftList('not json'), 'Unreadable');
    assert_same([], g2ml_orgChoiceLeftList('[{"since": "2026-01-01"}]'), 'No organisation named');
});

test('org choice #379, D-115, D-119: removals are measured from the earlier of asked and answered', function (): void
{
    // Both known: the earlier.
    assert_same('2026-01-01 10:00:00', g2ml_orgChoiceSinceTime('2026-01-02 10:00:00', '2026-01-01 10:00:00'), 'Asked first');
    assert_same('2026-01-01 10:00:00', g2ml_orgChoiceSinceTime('2026-01-01 10:00:00', '2026-01-02 10:00:00'), 'Answered first');
    // One known.
    assert_same('2026-01-01 10:00:00', g2ml_orgChoiceSinceTime('2026-01-01 10:00:00', null), 'Answered only (the form)');
    assert_same('2026-01-01 10:00:00', g2ml_orgChoiceSinceTime(null, '2026-01-01 10:00:00'), 'Asked only');
    // Neither: unknown, so nothing is removed.
    assert_same(null, g2ml_orgChoiceSinceTime(null, null), 'Unknown');
});

test('org choice #379: what is out of date is decided the same way before and under the lock', function (): void
{
    // An answer about another organisation.
    assert_true(g2ml_orgChoiceIsOutOfDate(['orgChoice' => 'remove', 'recordedOrgHandle' => 'acme'], 'other', true), 'Answer about another');
    // About this one, whatever the capital letters.
    assert_false(g2ml_orgChoiceIsOutOfDate(['orgChoice' => 'remove', 'recordedOrgHandle' => 'ACME'], 'acme', true), 'Answer about this one');
    // An old "keep" applies anywhere.
    assert_false(g2ml_orgChoiceIsOutOfDate(['orgChoice' => 'keep', 'recordedOrgHandle' => null], 'acme', true), 'Old keep');
    // A question about another organisation, or none recorded, once the migration has run.
    assert_true(g2ml_orgChoiceIsOutOfDate(['orgChoice' => null, 'orgChoiceTokenHash' => 'x', 'recordedOrgHandle' => 'acme'], 'other', true), 'Question about another');
    assert_true(g2ml_orgChoiceIsOutOfDate(['orgChoice' => null, 'orgChoiceDeadline' => '2026-01-01', 'recordedOrgHandle' => null], 'acme', true), 'Old question');
    // Before the migration an old question is left alone.
    assert_false(g2ml_orgChoiceIsOutOfDate(['orgChoice' => null, 'orgChoiceTokenHash' => 'x', 'recordedOrgHandle' => null], 'acme', false), 'Before the migration');
    // Nothing asked.
    assert_false(g2ml_orgChoiceIsOutOfDate(['orgChoice' => null], 'acme', true), 'Nothing');
});

test('org choice #379: an answer locks the account row before the request row, the same order as an erasure', function (): void
{
    // The code.
    $code = g2ml_oc379UnitTest_read('web/_functions/data_rights.php');
    // The answer's function.
    $settle = substr($code, strpos($code, 'function g2ml_orgChoiceSettle('), 9000);
    // Where it locks the account, and where the request.
    $accountLock = strpos($settle, "FROM `tblUsers` WHERE `userUID` = ? FOR UPDATE");
    $requestLock = strpos($settle, "FROM `tblDataDeletionRequests` AS `r`");
    assert_true($accountLock !== false && $requestLock !== false && $accountLock < $requestLock, 'The account row is locked first');

    // The erasure locks the account first too, before it changes any request row.
    $erasure = substr($code, strpos($code, 'function g2ml_anonymiseUserData('), 20000);
    $erasureAccount = strpos($erasure, "FROM `tblUsers` WHERE `userUID` = ? FOR UPDATE");
    $erasureRequest = strpos($erasure, 'UPDATE `tblDataDeletionRequests`');
    assert_true($erasureAccount !== false && $erasureRequest !== false && $erasureAccount < $erasureRequest, 'The erasure locks the account first');
});

test('migration 059 (#379, D-113, D-115): the columns match the schema, and the undo refuses while any holds anything', function (): void
{
    // The columns as a new install makes them.
    $schema = g2ml_oc379UnitTest_read('web/_sql/schema/034_legal_compliance.sql') . g2ml_oc379UnitTest_read('web/_sql/schema/012_core_organisations.sql');
    // As an existing database gets them.
    $migration = g2ml_oc379UnitTest_read('web/_sql/migrations/059_org_choice_organisation.sql');
    // Each column, its comment and where it goes.
    $columns = [
        'orgChoiceOrgHandle'  => ["'Deletion requests only (#379): the organisation the answer in orgChoice, or the waiting e-mailed question, is about. NULL = not recorded (saved before migration 059)'", 'orgChoice', 'VARCHAR\\(50\\)'],
        'orgChoiceAskedAt'    => ["'Deletion requests only (#379, D-119): when the e-mailed question in orgChoiceTokenHash or orgChoiceDeadline was asked. NULL = no question, or asked before migration 059'", 'orgChoiceOrgHandle', 'DATETIME'],
        'orgChoiceAnsweredAt' => ["'Deletion requests only (#379, D-115): when the answer in orgChoice was given. NULL = no answer, or saved before migration 059'", 'orgChoiceAskedAt', 'DATETIME'],
        'orgChoiceLeftOrgs'   => ["'Deletion requests only (#379, D-113, D-115): JSON list of organisations the person has left whose details they asked to remove, each with when they answered. Each is carried out at erasure only if nobody else has been in it since; never applied to another organisation'", 'orgChoiceAnsweredAt', 'TEXT'],
        'lastJoinedAt'        => ["'When somebody last joined this organisation through an invitation (#379, D-115). A \"remove\" answer given before this by a person who has since left is not carried out. NULL = nobody since migration 059'", 'removedAt', 'DATETIME'],
    ];

    // One at a time.
    foreach ($columns as $name => $column)
    {
        // Same type and comment in both.
        assert_true(preg_match('~`' . $name . '`\s+' . $column[2] . '\s+DEFAULT NULL\s+COMMENT ' . preg_quote($column[0], '~') . '~', $schema) === 1, 'The schema has ' . $name);
        assert_true(preg_match('~ADD COLUMN `' . $name . '` ' . $column[2] . ' DEFAULT NULL\s+COMMENT ' . preg_quote($column[0], '~') . '\s+AFTER `' . $column[1] . '`~', $migration) === 1, 'The migration adds ' . $name);
        // Checked before it is added.
        assert_contains("`COLUMN_NAME`  = '" . $name . "'", $migration);
    }

    // The undo.
    $undo = g2ml_oc379UnitTest_read('web/_sql/migrations_undo/059_org_choice_organisation.sql');
    // Each column is counted.
    foreach (array_keys($columns) as $name)
    {
        // Before anything is removed.
        assert_contains('WHERE `' . $name . '` IS NOT NULL', $undo, 'It counts ' . $name);
    }
    assert_contains("'REFUSED: nothing was changed. '", $undo, 'And refuses');
});
