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
 * 🧪 Unit test — saving the data export file (#311)
 * ============================================================================
 *
 * g2ml_writeExportFile() must say "saved" only when every byte was written. A
 * stand-in file system (a PHP stream wrapper) accepts only the first few bytes,
 * as a disk does when it fills up part way.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php';

/**
 * A stand-in file system that takes at most $room bytes.
 */
class G2mlShortWriteStream
{
    public static int $room = 0;
    public static array $removed = array();
    public $context;

    /**
     * Pretend the file opened fine.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /**
     * Accept at most the bytes that are left in the room and report how many were taken.
     */
    public function stream_write(string $data): int
    {
        // Take the smaller of the data length and the room left, and use up that much room.
        $taken = min(self::$room, strlen($data));
        self::$room -= $taken;

        return $taken;
    }

    /**
     * Closing needs no work for this stand-in.
     */
    public function stream_close(): void
    {
    }

    /**
     * Say that only the part file exists, as an ordinary file.
     */
    public function url_stat(string $path, int $flags): array|false
    {
        // Only the part file is there; the finished name does not exist yet.
        if (!str_ends_with($path, '.part'))
        {
            return false;
        }

        // 0100000 marks an ordinary file.
        return array('mode' => 0100600, 'size' => 0);
    }

    /**
     * Record the path that was removed and say it worked.
     */
    public function unlink(string $path): bool
    {
        // Remember the removed path so the test can check it.
        self::$removed[] = $path;

        return true;
    }
}

/**
 * Run the helper with its log lines kept out of the test output.
 */
function g2mlExportWriteTest_quietly(string $path, string|false $content): bool
{
    $previous = ini_set('error_log', '/dev/null');

    // Run the write and always put the old error log setting back afterwards.
    try
    {
        return g2ml_writeExportFile($path, $content);
    }
    finally
    {
        ini_set('error_log', (string) $previous);
    }
}

// Register the stand-in file system with room for only four bytes and clear the record of removed files.
test('data export write #311: a write that stops part way is a failure, and the part file is removed', function (): void
{
    stream_wrapper_register('g2mlshort', G2mlShortWriteStream::class);
    G2mlShortWriteStream::$room    = 4;
    G2mlShortWriteStream::$removed = array();

    // Try to save a seventeen-byte export, and always unregister the stand-in afterwards.
    try
    {
        $saved = g2mlExportWriteTest_quietly('g2mlshort://export.json', '{"complete":true}');
    }
    finally
    {
        stream_wrapper_unregister('g2mlshort');
    }

    assert_false($saved, 'Four of seventeen bytes is not a saved export');
    assert_same(array('g2mlshort://export.json.part'), G2mlShortWriteStream::$removed, 'The part file is removed'); // Written under the part name (#366).
});

// Make a random temporary file name.
test('data export write #311: a whole write succeeds, and content that could not be built fails', function (): void
{
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_export_write_' . bin2hex(random_bytes(6)) . '.json';

    // Check that a false result is refused and makes no file, then that a whole write works; always delete the file afterwards.
    try
    {
        assert_false(g2mlExportWriteTest_quietly($path, false), 'json_encode() returning false must not be saved as an empty export');
        assert_false(is_file($path), 'No file is made for it');
        assert_true(g2mlExportWriteTest_quietly($path, '{"complete":true}'), 'A whole write succeeds');
        assert_same('{"complete":true}', file_get_contents($path));
    }
    finally
    {
        if (is_file($path))
        {
            unlink($path);
        }
    }
});
