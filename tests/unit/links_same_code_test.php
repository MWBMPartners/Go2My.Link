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
 * 🧪 Check — My Links acts on one link, not every link with the same code
 * ============================================================================
 *
 * Since D-140 one person can own the same short code in two organisations.
 * Deleting one of them must not switch off the other. This reads the two page
 * files; it does not run them.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

test('My Links delete and edit name the exact link, not only its code', function () {
    // The folder holding the two dashboard pages.
    $folder = dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/pages/links';
    $list   = (string) file_get_contents($folder . '/index.php');
    $edit   = (string) file_get_contents($folder . '/edit/index.php');

    // The delete names the link's own number.
    assert_true(str_contains($list, 'WHERE shortCode = ? AND createdByUserUID = ? AND urlUID = ?'));
    // The edit link and the edit page carry that number too.
    assert_true(str_contains($list, '&amp;uid='));
    assert_true(str_contains($edit, '(? = 0 OR s.urlUID = ?)'));
    assert_true(str_contains($edit, '&amp;uid='));
});
