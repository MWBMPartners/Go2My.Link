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
 * Go2My.Link — Acceptance of the Terms (#355, decisions D-084 and D-085)
 * ============================================================================
 *
 * The one place that says which version of the Terms is current, and whether
 * the database can keep a person's acceptance of it.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #355
 * ============================================================================
 */

// The guard asks whether the web server was asked for this very file.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__))
{
    // Send the visitor to the home page.
    header('Location: https://go2my.link');
    // Stop here.
    exit;
}

/**
 * The version of the Terms in force now. It is the legal.terms_version setting,
 * which the Terms page shows and which is saved on each new account.
 *
 * @return string  For example "1.0".
 */
function g2ml_currentTermsVersion(): string
{
    // Used when the settings cannot be read.
    $version = '1.0';

    // The settings functions may not be loaded.
    if (function_exists('getSetting'))
    {
        // Read the setting as text.
        $version = trim((string) getSetting('legal.terms_version', '1.0'));
    }

    // An emptied setting must not record an empty version.
    if ($version === '')
    {
        // Fall back to the first version.
        $version = '1.0';
    }

    // Hand it back.
    return $version;
}

/**
 * Say whether tblUsers has both acceptance columns (migration 056).
 *
 * @param  mysqli $db  The connection.
 * @return bool        False also when the question cannot be asked.
 */
function g2ml_termsColumnsExist(mysqli $db): bool
{
    // Count the two columns in the database's own list.
    $result = $db->query(
        "SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUsers'
           AND `COLUMN_NAME` IN ('termsAcceptedAt', 'termsVersion')"
    );

    // A failed query gives no result object.
    if (!($result instanceof mysqli_result))
    {
        // Cannot tell, so "no".
        return false;
    }

    // Both must be there.
    return $result->num_rows === 2;
}
