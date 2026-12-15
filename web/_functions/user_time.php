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
 * 🕐 Go2My.Link — Dates and times in the person's own time zone (#353, D-068)
 * ============================================================================
 *
 * The one place that turns stored times into what a signed-in person reads, and
 * what they type back into stored times.
 *
 * THE RULES
 *   - Every stored time is UTC. PHP is set to UTC (page_init.php) and so is
 *     each database connection (db_connect.php). Nothing here changes that.
 *   - The dashboard shows times in the zone on the person's profile. An empty
 *     or unknown zone means UTC.
 *   - A typed time is read in that zone and turned into UTC.
 *   - Clocks go forward: a time that does not exist in the zone is refused.
 *   - Clocks go back: a time that happens twice means the FIRST time it happens.
 *   - A time typed back unchanged keeps the stored value exactly.
 *   - Daily statistics, downloaded files, the API, e-mails and public pages
 *     stay in UTC, and say so.
 *
 * Everything except g2ml_userZoneRefresh() is pure: it reads no database.
 *
 * 📖 References:
 *     - Time zones in PHP: https://www.php.net/manual/en/class.datetimezone.php
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #353
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// The full paths are compared, so a different file with the same name does not
// set it off (#198). realpath('') returns the current folder, hence the check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported, for example when run from the command line in some set-ups.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    // Send a person who asked for this file to the main site.
    header('Location: https://go2my.link');
    // Stop here.
    exit;
}
// The variable was only needed for the check.
unset($g2mlGuardScriptPath);

/**
 * Turn any value into a time zone name that PHP can use.
 *
 * Older names such as "US/Eastern" are accepted, because the profile page lets
 * a person keep one that is already stored.
 *
 * @param  mixed  $name  A stored or posted zone name.
 * @return string        The same name, or 'UTC' when it is empty or unknown.
 */
function g2ml_userZoneClean(mixed $name): string
{
    // Anything that is not text cannot name a zone.
    if (!is_string($name))
    {
        // Fall back to UTC.
        return 'UTC';
    }

    // The list is long, so it is read once per request.
    static $known = null;

    // Not read yet.
    if ($known === null)
    {
        // Turn the list into keys, so looking a name up is quick. ALL_WITH_BC includes the older names.
        $known = array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC));
    }

    // An empty or unknown name is not in the list.
    if (!isset($known[$name]))
    {
        // Fall back to UTC.
        return 'UTC';
    }

    // The name is good.
    return $name;
}

/**
 * The signed-in person's time zone, as page_init.php left it in the session.
 *
 * @return string  A usable zone name; 'UTC' when nobody is signed in.
 */
function g2ml_userZoneName(): string
{
    // Nothing is stored for a visitor.
    if (!isset($_SESSION['user_timezone']))
    {
        // Visitors see UTC.
        return 'UTC';
    }

    // Check the stored name before using it.
    return g2ml_userZoneClean($_SESSION['user_timezone']);
}

/**
 * Read the signed-in person's zone from their account into the session, so a
 * change made on another device applies here on the next page.
 *
 * Does nothing when nobody is signed in or the database cannot answer; the
 * zone remembered at sign-in is then kept.
 *
 * @return void
 */
function g2ml_userZoneRefresh(): void
{
    // Only a signed-in person has an account to read, and only with the query helper loaded.
    if (!isset($_SESSION['user_uid']) || !function_exists('dbSelectOne'))
    {
        // Nothing to do.
        return;
    }

    // A prepared statement: the account number is bound, never joined into the text.
    // SELECT * on purpose: naming displayPrefs would fail before migration 054 (#354).
    $row = dbSelectOne('SELECT * FROM `tblUsers` WHERE `userUID` = ? LIMIT 1', 'i', [(int) $_SESSION['user_uid']]);

    // A failed query or a missing row gives no array.
    if (is_array($row))
    {
        // Remember the zone as it is stored; g2ml_userZoneName() checks it when it is used.
        $_SESSION['user_timezone'] = (string) $row['timezone'];

        // The same row holds the account's display choice (#354).
        if (function_exists('g2ml_displayAccountRemember'))
        {
            g2ml_displayAccountRemember($row); // Read once for both.
        }
    }
}

/**
 * A stored UTC time as a moment shown in a zone.
 *
 * @param  string|null $utc   A stored 'Y-m-d H:i:s' value.
 * @param  string|null $zone  A zone name, or null for the signed-in person's.
 * @return DateTimeImmutable|null  Null for an empty or unreadable value.
 */
function g2ml_userMoment(?string $utc, ?string $zone = null): ?DateTimeImmutable
{
    // No value, or the old database's "zero date", is no time at all.
    if ($utc === null || trim($utc) === '' || str_starts_with($utc, '0000-00-00'))
    {
        // Nothing to show.
        return null;
    }

    // No zone given: use the signed-in person's.
    if ($zone === null)
    {
        // From the session.
        $zone = g2ml_userZoneName();
    }

    // A stored value that cannot be read throws, so it is caught.
    try
    {
        // Read the text as UTC.
        $moment = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    }
    catch (Exception $exception)
    {
        // Nothing to show.
        return null;
    }

    // The same moment, written with the zone's clock.
    return $moment->setTimezone(new DateTimeZone(g2ml_userZoneClean($zone)));
}

/**
 * Write a stored UTC time in a zone, using a date() style format.
 *
 * @param  string|null $utc     A stored value.
 * @param  string      $format  A date() format.
 * @param  string|null $zone    A zone name, or null for the signed-in person's.
 * @return string               '' for an empty or unreadable value.
 */
function g2ml_userTimeFormat(?string $utc, string $format, ?string $zone = null): string
{
    // The moment in the zone.
    $moment = g2ml_userMoment($utc, $zone);

    // Nothing stored.
    if ($moment === null)
    {
        // Show nothing.
        return '';
    }

    // The text for the screen.
    return $moment->format($format);
}

/**
 * A date for the screen, such as "5 Jan 2026".
 */
function g2ml_userDate(?string $utc, ?string $zone = null): string
{
    // Day, short month name, year.
    return g2ml_userTimeFormat($utc, 'j M Y', $zone);
}

/**
 * A date and time for the screen, with the zone's short name, such as
 * "5 Jan 2026, 14:05 GMT".
 */
function g2ml_userDateTime(?string $utc, ?string $zone = null): string
{
    // T is the zone's short name, or an offset such as +03 where it has none.
    return g2ml_userTimeFormat($utc, 'j M Y, H:i T', $zone);
}

/**
 * The value for a <time datetime=""> attribute: UTC, marked with Z so that no
 * program reads it as local time.
 */
function g2ml_userTimeAttribute(?string $utc): string
{
    // The backslashes keep T and Z as plain letters.
    return g2ml_userTimeFormat($utc, 'Y-m-d\TH:i:s\Z', 'UTC');
}

/**
 * The value that fills a datetime-local box, written with the zone's clock.
 */
function g2ml_userTimeInputValue(?string $utc, ?string $zone = null): string
{
    // The shape the browser expects.
    return g2ml_userTimeFormat($utc, 'Y-m-d\TH:i', $zone);
}

/**
 * Every real moment at which a zone's clock shows a given date and time.
 *
 * Usually one. None when the clocks jumped over it. Two when the clocks went
 * back and showed it again.
 *
 * @param  string $wall  A valid 'Y-m-d H:i:s' as read off a clock.
 * @param  string $zone  A zone name.
 * @return array<int, int>  Unix times, earliest first.
 */
function g2ml_userTimeInstants(string $wall, string $zone): array
{
    // The zone to test against.
    $timeZone = new DateTimeZone(g2ml_userZoneClean($zone));

    // The same figures read as UTC: a starting point for the sums.
    $naive = (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->getTimestamp();

    // The moments found.
    $found = [];

    // 36 hours before, at, and after: whichever side of a clock change applies, its offset is sampled.
    foreach ([-129600, 0, 129600] as $shift)
    {
        // The zone's distance from UTC, in seconds, at that sample.
        $offset = $timeZone->getOffset(new DateTimeImmutable('@' . ($naive + $shift)));

        // The moment that would show these figures with that offset.
        $candidate = $naive - $offset;

        // Check: does the zone's clock really show these figures then?
        if ((new DateTimeImmutable('@' . $candidate))->setTimezone($timeZone)->format('Y-m-d H:i:s') === $wall)
        {
            // Keyed by the moment, so the same one is kept once.
            $found[$candidate] = $candidate;
        }
    }

    // Earliest first.
    sort($found);

    // May be empty.
    return $found;
}

/**
 * Read a typed date and time in a zone and turn it into the UTC value to store.
 *
 * A time that happens twice means the first one. A time that does not exist is
 * refused rather than moved, so nothing is stored that the person did not type.
 *
 * When the box still holds what the stored value looks like, the stored value
 * is returned untouched: its seconds, and which of two repeated times it was,
 * are kept.
 *
 * @param  string      $typed    'Y-m-d\TH:i' from the form, or ''.
 * @param  string      $zone     The zone the person typed in.
 * @param  string|null $stored   The value stored now, or null for a new one.
 * @return array{ok: bool, utc: string|null, problem: string}
 *         problem is '', 'invalid' or 'gap'.
 */
function g2ml_userTimeFromInput(string $typed, string $zone, ?string $stored = null): array
{
    // Spaces around the value mean nothing.
    $typed = trim($typed);

    // An empty box means no date.
    if ($typed === '')
    {
        // Store nothing.
        return ['ok' => true, 'utc' => null, 'problem' => ''];
    }

    // Unchanged from what was shown: keep the stored value exactly.
    if ($stored !== null && $stored !== '' && $typed === g2ml_userTimeInputValue($stored, $zone))
    {
        // No conversion.
        return ['ok' => true, 'utc' => $stored, 'problem' => ''];
    }

    // The answer for anything that is not a date and time.
    $invalid = ['ok' => false, 'utc' => null, 'problem' => 'invalid'];

    // Year, month, day, then T or a space, hour, minute and optional seconds. D stops a trailing new line.
    if (preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})[T ]([01][0-9]|2[0-3]):([0-5][0-9])(:[0-5][0-9])?$/D', $typed, $parts) !== 1)
    {
        // The shape is wrong.
        return $invalid;
    }

    // checkdate() refuses days such as 30 February.
    if (!checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))
    {
        // No such day.
        return $invalid;
    }

    // Seconds are 00 unless they were typed.
    $seconds = ':00';

    // The sixth part exists only when seconds were given.
    if (isset($parts[6]))
    {
        // Use them.
        $seconds = $parts[6];
    }

    // The clock reading, in one shape.
    $wall = $parts[1] . '-' . $parts[2] . '-' . $parts[3] . ' ' . $parts[4] . ':' . $parts[5] . $seconds;

    // When the zone's clock showed it.
    $instants = g2ml_userTimeInstants($wall, $zone);

    // Never: the clocks went forward over it.
    if (count($instants) === 0)
    {
        // Refuse it.
        return ['ok' => false, 'utc' => null, 'problem' => 'gap'];
    }

    // The first (or only) moment, written in UTC.
    $utc = gmdate('Y-m-d H:i:s', $instants[0]);

    // The database holds four-digit years only; the zone's offset could push one past 9999.
    if (strlen($utc) !== 19)
    {
        // Out of range.
        return $invalid;
    }

    // Ready to store.
    return ['ok' => true, 'utc' => $utc, 'problem' => ''];
}

/**
 * The last second of a day in a zone, as UTC. Used for "expires on this date".
 *
 * Where the clocks skipped the end of the day, the last minute that did exist
 * is used. Where it happened twice, the second one is used, so the whole day
 * is covered.
 *
 * @param  string $date  'Y-m-d' as typed.
 * @param  string $zone  The zone the person typed in.
 * @return string|null   Null when the text is not a real date.
 */
function g2ml_userEndOfDay(string $date, string $zone): ?string
{
    // Read the date strictly; ! sets the time to midnight.
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));

    // Writing it back must give the same text, which refuses 30 February and the like.
    if ($parsed === false || $parsed->format('Y-m-d') !== $date || $date < '1000-01-01')
    {
        // Not a date.
        return null;
    }

    // Start at 23:59:59 on that day.
    $wall = $parsed->setTime(23, 59, 59);

    // Step back a minute at a time over a skipped stretch (two days covers a skipped day).
    for ($step = 0; $step <= 2880; $step++)
    {
        // When the zone's clock showed this reading.
        $instants = g2ml_userTimeInstants($wall->format('Y-m-d H:i:s'), $zone);

        // It did.
        if (count($instants) > 0)
        {
            // The latest of them.
            $utc = gmdate('Y-m-d H:i:s', $instants[count($instants) - 1]);

            // Four-digit years only.
            if (strlen($utc) !== 19)
            {
                // Out of range.
                return null;
            }

            // Ready to store.
            return $utc;
        }

        // One minute earlier.
        $wall = $wall->modify('-1 minute');
    }

    // Not reached with any real zone.
    return null;
}

/**
 * Today's date in a zone.
 *
 * @param  string $zone          A zone name.
 * @param  int    $nowTimestamp  The current Unix time.
 * @return string                'Y-m-d'.
 */
function g2ml_userToday(string $zone, int $nowTimestamp): string
{
    // The current moment, read off the zone's clock.
    return (new DateTimeImmutable('@' . $nowTimestamp))->setTimezone(new DateTimeZone(g2ml_userZoneClean($zone)))->format('Y-m-d');
}

/**
 * The zone a form's times were typed in.
 *
 * Each form carries the zone it was drawn with in a hidden box, so that a
 * change of profile zone in another tab cannot move a time that is already on
 * screen.
 *
 * @param  mixed $posted  The posted hidden value, or null.
 * @return string         The posted zone when it is a real one, else the profile's.
 */
function g2ml_userFormZone(mixed $posted): string
{
    // A real zone name comes back unchanged from the cleaner.
    if (is_string($posted) && $posted !== '' && g2ml_userZoneClean($posted) === $posted)
    {
        // Use the form's own zone.
        return $posted;
    }

    // Missing or made up: use the profile's.
    return g2ml_userZoneName();
}
