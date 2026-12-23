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
 * 🎨 Go2My.Link — LinksPage Renderer (Component C)
 * ============================================================================
 *
 * Pure templating layer: given an ALREADY-resolved page model (see
 * linkspage_resolver.php — g2ml_resolveLinksPage()), substitutes the system
 * placeholder markers ({{avatar}}, {{avatarAlt}}, {{name}}, {{bio}}, {{links}},
 * {{social}}, {{theme}}, {{themeText}}, {{background}}) into the page's SYSTEM
 * templateHTML/templateCSS (web/_sql/seeds/004_linkspage_templates.sql) and
 * returns a complete, self-contained HTML document.
 *
 * 🔒 SECURITY (this renders a PUBLIC page carrying third-party-authored data):
 *   - customHTML / customCSS are NEVER read or emitted here — deferred to
 *     C.6 / #49 (WYSIWYG editor + HTML upload), which needs its own sanitiser
 *     and a dedicated security review before it ships.
 *   - Every user-authored string (pageTitle, pageDescription, item titles /
 *     descriptions, social labels) is escaped via g2ml_sanitiseOutput() /
 *     htmlspecialchars(ENT_QUOTES) before it reaches the page.
 *   - Every URL (item destinations, social links, the avatar, item icons) is
 *     passed through g2ml_sanitiseURL()'s http/https scheme allowlist before
 *     it can appear in an href/src — javascript:, data:-from-user-input, and
 *     any other scheme are rejected outright. A rejected link/icon is simply
 *     OMITTED, never half-rendered.
 *   - themeColour / backgroundColour are hex-validated (reject → a safe
 *     built-in default); fontFamily is validated against a CSS-safe character
 *     allowlist (no `;`, `{`, `}`, parentheses — so `url(...)`/`expression(...)`
 *     can never appear) before either is ever placed inside a `<style>` block.
 *   - Favicons are NEVER fetched at render time (SSRF + latency risk) — only
 *     the already-stored itemIcon / faviconCacheURL is consumed, falling back
 *     to a self-contained inline SVG default icon.
 *
 * These helpers are deliberately self-contained — function_exists() guards
 * around g2ml_sanitiseOutput()/g2ml_sanitiseURL() — so this file (and its unit
 * tests) can run without a database connection or the full bootstrap, mirroring
 * the pattern already used by web/_functions/avatar.php.
 *
 * Functions:
 *   - g2ml_linkspageValidateHexColour()   — hex-colour allowlist
 *   - g2ml_linkspageValidateFontFamily()  — CSS-safe font-family allowlist
 *   - g2ml_linkspageDefaultThemeColour()/g2ml_linkspageDefaultBackgroundColour() — safe fallback colours
 *   - g2ml_linkspageEscape()              — HTML-escape with a safe fallback
 *   - g2ml_linkspageSanitiseHref()        — http/https scheme allowlist with a safe fallback
 *   - g2ml_linkspageContrastRatio()/g2ml_linkspageReadableTextColour() — WCAG contrast maths, black-or-white text for a colour
 *   - g2ml_linkspageDefaultAvatarSrc()/g2ml_linkspageResolveAvatarSrc()/g2ml_linkspageAvatarAlt() — avatar URL and alt text
 *   - g2ml_linkspageDefaultItemIconHTML() — default link icon (inline SVG, takes the link's text colour)
 *   - g2ml_linkspageRenderItemIcon()      — one item's icon (inline SVG or <img>)
 *   - g2ml_linkspageRenderItem()          — one item's <a> markup (or '' if its URL is unsafe)
 *   - g2ml_linkspageRenderItems()         — the full {{links}} fragment
 *   - g2ml_linkspageRenderSocial()        — the full {{social}} fragment
 *   - g2ml_linkspageApplyTemplate()       — the placeholder substitution engine
 *   - g2ml_linkspageBaseCSS()             — layout rules shared by every template
 *   - g2ml_linkspageBuildDocument()       — wraps rendered body + CSS into a full HTML document
 *   - g2ml_renderLinksPage()              — top-level: page model -> full HTML document
 *   - g2ml_linkspageRenderAgeGateInterstitial() — C.5/#50 good-faith age-verification interstitial
 *
 * @package    Go2My.Link
 * @subpackage ComponentC
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.2.0
 * @since      Phase 8 (#45; age gate v1.2.0 / #50)
 * ============================================================================
 */

declare(strict_types=1);

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// The rules that make these pages follow the visitor's device (#354, D-079, D-080).
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'device_display.php'; // Shared rules.

// ============================================================================
// 🎨 Colour / font validation (CSS-injection prevention)
// ============================================================================

/**
 * Validate a stored colour value as a strict hex-colour literal.
 *
 * @param  string|null $colour
 * @return string|false  The trimmed, validated colour, or false when invalid.
 */
function g2ml_linkspageValidateHexColour(?string $colour): string|false
{
    if ($colour === null)
    {
        return false;
    }

    // Remove blank characters from both ends before checking the shape.
    $trimmed = trim($colour);

    // Only a # followed by 3 to 6 hexadecimal digits is accepted; anything else could not be a safe colour.
    if (preg_match('/^#[0-9A-Fa-f]{3,6}$/', $trimmed) !== 1)
    {
        return false;
    }

    return $trimmed;
}

/**
 * Validate a stored font-family value against a CSS-safe character allowlist.
 *
 * Only letters, digits, spaces, commas, hyphens, and single/double quotes are
 * permitted — the allowlist itself excludes `;`, `{`, `}`, `(`, `)`, `<`, `>`,
 * so a value can never break out of a `font-family: ...;` declaration, inject
 * an additional rule, or smuggle `url(...)` / `expression(...)`.
 *
 * @param  string|null $fontFamily
 * @return string|false  The trimmed, validated value, or false when invalid/absent.
 */
function g2ml_linkspageValidateFontFamily(?string $fontFamily): string|false
{
    if ($fontFamily === null)
    {
        return false;
    }

    // Remove blank characters from both ends before checking.
    $trimmed = trim($fontFamily);

    // A value that is empty after trimming is not a font.
    if ($trimmed === '')
    {
        return false;
    }

    // A value longer than 100 characters is refused.
    if (strlen($trimmed) > 100)
    {
        return false;
    }

    // Only letters, digits, spaces, commas, hyphens and quote marks are allowed, so the value cannot break out of the CSS declaration.
    if (preg_match('/^[A-Za-z0-9 ,\'"\-]+$/', $trimmed) !== 1)
    {
        return false;
    }

    return $trimmed;
}

/**
 * The safe built-in default theme (accent) colour, used whenever a page has
 * no themeColour, or it fails hex validation.
 *
 * @return string
 */
function g2ml_linkspageDefaultThemeColour(): string
{
    return '#1E88E5';
}

/**
 * The safe built-in default background colour, used whenever a page has no
 * backgroundColour, or it fails hex validation.
 *
 * @return string
 */
function g2ml_linkspageDefaultBackgroundColour(): string
{
    return '#FFFFFF';
}

// ============================================================================
// 🌗 Readable text colour (WCAG contrast)
// ============================================================================
// A page owner can pick any theme colour, so text drawn on top of it cannot
// always be white. These helpers work out whether black or white is easier to
// read on a given colour. The formula is the one in WCAG 2.1:
// https://www.w3.org/TR/WCAG21/#dfn-contrast-ratio

/**
 * Turn a validated hex colour into red, green and blue numbers (0 to 255).
 *
 * The validator lets 3, 4, 5 and 6 digit values through. A 4 digit value is a
 * browser colour with a transparency part, so it is blended onto white, the
 * page colour behind it. A 5 digit value is not a real colour: the browser
 * ignores the rule, so it counts as white too.
 *
 * @param  string $hexColour  A value that passed g2ml_linkspageValidateHexColour().
 * @return array{0: int, 1: int, 2: int}
 */
function g2ml_linkspageHexToRgb(string $hexColour): array
{
    $digits = ltrim(trim($hexColour), '#');
    $length = strlen($digits);

    // A short form such as #abc or #abcd (3 or 4 digits) is widened by doubling each digit.
    if ($length === 3 || $length === 4)
    {
        $expanded = '';

        // Repeat each digit twice, in order.
        for ($position = 0; $position < $length; $position++)
        {
            $expanded = $expanded . $digits[$position] . $digits[$position];
        }

        // Carry on with the widened digits.
        $digits = $expanded;
        $length = strlen($digits);
    }

    // Any other length is not a colour we can read, so white is returned.
    if ($length !== 6 && $length !== 8)
    {
        return [255, 255, 255];
    }

    // Read the red, green and blue parts, two hexadecimal digits each.
    $red   = (int) hexdec(substr($digits, 0, 2));
    $green = (int) hexdec(substr($digits, 2, 2));
    $blue  = (int) hexdec(substr($digits, 4, 2));

    // Eight digits end in an opacity part: blend the colour onto white by that amount.
    if ($length === 8)
    {
        $opacity = ((int) hexdec(substr($digits, 6, 2))) / 255;
        $red     = (int) round(($red * $opacity) + (255 * (1 - $opacity)));
        $green   = (int) round(($green * $opacity) + (255 * (1 - $opacity)));
        $blue    = (int) round(($blue * $opacity) + (255 * (1 - $opacity)));
    }

    return [$red, $green, $blue];
}

/**
 * How bright a colour looks to the eye, from 0 (black) to 1 (white).
 *
 * @param  array{0: int, 1: int, 2: int} $rgb
 * @return float
 */
function g2ml_linkspageRelativeLuminance(array $rgb): float
{
    $linear = [];

    // Turn each of the three colour parts into its linear light value (the WCAG formula).
    foreach ([0, 1, 2] as $channelIndex)
    {
        $channel = ((int) $rgb[$channelIndex]) / 255;

        // The dark end of the scale is a straight division; the rest follows a power curve.
        if ($channel <= 0.03928)
        {
            $linear[$channelIndex] = $channel / 12.92;
        }
        else
        {
            $linear[$channelIndex] = (($channel + 0.055) / 1.055) ** 2.4;
        }
    }

    return (0.2126 * $linear[0]) + (0.7152 * $linear[1]) + (0.0722 * $linear[2]);
}

/**
 * The WCAG contrast ratio between two colours: 1 (identical) up to 21
 * (black on white). Normal text needs at least 4.5; large text needs 3.
 *
 * @param  array{0: int, 1: int, 2: int} $firstRgb
 * @param  array{0: int, 1: int, 2: int} $secondRgb
 * @return float
 */
function g2ml_linkspageContrastRatio(array $firstRgb, array $secondRgb): float
{
    $firstLuminance  = g2ml_linkspageRelativeLuminance($firstRgb);
    $secondLuminance = g2ml_linkspageRelativeLuminance($secondRgb);

    // Take the lighter and the darker of the two luminances, as the WCAG ratio needs.
    $lighter = max($firstLuminance, $secondLuminance);
    $darker  = min($firstLuminance, $secondLuminance);

    return ($lighter + 0.05) / ($darker + 0.05);
}

/**
 * Pick the text colour to draw on top of a background colour: white when
 * white reaches 4.5:1, otherwise black. Whichever colour a page owner picks,
 * one of the two always reaches at least 4.5:1, because the two ratios cross
 * at about 4.58:1.
 *
 * @param  string $hexBackground  A value that passed g2ml_linkspageValidateHexColour().
 * @return string  '#FFFFFF' or '#000000'.
 */
function g2ml_linkspageReadableTextColour(string $hexBackground): string
{
    $backgroundRgb = g2ml_linkspageHexToRgb($hexBackground);

    // White text is chosen when it reaches the AA contrast of 4.5 to 1 on this background.
    if (g2ml_linkspageContrastRatio([255, 255, 255], $backgroundRgb) >= 4.5)
    {
        return '#FFFFFF';
    }

    return '#000000';
}

// ============================================================================
// 🧹 Escaping / URL sanitisation (with DB-free fallbacks for unit tests)
// ============================================================================

/**
 * Escape a value for safe HTML output.
 *
 * Prefers the project's g2ml_sanitiseOutput() when loaded; otherwise falls
 * back to htmlspecialchars() so this file stays testable without the full
 * application bootstrap.
 *
 * @param  string|null $value
 * @return string
 */
function g2ml_linkspageEscape(?string $value): string
{
    if ($value === null)
    {
        return '';
    }

    // Use the shared output escaper when it is loaded.
    if (function_exists('g2ml_sanitiseOutput'))
    {
        return g2ml_sanitiseOutput($value);
    }

    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Validate a URL against the http/https scheme allowlist before it is ever
 * allowed to reach an href or src attribute.
 *
 * Prefers the project's g2ml_sanitiseURL() when loaded; otherwise falls back
 * to an equivalent filter_var()-based check so this file stays testable
 * without the full application bootstrap.
 *
 * @param  string|null $url
 * @return string|false  The sanitised URL, or false when absent/unsafe.
 */
function g2ml_linkspageSanitiseHref(?string $url): string|false
{
    if ($url === null)
    {
        return false;
    }

    // Remove blank characters from both ends.
    $trimmed = trim($url);

    // An empty value is no address.
    if ($trimmed === '')
    {
        return false;
    }

    // Use the shared address checker when it is loaded.
    if (function_exists('g2ml_sanitiseURL'))
    {
        return g2ml_sanitiseURL($trimmed);
    }

    // DB-free fallback (unit tests): mirrors g2ml_sanitiseURL()'s http/https
    // scheme allowlist in web/_functions/security.php.
    $sanitised = filter_var($trimmed, FILTER_SANITIZE_URL);

    // A value that is still not a valid address after cleaning is refused.
    if (filter_var($sanitised, FILTER_VALIDATE_URL) === false)
    {
        return false;
    }

    // Read the scheme (the part before the colon).
    $scheme = parse_url($sanitised, PHP_URL_SCHEME);

    // Only http and https addresses are accepted.
    if ($scheme === null || !in_array(strtolower($scheme), ['http', 'https'], true))
    {
        return false;
    }

    return $sanitised;
}

// ============================================================================
// 🖼️ Avatar / icon resolution
// ============================================================================

/**
 * Look up a translated string for the public page, with a plain-English
 * fallback. On a real page __() is loaded, but it hands back the key itself
 * when the translation row is missing from the database; that raw key is
 * never shown to a visitor here. Without __() (the unit tests) the fallback
 * is used too.
 *
 * @param  string $key       The translation key.
 * @param  string $fallback  English text used when there is no translation.
 * @return string
 */
function g2ml_linkspageTranslate(string $key, string $fallback): string
{
    if (!function_exists('__'))
    {
        return $fallback;
    }

    // Ask the translation function for the text.
    $translated = __($key);

    // An empty answer, or the key echoed back, means there is no translation: use the fallback.
    if ($translated === '' || $translated === $key)
    {
        return $fallback;
    }

    return $translated;
}

/**
 * The first letter or digit of a page's name, in capitals, for the default
 * avatar. Empty when the name has no usable first character.
 *
 * @param  string $displayName  The page's raw (unescaped) title.
 * @return string  One character, or ''.
 */
function g2ml_linkspageAvatarInitial(string $displayName): string
{
    if (preg_match('/^\s*([\p{L}\p{N}])/u', $displayName, $matches) !== 1)
    {
        return '';
    }

    // Some letters grow when capitalised (the German ß becomes SS), so the
    // result is cut back to one character afterwards.
    return mb_substr(mb_strtoupper($matches[1], 'UTF-8'), 0, 1, 'UTF-8');
}

/**
 * The default avatar for a page that has not set one: a SQUARE picture with
 * the first letter of the page's name in white on dark grey, or a plain
 * head-and-shoulders shape when the name has no usable first letter.
 *
 * It is drawn as a small inline SVG and returned as a data: address, so
 * nothing is fetched and no file has to exist. Each template's CSS decides
 * whether the square is cropped round. White on #495057 is 8.18:1.
 *
 * It is a decorative placeholder, so the page gives it an empty alt text (see
 * g2ml_linkspageAvatarAlt()).
 *
 * @param  string $displayName  The page's raw (unescaped) title; may be ''.
 * @return string  A data: URI for an <img src>.
 */
function g2ml_linkspageDefaultAvatarSrc(string $displayName = ''): string
{
    $initial = g2ml_linkspageAvatarInitial($displayName);

    // With a usable first letter or digit draw that; otherwise draw a plain person shape.
    if ($initial !== '')
    {
        $glyph = '<text x="48" y="48" dy=".35em" text-anchor="middle" '
            . 'font-family="Arial, Helvetica, sans-serif" font-size="44" font-weight="700" fill="#FFFFFF">'
            . htmlspecialchars($initial, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</text>';
    }
    else
    {
        $glyph = '<circle cx="48" cy="36" r="16" fill="#FFFFFF"/>'
            . '<path d="M16 84a32 28 0 0 1 64 0z" fill="#FFFFFF"/>';
    }

    // Put the drawing on a 96 by 96 grey square and wrap it as one SVG image.
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96" width="96" height="96">'
        . '<rect width="96" height="96" fill="#495057"/>'
        . $glyph
        . '</svg>';

    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}

/**
 * The page's own avatar address after the http/https check, or false when the
 * page has none or the stored value is unsafe.
 *
 * @param  string|null $avatarPath
 * @return string|false
 */
function g2ml_linkspageCustomAvatarURL(?string $avatarPath): string|false
{
    if ($avatarPath === null || trim($avatarPath) === '')
    {
        return false;
    }

    // Clean the address like any other link address.
    $sanitised = g2ml_linkspageSanitiseHref($avatarPath);

    // No usable address came back.
    if ($sanitised === false || $sanitised === '')
    {
        return false;
    }

    return $sanitised;
}

/**
 * Resolve the avatar `src` value for the {{avatar}} placeholder.
 *
 * NOTE: every system template already wraps this value in its OWN <img> tag
 * (e.g. `<img class="lp-avatar" src="{{avatar}}" alt="{{avatarAlt}}">` — see
 * web/_sql/seeds/004_linkspage_templates.sql), so this returns the bare,
 * scheme-validated URL string, not a full <img> element.
 *
 * @param  string|null $avatarPath
 * @param  string      $displayName  The page's raw title, used for the default avatar's letter.
 * @return string  A scheme-validated URL, or the built-in default avatar.
 */
function g2ml_linkspageResolveAvatarSrc(?string $avatarPath, string $displayName = ''): string
{
    $customURL = g2ml_linkspageCustomAvatarURL($avatarPath);

    // No custom picture: use the generated default one.
    if ($customURL === false)
    {
        return g2ml_linkspageDefaultAvatarSrc($displayName);
    }

    return $customURL;
}

/**
 * The alt text for the {{avatarAlt}} placeholder.
 *
 * The default avatar is only decoration, so its alt text is empty and a screen
 * reader skips it. A real uploaded picture is content, so it gets a short
 * description. That description is not the page's name, because the name is
 * already read out as the page heading right beside it.
 *
 * @param  string|null $avatarPath
 * @return string  Plain text (not yet escaped).
 */
function g2ml_linkspageAvatarAlt(?string $avatarPath): string
{
    if (g2ml_linkspageCustomAvatarURL($avatarPath) === false)
    {
        return '';
    }

    return g2ml_linkspageTranslate('linkspage.avatar_alt', 'Profile picture');
}

/**
 * The default link icon: an inline chain-link drawing, used whenever an item
 * has no itemIcon/faviconCacheURL, or the stored value fails scheme validation.
 *
 * It is inline SVG, not an <img>, on purpose. A picture loaded through <img>
 * cannot read the link's text colour, so `currentColor` fell back to black and
 * the icon vanished on dark or coloured links. Inline, it takes the link's
 * text colour, so it always has the same contrast as the link's own text.
 *
 * Deliberately NEVER fetched over the network (see the file header's SSRF
 * note) — this is a fixed, static drawing baked into the renderer itself.
 *
 * @return string
 */
function g2ml_linkspageDefaultItemIconHTML(): string
{
    return '<svg class="lp-link-icon" viewBox="0 0 24 24" width="20" height="20" fill="none" '
        . 'stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" '
        . 'aria-hidden="true" focusable="false">'
        . '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/>'
        . '<path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>'
        . '</svg>';
}

/**
 * Render one item's icon, preferring itemIcon over faviconCacheURL, falling
 * back to the built-in default icon (inline SVG) when neither is present/safe.
 *
 * Favicons are NEVER fetched here (see file header) — only already-stored
 * values are consumed.
 *
 * @param  array $item
 * @return string  Safe <img> or <svg> HTML (always non-empty).
 */
function g2ml_linkspageRenderItemIcon(array $item): string
{
    $iconCandidate = null;

    // Prefer the link's own icon; failing that, the cached favicon of its destination. Each must be text with something other than blank characters in it.
    if (isset($item['itemIcon']) && is_string($item['itemIcon']) && trim($item['itemIcon']) !== '')
    {
        $iconCandidate = trim($item['itemIcon']);
    }
    elseif (isset($item['faviconCacheURL']) && is_string($item['faviconCacheURL']) && trim($item['faviconCacheURL']) !== '')
    {
        $iconCandidate = trim($item['faviconCacheURL']);
    }

    // The icon address stays null unless a safe one is found.
    $iconSrc = null;

    // Clean the candidate address like any other link address.
    if ($iconCandidate !== null)
    {
        $sanitisedIcon = g2ml_linkspageSanitiseHref($iconCandidate);

        // Keep it only when the check returned something.
        if ($sanitisedIcon !== false && $sanitisedIcon !== '')
        {
            $iconSrc = $sanitisedIcon;
        }
    }

    // No safe icon: draw the default one.
    if ($iconSrc === null)
    {
        return g2ml_linkspageDefaultItemIconHTML();
    }

    return '<img class="lp-link-icon" src="' . g2ml_linkspageEscape($iconSrc) . '" alt="" aria-hidden="true" loading="lazy" width="20" height="20">';
}

// ============================================================================
// 🔗 Item / social rendering ({{links}} and {{social}})
// ============================================================================

/**
 * Render one LinksPage item as a safe <a> element, or '' when its destination
 * URL fails the http/https scheme allowlist (the item is OMITTED entirely —
 * never rendered with a stripped/blank href).
 *
 * @param  array $item  A row from tblLinksPageItems (itemTitle, itemURL,
 *                       itemDescription, itemIcon, faviconCacheURL, requiresAgeGate).
 * @return string
 */
function g2ml_linkspageRenderItem(array $item): string
{
    $rawURL = null;

    // The destination address counts only when it is text.
    if (isset($item['itemURL']) && is_string($item['itemURL']))
    {
        $rawURL = $item['itemURL'];
    }

    // Clean the address; false means it is unsafe.
    $href = g2ml_linkspageSanitiseHref($rawURL);

    if ($href === false)
    {
        // Unsafe/unparseable destination (e.g. javascript:, data:, malformed) —
        // never render a dangerous or dead link.
        return '';
    }

    // The title stays null unless it is text.
    $rawTitle = null;

    // Use the title only when it is text.
    if (isset($item['itemTitle']) && is_string($item['itemTitle']))
    {
        $rawTitle = $item['itemTitle'];
    }

    // Escape the title for HTML; a missing title becomes empty text.
    $escapedTitle = g2ml_linkspageEscape($rawTitle);

    // The description is shown only when it is text with something other than blank characters in it.
    $descriptionHTML = '';

    // Wrap the escaped description in its own span, with a space before it.
    if (isset($item['itemDescription']) && is_string($item['itemDescription']) && trim($item['itemDescription']) !== '')
    {
        $descriptionHTML = ' <span class="lp-link-desc">' . g2ml_linkspageEscape($item['itemDescription']) . '</span>';
    }

    // Work out the icon: the link's own, the cached favicon or the default.
    $iconHTML = g2ml_linkspageRenderItemIcon($item);

    // 🔞 C.5 (age verification, #50) is enforced at the PAGE level, BEFORE
    // this renderer is ever invoked — see linkspage_resolver.php's
    // g2ml_linkspageHasAgeGatedItems() and public_html/index.php's Step 8.5.
    // By the time g2ml_renderLinksPage() (and therefore this function) runs,
    // either the page had no gated items at all, or the visitor already
    // carries a valid signed g2ml_agegate cookie — so it is safe to render
    // this item's real href here. The data-age-gate attribute below is
    // therefore purely a COSMETIC post-confirmation hook (e.g. an optional
    // "18+" badge via CSS) — it carries no security meaning of its own.
    $ageGateAttribute = '';

    // A flagged link gets a data attribute; it has no security meaning.
    if (isset($item['requiresAgeGate']) && (int) $item['requiresAgeGate'] === 1)
    {
        $ageGateAttribute = ' data-age-gate="1"';
    }

    // The title and description sit together inside one .lp-link-text box, so
    // the icon can stand beside them and the two lines stack on top of each
    // other. The plain space between them is invisible on screen but stops a
    // screen reader running the two words together ("portfolioPhotos").
    return '<a class="lp-link-item" href="' . g2ml_linkspageEscape($href) . '" target="_blank" rel="noopener noreferrer nofollow"' . $ageGateAttribute . '>'
        . $iconHTML
        . '<span class="lp-link-text">'
        . '<span class="lp-link-title">' . $escapedTitle . '</span>'
        . $descriptionHTML
        . '</span>'
        . '</a>';
}

/**
 * Render the full {{links}} fragment from a list of item rows.
 *
 * @param  array $items  Rows from tblLinksPageItems, already filtered to
 *                        isActive = 1 and ordered by sortOrder (see
 *                        g2ml_resolveLinksPage()).
 * @return string
 */
function g2ml_linkspageRenderItems(array $items): string
{
    $html = '';

    // Add each link's markup in turn.
    foreach ($items as $item)
    {
        if (!is_array($item))
        {
            continue;
        }

        // Append this link's markup.
        $html = $html . g2ml_linkspageRenderItem($item);
    }

    return $html;
}

/**
 * The allowlisted social networks and their accessible labels. Any key in
 * socialLinks JSON that is NOT in this list is silently ignored, regardless
 * of its value — this is a closed allowlist, not a denylist.
 *
 * @return array<string, string>
 */
function g2ml_linkspageAllowedSocialNetworks(): array
{
    return [
        'twitter'   => 'X / Twitter',
        'x'         => 'X / Twitter',
        'instagram' => 'Instagram',
        'facebook'  => 'Facebook',
        'linkedin'  => 'LinkedIn',
        'youtube'   => 'YouTube',
        'tiktok'    => 'TikTok',
        'github'    => 'GitHub',
        'website'   => 'Website',
        'email'     => 'Email',
    ];
}

/**
 * Render the full {{social}} fragment from the page's socialLinks JSON.
 *
 * Renders nothing at all when showSocialIcons is false. Each network key is
 * checked against a closed allowlist (g2ml_linkspageAllowedSocialNetworks())
 * and each URL is scheme-validated — an unrecognised network key, or a URL
 * that fails validation, is skipped rather than rendered.
 *
 * @param  string|null $socialLinksJSON  The raw socialLinks JSON column value.
 * @param  bool        $showSocialIcons
 * @return string
 */
function g2ml_linkspageRenderSocial(?string $socialLinksJSON, bool $showSocialIcons): string
{
    if ($showSocialIcons === false)
    {
        return '';
    }

    // No stored social links, or only blank characters: nothing to show.
    if ($socialLinksJSON === null || trim($socialLinksJSON) === '')
    {
        return '';
    }

    // The stored social links are a JSON object of network name to address.
    $decoded = json_decode($socialLinksJSON, true);

    // Anything that does not decode to a list of values shows nothing.
    if (!is_array($decoded))
    {
        return '';
    }

    // The accepted networks, and the markup built up so far.
    $allowedNetworks = g2ml_linkspageAllowedSocialNetworks();
    $iconsHTML       = '';

    // Go through each stored network and address.
    foreach ($decoded as $network => $url)
    {
        if (!is_string($network) || !is_string($url))
        {
            continue;
        }

        // Ignore capitals, and blanks at either end, in the network name.
        $networkKey = strtolower(trim($network));

        // A network we do not offer is skipped.
        if (!isset($allowedNetworks[$networkKey]))
        {
            continue;
        }

        // Clean the address.
        $sanitisedURL = g2ml_linkspageSanitiseHref($url);

        // An unsafe or empty address is skipped.
        if ($sanitisedURL === false || $sanitisedURL === '')
        {
            continue;
        }

        // The visible name for this network.
        $label = $allowedNetworks[$networkKey];

        // Add one escaped icon link to the markup.
        $iconsHTML = $iconsHTML
            . '<a class="lp-social-icon lp-social-' . g2ml_linkspageEscape($networkKey) . '" href="'
            . g2ml_linkspageEscape($sanitisedURL) . '" target="_blank" rel="noopener noreferrer nofollow" aria-label="'
            . g2ml_linkspageEscape($label) . '">'
            . g2ml_linkspageEscape($label)
            . '</a>';
    }

    return $iconsHTML;
}

// ============================================================================
// 🧩 Template placeholder substitution
// ============================================================================

/**
 * Substitute the system placeholder markers into a template's HTML or CSS.
 *
 * A single-pass strtr() replacement — every value in $data is expected to
 * ALREADY be safe for the context it will land in (escaped HTML text/attribute
 * values, or hex/CSS-safe validated colour and font values). This function
 * performs NO escaping itself; see g2ml_renderLinksPage() for how each value
 * is prepared before being passed in here.
 *
 * {{avatarAlt}} is the avatar picture's alt text (empty for the decorative
 * default avatar). {{themeText}} is black or white, whichever reads better on
 * the {{theme}} colour (see g2ml_linkspageReadableTextColour()).
 *
 * @param  string $templateSource  The SYSTEM templateHTML or templateCSS.
 * @param  array  $data            Map with keys: avatar, avatarAlt, name, bio,
 *                                  links, social, theme, themeText, background.
 * @return string
 */
function g2ml_linkspageApplyTemplate(string $templateSource, array $data): string
{
    // Each placeholder gets its value from the data, or empty text when the data has none or it is null.
    if (isset($data['avatar'])) // The data has a value for this placeholder.
    {
        $avatarValue = $data['avatar']; // Use it.
    }
    else // No value, or it is null.
    {
        $avatarValue = ''; // Use the default.
    }

    if (isset($data['avatarAlt'])) // The data has a value for this placeholder.
    {
        $avatarAltValue = $data['avatarAlt']; // Use it.
    }
    else // No value, or it is null.
    {
        $avatarAltValue = ''; // Use the default.
    }

    if (isset($data['name'])) // The data has a value for this placeholder.
    {
        $nameValue = $data['name']; // Use it.
    }
    else // No value, or it is null.
    {
        $nameValue = ''; // Use the default.
    }

    if (isset($data['bio'])) // The data has a value for this placeholder.
    {
        $bioValue = $data['bio']; // Use it.
    }
    else // No value, or it is null.
    {
        $bioValue = ''; // Use the default.
    }

    if (isset($data['links'])) // The data has a value for this placeholder.
    {
        $linksValue = $data['links']; // Use it.
    }
    else // No value, or it is null.
    {
        $linksValue = ''; // Use the default.
    }

    if (isset($data['social'])) // The data has a value for this placeholder.
    {
        $socialValue = $data['social']; // Use it.
    }
    else // No value, or it is null.
    {
        $socialValue = ''; // Use the default.
    }

    if (isset($data['theme'])) // The data has a value for this placeholder.
    {
        $themeValue = $data['theme']; // Use it.
    }
    else // No value, or it is null.
    {
        $themeValue = ''; // Use the default.
    }

    if (isset($data['themeText'])) // The data has a value for this placeholder.
    {
        $themeTextValue = $data['themeText']; // Use it.
    }
    else // No value, or it is null.
    {
        $themeTextValue = ''; // Use the default.
    }

    if (isset($data['background'])) // The data has a value for this placeholder.
    {
        $backgroundValue = $data['background']; // Use it.
    }
    else // No value, or it is null.
    {
        $backgroundValue = ''; // Use the default.
    }

    // The placeholders and the text that replaces each of them.
    $replacements = [
        '{{avatar}}'     => $avatarValue,
        '{{avatarAlt}}'  => $avatarAltValue,
        '{{name}}'       => $nameValue,
        '{{bio}}'        => $bioValue,
        '{{links}}'      => $linksValue,
        '{{social}}'     => $socialValue,
        '{{theme}}'      => $themeValue,
        '{{themeText}}'  => $themeTextValue,
        '{{background}}' => $backgroundValue,
    ];

    return strtr($templateSource, $replacements);
}

// ============================================================================
// 📄 Full document assembly
// ============================================================================

/**
 * The layout rules every system template shares, printed before the
 * template's own CSS so a template can still override any of them.
 *
 * They live here, in one place, because they are the same for all five
 * templates and they make the markup this file prints (the link boxes, the
 * social row, the footer) lay out properly whichever template is used. The
 * templates add the colours, shapes and spacing on top.
 *
 * No colours are set here, because the right colour depends on what the
 * template draws behind the text.
 *
 * @return string
 */
function g2ml_linkspageBaseCSS(): string
{
    $rules = [
        // A long word with no spaces breaks onto the next line instead of pushing the page wider than the screen.
        '.lp-container { overflow-wrap: anywhere; }',
        // Each link: icon on the left, title and description stacked in the box beside it.
        '.lp-link-item { display: flex; align-items: center; column-gap: 0.75rem; }',
        '.lp-link-icon { flex: none; width: 1.25rem; height: 1.25rem; object-fit: contain; }',
        '.lp-link-text { flex: 1 1 auto; min-width: 0; }',
        '.lp-link-title { display: block; }',
        '.lp-link-desc { display: block; margin-top: 0.125rem; font-size: 0.875rem; font-weight: 400; }',
        // Social links sit in a row that wraps, with space between them; no row at all when there are none.
        '.lp-social { display: flex; flex-wrap: wrap; justify-content: center; column-gap: 1.25rem; row-gap: 0.25rem; margin-top: 1.5rem; }',
        '.lp-social:empty { display: none; }',
        '.lp-social-icon { display: inline-block; padding: 0.5rem 0.25rem; }',
        '.lp-footer { margin-top: 2rem; font-size: 0.875rem; text-align: center; }',
        '.lp-branding { display: inline-block; padding: 0.5rem 0.25rem; }',
    ];

    return implode("\n", $rules);
}

/**
 * Wrap the rendered body and resolved CSS into a complete, self-contained
 * HTML document. No scripts at all and no external stylesheets: the layout
 * rules from g2ml_linkspageBaseCSS() and the template's own CSS are inline.
 *
 * @param  string $escapedTitle        Already-escaped page title (may be '').
 * @param  string $escapedDescription  Already-escaped, NON-<br>-converted description (may be '').
 * @param  string $templateCSS         The resolved (placeholder-substituted) SYSTEM templateCSS.
 * @param  string $customFontCSS       An additional, already-validated font-family rule, or ''.
 * @param  string $bodyHTML            The resolved (placeholder-substituted) SYSTEM templateHTML.
 * @return string
 */
function g2ml_linkspageBuildDocument(string $escapedTitle, string $escapedDescription, string $templateCSS, string $customFontCSS, string $bodyHTML): string
{
    $siteName = 'Lnks.Page';

    // Read the site name from the settings when the settings function is loaded.
    if (function_exists('getSetting'))
    {
        $configuredSiteName = getSetting('site.name', null);

        // Use the setting only when it is text with something other than blank characters in it.
        if (is_string($configuredSiteName) && trim($configuredSiteName) !== '')
        {
            $siteName = $configuredSiteName;
        }
    }

    // The title tag shows the page's title, or the site name when the page has none.
    $titleTag = $escapedTitle;

    // An empty title falls back to the escaped site name.
    if ($titleTag === '')
    {
        $titleTag = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');
    }

    // Start the document: the head with its character set, viewport, robots and title tags.
    $html  = '<!DOCTYPE html>' . "\n";
    $html .= '<html lang="en">' . "\n";
    $html .= '<head>' . "\n";
    $html .= '    <meta charset="UTF-8">' . "\n";
    $html .= '    <meta name="viewport" content="width=device-width, initial-scale=1.0">' . "\n";
    $html .= '    <meta name="robots" content="index, follow">' . "\n";
    $html .= '    <title>' . $titleTag . '</title>' . "\n";

    // A description adds the two description tags.
    if ($escapedDescription !== '')
    {
        $html .= '    <meta name="description" content="' . $escapedDescription . '">' . "\n";
        $html .= '    <meta property="og:description" content="' . $escapedDescription . '">' . "\n";
    }

    // Add the social-sharing tags, the icon link and the opening of the style block with the base CSS and the template CSS.
    $html .= '    <meta property="og:type" content="profile">' . "\n";
    $html .= '    <meta property="og:title" content="' . $titleTag . '">' . "\n";
    $html .= '    <link rel="icon" type="image/x-icon" href="/favicon.ico">' . "\n";
    $html .= '    <style>' . "\n";
    $html .= g2ml_linkspageBaseCSS() . "\n";
    $html .= $templateCSS . "\n";

    // The owner's font CSS goes in only when there is some.
    if ($customFontCSS !== '')
    {
        $html .= $customFontCSS . "\n";
    }

    // Last, so it wins: reduced motion and forced colours only; the owner's colours stay (D-080).
    $html .= g2ml_deviceOwnerPageCSS() . "\n"; // The device's two requests.

    // Close the style block and the head, then add the body and close the document.
    $html .= '    </style>' . "\n";
    $html .= '</head>' . "\n";
    $html .= '<body>' . "\n";
    $html .= $bodyHTML . "\n";
    $html .= '</body>' . "\n";
    $html .= '</html>';

    return $html;
}

// ============================================================================
// 🧨 Custom-HTML render path (Component C.6, #49)
// ============================================================================

/**
 * Does this resolved page model carry PERMITTED custom HTML that should render
 * INSTEAD OF the system template?
 *
 * True ONLY when the page model contains a non-empty customHTML string AND the
 * sanitiser (g2ml_sanitiseUserHTML) is actually loaded. The resolver only ever
 * places customHTML in the model when the operator kill-switch is on AND the
 * org's tier permits it (see linkspage_resolver.php's gated fetch), so the
 * presence of a non-empty customHTML here is the single, auditable signal that
 * the custom path is authorised. If the sanitiser is somehow not loaded, this
 * returns false and the caller falls back to the safe system-template render.
 *
 * The PUBLIC entry point (web/Lnks.page/public_html/index.php) uses this to
 * decide whether to emit the strict `script-src 'none'` CSP
 * (g2ml_linkspageCustomHtmlCSP()) before echoing the page.
 *
 * @param  array $pageModel
 * @return bool
 */
function g2ml_linkspageModelUsesCustomHTML(array $pageModel): bool
{
    if (!function_exists('g2ml_sanitiseUserHTML'))
    {
        return false;
    }

    // The page entry of the model; an empty list when it is missing or null.
    if (isset($pageModel['page'])) // The model has a page entry.
    {
        $page = $pageModel['page']; // Use it.
    }
    else // No page entry, or it is null.
    {
        $page = []; // Use the default.
    }

    // A page entry that is not a list of values cannot carry custom HTML.
    if (!is_array($page))
    {
        return false;
    }

    // No custom HTML, or it is not text: the ordinary path is used.
    if (!isset($page['customHTML']) || !is_string($page['customHTML']))
    {
        return false;
    }

    // Custom HTML that is only blank characters counts as none.
    if (trim($page['customHTML']) === '')
    {
        return false;
    }

    return true;
}

/**
 * The few layout rules put in front of an owner's custom CSS, so the owner's
 * rules can still replace them.
 *
 * A long word with no spaces breaks onto the next line, and a picture never
 * grows wider than the screen. `:where()` gives the picture rule no weight of
 * its own, so any rule the owner writes for pictures wins.
 *
 * @return string
 */
function g2ml_linkspageCustomBaseCSS(): string
{
    return '.g2ml-lp-custom { overflow-wrap: anywhere; }' . "\n"
        . ':where(.g2ml-lp-custom) img { max-width: 100%; height: auto; }';
}

/**
 * Build a complete, self-contained HTML document from an owner's PERMITTED
 * custom HTML/CSS.
 *
 * 🔒 The stored customHTML/customCSS were already sanitised on INPUT
 * (web/_functions/linkspage_manage.php's save path). This function
 * RE-SANITISES both on OUTPUT — belt and braces — via g2ml_sanitiseUserHTML()
 * / g2ml_sanitiseUserCSS(), so a value is never trusted merely because it is
 * already in the database. The document ships NO scripts of any kind; the
 * public entry point additionally serves it under a strict `script-src 'none'`
 * CSP (g2ml_linkspageCustomHtmlCSP()).
 *
 * The custom CSS is injected into a single <style> block and the custom HTML
 * body is wrapped in a `.g2ml-lp-custom` <main> container (a <div> if the
 * owner's own HTML already has a <main>). Because this is a
 * STANDALONE document (the custom HTML replaces the whole page, not part of a
 * shared one), the CSS is inherently page-scoped — it cannot affect any other
 * Go2My.Link page.
 *
 * @param  array $page  The page row (must include a non-empty customHTML; may
 *                       include customCSS, pageTitle, pageDescription).
 * @return string  A complete HTML document.
 */
function g2ml_linkspageBuildCustomDocument(array $page): string
{
    $customHTMLRaw = '';

    // Use the stored custom HTML only when it is text.
    if (isset($page['customHTML']) && is_string($page['customHTML']))
    {
        $customHTMLRaw = $page['customHTML'];
    }

    // The stored custom CSS, empty unless it is text.
    $customCSSRaw = '';

    // Use the stored custom CSS only when it is text.
    if (isset($page['customCSS']) && is_string($page['customCSS']))
    {
        $customCSSRaw = $page['customCSS'];
    }

    // 🔒 Re-sanitise on OUTPUT (defence in depth) — never trust the stored value.
    if (function_exists('g2ml_sanitiseUserHTML'))
    {
        $safeHTML = g2ml_sanitiseUserHTML($customHTMLRaw);
    }
    else
    {
        // Fail safe: with no sanitiser available, emit escaped text only.
        $safeHTML = htmlspecialchars(strip_tags($customHTMLRaw), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    // Clean the custom CSS when the CSS cleaner is loaded; otherwise no custom CSS is used.
    if (function_exists('g2ml_sanitiseUserCSS'))
    {
        $safeCSS = g2ml_sanitiseUserCSS($customCSSRaw);
    }
    else
    {
        $safeCSS = '';
    }

    // The page title stays null unless it is text.
    $pageTitleRaw = null;

    // Use the title only when it is text.
    if (isset($page['pageTitle']) && is_string($page['pageTitle']))
    {
        $pageTitleRaw = $page['pageTitle'];
    }

    // The page description stays null unless it is text.
    $pageDescriptionRaw = null;

    // Use the description only when it is text.
    if (isset($page['pageDescription']) && is_string($page['pageDescription']))
    {
        $pageDescriptionRaw = $page['pageDescription'];
    }

    // Escape the title and the description for HTML.
    $escapedTitle       = g2ml_linkspageEscape($pageTitleRaw);
    $escapedDescription = g2ml_linkspageEscape($pageDescriptionRaw);

    // The site name starts as the default and is replaced by the setting when that holds real text.
    $siteName = 'Lnks.Page';

    // Read the site name setting when the settings function is loaded.
    if (function_exists('getSetting'))
    {
        $configuredSiteName = getSetting('site.name', null);

        // Use it only when it is text with something other than blank characters in it.
        if (is_string($configuredSiteName) && trim($configuredSiteName) !== '')
        {
            $siteName = $configuredSiteName;
        }
    }

    // The title tag shows the page's title, or the site name when the page has none.
    $titleTag = $escapedTitle;

    // An empty title falls back to the escaped site name.
    if ($titleTag === '')
    {
        $titleTag = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');
    }

    // The wrapper is the page's one <main> landmark. The sanitiser allows an
    // owner to write their own <main>, and a page must not have two, so the
    // wrapper becomes a plain <div> when the owner already supplied one.
    $wrapperTag = 'main';

    // Use a plain div when the owner's HTML already holds a main element.
    if (preg_match('/<main[\s>\/]/i', $safeHTML) === 1)
    {
        $wrapperTag = 'div';
    }

    // Start the document: the head with its character set, viewport, robots and title tags.
    $html  = '<!DOCTYPE html>' . "\n";
    $html .= '<html lang="en">' . "\n";
    $html .= '<head>' . "\n";
    $html .= '    <meta charset="UTF-8">' . "\n";
    $html .= '    <meta name="viewport" content="width=device-width, initial-scale=1.0">' . "\n";
    $html .= '    <meta name="robots" content="index, follow">' . "\n";
    $html .= '    <title>' . $titleTag . '</title>' . "\n";

    // A description adds the two description tags.
    if ($escapedDescription !== '')
    {
        $html .= '    <meta name="description" content="' . $escapedDescription . '">' . "\n";
        $html .= '    <meta property="og:description" content="' . $escapedDescription . '">' . "\n";
    }

    // Add the social-sharing tags, the icon link and the opening of the style block with the base CSS for custom pages.
    $html .= '    <meta property="og:type" content="profile">' . "\n";
    $html .= '    <meta property="og:title" content="' . $titleTag . '">' . "\n";
    $html .= '    <link rel="icon" type="image/x-icon" href="/favicon.ico">' . "\n";
    $html .= '    <style>' . "\n";
    $html .= g2ml_linkspageCustomBaseCSS() . "\n";

    // The cleaned custom CSS goes in only when there is some.
    if ($safeCSS !== '')
    {
        $html .= $safeCSS . "\n";
    }

    // Last, so it wins: reduced motion and forced colours only; the owner's colours stay (D-080).
    $html .= g2ml_deviceOwnerPageCSS() . "\n"; // The device's two requests.

    // Close the style block and the head, then open the wrapper, add the cleaned HTML and close the document.
    $html .= '    </style>' . "\n";
    $html .= '</head>' . "\n";
    $html .= '<body>' . "\n";
    $html .= '<' . $wrapperTag . ' class="g2ml-lp-custom">' . "\n";
    $html .= $safeHTML . "\n";
    $html .= '</' . $wrapperTag . '>' . "\n";
    $html .= '</body>' . "\n";
    $html .= '</html>';

    return $html;
}

// ============================================================================
// 🚀 Top-level render entry point
// ============================================================================

/**
 * Render a resolved LinksPage model into a complete, self-contained HTML
 * document.
 *
 * 🔒 Component C.6 (#49): if the model carries PERMITTED custom HTML (see
 * g2ml_linkspageModelUsesCustomHTML() — the resolver only ever populates it
 * when the kill-switch is on AND the org's tier permits it), that custom HTML
 * is rendered (re-sanitised on output) INSTEAD OF the system template.
 * Otherwise the existing, unchanged system-template path (C.1) runs.
 *
 * @param  array $pageModel  The structure returned by g2ml_resolveLinksPage():
 *                            ['page' => array, 'template' => array, 'items' => array].
 * @return string
 */
function g2ml_renderLinksPage(array $pageModel): string
{
    // 🧨 Custom-HTML path (Component C.6, #49) — only when authorised (the
    // resolver gate) and the sanitiser is loaded.
    if (g2ml_linkspageModelUsesCustomHTML($pageModel))
    {
        // The page entry of the model; an empty list when it is missing or null.
        if (isset($pageModel['page'])) // The model has a page entry.
        {
            $customPage = $pageModel['page']; // Use it.
        }
        else // No page entry, or it is null.
        {
            $customPage = []; // Use the default.
        }

        // Only a list of values can be built into a custom page.
        if (is_array($customPage))
        {
            return g2ml_linkspageBuildCustomDocument($customPage);
        }
    }

    // The page entry of the model; an empty list when it is missing or null.
    if (isset($pageModel['page'])) // The model has a page entry.
    {
        $page = $pageModel['page']; // Use it.
    }
    else // No page entry, or it is null.
    {
        $page = []; // Use the default.
    }

    // The template entry of the model; an empty list when it is missing or null.
    if (isset($pageModel['template'])) // The model has a template entry.
    {
        $template = $pageModel['template']; // Use it.
    }
    else // No template entry, or it is null.
    {
        $template = []; // Use the default.
    }

    // The links of the model; an empty list when they are missing or null.
    if (isset($pageModel['items'])) // The model has links.
    {
        $items = $pageModel['items']; // Use it.
    }
    else // No links entry, or it is null.
    {
        $items = []; // Use the default.
    }

    // The page title stays null unless it is text.
    $pageTitleRaw = null;

    // Use the title only when it is text.
    if (isset($page['pageTitle']) && is_string($page['pageTitle']))
    {
        $pageTitleRaw = $page['pageTitle'];
    }

    // The page description stays null unless it is text.
    $pageDescriptionRaw = null;

    // Use the description only when it is text.
    if (isset($page['pageDescription']) && is_string($page['pageDescription']))
    {
        $pageDescriptionRaw = $page['pageDescription'];
    }

    // Escape the title and the description for HTML; the description's line breaks become break tags in the body.
    $escapedName        = g2ml_linkspageEscape($pageTitleRaw);
    $escapedDescription = g2ml_linkspageEscape($pageDescriptionRaw);
    $bioForBody         = nl2br($escapedDescription);

    // The avatar path stays null unless it is text.
    $avatarPathRaw = null;

    // Use the avatar path only when it is text.
    if (isset($page['avatarPath']) && is_string($page['avatarPath']))
    {
        $avatarPathRaw = $page['avatarPath'];
    }

    // Work out the picture and its alternative text, both escaped for HTML.
    $avatarSrc = g2ml_linkspageEscape(g2ml_linkspageResolveAvatarSrc($avatarPathRaw, (string) $pageTitleRaw));
    $avatarAlt = g2ml_linkspageEscape(g2ml_linkspageAvatarAlt($avatarPathRaw));

    // The theme colour stays null unless it is text.
    $themeColourRaw = null;

    // Use it only when it is text.
    if (isset($page['themeColour']) && is_string($page['themeColour']))
    {
        $themeColourRaw = $page['themeColour'];
    }

    // Check the colour.
    $themeColour = g2ml_linkspageValidateHexColour($themeColourRaw);

    // An invalid colour is replaced by the default.
    if ($themeColour === false)
    {
        $themeColour = g2ml_linkspageDefaultThemeColour();
    }

    // The background colour stays null unless it is text.
    $backgroundColourRaw = null;

    // Use it only when it is text.
    if (isset($page['backgroundColour']) && is_string($page['backgroundColour']))
    {
        $backgroundColourRaw = $page['backgroundColour'];
    }

    // Check the colour.
    $backgroundColour = g2ml_linkspageValidateHexColour($backgroundColourRaw);

    // An invalid colour is replaced by the default.
    if ($backgroundColour === false)
    {
        $backgroundColour = g2ml_linkspageDefaultBackgroundColour();
    }

    // The font family stays null unless it is text.
    $fontFamilyRaw = null;

    // Use it only when it is text.
    if (isset($page['fontFamily']) && is_string($page['fontFamily']))
    {
        $fontFamilyRaw = $page['fontFamily'];
    }

    // Check the font family; false means it is invalid or absent.
    $fontFamily = g2ml_linkspageValidateFontFamily($fontFamilyRaw);

    // Social icons stay off unless the page's setting is 1.
    $showSocialIcons = false;

    // The setting is 1: show them.
    if (isset($page['showSocialIcons']) && (int) $page['showSocialIcons'] === 1)
    {
        $showSocialIcons = true;
    }

    // The stored social links stay null unless they are text.
    $socialLinksRaw = null;

    // Use them only when they are text.
    if (isset($page['socialLinks']) && is_string($page['socialLinks']))
    {
        $socialLinksRaw = $page['socialLinks'];
    }

    // Build the HTML for the links and for the social icons.
    $linksHTML  = g2ml_linkspageRenderItems($items);
    $socialHTML = g2ml_linkspageRenderSocial($socialLinksRaw, $showSocialIcons);

    // The values the template placeholders are filled with.
    $templateData = [
        'avatar'     => $avatarSrc,
        'avatarAlt'  => $avatarAlt,
        'name'       => $escapedName,
        'bio'        => $bioForBody,
        'links'      => $linksHTML,
        'social'     => $socialHTML,
        'theme'      => $themeColour,
        'themeText'  => g2ml_linkspageReadableTextColour($themeColour),
        'background' => $backgroundColour,
    ];

    // The template's HTML source, empty unless it is text.
    $templateHTML = '';

    // Use it only when it is text.
    if (isset($template['templateHTML']) && is_string($template['templateHTML']))
    {
        $templateHTML = $template['templateHTML'];
    }

    // The template's CSS source, empty unless it is text.
    $templateCSSRaw = '';

    // Use it only when it is text.
    if (isset($template['templateCSS']) && is_string($template['templateCSS']))
    {
        $templateCSSRaw = $template['templateCSS'];
    }

    // Fill the placeholders in both the HTML and the CSS.
    $bodyHTML    = g2ml_linkspageApplyTemplate($templateHTML, $templateData);
    $resolvedCSS = g2ml_linkspageApplyTemplate($templateCSSRaw, $templateData);

    // The owner's font CSS stays empty unless the font family passed the check.
    $customFontCSS = '';

    if ($fontFamily !== false)
    {
        // fontFamily has already passed the CSS-safe character allowlist
        // (g2ml_linkspageValidateFontFamily) — it cannot contain `;`, `{`,
        // `}`, or parentheses, so it can never inject an additional rule or a
        // url()/expression() call.
        $customFontCSS = '.lp-container { font-family: ' . $fontFamily . ', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }';
    }

    return g2ml_linkspageBuildDocument($escapedName, $escapedDescription, $resolvedCSS, $customFontCSS, $bodyHTML);
}

// ============================================================================
// 🔞 Good-faith age-verification interstitial (Component C.5, #50)
// ============================================================================

/**
 * Render the good-faith age-verification interstitial shown INSTEAD OF the
 * real page whenever g2ml_linkspageApplyAgeGate() (linkspage_public.php)
 * finds the page has at least one requiresAgeGate = 1 item (see
 * linkspage_resolver.php's g2ml_linkspageHasAgeGatedItems()) and the visitor
 * does not already carry a valid signed g2ml_agegate cookie (see
 * web/_functions/adult_content.php's g2ml_ageGateHasValidCookie()).
 *
 * 🔒 SECURITY / PRIVACY — this function is the enforcement point that
 * guarantees gated (and non-gated) item destinations are NEVER emitted
 * before confirmation:
 *   - This function takes ONLY the page's slug — no page/template/items
 *     data is passed in or read here at all. It is therefore architecturally
 *     IMPOSSIBLE for any item's itemURL/itemTitle to leak through this
 *     output, because this function never has access to it in the first
 *     place. The caller must call this function INSTEAD OF
 *     g2ml_renderLinksPage() while the gate is unconfirmed — never both.
 *   - This is a GOOD-FAITH gate: a single boolean confirmation. No date of
 *     birth (or any other personal data) is ever requested, collected, or
 *     stored — see web/_functions/adult_content.php's file header. The
 *     exact legal-age threshold is not disclosed beyond the generic "18+"
 *     label, per the task's requirement not to reveal the precise value in
 *     a way that would help a minor argue around the gate.
 *   - The Confirm action is a same-origin POST back to this page's own path,
 *     protected by the standard session-backed CSRF pair
 *     (g2ml_csrfField()/g2ml_validateCSRFToken()) — Component C already
 *     starts a PHP session for every visitor (see page_init.php Step 7), so
 *     this reuses the SAME CSRF mechanism the rest of the application uses,
 *     rather than inventing a parallel one.
 *   - The Leave action is a FIXED, hard-coded URL (never derived from any
 *     request parameter, query string, or the slug) — no open-redirect
 *     surface here.
 *   - No inline or external <script> anywhere in this markup — every page
 *     this component serves must work with NO JavaScript at all, per this
 *     component's CSP (script-src 'self', no 'unsafe-inline' — see
 *     web/Lnks.page/public_html/.htaccess).
 *
 * ♿ ACCESSIBILITY: a `<main>` landmark with an `aria-labelledby` heading, a
 * visible (non-colour-only) heading + body text, native keyboard-operable
 * controls (a real <button> and a real <a>) with visible focus outlines,
 * and `autofocus` on the primary action so keyboard/screen-reader users
 * land on it immediately.
 *
 * @param  string $slug  This page's slug — used ONLY for the per-page CSRF
 *                         form name and, when $formAction is empty, the form
 *                         action path.
 * @param  string $formAction  The same-origin path the form is sent to. Empty
 *                         means '/<slug>' (lnks.page). A partner's own domain
 *                         shows the page at '/' (#229).
 * @return string  A complete, self-contained HTML document.
 */
function g2ml_linkspageRenderAgeGateInterstitial(string $slug, string $formAction = ''): string
{
    if ($formAction === '')
    {
        $formAction = '/' . $slug;
    }

    // Escape the form address for HTML.
    $escapedFormAction = g2ml_linkspageEscape($formAction);

    // Use the translated texts when the translation function is loaded; otherwise use fixed English texts.
    if (function_exists('__'))
    {
        $pageTitle    = __('linkspage.agegate_title');
        $headingText  = __('linkspage.agegate_heading');
        $bodyText     = __('linkspage.agegate_body');
        $confirmLabel = __('linkspage.agegate_confirm');
        $leaveLabel   = __('linkspage.agegate_leave');
    }
    else
    {
        $pageTitle    = 'Age Verification Required';
        $headingText  = 'Age Verification Required';
        $bodyText     = 'This page contains age-restricted content. Please confirm you are of legal age (18+) to continue.';
        $confirmLabel = 'I am 18 or older — Continue';
        $leaveLabel   = 'Leave this site';
    }

    // The hidden security token field stays empty unless the token helper is loaded.
    $csrfFieldHTML = '';

    // Add the token field when its helper is loaded.
    if (function_exists('g2ml_csrfField'))
    {
        $csrfFieldHTML = g2ml_csrfField('linkspage_agegate_confirm_' . $slug);
    }

    // Escape every text for HTML.
    $escapedTitle   = htmlspecialchars($pageTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedHeading = htmlspecialchars($headingText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedBody    = htmlspecialchars($bodyText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedConfirm = htmlspecialchars($confirmLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedLeave   = htmlspecialchars($leaveLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html  = '<!DOCTYPE html>' . "\n";
    $html .= '<html lang="en">' . "\n";
    $html .= '<head>' . "\n";
    $html .= '    <meta charset="UTF-8">' . "\n";
    $html .= '    <meta name="viewport" content="width=device-width, initial-scale=1.0">' . "\n";
    $html .= '    <meta name="robots" content="noindex, nofollow">' . "\n";
    $html .= '    <meta name="color-scheme" content="light dark">' . "\n"; // Both colour schemes.
    $html .= '    <title>' . $escapedTitle . '</title>' . "\n";
    $html .= '    <style>' . "\n";
    $html .= g2ml_devicePlatformPageCSS() . "\n"; // Colours and rules that follow the device (D-079).
    $html .= '        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: var(--g2ml-lp-background); color: var(--g2ml-lp-text); font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; padding: 1.5rem; box-sizing: border-box; }' . "\n"; // The page, in the device's colours.
    $html .= '        .lp-agegate-container { max-width: 480px; width: 100%; text-align: center; background: var(--g2ml-lp-panel); border: 1px solid var(--g2ml-lp-panel-line); border-radius: 12px; padding: 2rem 1.75rem; box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08); overflow-wrap: anywhere; }' . "\n"; // The card.
    $html .= '        .lp-agegate-icon { font-size: 2.5rem; margin-bottom: 0.5rem; }' . "\n";
    $html .= '        .lp-agegate-heading { font-size: 1.4rem; font-weight: 700; margin: 0 0 0.75rem; }' . "\n";
    $html .= '        .lp-agegate-body { font-size: 1rem; color: var(--g2ml-lp-muted); margin: 0 0 1.5rem; line-height: 1.5; }' . "\n"; // The explanation.
    $html .= '        .lp-agegate-actions { display: flex; flex-direction: column; gap: 0.75rem; }' . "\n";
    // The shared colours keep at least 4.5:1, also under the pointer.
    $html .= '        .lp-agegate-confirm { display: block; width: 100%; padding: 0.75rem 1.25rem; background: var(--g2ml-lp-button); color: var(--g2ml-lp-button-text); border: none; border-radius: 8px; font-weight: 600; font-size: 1rem; cursor: pointer; }' . "\n"; // The confirm button.
    $html .= '        .lp-agegate-confirm:hover, .lp-agegate-confirm:focus { background: var(--g2ml-lp-button-hover); }' . "\n"; // Under the pointer or focused.
    $html .= '        .lp-agegate-leave { display: block; padding: 0.6rem 1.25rem; background: transparent; color: var(--g2ml-lp-muted); border: 1px solid var(--g2ml-lp-line); border-radius: 8px; font-weight: 600; font-size: 0.95rem; text-decoration: none; }' . "\n"; // The leave link, as an outlined button.
    $html .= '        .lp-agegate-leave:hover, .lp-agegate-leave:focus { background: var(--g2ml-lp-neutral-hover); }' . "\n"; // Under the pointer or focused.
    $html .= '    </style>' . "\n";
    $html .= '</head>' . "\n";
    $html .= '<body>' . "\n";
    $html .= '    <main class="lp-agegate-container" aria-labelledby="lp-agegate-heading">' . "\n";
    $html .= '        <div class="lp-agegate-icon" aria-hidden="true">&#128286;</div>' . "\n";
    $html .= '        <h1 id="lp-agegate-heading" class="lp-agegate-heading">' . $escapedHeading . '</h1>' . "\n";
    $html .= '        <p class="lp-agegate-body">' . $escapedBody . '</p>' . "\n";
    $html .= '        <div class="lp-agegate-actions">' . "\n";
    $html .= '            <form method="POST" action="' . $escapedFormAction . '">' . "\n";
    $html .= '                ' . $csrfFieldHTML . "\n";
    $html .= '                <input type="hidden" name="g2ml_agegate_confirm" value="1">' . "\n";
    $html .= '                <button type="submit" class="lp-agegate-confirm" autofocus>' . $escapedConfirm . '</button>' . "\n";
    $html .= '            </form>' . "\n";
    $html .= '            <a class="lp-agegate-leave" href="https://go2my.link">' . $escapedLeave . '</a>' . "\n";
    $html .= '        </div>' . "\n";
    $html .= '    </main>' . "\n";
    $html .= '</body>' . "\n";
    $html .= '</html>';

    return $html;
}
