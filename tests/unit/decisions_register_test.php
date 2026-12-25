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
 * 🧪 Check — the shape of the decision register in docs/decisions/
 * ============================================================================
 *
 * The register is only worth searching if it is complete and every record can
 * be followed. This checks the SHAPE only: numbers, headings, fields, that the
 * index and the folder agree, that a supersession is recorded both ways (the
 * newer record names the older, and the older one's Status in the index names
 * the newer, because records are never edited), and that the assistants' entry
 * files give a record number beside a dated decision by the owner.
 *
 * It cannot tell whether a decision is true, whether it was built, whether a
 * record was edited after it was written, or whether anybody searched the
 * register before asking a question. The last check only finds the wording
 * "owner" close to a date; a decision restated any other way passes, as does
 * one with an unrelated number nearby.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #315
 * ============================================================================
 */

declare(strict_types=1);

/**
 * The records in one folder, as file name => text. README.md is the index, not a record.
 *
 * @param  string $folder  Folder, relative to the repository root.
 * @return array<string, string>
 */
function _g2mlDecisionsRecords(string $folder): array
{
    $files   = (array) glob(dirname(__DIR__, 2) . '/' . $folder . '/*.md'); // Every Markdown file there.
    $records = array();                                                     // What we return.

    foreach ($files as $file)
    {
        if (basename((string) $file) !== 'README.md')
        {
            $records[basename((string) $file)] = (string) file_get_contents((string) $file); // Keep the record.
        }
    }

    ksort($records); // Number order, so failures read in order.

    return $records;
}

/**
 * Problems with one folder's records and its index.
 *
 * @param  string $folder   Folder, relative to the repository root.
 * @param  string $pattern  File name pattern; its first group is the number as written in the heading.
 * @param  string $prefix   What the heading puts before the number, for example "D-".
 * @return array<int, string>
 */
function _g2mlDecisionsProblems(string $folder, string $pattern, string $prefix): array
{
    $problems = array();                                                            // Everything wrong.
    $seen     = array();                                                            // Numbers already used.
    $records  = _g2mlDecisionsRecords($folder);                                     // The records.
    $index    = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $folder . '/README.md'); // The index.
    $fields   = array('Date', 'Issue', 'Question', 'Answer', 'Rules out', 'Where it is implemented', 'Supersedes'); // Required.

    foreach ($records as $name => $text)
    {
        $parts = array(); // The pieces of the file name.

        // Record a problem and move on when the file name is not in the expected form.
        if (preg_match($pattern, $name, $parts) !== 1)
        {
            $problems[] = $name . ': the file name is not in the expected form';
            continue;
        }

        $number = (int) $parts[1]; // The record's number.

        // Record a problem when the same number was already used by an earlier file.
        if (isset($seen[$number]))
        {
            $problems[] = $name . ': number already used by ' . $seen[$number];
        }

        $seen[$number] = $name; // Remember it.

        // Record a problem when the first line is not the heading with this number and a title.
        if (str_starts_with($text, '# ' . $prefix . $parts[1] . ' — ') === false)
        {
            $problems[] = $name . ': the first line is not "# ' . $prefix . $parts[1] . ' — title"';
        }

        // Record a problem for each required field that is missing or empty.
        foreach ($fields as $field)
        {
            if (preg_match('/^- \*\*' . preg_quote($field, '/') . ':\*\* \S/m', $text) !== 1)
            {
                $problems[] = $name . ': "' . $field . '" is missing or empty';
            }
        }

        // Record a problem when the date does not start with year, month and day.
        if (preg_match('/^- \*\*Date:\*\* 20\d\d-\d\d-\d\d/m', $text) !== 1)
        {
            $problems[] = $name . ': the date does not start with year-month-day';
        }

        // Record a problem unless the index links to this file exactly once.
        if (substr_count($index, '](' . $name . ')') !== 1)
        {
            $problems[] = $name . ': the index must link to it exactly once';
        }
    }

    $links = array(); // Record links found in the index.
    preg_match_all('/\]\(((?:D|243)-[^)\/]+\.md)\)/', $index, $links);

    // Record a problem for each index link that points to a file that is not there.
    foreach ($links[1] as $link)
    {
        if (isset($records[$link]) === false)
        {
            $problems[] = 'the index links to ' . $link . ', which is not there';
        }
    }

    return $problems;
}

/**
 * The Status column of an index table, as record number => status text.
 *
 * @param  string $index    The index file's text.
 * @param  string $pattern  Matches the start of a row; its first group is the record number.
 * @return array<int, string>
 */
function _g2mlDecisionsStatuses(string $index, string $pattern): array
{
    $statuses = array(); // Number => status.

    foreach (explode("\n", $index) as $line)
    {
        $parts = array(); // The record number.

        if (preg_match($pattern, $line, $parts) === 1)
        {
            $cells                       = explode('|', trim($line, "| \r")); // The table cells.
            $statuses[(int) $parts[1]] = trim((string) end($cells));          // The last one is the status.
        }
    }

    return $statuses;
}

/**
 * The records a "Supersedes" line says it replaces, narrows or limits.
 *
 * "nothing. Adds to D-002" changes nothing. "nothing (narrows D-113)" does.
 * Otherwise only the first sentence counts, so that "the sign-in half of D-093.
 * ... D-094 stands." names D-093 and not D-094.
 *
 * @param  string $line  The text after "Supersedes:".
 * @return array{records: array<int, int>, older: array<int, int>}  D numbers, and #243 numbers.
 */
function _g2mlDecisionsChanged(string $line): array
{
    $line    = trim($line); // Tidy.
    $records = array();     // D numbers changed.
    $older   = array();     // #243 numbers changed.
    $found   = array();     // Matches.

    if (str_starts_with($line, 'nothing'))
    {
        preg_match_all('/(?:narrows|[Ll]imits what) D-(\d{3})/', $line, $found);
        $records = $found[1];
    }
    else
    {
        $first = explode('. ', $line)[0]; // The first sentence.
        preg_match_all('/D-(\d{3})/', $first, $found);
        $records = $found[1];

        // When the first line mentions issue 243, read the older decision numbers it names.
        if (str_contains($first, '#243'))
        {
            preg_match_all('/(?:decisions?|numbered) (\d{1,2})\b/', $first, $found);
            $older = $found[1];
        }
    }

    return array(
        'records' => array_values(array_unique(array_map('intval', $records))),
        'older'   => array_values(array_unique(array_map('intval', $older))),
    );
}

/**
 * Lines that state a dated decision by the owner with no record number within two lines.
 *
 * @param  string $text  An instruction file's text.
 * @return array<int, string>  The dates found without a pointer, keyed by line number.
 */
function _g2mlDecisionsUnpointed(string $text): array
{
    $date  = '(20\d\d-\d\d-\d\d|\d{1,2} [A-Z][a-z]+ 20\d\d)';                           // Either date form.
    $claim = '/\bowner\b[^.\n]{0,30}?' . $date . '|' . $date . '[^.\n]{0,30}?\bowner\b/i'; // "owner" near a date.
    $lines = explode("\n", $text);                                                        // The file.
    $loose = array();                                                                     // What we return.

    foreach ($lines as $index => $line)
    {
        $parts = array(); // The date found.

        if (preg_match($claim, $line, $parts) === 1)
        {
            $window = implode("\n", array_slice($lines, max(0, $index - 2), min($index, 2) + 3)); // Two lines each side.

            if (preg_match('/\bD-\d{3}\b|\b243-\d\d\b|#243\b/', $window) !== 1)
            {
                $loose[$index + 1] = (string) end($parts); // The date.
            }
        }
    }

    return $loose;
}

test('decision register: every D record is well formed and listed once (#315)', function (): void
{
    $problems = _g2mlDecisionsProblems('docs/decisions', '/^D-(\d{3})-[a-z0-9-]+\.md$/', 'D-'); // Check the folder.

    // Fail and show all the problems if there are any.
    assert_same(0, count($problems), implode(' | ', $problems));
});

test('decision register: D numbers run from 1 with no gap and none is lost (#315)', function (): void
{
    $numbers = array(); // Every number present.

    foreach (array_keys(_g2mlDecisionsRecords('docs/decisions')) as $name)
    {
        $numbers[] = (int) substr($name, 2, 3); // The three digits after "D-".
    }

    // 118 records existed when this check was written; the register only grows.
    assert_true(count($numbers) >= 118, 'Only ' . count($numbers) . ' decision records are left');
    // Numbers taken by work on another branch that has not been combined yet. The record is written there.
    // This test fails once a record with such a number is here, so that the number is taken off the list.
    $reserved = array(173); // D-173 is written on the branch for #457, not combined yet.
    $arrived  = array_values(array_intersect($reserved, $numbers)); // Reserved numbers that now have a record.
    assert_same(array(), $arrived, 'A reserved decision number has its record now: take it off the list in this test'); // Keep the list honest.

    $expected = array_values(array_diff(range(1, max($numbers)), $reserved)); // Every number up to the highest, but the reserved ones.

    assert_same($expected, $numbers, 'A decision number is missing or repeated'); // No other gap, and no number twice.
});

test('decision register: a record only supersedes records that came before it (#315)', function (): void
{
    $records  = _g2mlDecisionsRecords('docs/decisions'); // The records.
    $present  = array();                                 // Numbers that exist.
    $problems = array();                                 // Everything wrong.

    foreach (array_keys($records) as $name)
    {
        $present[(int) substr($name, 2, 3)] = true; // Note the number.
    }

    foreach ($records as $name => $text)
    {
        $line  = array(); // The "Supersedes" line.
        $cited = array(); // Decision numbers named on it.
        preg_match('/^- \*\*Supersedes:\*\*(.*)$/m', $text, $line);

        // When the line has text after the label, read the decision numbers it names.
        if (isset($line[1]))
        {
            preg_match_all('/D-(\d{3})/', $line[1], $cited);

            // Record a problem for any named decision that does not exist or is not older than this one.
            foreach ($cited[1] as $other)
            {
                if (isset($present[(int) $other]) === false || (int) $other >= (int) substr($name, 2, 3))
                {
                    $problems[] = $name . ' names D-' . $other;
                }
            }
        }
    }

    // Fail and show all the problems if there are any.
    assert_same(0, count($problems), implode(' | ', $problems));
});

test('decision register: the older records copied from #243 are well formed and listed (#315)', function (): void
{
    $problems = _g2mlDecisionsProblems('docs/decisions/older', '/^243-(\d{2})-[a-z0-9-]+\.md$/', '243-'); // Check them.
    $count    = count(_g2mlDecisionsRecords('docs/decisions/older'));                                      // How many.

    // Check enough older records are left and that there are no problems.
    assert_true($count >= 43, 'Only ' . $count . ' older records are left');
    assert_same(0, count($problems), implode(' | ', $problems));
});

test('decision register: a supersession is recorded both ways (#315)', function (): void
{
    $root     = dirname(__DIR__, 2) . '/docs/decisions/';                                                 // The register.
    $statuses = _g2mlDecisionsStatuses((string) file_get_contents($root . 'README.md'), '/^\| \[D-(\d{3})\]/');
    $older    = _g2mlDecisionsStatuses((string) file_get_contents($root . 'older/README.md'), '/^\| \[243-(\d\d)\]/');
    $changes  = array();                                                                                  // Newer => what it changes.
    $problems = array();                                                                                  // Everything wrong.

    foreach (_g2mlDecisionsRecords('docs/decisions') as $name => $text)
    {
        $line = array(); // The "Supersedes" line.
        preg_match('/^- \*\*Supersedes:\*\*(.*)$/m', $text, $line);

        if (isset($line[1]) === false)
        {
            continue; // The shape test reports this.
        }

        $newer           = (int) substr($name, 2, 3);        // This record.
        $changed         = _g2mlDecisionsChanged($line[1]);  // What it changes.
        $changes[$newer] = $changed['records'];
        $label           = sprintf('D-%03d', $newer);        // As written in a status.

        // Forwards: the older record's status must name this one.
        foreach ($changed['records'] as $number)
        {
            if (isset($statuses[$number]) === false || str_contains($statuses[$number], $label) === false)
            {
                $problems[] = $label . ' changes D-' . sprintf('%03d', $number) . ', whose status does not say so';
            }
        }

        // Record a problem when an older record's status does not name the decision that changed it.
        foreach ($changed['older'] as $number)
        {
            if (isset($older[$number]) === false || str_contains($older[$number], $label) === false)
            {
                $problems[] = $label . ' changes 243-' . sprintf('%02d', $number) . ', whose status does not say so';
            }
        }
    }

    // Backwards: a status saying "changed by D-nnn" must be backed by that record.
    foreach ($statuses as $number => $status)
    {
        if (preg_match('/superseded|changed|narrowed|limited|widened/i', $status) !== 1)
        {
            continue;
        }

        $named = array(); // Records the status names.
        preg_match_all('/D-(\d{3})/', $status, $named);

        // Record a problem when a newer decision named in a status does not list this decision as one it changes.
        foreach ($named[1] as $newer)
        {
            if (isset($changes[(int) $newer]) === false || in_array($number, $changes[(int) $newer], true) === false)
            {
                $problems[] = 'The status of D-' . sprintf('%03d', $number) . ' names D-' . $newer . ', which does not name it';
            }
        }
    }

    // Check the index statuses were read and that there are no problems.
    assert_true(count($statuses) >= 118, 'The index statuses were not read');
    assert_same(0, count($problems), implode(' | ', $problems));
});

// Test: decision register: which wording counts as changing an earlier decision (#315)
test('decision register: which wording counts as changing an earlier decision (#315)', function (): void
{
    assert_same(array(), _g2mlDecisionsChanged(' nothing. Adds to D-002 and D-010')['records']);
    assert_same(array(113), _g2mlDecisionsChanged(' nothing (narrows D-113)')['records']);
    assert_same(array(93), _g2mlDecisionsChanged(' the sign-in half of D-093. Forms stay (D-093), and D-094 stands.')['records']);
    assert_same(array(31), _g2mlDecisionsChanged(' #243 decision 31 in part')['older']);
});

test('decision register: the instruction files point to a dated decision (#315)', function (): void
{
    // The three-tier rule the owner set on this date is written out in CLAUDE.md
    // and AGENTS.md and has no record in this register yet.
    $unrecorded = array('2026-11-18');
    $problems   = array(); // Everything wrong.

    foreach (array('CLAUDE.md', 'AGENTS.md', '.OpenAI/CONTEXT.md') as $file)
    {
        $path = dirname(__DIR__, 2) . '/' . $file; // The instruction file.
        assert_true(is_file($path), $file . ' does not exist');

        // Record a problem for each date that has no decision pointer and is not on the list of known unrecorded dates.
        foreach (_g2mlDecisionsUnpointed((string) file_get_contents($path)) as $number => $date)
        {
            if (in_array($date, $unrecorded, true) === false)
            {
                $problems[] = $file . ' line ' . $number . ' (' . $date . ')';
            }
        }
    }

    // Check there are no problems, then check the helper reports a bare date and ignores one with a pointer.
    assert_same(0, count($problems), implode(' | ', $problems));
    assert_same(array(1 => '2026-01-02'), _g2mlDecisionsUnpointed('Set by the owner on 2026-01-02.'));
    assert_same(array(), _g2mlDecisionsUnpointed("Set by the owner on 2026-01-02.\nSee D-001."));
});
