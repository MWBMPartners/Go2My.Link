# 🧪 Go2My.Link — Test Harness

> A **lightweight, pure-PHP** test harness for Go2My.Link. No Composer, no
> PHPUnit — it runs anywhere PHP runs, including **Dreamhost shared hosting**.
> The first batch of tests are **characterization tests**: they pin down the
> code's *current* behaviour so future refactors are caught, rather than
> asserting aspirational behaviour.

## 📁 Layout

| Path | Purpose |
|---|---|
| `tests/bootstrap.php` | The micro-framework: `test()` registrar, assertion helpers, results collector. No external dependencies. |
| `tests/run.php` | Discovers and runs every `tests/unit/*.php` (**DB-free**). Exits non-zero on any failure so CI can gate. |
| `tests/run_integration.php` | Discovers and runs every `tests/integration/*.php` against a MySQL or MariaDB server from environment variables. Its first line names the server it reached (`Database server: 11.4.13-MariaDB-...`). **Skips cleanly (exit 0) when no DB is reachable.** |
| `tests/database_helpers.php` | Reads the `G2ML_TEST_DB_*` variables and opens the test database. Used by the runner above and by `scripts/ci-rendered-pages.php`, which serves the site as the tests do and saves its pages for the page checks (#341). |
| `tests/unit/` | DB-free tests: characterization tests of the function library, and checks that read the files under `web/` and fail the build when a house rule is broken (for example "No .php in web addresses" and "The polish check", below). |
| `tests/unit/session_start_decision_test.php` | #369: when a session is started now, later or never (the rule `g2ml_sessionStartDecision()`), the session-file check and the cache headers of a put-off start. |
| `tests/unit/request_origin_test.php` | #369: `g2ml_requestFromOurOwnPage()`, which decides whether the cookie banner's answer from a visitor with no session came from our own page (Sec-Fetch-Site, Origin, Referer). |
| `tests/unit/session_late_writers_test.php` | #369: reads `header.php`, `nav.php`, `cookie_banner.php` and `footer.php` and fails if one makes a form token for a visitor with no session, or the `csrf-token` meta tag returns. |
| `tests/unit/direct_access_guard_test.php` | Regression test for #198 — proves a library's direct-access guard now tells apart two files that merely share a name, by requiring the library in a real child PHP process with `SCRIPT_FILENAME` set the way Apache would set it. |
| `tests/unit/no_php_in_urls_test.php` | Check for #203 — fails the build when it finds a link, form target, redirect or JavaScript request in the shipping code under `web/` that points at an address ending in `.php`. See "No .php in web addresses" below. |
| `tests/unit/site_polish_test.php` | The polish check (#288) — fails the build on the parts of the standing polish rule a machine can read from the files. See "The polish check" below. |
| `tests/unit/decisions_register_test.php` | Check for #315 — the shape of `docs/decisions/`: numbers, required fields, complete lists, supersessions recorded both ways, and pointers in the assistants' entry files. |
| `tests/openapi_helpers.php`, `tests/unit/openapi_contract_test.php` and `tests/integration/zz_openapi_contract_429_test.php` | The API description (`openapi.yaml`, and the tables of `docs/API.md`) matches the code (#429). The unit file reads the source: routes, scopes, status codes, query and body field names, defaults and date shapes. The integration file calls the API and compares every reply with its schema; every operation must succeed and every described reply field must be sent. The helper reads only the parts of YAML and JSON Schema the description uses and refuses anything else. What is not covered is listed at the top of each test file. |
| `tests/integration/zz_api_shared_org_453_test.php` | #453 over real requests: a key of the shared `[default]` organisation cannot list, read, change or remove another person's link, and a taken QR code does not name it. |
| `tests/unit/api_shared_org_scope_test.php` | #453, no database: the handlers recognise the shared organisation whatever its capitals, and a shared-organisation key with no owner is limited to nobody's statistics, not to everybody's. |
| `tests/integration/zz_signin_lock_455_test.php` | #455: the sign-in lock. Known and unknown connections, a lock that has run out, the daily limits (also with stricter settings), a password reset or change, IPv6 blocks, and what happens when the counts cannot be kept or are busy. It mostly calls `loginUser()` directly; one test sends twenty wrong passwords at the same moment, each from its own PHP process running `tests/fixtures/signin_race_worker.php`, and checks only five were tried. |
| `tests/integration/zz_admin_restore_456_test.php` | #456: restoring a global administrator through the setup wizard, run as a browser would against a throwaway database: who is listed, what a restore session may not do, the record, the e-mails, the link never reaching a log, refusals (test copy, unusable account, record not writable), "Forgot password" leaving a waiting link alone, the page being printed before the notices, and the whole path after a breach response with e-mail broken (`tests/fixtures/server_restore_worker.php` sets the new password and signs in). |
| `tests/integration/zz_org_admin_restore_456_test.php` | #456: giving an organisation a new administrator (every refusal, every spelling of the shared organisation, the record, who is told), the member search, the time limit on notices, the two dashboard figures, and the written database steps for a second global administrator in `docs/DEPLOYMENT.md`. |
| `tests/integration/zz_global_admin_457_test.php` | #457: adding and removing global administrators (who may, which accounts, the last usable one, two removals at once from two processes using `tests/fixtures/global_admin_race_worker.php`, sign-ins ended, the record with logging off, who is told). Also the hold on erasing the only global administrator (#461: asking, the job, cancelling, over real pages), the limit on wrong current passwords when changing a password (#462) and on the delete-account page (#463), an erasure cancelled while it waits for the lock or after it has started (`tests/fixtures/erasure_race_worker.php`), cancelling and the timed job (#465), and the staff page's review points. |
| `tests/integration/zz_api_create_lock_439_test.php` and `tests/fixtures/create_limit_worker.php` | D-174: many create calls with one key at the same moment, each from its own PHP process, cannot go over the hourly limit; a busy key lock answers `503` `create_limit_busy`; the lock is let go after a success, a refusal and a full hour. |
| `tests/integration/zz_api_idempotency_440_test.php` and `tests/fixtures/idempotency_worker.php` | #440, the `Idempotency-Key` header: one link for a repeated create, the refusals, two claims at the same moment, a call that stopped part-way, a database without migration 067, the 24-hour emptying, emptying on link and account erasure, a connection lost while a link is saved (forced with a database trigger), replaying a finished call without the lock, and blanking the fingerprint when a name is freed. |
| `tests/integration/zz_api_sync_441_test.php` and `tests/fixtures/switch_on_worker.php` | #441: finding a link by QR code, `updated_since` (a click is not a change), the dates, switching on and off, a staff block saved between the read and the write (or just after the first read), the link limit when full or busy, and seed 145's words. |
| `tests/integration/zz_api_example_442_test.php` and `tests/fixtures/api_rewrite_router.php` | #442: the integration guide's PHP example runs against the test copy, makes one link however often it is run, changes it, finds a QR link and refuses plain HTTP. |
| `tests/unit/org_load_fault_test.php` | #451: the dashboard's organisation pages say "try again" (`503`) on a database fault and "not found" only when there is no such organisation. |
| `tests/integration/zz_api_inputs_454_test.php` | #454 over real requests: a too-long bulk title, impossible dates and the `after`/`limit` messages. The date rules are also in `tests/unit/analytics_validation_test.php`. |
| `tests/integration/zz_link_erasure_447_test.php`, `tests/unit/link_erasure_test.php` and `tests/unit/link_erased_readers_test.php` | #447, erasing a short link: real requests for what is removed and refused, the redirect lookup, faults forced with database triggers, the lock and four calls at once, the history clearing and the site without migration 064. The readers test fails when a PHP file names `tblShortURLs` without saying what happens to an erased link. `tests/unit/sql_file_lists_447_test.php` fails when a schema or seed file is missing from the lists in `docs/DEPLOYMENT.md` or `docs/MIGRATION_PLAN.md`. |
| `tests/integration/zz_update_mail_460_test.php` and `tests/fixtures/update_mail_worker.php` | #460: one request, in its own process, reports an install; the e-mail reaches the mail program. |
| `tests/integration/zz_invitation_limits_466_test.php` | #466: the hourly and daily limits on organisation invitations, for an organisation and for a person; cancelled ones count; a busy lock sends nothing. |
| `tests/integration/zz_create_unknown_467_test.php` | #467: real requests; the home page form (signed out and in) and the dashboard create page after a lost connection, forced with a database trigger. |
| `tests/integration/zz_link_erasure_459_test.php` | #459: a history pass straddling the end of the ten-minute wait (held with a table lock in a second process), a code shaped like an API key, and the shared organisation's logged calls. |
| `tests/integration/failure_pages_test.php` | Real requests for #292: the 500 page with nothing half-built, `503` with `Retry-After` when the database is unreachable, and lists sent where text is expected. Does not cover Apache's own `.htaccess` answers. |
| `tests/integration/session_only_when_needed_test.php` | #369 over a real web server: plain pages leave no session file and no cookie; the banner's answer with no session needs our own page; pages with a form make one; a stale cookie leaves no file; the dashboard and g2my.link still start one. Does not sign anybody in. |
| `tests/integration/` | DB-backed tests against a real MySQL or MariaDB database: the redirect lookup (`sp_lookupShortURL`), sign-in and registration, API keys and endpoints, analytics, LinksPage, data export, scheduled jobs, custom domains, pricing and more. |
| `tests/integration/legacy_data_move_test.php` | The old MWlink data move (#317), end to end: the installer's own import into a database with a made-up name, the old tables from the fixture below in another, then the check, the move, the verification, a second run, an updated export, and the check stopping on broken old tables. Creates and drops its two databases. |
| `tests/integration/old_source_copy_test.php` | The copier for the old MWlink tables (L5 of the installer live-import plan, #383): copies the invented 2026-12-08-shaped fixture from one throwaway database to another on the same server (standing in for two servers) and checks that a full copy equals the old tables, a cut-off batch leaves nothing behind and resumes to the same result, running again adds nothing twice, "Bring newer records" picks up new and changed rows, vanished rows are counted not removed, and emptying at Finish leaves nothing of the copy. The real two-server tests are `tests/two_server/` (below). Its pure parts are in `tests/unit/old_source_copy_test.php`. |
| `tests/unit/sql_runner_test.php` | The new SQL statement reader and safety scan (W1 of the install and upgrade plan, #383; `web/_functions/setup/sql_runner.php`): awkward inputs (quotes with escapes and doubled quotes, `--`, `#` and `/* */` comments, executable comments, `DELIMITER`, semicolons in strings and procedure bodies, empty statements, a missing final semicolon, Windows line endings, a byte-order mark), then EVERY `.sql` file under `web/_sql` is read and checked (statements found, none starting with a comment fragment, repeatable, and the statements put back together hold the same words as the file, compared by a second independent comment-stripper). Also the plain error sentences, statement kinds, the safe stopping points and session-setting replay (what a new connection loses), the refusal of carry-on-after-error, a 5 MB speed check, and the dangerous-statement scan with every kind it reports. Round three: lists are classed stateless (cut and resumed on a fresh connection, plain session settings replayed) or stateful (run whole, refused above `hardCap`); the scan has the added kinds, `scan_failed`, and a 1 MB ALTER check. |
| `tests/integration/sql_runner_test.php` | The new SQL runner on a real database (W1, #383): runs the real schema, procedure and seed files into throwaway databases and compares the result with the command-line import (tables, columns, indexes, procedure bodies, setting and wording keys) and with the installer's old splitter (row counts); stop-and-resume gives the same result; a failing statement gives a plain sentence with no value; `USE` and `CREATE DATABASE` are skipped; the time limit; a `CALL` with several result sets; a `CALL` that fails late; a run cut inside a transaction goes on to its end and resumes on a NEW connection, with the file's session settings set again; row-by-row hashes compared with a command-line-client import (name it in `G2ML_W1_REFERENCE_DB`, else the old splitter's); `G2ML_W1_RUNNER_FILE` loads another copy of the runner so the test can be shown to fail. Creates and drops its own databases. Round three: lists are classed stateless (cut and resumed on a fresh connection, plain session settings replayed) or stateful (run whole, refused above `hardCap`); the scan has the added kinds, `scan_failed`, and a 1 MB ALTER check. |
| `tests/unit/old_import_gate_test.php` and `tests/integration/old_import_gate_test.php` | Who may run the old-data import (owner decision D-134; `web/_functions/setup/old_import_gate.php`). The unit file is the decision table with no database (first install yes or no, global administrator yes or no, password fresh or stale, unknown facts, lock file states, staff, suspended, switched-off, locked-out and erased accounts, the fixed refusal sentence). The database file runs the gate on a real server in its own throwaway database (MySQL 8.4 and MariaDB 11.4): allowed and refused cases, a missing table and a closed connection, and a before-and-after checksum showing every refusal changed nothing. The command-line side is in `tests/two_server/08_command_line_test.php`. |
| `tests/fixtures/legacy_mwlink_fixture.sql` | **Invented** data in the shape the move scripts assume the old MWlink tables have (no real person, link or key). Its columns must match the list `web/_sql/dry_run.sql` checks; `tests/unit/legacy_data_move_test.php` fails when they do not. |
| `tests/fixtures/legacy_mwlink_2026_12_08_shape.sql` | **Invented** data with the table definitions (names, column types, keys, MyISAM and utf8mb4_unicode_ci, TIMESTAMP dates) of the old MWlink export of 2026-12-08. No real row, name, address or key. `tests/unit/legacy_data_move_test.php` checks it against `dry_run.sql`'s column list and the invented-only rules. Loaded by the database tests of `tests/integration/old_source_copy_test.php` and by the two-server tests in `tests/two_server/`. |
| `tests/two_server/` and `tests/run_two_server.php` | The **two-server tests** for the installer's live import (work item L6, #383): real encryption with a self-signed certificate, the read-only protection against a database user that may write, resuming, the whole stage over an old and a new server, "two routes, one result", the private-address rule, the whole installation and old-data import through the setup wizard's page (`09_wizard_test.php`, #389, which also checks the maintenance hold through it, #383 W5), the checked connection to the new server (`g2ml_oldSourceOpenEncrypted`) and the real command-line program `web/_sql/move_old_data.php` run as a child process (`--copy-from-old --then-move`, `--finish`, the new-server encryption defaults, the refusals). They need TWO separate database servers, so `tests/run.php` and `tests/run_integration.php` never look in that folder and `tests/run_two_server.php` skips cleanly (exit 0) when the servers are not there. Started by `scripts/test-two-server.sh`; see "Running the two-server tests" below. |
| `tests/unit/maintenance_test.php` and `tests/integration/maintenance_test.php` | Maintenance mode (W5, #383; `web/_functions/maintenance.php`). The unit file: the flag file (times, damage, expiry), which requests are refused and which carry on, `Retry-After`, and the wizard's button. The integration file serves a temporary live copy and checks real requests: pages show, forms and API writes answer 503, short links and `lnks.page` carry on, and the pause ends by switch or by time. It does not send e-mail or cover Apache. |
| `tests/unit/ledger_test.php` | The pure parts of the upgrade ledger and run lock (W3, #383; `web/_functions/setup/ledger.php`): the file checksum (line endings and byte-order mark ignored), step names, the cleaning of the one stored sentence, the decision table for a step, and that schema 060, migration 060 and undo 060 agree and follow the rules. |
| `tests/integration/ledger_test.php` and `tests/fixtures/ledger_race_child.php` | The ledger and run lock on a real database (W3, #383), in throwaway databases: step states, no statement text or value stored, baseline adoption that never overwrites, interrupted detection, the lock with two connections, heartbeat renewal, stale takeover, four separate PHP processes racing for one stale lock (exactly one wins; the fixture is the child they run), migration 060 twice, undo 060 removing only its own tables, and schema, migration and the library ending in the same shape. |
| `tests/unit/plan_engine_test.php` | The pure parts of the plan engine (W4, #383; `web/_functions/setup/plan_engine.php`). No database. The plan built from tables of record states: a fresh install (one "install" phase), every state a step can be in (new, applied, a migration whose file changed after it ran, a seed or procedure offered again, started, cut off, failed), adoption by the checks, cut-off steps (wait while the server runs them, a person when the server's list cannot be read, recorded as done when the check holds, run again only when safe), carrying on its own cut file only with a valid resume, failed steps retried from the right place, a person's decision used only where one is asked for, a test copy (only the steps that add; everything that depends on a waiting step waits too), the before-code and after-code phases, the link-making pause for 044, the automatic steps kept apart from those waiting for an administrator (D-129), the data move and actions never run, when a run has anything to write, the time allowance, the options, the copy's folder, the marker comment (it changes nothing the runner decides about any of the 1,000-plus real statements), plans from the REAL list, and a scan of the engine's own source (no shorthand, no request data, no printing, no file writing). |
| `tests/unit/setup_wizard_access_test.php`, `tests/integration/setup_wizard_access_test.php` and `tests/setup_wizard_harness.php` | Who may open the setup wizard (W7a, #383; `web/_functions/setup/wizard_access.php` and `web/Go2My.Link/_admin/public_html/setup/index.php`). The unit file: the decision table for the way in (install code, sign-in, unlock, recovery, refused) with every refusal (plain HTTP, a test copy, a lock file or count of guesses that cannot be read); the sign-in rules; the session's time limits; the counting of wrong guesses (including the lock after 20 wrong passwords in an hour or 60 in a day); the install and recovery code files (private, made once, used once, planted links never followed); the page's headers and its folder's `.htaccess`; and the page itself, run as a browser would in a child PHP process on a temporary copy of the folder layout (the harness file). The database file (MySQL 8.4 and MariaDB 11.4, throwaway databases `g2ml_swa_...` with tables made LIKE the real ones): which accounts count as usable global administrators, the sign-in by user name or e-mail address, the page's sign-in and its limits, the lock after twenty wrong passwords and unlocking it, a signed-in person put out when the account is suspended, a test copy, the caller's mysqli reporting mode put back, and a checksum showing no refusal changed a row. The page runs need `shell_exec()` and skip loudly without it; the page-and-database runs also skip loudly when the test server is reached by a socket. |
| `tests/integration/plan_engine_test.php` | The plan engine on a real database (W4, #383), in throwaway databases named `g2ml_w4_...`: a fresh install through the engine matches the command-line import (structure, procedure bodies, setting and wording keys, and a hash of every row of every table; name a client-filled reference in `G2ML_W4_REFERENCE_DB`, else one filled by the W1 runner is used); the record afterwards; the probe checks (including `indexColumn` and `noRow`) and every real probe holding on a fresh install; a second run changes nothing in either mysqli reporting mode and puts the caller's mode back; stopping after three steps and cutting files every 5 statements, carried on on a NEW connection each time, gives the same database; an older database (migrations 056 to 059 undone, record dropped) adopted by the checks and brought to the shape of a fresh install; a test copy applying only the steps that add, with every row that was there unchanged; two runs on two connections (the lock refuses the second; a stale run taken over only when asked); a step failing part way (plain sentence, carried on from the failed statement after the cause is fixed); cut-off steps (wait while the server runs one, then run again, recorded as done, or left for a person, then "run again"); and a resume not trusted once the run has renewed since the pause. |
| `tests/integration/same_result_upgrade_test.php` and `tests/fixtures/older_install_9f58807/` | The "same result" test (W10, #383). The fixture folder holds the schema, procedure and seed files **exactly as they were at commit 9f58807** (4 June 2026), copied with `git archive` and never edited: that commit added the first web installer, so it is the oldest database anybody could have installed the supported way, and nothing has been released since. The test builds that older database the way the old installer did (schema, procedures, seeds; no migrations), adds a few **invented** rows (a person, a link, a pending invitation), checks the engine's plan (only 044 asks a person, to pause link-making), runs the upgrade, checks the invented rows came through unchanged, then compares the result with a fresh install of today's files: structure (tables, columns by name, indexes, foreign keys, CHECK rules, triggers, views, routines and their bodies; comments left out) and every row of every table matched by its natural key (a unique key with no AUTO_INCREMENT number and no column that may be NULL; two rows sharing a label stop the test; row counts compared; date-times compared as set or NULL), proved first on a small invented pair of databases. A short list of known, reported differences is written in the test; any other difference fails it, and so does a known one that has gone. Takes about 5 seconds; throwaway databases are named `g2ml_w10_...`. |
| `tests/unit/steps_manifest_test.php` | The list of database steps, `web/_sql/steps.json`, and its library `web/_functions/setup/steps_manifest.php` (W2, #383). No database. Checks that every `.sql` file in `schema/`, `procedures/`, `seeds/`, `migrations/` and `web/_sql` itself is listed exactly once (undo files never), that no entry names a missing file, the fixed order and every "must run after", and that the data move's order is the one `move_old_data.php` uses. Then the static safety scan of every listed file: the changing or dangerous statements it holds must be exactly the kinds its entry allows by name (so a new kind reported by the W1 scan fails until it is listed with a reason), a sharedSafe file holds none, a rerunnable file holds nothing that fails on a second run and explains every change. Also pins facts from `docs/DEPLOYMENT.md` (009, 010, 019 not rerunnable; 052 an action; 018 part 2 unreadable as SQL; 103, 107, 117 and 004 replace wording) and tests the loader and the scanner on invented lists and SQL. Also checks each entry's probe (the read-only "has this already run?" check: only the fixed kinds, plain names, never SQL; required for every step that cannot simply run again or that changes existing data; every name and value it looks for is written in its own file), its "touches" list (at least every table the scan finds the file writing to), "automaticallyApplicable" (only for steps that add new wording or their own new tables), and the second run of migration 044 after the code, with link-making paused. Pinned facts carry their reasons as messages (013 and 016 never rerunnable; 049, 098 and 099 never sharedSafe; 104 and 044 phases; the data move after the migrations it needs), and each pin is flipped in an in-memory copy of the list to prove the checks catch it. It cannot show that the steps give the same database as a fresh install, nor that a probe gives the right answer on a real database; that needs a database (W10). |

## 🧩 Assertion helpers

Available inside any `test('name', function () { ... })` body:

- `assert_true($condition)` / `assert_false($condition)` — strict boolean check.
- `assert_same($expected, $actual)` — strict `===` equality.
- `assert_not_same($expected, $actual)` — strict `!==` inequality.
- `assert_throws($callback, $expectedClass = null)` — the callback must throw (optionally of a given class).
- `assert_contains($needle, $haystack)` — substring check.
- `assert_json_same($expectedArray, $storedJson)` — a JSON value read back from the database holds
  exactly the expected keys, values and types, and nothing else. Use it instead of comparing the
  text: MySQL rewrites stored JSON into its own form (spaces, key order) and MariaDB keeps it as
  written, so the text differs between the two while the data is the same (#330).

Each accepts an optional final `$message` string for context.

## ▶️ Running the unit suite (no database needed)

```bash
php tests/run.php
```

Prints a `PASS`/`FAIL` line per test and a summary such as `1069 passed, 0 failed`.
Exits `0` when everything passes, `1` if anything fails.

Two tests in `tests/unit/link_destination_test.php` look up host names (one
looks up `example.com`, the other `en.wikipedia.org`), so the unit suite needs
working DNS. GitHub's CI has it. In a container where host names do not
resolve, those two fail even though the code is fine; give Docker the
addresses by hand, for example
`docker run --rm --add-host example.com:93.184.215.14 --add-host en.wikipedia.org:185.15.59.224 -v "$PWD":/app -w /app g2ml-php:8.5-test php tests/run.php`
(check the current addresses first, from a machine that can look them up).

One test in `tests/unit/csrf_token_pool_test.php` (#291) runs the cookie banner's script,
`js/cookie-consent.js`, with `node` to check the security token its fallback form sends. It runs
only where `node` is installed and prints `SKIPPED: node is not installed` elsewhere. The Docker test
images have no `node`, so on them only the text checks of that script run.

### 🐳 Running on PHP 8.4, 8.5 and 8.6 in Docker (#308)

The code is tested on PHP 8.4, 8.5 and 8.6 (8.4 is the minimum).

- **The test image.** The stock `php:8.x-cli` images lack the `mysqli` extension, and the 8.6
  release-candidate image also lacked `mbstring`; the site needs both. Build one image per version
  from `tests/docker/Dockerfile`, which adds whichever is missing and stops if either is still
  absent: `docker build -q -t g2ml-php:8.5-test --build-arg PHP_TAG=8.5-cli - < tests/docker/Dockerfile`.
- **The runner for all three versions.** `sh .claude/programme/run-tests.sh all` builds the images,
  then runs the strict lint and the unit suite on each version, then the database suite on each
  version against each database engine in turn, and prints a final `OVERALL exit=N` line.
  `G2ML_PHP_VERSIONS` picks the versions (default `8.4 8.5 8.6`); `G2ML_PHP_ADVISORY` names versions
  that are reported but cannot fail the run (default none).
- **Both database engines (#330).** The live host runs MariaDB, so the database suite runs against a
  fresh MariaDB 11.4 container as well as a fresh MySQL 8.4 one, each started with
  `utf8mb4_unicode_ci`. `G2ML_TEST_DB_ENGINES` picks the images (default `mysql:8.4 mariadb:11.4`);
  for example `G2ML_TEST_DB_ENGINES=mariadb:11.4` runs MariaDB only. The runner uses whatever image is
  already on the machine and downloads one only if it is missing. The result files in `/tmp` carry the
  engine in their names, for example `/tmp/g2ml-test-mysql_integ_8.4_mariadb-11.4.txt`. A test whose
  expected answer differs between the engines in a way the product does not depend on (the error number
  for a broken CHECK rule, the way JSON text is given back) expects the right answer for the engine it is
  on — `g2ml_test_db_is_mariadb($db)`, in `tests/run_integration.php`, says which — and never skips the
  check. CI runs the database suite on MariaDB too, in `.github/workflows/mariadb-import.yml` (PHP 8.4
  only); `ci.yml` runs it on MySQL.
- **Settings for the runner.** `G2ML_DOCKER_EXTRA_ARGS` is added to every `docker run`, for example
  `--add-host example.com:93.184.215.14` where host names do not resolve.
  `G2ML_TEST_DB_CONTAINER` and `G2ML_TEST_NET` rename the database container and the Docker
  network, so two runs can go at the same time (with the fixed default names, two runs remove each
  other's database). `G2ML_TEST_DB_ENGINES` lists the database servers to run the database suite on, one after the other
  (default `mysql:8.4 mariadb:11.4`); `G2ML_TEST_DB_ENGINES=mariadb:11.4` runs it on MariaDB only, which Dreamhost runs (#317).
  On 2026-11-28 that gave 314 passed and 5 failed on MariaDB: every #317 test passed, and the five
  failures are in older tests that assume MySQL's JSON spacing, MySQL's error number for a refused
  check, and MySQL's `DROP CHECK`.
- **The strict lint.** `sh scripts/php-lint.sh` runs `php -l` with every notice switched on and
  fails on any syntax error, deprecation, warning or notice. A plain `php -l` prints a deprecation
  but still exits 0.
- **Deprecation notices fail tests.** A deprecation raised while a test runs counts as a failure and
  is printed as `DEPRECATED`. A notice hidden with `@` is ignored.

The unit runner defines throwaway encryption constants (`ENCRYPTION_SALT`,
`ENCRYPTION_KEY_SECONDARY`) of valid length **before** loading any application
file, and initialises `$_SESSION` as a plain array so the CSRF helpers work
without an active PHP session. It never touches `web/_auth_keys`.

## ▶️ Running the integration suite (needs a MySQL or MariaDB test database)

The integration runner reads its connection details from environment
variables. If it cannot connect, it prints `SKIPPED (no test DB)` and exits
`0` — it never hard-fails merely because a test DB is unconfigured. So a
result is only worth something if its first line is `Database server: ...`,
naming the engine and version it actually ran against.

| Variable | Meaning | Default |
|---|---|---|
| `G2ML_TEST_DB_SOCKET` | Unix socket path (preferred locally) | *(none)* |
| `G2ML_TEST_DB_HOST` | Host name (used when no socket) | `127.0.0.1` |
| `G2ML_TEST_DB_PORT` | Port (used with a host) | `3306` |
| `G2ML_TEST_DB_NAME` | Database / schema name | `mwtools_Go2MyLink` |
| `G2ML_TEST_DB_USER` | User | `root` |
| `G2ML_TEST_DB_PASS` | Password | *(empty)* |

### One-liner: stand up a throwaway MySQL, import, run, tear down

The MySQL Unix-socket path has a hard length limit (~103 characters), so put
the **socket** in a short directory (e.g. under `/tmp`) even if the data
directory lives elsewhere.

```bash
# 1. Pick a short directory for the socket + a data directory.
WORK="$(mktemp -d /tmp/g2ml_it.XXXX)"
DATADIR="$WORK/data"
SOCKET="$WORK/m.sock"
MYSQLD=/opt/homebrew/opt/mysql/bin/mysqld
MYSQL=/opt/homebrew/opt/mysql/bin/mysql
MYSQLADMIN=/opt/homebrew/opt/mysql/bin/mysqladmin

# 2. Initialise and start (no networking needed; socket only).
"$MYSQLD" --no-defaults --initialize-insecure --datadir="$DATADIR"
"$MYSQLD" --no-defaults --datadir="$DATADIR" --socket="$SOCKET" \
          --pid-file="$WORK/m.pid" > "$WORK/mysqld.log" 2>&1 &
until "$MYSQLADMIN" --no-defaults --socket="$SOCKET" -u root ping >/dev/null 2>&1; do
  sleep 1
done

# 3. Import the schema (in numeric order) then the stored procedures.
for f in web/_sql/schema/*.sql; do
  "$MYSQL" --no-defaults --socket="$SOCKET" -u root < "$f"
done
for f in web/_sql/procedures/*.sql; do
  "$MYSQL" --no-defaults --socket="$SOCKET" -u root < "$f"
done

# 4. Export the DSN and run the integration suite.
export G2ML_TEST_DB_SOCKET="$SOCKET"
export G2ML_TEST_DB_NAME="mwtools_Go2MyLink"
export G2ML_TEST_DB_USER="root"
export G2ML_TEST_DB_PASS=""
php tests/run_integration.php

# 5. Tear down.
"$MYSQLADMIN" --no-defaults --socket="$SOCKET" -u root shutdown
rm -rf "$WORK"
```

The integration tests seed only the minimum they need (the `free`
subscription tier, the `[default]` organisation, and a few `tblShortURLs`
rows) and clean up their own rows on each run, so they are repeatable against
the same database.

## ▶️ Running the two-server tests (needs Docker)

`sh scripts/test-two-server.sh` runs the tests in `tests/two_server/` against two separate database servers
on one private Docker network, for each pair of engines in `G2ML_TS_PAIRS` (default: MySQL 8.4 to MySQL
8.4, MariaDB 11.4 to MySQL 8.4, MySQL 8.4 to MariaDB 11.4, MariaDB 11.4 to MariaDB 11.4; the middle two are
the mixed pairs; the pair is written OLD,NEW). It starts three servers: the OLD one (a self-signed
certificate made for the run, and its own clock zone of +05:00), the NEW one (the same certificate, which
names both servers) and a PLAIN one that offers no encryption at all. Then, for each PHP version in `G2ML_PHP_VERSIONS` (default `8.4`), it runs
`tests/run_two_server.php` in a PHP container on the same network. It prints a final `OVERALL exit=N` line.

- Every container (with its storage volume), the network and the temporary certificate folder it makes are
  removed when it ends, also when it is stopped. Only the names starting `G2ML_TS_PREFIX` (default
  `g2ml-ts`) are touched.
- A result is only worth something when its output has the `Old server:` and `New server:` lines (the script
  checks this). The result files are `/tmp/g2ml-ts_<php>_<old>_to_<new>.txt`.
- All data is invented. The tests make databases and database users with made-up names and drop them at the
  end.
- Run by hand (for example against servers you started yourself): set `G2ML_TS_OLD_HOST`, `G2ML_TS_OLD_ROOT_PASS`,
  `G2ML_TS_NEW_HOST` (root, no password), optionally `G2ML_TS_PLAIN_HOST` / `G2ML_TS_PLAIN_ROOT_PASS` and
  `G2ML_TS_CA_FILE` (the old server's certificate file), then `php tests/run_two_server.php`.
- Not covered, because the test servers cannot show it: the real Dreamhost servers (see the plan's list of
  what only the real host can show), error 1130 ("this server is not allowed"; it needs a server with no
  account that matches the caller, which the standard images do not allow), and the wizard screens (work
  item L7).

## 🔍 Linting

Every PHP file under `tests/` passes `php -l`:

```bash
find tests -name '*.php' -print0 | xargs -0 -n1 php -l
```

## 🔒 No .php in web addresses

The owner's standing rule: no link, form target, redirect or background
request anywhere in the product may point at an address ending in `.php`.
It must use the clean address the router registers instead (for example
`/help/api`, never `/help/api/index.php`). Two reasons: it tells a stranger
what the site is built with, and it is often simply broken — many hosting
setups answer "page not found" for any address ending in `.php`, and the
page the link sits on looks completely normal, so nobody notices until
someone clicks it.

`tests/unit/no_php_in_urls_test.php` (#203) checks this automatically, as
part of the normal `php tests/run.php` run and therefore of CI. It reads
every `.php`, `.js`, `.html`, `.htm` and `.htaccess` file under `web/`
(skipping the vendored-library, backup and upload folders, and the top-level
SQL and JSON-Schema folders, none of which are web pages) and looks for five
things: an `href`/`action`/`src`/`formaction` attribute, a PHP
`header('Location: ...')` redirect, a JavaScript `fetch`/`open`/`location`
call, a quoted string starting with `/` and ending in `.php` (a helper
function's own `return` value, say), and an *external* `.htaccess` redirect
(a `RewriteRule` carrying an `R` flag, or a `Redirect`/`RedirectMatch`
line). A plain `RewriteRule` with no `R` flag is an internal, server-side
rewrite the browser never sees (`index.php` behind a clean URL, say) and is
deliberately not flagged, and neither is a quoted `require`/`include` file
path.

**Reading a failure.** Each failing line is printed as `path:line: <address>`
— for example `web/Go2My.Link/public_html/some-page.php:42: /old/page.php`
(a made-up example, not a real finding). Fix it by pointing the link, form,
redirect or request at the clean address the router already registers for
that page, the same way every other link on that page does.

**Adding an allow-list entry.** Occasionally a matched value is not actually
a web address — a code example inside a string literal, say. Add one entry
to the array returned by `_g2mlNoPhpTestAllowList()` in the test file, with
the exact file path, the exact matched text, and a plain-English reason. An
entry covers every occurrence of that exact text in that one file, and
nothing else.

## 🐛 Who sees debug output

`tests/integration/debug_access_test.php` (#319) copies `web/` to a temporary
folder, serves it with PHP's built-in web server with on-screen errors switched
on, and asks for real pages as a stranger, an ordinary user and a global
administrator, including with deliberately broken pages and with the database
unreachable. `tests/unit/debug_access_test.php` checks the `.htaccess` and
`.user.ini` files, which that server does not read.

## 🔎 The polish check

Standing rule 14 in `.claude/memory/working-rules.md` says nothing a visitor
sees may look thrown together. `tests/unit/site_polish_test.php` (#288) checks
the parts that can be read from the files, as part of the normal
`php tests/run.php` run and therefore of CI. It fails on:

- a preview hosting address (Vercel, Netlify, Heroku, ngrok, Glitch, Replit),
  or "lorem ipsum", in shipped code;
- a copyright year written as fixed numbers after a © sign;
- a main-site or dashboard page that sets no title or no description of its own;
- a `console.log`, `debugger` or `alert()` in the site's own JavaScript;
- a development file (notes, backups, dumps, logs, archives, `phpinfo.php`,
  `.env`) inside a web root.

Its opening comment lists the other tests that check the rest of the rule
(share tags and sitemaps, error pages, form feedback, contrast and focus,
library fallbacks, clean page source). It reads files only: layout at
different screen widths, console errors and dead buttons still need the
browser run the rule describes.

## 🏠 House rules

Test code follows the same rules as the rest of the codebase: full
`if/else`/`for` with Allman braces, no shorthand notation (no ternary, Elvis,
`||`-default, braceless `if`, short-echo, or short-open-tag), and British
English throughout.
