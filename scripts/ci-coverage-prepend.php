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
 * 📏 Record which lines of web/ a test process runs (#341)
 * ============================================================================
 *
 * Loaded before every PHP script of a coverage run, by the "auto_prepend_file"
 * setting (https://www.php.net/manual/en/ini.core.php#ini.auto-prepend-file).
 * That covers the test runners, their child processes and the web servers they
 * start. It does nothing unless the PCOV extension is loaded and
 * G2ML_COVERAGE_DIR names a folder. It prints nothing.
 *
 * Several tests serve a COPY of web/ from a temporary folder. A file in a copy
 * is counted for the repository's file only when the two are identical, so the
 * line numbers are sure to match.
 *
 * @package    Go2My.Link
 * @since      #341
 * ============================================================================
 */

declare(strict_types=1);

// Only in a coverage run. https://github.com/krakjoe/pcov
if (extension_loaded('pcov') && getenv('G2ML_COVERAGE_DIR') !== false && getenv('G2ML_COVERAGE_DIR') !== '')
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'ci-coverage-lib.php'; // The path mapping.

    \pcov\start(); // Begin recording.

    // A shutdown function registered from inside a shutdown function runs last,
    // so the lines run by the application's own shutdown functions are counted.
    register_shutdown_function(static function (): void
    {
        register_shutdown_function(static function (): void
        {
            \pcov\stop(); // Stop recording.
            $kept = g2mlCoverage_mapToRepository(\pcov\collect(), dirname(__DIR__)); // Keep the repository's web/ files.

            if (count($kept) === 0) // This process ran none of them.
            {
                return; // Nothing to write.
            }

            $file = getenv('G2ML_COVERAGE_DIR') . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.json'; // A new name each time.
            file_put_contents($file, (string) json_encode($kept)); // Save for the report.
        });
    });
}
