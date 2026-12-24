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
 * 🧽 Go2My.Link — API v1 handler: POST /api/v1/erasures/{code} (#447, D-170)
 * ============================================================================
 *
 * Erases one short link for good. Scope urls:erase. The work itself is in
 * web/_functions/link_erasure.php; this file checks the request and turns the
 * outcome into a reply.
 *
 * Not DELETE urls/{code}: that one only switches a link off, and apps rely on
 * it. A separate address also means nobody erases by accident.
 *
 * @package    Go2My.Link
 * @subpackage API
 * @since      #447
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
$g2mlGuardScriptPath = ''; // Not reported: nothing to compare.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // Asked for directly.
{
    header('Location: https://go2my.link'); // Send them to the site.
    exit; // Run nothing here.
}
unset($g2mlGuardScriptPath); // Keep the global scope clean.

// The erasure itself.
require_once dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'link_erasure.php'; // The functions used below.

/** How long one call may spend clearing history before leaving it to the timed job, in seconds. */
const G2ML_API_ERASE_HISTORY_SECONDS = 2;

/**
 * Handle POST /api/v1/erasures/{code}.
 *
 * Body: {"confirm": "erase", "qr_external_uuid": "…" (required when the link
 * has one), "qr_external_id": 123 (required when the link has only that),
 * "reference": "…" (optional)}.
 *
 * @param  array<string, mixed> $keyRow   The verified API key row.
 * @param  array<string, mixed> $context  requestId, routeParams.code and the decoded body.
 * @return array<string, mixed>           {short_code, erased, erased_at, history_erased}
 *
 * @throws G2mlApiHandlerException  403, 404, 409, 422, 429 or 503; see docs/API.md.
 */
function g2ml_apiHandleLinkErase(array $keyRow, array $context): array
{
    // A test site shares the live database, so it never erases (as D-106).
    if (g2ml_linkErasureRefusedOnTestCopy()) // Test copies and test addresses.
    {
        throw new G2mlApiHandlerException(403, 'Links cannot be erased from a test site.', null, 'not_on_test_site'); // Refused.
    }

    $code = ''; // The code from the address.
    $body = []; // The fields sent.

    if (isset($context['routeParams']['code'])) // The route gave one.
    {
        $code = (string) $context['routeParams']['code']; // As text.
    }

    if (isset($context['body']) && is_array($context['body'])) // The body was decoded.
    {
        $body = $context['body']; // The fields.
    }

    // The same characters the route allows, checked again here.
    if (preg_match('/^[A-Za-z0-9_-]{1,50}\z/', $code) !== 1) // Only the route's characters.
    {
        throw new G2mlApiHandlerException(404, 'No such short URL in this account.', null, 'link_not_found'); // As if unknown.
    }

    // Nothing is erased unless the request says so in words.
    if (!isset($body['confirm']) || $body['confirm'] !== 'erase') // The word itself.
    {
        throw new G2mlApiHandlerException(422, 'Send "confirm": "erase". Erasing cannot be undone.', 'confirm'); // Say what is needed.
    }

    $qrUuid = null; // The QR code's id, when sent.

    if (isset($body['qr_external_uuid'])) // Sent.
    {
        if (!is_string($body['qr_external_uuid'])) // Not text.
        {
            throw new G2mlApiHandlerException(422, 'qr_external_uuid must be a string.', 'qr_external_uuid'); // Refused.
        }

        $qrUuid = $body['qr_external_uuid']; // Kept for the check.
    }

    $qrId = null; // CueRCode's number for the QR code, when sent.

    if (isset($body['qr_external_id'])) // Sent.
    {
        $sent = $body['qr_external_id']; // As sent.

        if (is_string($sent) && preg_match('/^[1-9][0-9]{0,17}\z/', $sent) === 1) // Digits in a string, as when creating.
        {
            $sent = (int) $sent; // As a number.
        }

        if (!is_int($sent) || $sent < 1) // Not a positive whole number.
        {
            throw new G2mlApiHandlerException(422, 'qr_external_id must be a positive integer.', 'qr_external_id'); // Refused.
        }

        $qrId = $sent; // Kept for the check.
    }

    $reference = null; // The app's own reference, when sent.

    if (isset($body['reference'])) // Sent.
    {
        // Letters, digits and . _ : - only, so that no name or address can be put in the record.
        if (!is_string($body['reference']) || preg_match('/^[A-Za-z0-9._:-]{1,64}\z/', $body['reference']) !== 1) // Plain token only.
        {
            throw new G2mlApiHandlerException(422, 'reference must be 1 to 64 letters, digits, dots, colons, underscores or hyphens.', 'reference'); // Refused.
        }

        $reference = $body['reference']; // Kept for the record.
    }

    $keyOwner  = 0; // The key's owner.
    $apiKeyUID = 0; // The key.

    if (isset($keyRow['userUID'])) // The key names its owner.
    {
        $keyOwner = (int) $keyRow['userUID']; // Their number.
    }

    if (isset($keyRow['apiKeyUID'])) // The key's own number.
    {
        $apiKeyUID = (int) $keyRow['apiKeyUID']; // For the record.
    }

    $requestId = ''; // Kept in the record.

    if (isset($context['requestId'])) // The front controller gave one.
    {
        $requestId = (string) $context['requestId']; // For the record.
    }

    $result = g2ml_linkErase($code, (string) $keyRow['orgHandle'], $keyOwner, $apiKeyUID, $qrUuid, $reference, $requestId, $qrId); // Erase, or learn why not.

    if ($result['outcome'] === 'disabled') // The cap is 0; a finished erasure was answered before this.
    {
        throw new G2mlApiHandlerException(403, 'Erasing links is switched off at present.', null, 'erasing_disabled'); // Refused.
    }

    if ($result['outcome'] === 'not_found') // Unknown, or somebody else's.
    {
        throw new G2mlApiHandlerException(404, 'No such short URL in this account.', null, 'link_not_found'); // Same answer for both.
    }

    if ($result['outcome'] === 'blocked') // D-170.
    {
        throw new G2mlApiHandlerException(409, 'Go2My.Link staff have blocked this link, so it cannot be erased while the block is in place.', null, 'link_blocked_by_staff'); // Refused while blocked.
    }

    if ($result['outcome'] === 'not_erasable') // D-170.
    {
        throw new G2mlApiHandlerException(403, 'Only links made through the API can be erased through the API.', null, 'link_not_erasable'); // Refused.
    }

    if ($result['outcome'] === 'qr_mismatch') // Wrong or missing QR code id.
    {
        throw new G2mlApiHandlerException(409, $result['field'] . ' does not match the QR code on this link.', $result['field'], 'qr_uuid_mismatch'); // Refused.
    }

    if ($result['outcome'] === 'limit') // The daily limit.
    {
        throw new G2mlApiHandlerException(429, 'This organisation has erased as many links as it may in 24 hours.', null, 'erase_limit_daily', [], (int) $result['retryAfter']); // With how long to wait.
    }

    if ($result['outcome'] !== 'erased') // Nothing was changed.
    {
        throw new G2mlApiHandlerException(503, 'The link could not be erased just now. Nothing was changed; please try again.', null, 'service_unavailable'); // Try again later.
    }

    $historyErased = (bool) $result['historyErased']; // Finished before.

    if (!$historyErased) // A first pass now; the timed job does the rest.
    {
        $historyErased = g2ml_linkErasureFinishHistory((int) $result['erasureUID'], microtime(true) + G2ML_API_ERASE_HISTORY_SECONDS); // A short first pass.
    }

    return [ // The reply.
        'short_code'     => $result['shortCode'], // Which link.
        'erased'         => true, // Always true here.
        'erased_at'      => $result['erasedAt'], // When (UTC).
        'history_erased' => $historyErased, // Whether the history is finished.
    ];
}
