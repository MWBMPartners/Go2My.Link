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
 * 🧪 Unit tests — a test copy's own values (#158), without a database
 * ============================================================================
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/test_copy.php'; // The code under test.

test('#158: only a copy whose folder or marker names a test copy is one', function (): void
{
    foreach (['alpha', 'beta', 'rc'] as $name) // Each test copy.
    {
        assert_same($name, g2ml_testCopyNameFor($name)); // By its channel.
    }

    assert_same(null, g2ml_testCopyNameFor('live')); // The live copy.
    assert_same(null, g2ml_testCopyNameFor('unknown')); // Unmarked, whatever address reaches it.
});

test('#158: only live, or an unmarked copy on the built-in server, may change live settings', function (): void
{
    foreach (['apache2handler', 'cgi-fcgi', 'fpm-fcgi', 'litespeed', 'cli', 'cli-server'] as $interface) // Each way PHP runs.
    {
        assert_true(g2ml_liveSettingSavesAllowedFor('live', $interface)); // Live always may.

        foreach (['alpha', 'beta', 'rc'] as $name) // Test copies never may.
        {
            assert_false(g2ml_liveSettingSavesAllowedFor($name, $interface)); // Refused.
        }

        assert_same($interface === 'cli-server', g2ml_liveSettingSavesAllowedFor('unknown', $interface), $interface); // Local development only.
    }
});

test('#158: the shared settings are recognised, whatever their capitals', function (): void
{
    foreach (['cron.enabled', 'retention.error_log_days', 'gdpr.x', 'security.x', 'Cron.Enabled', 'auth.password_reset_expiry',
        'org.invitation_expiry', 'captcha.turnstile_secret_key', 'Captcha.reCAPTCHA_Secret_Key', 'captcha.provider', 'Captcha.Provider',
        'captcha.turnstile_site_key', 'captcha.recaptcha_site_key', // The site keys pair with the secrets (#158 review).
        'linkspage.adult_domains', 'legal.terms_version', 'shortcode.allowed_chars', 'Shortcode.Default_Length', 'shortcode.anonymous_length', // D-112.
        'cuercode.scan_source_param', 'cuercode.scan_source_value', 'Analytics.GeoIP_DB_Path'] as $shared) // Shared: they decide what goes into records live trusts (D-112).
    {
        assert_true(g2ml_testCopySettingIsShared($shared), $shared); // Each is shared.
    }

    foreach (['site.name', 'cronjob.x', 'api.security.x', 'captchas.x', 'organisation.x', 'legal.privacy_version', 'shortcode.default_length_x', 'cuercode.integration_enabled'] as $own) // Not shared.
    {
        assert_false(g2ml_testCopySettingIsShared($own), $own); // Each may differ.
    }
});

test('#158: no file of the old data move mentions the test copy table', function (): void
{
    $sql   = dirname(__DIR__, 2) . '/web/_sql/'; // Where the SQL lives.
    $files = [$sql . 'move_old_data.php', $sql . 'dry_run.sql', $sql . 'verify_old_data_move.sql']; // The programme and checks.

    foreach (glob($sql . 'migrations/00[0-8]_*.sql') as $file) // The move's own migrations.
    {
        $files[] = $file; // Include it.
    }

    assert_true(count($files) >= 11, 'The files of the move were not all found'); // Guard against an empty search.

    foreach ($files as $file) // Read each.
    {
        $text = file_get_contents($file); // Its text.
        assert_true(is_string($text), $file); // It was read.
        assert_false(stripos((string) $text, 'tblTestCopyValues') !== false, $file . ' mentions the table'); // It must not be named.
    }
});

test('#158: migration 053 creates exactly the table the schema file does', function (): void
{
    $sql    = dirname(__DIR__, 2) . '/web/_sql/'; // Where the SQL lives.
    $create = []; // The statement from each file.

    foreach (['schema/055_test_copy_values.sql', 'migrations/053_test_copy_values.sql'] as $file) // Both files.
    {
        $text = (string) file_get_contents($sql . $file); // Its text.
        $from = strpos($text, 'CREATE TABLE IF NOT EXISTS'); // Where the statement begins.
        assert_true($from !== false, $file); // It is there.
        $create[] = substr($text, (int) $from); // The rest of the file.
    }

    assert_same($create[0], $create[1]); // Identical.
});
