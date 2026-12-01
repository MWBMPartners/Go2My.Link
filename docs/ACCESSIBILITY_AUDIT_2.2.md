# ♿ WCAG 2.2 level A and AA audit (2026-11-30)

For issue #337 (owner decision D-054: meet WCAG 2.2 AA before launch). This is a point-in-time record
of facts. No code was changed. What is still to be done belongs on the issue tracker.

## 📊 Result

The sites do **not** yet meet WCAG 2.2 AA. Of the 55 level A and AA success criteria:
**36 pass** (within the limits below), **10 fail**, **8 do not apply**, **1 not tested**.

**Since the audit (#337):** fix-list groups 1 to 7 and the documents part of group 8 are fixed in
the code. Their notes are marked "Fixed" below; the findings and the counts above are left as
measured. Still open: checking group 5's times on the live server, and the manual keyboard and
screen-reader passes (rest of group 8). The fixes were checked only by script in
headless Microsoft Edge on a local copy; see "How the later fixes were checked".

## 🔁 How the later fixes were checked

- Contrast, field borders, target sizes and control names were measured again in light and dark on
  the two API pages (also with every Swagger operation opened and "Try it out" pressed), the legal
  hub and the statement page, and on a sample of main-site and dashboard pages.
- Each changed edit form was sent with a mistake in it and the values read back. The timed-jobs
  forms could not be: a local copy is not the live copy, so they refuse earlier. They were read in
  the code only.
- Keyboard focus rings were checked with 110 Tab presses on each API page. Headless Edge did not
  move to the preview frame with Tab, so its ring was checked by moving focus there from script.
- Not run: screen readers, axe, WAVE, Lighthouse, Safari, Firefox, phones, touch, forced colours,
  and the Redoc page with its sections opened one by one.

Known limits of the fixes: the script still reports a 1.28:1 border on Redoc's see-through list,
which is not drawn (the box round it now has a visible edge). The disabled switch labels without a
badge stay faded, which WCAG allows. The names added to the API pages are in English only.

**Since the audit (#354):** display modes were added, including high contrast and forced-colour
rules, and the pages without the shared header now follow the device. The facts below were not
measured again. What each page honours is listed in [ACCESSIBILITY.md](ACCESSIBILITY.md).
When #337 and #354 were combined, the Redoc page was checked once more in headless Microsoft Edge,
from a made-up copy with no web server, in twelve colour states (light, dark, both high-contrast
states, colour-blind friendly colours and forced colours), with every response, nested field and
"one of" button opened and the menu searched: no text below its contrast minimum, a visible focus
ring on all 464 controls, every drop-down list named and edged, and the expand buttons 24 pixels.
Not a real server, Safari, Firefox, a phone or a screen reader.

## 🔎 How this was checked, and what was not

Run:

- A copy of this worktree on a throwaway local Apache (PHP 8.4) and MySQL 8.4, with made-up data:
  one global administrator, two links, one published LinksPage.
- Headless Microsoft Edge (Chromium), with all four host names pointed at the local server and every
  other address blocked, so the local copies of Bootstrap and Font Awesome were used.
- 34 public addresses and 26 dashboard pages: a script measured contrast of plain-background text and
  form-field borders (light and dark), target sizes (1280 and 320 pixels wide), accessible names,
  overflow at 320 pixels, text-spacing overrides, and up to 110 Tab presses per page at both widths.
- Spot checks: cookie dialog focus trap and Escape (worked), account menu Escape (closed), empty
  contact form (errors named in words, first bad field focused), no sideways scroll at 640 pixels on
  three pages, landing pages, short-link error pages, LinksPage and its age gate.
- `php tests/run.php`: 1374 passed, 0 failed.

Not run:

- **Screen readers** (VoiceOver, NVDA, TalkBack). They cannot be tested here.
- axe, WAVE or Lighthouse (none is installed). The checks above are a home-made script.
- Safari, Firefox, real phones, touch, forced-colours mode, right-to-left or any second language.
- The "checking this destination" page, installer, e-mails, CAPTCHA widgets, translation widget,
  debug panel, sign-in passed through a CAPTCHA, and most forms' success and error states.
- Hover and focus colours, text over gradients (worked out by hand for the landing pages only),
  LinksPage templates, owner-chosen colours and owner-written HTML, chart colours.
- Integration tests. Pages with query tokens were seen only in their "bad token" state.

Evidence letters below: **M** measured in the browser, **C** read in the code.
Paths are relative to `web/`. "Admin" means `Go2My.Link/_admin/public_html`.
`css/style.css` and `js/*.js` exist twice (main site and admin); change both copies.

## ❌ Failures

### 1.4.3 Contrast (minimum), AA. M, plus hand calculation. Size: medium

People with low vision cannot comfortably read these (needs 4.5:1, or 3:1 for large text).

**Fixed (#337):** the four landing page rows (skip link, G2My heading and links, Go2My footer link,
Go2My gradient heading). The red mark, headings, "Verified" and links in tinted boxes were fixed by
the display colour work (#354) and measured again. The API pages and the "Always On" badge are fixed
by the #337 overrides.

| Where | Measured | Fix |
| --- | --- | --- |
| Red required `*`, `_includes/accessibility.php:306`, dark theme | 3.41 | Theme-aware danger text colour in `css/style.css` |
| "Delete Account" heading, `Admin/pages/privacy/index.php:197`, dark | 3.41 | Same rule |
| "Verified", `Admin/pages/profile/index.php:378`, dark | 3.40 | Theme-aware success text colour |
| Links and code inside tinted boxes, light: `Admin/pages/org/create/index.php:47`, `org/domains/index.php:187`, `org/short-domains/index.php:262`; main site `pages/legal/acceptable-use`, `pages/legal/privacy` | 3.37 to 4.27 | Use `alert-link` or a darker link colour in alerts |
| Landing skip link, white on #1E88E5: `Go2My.Link/public_html_landing/index.php:96`, `G2My.Link/public_html_landing/index.php:77` | 3.68 | Use #1565C0 |
| G2My landing heading and links (`:110`, `:140`, `:163`) | about 3.3 to 3.5 light (links also fail dark) | Darker blue in light, lighter in dark |
| Go2My landing footer and info links (`:242` and the footer link rule) | about 3.3 to 3.5 light, 3.4 to 4.3 dark | Same |
| Go2My landing gradient heading, green end (`:133`) | 2.96 (needs 3) | End on #2E7D32 |
| API pages (Redoc, Swagger): method badges, version tags, inline code, small headings, "Expand all", some dark-theme text | 1.75 to 4.27 | Redoc theme options; overrides in `swagger-ui-theme.css` |

Disabled switches and their "Always On" badge on cookie preferences read 2.40 to 4.07. Inactive
controls are exempt, but the badge carries information, so raising it is advised.

### 1.4.11 Non-text contrast, AA. M. Size: small

**Fixed (#354, then #337 for the API pages):** measured again on the sampled pages.

Every ordinary text box, list, text area and unticked box on all pages that use Bootstrap has a border
of 1.30:1 (light) or 1.89:1 (dark); 3:1 is needed. A person with low vision cannot see where to type.
Fix: set a stronger `border-color` for `.form-control`, `.form-select` and `.form-check-input` in both
`css/style.css` files. Swagger's filter box and Redoc's media-type list are also faint (1.28 to 1.72).

### 2.2.1 Timing adjustable, A. C. Size: medium (one part needs an owner decision)

**Fixed (#337, D-074):** the first and third items. The check page counts down from 30 seconds with a
Stop button and does not move without JavaScript; the landing pages no longer reload.

**Fixed in the code (#337, D-093, D-094), not checked on the live server:** a form token lasts 24
hours (`g2ml_formTokenLifetime()`), and each copy keeps its session files in its own `_sessions/`
folder for 25 idle hours with PHP's own clean-up switched on (`g2ml_sessionStorageSetUp()`). The
sign-in itself ends 24 hours after it starts, even while in use, unless "Keep me signed in" was
ticked; then it lasts 30 days after its last use (D-099, D-100, #368; global administrators 24 hours,
D-101). 2.2.1's 20-hour exception covers both, so no warning is added. A form refused for its time, or because the sign-in ran out, is
filled in again (see 3.3.7). `docs/ACCESSIBILITY.md` no longer claims a warning.

- `G2My.Link/public_html/validating.php:327-351` (and the no-script refresh at `:150`) sends the
  visitor on after 5 seconds (setting `redirect.fallback_delay`, `:77`). There is no pause, stop or
  extend. A slow reader is sent to an unchecked address before finishing the warning. Fix: remove the
  automatic move and keep the two buttons, or add a Stop button reachable first.
- `_functions/security.php:592`: a form token lasts 1 hour. Someone who takes longer is refused with no
  warning. Fix: lengthen to 20 hours or more, or accept and renew.
- `Go2My.Link`, `G2My.Link` and `Lnks.page` `public_html_landing/index.php` (reload at `:427`, `:300`,
  `:305`): the page reloads every 15 minutes. It is skipped only for "reduce motion" or a focused
  control, so a screen-magnifier or reading user loses their place. Fix: remove the reload.
- Not tested: nothing in the code sets PHP's idle session clean-up time, so on the host a signed-in
  person may be signed out after a short idle period. Check on the real server.
  `docs/ACCESSIBILITY.md` says a session timeout warning exists; no such warning was found.

### 2.2.2 Pause, stop, hide, A. C. Size: small

**Fixed (#337):** the ring and reload are removed from all three landing pages.

The countdown ring on the three landing pages (`:359`, `:232`, `:237`) moves for 15 minutes beside the
content with no pause control (hidden only on narrow screens or with "reduce motion"). Removing the
reload and ring fixes this and part of 2.2.1.

### 2.4.7 Focus visible, AA. M. Size: small

**Fixed (#337):** a solid ring on both API pages and round the preview frame.

- Swagger "Schemas" buttons: screenshots before and after focus are identical (dark theme), so a
  keyboard user cannot tell where they are. Add a `:focus-visible` rule in
  `Go2My.Link/public_html/api/docs/swagger/swagger-ui-theme.css`.
- LinksPage preview frame (`Admin/pages/linkspage/preview/index.php:248`): receives focus with no
  visible mark. Add `.lp-preview-frame:focus-visible` in `Admin/css/linkspage-picker.css:142`. The
  custom HTML preview in `pages/linkspage/edit/index.php:981` uses the same class.
- By eye, check Redoc: its focus mark is only a faint shadow, and its search box showed no outline or
  shadow to the script.

### 2.5.8 Target size (minimum), AA. M. Size: small

**Fixed (#354 footer links, #337 API pages):** measured again.

- Footer links on every page with the shared footer (`_includes/footer.php:91` and `:104`) are 17 pixels
  high and stacked closer than 24 pixels, so the spacing exception does not apply. People with tremor or
  large fingers hit the wrong link. Fix: give them `display:inline-block` and at least 24 pixels height.
- Swagger's two contact and licence links (16 pixels, close together). Fix in `swagger-ui-theme.css`.

Passed by exception: small checkboxes and switches have labels at least 24 pixels high that also
toggle them; other small links are inside sentences or have enough space around them.

### 3.3.7 Redundant entry, A. C (not reproduced). Size: medium

**Fixed (#337):** these forms and the others found with the same fault (see the changelog) now keep
the typed values after a refused save. **Since D-094** a refusal for an expired or unknown security
token, or a dashboard sign-in that ran out, also puts the typing back (one shared helper,
`web/_functions/form_refill.php`; the changelog lists every form covered and not covered). The staff
"switch link off" confirmation opens again with its reason. Values are put back only when the
browser's Origin or Sec-Fetch-Site header shows the form came from the same address, and only for
the account the form was shown to; passwords, tokens, card, key and secret fields never.

When saving fails, these forms are drawn again from the database, so everything just typed is lost:
`Admin/pages/links/edit/index.php:388-465`, `Admin/pages/org/settings/index.php:238-265` onwards, and
`Admin/pages/profile/index.php:342-369` (name fields). Fix: on a failed post, refill from the posted
values, as the contact and create-link pages do. Check every other edit form the same way.

### 4.1.2 Name, role, value, A. M. Size: small to medium (third-party code)

**Fixed (#337):** names are added by both `init.js` files.

Redoc has two unnamed drop-down lists; Swagger has an unnamed filter box and unnamed expand buttons.
Screen readers announce only "combo box" or "button". Fix: add names from `api/docs/init.js` and
`api/docs/swagger/init.js` after rendering, or update the libraries.

### 1.3.5 Identify input purpose, AA. M. Size: small

**Fixed (#337):** `nickname`, `organization` and `url` added (also on create organisation).

`Admin/pages/profile/index.php:363` Display Name has no `autocomplete` (use `nickname`). Consider
`organization` and `url` on organisation settings.

### 2.5.3 Label in name, A. C. Size: small (not visible today)

**Fixed (#337):** hidden word "Language" before the visible name; no `aria-label`. Not seen in a
browser, because only one language is active.

`_includes/language_switcher.php:68` names the button "Language" while it shows the language's own
name, so voice control cannot open it by what is on screen. Only appears once a second language is
active. Fix: include the visible name in the label, or drop `aria-label` and use hidden text.

## 📋 Every criterion

| Criterion | Result | Basis |
| --- | --- | --- |
| 1.1.1 Non-text content | Pass | M, C: images have alt text; charts have tables. Owner HTML not tested |
| 1.2.1, 1.2.2, 1.2.3, 1.2.4, 1.2.5 Audio and video | Not applicable | No audio or video of our own |
| 1.3.1 Info and relationships | Pass | M, C: labels, landmarks, table headers. Minor: some tables have no caption, one heading level skip |
| 1.3.2 Meaningful sequence | Pass | C |
| 1.3.3 Sensory characteristics | Pass | C, sampled only |
| 1.3.4 Orientation | Pass | C: manifests say `any` |
| 1.3.5 Identify input purpose | **Fail** | Above |
| 1.4.1 Use of colour | Pass | M: no colour-only links in text found. Charts not judged by eye |
| 1.4.2 Audio control | Not applicable | No audio |
| 1.4.3 Contrast (minimum) | **Fail** | Above |
| 1.4.4 Resize text | Pass | M on three pages (640 pixel width); no zoom lock |
| 1.4.5 Images of text | Pass | C: logos only, which are exempt |
| 1.4.10 Reflow | Pass | M: no page overflowed at 320 pixels |
| 1.4.11 Non-text contrast | **Fail** | Above |
| 1.4.12 Text spacing | Pass | M, except possible clipping in Redoc: check by eye |
| 1.4.13 Content on hover or focus | Pass | C: only browser tooltips; menus open on click |
| 2.1.1 Keyboard | Pass | M, C: Tab reached controls; not every action was operated. Check wide tables in Safari |
| 2.1.2 No keyboard trap | Pass | M: none seen while tabbing |
| 2.1.4 Character key shortcuts | Not applicable | None of our own |
| 2.2.1 Timing adjustable | **Fail** | Above |
| 2.2.2 Pause, stop, hide | **Fail** | Above |
| 2.3.1 Three flashes | Pass | C: nothing flashes |
| 2.4.1 Bypass blocks | Pass | M: skip link or no repeated block |
| 2.4.2 Page titled | Pass | M |
| 2.4.3 Focus order | Pass | M, C |
| 2.4.4 Link purpose | Pass | C |
| 2.4.5 Multiple ways | Pass | C: menu, footer, sitemap, dashboard links |
| 2.4.6 Headings and labels | Pass | C. Minor: create-organisation "already a member" view has no top heading |
| 2.4.7 Focus visible | **Fail** | Above |
| 2.4.11 Focus not obscured (new) | Pass | M: the cookie banner covered parts of some focused items, never all of one |
| 2.5.1 Pointer gestures | Pass | C: no path or multi-finger gestures |
| 2.5.2 Pointer cancellation | Pass | C: actions run on click |
| 2.5.3 Label in name | **Fail** | Above |
| 2.5.4 Motion actuation | Not applicable | No device motion |
| 2.5.7 Dragging movements (new) | Pass | C: no dragging; LinksPage order uses up and down buttons |
| 2.5.8 Target size (new) | **Fail** | Above |
| 3.1.1 Language of page | Pass | M. Lnks.page error and age-gate pages fix English; many dashboard strings are English only, so recheck before adding a language |
| 3.1.2 Language of parts | Not tested | Only English is active |
| 3.2.1 On focus | Pass | C, M |
| 3.2.2 On input | Pass | C: no field submits or moves the page when changed |
| 3.2.3 Consistent navigation | Pass | C: shared menu and footer |
| 3.2.4 Consistent identification | Pass | C, sampled |
| 3.2.6 Consistent help (new) | Pass | C: Help in the menu and Help and Contact in the footer, same order. Error, offline, API and LinksPage views offer none, which the rule allows |
| 3.3.1 Error identification | Pass | M on contact; C elsewhere |
| 3.3.2 Labels or instructions | Pass | M |
| 3.3.3 Error suggestion | Pass | C, sampled |
| 3.3.4 Error prevention | Pass | C: confirmations on removal; account deletion can be cancelled |
| 3.3.7 Redundant entry (new) | **Fail** | Above |
| 3.3.8 Accessible authentication (new) | Pass | C: password managers and paste not blocked. A picture CAPTCHA after failed sign-ins is allowed at AA; widget not tested |
| 4.1.2 Name, role, value | **Fail** | Above |
| 4.1.3 Status messages | Pass | C: live regions for shorten, copy, theme, countdown. Not heard with a screen reader |

(4.1.1 Parsing was removed in WCAG 2.2.)

## 🛠️ Fix list, in order (one builder each)

1. **Fixed (#337, D-074). Short-link checking page** (2.2.1): `validating.php`. The owner chose to keep the automatic move, with
   a longer countdown and a Stop button (D-074). Small.
2. **Fixed (#337). Landing pages** (2.2.1, 2.2.2, 1.4.3): remove reload and ring, fix colours, three files. Small.
3. **Fixed (#354, #337). Shared styles** (1.4.11, 1.4.3, 2.5.8): borders, danger and success text, alert links, footer link
   height, in both `style.css` files, with contrast tests. Medium.
4. **Fixed (#337). Edit forms keep typed values** (3.3.7): links edit, organisation settings, profile; add
   `autocomplete` while there (1.3.5). Medium.
5. **Fixed in the code (#337, D-093, D-094). Form token lifetime and idle sign-out** (2.2.1, 3.3.7).
   **Still open:** checking the times on the live server (`docs/DEPLOYMENT.md`, "Session storage").
6. **Fixed (#337). API pages** (4.1.2, 2.4.7, 1.4.3, 2.5.8): Swagger and Redoc overrides. Medium.
7. **Fixed (#337). Small items:** preview frame focus ring, language button name. Small.
8. **Documents fixed (#337); the passes are open. Documents and the manual pass:** correct `docs/ACCESSIBILITY.md` (still says 2.1; claims a timeout
   warning; its red passes only for large text in its own table), add the accessibility statement page
   that standard B6 requires (none found), then run keyboard and screen-reader passes. Medium.

## ⏱️ Plan for group 5: form time limit and idle sign-out

Built in #337 after owner decisions D-093 and D-094; see the 2.2.1 and 3.3.7 notes above. Step 1
(measure on the host) has not been done: nothing was run against the live server. The plan as it
was written before the decisions:

What the code does today (read, not measured):

- A form's security token (the hidden value that proves the form came from our site) lasts 1 hour:
  `g2ml_generateCSRFToken()` in `_functions/security.php`. A form sent later is refused, and on most
  forms the typed text is lost.
- A sign-in record in the database ends a fixed time after sign-in (setting
  `security.session_lifetime`, default 24 hours); using the site does not extend it.
- The code sets no value for PHP's own clean-up of idle session data
  (`session.gc_maxlifetime`; PHP's default is 24 minutes). When that data is removed the person is
  signed out and every form token goes with it.
- The sign-in cookie is `SameSite=Lax`, so other sites cannot send forms as a signed-in person.

Steps:

1. **Measure on the host** the real `session.gc_maxlifetime`, where session files are kept, and how
   long an idle sign-in actually lasts. Nothing else should be decided first.
2. **Decide the idle time.** WCAG 2.2.1 is met if people can extend the limit, if it is at least ten
   times the default, or if it is 20 hours or more. Proposed: keep our sessions in our own folder
   and let idle data live 24 hours, matching the sign-in record. Cost: a stolen cookie stays usable
   longer on an idle account. Alternative: keep it short and add a warning with a "stay signed in"
   button.
3. **Decide the token time.** Proposed: tokens last as long as the session (at least 20 hours),
   still used once. Check the limits on stored tokens still hold.
4. **Do not lose text after a refusal.** For a signed-in person only, show the typed values again
   with a fresh token and ask them to press Save again. Review against forged forms from our other
   addresses on the same domain before doing it; passwords are never put back.
5. Add tests for each time limit, update the statement page and this file, and check on the host.
