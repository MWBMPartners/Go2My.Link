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
$g2mlGuardScriptPath = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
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

    foreach ($values as $name => $value)
    {
        if (in_array((string) $name, $listFields, true))
        {
            $entries = [];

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

    $GLOBALS['_g2ml_list_query_names'] = $query['replaced'];

    $form  = g2ml_textOnlyValues($_POST, G2ML_LIST_POST_FIELDS);
    $_POST = $form['values'];

    $combined = g2ml_textOnlyValues($_REQUEST, G2ML_LIST_POST_FIELDS);
    $_REQUEST = $combined['values'];

    foreach ($_COOKIE as $name => $value)
    {
        if (is_array($value))
        {
            unset($_COOKIE[$name]);
        }
    }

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
    return in_array($name, $GLOBALS['_g2ml_list_query_names'] ?? [], true);
}
