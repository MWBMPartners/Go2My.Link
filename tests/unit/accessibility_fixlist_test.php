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
 * 🧪 Check — the later accessibility fixes stay in place (#337)
 * ============================================================================
 *
 * Reads the shipping files and fails if a fix from
 * docs/ACCESSIBILITY_AUDIT_2.2.md (groups 4, 6, 7 and 8) is lost:
 *   - edit forms fill their boxes from what was typed after a refused save,
 *     and never put a password back;
 *   - the API pages keep their focus ring, target size and control names, and
 *     the colour pairs they add still meet their contrast minimum;
 *   - the preview frame has a focus ring and the language button no longer
 *     hides its visible name;
 *   - the accessibility statement page exists, is linked, and its English
 *     matches the seeded words.
 *
 * WHAT THIS CHECK CANNOT DO
 *
 * It reads text. It does not draw a page, press a key or send a form.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #337
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once __DIR__ . '/accessibility_contrast_focus_test.php'; // The contrast arithmetic.

/**
 * The text of a file in the repository.
 *
 * @param  string $path  Path from the repository's top folder
 * @return string        The file's text
 */
function g2mlFixListTest_read(string $path): string
{
    $full = dirname(__DIR__, 2) . '/' . $path; // The whole path.
    assert_true(is_file($full), $path . ' is missing'); // A missing file fails clearly.

    return (string) file_get_contents($full); // Its text.
}

test('edit forms: each box is filled from the kept values after a refused save (#337, 3.3.7)', function (): void
{
    $pages = 'web/Go2My.Link/_admin/public_html/pages/'; // The dashboard's pages.
    // Each page, with pieces of text that show the kept value reaching its box.
    $wanted = array(
        'links/edit'        => array("\$shown['destinationURL'], //", "\$shown['title'], //", "\$shown['notes'], //", "\$shown['isActive']) { echo 'checked'", 'if ($keepTyped) { // A refused save.'),
        'org/settings'      => array("\$shown['orgName'], //", "\$shown['orgURL'], //", "\$shown['orgDescription'], //", "\$shown['orgFallbackURL'], //", "\$shown['orgNotes'], //"),
        'profile'           => array("\$shown['firstName'], //", "\$shown['lastName'], //", "\$shown['displayName'], //", "\$shown['timezone'] === \$tz"),
        'linkspage/edit'    => array("\$shownPage['slug']", "\$shownPage['pageTitle']", "\$editRow['itemTitle']", "\$customHtmlValue = g2ml_postedText('custom_html')"),
        'links/create'      => array("g2ml_postedText('notes')", "g2ml_postedText('category_id')"),
        'org/short-domains' => array("'value'    => \$keptShortDomain"),
        'privacy/delete'    => array('g2ml_sanitiseOutput($keptReason)'),
        'staff/timed-jobs'  => array('g2ml_sanitiseOutput($keptActorEmail)', '$keptPeriods[$periodID]'),
    );

    foreach ($wanted as $page => $pieces) // Each page.
    {
        $source = g2mlFixListTest_read($pages . $page . '/index.php'); // Its text.

        foreach ($pieces as $piece) // Each expected piece.
        {
            assert_contains($piece, $source, $page . ' lost: ' . $piece); // It is still there.
        }

        assert_same(0, preg_match("~g2ml_postedText\\('[a-z_]*password[a-z_]*'\\)~", $source), $page . ' puts a password back into the page'); // Never.
    }
});

test('edit forms: what was typed is kept only after the form token is accepted (#337)', function (): void
{
    $pages = 'web/Go2My.Link/_admin/public_html/pages/'; // The dashboard's pages.

    foreach (array('links/edit' => '$keepTyped = true;', 'org/settings' => '$keepBasic = true;', 'profile' => '$keepInfo = true;') as $page => $line) // The pages with a flag.
    {
        $source = g2mlFixListTest_read($pages . $page . '/index.php'); // Its text.
        $check  = strpos($source, 'g2ml_validateCSRFToken('); // The first token check.
        $set    = strpos($source, $line); // Where the flag is switched on.

        assert_true($check !== false && $set !== false && $set > $check, $page . ' keeps typed text before checking the token'); // After the check.
    }
});

test('edit forms: organisation and display name boxes say what they are for (#337, 1.3.5)', function (): void
{
    $pages = 'web/Go2My.Link/_admin/public_html/pages/'; // The dashboard's pages.
    assert_contains("'autocomplete' => 'nickname'", g2mlFixListTest_read($pages . 'profile/index.php')); // Display name.

    foreach (array('org/settings', 'org/create') as $page) // Both organisation forms.
    {
        $source = g2mlFixListTest_read($pages . $page . '/index.php'); // Its text.
        assert_contains("'autocomplete' => 'organization'", $source); // The name.
        assert_contains("'autocomplete' => 'url'", $source); // The website.
    }
});

test('API pages: focus ring, target size and control names are still added (#337)', function (): void
{
    $docs   = 'web/Go2My.Link/public_html/api/docs/'; // The two viewers.
    $redoc  = g2mlFixListTest_read($docs . 'redoc-theme.css'); // The reference manual's style sheet (#354 moved the style block there).
    $theme  = g2mlFixListTest_read($docs . 'swagger/swagger-ui-theme.css'); // The console's style sheet.

    assert_contains('#g2ml-api-docs-container *:focus-visible', $redoc); // Redoc's ring.
    assert_contains('#g2ml-api-docs-container .g2ml-dropdown-box:focus-within', $redoc); // The ring on a list's box.
    assert_contains('#g2ml-api-docs-container .g2ml-dropdown-box' . "\n{\n" . '    border: 1px solid var(--g2ml-redoc-line) !important;', $redoc); // The list's edge on the page.
    assert_contains('[role="tabpanel"] .g2ml-dropdown-box' . "\n{\n" . '    border-color: var(--g2ml-redoc-panel-text) !important;', $redoc); // And on the dark column.
    assert_contains('[role="tabpanel"] .g2ml-dropdown-label', $redoc); // The caption is not crossed by the edge.
    assert_contains('button.collapser', $redoc); // Redoc's small buttons.
    assert_contains('height: 24px !important', $redoc); // At least 24 pixels.
    assert_false(str_contains(g2mlFixListTest_read($docs . 'index.php'), '<style'), 'Redoc\'s styles belong in redoc-theme.css'); // No inline block.
    assert_contains('html .swagger-ui *:focus-visible', $theme); // Swagger's ring.
    assert_contains('.info__contact a.link', $theme); // The contact links.
    assert_contains('min-height: 24px', $theme); // At least 24 pixels.
    assert_contains("setAttribute('aria-label'", g2mlFixListTest_read($docs . 'init.js')); // Redoc names.
    assert_contains("setAttribute('aria-label'", g2mlFixListTest_read($docs . 'swagger/init.js')); // Swagger names.
});

test('API pages: the added colours meet their contrast minimum (#337, 1.4.3, 1.4.11)', function (): void
{
    $theme = g2mlFixListTest_read('web/Go2My.Link/public_html/api/docs/swagger/swagger-ui-theme.css'); // The style sheet.

    // White words on each method label's fill.
    foreach (array('get', 'post', 'put', 'delete', 'patch') as $method) // Each method.
    {
        $found = preg_match('~html \.swagger-ui \.opblock\.opblock-' . $method . ' \.opblock-summary-method\s*\{\s*background: (#[0-9a-f]{6});~', $theme, $parts); // Its fill.
        assert_same(1, $found, 'No fill for ' . $method); // The rule exists.
        assert_true(_g2mlA11yTestRatio(_g2mlA11yTestColour('#ffffff'), _g2mlA11yTestColour($parts[1])) >= 4.5, $method . ' label is too faint'); // Readable.
    }

    // Each new colour variable, in the order light, dark by device, dark by choice.
    $minimums = array('control-border' => 3.0, 'ok-ink' => 4.5, 'inline-code' => 4.5, 'attribute' => 4.5, 'danger-ink' => 4.5); // Edges 3, words 4.5.

    foreach ($minimums as $name => $minimum) // Each variable.
    {
        preg_match_all('~--g2ml-docs-' . $name . ':\s*(#[0-9a-f]{6});~', $theme, $parts); // Every value given.
        assert_same(3, count($parts[1]), $name . ' needs a light value and two dark ones'); // All three.
        assert_true(_g2mlA11yTestRatio(_g2mlA11yTestColour($parts[1][0]), _g2mlA11yTestColour('#ffffff')) >= $minimum, $name . ' is too faint on white'); // Light.
        assert_true(_g2mlA11yTestRatio(_g2mlA11yTestColour($parts[1][1]), _g2mlA11yTestColour('#252b33')) >= $minimum, $name . ' is too faint on the dark page'); // Dark by device.
        assert_true(_g2mlA11yTestRatio(_g2mlA11yTestColour($parts[1][2]), _g2mlA11yTestColour('#252b33')) >= $minimum, $name . ' is too faint on the chosen dark page'); // Dark by choice.
    }

    // The reference manual's ring and the edges of its lists are measured in
    // every colour state by tests/unit/redoc_theme_test.php (#354, D-097).
});

test('small items: preview frame ring, language button name, readable badge (#337)', function (): void
{
    $picker = g2mlFixListTest_read('web/Go2My.Link/_admin/public_html/css/linkspage-picker.css'); // The preview's styles.
    assert_contains('.lp-preview-frame:focus-visible', $picker); // The frame's ring.
    assert_contains('.lp-preview-frame-wrapper:focus-within', $picker); // The box's ring.

    $switcher = g2mlFixListTest_read('web/_includes/language_switcher.php'); // The language button.
    assert_false(strpos($switcher, 'aria-label="<?php') !== false, 'The language button has an aria-label again'); // It would hide the visible name.
    assert_contains('<span class="visually-hidden">', $switcher); // The hidden word.

    foreach (array('web/Go2My.Link/public_html/css/style.css', 'web/Go2My.Link/_admin/public_html/css/style.css') as $sheet) // Both copies.
    {
        assert_contains('.form-check-input:disabled ~ .form-check-label:has(.badge)', g2mlFixListTest_read($sheet)); // The badge stays readable.
    }
});

test('accessibility statement: it exists, is linked, and matches its seeded words (#337, standard B6)', function (): void
{
    $page = g2mlFixListTest_read('web/Go2My.Link/public_html/pages/legal/accessibility/index.php'); // The page.
    $seed = g2mlFixListTest_read('web/_sql/seeds/113_accessibility_statement_translations.sql'); // Its words.

    preg_match_all("~g2ml_words\\('([a-z0-9_.]+)', '((?:[^'\\\\]|\\\\.)*)'\\)~", $page, $calls, PREG_SET_ORDER); // Each sentence on the page.
    preg_match_all("~^\\('en-GB', '([a-z0-9_.]+)', '((?:[^']|'')*)',~m", $seed, $rows, PREG_SET_ORDER); // Each seeded row.

    $seeded = array(); // Key to English.

    foreach ($rows as $row) // Each row.
    {
        $seeded[$row[1]] = str_replace("''", "'", $row[2]); // Undo the doubled quote.
    }

    // Seed 116 rewrites the sentence about sign-in times (#368); it runs later, so its words win.
    preg_match_all("~^\\('en-GB', '(accessibility\\.[a-z0-9_.]+)', '((?:[^']|'')*)',~m", g2mlFixListTest_read('web/_sql/seeds/116_signin_length.sql'), $laterRows, PREG_SET_ORDER); // Its rows for this page.

    foreach ($laterRows as $row) // Each row.
    {
        $seeded[$row[1]] = str_replace("''", "'", $row[2]); // Undo the doubled quote.
    }

    assert_true(count($calls) > 20, 'The page should have its sentences'); // Not an empty page.

    foreach ($calls as $call) // Each sentence.
    {
        assert_true(isset($seeded[$call[1]]), $call[1] . ' has no seeded row'); // Seeded.
        assert_same($seeded[$call[1]], stripslashes($call[2]), $call[1] . ' differs from its seed'); // The same words.
    }

    assert_contains('WCAG) 2.2 at level AA', $page); // Names the standard.
    assert_contains('Screen readers such as VoiceOver, NVDA and TalkBack: not tested.', $page); // Says what was not tested.
    assert_contains('href="/contact"', $page); // How to report a problem.
    assert_contains("g2ml_mainSiteURL('/legal/accessibility')", g2mlFixListTest_read('web/_includes/footer.php')); // In the footer.
    assert_contains('href="/legal/accessibility"', g2mlFixListTest_read('web/Go2My.Link/public_html/pages/legal/index.php')); // On the legal hub.
    assert_contains('https://go2my.link/legal/accessibility', g2mlFixListTest_read('web/Go2My.Link/public_html/sitemap.xml')); // In the sitemap.
});
