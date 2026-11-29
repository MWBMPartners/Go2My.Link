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
 * 🧪 Check — every site publishes a current security contact file (#339)
 * ============================================================================
 *
 * Each of the four web roots holds .well-known/security.txt (RFC 9116,
 * https://www.rfc-editor.org/rfc/rfc9116). This check fails if a file is
 * missing or says the wrong thing, if its "Expires" date is less than 60 days
 * away (time to renew it) or more than a year ahead, if the upload script
 * would no longer send it, or if the upload script would start touching the
 * server's other files in .well-known/.
 *
 * It reads files only. It does not run Apache or lftp. The upload part applies
 * the script's patterns in order, last match winning, as lftp documents.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #339
 * ============================================================================
 */

declare(strict_types=1);

/**
 * The four web roots and the Canonical addresses each file must list. The two
 * sites that organisations' own domains can reach must list none.
 *
 * @return array<string, array<int, string>>  Web root => host names.
 */
function _g2mlSecurityTxtSites(): array
{
    // One entry per public site.
    return array(
        'web/Go2My.Link/public_html'        => array('go2my.link', 'www.go2my.link', 'alpha.go2my.link', 'beta.go2my.link', 'rc.go2my.link'),
        'web/Go2My.Link/_admin/public_html' => array('admin.go2my.link', 'alpha.admin.go2my.link', 'beta.admin.go2my.link', 'rc.admin.go2my.link'),
        'web/G2My.Link/public_html'         => array(),
        'web/Lnks.page/public_html'         => array(),
    );
}

/**
 * Read one site's file into its fields, leaving out comments and blank lines.
 *
 * @param  string $root  Web root, from the repository root.
 * @return array<string, array<int, string>>  Field name => every value given.
 */
function _g2mlSecurityTxtFields(string $root): array
{
    // Where the file must be.
    $path = dirname(__DIR__, 2) . '/' . $root . '/.well-known/security.txt';
    assert_true(is_file($path), 'Missing file: ' . $root . '/.well-known/security.txt');

    // Gather the "Name: value" lines.
    $fields = array();

    foreach (explode("\n", (string) file_get_contents($path)) as $line)
    {
        // Comments and blank lines carry no field.
        if ($line === '' || str_starts_with($line, '#'))
        {
            continue;
        }

        // Split at the first colon only, because values contain colons.
        $parts = explode(': ', $line, 2);
        assert_same(2, count($parts), 'Not a field or comment in ' . $root . ': ' . $line);
        $fields[$parts[0]][] = $parts[1];
    }

    return $fields;
}

/**
 * What is wrong with an Expires value at a given moment ('' when nothing is).
 *
 * @param  string            $value  The text after "Expires: ".
 * @param  DateTimeImmutable $now    The moment to judge it at.
 * @return string
 */
function _g2mlSecurityTxtExpiryProblem(string $value, DateTimeImmutable $now): string
{
    // Only the plain UTC form is accepted, so a typing slip cannot pass.
    $expires = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));

    // The round trip rejects impossible dates such as 31 June.
    if ($expires === false || $expires->format('Y-m-d\TH:i:s\Z') !== $value)
    {
        return 'not a date in the form 2027-10-31T00:00:00Z';
    }

    if ($expires < $now->modify('+60 days'))
    {
        return 'less than 60 days away (or past): renew it in all four files';
    }

    if ($expires > $now->modify('+1 year'))
    {
        return 'more than a year ahead';
    }

    return '';
}

/**
 * Whether the upload script would send (and manage) a path.
 *
 * @param  string $path  Path inside the mirrored folder; folders end in "/".
 * @return bool
 */
function _g2mlSecurityTxtUploads(string $path): bool
{
    $script  = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/sftp-deploy.sh');
    $allowed = true;

    // Excludes first, then includes: the order the script passes them to lftp.
    foreach (array('EXCLUDES' => false, 'INCLUDES' => true) as $list => $result)
    {
        $block = array();
        assert_same(1, preg_match('/^' . $list . '=\(\n(.*?)^\)$/ms', $script, $block), $list . ' list not found');

        $patterns = array();
        preg_match_all("/^\s*'([^']+)'\s*$/m", $block[1], $patterns);

        // A later match overrides an earlier one.
        foreach ($patterns[1] as $pattern)
        {
            if (preg_match('#' . $pattern . '#', $path) === 1)
            {
                $allowed = $result;
            }
        }
    }

    return $allowed;
}

test('security.txt: every site gives the contact, language and right Canonical lines (#339)', function (): void
{
    foreach (_g2mlSecurityTxtSites() as $root => $hosts)
    {
        $fields = _g2mlSecurityTxtFields($root);

        assert_same(array('mailto:security@go2my.link'), $fields['Contact'], $root);
        assert_same(array('en'), $fields['Preferred-Languages'], $root);

        // Build the expected addresses, which may be none at all.
        $expected = array();

        foreach ($hosts as $host)
        {
            $expected[] = 'https://' . $host . '/.well-known/security.txt';
        }

        $given = array();

        if (isset($fields['Canonical']))
        {
            $given = $fields['Canonical'];
        }

        assert_same($expected, $given, $root);
    }
});

test('security.txt: the Expires date is 60 days to one year away (#339)', function (): void
{
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

    foreach (array_keys(_g2mlSecurityTxtSites()) as $root)
    {
        $fields = _g2mlSecurityTxtFields($root);

        // RFC 9116 allows exactly one Expires line.
        assert_same(1, count($fields['Expires']), $root);
        assert_same('', _g2mlSecurityTxtExpiryProblem($fields['Expires'][0], $now), $root . ' Expires ' . $fields['Expires'][0]);
    }
});

test('security.txt: the date check rejects near, past, far and badly written dates (#339)', function (): void
{
    // A fixed "now" keeps these examples true for ever.
    $now = new DateTimeImmutable('2026-01-01T00:00:00Z');

    assert_same('', _g2mlSecurityTxtExpiryProblem('2026-03-02T00:00:00Z', $now), 'exactly 60 days');
    assert_same('', _g2mlSecurityTxtExpiryProblem('2027-01-01T00:00:00Z', $now), 'exactly one year');

    foreach (array('2026-03-01T23:59:59Z', '2025-12-31T00:00:00Z', '2027-01-01T00:00:01Z', '2026-06-31T00:00:00Z', 'next year') as $bad)
    {
        assert_not_same('', _g2mlSecurityTxtExpiryProblem($bad, $now), $bad);
    }
});

test('security.txt: the upload sends it and leaves the rest of .well-known alone (#339)', function (): void
{
    // Paths as seen from a web root, and from the top of web/.
    foreach (array('', 'Go2My.Link/public_html/', 'Go2My.Link/_admin/public_html/') as $prefix)
    {
        assert_true(_g2mlSecurityTxtUploads($prefix . '.well-known/'), 'folder must be entered');
        assert_true(_g2mlSecurityTxtUploads($prefix . '.well-known/security.txt'), 'file must be sent');
        assert_false(_g2mlSecurityTxtUploads($prefix . '.well-known/acme-challenge/'), 'certificate checks');
        assert_false(_g2mlSecurityTxtUploads($prefix . '.well-known/pki-validation'), 'host file');
        assert_false(_g2mlSecurityTxtUploads($prefix . '.well-known/security.txt.bak'), 'other file');
    }

    // The includes must reach lftp after the excludes.
    $script    = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/sftp-deploy.sh');
    $excludeAt = strpos($script, '--exclude \'${pattern}\'');
    $includeAt = strpos($script, '--include \'${pattern}\'');

    assert_true($excludeAt !== false && $includeAt !== false && $includeAt > $excludeAt, 'include flags must follow exclude flags');
});

test('security.txt: no web server rule blocks it (#339)', function (): void
{
    foreach (array_keys(_g2mlSecurityTxtSites()) as $root)
    {
        $htaccess = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $root . '/.htaccess');
        $matches  = array();
        preg_match_all('/^\s*RewriteRule\s+(\S+)\s+\S+\s+\[[^\]]*\b(?:F|R=404)\b/m', $htaccess, $matches);

        // No "forbidden" or "not found" rule may match the address.
        foreach ($matches[1] as $pattern)
        {
            assert_same(0, preg_match('#' . $pattern . '#', '.well-known/security.txt'), $root . ' blocks it with ' . $pattern);
        }

        // Real files must skip the catch-all that treats a path as a code or page.
        assert_contains('RewriteCond %{REQUEST_FILENAME} !-f', $htaccess, $root);
    }
});
