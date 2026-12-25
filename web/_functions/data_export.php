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
 * Go2My.Link — What goes into the personal data download (#366, D-096)
 * ============================================================================
 *
 * The parts of the data download that g2ml_requestDataExport() in
 * data_rights.php puts together: short links, LinksPages and their links, the
 * privacy requests, API keys, account types, organisation and invitations.
 *
 * Every query here names its columns one by one. NEVER change one to "SELECT *":
 * these tables also hold secrets (token and key hashes), staff notes, staff
 * account numbers and other people's details, none of which may go in the file.
 *
 * The lists that can grow without limit (links, pages, page links) are read a
 * few rows at a time and written to the file as they are read, so that a very
 * large account does not run PHP out of memory.
 *
 * What is left out, and why, is listed for the person on the Export page and in
 * docs/privacy/data-inventory.md.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #366
 * ============================================================================
 */

// The path of the file the web server was asked for; empty when there is none.
$g2mlGuardScriptPath = ''; // The requested file's path.

// isset() checks the entry exists before it is read.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The server gave one.
{
    // Keep it as text.
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME'];
}

// Somebody opening this file directly is sent to the home page. Real, resolved
// paths are compared (#198): https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for directly.
{
    // Redirect to the main site.
    header('Location: https://go2my.link');
    // Stop here.
    exit;
}

// The guard variable is no longer needed.
unset($g2mlGuardScriptPath);

// The server-log writer, used when a column check fails (#379).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'api_key_notices.php'; // Whether a withdrawn key's date is stored (#438).

// How many short links, or links on pages, are read at a time.
const G2ML_EXPORT_ROWS_PER_READ = 200; // Keeps memory use small.

// How many LinksPages are read at a time. Fewer, because one page can hold
// about 150 KB of its owner's own HTML and CSS.
const G2ML_EXPORT_PAGES_PER_READ = 20; // About 3 MB at the very most.

/**
 * Run one prepared SELECT for the export and return every row.
 *
 * The connection from getDB() throws on any error, so a failed read stops the
 * whole export rather than leaving a section silently empty.
 *
 * @param  mysqli            $db      The open connection.
 * @param  string            $sql     Fixed SQL written in this file.
 * @param  string            $types   bind_param type letters.
 * @param  array<int, mixed> $params  The values, in order.
 * @return array<int, array<string, mixed>>
 */
function g2ml_exportRows(mysqli $db, string $sql, string $types, array $params): array
{
    $statement = $db->prepare($sql); // Prepare it.
    $statement->bind_param($types, ...$params); // Bind the values.
    $statement->execute(); // Run it.
    $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC); // Every row.
    $statement->close(); // Release it.

    return $rows; // Hand them back.
}

/**
 * The tags on some short links.
 *
 * @param  mysqli          $db       The open connection.
 * @param  array<int, int> $urlUIDs  The links' row numbers; at least one.
 * @return array<int, array<int, string>>  Tag names, keyed by link row number.
 */
function g2ml_exportLinkTags(mysqli $db, array $urlUIDs): array
{
    $placeholders = implode(', ', array_fill(0, count($urlUIDs), '?')); // One "?" per link.

    $rows = g2ml_exportRows( // Read the tags.
        $db,
        'SELECT `st`.`urlUID`, `t`.`tagName` FROM `tblShortURLTags` AS `st` '
        . 'INNER JOIN `tblTags` AS `t` ON `t`.`tagUID` = `st`.`tagUID` '
        . 'WHERE `st`.`urlUID` IN (' . $placeholders . ') ORDER BY `st`.`urlUID`, `t`.`tagName`',
        str_repeat('i', count($urlUIDs)), // All whole numbers.
        $urlUIDs
    );

    $tags = []; // None yet.

    foreach ($rows as $row) // One tag at a time.
    {
        $tags[(int) $row['urlUID']][] = (string) $row['tagName']; // File it under its link.
    }

    return $tags; // Grouped by link.
}

/**
 * Every short link the person created, one at a time.
 *
 * Click counts follow the person's statistics window (#259, decision D-048):
 * clickCountSince says from when a count runs; null means it is the all-time
 * count. The time of the last click is not included, because it can be older
 * than the window.
 *
 * Needs analytics.php (and db_query.php) loaded when a window applies.
 *
 * @param  mysqli      $db           The open connection.
 * @param  int         $userUID      The person.
 * @param  string|null $clicksSince  Start of their statistics window; null for no limit.
 * @return Generator   Yields one link (an array) at a time.
 * @throws RuntimeException  When the click counts cannot be read.
 */
function g2ml_exportShortLinks(mysqli $db, int $userUID, ?string $clicksSince): Generator
{
    $lastUID = 0; // The highest row number read so far.
    $perRead = G2ML_EXPORT_ROWS_PER_READ; // How many at a time.

    do // At least one read.
    {
        $rows = g2ml_exportRows( // The next few links, in row-number order.
            $db,
            'SELECT `s`.`urlUID`, `s`.`shortCode`, `s`.`orgHandle`, `s`.`destinationType`, `s`.`destinationURL`, '
            . '`s`.`redirectAlias`, `s`.`title`, `s`.`urlNotes`, `s`.`categoryID`, `c`.`categoryName`, '
            . '`s`.`utmSource`, `s`.`utmMedium`, `s`.`utmCampaign`, `s`.`utmTerm`, `s`.`utmContent`, '
            . '`s`.`createdVia`, `s`.`qrCodeExternalID`, `s`.`qrCodeExternalUUID`, `s`.`qrCodeLinkedAt`, '
            . '`s`.`validateDestination`, `s`.`allowLinksPage`, `s`.`isActive`, '
            . '`s`.`staffDisabledAt` AS `blockedByStaffAt`, `s`.`clickCount`, '
            . '`s`.`createdAt`, `s`.`updatedAt`, `s`.`startDate`, `s`.`endDate` '
            . 'FROM `tblShortURLs` AS `s` '
            . 'LEFT JOIN `tblCategories` AS `c` ON `c`.`categoryID` = `s`.`categoryID` AND `c`.`orgHandle` = `s`.`orgHandle` '
            . 'WHERE `s`.`createdByUserUID` = ? AND `s`.`urlUID` > ? ORDER BY `s`.`urlUID` LIMIT ?',
            'iii',
            [$userUID, $lastUID, $perRead]
        );

        if (count($rows) === 0) // Nothing left.
        {
            return; // Finished.
        }

        $urlUIDs = array_map('intval', array_column($rows, 'urlUID')); // This read's row numbers.
        $tags    = g2ml_exportLinkTags($db, $urlUIDs); // Their tags.

        $windowCounts = []; // Used only when a window applies.

        if ($clicksSince !== null) // The plan limits how far back counts go.
        {
            $windowCounts = g2ml_analyticsLinkClicksSince($urlUIDs, $clicksSince); // Count inside the window.

            if ($windowCounts === null) // They could not be read.
            {
                throw new RuntimeException('The click counts could not be read.'); // No half-right file.
            }
        }

        foreach ($rows as $row) // One link at a time.
        {
            $urlUID  = (int) $row['urlUID']; // Its row number.
            $lastUID = $urlUID; // The next read starts after it.

            if ($clicksSince !== null) // A window applies.
            {
                $row['clickCount'] = 0; // No clicks inside the window.

                if (isset($windowCounts[$urlUID])) // It had some.
                {
                    $row['clickCount'] = $windowCounts[$urlUID]; // That many.
                }
            }

            $row['clickCountSince'] = $clicksSince; // Say from when the count runs.
            $row['tags']            = []; // No tags.

            if (isset($tags[$urlUID])) // It has some.
            {
                $row['tags'] = $tags[$urlUID]; // Their names.
            }

            unset($row['urlUID']); // The internal row number is not part of the file.

            yield $row; // Hand over this link.
        }
    }
    while (count($rows) === $perRead); // A short read means there are no more.
}

/**
 * The person's own LinksPages, one at a time, with their own HTML and CSS.
 *
 * @param  mysqli    $db       The open connection.
 * @param  int       $userUID  The person.
 * @return Generator Yields one page (an array) at a time.
 */
function g2ml_exportLinksPages(mysqli $db, int $userUID): Generator
{
    $lastUID = 0; // The highest page number read so far.
    $perRead = G2ML_EXPORT_PAGES_PER_READ; // How many at a time.

    do // At least one read.
    {
        $rows = g2ml_exportRows( // The next few pages.
            $db,
            'SELECT `pageUID`, `orgHandle`, `slug`, `pageTitle`, `pageDescription`, `avatarPath`, '
            . '`templateUID`, `themeColour`, `backgroundColour`, `fontFamily`, '
            . '`showSocialIcons`, `socialLinks`, `isPublished`, `isActive`, '
            . '(`customHTML` IS NOT NULL) AS `hasCustomHTML`, `customHTML`, '
            . '(`customCSS` IS NOT NULL) AS `hasCustomCSS`, `customCSS`, '
            . '`createdAt`, `updatedAt` '
            . 'FROM `tblLinksPages` WHERE `userUID` = ? AND `pageUID` > ? ORDER BY `pageUID` LIMIT ?',
            'iii',
            [$userUID, $lastUID, $perRead]
        );

        foreach ($rows as $row) // One page at a time.
        {
            $lastUID = (int) $row['pageUID']; // The next read starts after it.

            yield $row; // Hand over this page.
        }
    }
    while (count($rows) === $perRead); // A short read means there are no more.
}

/**
 * The links on the person's own LinksPages, one at a time. tblLinksPageItems
 * has no account number of its own, so the page decides whose they are.
 *
 * @param  mysqli    $db       The open connection.
 * @param  int       $userUID  The person.
 * @return Generator Yields one link (an array) at a time.
 */
function g2ml_exportLinksPageItems(mysqli $db, int $userUID): Generator
{
    $lastUID = 0; // The highest item number read so far.
    $perRead = G2ML_EXPORT_ROWS_PER_READ; // How many at a time.

    do // At least one read.
    {
        $rows = g2ml_exportRows( // The next few links on their pages.
            $db,
            'SELECT `i`.`itemUID`, `i`.`pageUID`, `i`.`itemTitle`, `i`.`itemURL`, `i`.`itemDescription`, '
            . '`i`.`itemIcon`, `i`.`faviconCacheURL`, `i`.`faviconCachedAt`, `i`.`requiresAgeGate`, '
            . '`i`.`sortOrder`, `i`.`isActive`, `i`.`createdAt`, `i`.`updatedAt` '
            . 'FROM `tblLinksPageItems` AS `i` '
            . 'INNER JOIN `tblLinksPages` AS `p` ON `i`.`pageUID` = `p`.`pageUID` '
            . 'WHERE `p`.`userUID` = ? AND `i`.`itemUID` > ? ORDER BY `i`.`itemUID` LIMIT ?',
            'iii',
            [$userUID, $lastUID, $perRead]
        );

        foreach ($rows as $row) // One at a time.
        {
            $lastUID = (int) $row['itemUID']; // The next read starts after it.

            unset($row['itemUID']); // The internal row number is not part of the file.

            yield $row; // Hand over this link.
        }
    }
    while (count($rows) === $perRead); // A short read means there are no more.
}

/**
 * The privacy requests (downloads and deletions) the person has made.
 *
 * Left out: staff notes, which staff member handled it, where the file is kept
 * on the server, and the fingerprint of an e-mailed answer link.
 *
 * Included once migration 059 has run: the handle of the organisation the
 * organisation answer or question is about (orgChoiceOrgHandle, #379), when the
 * question was asked (orgChoiceAskedAt) and the answer given (orgChoiceAnsweredAt), and the organisations the person left
 * but asked to have removed (orgChoiceLeftOrgs, D-113).
 *
 * @param  mysqli $db       The open connection.
 * @param  int    $userUID  The person.
 * @return array<int, array<string, mixed>>
 */
function g2ml_exportRightsRequests(mysqli $db, int $userUID): array
{
    // Without migration 059 the column is not asked for (one of two fixed texts).
    $organisationColumn = '';

    // The check can meet a database fault; the download goes ahead without these columns rather than fail.
    try
    {
        // The check lives with the erasure code; the columns are there.
        if (function_exists('g2ml_orgChoiceOrgColumnExists') && g2ml_orgChoiceOrgColumnExists($db))
        {
            // Asked for after the answer.
            $organisationColumn = '`orgChoiceOrgHandle`, `orgChoiceAskedAt`, `orgChoiceAnsweredAt`, `orgChoiceLeftOrgs`, ';
        }
    }
    catch (\Throwable $e)
    {
        // Said in the server's error log, without anything personal.
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_exportRightsRequests could not check the organisation columns, so they are left out of this download: ' . $e->getMessage());
    }

    return g2ml_exportRows( // Oldest first. The two choices mean something only for a deletion.
        $db,
        "SELECT `requestType`, `status`, `requestReason`, "
        . "IF(`requestType` = 'deletion', `linkChoice`, NULL) AS `linkChoice`, `orgChoice`, " . $organisationColumn
        . '`orgChoiceDeadline`, `orgChoiceSendFailedAt`, `lastAttemptAt`, '
        . '`createdAt`, `updatedAt`, `processedAt`, `exportExpiresAt` '
        . 'FROM `tblDataDeletionRequests` WHERE `userUID` = ? ORDER BY `requestUID`',
        'i',
        [$userUID]
    );
}

/**
 * The API keys the person made: names, permissions and dates only. Neither the
 * stored hash nor the first characters of the key are included.
 *
 * @param  mysqli $db       The open connection.
 * @param  int    $userUID  The person.
 * @return array<int, array<string, mixed>>
 */
function g2ml_exportAPIKeys(mysqli $db, int $userUID): array
{
    $withdrawn = ''; // Nothing more before migration 066.

    if (g2ml_apiKeyWithdrawalColumnsExist($db)) // The date is stored (#438).
    {
        $withdrawn = ', `revokedAt`'; // Who withdrew it is another person, so only the date.
    }

    return g2ml_exportRows( // Oldest first.
        $db,
        'SELECT `keyName`, `orgHandle`, `permissions`, `rateLimitOverride`, `isActive`, '
        . '`createdAt`, `updatedAt`, `lastUsedAt`, `expiresAt`' . $withdrawn . ' '
        . 'FROM `tblAPIKeys` WHERE `userUID` = ? ORDER BY `apiKeyUID`',
        'i',
        [$userUID]
    );
}

/**
 * The account types given to the person. Who gave them is left out.
 *
 * @param  mysqli $db       The open connection.
 * @param  int    $userUID  The person.
 * @return array<int, array<string, mixed>>
 */
function g2ml_exportAccountTypes(mysqli $db, int $userUID): array
{
    return g2ml_exportRows( // Oldest first.
        $db,
        'SELECT `accountTypeID`, `orgHandle`, `grantedAt`, `expiresAt`, `isActive` '
        . 'FROM `tblUserAccountTypes` WHERE `userUID` = ? ORDER BY `userAccountTypeUID`',
        'i',
        [$userUID]
    );
}

/**
 * The person's organisation.
 *
 * Everybody in an organisation gets its handle and name. Its other details are
 * included only for its ONLY active member (g2ml_soleOrganisationFor(), the
 * same rule account erasure uses, D-031): where others are active in it, those
 * details belong to the team. Staff notes and the domain checking codes are
 * never included.
 *
 * @param  mysqli $db       The open connection.
 * @param  int    $userUID  The person.
 * @return array<string, mixed>|null  Null when they are in no organisation.
 */
function g2ml_exportOrganisation(mysqli $db, int $userUID): ?array
{
    $rows = g2ml_exportRows( // The organisation the account is in, other than the shared default one.
        $db,
        'SELECT `o`.`orgHandle`, `o`.`orgName` FROM `tblUsers` AS `u` '
        . 'INNER JOIN `tblOrganisations` AS `o` ON `o`.`orgHandle` = `u`.`orgHandle` '
        . "WHERE `u`.`userUID` = ? AND `u`.`orgHandle` <> '[default]'",
        'i',
        [$userUID]
    );

    if (count($rows) === 0) // No organisation of their own.
    {
        return null; // Nothing to add.
    }

    $organisation               = $rows[0]; // Handle and name.
    $organisation['onlyMember'] = false; // Assume others are in it.
    $sole                       = g2ml_soleOrganisationFor($db, $userUID); // Ask the shared rule.

    if ($sole === null) // Somebody else is active in it.
    {
        return $organisation; // Handle and name only.
    }

    $orgHandle                  = (string) $organisation['orgHandle']; // Which organisation.
    $organisation['onlyMember'] = true; // Theirs alone.

    $details = g2ml_exportRows( // The organisation's own details.
        $db,
        'SELECT `orgURL`, `orgDomain`, `orgFallbackURL`, `orgDescription`, `orgLogoPath`, `tierID`, '
        . '`isVerified`, `isActive`, `createdAt`, `updatedAt` FROM `tblOrganisations` WHERE `orgHandle` = ?',
        's',
        [$orgHandle]
    );

    $organisation['details'] = $details[0]; // One row, because the handle is unique.

    $organisation['shortDomains'] = g2ml_exportRows( // Its own short web addresses.
        $db,
        'SELECT `shortDomain`, `isDefault`, `verificationStatus`, `verifiedAt`, `isActive`, `createdAt`, `updatedAt` '
        . 'FROM `tblOrgShortDomains` WHERE `orgHandle` = ? ORDER BY `shortDomainUID`',
        's',
        [$orgHandle]
    );

    $organisation['domains'] = g2ml_exportRows( // Addresses saved on the older domains page.
        $db,
        'SELECT `domainName`, `domainType`, `verificationStatus`, `verifiedAt`, `isActive`, `createdAt`, `updatedAt` '
        . 'FROM `tblOrgDomains` WHERE `orgHandle` = ? ORDER BY `domainUID`',
        's',
        [$orgHandle]
    );

    $organisation['categories'] = g2ml_exportRows( // Its link categories.
        $db,
        'SELECT `categoryID`, `categoryName`, `categoryDescription`, `categoryFallbackURL`, `isActive`, `createdAt`, `updatedAt` '
        . 'FROM `tblCategories` WHERE `orgHandle` = ? ORDER BY `categoryUID`',
        's',
        [$orgHandle]
    );

    return $organisation; // Everything above.
}

/**
 * Organisation invitations sent TO the account's confirmed e-mail address.
 * Who sent them, and the invitation code, are left out. Invitations the person
 * sent are left out too: they name other people.
 *
 * Only a confirmed address counts, as for contact messages (#352), and the
 * database's look-alike matches are dropped by the exact test.
 *
 * @param  mysqli $db       The open connection.
 * @param  string $email    The account's confirmed address.
 * @return array<int, array<string, mixed>>
 */
function g2ml_exportInvitationsReceived(mysqli $db, string $email): array
{
    $rows = g2ml_exportRows( // The database narrows the search.
        $db,
        'SELECT `i`.`email`, `i`.`orgHandle`, `o`.`orgName`, `i`.`role`, `i`.`status`, '
        . '`i`.`createdAt`, `i`.`expiresAt`, `i`.`acceptedAt` '
        . 'FROM `tblOrgInvitations` AS `i` '
        . 'LEFT JOIN `tblOrganisations` AS `o` ON `o`.`orgHandle` = `i`.`orgHandle` '
        . 'WHERE `i`.`email` = ? ORDER BY `i`.`invitationUID`',
        's',
        [$email]
    );

    $theirs = []; // None yet.

    foreach ($rows as $row) // Look at each one.
    {
        if (g2ml_contactMessageIsFrom((string) $row['email'], $email)) // Exactly their address.
        {
            $theirs[] = $row; // Keep it.
        }
    }

    return $theirs; // Only theirs.
}

/**
 * PURE (apart from reading any lists handed in) — does this array hold a list
 * that is read as it is written, at any depth?
 *
 * @param  array<mixed> $value
 * @return bool
 */
function g2ml_exportHoldsLazyList(array $value): bool
{
    foreach ($value as $item) // Look at each entry.
    {
        if ($item instanceof Traversable) // A list read a few rows at a time.
        {
            return true; // Found one.
        }

        if (is_array($item) && g2ml_exportHoldsLazyList($item)) // Or one further down.
        {
            return true; // Found one.
        }
    }

    return false; // None.
}

/**
 * Turn the export into JSON text, a piece at a time, so that it never has to be
 * held in memory all at once.
 *
 * A Traversable (such as g2ml_exportShortLinks()) becomes a JSON list, written
 * one entry at a time. Everything else is encoded as usual. The result reads
 * the same as json_encode() with pretty printing.
 *
 * Yields false, and stops, when something cannot be turned into JSON;
 * g2ml_writeExportFile() then fails the whole export.
 *
 * @param  mixed     $value  What to write.
 * @param  int       $depth  How far it is indented.
 * @return Generator Yields strings, or false on failure. Read it with foreach.
 *                   The Generator returns true when everything was encoded.
 */
function g2ml_exportJSONPieces(mixed $value, int $depth = 0): Generator
{
    // Readable, with real letters. A byte that is not valid text becomes the
    // "unknown character" mark, so one bad byte cannot block the whole download:
    // https://www.php.net/manual/en/json.constants.php
    $flags       = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    $indent      = str_repeat('    ', $depth); // Where the closing bracket goes.
    $innerIndent = $indent . '    '; // Where each entry goes.
    $isLazy      = ($value instanceof Traversable); // A list read as it is written.

    if (!$isLazy && !(is_array($value) && g2ml_exportHoldsLazyList($value))) // Nothing lazy inside.
    {
        $json = json_encode($value, $flags); // Encode it in one go.

        if ($json === false) // It cannot be written.
        {
            yield false; // Tell the writer.

            return false; // Stop.
        }

        // A line break inside a value is always written as \n by json_encode(),
        // so every real line break here is layout and can safely be indented.
        yield str_replace("\n", "\n" . $indent, $json);

        return true; // Written.
    }

    $isList = $isLazy; // A lazy list is written with square brackets.

    if (!$isLazy) // An ordinary array holding a lazy list.
    {
        $isList = array_is_list($value); // Numbered from 0 means a list.
    }

    $open  = '{'; // Named entries.
    $close = '}'; // Their end.

    if ($isList) // A list.
    {
        $open  = '['; // Its start.
        $close = ']'; // Its end.
    }

    yield $open; // The opening bracket.

    $isFirst = true; // No comma before the first entry.

    foreach ($value as $key => $item) // One entry at a time.
    {
        $lead = ",\n" . $innerIndent; // A comma, then a new line.

        if ($isFirst) // The first entry.
        {
            $lead    = "\n" . $innerIndent; // No comma.
            $isFirst = false; // Later ones need one.
        }

        if (!$isList) // Named entries carry their name.
        {
            // No substitution for a name: two bad names could become the same one.
            $name = json_encode((string) $key, JSON_UNESCAPED_UNICODE);

            if ($name === false) // It cannot be written.
            {
                yield false; // Tell the writer.

                return false; // Stop.
            }

            $lead .= $name . ': '; // The name.
        }

        yield $lead; // Comma, indent and name.

        $inner = g2ml_exportJSONPieces($item, $depth + 1); // The entry itself.

        foreach ($inner as $piece) // Pass each piece on.
        {
            yield $piece; // Text, or false.
        }

        if ($inner->getReturn() === false) // It could not be written.
        {
            return false; // Stop.
        }
    }

    if (!$isFirst) // There was at least one entry.
    {
        yield "\n" . $indent; // The closing bracket goes on its own line.
    }

    yield $close; // The closing bracket.

    return true; // Written.
}
