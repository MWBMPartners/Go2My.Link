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
 * Go2My.Link — Staff: one API key's own per-minute limit (#359)
 * ============================================================================
 *
 * GlobalAdmin-only page. Every key may make api.default_per_minute requests
 * each minute; here one key can be given its own number (a busy service such as
 * CueRCode), or be put back. The key is found by the first characters after
 * "g2ml_"; a whole key is never accepted or shown. The daily limit is not
 * changed here. Every change is written to the activity log. Works without
 * JavaScript.
 *
 * The test copies share the live database (D-029), so a copy that is not the
 * live one only shows the limits: every change is refused there.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #359
 * ============================================================================
 */

// Signed in (the dashboard's front controller checks this too).
requireAuth('User'); // Send away anyone not signed in.

// The signed-in person's role.
$staffUserRole = 'User'; // Assume the lowest role.

if (isset($_SESSION['user_role'])) // The session holds a role.
{
    $staffUserRole = $_SESSION['user_role']; // Their role, read again from the account on this request.
}

// GlobalAdmin only, refused inside the dashboard's own page with a 403.
if (!hasMinimumRole($staffUserRole, 'GlobalAdmin')) // Anyone below GlobalAdmin.
{
    $refusedUID = null; // Unknown until read.

    if (isset($_SESSION['user_uid'])) // The session holds a number.
    {
        $refusedUID = $_SESSION['user_uid']; // Their number.
    }

    logActivity('auth', 'insufficient_role', 403, [ // Record the refusal.
        'userUID' => $refusedUID, // Who.
        'logData' => ['required' => 'GlobalAdmin', 'actual' => $staffUserRole], // What was needed and what they had.
    ]);

    $pageTitle = g2ml_words('key_limit.denied_heading', 'Access Denied'); // The tab title.

    g2ml_renderAccessDenied(g2ml_words('key_limit.denied_text', 'You do not have permission to see this page.')); // The refusal, with a 403.

    return; // Stop here.
}

// Staff settings: never cached.
header('Cache-Control: no-store, private'); // No browser or proxy keeps a copy.
header('Pragma: no-cache'); // The same for old proxies.

$pageTitle = g2ml_words('key_limit.title', 'Limits for one API key'); // The tab title.
$pageDesc  = g2ml_words('key_limit.description', 'Staff only: give one API key its own number of requests each minute.'); // The page description.

$isLiveCopy    = g2ml_cleanupAllowed(); // Only the live copy may change anything.
$columnRow     = dbSelectOne('SELECT 1 AS `there` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = \'tblAPIKeys\' AND `COLUMN_NAME` = \'perMinuteLimitOverride\' LIMIT 1'); // Has migration 062 run?
$columnPresent = is_array($columnRow); // True when it has.
$sharedLimit   = (int) getSetting('api.default_per_minute', 60); // What every other key gets.

$actionSuccess = ''; // Notice after a change.
$actionError   = ''; // Notice when something went wrong.

// A message kept from the change just made (the redirect after saving, #293).
if (isset($GLOBALS['_g2ml_saved']['message']) && is_string($GLOBALS['_g2ml_saved']['message'])) // There is one.
{
    $actionSuccess = $GLOBALS['_g2ml_saved']['message']; // Shown once.
}

// Which key is asked about: from the form just sent, or from the address.
$typed = ''; // Nothing yet.

if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $typed = trim(g2ml_postedText('key_start')); // The hidden field.
}
elseif (isset($_GET['key']) && is_string($_GET['key'])) // A search.
{
    $typed = trim($_GET['key']); // As typed.
}

// Only the 8 characters (with or without "g2ml_" before them) are accepted.
$keyStart = ''; // None yet.
$matches  = []; // The parts of a match.

if (preg_match('/^(?:g2ml_)?([A-Za-z0-9_-]{8})$/', $typed, $matches) === 1) // The right shape.
{
    $keyStart = $matches[1]; // The 8 characters.
}
elseif ($typed !== '') // Something else, perhaps a whole key.
{
    $actionError = g2ml_words('key_limit.error_search', 'Enter the 8 characters that follow g2ml_ and nothing else.'); // Say so, without repeating what was typed.
}

$foundKey = null; // The key's row, once found.

if ($keyStart !== '') // Something to look up.
{
    $row = dbSelectOne('SELECT * FROM `tblAPIKeys` WHERE `apiKeyPrefix` = ? LIMIT 1', 's', [$keyStart]); // At most one key starts so.

    if (is_array($row)) // Found.
    {
        $foundKey = $row; // Kept.
    }
    else
    {
        $actionError = g2ml_words('key_limit.not_found', 'No API key starts with those characters.'); // Say so.
    }
}

// A change asked for.
if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $posted = trim(g2ml_postedText('minute_limit')); // As typed; empty clears.

    if (!$isLiveCopy) // A test copy.
    {
        http_response_code(403); // This copy does not allow changes.
        $actionError = g2ml_words('key_limit.error_test_copy', 'Nothing changed. This is not the live copy of the site. Make changes on the live site.'); // Say why.
    }
    elseif (!g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'key_limit')) // Old or forged form.
    {
        $actionError = g2ml_words('key_limit.error_session', 'Nothing changed, because this form was open too long or was not sent from this page. Please try again.'); // Say so.
    }
    elseif (!$columnPresent) // Nowhere to save it.
    {
        $actionError = g2ml_words('key_limit.no_column', 'The database does not have migration 062 yet, so every key uses the ordinary limit. Apply migration 062.'); // Say what to do.
    }
    elseif ($foundKey !== null) // There is a key to change.
    {
        $newLimit = null; // Empty means the ordinary limit.
        $numberOk = true; // Until the number is refused.

        if ($posted !== '') // A number was typed.
        {
            if (preg_match('/^[0-9]{1,5}$/', $posted) !== 1 || (int) $posted < 1 || (int) $posted > 10000) // Not 1 to 10000.
            {
                $numberOk = false; // Refused.
            }
            else
            {
                $newLimit = (int) $posted; // The number.
            }
        }

        if (!$numberOk) // Refused above.
        {
            $actionError = g2ml_words('key_limit.error_number', 'Nothing changed. Enter a whole number from 1 to 10000, or leave the box empty.'); // Say why.
        }
        else
        {
            $keyUID = (int) $foundKey['apiKeyUID']; // Which key.

            if ($newLimit === null) // Back to the ordinary limit.
            {
                $changed = dbUpdate('UPDATE `tblAPIKeys` SET `perMinuteLimitOverride` = NULL WHERE `apiKeyUID` = ?', 'i', [$keyUID]); // Cleared.
            }
            else
            {
                $changed = dbUpdate('UPDATE `tblAPIKeys` SET `perMinuteLimitOverride` = ? WHERE `apiKeyUID` = ?', 'ii', [$newLimit, $keyUID]); // Saved.
            }

            if ($changed === false) // The database refused.
            {
                $actionError = g2ml_words('key_limit.error_failed', 'The limit could not be saved. Please try again.'); // Say so.
            }
            else
            {
                logActivity('api_key_limit_changed', 'success', 200, [ // Who changed which key, and how.
                    'userUID' => (int) $_SESSION['user_uid'], // Who.
                    'logData' => ['apiKeyUID' => $keyUID, 'from' => $foundKey['perMinuteLimitOverride'], 'to' => $newLimit], // The change.
                ]);

                if ($newLimit === null) // Cleared.
                {
                    $actionSuccess = g2ml_words('key_limit.cleared', 'Saved. This key uses the ordinary limit again.'); // Say so.
                }
                else
                {
                    $actionSuccess = g2ml_words('key_limit.saved', 'Saved. This key may now make {limit} requests each minute.', ['limit' => $newLimit]); // Say so.
                }

                $GLOBALS['_g2ml_after_save'] = ['message' => $actionSuccess]; // Redirect, so a reload does not send the form again (#293).
                $foundKey['perMinuteLimitOverride'] = $newLimit; // Shown as it now is.
            }
        }
    }
}

// What the number box shows.
$shownLimit = ''; // Empty means the ordinary limit.

if ($foundKey !== null && isset($foundKey['perMinuteLimitOverride'])) // This key has its own.
{
    $shownLimit = (string) $foundKey['perMinuteLimitOverride']; // Shown.
}

// Every key with a number of its own.
$ownLimitKeys = []; // None until read.

if ($columnPresent) // The column is there.
{
    $listed = dbSelect('SELECT `apiKeyPrefix`, `keyName`, `orgHandle`, `perMinuteLimitOverride` FROM `tblAPIKeys` WHERE `perMinuteLimitOverride` IS NOT NULL ORDER BY `orgHandle`, `keyName`'); // Those keys.

    if (is_array($listed)) // Read.
    {
        $ownLimitKeys = $listed; // Shown below.
    }
}
?>

<section class="py-4" aria-labelledby="staff-key-limit-heading">
    <div class="container">
        <h1 id="staff-key-limit-heading" class="h2 mb-2">
            <i class="fas fa-gauge-high me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.intro', 'Every API key may make {limit} requests each minute. Here one key can be given its own number, higher or lower. Other keys are not changed. The daily limit still applies.', ['limit' => $sharedLimit])); // What the page is for. ?></p>

        <?php if (!$isLiveCopy) { // A test copy: say so. ?>
        <div class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.test_copy_notice', 'This is not the live copy of the site. Limits can be read here, but not changed.')); // Why there is no button. ?></div>
        <?php } // End of the notice. ?>
        <?php if (!$columnPresent) { // Migration 062 not applied. ?>
        <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.no_column', 'The database does not have migration 062 yet, so every key uses the ordinary limit. Apply migration 062.')); // Say what to do. ?></div>
        <?php } // End of the warning. ?>
        <?php if ($actionSuccess !== '') { // A change was made. ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($actionSuccess); // What. ?></div>
        <?php } // End of success. ?>
        <?php if ($actionError !== '') { // Something went wrong. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($actionError); // What. ?></div>
        <?php } // End of error. ?>

        <form action="/staff/api-key-limits" method="GET" class="mb-4">
            <label for="key-limit-search" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.find_label', 'The first 8 characters of the key, after g2ml_')); // The label. ?></label>
            <input type="text" class="form-control mb-2" id="key-limit-search" name="key" maxlength="13" autocomplete="off" aria-describedby="key-limit-search-help" value="<?php echo g2ml_sanitiseOutput($keyStart); // Only an accepted value is shown again. ?>">
            <div id="key-limit-search-help" class="form-text mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.find_help', 'Do not paste a whole key. The person who holds it can read the first characters from their API keys page.')); // Help. ?></div>
            <button type="submit" class="btn btn-outline-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.find_button', 'Find key')); // Search. ?></button>
        </form>

        <?php if ($foundKey !== null) { // A key to show. ?>
        <section class="card shadow-sm mb-4" aria-labelledby="key-limit-found-heading">
            <div class="card-body">
                <h2 id="key-limit-found-heading" class="h5 text-break">g2ml_<?php echo g2ml_sanitiseOutput((string) $foundKey['apiKeyPrefix']); // Which key. ?></h2>
                <dl class="row">
                    <dt class="col-sm-3"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.label_name', 'Name of the key')); // The name. ?></dt>
                    <dd class="col-sm-9 text-break"><?php echo g2ml_sanitiseOutput((string) $foundKey['keyName']); // Its value. ?></dd>
                    <dt class="col-sm-3"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.label_organisation', 'Organisation')); // The name. ?></dt>
                    <dd class="col-sm-9 text-break"><?php echo g2ml_sanitiseOutput((string) $foundKey['orgHandle']); // Its value. ?></dd>
                    <dt class="col-sm-3"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.label_state', 'State')); // The name. ?></dt>
                    <dd class="col-sm-9"><?php if ((int) $foundKey['isActive'] === 1) { echo g2ml_sanitiseOutput(g2ml_words('key_limit.state_on', 'Switched on')); } else { echo g2ml_sanitiseOutput(g2ml_words('key_limit.state_off', 'Switched off')); } // On or off. ?></dd>
                </dl>
                <?php if ($isLiveCopy && $columnPresent) { // The form, where a change can be saved. ?>
                <form action="/staff/api-key-limits?key=<?php echo g2ml_sanitiseOutput(rawurlencode((string) $foundKey['apiKeyPrefix'])); // Keeps the key on the page. ?>" method="POST" novalidate="novalidate">
                    <?php echo g2ml_csrfField('key_limit'); // This form's token. ?>
                    <input type="hidden" name="key_start" value="<?php echo g2ml_sanitiseOutput((string) $foundKey['apiKeyPrefix']); // Which key. ?>">
                    <label for="key-limit-number" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.label_limit', 'Requests each minute for this key')); // The label. ?></label>
                    <input type="number" class="form-control" id="key-limit-number" name="minute_limit" min="1" max="10000" step="1" inputmode="numeric" aria-describedby="key-limit-number-help" value="<?php echo g2ml_sanitiseOutput($shownLimit); // The number now. ?>">
                    <div id="key-limit-number-help" class="form-text mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.help_limit', 'A whole number from 1 to 10000. Leave it empty to use the ordinary limit.')); // The limits. ?></div>
                    <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.save', 'Save')); // Do it. ?></button>
                </form>
                <?php } // End of the form. ?>
            </div>
        </section>
        <?php } // End of the key. ?>

        <h2 class="h5"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.list_heading', 'Keys with their own limit')); // The list's heading. ?></h2>
        <?php if (count($ownLimitKeys) === 0) { // Nothing to list. ?>
        <p><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.list_none', 'No key has its own limit.')); // Say so. ?></p>
        <?php } else { // A table of them. ?>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.label_start', 'Key starts with')); // Column. ?></th>
                        <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.label_name', 'Name of the key')); // Column. ?></th>
                        <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.label_organisation', 'Organisation')); // Column. ?></th>
                        <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_words('key_limit.label_limit', 'Requests each minute for this key')); // Column. ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($ownLimitKeys as $ownLimitKey) { // One row each. ?>
                    <tr>
                        <td class="font-monospace"><a href="/staff/api-key-limits?key=<?php echo g2ml_sanitiseOutput(rawurlencode((string) $ownLimitKey['apiKeyPrefix'])); // Open it. ?>"><?php echo g2ml_sanitiseOutput((string) $ownLimitKey['apiKeyPrefix']); // Its start. ?></a></td>
                        <td class="text-break"><?php echo g2ml_sanitiseOutput((string) $ownLimitKey['keyName']); // Its name. ?></td>
                        <td class="text-break"><?php echo g2ml_sanitiseOutput((string) $ownLimitKey['orgHandle']); // Whose. ?></td>
                        <td><?php echo (int) $ownLimitKey['perMinuteLimitOverride']; // A number. ?></td>
                    </tr>
                    <?php } // End of the rows. ?>
                </tbody>
            </table>
        </div>
        <?php } // End of the list. ?>
    </div>
</section>
