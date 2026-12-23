# Go2My.Link — Accessibility Standards

> The accessibility rules for the Go2My.Link platform. What passes and fails today is recorded in
> [ACCESSIBILITY_AUDIT_2.2.md](ACCESSIBILITY_AUDIT_2.2.md); visitors see `/legal/accessibility`.

## 🎯 Compliance Target

**WCAG 2.2 Level AA** (owner decision D-054, before launch) for go2my.link, its dashboard, g2my.link and lnks.page.
This is the target. The sites are **not** yet shown to meet it (#337).

## ♿ Core Principles (POUR)

### 👁️ 1. Perceivable

| Requirement | How we aim to meet it |
| --- | --- |
| **🖼️ Text Alternatives** (1.1.1) | All icons use `aria-hidden="true"` with adjacent text or `srOnly()` |
| **🎥 Captions** (1.2) | Not applicable — no audio/video content |
| **📐 Adaptable** (1.3.1) | Semantic HTML5 elements (`<nav>`, `<main>`, `<footer>`, `<header>`) |
| **🎨 Distinguishable** (1.4) | Brand colours meet 4.5:1 contrast ratio; focus indicators visible |

### ✋ 2. Operable

| Requirement | How we aim to meet it |
| --- | --- |
| **⌨️ Keyboard** (2.1.1) | All interactive elements focusable; no keyboard traps |
| **⏱️ Timing** (2.2) | The short-link checking page can be stopped. A form lasts 24 hours and idle session data 25 hours, set by the code (D-093); a sign-in without "Keep me signed in" ends 24 hours after it starts; with it ticked it lasts 30 days after its last use, renewed by use (D-099, D-100, #368; global administrators 24 hours, D-101). No warning is shown: 2.2.1 allows that at 20 hours or more. A form refused for its time, or after the sign-in ran out, is filled in again with what was typed (D-094, `web/_functions/form_refill.php`). **Not yet checked on the live server** |
| **⚡ Seizures** (2.3) | No flashing content |
| **🧭 Navigable** (2.4) | Skip-to-content link; descriptive page titles; focus visible |

### 🧠 3. Understandable

| Requirement | How we aim to meet it |
| --- | --- |
| **📖 Readable** (3.1) | `lang` attribute on `<html>`; language switcher |
| **🔄 Predictable** (3.2) | Consistent navigation; no unexpected context changes |
| **💡 Input Assistance** (3.3) | Form labels; error identification; help text via `aria-describedby` |

### ⚙️ 4. Robust

| Requirement | How we aim to meet it |
| --- | --- |
| **🔌 Compatible** (4.1) | Valid HTML5; ARIA attributes; semantic markup |

## 🖥️ Display modes (#354, decisions D-077 to D-082)

Five things can differ from person to person: light or dark, more contrast, colour-blind friendly
colours, reduced movement, and a Windows high-contrast theme (called "forced colours" in CSS).

| Pages | Who decides | What is honoured | Where |
| --- | --- | --- | --- |
| go2my.link and the dashboard (shared header) | The visitor, on the Display settings page; "same as my device" by default | All five. Colour-blind friendly colours are only a choice here, as devices do not ask for them | `web/_functions/display.php`, both `css/style.css` |
| Swagger API console | The same saved choice | All five | `api/docs/swagger/swagger-ui-theme.css`, `web/_includes/api_docs_display.php` |
| API reference (Redoc, `/api/docs/`) | The same saved choice (D-097) | All five | `api/docs/redoc-theme.css`, `api/docs/init.js` |
| Server fault page (500, 503) | Saved choice on go2my.link and the dashboard; the device elsewhere | All five | `web/_functions/error_page.php` |
| g2my.link: link pages and error pages | The device only (D-079) | Light or dark, contrast, movement, forced colours | `web/_functions/device_display.php` |
| lnks.page: home, error pages, 18-or-older step | The device only (D-079) | The same four | The same file |
| An owner's LinksPage, template or own HTML | The owner's colours (D-080) | Movement and forced colours only | The same file |
| Holding pages, offline pages, installer, test-site sign-in, the page drawn from the link-creation answer (`api/create/response.xsl`) | The device only | Contrast, forced colours and (where the page has them) dark and movement | In each file |

### 📖 When the Redoc bundle is upgraded

Redoc 3 (3.4.2; first rebuilt on Redoc 3 under #421, D-151) takes nearly all its colours from CSS colour names that it
declares with no weight, so `redoc-theme.css` sets those names to ours and always wins. A few
colours are still fixed in Redoc's own code: `tests/unit/redoc_theme_test.php` lists each one with
the reason it does not matter, and fails when that list changes. It cannot draw the page. After an
upgrade, open `/api/docs/` in light, dark, both high-contrast states and Windows high-contrast, open
every response, nested field and drop-down, move through it with the Tab key, and look. An
automatic check (axe) does not see every clash: in an earlier draft the value labels were white on
white with more contrast in dark, and only looking found it.

The same sheet holds the fixes from #337, which an upgrade can also undo: a focus ring on everything
that takes the keyboard, and expand buttons of at least 24 by 24 pixels in the examples (they rely
on Redoc's `json-fold-toggle` class). `init.js` adds one more: the search box can be reached with Tab
and opened with Enter or Space. Redoc's own light/dark switch is hidden by the sheet, because the
site's Display settings do that job. An upgrade can rename these, so check them in a browser: in
3.4.2 the button labels changed to `Collapse` and `Expand`, and the drop-down buttons gained names that
hold their visible words, so the earlier script that renamed them was removed.

### 📏 Rules for a new page that does not use the shared header

- Use CSS media queries. Store nothing: no cookie, session or browser storage for display.
- Take the colours from `web/_functions/device_display.php`, or write rules for
  `prefers-color-scheme`, `prefers-contrast`, `prefers-reduced-motion` and `forced-colors`.
- Contrast: text 4.5 to 1 and edges 3 to 1; with more contrast, 7 to 1 and 4.5 to 1.
- Add the page to the list in `tests/unit/device_display_test.php`. That test fails when a page
  with its own `<!DOCTYPE`, or a new XML-to-page sheet, is not listed.

The tests work colours out from the CSS. They do not show how a real browser or a Windows
high-contrast theme draws a page: that is checklist row A72.

## 🛠️ Implementation Helpers

All helpers are in `web/_includes/accessibility.php`:

| Function | Purpose | Example |
| --- | --- | --- |
| 👁️ `srOnly($text)` | Screen-reader-only text | `srOnly('Delete')` |
| 📝 `srHeading($text, $level)` | Hidden heading for sections | `srHeading('Search Results', 2)` |
| 📢 `ariaLiveRegion($id, $content, $politeness)` | Dynamic content announcer | `ariaLiveRegion('status', '', 'polite')` |
| ⏭️ `skipToContent($targetID)` | Skip navigation link | `skipToContent('main-content')` |
| 📝 `formField($options)` | Accessible form field | See below |
| 🔔 `accessibleAlert($message, $type)` | Alert with ARIA role | `accessibleAlert('Saved!', 'success')` |

### 📝 Form Field Usage

```php
// Work out the error text first: the empty string when this field has no error.
$emailError = '';
if (isset($errors['email']))
{
    $emailError = $errors['email'];
}

echo formField([
    'id'          => 'email',
    'name'        => 'email',
    'label'       => 'Email Address',
    'type'        => 'email',
    'required'    => true,
    'helpText'    => 'We will never share your email',
    'error'       => $emailError,
    'autocomplete' => 'email',
]);
```

Generates:

- ✅ `<label>` linked to input via `for`/`id`
- ✅ Required indicator with screen-reader text
- ✅ `aria-describedby` linking help text and error
- ✅ `aria-invalid="true"` when error is present
- ✅ `aria-required="true"` for required fields

## 📏 Coding Standards

1. 🖼️ **All `<img>` tags** must have `alt` attributes (empty `alt=""` for decorative images)
2. 🔘 **All icon-only buttons** must have `aria-label` or adjacent `srOnly()` text
3. 📝 **All form fields** must have associated `<label>` elements (use `formField()` helper)
4. 🎭 **All decorative icons** must use `aria-hidden="true"`
5. 🎨 **All colour combinations** must meet 4.5:1 contrast ratio (text) or 3:1 (large text)
6. 🔲 **All interactive elements** must have visible focus indicators (`:focus-visible`)
7. 📢 **All dynamic content changes** must use ARIA live regions
8. 📄 **All pages** must have a unique, descriptive `<title>`
9. 📊 **All tables** must have `<caption>` or `aria-label`
10. 🪟 **All modals** must trap focus and return focus on close

## 🎨 Colour Contrast

| Colour Pair | Ratio | Passes AA |
| --- | --- | --- |
| 🔵 #1565C0 (Blue) on #FFFFFF | 5.27:1 | ✅ Yes |
| 🟢 #2E7D32 (Green) on #FFFFFF | 4.96:1 | ✅ Yes |
| ⚪ #5A5F6A (Grey) on #FFFFFF | 5.38:1 | ✅ Yes |
| ⬜ #FFFFFF on #1565C0 (Blue) | 5.27:1 | ✅ Yes |
| 🔴 #B02A37 (Danger text, light) on #FFFFFF | about 6.5:1 | ✅ Yes |
| 🔴 #FF8A8A (Danger text, dark) on #212529 | about 6.8:1 | ✅ Yes |

## ✅ Testing Checklist

None of these has been completed as a manual pass. An empty box means NOT RUN.

- [ ] ⌨️ All pages navigable by keyboard alone (Tab, Enter, Escape, Arrow keys)
- [ ] ⏭️ Skip-to-content link visible on first Tab press
- [ ] 📝 All form fields have visible labels
- [ ] 📢 All error messages are announced by screen readers
- [ ] 📄 Page title changes are announced on navigation
- [ ] 🎨 Colour contrast meets 4.5:1 minimum
- [ ] 🔵 No content relies solely on colour to convey meaning
- [ ] 🔄 RTL layout renders correctly for Arabic/Hebrew locales
- [ ] 🖼️ All images have appropriate alt text
- [ ] 🔲 Focus order is logical and predictable

## 🧰 Tools for Testing

- 🔍 **aXe DevTools** — Browser extension for automated WCAG testing
- 🌊 **WAVE** — Web Accessibility Evaluation Tool
- 💡 **Lighthouse** — Chrome DevTools accessibility audit
- 🖥️ **NVDA** — Free screen reader for Windows testing
- 🍎 **VoiceOver** — Built-in screen reader for macOS/iOS testing
- 🎨 **Colour Contrast Analyser** — TPGi tool for contrast checking

## 📚 Related Documentation

- 📋 [Accessibility Helpers Source](../web/_includes/accessibility.php)
- 📦 [Bootstrap Accessibility](https://getbootstrap.com/docs/5.3/getting-started/accessibility/)
- 📜 [WCAG 2.2 Specification](https://www.w3.org/TR/WCAG22/)
- 📜 [WAI-ARIA 1.2](https://www.w3.org/TR/wai-aria-1.2/)
