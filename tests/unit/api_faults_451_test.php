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
 * 🧪 Unit test — a QR clash that cannot be looked up (#451)
 * ============================================================================
 *
 * The create handler is run in a PHP process of its own, with stand-ins for the
 * database, so that only the look-up of the clashing link fails. No real
 * database can be made to fail that one read: a view that could would also stop
 * the save before it.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #451
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

test('#451: a QR clash that cannot be looked up answers 503, not a clash with no details', function (): void // One case.
{
    $web    = dirname(__DIR__, 2) . '/web/'; // The site's code.
    $script = <<<'PHP'
<?php
function getSetting($key, $default = null) { if ($key === 'cuercode.integration_enabled') { return true; } return $default; } // The integration on.
function g2ml_apiKeyHasScope($keyRow, $scope) { return true; } // Every scope.
function g2ml_apiCreateLimitOpen($key, $wanted) { return ['state' => 'open', 'wait' => 0, 'locked' => 0]; } // Room for more.
function g2ml_apiCreateLimitClose($gate) {} // Nothing is held.
function g2ml_apiCreateLimitWait($key, $wanted) { return 0; } // Room for more.
class G2mlCheckedDestination { public bool $readFailed = false; public static function check($url) { return new self(); } } // The destination is fine.
function dbFailedReadCount() { return 0; } // No read failed during the create.
function g2ml_orgHandlesMatch($a, $b) { return strcasecmp($a, $b) === 0; } // As the database compares.
function dbSelectOne($sql, $types = '', $params = []) { return false; } // The look-up fails.
function createShortURL($url, $options) { return ['success' => false, 'error' => 'That QR code is already linked.', 'qrUuidTaken' => true]; } // A clash.
require getenv('G2ML_WEB') . '_functions/api_response.php'; // Load it.
require getenv('G2ML_WEB') . 'Go2My.Link/public_html/api/v1/handlers/urls.php'; // Load it.

try // Tidy up whatever happens.
{
    g2ml_apiHandleUrlsCreate(['userUID' => 1, 'orgHandle' => 'acme', 'apiKeyUID' => 1], ['body' => ['destination_url' => 'https://example.com/', 'qr_external_id' => 1, 'qr_external_uuid' => '00000000-0000-4000-8000-000000000451']]); // A create that names a QR code.
    echo 'no refusal'; // Say what happened.
}
catch (G2mlApiHandlerException $refusal) // The refusal expected.
{
    echo $refusal->getHttpStatusCode() . ' ' . $refusal->getErrorCode(); // Say what happened.
}
PHP;

    $file = tempnam(sys_get_temp_dir(), 'g2ml451'); // The script.
    file_put_contents($file, $script); // Written out.
    $said = shell_exec('G2ML_WEB=' . escapeshellarg($web) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1'); // Run it.
    unlink($file); // Tidy up.

    assert_same('503 service_unavailable', trim((string) $said)); // As expected.
});
