# 🔧 Go2My.Link — Coding Conventions & Patterns

## 🗣️ Plain, Everyday English (Standing Rule — ALL Projects, ALL Output)

**Write the way you would explain something to a capable colleague who does not work on this
particular system.** This rule governs *everything* that another human reads: chat replies and
status updates, code comments, commit messages, pull request and issue text, all `.md`
documentation, in-app help and guides, error messages, and any string shown to a user.

### What this means in practice

- **Use ordinary words.** Say "a number that only ever counts upward and never resets", not
  "a monotonically increasing counter". Say "the app checks who you are before letting you
  in", not "the middleware performs principal authentication".
- **When a technical term is genuinely needed** — a file name, a function name, a standard
  such as WCAG — use it, then say in ordinary words what it means and why it matters.
- **Using more words is fine, and better, if it makes the meaning clearer.** Never compress an
  explanation into jargon to save space.
- **Prefer short sentences.** Break a long one into two.
- **Explain the "why", not just the "what".** "This runs after the save, because before the
  save the row does not have an identity number yet" is far more useful than "ordering
  constraint".
- **Avoid unexplained abbreviations and internal shorthand on first use.** Spell it out once,
  then the short form is fine.
- **Avoid filler that sounds impressive and says nothing.**

### Reporting on work

Be direct about what is finished, what is not, what was not checked, and what went wrong.
Say "I could not test this because there is no database on this machine" rather than wording
it so it sounds verified. If a test failed, say so and show the output. If a step was skipped,
say that it was skipped.

### This does not lower the standard of the work

The code, the analysis and the precision stay exactly as rigorous. Only the way it is
*explained* changes. A clear explanation of a careful piece of work is the goal; a vague
explanation of a careful piece of work wastes the care.


## 🚫 No Shorthand Notation (ALL Languages — Standing Rule)

**Applies to ALL code in ALL projects.** No shorthand notation for readability by developers/maintainers.

### PHP

- **Full curly-brace notation ONLY** — ALL BANNED:
  - PHP alternative/template syntax: `if():` / `endif;` / `else:` / `elseif():` / `foreach():` / `endforeach;` / `for():` / `endfor;`
  - Ternary operators: `condition ? trueVal : falseVal` — always use full `if/else` blocks
  - Elvis operator: `expr ?: fallback` — use full `if/else` instead
  - Single-line if without braces: `if (x) doSomething();` — always use braces and multi-line
  - Short open tags: `<?` — always use `<?php`
  - Short echo tags: `<?=` — always use `<?php echo`
  - Always use `if () { }`, `foreach () { }`, etc. with curly braces on ALL control structures — braces are never optional, regardless of brace *placement* (see the note below)
  - In HTML-template contexts: `<?php if ($x) { ?>...<?php } ?>` or `<?php if ($x) { echo 'val'; } ?>`
  - For array values that would need a ternary: extract to a variable with if/else before the array
  - Null coalescing (`??`, `??=`) and `match`: banned since 2026-11-29 (D-053). Use `if/else` (with `isset()` where needed) or `switch` with `break` in every `case`. Older code was converted under #336 (finished 2026-12-16), and a check that allows no problems now enforces the ban
  - Comments: a header block on every file, a block comment on every function, and a comment on every line that does something (`.llm-rules/standards/B01-comments.md`; same decision). Old lines not otherwise changed need one comment per group of lines instead (D-156); the house-style check counts groups with none
- **Brace *placement* (as opposed to whether braces exist at all) is not itself part of the
  no-shorthand ban.** What is enforced everywhere, without exception, is the list above — no
  alternative syntax, no ternary/Elvis, no braceless ifs. Where the opening brace goes is a
  separate, lower-stakes style question:
  - `web/_functions/` (business logic, no HTML mixed in) uses **Allman** (brace on its own
    line) — keep writing new code there that way.
  - Inline template blocks (`web/*/public_html/pages/**/*.php` and similar HTML-mixed files)
    have long used **K&R** (opening brace on the statement line, e.g. `if ($x) {`) — this
    predates the no-shorthand rule and is widespread (hundreds of instances). Match the
    surrounding file's existing brace style when editing a template rather than reformatting
    unrelated lines to Allman; this is a style nit, not a house-rule violation. Don't invent a
    new brace-placement mandate for templates without a separate decision to do so.

### JavaScript

- No ternary operators: `condition ? a : b` — always use full `if/else` blocks
- No short-circuit assignment: `x = x || default` — use explicit `if/else`
- No arrow functions as one-liners without braces: `() => expr` — always use `() => { return expr; }`
- No implicit returns in arrow functions
- No comma operator
- Always use full `if () { }` blocks with curly braces

### CSS

- Prefer explicit individual properties over shorthand where it aids readability and maintenance
- Standard shorthand properties (`margin`, `padding`, `border`, `font`, `background`) are acceptable when all values are being set intentionally
- When only setting one side/value, use the specific property (e.g., `margin-top` not `margin: 10px 0 0 0`)

### HTML

- Always use full closing tags (no self-closing for non-void elements)
- Always quote attribute values with double quotes
- Always include `type` attribute on `<script>` and `<style>` tags where applicable
- No boolean attribute shorthand — use `disabled="disabled"` not just `disabled`

### Shell / YAML Scripts

- Full `if/then/else/fi` blocks in bash (no `&&` chains for conditional logic)
- Full variable quoting: `"${VARIABLE}"` not `$VARIABLE`
- Explicit comparisons in conditions

## 🔍 Mandatory Lint & Syntax Checks (Standing Rule — ALL Projects)

**Applied to ALL changes in ALL projects:**

- Run thorough syntax, lint, and static analysis checks on all modified code
- Fix ALL issues including: errors, warnings, recommendations, and notifications
- PHP: `parallel-lint`, PHPStan, and a house-style check that allows no problems at all (`scripts/ci-house-style.php`, #341; its allowed list is empty since #336 finished)
- JavaScript: syntax validation, no undef vars
- CSS: valid properties, proper nesting
- Markdown: MD lint (headings spacing, list spacing, etc.)
- YAML: valid syntax, proper indentation
- SQL: valid syntax, consistent naming

## 🚢 CI/CD & GitHub Actions (Standing Rule — ALL Projects)

- **OS runner: `ubuntu-latest` for every job, always.** All GitHub Actions
  workflows — CI (`ci.yml`), linting (`lint.yml`, `php-lint.yml`), the
  dependency backport (`backport-dependencies.yml`), release (`release.yml`),
  and **SFTP deploy (`sftp-deploy.yml`)** — run every job on `ubuntu-latest`.
  Do NOT introduce `windows-*`, `macos-*`, or `self-hosted` runners. Rationale:
  the production target (Dreamhost shared hosting) is Linux, so a Linux runner
  keeps PHP, the lint toolchain, and the `lftp`/SFTP deploy tooling at
  dev/CI/deploy parity; `ubuntu-latest` is also the fastest, free, best-supported
  runner. **When adding any new workflow or job, set `runs-on: ubuntu-latest`.**
- **Keep `ci.yml`'s single-value matrix.** `ci.yml` deliberately expresses the
  runner as `os: [ubuntu-latest]` → `runs-on: ${{ matrix.os }}`. That single
  matrix value is what makes GitHub render the required status-check contexts as
  `Frontend (ubuntu-latest)` / `Backend (ubuntu-latest)` for the "Protect main
  branch" ruleset. Keep the matrix (and keep it `ubuntu-latest`); collapsing it
  to a bare `runs-on` orphans the required checks and soft-locks every PR to main.
- **Pin actions by commit SHA**, not by floating tag — e.g.
  `actions/checkout@<sha>  # v7.0.1`. Dependabot (`github-actions` ecosystem)
  keeps the pins current across all four tiers (main/alpha/beta/release-candidate);
  security patches merged on `main` fan out to the other tiers via
  `backport-dependencies.yml`.

## 🐘 PHP Standards

- PHP 8.4 or newer; tested on 8.4, 8.5 and 8.6 (8.4 is the minimum). Rules for supporting several versions (#308; the longer version is in DEV_NOTES.md):
  - Detect a feature with `function_exists` / `class_exists` / `method_exists` / `defined` first; use `PHP_VERSION_ID` only when a behaviour cannot be detected. The support advice helper is `web/_functions/php_support.php`.
  - Syntax newer than 8.4 is allowed only through the version-gated-file method (a second file loaded only on a PHP that can parse it, with lint, parallel-lint and PHPStan exclusions and a contract test), and only when something real is gained. The method is documented, not built.
  - An attribute is harmless on an older PHP only when its class does not exist there: `#[\NoDiscard]` is safe; `#[\Override]` on a class constant is a fatal compile error on 8.4 and 8.5.
  - Never use the `(void)` cast or the pipe operator `|>` (the pipe operator is banned shorthand).
  - A new function named like a possible future built-in must be guarded or named differently (ours all start with `g2ml_`).
  - The strict lint (`scripts/php-lint.sh`) and the test runner fail on any deprecation notice, on every supported version.
- Use PHP predefined constants: `DIRECTORY_SEPARATOR`, `PHP_EOL`, etc.
- Detailed inline comments with links to official docs
- Proper indentation — consistent and readable throughout all code
- Modular structure: shared code via `require`/`require_once`/`include`/`include_once`
- Existence checks for included files before `require`/`include`
- Debug mode via `?debug=true` URL parameter
- Log all errors to tblErrorLog in database
- Log general activity to tblActivityLog
- Shared global functions use the `g2ml_` prefix (see `security.php` header). Client IP is
  obtained via `g2ml_getClientIP()` (`web/_functions/security.php`) — it always returns a
  non-empty, sane value (min. `'0.0.0.0'`), so callers should call it directly. Only when a
  call site may run before `security.php` has loaded (e.g. an early error handler) should it
  use `g2ml_clientIpOrDefault(?string $default)` instead of repeating its own
  `function_exists('g2ml_getClientIP')` guard (#118). A broader pass standardising the
  ~103 other global function names is tracked separately and intentionally out of scope here.

## 🗄️ Database Standards

- MySQLi ONLY (no PDO)
- Prepared statements for ALL SQL queries
- InnoDB engine, utf8mb4_unicode_ci collation — **required on the database
  itself, not just on each table** (a stored procedure's own variables take
  their collation from the database's default, not from the column they are
  compared against, so a different utf8mb4 collation can break short-link
  creation for a procedure created from files older than #196). Every new
  `CREATE TABLE` still states
  `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`
  explicitly. Full explanation, the check query, and the fix for an existing
  database: [DEV_NOTES.md](../../DEV_NOTES.md) → "Database collation
  (required)".
- Sensitive values: AES-256-GCM encrypted with SALT
- Settings stored in database (not config files), except DB connection creds

### 🧾 Rules for SQL written from now on (#383, D-129; the owner's backtick rule)

These bind **new and changed** SQL: schema, procedure, seed and migration files, and SQL held as strings in PHP.
Old SQL is not rewritten wholesale.

- **Backtick every identifier** in hand-written SQL, table and column names alike: `` `tblUsers` ``, `` `userUID` ``.
  A database reserves some words, ignores capitals when matching them, and the reserved set grows between versions and
  differs between MySQL and MariaDB. A bare name that is a reserved word does not parse, and no linter sees it because
  the SQL is a string (this happened in another of the owner's projects: a column called `fullText` is the reserved word
  `FULLTEXT`, and saving a transcript failed after an outside provider had been called and charged). Backticks need no version or engine check. **Do not** add quoting by
  rewriting SQL at run time, and **do not** build a reserved-word list from a hosting company's pages: ask the
  database (`SELECT WORD FROM INFORMATION_SCHEMA.KEYWORDS WHERE RESERVED = 1` works on MySQL; MariaDB has the table but
  no reserved flag, so it cannot answer). *Not yet checked by a test:* no check for bare names was found in `tests/`
  or `scripts/` on 2026-12-15.
- **A migration only adds** (a table, a column, an index, a row). Old code must keep working with the new schema, and new
  code must cope when a step has not run yet. Anything that changes or removes existing data is a deliberate,
  separate step marked as such in `web/_sql/steps.json`.
- **Every statement can run twice without harm** (`CREATE TABLE IF NOT EXISTS`, add a column only while it is missing,
  `INSERT … ON DUPLICATE KEY UPDATE` only in a seed that is meant to be re-run, and only where its `steps.json`
  entry allows it by name).
- **A file is frozen once it has been applied anywhere.** The setup wizard keeps a fingerprint of each applied file and
  reports one that changed afterwards; it never runs it again. A fix comes as a **new** file with the next number.
- **Every new `.sql` file is listed once in `web/_sql/steps.json`** with its kind, when it runs, whether it is safe to
  run twice, whether it only adds (so a test copy may run it), and a read-only "has it run?" check. A unit test fails if
  a file is missing or listed twice, and a scan fails if a file marked as only adding contains a statement that changes or
  removes existing rows (`UPDATE`, `DELETE`, `REPLACE`, or an `ON DUPLICATE KEY UPDATE` that changes values), and for
  every other file the changing statements found must be exactly the ones its entry allows by name
  (`tests/unit/steps_manifest_test.php`).
- **Changes to large tables say `ALGORITHM` and `LOCK`** so a long change cannot stop the site unseen.
  *(From the plan; no test checks it.)*
- Every migration gets an undo file in `web/_sql/migrations_undo/`. Undo files stay off the server (#340); the wizard
  never rolls a database back.

## 🎨 Frontend Standards

- HTML5 compliant, responsive (Bootstrap 5.3)
- CDN-first with local fallback for all libraries
- No `.php` visible in URLs (use .htaccess rewrites or directory-based routing)
- SVG graphics with Base64 fallback
- AJAX with graceful no-JS fallback
- Emojis OK in code comments

## 🌓 Display Modes Pattern (light, dark, contrast, colour-blind, movement)

Four separate display settings (#354, decisions D-077 to D-082), stored together as one short value
such as `dark.more.cvd.reduce`: colour scheme (auto, light, dark), contrast (auto, more), colours
(standard, cvd = colour-blind friendly) and movement (auto, reduce). "auto" means follow the device.
There is **no theme button** any more: the choice is made on the **Display settings** page
(`/display` on the main site and on the dashboard), which works without JavaScript. The form is
shared: `web/_includes/display_form.php`. The reading and saving rules are in
`web/_functions/display.php`.

### Where the choice is read from (first found wins)

1. The signed-in person's account (`tblUsers.displayPrefs`).
2. The `g2ml_theme` cookie, only when optional cookies are allowed (D-077).
3. The necessary session, which ends when the browser closes.
4. Nothing: the device decides.

### PHP

- `header.php` prints the choice on `<html>` with `g2ml_displayHtmlAttributes()`: `data-bs-theme`,
  `data-g2ml-theme-pref`, `data-g2ml-contrast`, `data-g2ml-palette`, `data-g2ml-motion`.
- For "auto" the server prints light; a small inline script switches to dark before first paint
  when the device asks, and a `<noscript>` style sheet does it without scripts.
- The two API pages read the same choice without starting the application:
  `web/_includes/api_docs_display.php` (Redoc colours in `api/docs/redoc-theme.css`, Swagger in
  `api/docs/swagger/swagger-ui-theme.css`).
- g2my.link and lnks.page follow the device only, store nothing (D-079), and take their colours
  from `web/_functions/device_display.php`. A person's LinksPage keeps its owner's colours (D-080).

### CSS

- Use CSS custom properties (`--g2ml-*`) for all brand colours.
- Light values in `:root`; dark in `[data-bs-theme="dark"]` and in `@media (prefers-color-scheme: dark)`
  for "auto"; high contrast in `[data-g2ml-contrast="more"]` and `@media (prefers-contrast: more)`;
  colour-blind colours in `[data-g2ml-palette="cvd"]`; movement in `[data-g2ml-motion="reduce"]` and
  `@media (prefers-reduced-motion: reduce)`; Windows high contrast in `@media (forced-colors: active)`.
- **Never hardcode hex colours in rules** — always use `var(--g2ml-*)`.
- Contrast: text 4.5 to 1 and edges 3 to 1; with more contrast, 7 to 1 and 4.5 to 1. The unit
  tests work the colours out from the CSS (`tests/unit/display_colours_test.php`,
  `device_display_test.php`, `redoc_theme_test.php`).

### JavaScript (theme.js)

- `web/Go2My.Link/public_html/js/theme.js` stores nothing. It only follows the device while the
  colour scheme is "auto", and deletes the `g2ml-theme` item older releases left in local storage.

### Component Overrides

- Navbar: Always `data-bs-theme="dark"` (brand identity)
- Footer: Always `data-bs-theme="dark"` (brand identity)
- Main content area: Follows page theme

## ♿ Accessibility (WCAG 2.2 AA — Cross-Cutting; D-054, #337)

- Built-in from Phase 2 onwards, NOT retrofitted
- Semantic HTML5 elements (`<nav>`, `<main>`, `<aside>`, `<header>`, `<footer>`)
- ARIA landmarks on all layout sections
- Skip-to-content link on every page
- All form fields must have associated `<label>` elements
- Keyboard navigation: visible focus indicators, logical tab order
- Colour contrast: 4.5:1 normal text, 3:1 large text
- `prefers-reduced-motion` and `prefers-color-scheme` media query support
- Screen reader compatible (ARIA live regions for dynamic/AJAX content)
- Use accessibility helpers from `web/_includes/accessibility.php`

## 🌍 i18n / Translation (Cross-Cutting)

- ALL UI strings must use `__('key')` — NEVER hardcode user-facing text
- Translation keys: dot notation `page.section.element` (e.g., `home.hero.title`)
- Placeholders: `{name}` syntax — `__('greeting', ['name' => $userName])`
- Base language: English (en-GB)
- Interim translation: Google/Bing/AI widget (until formal translations in Phase 10)
- Support RTL languages (`dir="rtl"` on `<html>`)
- Date/time/number/currency formatting must respect locale

## 📁 Directory Naming

- Private dirs: underscore prefix (`_auth_keys`, `_includes`, `_functions`, `_libraries`)
- Web roots: `public_html`, `public_html_landing`, `public_html_redir`. There are no
  per-channel web roots: the live, alpha, beta and release-candidate copies are separate
  complete copies of `web/` on the server (#158, D-019; see `docs/DEPLOYMENT.md`)
- ⚠️ **Deliberate exception:** each component's per-component credential directory is
  `<Component>/.auth/` (dot-prefixed, not underscore) — renamed from `_auth_keys/` in 2026-07
  (#160) specifically so it sorts/reads as a hidden dotfile-style directory distinct from the
  shared, underscore-prefixed `web/_auth_keys/auth_creds.php` it includes. Do not "fix" it
  back to an underscore prefix; the two are intentionally named differently because they are
  different things (one shared file vs. three per-component thin includes).

## 📝 Documentation Emoji Vocabulary

Use these emojis consistently across all `.md` files:

**Status:** ✅ Complete · ⏳ In Progress · 🔜 Not Started · ❌ Blocked

**Section Headers:**
📋 Overview · 🚀 Features · 🛠️ Tech Stack · 📁 Structure · 🔒 Security · 🌍 i18n · ♿ Accessibility · 🗄️ Database · 📡 API · 🎨 Design/UI · 💰 Payments · ⚖️ Legal · 📦 Libraries · 🚢 Deployment · 🐛 Debug · 📝 Notes · 🔀 Routing · ⚙️ Settings · 🏢 Organisations · 👤 Users

**Changelog:** ✨ Added · 🔄 Changed · 🐛 Fixed · 🗑️ Removed · 🔒 Security
