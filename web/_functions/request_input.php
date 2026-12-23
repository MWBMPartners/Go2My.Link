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
 * 🧹 Go2My.Link — Incoming values of the wrong shape (#292)
 * ============================================================================
 *
 * PHP turns an address such as "?route[]=a", or a form field named "email[]",
 * into a list. Almost all of the code expects text, and passing a list to it
 * stops the request with a 500. Anybody can send such a request.
 *
 * So this runs once, before anything reads the request:
 *   - a list sent where text is expected becomes empty text ('');
 *   - a cookie sent as a list is dropped;
 *   - the few fields that really are lists (G2ML_LIST_POST_FIELDS) keep only
 *     their text entries, and become an empty list if sent as text;
 *   - an upload field sent as several files is dropped.
 *
 * Empty text, rather than removing the field, keeps "the field was sent, with
 * nothing usable in it". A new form field that is a list MUST be added to
 * G2ML_LIST_POST_FIELDS, or it will arrive as ''.
 *
 * JSON request bodies do not pass through here; the code that reads them
 * checks the type of each value itself.
 *
 * Dependencies: none.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch Hardening (#292)
 *
 * 📖 Reference: https://www.php.net/manual/en/reserved.variables.get.php
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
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
 * The form (POST) fields that are meant to be lists:
 * "scopes[]" on the API Keys page, "social[...]" on the LinksPage forms,
 * "period[...]" on the staff Timed Jobs page and "tc_value[...]" on the staff
 * page for a test site's own values (#158).
 */
const G2ML_LIST_POST_FIELDS = ['scopes', 'social', 'period', 'tc_value'];

/**
 * PURE — give every value in one set of request values the expected shape.
 *
 * @param  array<int|string, mixed> $values      For example $_GET.
 * @param  array<int, string>       $listFields  Names that are meant to be lists.
 * @return array{values: array<int|string, mixed>, replaced: array<int, int|string>}
 *         The cleaned values, and the names of the text fields that arrived
 *         as lists.
 */
function g2ml_textOnlyValues(array $values, array $listFields = []): array
{
    $replaced = [];

    // Go through every value; a list field is cleaned to a list of text, any other list becomes empty text.
    foreach ($values as $name => $value)
    {
        if (in_array((string) $name, $listFields, true))
        {
            $entries = [];

            // Keep only the text entries of a list field; anything else in it is dropped.
            if (is_array($value))
            {
                foreach ($value as $entryName => $entry)
                {
                    if (is_string($entry))
                    {
                        $entries[$entryName] = $entry;
                    }
                }
            }

            // Replace the original value with the cleaned list.
            $values[$name] = $entries;
        }
        elseif (is_array($value))
        {
            $values[$name] = '';
            $replaced[]    = $name;
        }
    }

    return ['values' => $values, 'replaced' => $replaced];
}

/**
 * Clean $_GET, $_POST, $_COOKIE, $_REQUEST and $_FILES for this request.
 *
 * @return void
 */
function g2ml_normaliseRequestInput(): void
{
    $query = g2ml_textOnlyValues($_GET);
    $_GET  = $query['values'];

    // Remember which query names were lists, for the places that must refuse them.
    $GLOBALS['_g2ml_list_query_names'] = $query['replaced'];

    // Clean the POST values; the named fields are allowed to be lists.
    $form  = g2ml_textOnlyValues($_POST, G2ML_LIST_POST_FIELDS);
    $_POST = $form['values'];

    // Clean the combined request values the same way.
    $combined = g2ml_textOnlyValues($_REQUEST, G2ML_LIST_POST_FIELDS);
    $_REQUEST = $combined['values'];

    // A cookie can only hold text, so remove any that arrived as a list.
    foreach ($_COOKIE as $name => $value)
    {
        if (is_array($value))
        {
            unset($_COOKIE[$name]);
        }
    }

    // An upload entry must have a single name; remove any that does not.
    foreach ($_FILES as $name => $entry)
    {
        if (!isset($entry['name']) || is_array($entry['name']))
        {
            unset($_FILES[$name]);
        }
    }
}

/**
 * Say whether a query-string value arrived as a list and was emptied. For the
 * rare place where empty means "everything" and a bad value must be refused.
 *
 * @param  string $name  The query-string name.
 * @return bool
 */
function g2ml_queryValueWasList(string $name): bool
{
    if (isset($GLOBALS['_g2ml_list_query_names'])) // Some query names were recorded as lists.
    {
        $listQueryNames = $GLOBALS['_g2ml_list_query_names']; // Use that record.
    }
    else // None recorded.
    {
        $listQueryNames = []; // An empty list.
    }
    return in_array($name, $listQueryNames, true); // True when this name was one of them.
}
