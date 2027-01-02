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
 * 🧪 Integration test — non-English text survives the database import (#395)
 * ============================================================================
 *
 * The test database is filled by importing the seed files in web/_sql/seeds
 * with the command-line database client. Before #395 no character set was
 * named, so the client picked its own default (latin1 in the MySQL image;
 * MariaDB's image uses utf8mb3, and a client installed on a machine follows
 * its language settings). Read as latin1, text outside plain ASCII is stored
 * as wrong Latin letters: an em dash (—) comes out as three of them, and each
 * letter of an Arabic word as two.
 *
 * Every import now passes --default-character-set=utf8mb4. This test reads two
 * seeded values back and compares them, character for character, with the text
 * the seed files write. It only proves the flag on MySQL: MariaDB's default
 * (utf8mb3) stores these two values correctly with or without it.
 *
 * The two values are:
 *
 *   - the Arabic native name of the Arabic language, from 005_languages.sql;
 *   - an error page title containing an em dash, from 010_phase6_translations.sql.
 *
 * The test reads through the suite's own connection, which is already set to
 * utf8mb4 by run_integration.php. If the import had garbled the text, the
 * stored bytes would differ from the expected text, and the comparison fails.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #395
 * ============================================================================
 */

declare(strict_types=1);

// ----------------------------------------------------------------------------
// $db is provided by run_integration.php's script scope (a connected mysqli).
// If it is somehow unavailable, register nothing rather than fataling.
// ----------------------------------------------------------------------------
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Reads one text value from the database with a prepared statement, passing
 * each value separately from the SQL text. Returns null when no row matches.
 *
 * @param  mysqli $db      The connected database.
 * @param  string $sql     The SELECT statement, with one ? placeholder per value.
 * @param  array  $values  The values for the placeholders, in order (all text).
 * @return string|null     The stored text, or null when there is no row.
 */
function g2ml_importCharset_test_readText(mysqli $db, string $sql, array $values): ?string
{
    // Prepare the statement; give up with null when it could not be prepared.
    $statement = mysqli_prepare($db, $sql);

    // A statement that could not be prepared means there is nothing to compare.
    if ($statement === false)
    {
        return null;
    }

    // Every placeholder takes text, so one type letter per value.
    $types = str_repeat('s', count($values));

    // Bind the values, run the query and fetch the result.
    mysqli_stmt_bind_param($statement, $types, ...$values);
    mysqli_stmt_execute($statement);
    $result = mysqli_stmt_get_result($statement);

    // Read the first row, or note that there is none.
    $row = null; // Stays null when the query gave no result.
    if ($result !== false) // A result came back.
    {
        $row = mysqli_fetch_row($result); // The first row, or null.
    }

    // Close the statement again, whatever the outcome.
    mysqli_stmt_close($statement);

    // No row, or an empty value, means there is nothing to compare.
    if ($row === null || !isset($row[0]))
    {
        return null;
    }

    // Give back the stored text.
    return (string) $row[0];
}

// Test: the Arabic native name of Arabic, and an em dash in an error title, come back from the import exactly as written (#395)
test('import: an em dash and an Arabic word come back from the database exactly as written (#395)', function () use ($db): void
{
    // The Arabic native name of the Arabic language, exactly as 005_languages.sql writes it.
    $expectedArabic = 'العربية';

    // An error page title with an em dash (U+2014), exactly as 010_phase6_translations.sql writes it.
    $expectedEmDash = "400 \u{2014} Bad Request";

    // Read the Arabic native name back for the Arabic locale.
    $storedArabic = g2ml_importCharset_test_readText(
        $db,
        'SELECT `nativeName` FROM `tblLanguages` WHERE `localeCode` = ?',
        ['ar']
    );

    // The row must exist; a missing row means the seeds were not imported, so the check must not pass silently.
    assert_true($storedArabic !== null, 'The Arabic language row is missing, so the seed import did not run.');

    // The Arabic word must match byte for byte; garbled text would not.
    assert_same($expectedArabic, $storedArabic, 'The Arabic word came back garbled from the database import (#395).');

    // Read the error title back for the English locale, under its own key.
    $storedEmDash = g2ml_importCharset_test_readText(
        $db,
        'SELECT `translationValue` FROM `tblTranslations` WHERE `localeCode` = ? AND `translationKey` = ?',
        ['en-GB', 'error.400_title']
    );

    // The row must exist, so the check cannot pass on a missing value.
    assert_true($storedEmDash !== null, 'The error.400_title translation row is missing, so the seed import did not run.');

    // The em dash must match byte for byte; a double-encoded dash would not.
    assert_same($expectedEmDash, $storedEmDash, 'The em dash came back garbled from the database import (#395).');
});
