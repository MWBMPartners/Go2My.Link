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
 * Go2My.Link — a small example of calling the API from your own server (#442)
 * ============================================================================
 *
 * It makes a link (safely, so that a lost reply does not make two), changes it,
 * and looks for the link of a QR code. Run it on a server, never in a browser
 * or a phone app: it needs a secret key.
 *
 * Settings come from environment variables, so that no key is written here:
 *   G2ML_API_BASE  The address of the API, such as https://go2my.link/api/v1
 *   G2ML_API_KEY   Your app's key.
 *
 * Usage:
 *   php go2mylink_api_example.php <your own reference> [<QR code id>]
 *
 * The reference is any value that is new for each link you want, such as the
 * number of the record in your own database. Do not put personal data in it.
 * Running the program again with the same reference within 24 hours makes
 * nothing new.
 *
 * The guide: docs/API_INTEGRATION.md.
 *
 * @package    Go2My.Link
 * @subpackage Examples
 * @since      #442
 *
 * 📖 Reference: https://www.php.net/manual/en/context.http.php
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

const G2ML_EXAMPLE_ATTEMPTS = 4; // How often one call is tried before giving up.

const G2ML_EXAMPLE_LONGEST_WAIT = 60; // Never wait longer than this here; a real app would queue the work instead.

/**
 * Send one call, once.
 *
 * @param  string                    $method   GET, POST or PUT.
 * @param  string                    $path     After the base address, such as "/urls".
 * @param  array<string, mixed>|null $body     Sent as JSON, or null for none.
 * @param  array<int, string>        $headers  More header lines.
 * @return array{status: int, retryAfter: int, reply: array<string, mixed>}  Status 0 means no reply came.
 */
function g2mlExampleSend(string $method, string $path, ?array $body, array $headers): array // One attempt.
{
    $base = rtrim((string) getenv('G2ML_API_BASE'), '/'); // Where the API is.

    $headers[] = 'Authorization: Bearer ' . (string) getenv('G2ML_API_KEY'); // The secret key.
    $headers[] = 'Content-Type: application/json'; // The body is JSON.

    $options = [ // How to send it.
        'method'          => $method, // What to do.
        'ignore_errors'   => true, // Read refusals too.
        'follow_location' => 0, // Never send the key on to another address.
        'timeout'         => 60, // Seconds; a bulk call can take a while.
    ];

    if ($body !== null) // There is something to send.
    {
        $options['content'] = (string) json_encode($body); // As JSON.
    }

    $options['header'] = implode("\r\n", $headers); // One header per line.

    $none   = ['status' => 0, 'retryAfter' => 0, 'reply' => []]; // The answer when nothing came back.
    $stream = @fopen($base . $path, 'r', false, stream_context_create(['http' => $options])); // Send it.

    if ($stream === false) // No reply: the network failed, or the wait ran out.
    {
        return $none; // It may or may not have arrived.
    }

    $meta = stream_get_meta_data($stream); // The status line and headers.
    $text = (string) stream_get_contents($stream); // The body.
    fclose($stream); // Finished.

    $answer           = $none; // Filled below.
    $answer['status'] = (int) substr((string) $meta['wrapper_data'][0], 9, 3); // The status number.

    foreach ($meta['wrapper_data'] as $line) // Each header.
    {
        if (stripos($line, 'Retry-After:') === 0) // How long to wait.
        {
            $answer['retryAfter'] = (int) trim(substr($line, 12)); // Seconds.
        }
    }

    $decoded = json_decode($text, true); // The reply.

    if (is_array($decoded)) // It was JSON.
    {
        $answer['reply'] = $decoded; // Keep it.
    }

    return $answer; // To the caller.
}

/**
 * Send one call, trying again only when that is safe and may help.
 *
 * Use this for reading and for PUT (sending the same change twice does no
 * harm), and for a create only with an Idempotency-Key.
 *
 * @param  string                    $method
 * @param  string                    $path
 * @param  array<string, mixed>|null $body
 * @param  array<int, string>        $headers
 * @return array<string, mixed>                The reply's "data".
 *
 * @throws RuntimeException  When the call was refused, or did not get through.
 */
function g2mlExampleCall(string $method, string $path, ?array $body = null, array $headers = []): array // With retries.
{
    for ($attempt = 1; $attempt <= G2ML_EXAMPLE_ATTEMPTS; $attempt++) // A few tries.
    {
        $answer = g2mlExampleSend($method, $path, $body, $headers); // Try.

        if ($answer['status'] >= 200 && $answer['status'] < 300) // It worked.
        {
            return $answer['reply']['data']; // The data.
        }

        $name = 'no_reply'; // When there is no error name.

        if (isset($answer['reply']['error']['error_code'])) // The API said why.
        {
            $name = (string) $answer['reply']['error']['error_code']; // The stable name.
        }

        // Worth another try: no reply, too many calls, a passing fault, or the first call still running.
        $again = ($answer['status'] === 0 || $answer['status'] === 429 || $answer['status'] === 503 || $name === 'idempotency_in_progress');

        if ($name === 'api_disabled') // The API is switched off: asking again at once cannot help.
        {
            $again = false; // Try much later instead.
        }

        $wait = $answer['retryAfter']; // What the API asked for.

        if ($wait === 0) // It asked for nothing.
        {
            $wait = $attempt * $attempt; // 1, 4, 9 seconds.
        }

        if (!$again || $attempt === G2ML_EXAMPLE_ATTEMPTS || $wait > G2ML_EXAMPLE_LONGEST_WAIT) // Stop here.
        {
            $requestId = 'none'; // When there is none.

            if (isset($answer['reply']['meta']['requestId'])) // The reply carried one.
            {
                $requestId = (string) $answer['reply']['meta']['requestId']; // Quote it when asking for help.
            }

            throw new RuntimeException($method . ' ' . $path . ' failed: status ' . $answer['status'] . ', ' . $name . ', request id ' . $requestId); // Say what happened.
        }

        sleep($wait); // Then try again.
    }

    throw new RuntimeException($method . ' ' . $path . ' was not tried.'); // Only if the number of attempts is set to none.
}

/**
 * Stop unless the settings are there and the key would travel encrypted.
 *
 * @return void
 *
 * @throws RuntimeException
 */
function g2mlExampleCheckSettings(): void // Before anything is sent.
{
    $base = (string) getenv('G2ML_API_BASE'); // The address.

    if ($base === '' || (string) getenv('G2ML_API_KEY') === '') // One is missing.
    {
        throw new RuntimeException('Set G2ML_API_BASE and G2ML_API_KEY first.'); // Say which.
    }

    // Plain HTTP would send the key unprotected. Only a test on this machine may use it.
    $onThisMachine = (parse_url($base, PHP_URL_SCHEME) === 'http' && parse_url($base, PHP_URL_HOST) === 'localhost'); // A test here.

    if (parse_url($base, PHP_URL_SCHEME) !== 'https' && !$onThisMachine) // Not protected.
    {
        throw new RuntimeException('G2ML_API_BASE must start with https://'); // Refuse to send.
    }
}

try // Any refusal is printed, not hidden.
{
    g2mlExampleCheckSettings(); // Safe to start.

    if (!isset($argv[1]) || $argv[1] === '') // No reference given.
    {
        throw new RuntimeException('Give a reference of your own, such as a record number.'); // Needed for safe retries.
    }

    $reference = $argv[1]; // Yours.

    // 1. Make a link. The same reference gives the same Idempotency-Key, so
    //    running this again (or a retry after a lost reply) makes nothing new.
    $name = 'example-' . hash('sha256', $reference); // Always 1 to 255 visible characters.
    $link = g2mlExampleCall('POST', '/urls', ['destination_url' => 'https://example.com/welcome'], ['Idempotency-Key: ' . $name]); // Create.
    echo 'code=' . $link['short_code'] . PHP_EOL; // Keep this in your own database.
    echo 'address=' . $link['short_url'] . PHP_EOL; // What to show people.

    // 2. Change it. Sending a change twice does no harm.
    $changed = g2mlExampleCall('PUT', '/urls/' . rawurlencode($link['short_code']), ['destination_url' => 'https://example.com/new-page', 'title' => 'Example']); // Change.
    echo 'destination=' . $changed['destination_url'] . PHP_EOL; // Where it goes now.

    // 3. Find the link of a QR code, when one is named.
    if (isset($argv[2]) && $argv[2] !== '') // An id was given.
    {
        $found = g2mlExampleCall('GET', '/urls?qr_external_uuid=' . rawurlencode($argv[2])); // Search.

        foreach ($found['items'] as $item) // None or one.
        {
            echo 'qr_link=' . $item['short_code'] . PHP_EOL; // Its code.
        }
    }
}
catch (RuntimeException $error) // Something was refused or did not get through.
{
    fwrite(STDERR, $error->getMessage() . PHP_EOL); // Say what.
    exit(1); // Failed.
}
