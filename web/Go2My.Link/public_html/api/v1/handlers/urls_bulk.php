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
 * 📦 Go2My.Link — API v1 Handler: POST /api/v1/urls/bulk (#39)
 * ============================================================================
 *
 * Batch-creates up to G2ML_API_BULK_MAX_ITEMS short URLs in one request,
 * reusing createShortURL() per row exactly like g2ml_apiHandleUrlsCreate()
 * (same identity binding: the verified key's own org/user/key, never a
 * client-supplied value). This is deliberately a plain sequential loop, NOT a
 * single all-or-nothing database transaction — the whole point of a bulk
 * endpoint's contract is PARTIAL success: one row's failure (a taken alias, a
 * blocked destination) must never roll back the rows that already succeeded.
 * Each row's outcome is reported independently in the `results` array.
 *
 * @package    Go2My.Link
 * @subpackage API
 * @version    1.0.0
 * @since      v1.1.0 — Phase 7 (#39)
 *
 * 📖 References:
 *     - web/Go2My.Link/_functions/shorturl_create.php — createShortURL()
 *     - web/Go2My.Link/public_html/api/v1/handlers/urls.php — g2ml_apiHandleUrlsCreate() (single-row sibling)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
$g2mlGuardScriptPath = ''; // Not reported: treat it as empty so the guard does nothing (it must stay the first code line, the test-site gate test looks for it).
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Use the reported path, always as a string for the comparison below.
}
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// Set the per-request item cap once, unless another file already did.
if (!defined('G2ML_API_BULK_MAX_ITEMS'))
{
    define('G2ML_API_BULK_MAX_ITEMS', 100);
}

/**
 * Handle POST /api/v1/urls/bulk.
 *
 * Request body: {"items": [ {destination_url, custom_code?, title?, tags?}, ... ]}
 * (up to G2ML_API_BULK_MAX_ITEMS entries).
 *
 * @param  array $keyRow   The verified API key row.
 * @param  array $context  Request context; 'body' carries the decoded JSON.
 * @return array            {results: array<int, array{input_index:int, success:bool, short_code?:string, short_url?:string, error?:string, error_code?:string}>}
 *
 * @throws G2mlApiHandlerException  422 when 'items' is missing/malformed,
 *                                   empty, or over the per-request cap; 429 or
 *                                   503 from the hourly limit on links. A
 *                                   per-row validation/create failure is
 *                                   NEVER thrown — it is captured in that
 *                                   row's own result entry so sibling rows
 *                                   still get a chance to succeed.
 */
function g2ml_apiHandleUrlsBulkCreate(array $keyRow, array $context): array
{
    $body = [];

    // Use the decoded JSON body from the context only when it is an array; otherwise the body stays empty.
    if (isset($context['body']) && is_array($context['body']))
    {
        $body = $context['body'];
    }

    // The items field must exist and be a plain list (not an object or a scalar), otherwise refuse with 422.
    if (!isset($body['items']) || !is_array($body['items']) || !array_is_list($body['items']))
    {
        throw new G2mlApiHandlerException(422, 'items must be an array of URL objects.', 'items');
    }

    // The list of rows to create.
    $items = $body['items'];

    // An empty list gives nothing to do, so refuse with 422.
    if (count($items) === 0)
    {
        throw new G2mlApiHandlerException(422, 'items must contain at least one entry.', 'items');
    }

    // More rows than the cap allows: refuse the whole request with 422.
    if (count($items) > G2ML_API_BULK_MAX_ITEMS)
    {
        throw new G2mlApiHandlerException(422, 'items must contain no more than ' . G2ML_API_BULK_MAX_ITEMS . ' entries.', 'items');
    }

    // The key's own organisation, owning user and key id, all taken from the verified key row.
    $orgHandle = (string) $keyRow['orgHandle'];
    $userUID   = (int) $keyRow['userUID'];
    $apiKeyUID = (int) $keyRow['apiKeyUID'];

    // Collect one result entry per submitted row, in the same order.
    $results = [];

    // Every destination is looked up BEFORE the key's lock is taken: up to 100
    // lookups can take many seconds, and the key's other creates wait on that
    // lock (#439).
    _g2ml_apiUrlsRefuseWhenFull($keyRow, count($items)); // No lookups for a key with no room.
    $checked = []; // Row number => that row's destination check.

    foreach ($items as $inputIndex => $item) // Each row that names a destination.
    {
        if (is_array($item) && isset($item['destination_url']) && is_string($item['destination_url']) && trim($item['destination_url']) !== '') // It has one.
        {
            $checked[$inputIndex] = G2mlCheckedDestination::check($item['destination_url']); // Slow, so not under the lock.
        }
    }

    // The hourly limit on links one key makes (D-174): every link asked for
    // counts, and the key's place is held until the last row is done.
    $room = _g2ml_apiUrlsOpenCreateRoom($keyRow, count($items)); // Refuses before any row is tried.

    try // Let go on every path.
    {
        // Try each row on its own; a bad row is recorded in its result and never stops the others.
        foreach ($items as $inputIndex => $item)
        {
            $rowCheck = null; // A row with no destination has none.

            if (isset($checked[$inputIndex])) // This row's was looked up.
            {
                $rowCheck = $checked[$inputIndex]; // Hand it on.
            }

            $results[] = _g2ml_apiUrlsBulkCreateOne((int) $inputIndex, $item, $orgHandle, $userUID, $apiKeyUID, $rowCheck); // This row's result.
        }
    }
    finally // Made or not.
    {
        g2ml_apiCreateLimitClose($room); // The next call may go.
    }

    return ['results' => $results];
}

/**
 * Validate and attempt one row of a bulk-create request, reusing
 * createShortURL(). Every failure path (bad shape, missing field, create
 * rejection) is captured into the returned row rather than thrown, so a
 * single bad row can never abort the sibling rows already processed or still
 * to come.
 *
 * @param  int    $inputIndex  The row's position in the submitted items array.
 * @param  mixed  $item        The raw (pre-validation) item value.
 * @param  string $orgHandle   The verified key's own org (never client-supplied).
 * @param  int    $userUID     The verified key's own owning user.
 * @param  int    $apiKeyUID   The verified key's own apiKeyUID.
 * @param  G2mlCheckedDestination|null $checked  The row's destination, looked up before the lock (#439).
 * @return array                {input_index, success, short_code?, short_url?, error?}
 */
function _g2ml_apiUrlsBulkCreateOne(int $inputIndex, mixed $item, string $orgHandle, int $userUID, int $apiKeyUID, ?G2mlCheckedDestination $checked): array // One row.
{
    if (!is_array($item))
    {
        return [
            'input_index' => $inputIndex,
            'success'     => false,
            'error'       => 'Each item must be an object.',
            'error_code'  => 'validation_failed', // Stable name (#360).
        ];
    }

    if (!isset($item['destination_url']) || !is_string($item['destination_url']) || trim($item['destination_url']) === '')
    {
        return [
            'input_index' => $inputIndex,
            'success'     => false,
            'error'       => 'destination_url is required and must be a non-empty string.',
            'error_code'  => 'validation_failed', // Stable name (#360).
        ];
    }

    // Start with no title; the title is optional.
    $itemTitle = null;

    if (isset($item['title']))
    {
        if (!is_string($item['title']))
        {
            return [
                'input_index' => $inputIndex,
                'success'     => false,
                'error'       => 'title must be a string.',
                'error_code'  => 'validation_failed', // Stable name (#360).
            ];
        }

        // Remove leading and trailing blank characters from the title.
        $itemTitleTrimmed = trim($item['title']);

        // The same limit as a single create; say so, rather than let the save fail (#454).
        if (mb_strlen($itemTitleTrimmed, 'UTF-8') > 255) // Longer than the database column.
        {
            return [ // This row only.
                'input_index' => $inputIndex, // Which row.
                'success'     => false, // Not made.
                'error'       => 'title must be 255 characters or fewer.', // What is wrong.
                'error_code'  => 'validation_failed', // Stable name (#360).
            ];
        }

        // Keep the title only when something is left after trimming.
        if ($itemTitleTrimmed !== '')
        {
            $itemTitle = $itemTitleTrimmed;
        }
    }

    // Start with no custom code; it is optional.
    $itemCustomCode = null;

    if (isset($item['custom_code']))
    {
        if (!is_string($item['custom_code']))
        {
            return [
                'input_index' => $inputIndex,
                'success'     => false,
                'error'       => 'custom_code must be a string.',
                'error_code'  => 'validation_failed', // Stable name (#360).
            ];
        }

        // Remove leading and trailing blank characters from the custom code.
        $itemCustomCode = trim($item['custom_code']);
    }

    // Start with no tags; they are optional.
    $itemTags = null;

    if (isset($item['tags']))
    {
        if (!is_string($item['tags']) && !is_array($item['tags']))
        {
            return [
                'input_index' => $inputIndex,
                'success'     => false,
                'error'       => 'tags must be a string or an array of strings.',
                'error_code'  => 'validation_failed', // Stable name (#360).
            ];
        }

        // Pass the tags on as given (a string or an array); createShortURL() checks them.
        $itemTags = $item['tags'];
    }

    // The optional start and end dates (#441).
    $itemStart = null; // None unless sent.
    $itemEnd   = null; // None unless sent.

    try // A bad date fails this row only.
    {
        if (isset($item['start_date'])) // A start was sent.
        {
            $itemStart = _g2ml_apiUrlsLinkDate($item['start_date'], 'start_date'); // Checked.
        }

        if (isset($item['end_date'])) // An end was sent.
        {
            $itemEnd = _g2ml_apiUrlsLinkDate($item['end_date'], 'end_date'); // Checked.
        }

        _g2ml_apiUrlsRequireDateOrder($itemStart, $itemEnd); // The end comes after the start.
    }
    catch (G2mlApiHandlerException $badDate) // Say which row.
    {
        return [ // This row only.
            'input_index' => $inputIndex, // Which row.
            'success'     => false, // Not made.
            'error'       => $badDate->getMessage(), // What is wrong.
            'error_code'  => 'validation_failed', // Stable name (#360).
        ];
    }

    // The settings handed to createShortURL(): always this key's own organisation and user, never anything the client sent.
    $createOptions = [
        'orgHandle'           => $orgHandle,
        'userUID'             => $userUID,
        'title'               => $itemTitle,
        'createdVia'          => 'api',
        'createdViaAPIKeyUID' => $apiKeyUID,
    ];

    // Only send a custom code when one was given and it is not empty after trimming.
    if ($itemCustomCode !== null && $itemCustomCode !== '')
    {
        $createOptions['customCode'] = $itemCustomCode;
    }

    if ($itemStart !== null) // Only when there is one.
    {
        $createOptions['startDate'] = $itemStart; // From when it works.
    }

    if ($itemEnd !== null) // Only when there is one.
    {
        $createOptions['endDate'] = $itemEnd; // Until when.
    }

    // Only send tags when some were given.
    if ($itemTags !== null)
    {
        $createOptions['tags'] = $itemTags;
    }

    // createShortURL() uses the earlier check only for exactly the address it was made for.
    $createOptions['checkedDestination'] = $checked; // Or null, and it checks now.

    // Try to create the short URL for the trimmed destination.
    $failedReads = dbFailedReadCount();
    $created     = createShortURL(trim($item['destination_url']), $createOptions);

    // Nobody knows whether this row's link was saved (#440). Asked first: what
    // follows says the row can be sent again.
    if (isset($created['outcomeUnknown']) && $created['outcomeUnknown'] === true) // The connection was lost.
    {
        return [ // This row only.
            'input_index' => $inputIndex, // Which row.
            'success'     => false, // Not known to be made.
            'error'       => G2ML_API_OUTCOME_UNKNOWN_MESSAGE, // Check first.
            'error_code'  => 'create_outcome_unknown', // Stable name (#360).
        ];
    }

    // Nothing was made and a read failed on the way: this row can be sent again (#434).
    if ($created['success'] !== true && (($checked !== null && $checked->readFailed === true) || dbFailedReadCount() !== $failedReads)) // A read failed, during the early check or since.
    {
        return [
            'input_index' => $inputIndex,
            'success'     => false,
            'error'       => g2ml_apiUnreadableError()->getMessage(),
            'error_code'  => 'service_unavailable', // Stable name (#360).
        ];
    }

    // The creation worked: report the new short code and URL.
    if ($created['success'] === true)
    {
        return [
            'input_index' => $inputIndex,
            'success'     => true,
            'short_code'  => $created['shortCode'],
            'short_url'   => $created['shortURL'],
        ];
    }

    // Default message, used when the create result carries no usable error text.
    $errorMessage = 'Failed to create the short URL.';

    // Use the create function's own error text when it gave a string.
    if (isset($created['error']) && is_string($created['error']))
    {
        $errorMessage = $created['error'];
    }

    // The same stable names as a single create (#360).
    $errorCode = g2ml_apiCreateErrorCode($created);

    if (isset($created['databaseFault']) && $created['databaseFault'] === true) // The database could not save it (#451).
    {
        $errorCode = 'service_unavailable'; // This row can be sent again.
    }

    if (isset($created['limitReached']) && $created['limitReached'] === true) // The switched-on link limit.
    {
        $errorCode = 'link_limit_reached'; // Its name.
    }

    if (isset($created['limitBusy']) && $created['limitBusy'] === true) // The limit could not be checked just then.
    {
        $errorCode = 'link_limit_busy'; // Its name.
    }

    return [
        'input_index' => $inputIndex,
        'success'     => false,
        'error'       => $errorMessage,
        'error_code'  => $errorCode, // Stable name (#360).
    ];
}
