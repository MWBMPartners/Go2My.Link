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
 * 🔎 The house-style check with a baseline that can only go down (#341) —
 *    functions only
 * ============================================================================
 *
 * PHP_CodeSniffer (with .github/lint/house-style.xml) lists every piece of
 * shorthand in web/. Most of the older code still has some (D-053, #336 will
 * remove it), so the check does not fail on all of it. Instead the number of
 * problems of each kind in each file is saved in
 * .github/lint/house-style-baseline.json, and the check fails when:
 *   - a file has MORE problems of a kind than the baseline allows, or
 *   - a file that is not in the baseline has any problem at all.
 * Fewer problems pass, and the check then says how to lower the baseline.
 * The baseline is never raised by this check. scripts/ci-house-style.php runs
 * these functions.
 *
 * @package    Go2My.Link
 * @since      #341, D-053
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Count the problems in a PHP_CodeSniffer JSON report, per file and per kind.
 *
 * @param  array<string, mixed> $report The report (from --report=json), already decoded.
 * @param  string               $root   The repository root, so paths can be made relative to it.
 * @return array<string, array<string, int>> File => (kind => count), files and kinds sorted.
 */
function g2mlHouseStyle_counts(array $report, string $root): array
{
    $counts = array(); // The result.
    $prefix = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $root), '/') . '/'; // The root, with forward slashes.

    if (!isset($report['files']) || !is_array($report['files'])) // Not a report.
    {
        return $counts; // Nothing to count.
    }

    foreach ($report['files'] as $path => $file) // One file at a time.
    {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', (string) $path); // Forward slashes.

        if (strncmp($relative, $prefix, strlen($prefix)) === 0) // Starts with the root.
        {
            $relative = substr($relative, strlen($prefix)); // Make it relative.
        }

        if (!isset($file['messages']) || !is_array($file['messages'])) // No messages.
        {
            continue; // Next file.
        }

        foreach ($file['messages'] as $message) // One problem at a time.
        {
            $kind = 'unknown'; // Which rule reported it.

            if (isset($message['source'])) // PHP_CodeSniffer names the rule here.
            {
                $kind = (string) $message['source']; // Use it.
            }

            if (!isset($counts[$relative][$kind])) // First of this kind in this file.
            {
                $counts[$relative][$kind] = 0; // Start at nothing.
            }

            $counts[$relative][$kind] = $counts[$relative][$kind] + 1; // Count it.
        }
    }

    ksort($counts); // Files in order.

    foreach ($counts as $relative => $kinds) // Each file's kinds in order too.
    {
        ksort($kinds); // Sort them.
        $counts[$relative] = $kinds; // Put them back.
    }

    return $counts; // Done.
}

/**
 * The count the baseline allows for one file and kind.
 *
 * @param  array<string, array<string, int>> $baseline File => (kind => count).
 * @param  string                            $file     The file.
 * @param  string                            $kind     The kind of problem.
 * @return int
 */
function g2mlHouseStyle_allowed(array $baseline, string $file, string $kind): int
{
    if (isset($baseline[$file][$kind])) // The baseline lists it.
    {
        return (int) $baseline[$file][$kind]; // That many are allowed.
    }

    return 0; // Not listed: none are allowed.
}

/**
 * Compare the current counts with the baseline.
 *
 * @param  array<string, array<string, int>> $baseline What is allowed.
 * @param  array<string, array<string, int>> $current  What was found.
 * @return array{problems: array<int, string>, lowered: array<int, string>}
 *         "problems" are the reasons to fail; "lowered" says where the baseline can now go down.
 */
function g2mlHouseStyle_compare(array $baseline, array $current): array
{
    $problems = array(); // Reasons to fail.
    $lowered  = array(); // Places where the baseline can go down.

    foreach ($current as $file => $kinds) // Everything found.
    {
        foreach ($kinds as $kind => $count) // Each kind in the file.
        {
            $allowed = g2mlHouseStyle_allowed($baseline, $file, $kind); // What the baseline allows.

            if ($count > $allowed) // More than allowed.
            {
                if (!isset($baseline[$file])) // The whole file is new to the baseline.
                {
                    $problems[] = $file . ': ' . $count . ' x ' . $kind . ' (this file is not in the baseline, so none are allowed)'; // Say so.
                }
                else // The file is known, the count rose.
                {
                    $problems[] = $file . ': ' . $count . ' x ' . $kind . ' (the baseline allows ' . $allowed . ')'; // Say so.
                }
            }
            elseif ($count < $allowed) // Fewer than allowed.
            {
                $lowered[] = $file . ': ' . $kind . ' is down from ' . $allowed . ' to ' . $count; // Good news.
            }
        }
    }

    foreach ($baseline as $file => $kinds) // Baseline entries that no longer show up.
    {
        foreach ($kinds as $kind => $allowed) // Each kind.
        {
            if (!isset($current[$file][$kind])) // None found any more.
            {
                $lowered[] = $file . ': ' . $kind . ' is down from ' . $allowed . ' to 0'; // Good news.
            }
        }
    }

    return array('problems' => $problems, 'lowered' => $lowered); // Both lists.
}

/**
 * Whether new counts may be written over an existing baseline. They may only
 * be equal or lower, for every file and kind. A baseline is never raised.
 *
 * @param  array<string, array<string, int>> $existing The baseline on disk.
 * @param  array<string, array<string, int>> $new      The counts that would replace it.
 * @return array<int, string> The reasons to refuse (empty when it may be written).
 */
function g2mlHouseStyle_raises(array $existing, array $new): array
{
    $result = g2mlHouseStyle_compare($existing, $new); // Anything above the old numbers is a problem.

    return $result['problems']; // Those are the reasons to refuse.
}

/**
 * Turn counts into the text saved in the baseline file.
 *
 * @param  array<string, array<string, int>> $counts File => (kind => count).
 * @param  string                            $note         The note to keep (from the existing file); empty for the standard one.
 * @param  int                               $rulesVersion Which version of the check's rules the counts were taken with.
 * @param  string                            $rulesNote    One line saying what changed in the rules (kept like the note).
 * @return string
 */
function g2mlHouseStyle_encode(array $counts, string $note = '', int $rulesVersion = 0, string $rulesNote = ''): string
{
    $total = 0; // All problems together.

    foreach ($counts as $kinds) // Each file.
    {
        $total = $total + array_sum($kinds); // Add them up.
    }

    $standard = 'House-style problems still allowed, per file and kind (D-053). This list may only shrink. #336 brings it to empty, then this file and scripts/ci-house-style.php are deleted. Lower it with: php scripts/ci-house-style.php --write-baseline'; // What this file says unless an existing note is kept.

    if ($note === '') // No note given.
    {
        $note = $standard; // Use the standard one.
    }

    $document = array(
        'note'         => $note, // What this file is.
        'rulesVersion' => $rulesVersion, // Which rules the counts were taken with.
        'rulesNote'    => $rulesNote, // What changed in them last.
        'total'        => $total, // For a quick look.
        'files'        => (object) $counts, // An empty list must stay {} and not [].
    );

    return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"; // The text.
}

/**
 * The note saved in a baseline file's text, so a rewrite can keep it.
 *
 * @param  string $text The file's text.
 * @return string The note, or an empty string when there is none.
 */
function g2mlHouseStyle_note(string $text): string
{
    $document = json_decode($text, true); // Read it.

    if (is_array($document) && isset($document['note']) && is_string($document['note'])) // A note is there.
    {
        return $document['note']; // Give it back.
    }

    return ''; // None.
}

/**
 * The rules version saved in a baseline file's text. A file without the field is version 0.
 *
 * @param  string $text The file's text.
 * @return int
 */
function g2mlHouseStyle_rulesVersion(string $text): int
{
    $document = json_decode($text, true); // Read it.

    if (is_array($document) && isset($document['rulesVersion']) && is_int($document['rulesVersion'])) // The field is there.
    {
        return $document['rulesVersion']; // Give it back.
    }

    return 0; // Missing counts as 0.
}

/**
 * The rules note saved in a baseline file's text, so a rewrite can keep it.
 *
 * @param  string $text The file's text.
 * @return string
 */
function g2mlHouseStyle_rulesNote(string $text): string
{
    $document = json_decode($text, true); // Read it.

    if (is_array($document) && isset($document['rulesNote']) && is_string($document['rulesNote'])) // The field is there.
    {
        return $document['rulesNote']; // Give it back.
    }

    return ''; // None.
}

/**
 * Whether a rise in the counts is allowed because the rules changed: the new
 * rules version must be higher than the old one.
 *
 * @param  int $oldVersion The rules version already in force.
 * @param  int $newVersion The rules version of the new counts.
 * @return bool
 */
function g2mlHouseStyle_rulesChanged(int $oldVersion, int $newVersion): bool
{
    return $newVersion > $oldVersion; // Only a higher version counts.
}

/**
 * Whether the changed paths include a file under .github/lint/ other than the baseline itself.
 *
 * @param  array<int, string> $paths The changed paths.
 * @return bool
 */
function g2mlHouseStyle_lintChanged(array $paths): bool
{
    foreach ($paths as $path) // Each changed path.
    {
        $path = trim($path); // Without stray space.

        if (strncmp($path, '.github/lint/', 13) === 0 && $path !== '.github/lint/house-style-baseline.json') // A rules file.
        {
            return true; // The rules changed.
        }
    }

    return false; // Nothing but the baseline (or unrelated files).
}

/**
 * Read the counts back from the baseline file's text.
 *
 * @param  string $text The file's text.
 * @return array<string, array<string, int>>|null Null when it is not understood.
 */
function g2mlHouseStyle_decode(string $text): ?array
{
    $document = json_decode($text, true); // Read it.

    if (!is_array($document) || !isset($document['files']) || !is_array($document['files'])) // Wrong shape.
    {
        return null; // Not understood.
    }

    return $document['files']; // The counts.
}
