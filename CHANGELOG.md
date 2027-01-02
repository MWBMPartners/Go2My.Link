# 📝 Go2My.Link — Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### 🧪 Database imports and safety checks (#397, #395, #313)

- The test, CI and rehearsal database imports now always read the SQL files as UTF-8, so text with accents, dashes or non-Latin letters
  is no longer stored garbled (#395).
- A test no longer reads an error message from a sign-in step that succeeded (#397).
- A test now fails when a function file has no block that stops it being opened directly in a browser, and
  `form_refill.php`, which had none, has one (#313).

### 🔒 The API test page: a known fault in one library fixed (D-162)

- The Swagger UI file we build now carries `js-yaml` 4.3.3 instead of 4.3.2 (GHSA-2xrw-5p2q-h55j).

### ✅ Automatic checks now fail on a finding (#341)

- The JavaScript, CSS, HTML, licence, library, coverage, built-page and PHP security checks no longer
  only warn: each had a clean run (D-117). Page speed still only warns.

### 💬 A missing sentence no longer shows as its key name

- Where the code fetches a sentence with `g2ml_words()` and there is no translation (its seed file is not
  applied, or the database cannot be read), people now see the English built into the code, not a name such as
  `links.create_unknown`. Sentences fetched with `__()` still show the key name.

### 🧽 Erasing a link: three small gaps closed (#459)

- A history pass that started just before the ten-minute wait ended could lose the one walk back over the
  request log.
- A refused create for a code shaped like an API key is now found and emptied, although the log hides the code.
- In the shared `[default]` organisation, only the link owner's own logged calls are emptied; other people's
  are kept.

### 🔌 Create forms no longer just say "try again" after a lost connection (#467)

- If the database connection is lost while a link is being saved, the link may exist. The home page form and the
  dashboard create page now say that the save could not be confirmed, and tell signed-in people to check their
  list of links first. The home page's script gets `500` (not `422`) then, and the place taken under the
  home page's limit is kept.
- To apply: seed `147_create_unknown_words.sql`. Without it the same English, built into the code, is shown.

### ✉️ Organisation invitations are limited (#466)

- Inviting, cancelling and inviting again could send e-mail to any address without end. Now an organisation,
  and a person across organisations, may each send at most 20 invitations in any hour and 50 in any 24 hours.
  Cancelled ones count. Nothing is deleted. The four numbers are settings (`org.invitations_per_hour`,
  `org.invitations_per_day`, `org.invitations_per_person_per_hour`, `org.invitations_per_person_per_day`);
  0 switches one off; a blank or bad value keeps the number above.
- To apply: seed `146_invitation_limits.sql`. The limits and the English messages work without it; it is needed
  to change the numbers or the words.

### 📧 The e-mail after an install now sends (#460)

- After an install from the staff Updates screen, the global administrators were never e-mailed: the send ran
  after the database connection had been closed. It is now the dashboard's last step, after the page.

### 🔐 The setup wizard's sign-in also locks after 60 wrong passwords in a day (#458)

- 🔒 The setup wizard's sign-in now also locks after 60 wrong passwords in a day from anywhere, as well as after 20
  in an hour. That stops slow guessing from many addresses, which the hourly count alone never caught.
- 🔒 Wrong passwords are remembered for a day and wrong codes for an hour.

### 🔌 A guide for our own apps (#442)

- `docs/API_INTEGRATION.md`: how to hold keys, when to retry, privacy, keeping in step, test sites and the
  CueRCode set-up, with a small PHP example in `docs/examples/`. The lint and house-style checks now cover the
  examples.

### 🔎 API: what an app needs to stay in step (#441)

- `GET /urls` can find a link by its QR code (`qr_external_uuid`, `qr_external_id`) and list what changed since a
  time (`updated_since`). Changing only a link's tags now counts as a change; a click does not.
- `PUT /urls/{code}` can switch a link on or off (`is_active`) and set or remove its start and end dates. Switching
  on keeps to the limit on switched-on links and never undoes a staff block; a refused call saves nothing.
- **Keys that already have `urls:write` gain these:** switching links off and on again, and setting dates. Before,
  only a key with `urls:delete` could switch a link off. Check which of your keys hold `urls:write`.

  | Permission | What it now allows |
  | --- | --- |
  | `urls:write` | Create links, change them, set their dates, switch them off and on again |
  | `urls:delete` | Switch a link off (as before) |

- A `PUT` that only switches a link on now answers `409` when staff blocked it while the call was running.
- To apply: seed `145_api_write_scope_words.sql` (the API help page's words for `urls:write`; your own edit is
  kept).
- `POST /urls` and bulk rows accept `start_date` and `end_date`. Link replies carry `blocked_by_staff`, and list
  items carry the dates. Dates sent to the API may end in `Z` (the statistics routes too).
- Migration `068_link_updated_index.sql` adds an index for the "what changed" list.

### 🔁 API: a create can be repeated safely (#440)

- `POST /urls` and `POST /urls/bulk` take an optional `Idempotency-Key` header. Sending the same call again with
  the same value within 24 hours gives the same answer, marked `Idempotency-Replayed: true`, and makes nothing
  new. A different call with a used value is refused (`409`), and so is a repeat while the first is still running
  or when it stopped part-way.
- A database connection lost while a link is being saved is no longer treated as "nothing saved": the create
  answers `500` `create_outcome_unknown` (a bulk row carries that name), and the value stays taken, so a repeat
  cannot make a second link.
- A finished call is replayed from its row, so two repeats at once are both answered, and a repeat writes no
  duplicate-key line in the server log. The request's fingerprint is blanked when a value is freed.
- The stored reply is emptied after 24 hours, when its link is erased, and when the account is erased. Rows are
  kept. Needs migration `067_api_idempotency.sql`; without it, a call that sends the header gets `503`.

### 🔑 API keys: people are told when one is made or withdrawn (#438)

- Making or withdrawing a key on the dashboard is written to the activity log (kept whatever the logging and
  Do Not Track settings say) and e-mailed to the organisation's active administrators; for the shared
  `[default]` organisation, only to the key's owner. Neither holds the key. A failed e-mail changes nothing.
  At most 20 new keys and 20 withdrawals are e-mailed about in one clock hour for each organisation (each
  owner in `[default]`); the last one says until when (the end of that hour, in UTC), and every one is still
  recorded. If a record cannot be written, its e-mail is sent whatever the count. Line breaks and control
  characters in a key's name become a space in the e-mail.
- A withdrawn key now keeps when it was withdrawn and by whom. Withdrawing it again changes nothing. The date
  is in the owner's copy of their data. Erasing an account dates a kept key and takes its name out of these
  records.
- To apply: migration `066_api_key_withdrawal.sql` and seed `144_api_key_notice_words.sql`.

### 🛑 The only global administrator is not erased (#461, D-173), and password changes are limited (#462)

- A global administrator who is the only one that can be relied on may still ask to be erased. The request is
  accepted and they are told to appoint another first; it is carried out once they have. They can still cancel.
  The timed job counts it as held, not failed. A request cancelled while the job waits for its turn is not
  carried out, and the report-only mode no longer lists a request whose account cannot be checked.
- The change-password form now counts wrong current passwords with the other pages that ask for the password
  again: after five, it refuses for 15 minutes. So does the delete-account page (#463), and a request refused
  there after a right password is now recorded. The count file drops rows that no longer matter, is not taken
  as empty when it is too large to read, and a server-log line says when it cannot be used. The site must be
  able to write in `_auth_keys/` for passwords to be accepted on these pages.
- Cancelling now holds however late it comes (#465): the erasure locks the request and stops if it is no
  longer waiting, and marks it done in the same step as erasing, so a person is never told it was cancelled
  when the account is being erased. The timed job does not count a cancelled request as failed.
- A right password on a form that is refused anyway (now also a weak or leaked new password) has its own
  hourly limit on records, so wrong tries cannot hide it. No password is checked at all unless the count of
  wrong ones can be written.
- On the global administrators page: a role with an end date can be made permanent, a refused addition keeps the
  search, removing yourself shows a confirmation, the e-mail goes to the person changed first and says who made the
  change, and the page warns that old API keys work again. The dashboard warning counts by the same rule as
  removal does.
- To apply: seed `142_global_admin_page_words.sql`. No migration.

### 🛂 Staff page to add and remove global administrators (#457, D-173)

- New page `/staff/global-administrators`: give an existing account the global administrator role, or take it
  away. Your own password is asked again, the change is recorded (even with activity logging off), every global
  administrator is e-mailed, and the person is signed out.
- A removal is refused unless at least one other global administrator is left who can sign in and whose role has
  no end date. The role is switched off, not deleted.
- The dashboard's one-administrator warning now points at the page.
- To apply: seed `142_global_admin_page_words.sql`, after `141`. No migration.

### 🧾 API: request handling and faults (#437, #439, #449, #451, D-174)

- Every reply carries one request id, in `X-Request-Id`, in `meta.requestId` (error replies now have a `meta`
  too) and in the request log.
- A `401` says how to sign in (`WWW-Authenticate`). A request body over 1 MB is refused (`413`).
- Plain HTTP to the API is now refused (`403 https_required`) instead of redirected.
- One key may make at most 1,000 links an hour (changeable; 0 switches it off). Create calls made with one key
  take turns, so calls sent at the same moment cannot go over (`503 create_limit_busy`, with `Retry-After: 5`, if
  the wait is too long). Destinations are checked before a call takes its turn.
- The request log has an index that skips refused calls.
- A save the database could not do is `503`, not `500`; tags that were not saved are reported; a failed read of
  an organisation, a clashing QR link or a plan is no longer reported as something else or remembered; the
  per-minute `Retry-After` is the real wait.
- To apply: migration `065_api_request_log.sql` and seed `143_link_creates_limit.sql`.

### 🚨 Emergency access for administrators (#456, D-172)

- The setup wizard's sign-in page offers "restore an administrator". With a one-time code from a file on the
  server, a global administrator account can be sent, or shown, a password reset link. Every restore is recorded,
  the other global administrators are told, and their dashboards show it for 30 days.
- While such a link waits, "Forgot password" for that account sends nothing and leaves it working.
- New staff page `/staff/org-administrators`: make an existing member of an organisation its administrator.
- The dashboard warns when only one global administrator can sign in.
- To apply: seed `141_emergency_access_words.sql`. No migration.

### 🔐 Strangers can no longer keep an account locked (#455, D-171)

- After a lock ran out, every single wrong password locked the account for another 15 minutes. The count now
  starts again, so it takes five.
- A connection the account has signed in from, since its password was last changed, has its own limit, and is not
  held by a lock that strangers caused. So does the connection that changed or reset the password, even one the
  account has not signed in from. Once it has used that limit it is treated like any other connection.
- A new daily limit per account, never more than the old lock let through: one wrong password per lock-out period,
  at most 96. By default 77 are for unknown connections and 19 for known ones, shared by all of them. If the
  unknown connections would get fewer than the lock allows in a row (a lock of more than 4 hours at 5 tries), the
  old lock is used unchanged.
- Password changes and resets made before this release were not recorded, so addresses used before one of those
  stay trusted until the next change.
- A lock and a used-up limit are refused in the same, translatable words.
- Wrong passwords sent at the same moment are now all counted, and get no more tries than the lock allows.
- The setup wizard, including its old-data import, no longer refuses a global administrator because of the sign-in
  page's lock.

### 🧽 Apps can erase a short link for good (#447, D-165, D-170)

- New route `POST /api/v1/erasures/{code}` with a permission of its own, `urls:erase`. It removes what the link
  held and clears its history; the code is never used again, and following it gives "not found". Click counts stay.
- Only links made through the API can be erased, never one staff have blocked, and never from a test site.
  Each organisation may erase 500 links a day (setting `api.link_erasures_per_day`).
- Erased links are left out of the other API routes and the information page, and staff see them as "erased".
- **Upgrading:** run migration `064`, **then** import `sp_lookupShortURL`, then apply seed `140` and upload the
  code. Without `064` the procedure's import now stops and leaves the old one in place.
- Tag names only the erased link used are removed with it. In the shared organisation the daily limit is counted
  for each key owner. A link with a QR code must be named by its own QR identifier.

### 🩹 Clearer refusals for bad input (#454)

- A bulk row with a title over 255 characters now says the title is too long (`validation_failed`), not
  "Please try again".
- The statistics routes refuse a date or time that does not exist, such as 31 February, with `422` naming
  `from` or `to`. Before, some answered with empty figures, and some blamed the wrong field.
- **This changes what some calls get back.** On a plan with a statistics window, such a call used to succeed:
  the impossible date was shortened or replaced (for example `from=2026-02-31`, `from=0000-00-00`,
  `to=2026-11-31` or a time of `24:00:00`). It is now refused with `422`.
- The `after` and `limit` messages say "a whole number, 0 or more" instead of "positive".

### 🔒 Shared-organisation API keys see only their owner's links (#453)

- A key of the shared `[default]` organisation could list, read, change and remove links other people there had
  made. It is now limited to its owner's own links, as the statistics routes already were. Somebody else's link
  answers `404`. The "QR code already linked" refusal no longer names another person's link.
- The API Keys page never offered to make such a key.

### 🧪 Automated check that the API description matches the code (#429)

- Tests now compare the routes, scopes and query parameters with the source, and check the replies of real calls
  against `openapi.yaml`. They do not check most written explanations, or XML contents.

### 📖 The API description now matches the code (#436)

- Only the descriptions changed (`openapi.yaml` and `docs/API.md`); the API itself replies as before.
- Corrected: `tier_id` is text; stored dates are `YYYY-MM-DD HH:MM:SS`; `requestId` is 16 hex characters and
  errors carry none; errors include `error_code`; `POST` and `PUT` can answer `400`; plain HTTP gets a `301`;
  `limit` accepts 0 and large numbers.
- The "Try it out" console no longer fills in example filters, so it asks for JSON unless you choose XML.

### 🔍 CodeQL code security scan (#444, D-167)

- GitHub's CodeQL now scans the JavaScript and workflow files on pushes and pull requests to `main`, `alpha`,
  `beta` and `release-candidate`, and every Monday on `main`. It cannot read PHP.
- It runs only while the repository is public; it is skipped once the repository is private again.
- GitHub's CodeQL "default setup" must be switched off in the repository's settings first, or GitHub refuses
  the results.

### 📈 Enterprise gets 75,000 API requests a day (D-169)

- Enterprise was seeded with no daily limit of its own, so it got the standard 5,000, less than Premium's 50,000.
  It now has 75,000. Its links, domains and LinksPages stay unlimited.
- The plan's description no longer says "Unlimited everything".
- Existing database: run migration `063`. A number somebody has already chosen is kept.

### 🩹 Follow-ups to the "try again" work (#450)

- When the settings cannot be read, `/api/v1` answers `503` (`service_unavailable`). Before, the API's off switch read
  as "on" then, so a switched-off API answered calls.
- Calls answered `503` no longer use up the daily allowance. They still count towards the per-minute limit.
- When calls age out while the daily wait is being worked out, `Retry-After` is 1 second, not 24 hours.

### 🩹 Refused calls no longer use up the API allowance (#435)

- A call refused with `429` counts towards neither the per-minute limit nor the daily allowance, so a program that
  keeps retrying gets back in. It is still recorded in the request log.
- The daily refusal's `Retry-After` is now the time really left, not always 24 hours.
- The per-minute limit is checked first, so a call it refuses does not run the 24-hour count. Once the daily
  allowance is used up, every retry still runs that count.

### 🩹 The API says "try again" when it cannot read the database (#434)

- Every `/api/v1` route now answers `503` with `Retry-After: 60` and `error_code` `service_unavailable` when a read
  fails. Before, it could answer with an empty list, "not found", zero clicks, a wrong or missing short address, or
  "invalid API key" (which also counted towards the failed-attempt guard).
- If the request log, a plan or a limit cannot be read, so the rate limit cannot be checked, the call is refused
  with `503` rather than let through uncounted or judged on a guessed plan. A guessed plan is no longer remembered
  for the rest of the request.
- Clicks that cannot be counted in full (the daily totals cannot be read) are `503`, not a lower figure.
- `POST /urls` and `PUT /urls/{code}` save nothing when a short domain cannot be read.
- A new link the database cannot save is `503`, still named `create_failed` or `code_generation_failed`.
- The dashboard shows what it showed before.

### 🔒 API test console rebuilt with a fixed DOMPurify (D-162)

- 🔒 The console at `/api/docs/swagger/` is still Swagger UI 5.36.0, but its JavaScript file is now built by us
  (`sh scripts/swagger-ui-build/build.sh`) so that it carries DOMPurify 3.5.2 (the part that cleans text before it
  is shown) instead of 3.4.17, which has two known faults (GHSA-qm7q-q8h9-jg8q, GHSA-hrxw-jjj6-2g2j). We go back
  to the official file once a Swagger UI release carries a fixed copy.
- Some other packages inside the file are also newer than in the official one, because it is built from today's
  locked versions.
- Every package inside the file is now listed with its version and licence, with the licence texts beside it.

### 🔒 API reference manual updated to Redoc 3.4.2

- 🔒 The reference manual at `/api/docs/` now uses Redoc 3.4.2, which no longer carries DOMPurify (the tool
  with known faults accepted in D-151; the console's copy is fixed by D-162, above). Redoc now cleans text with its
  own list of allowed tags, and only when asked to; this page does not ask, as before, because the only text shown
  is our own specification file.
- ♿ The open and close buttons in the examples are 24 pixels square again after Redoc renamed them. The script that
  renamed Redoc's drop-down buttons was removed, as Redoc now names them with their visible words.

### Added

- The list of third-party libraries copied into `web/` (`.github/lint/copied-libraries.json`), so the weekly security scan can check them (#341, #420).

### 🔒 Brand kit preview page

- The preview page now opens only plain file paths inside the kit (code scanning alerts, `js/xss-through-dom`).

### 🕓 go2my.link starts a session only when something needs one (#369, D-159, D-161)

- 🔒 A page with no form, no sign-in and no held choice (About, Features, Pricing, Help, Info, legal pages, error pages)
  no longer makes a session file or sends the session cookie, so robots and monitors leave nothing behind. The session
  starts at the first thing that has to be remembered: a form's security token, a message for the next page, a sign-in,
  or a language or display choice held without optional cookies. A browser that already sent a session cookie, or the
  "keep me signed in" cookie, gets its session at once, as before. The home page keeps its session (its link form keeps
  its security token, D-161). The dashboard, g2my.link and lnks.page are unchanged. The rule is
  `g2ml_sessionStartDecision()` and the late start is `g2ml_sessionStartNow()` in `web/_functions/session.php`.
- 🍪 The cookie banner no longer carries a form token for a visitor with no session. Its answer is accepted when the
  browser's own headers (Sec-Fetch-Site, Origin, Referer) show it came from our own page
  (`g2ml_requestFromOurOwnPage()` in `web/_functions/security.php`); a visitor who has a session still needs the token.
  The consent record's session number is empty when there is no session. The unused `csrf-token` meta tag is gone.
- 📋 The Cookie Policy's list says when the session cookie is set (new seed `139_session_cookie_wording.sql`, new keys
  `legal.storage_session_purpose_v2` and `_condition_v2`; new legal wording, needs review). `docs/DEPLOYMENT.md`,
  `docs/LEGAL_REVIEW.md` and `docs/privacy/data-inventory.md` say the same.
- 🧪 New unit tests for the rule, the own-page check, the cache headers and the pages printed after output has begun, and
  a database test over a real web server; four existing database tests were changed because a first visit no longer has
  a session or a banner token. NOT yet reviewed.

### 🔒 A "keep" answer sent without its organisation is now saved (#379, D-160)

- 🐛 If the Delete Account form arrived with the answer "keep the organisation's details" but without naming the
  organisation (a page opened before the name was sent, or a hand-made request), the answer used to be dropped, so
  later silence could remove the details. It is now saved against the organisation the person is the only member of
  at that moment. A "remove" answer without its organisation is still not saved (the person is asked by e-mail at
  erasure), and a "keep" that names a different organisation is still not saved. The rule is in
  `g2ml_orgChoiceFromForm()` in `web/_functions/data_rights.php`. The e-mailed question page needed no change: once
  migration 059 has run, it takes the organisation from the link it found, not from the answer.
- 🧪 Unit tests for each case and a database test (not run on this machine: no test database).

### 📝 Documentation sweep (#315)

- 📝 Documentation sweep (#315): the API description and `docs/API.md` now match the code (analytics scope, country breakdown, the Terms pause, `meta.timestamp`, `field` being `null`); the Short Links help no longer says the /info lookup misses links made while signed in (new seed `138_help_lookup_wording.sql`, listed in `web/_sql/steps.json` and `docs/DEPLOYMENT.md`; it matches only the exact old sentences); stale counts, the workflow table, the test-runner setting name, the security contact address, the notes about the old installer and the migration plan's schema and seed lists were corrected, and the instruction files now name D-156 (old code needs one comment per group of lines).

### 🔄 House style: pieces of #336

- ✅ #336 is finished: every file under `web/`, `scripts/` and `tests/` follows the stricter writing rules (no `??`, `match`, shorthand; a comment on every group of lines; header and function comments). The allowed list `.github/lint/house-style-baseline.json` is empty, and the house-style check stays on as a check that allows no problems. Also fixed while getting CI green: PHPStan errors, the secret scan, and two unit tests that depended on the server's settings.
- 🔄 Piece T5: 45 more test files (unit tests, integration tests and `tests/two_server/helpers.php`) now follow the house style completely (D-053, D-156): the nine `??` and the one inline if are gone, the seven missing function comments were added, and 2,129 groups of lines now have a comment. No test check was changed, removed or reordered.
- 🔄 Piece T1: 46 test files (`tests/unit`, `tests/integration`, `tests/two_server`, `tests/run_integration.php` and the `tests/fixtures/link_limit_worker.php` helper) now follow the house style completely (D-053, D-156): no `??` (27 gone), a function comment added where one was missing (1) and a comment on every group of lines (2,119 added). No test check was changed, removed or reordered. The saved house-style list went down from 10,734 to 8,587. NOT yet reviewed.
- 🔄 Piece T2: 44 test files (25 unit tests, 17 database tests, 1 two-server test and the ledger race helper) now follow the house style completely (D-053, D-156): no `??` (30 gone), no one-line `if` expression (1 gone), a comment above every function (11 added), and a comment on every group of lines (2,105 added). Most test groups carry a short comment that says what the group checks. No assertion was removed, weakened or reordered. The saved house-style list went down from 10,734 to 8,587. NOT yet reviewed.
- 🔄 Piece T3: 44 test files (the test runner, the database helpers and 42 unit, integration and two-server tests) now follow the house style completely (D-053, D-156): no `??` (53 gone), no inline `? :` (1 gone), a doc block on every function and a comment on every group of lines (about 2,090 added). No assertion was changed. Not yet reviewed.
- 🔄 Piece T4: 44 test files (the integration tests for custom domain checks, data export, link limits, plan engine and others, the two-server tests, and the unit tests for accessibility, analytics, forms, geolocation, landing pages, the data copy program, the old-source check, organisation access and the service worker) now follow the house style completely (D-053, D-156): no `??` (17 gone), a comment above every function (6 added), and a comment on every group of lines (2,124 added). The tests check the same things as before. The saved house-style list went down from 10,734 to 8,587.
- 🔄 Piece 12: the shared page parts in `web/_includes` (accessibility, page start, navigation, header, footer, cookie banner, language switcher, offline page, translate widget and the 18 email templates), `display.php`, `effective_role.php`, the lnks.page landing page and the old-data move program `web/_sql/move_old_data.php` now follow the house style completely (D-053, D-156): no `??` (152 gone) and a comment on every group of lines (409 added). The rendered email text was compared before and after for every template with six sets of sample values and is identical. The behaviour is meant to be exactly the same. The saved house-style list went down from 11,900 to 11,339. NOT yet reviewed.
- 🔄 Piece 2: `settings.php`, `json_validator.php`, `error_handler.php` and `activity_logger.php` now follow the house
  style completely (D-053, D-156): no `??` (36 gone), no `match` (6 gone), no `fn` arrow (1 gone), a comment above every
  function, and a comment on every group of lines (119 added). The behaviour is meant to be exactly the same. The saved
  house-style list went down from 18,328 to 18,167.
- 🔄 Piece 3a: `auth.php`, `session.php`, `security.php`, `request_input.php`, `api_auth.php` and `debug_access.php` now
  follow the house style completely (D-053, D-156): no `??` (37 gone) and a comment on every group of lines (321
  added). Function comments and file headers were already there. The behaviour is meant to be exactly the same. The
  saved house-style list went down from 17,395 to 17,037.
- 🔄 Piece 3b: `environment.php`, `error_page.php`, `db_connect.php`, `db_query.php`, `router.php` and
  `main_site_url.php` now follow the house style completely (D-053, D-156): no `??` (18 gone) and a comment on every
  group of lines (108 added). The behaviour is meant to be exactly the same. The saved house-style list went down from
  17,395 to 17,269.
- 🔄 Piece 5a: `cookie_consent.php`, `dnt.php`, `i18n.php`, `timed_jobs.php`, `cron.php` and `export.php` now follow the
  house style completely (D-053, D-156): no `??` (23 gone) and a comment on every group of lines (246 added). Function
  comments and file headers were already there. The behaviour is meant to be exactly the same. The saved house-style
  list went down from 16,911 to 16,642.
- 🔄 Piece 5b: `adult_content.php`, `analytics.php`, `api_ratelimit.php`, `api_response.php`, `avatar.php` and
  `cache_headers.php` now follow the house style completely (D-053, D-156): no `??` (6 gone) and a comment on every
  group of lines (197 added). Function comments and file headers were already there. The behaviour is meant to be
  exactly the same. The saved house-style list went down from 16,911 to 16,708.
- 🔄 Piece 4: `pricing.php`, `entitlements.php`, `org.php`, `account_types.php`, `data_rights.php` and
  `breach_response.php` now follow the house style completely (D-053, D-156): no `??` (69 gone) and a comment on every
  group of lines (617 added). The behaviour is meant to be exactly the same. The saved house-style list went down from
  16,911 to 16,225.
- 🔄 Piece 6a: `captcha.php`, `email.php`, `form_rate_limit.php`, `geolocation.php`, `html_sanitiser.php` and
  `linkspage_manage.php` now follow the house style completely (D-053, D-156): no `??` (6 gone, all in the direct-access
  guard) and a comment on every group of lines (439 added). Function comments and file headers were already there. The
  behaviour is meant to be exactly the same. The saved house-style list went down from 16,911 to 16,466.
- 🔄 Piece 6b: `log_redaction.php`, `php_support.php`, `text_fit.php`, `url_ascii.php`, `user_time.php` and
  `setup/old_source.php` now follow the house style completely (D-053, D-156): no `??` (7 gone) and a comment on every
  group of lines (415 added). Function comments and file headers were already there. The behaviour is meant to be
  exactly the same. The saved house-style list went down from 15,753 to 15,331.
- 🔄 Piece 7a: `domain_resolver.php`, `error_text.php`, `linkspage_fallback.php` and `redirect_resolver.php` (the
  short-link redirect path) now follow the house style completely (D-053, D-156): no `??` (16 gone), a comment block
  above every function (13 added) and a comment on every group of lines (74 added). The behaviour is meant to be
  exactly the same. The saved house-style list went down from 15,753 to 15,650.
- 🔄 Piece 7c: the short-link site's pages (`403.php`, `404.php`, `500.php`, `expired.php`, `favicon.php`, `index.php`,
  `robots.php`, `validating.php`) and the landing page `public_html_landing/index.php` now follow the house style
  completely (D-053, D-156): no `??` (8 gone) and a comment on every group of lines (103 added). The behaviour is
  meant to be exactly the same; the pages were rendered before and after for 41 situations and the output matched
  byte for byte. The saved house-style list went down from 14,886 to 14,775.
- 🔄 Piece 7b: the public Lnks.Page code (`linkspage_public.php`, `linkspage_renderer.php`, `linkspage_resolver.php`,
  and the pages `index.php`, `403.php`, `404.php`, `500.php`) now follows the house style completely (D-053, D-156): no
  `??` (25 gone), a comment above the one function that lacked it (1), and a comment on every group of lines (204 added,
  including the blocks of page HTML). The saved house-style list went down from 14,886 to 14,656. The pages a visitor
  sees are meant to be exactly the same: 86 test requests (home page, error pages, a page with and without links, the
  age check, custom HTML) gave byte-for-byte the same output before and after.
- 🔄 Piece 8a: `info_display.php`, `link_limit.php`, `shorturl_create.php`, `staff_links.php` and the pages
  `api/consent/index.php` and `api/create/index.php` now follow the house style completely (D-053, D-156): no `??`
  (30 gone), a comment block above every function (11 added) and a comment on every group of lines (178 added). The
  behaviour is meant to be exactly the same. The saved house-style list went down from 14,783 to 14,564.
- 🔄 Piece 9a: the legal pages (`legal/index.php`, `acceptable-use`, `cookies`, `copyright`, `privacy`, `terms`) and the
  help pages (`help/index.php`, `analytics`, `api`, `custom-domains`, `short-links`) now follow the house style
  completely (D-053, D-156): a comment on every group of lines (448 added; the accessibility page already had them).
  No wording a visitor reads was changed. The pages were rendered before and after in 72 situations with identical
  output, apart from line numbers in an error message the test setup itself produces on one page. The saved house-style
  list went down from 14,223 to 13,775.
- 🔄 Piece 8b: the public REST API v1 front controller `api/v1/index.php` and its handlers `ping.php`, `account.php`,
  `org.php`, `urls.php`, `urls_bulk.php` and `analytics.php` now follow the house style completely (D-053, D-156): no
  `??` (13 gone) and a comment on every group of lines (205 added). Statuses, reply shapes, error names and rate-limit
  behaviour are meant to be exactly the same; old and new handlers gave identical results for 2,774 test calls with
  missing, null, empty and wrong-typed fields, and the front controller's code (comments aside) is unchanged. The saved
  house-style list went down from 14,223 to 14,005.
- 🔄 Piece 10a: eleven files in `web/_functions/setup/` (`backup.php`, `ledger.php`, `old_import_gate.php`,
  `old_source_copy.php`, `old_source_fit.php`, `old_stage.php`, `old_stage_screens.php`, `plan_engine.php`,
  `sql_runner.php`, `steps_manifest.php` and `upgrade_screens.php`) now follow the house style completely (D-053,
  D-156): a comment on every group of lines (986 added; nothing else was wrong in them). Only comment lines were added,
  and the code itself, every SQL statement and every message are unchanged (checked by comparing the code with the
  comments left out, before and after). The saved house-style list went down from 14,223 to 13,237.
- 🔄 Piece 9b: the sign-up, sign-in, recovery and contact pages (`login`, `register`, `forgot-password`,
  `reset-password`, `resend-verification`, `verify-email`, `invite`, `organisation-choice`, `contact`), the public pages
  (`info`, `features`, `pricing`, `about`, `home.php`, and the 400, 403, 404 and 500 error pages), the two root files of
  `public_html` and the landing page now follow the house style completely (D-053, D-156): no `??` (30 gone) and a
  comment on every group of lines (242 added). The behaviour is meant to be exactly the same. The pages were drawn before
  and after in about 280 situations (signed out, bad or missing form token, missing fields, CAPTCHA and rate limit
  outcomes and more) with identical output. The saved house-style list went down from 13,775 to 13,503.
- 🔄 Piece 11a: fourteen dashboard files in `web/Go2My.Link/_admin/public_html/` (`index.php`, `cron.php`,
  `offline.php`, `analytics-export.php`, `api/consent/index.php`, and the pages `home`, `analytics`, `api-keys`,
  `links` (list, create, edit) and `linkspage` (list, create, preview)) now follow the house style completely (D-053,
  D-156): no `??` (70 gone, each now an `isset()` if/else, with a named temporary where it sat inside another
  expression) and a comment on every group of lines (329 added). The behaviour is meant to be exactly the same. The
  saved house-style list went down from 12,571 to 12,172.
- 🔄 Piece 11b: eight organisation and LinksPage-edit pages in `web/Go2My.Link/_admin/public_html/pages/`
  (`linkspage/edit`, and `org` with its create, domains, members, invite, settings and short-domains pages) now follow
  the house style completely (D-053, D-156): no `??` (81 gone, each now an `isset()` if/else, with a named temporary
  where it sat inside another expression), no `match` (3 gone, now strict `===` if/elseif chains) and a comment on every
  group of lines (224 added). The behaviour is meant to be exactly the same. The saved house-style list went down from
  11,900 to 11,592.
- 🔄 Piece 11c: nine dashboard pages in `web/Go2My.Link/_admin/public_html/pages/` (`privacy` index, consent, delete and
  export; `profile` and its sessions page; `security/breach-response.php`; `staff/links` and `staff/timed-jobs`) now
  follow the house style completely (D-053, D-156): no `??` (61 gone), no `match` (3 gone, now `if`/`elseif`), no `fn`
  arrow (1 gone) and a comment on every group of lines (233 added). The behaviour is meant to be exactly the same. The
  saved house-style list went down from 11,900 to 11,603.
- Not yet reviewed.

### 🔎 The house-style check now also counts missing comments, and scans tests/ too (#336, piece P0)

- ✨ Three new kinds are counted per file, so they can only go down: a file with no copyright header, a named function or
  method with no `/** */` block directly above it, and a group of code lines (lines between blank lines) with no comment
  on one of its lines or directly above it (D-053, D-156).
- 🔄 The check now reads `tests/` as well as `web/` (copied libraries, secrets and `vendor` folders are still left out).
- 🔒 The check now also fails when the baseline file in a branch is higher than the one on the branch it goes into, so a
  raised baseline cannot get through. The `--write-baseline` refusal stays, and a rewrite keeps the existing note.
- 🔄 Reading the rules more exactly: empty lines inside plain HTML count as blank lines (so each block of a page
  template needs its own comment); a header may follow `declare(strict_types=1);`; `scripts/` is scanned too; and groups
  that only hold `declare`/`use`/`require` lines, a lone final `return`, or closers such as `});` need no comment.
- ✨ The baseline file now has a `rulesVersion` (now 2) and a `rulesNote`. When the check's own rules change, a rise is
  allowed only with a higher version (`--new-rules-version=N`), and the comparison with the target branch lets a rise
  pass only when this branch's version is higher, saying so for the reviewer. Equal versions: any rise fails. The baseline
  was written once under version 2 (now 17,546).
- 🔒 The baseline comparison now fails when the target branch does not exist, and on a push also compares with the commit
  before the push. A higher rules version shows a pull request warning and fails unless a rules file under
  `.github/lint/` changed too. `phpcs:disable` comments can no longer hide a finding.
- 🔧 Comment corrections in `error_handler.php` and `settings.php`; a `require` inside an assignment or condition is no
  longer exempt from the group-comment rule.
- 🔄 The job is now named "House style (shorthand, headers and comments baseline)".
- 🔧 `web/assets/index.php` and `web/assets/BrandKit/index.php` now carry the standard copyright header.
- ✨ New unit tests for each kind and for the wider scan. The tests that run PHP_CodeSniffer say NOT RUN when no phar is
  available.
- Not yet reviewed.

### 🔎 The W3C Nu checker replaces html-validate; CSS checks tightened (#341, piece B)

- 🔄 "HTML validity" is now "HTML and CSS validity (warning only)". It runs the W3C Nu checker (`vnu-jar` 26.12.12) on the
  plain `.html` files and, in its CSS mode, on the project's own CSS files. The rendered-pages check in `quality.yml`
  uses the same checker instead of html-validate. It needs Java, which the GitHub runner already has.
- 🔄 Stylelint now uses `stylelint-config-recommended` 14.0.1 instead of the "standard" set. The rule-less
  "CSS lint (advisory)" step was removed from `ci.yml`.
- ✨ New `.github/lint/vnu-filter.txt` for the rare message about valid modern CSS that the checker does not know yet;
  each entry needs a reason. It starts empty.
- ✨ A new unit test keeps html-validate out, keeps the versions pinned and the job warning only.
- ⚠️ Not run: Java is not installed on the build Mac, so the checker has not been tried and its real problem counts are
  not known. Still warning only (D-117).

### 🔧 The product names are now spelled Go2My.Link and Lnks.Page everywhere people read them (#321)

- ✨ Decision D-013 is now implemented. Text people read (page titles, descriptions, "Powered by Lnks.Page", the
  copyright page, the holding pages, the app manifests, the brand kit notes, the guides and the seed texts) says
  `Go2My.Link` and `Lnks.Page`. Web addresses, folder names, file names and the database name are unchanged.
- ✨ A new unit test (`tests/unit/names_spelling_test.php`) fails if the old spellings come back in readable text. A short
  list of known folder-name lines is in `tests/unit/names_spelling_allow.txt`.
- Not yet reviewed.

### 🔧 The automatic checks now run on the working branch too (#341, piece A)

- 🔄 `ci.yml`, `standards.yml` and `quality.yml` used to start only on pushes to `main`, `alpha`, `beta` and
  `release-candidate` and on pull requests, so the working branch (which has no pull request on purpose) never got
  them. They now start on a push to any branch. A push that changes only notes and documents (`**.md`, `docs/**`,
  `.claude/**`, `.OpenAI/**`) skips them; pull requests are never filtered, so required checks cannot wait for ever.
- ✨ "Commit messages" and "Changed code coverage" now also run on a push. With no pull request to say where to
  start, they start from where the branch left `origin/alpha`, and say in the log if they had to fall back.
  "Changelog updated" stays on pull requests only. Warnings are still warnings; nothing was made blocking.
- ✨ Two new unit tests keep these triggers from being undone. `docs/CI_CHECKS.md` describes the new behaviour.
  Not yet run on GitHub.

### 🔎 A check that stops new shorthand code from being added (#341, D-053)

- ✨ New check "House style (shorthand baseline)" in `quality.yml`. It finds `??`, `??=`, `match`, `? :` choices, ifs
  without braces, the `endif` style of writing, and `<?=` and short open tags in `web/`. The old code still has 700 of
  them (688 `??` and 12 `match`), so the check does not fail on those. It saves how many each file has in
  `.github/lint/house-style-baseline.json` and fails when a file gets MORE, or when a file not in the list has any.
  When the number falls it says how to lower the saved list; the list can never be raised by the tool.
- ✨ New files: `.github/lint/house-style.xml`, `.github/lint/HouseStyle/Sniffs/Shorthand/NoShorthandSniff.php`,
  `scripts/ci-house-style.php`, `scripts/ci-house-style-lib.php`, `tests/unit/ci_house_style_test.php`.
- 🔄 PHP_CodeSniffer is now 3.13.6 (was 3.7.2), checked against its fingerprint before use.
- 🗑️ The old warning-only PSR-12 style check and `phpcs.xml` are removed: PSR-12 asked for braces on the same line, which
  the project does not use. Line length and "a comment on every line" stay with the reviewer.
- 📌 #336 (convert all code to the stricter rules) must bring the saved list to empty, then delete the list and the script.
- Not yet reviewed. The workflow job has not run on GitHub.

### 📚 Licences of the copied libraries are recorded and checked (#341)

- ✨ New `THIRD-PARTY-NOTICES.md` at the top of the repository: every library and the GeoLite2 data, with version, licence,
  copyright holder, where the site uses it and a link, plus the credit text for Font Awesome and MaxMind.
- ✨ Every entry in `.github/lint/copied-libraries.json` now has a `licence`. Font Awesome (CC-BY-4.0 and OFL-1.1) and
  the MaxMind GeoLite2 data (MaxMind's own licence) are not on the approved list, so they point to decision D-155. The
  GeoLite2 data is a new entry marked as data, so it is not sent to the vulnerability database.
- ✨ Two new offline checks in `scripts/ci-check-libraries.php`. `licences` fails for a missing licence, an unapproved
  licence with no decision, or a library missing from the notices file. `cdn` fails when a page loads a library from
  jsDelivr or cdnjs that is not in the list at the same version. They replace the old "file exists" notices job in
  `standards.yml` (warning only for now). Unit tests cover each failure.
- 🐛 An existing database now gets the new `Lnks.Page` spelling too (new seed `137_product_name_spelling.sql`, listed in `web/_sql/steps.json` and `docs/DEPLOYMENT.md`): the Copyright page sentence, the name and description of one feature, and the footer line of the five system LinksPage templates. It changes only the exact old text, so wording or a template edited by hand keeps its changes. This also fixes the failing "same result" upgrade test (W10).
- ✨ The Copyright page's third-party list now credits MaxMind GeoLite2 (new seed `136_maxmind_credit.sql`, listed in
  `web/_sql/steps.json` and `docs/DEPLOYMENT.md`). The Font Awesome and Bootstrap credits were already there.
- 📝 Not checked: MaxMind's current attribution wording (its licence text is not in the repository), and the copyright
  holders of the libraries inside the Swagger UI and Redoc bundles (taken from each project's public page).

### 📜 Wording that now says what the code does: erasure and contact messages and the cookie banner (#356, #373)

- 🔄 Privacy Policy Section 7, account data row: it no longer says erased records are "kept only with everything that
  identifies you removed". It now says what erasure really does: the IP address, browser details, location and
  referring page are removed from activity records and the e-mail address is replaced in them, the account number is
  removed except on records of things done to other people's accounts, memberships or links, the other details written
  with each record are kept, and the cookie-choice and erasure-request records keep the account number.
- 🔄 Delete account page: the "kept with nothing that identifies you" and "will be anonymised" sentences say the same.
- 🔄 Privacy Policy Section 7, contact messages row: the saved message holds no IP address, but the activity records made
  when the form is sent do, and the row now says so and points to Section 2.7.
- 🔄 Cookie banner, reopened after refusing: it says a display choice saved on a signed-in account is still kept there.
- 🔄 The wording also says that records of things other people did to you (a role change, removal from an organisation)
  keep your account number among their details, and the activity log rows of Section 7 no longer say the details that
  identify you are removed.
- ✨ New seed `134_erasure_and_contact_wording.sql` (eleven new `_v2` words, INSERT IGNORE; the older rows stay, unused).
  It must be applied before the new code is uploaded (marked so in `web/_sql/steps.json`, listed in `docs/DEPLOYMENT.md`).
  Every old and new sentence is in `docs/LEGAL_REVIEW.md` boxes 8, 13 and 17 for the owner's legal review (D-014).
  The erasure code is unchanged.

### 🔒 A "remove" answer sent without its organisation is not saved (#379)

- 🐛 The Delete Account page sends the organisation it asked about with the answer "remove these details" or
  "keep them". If a form arrived with the answer but WITHOUT the organisation (a page opened before that was
  sent, or a hand-made request), the answer used to be saved as being about whatever organisation the person
  was the only member of when the form arrived, which might not be the one they were shown. Such a "remove" answer is
  now not saved, the same as one about a different organisation: nothing is removed on it, the person is asked
  by e-mail at erasure (D-040), and the page tells them the answer was not saved. The rule is in one place,
  `g2ml_orgChoiceFromForm()` in `web/_functions/data_rights.php`.
- ✨ New seed `web/_sql/seeds/132_org_choice_unnamed_words.sql` (one sentence, `delete.org_not_stored_unnamed`),
  listed in `web/_sql/steps.json`. Without it the page shows the same English from the code.
- 🧪 Unit and database tests for both cases; the database tests that sent an answer without its organisation now
  send it, as the real page does.
- ⚠️ Not yet reviewed by a second reviewer or by Codex, and not tried in a browser.

### 🔓 New passwords are checked against known leaked passwords (#351 point 1, D-120) and a steadier timing test (#375)

- ✨ A new password is refused if it is on the Have I Been Pwned list of passwords leaked from other websites. It is
  checked when someone signs up, changes their password, resets it, and when the setup wizard makes the first
  administrator. Signing in is never checked. Only the first five characters of a scrambled form (a SHA-1 hash) of
  the password are sent; the rest is compared on our own server. If the service cannot be reached or answers
  oddly, the password is accepted and one line without any secret goes to the server's log. New file
  `web/_functions/leaked_password.php`; the request has a 3 second limit and does not use cURL.
- ✨ Seed `135_leaked_password_check.sql` adds the setting `security.password_leak_check` (on). A global
  administrator can switch it off by setting it to 0. The Privacy Policy gets a paragraph about the service, shown
  only while the check is on. THE WORDING NEEDS THE OWNER'S LEGAL REVIEW (D-014), including whether a data
  agreement with the service is needed.
- 🧪 Tests never contact the service: `tests/bootstrap.php` puts in a stand-in, and the database test run switches
  the check off for other processes and puts the value back afterwards.
- 🐛 #375: the test "a switched-off account takes as long to refuse as a wrong password" no longer depends on how
  busy the machine is. It measures processor time (not wall-clock time) and compares the middle value of nine runs
  of each, with the same 0.6 limit. A refusal that skipped the password check would still fail it.
- 🧪 The wizard test harness (`tests/setup_wizard_harness.php`) puts the same stand-in into its child processes, and a test proves a request through it never reaches the real service.
- 📚 `docs/REQUIREMENTS.md`, `docs/privacy/data-inventory.md` and `docs/LEGAL_REVIEW.md` describe the outside service, the network needs and the new wording for legal review.
- ⚠️ Not yet reviewed. Not run against the real service or the real host.

### 📚 Documents for the updater and the live old-data import (#384 D1, #383 L9)

- ✨ New [docs/UPDATES.md](docs/UPDATES.md): the three update routes, how a release is made and signed, the threat
  model in plain words (what each part protects against and what it does not), making and changing the signing key,
  the escape hatch and rollback, what was and was not tested, and the known limits from #384 and #427.
- 🔄 `docs/INSTALL.md`: path B now has two ways to move the old data (the wizard, which can read an old database on
  another server, and phpMyAdmin, which cannot), the temporary database and the old read-only user are named in
  Part 1, step 49 and the owner's list, and a pointer to later updates. `docs/REQUIREMENTS.md`: what the wizard's
  way needs, `zip` and `sodium` for the install button, and `zip` in the test images. `docs/DEPLOYMENT.md`,
  `docs/MIGRATION_PLAN.md`, `docs/CI_CHECKS.md`, `PRE_LAUNCH_CHECKLIST.md` (rows A86 to A92) and the README point at
  it and no longer say things that stopped being true (the wizard "coming", "nothing calls it yet", a private
  repository).
- 🔄 `.claude/memory/patterns.md`: the rules for SQL written from now on.
- ⚠️ Nothing described there has run on the real host, on real GitHub or in a browser.

### 🖥️ The Updates screen: check, prepare, install and roll back from the dashboard (#384, U8, D-103, D-123 to D-129, D-139)

- ✨ New dashboard page **Staff: updates** (`/staff/updates`) for global administrators only. It shows the installed
  version and build, the channel, the answer of the daily check and when it ran, and has *Check now* (once every
  five minutes), *Prepare*, *Install*, *Roll back*, a button to delete a swap that was set aside, and the switch
  for the install button. Database steps never run from it; after an install it links to the setup wizard (D-129).
- 🔒 Every action needs the form's own token and the administrator's password typed again; five wrong passwords for one
  account lock that account out of the screen for 15 minutes. The install button is OFF until it is switched on (the setting `updates.install_button`
  and this copy's own marker `_auth_keys/.update-mode`) and installs only signed releases. Nothing in a request can
  set U7's test options or the page prober.
- 🔒 The GitHub upload (`scripts/sftp-deploy.sh`) now reads that marker on the server first and refuses to
  overwrite a copy that updates itself with the install button, also on a rehearsal; a marker it does not know, or
  a listing that fails, stops it too.
- ✨ After an install the escape hatch's address and one-time code are shown once (never kept, logged or e-mailed).
  The page's header, menu and footer are made before the swap, so the answer loads nothing from the new release.
- ✨ Every event goes to `_logs/upgrade.log` (names from a release are cleaned, hexadecimal runs hidden) and, for a
  release prepared, installed, rolled back or failed, an e-mail to the global administrators (new template
  `update_event.php`). The activity log keeps one staff action, `update_action`.
- 🐛 Review fixes for the screen: `setSetting()` now gives a new System row the data type of the seeded Default row
  (before, a saved switch was read back as the text `1` and the install button stayed off for ever); the install
  switch reads `true`, `1`, `'1'` and `'true'` as on and everything else as off; old wrong passwords are forgotten
  after 15 minutes and two requests cannot count at once; e-mails name the copy they are about; the escape hatch
  code is on the screen before any e-mail is sent; Prepare shows what was not carried over; the screen shows no
  internal code words, labels each password box with its action, says what Install and Roll back will do, and
  shows whether an escape hatch is still active.
- 🗃️ New seed `131_updates_screen_words.sql`: the setting (off) and the words of the screen, its menu entry and
  its e-mails. Listed in `web/_sql/steps.json`.
- 🧪 New `tests/unit/update_updates_screen_test.php` (27 tests over the rules, the page run in its own PHP
  process, the upload's marker check with a stand-in `lftp`, the seed and the menu). Not checked: how the page
  looks in a browser, and the real page prober on real addresses.

### 🔀 Putting a prepared release in place, and going back (#384, U7, D-103, D-127, D-129)

- ✨ New `web/_functions/update_switch.php` and `update_switch_core.php`: put the copy U6 prepared in place of the
  live site's code with plain PHP folder renames (no command line), check the site, and put the old code back if
  anything is wrong. (Written before U8: the Updates screen now calls them.) The database is never touched: the
  administrator is sent to the setup wizard for any waiting upgrade steps.
- 🔒 The prepared copy is found through `_upgrade/staged.json` only and checked again in full (signature, every
  file, nothing extra, U6's self-test). The code on the server must be the version the page runs, and no release
  folder may be or hold a link. One lock with U6, so two requests never work at once.
- ✨ The site is closed with W5's maintenance file for the swap (never the database setting, so a test copy never
  pauses the live site), and the switch refuses if the site is already closed for another reason. Server files
  written since the copy was prepared are copied in again. A fresh `.g2ml-build` says `via=install-button`, and
  the setup wizard says "Last installed with the update button".
- ✨ Each move is recorded in a journal (`_upgrade/switch.json`) before it is made. The test-copy pass file moves
  together with the web folders. Afterwards the key pages are asked for and the files and `version.php` are
  checked; any failure, or any move that fails, puts every folder back exactly. If the request is stopped
  part-way, the next request to any page or the setup wizard finishes or reverses the swap first and asks the
  visitor to try again.
- ✨ One previous release is kept in `_upgrade/previous/` for going back from the dashboard (once), and an escape
  hatch page with a one-time code can put it back for an hour even if the new code is broken. DEPLOYMENT.md
  explains how to go back by hand.
- 🔒 A `.htaccess` or `.user.ini` among the server files in a public web folder is no longer copied into a new copy
  (it could make another file run as PHP); it is named instead, like a PHP file there.
- 🧪 `tests/run.php` now allows 512 MB: the run had reached about 125 MB of PHP's usual 128 MB.
- 🔒 After the first review: both rollbacks bring the server files the site wrote since the install back with the
  earlier release, and nothing newer is overwritten; a server file that exists nowhere else is moved into
  `_upgrade/kept-server-files/` rather than deleted, also before an old kept release is removed. Every page entry
  point now loads `_upgrade/escape/guard.php` first while a swap is unfinished, so a swap cut off while `_functions`
  or `_includes` was moved out is still put right. A swap that cannot be put right is tried three times, then set
  aside with the site open again, and the escape hatch can finish it later. The self-check no longer fails on logs
  or certificate checks the site writes meanwhile; PHP is asked to re-read its code after every reversal; both
  rollbacks refuse while someone else holds the site in maintenance mode.
- ⚠️ Not yet reviewed. Tested only on PHP 8.6 on macOS with throwaway folders and PHP's own small web server;
  not tried on DreamHost or against the real addresses.

### 📦 The release workflow makes signed releases (#384, U4)

- ✨ "Create Release" now builds the whole platform from one commit, signs it, checks it the way a site would, and
  attaches the zip, the signed list of contents and the signed channel list. It is still started only by hand.
- 🔒 It refuses any branch but `main`, `release-candidate`, `beta` and `alpha`; a version or build number that differs
  from `version.php`; a build number already used; and a commit older than the last release of its channel.
- 🔒 `.env` files are never uploaded or put in a release.
- 🗑️ Per-component releases (`component-a/v…` and the like) are gone, as the updater plan says.
- ⚠️ It cannot run until the owner makes the signing key (checklist A85). Rehearsed only with a stand-in for GitHub.
- ⚠️ Not yet reviewed.

### 📦 Preparing a new copy from a signed release (#384, U6, D-123, D-124, D-139)

- ✨ New `web/_functions/update_stage.php`: downloads the release the daily check found, checks it and prepares a
  complete, tested copy in a new folder, `_upgrade/staging/<version>-build<N>-<random>/`. (Written before U8: the
  Updates screen's Prepare button now calls it.) It never switches the live site over (U7), never changes the live site's files and never
  touches the database.
- 🔒 The manifest must be the version and build the signed channel list named. The archive comes only from the
  GitHub host list, never bigger than its signed size, and must match its signed fingerprint; a download cut short
  carries on later. Unpacking checks every entry before writing anything and refuses links, folders, unlisted or
  repeated names, names differing only in capitals, `..` and absolute paths, anything outside the release's
  folders, protected names used as files or as folders, other permissions or sizes than signed, too many entries
  and files that unpack bigger than they say. Nothing is ever written through a link, and a refused copy is removed.
- ✨ The unpacked `version.php` must say the signed version and build. The server's own files inside the release's
  folders (credentials include, certificate checks, `.htpasswd`, error logs, the GeoIP database) are copied in from
  the live site, which is only read. A test copy gets the hidden-pass rule with a new code: a PHP version of
  `scripts/test-copy-pass.sh` that a test proves gives the same bytes. A self-test then reads every PHP file as PHP
  (without running it), checks the required files, the step list and the copied files, and finds anything unexpected.
- 🔧 `_upgrade/` is now in the upload's "never touch" list as well as never being in a release (`protected_paths.txt`).
- 🔒 After the first review: a copy is made under a `.partial` name and renamed only after it passes its self-test
  and `_upgrade/staged.json` names it (the switch must trust only that file); half-made copies and unfinished
  downloads of other releases are removed by the next run. Asking again for the same release reuses the ready copy
  while it still passes its self-test, and at most the two newest copies are kept. Server files have size limits
  (a log over 5 MiB is left behind; any other file over 128 MiB, or 512 MiB in all, stops the job) and count
  towards the disk estimate; where free space cannot be measured, a release over 64 MiB is refused. A PHP script
  among the server files in a public web folder is never copied and is named instead. The credentials pattern in
  `protected_paths.txt` now matches `auth_creds.php` exactly, so `xauth_creds.php` is not taken for it.
- ⚠️ Not yet reviewed. The real downloader (`g2ml_updateHttpDownload()`) was not run against GitHub; tests use fake
  fetchers.

### 📡 Looking for newer releases once a day (#384, U5, D-123, D-139, D-153)

- ✨ New `web/_functions/update_sources.php`: finds out whether a newer signed release exists for this copy.
  GitHub's signed channel list (`channels.json`) is read first, and GitHub's API only if it cannot be. A
  release found through the API is accepted only after its own signed manifest is checked. An empty MWBM
  Updater source answers "not available". Nothing is downloaded or installed (that is U6 and U7).
- 🔒 Only https addresses on GitHub's own hosts are fetched, also after redirects; tags with a plus sign
  (`v1.2.0+build73`) become safe addresses; the signed list is read only after its signature checks; an old
  list sent again, or one that names a lower build than seen before, is refused (the newest list time and
  the highest build per channel are remembered in `_auth_keys/.update_check`); every offer is decided by
  `g2ml_releaseMayBeOffered()`. When two releases have no order between them, the higher version is offered.
- ✨ The daily check keeps one small private file, runs after the page has been sent (only on a server that can
  send a page early: PHP-FPM or LiteSpeed; elsewhere it is not run on a visitor's request), on the main site
  only, with short timeouts and a cap of 7 downloads, and fails quietly. It can be switched off with
  `G2ML_UPDATE_CHECK_OFF` in the credentials file.
- 🔧 The one function `g2ml_updateRequestHeaders()` makes the headers of every download, so an access token can
  be added there if the repository becomes private (not built).
- ⚠️ Not yet reviewed. Not tested against the real GitHub (tests use a fake fetcher).

### 🔔 Being told that upgrade steps are waiting (#383, W9, D-129)

- ✨ Global administrators see a banner on the dashboard while database upgrade steps are waiting, with a
  link to the setup wizard. Nothing runs by itself.
- ✨ While steps wait, one warning a day for each copy goes into the error log.
- ✨ The GitHub upload writes `.g2ml-build` (commit, branch, time) after a complete upload, and the wizard's
  upgrade screen shows it with the version and build number.
- 🗄️ New seed `130_upgrade_notice_words.sql` (the banner's words).
- ⚠️ Not yet reviewed.

### 📖 API reference manual rebuilt on Redoc 3.3.0 (#421, D-151)

- 🔒 The reference manual at `/api/docs/` now uses Redoc 3.3.0, kept on this site as before. Redoc 2.5.3
  carried a copy of DOMPurify (a tool that cleans HTML) with 14 known faults; that copy is gone.
- 🔒 The page's security policy is tighter: Redoc 3 needs no background worker, so workers and frames are now
  refused outright, where Redoc 2 needed workers made from `blob:` addresses. Redoc's logo, which it would
  fetch from `cdn.redoc.ly`, is blocked and hidden, so the page asks nothing of any other site; the name
  "Redocly" is written in words instead (D-152). The browser notes the refusal in its console. On deploy,
  apply seed `129_privacy_direct_contact_words.sql` (the Privacy Policy no longer names Redocly; needs
  legal review).
- 🔒 Redoc's Copy / "More actions" menu, which offered "Open in Claude" and "Open in ChatGPT", is hidden (D-152).
- 🐛 If the viewer cannot load or cannot draw, the page says so and gives the specification's address, and
  with JavaScript off it links to the specification.
- 🔒 Redoc 3's usage reports to Redocly are switched off, and the settings it saves are kept in memory for the
  visit instead of the browser's storage, so the cookie policy's promise still holds.
- ♿ Our light and dark colours, more contrast, colour-blind friendly colours, reduced movement and Windows
  high-contrast themes carry over, now set through Redoc 3's own CSS colour names. The focus ring and the
  24-pixel expand buttons (#337) carry over. Drop-down buttons have names that include their visible words,
  and the search box can be reached and opened from the keyboard.
- ⚠️ Not yet reviewed by a second AI system.

### 🔗 Deleting one of two links with the same code

- **Deleting a link in My Links now switches off only that link.** Someone who owned the same short code in two
  organisations would have switched off both, and the edit page could open the wrong one.

### 🤖 Dependabot updates merge themselves, and a weekly security scan covers all four branches (D-142, D-143)

### 🔁 Dependabot merges: second up-to-date check, rebase requests, security group fixed (D-147)

- 🐛 The merge now checks again, just before merging and while it is the only merge running for that branch,
  that the pull request still contains the branch's newest commit. Before, this was checked only when deciding,
  so a pull request could merge on checks that never saw another update merged a moment earlier. No branch
  protection here requires this, so the workflow must.
- 🐛 A pull request whose only problem is being behind its branch was refused without telling anybody, and
  Dependabot does not always update it by itself. The workflow now comments `@dependabot rebase` on it once per
  commit (with `AUTOMERGE_TOKEN`), and when it cannot, opens or adds to the issue "Dependabot update pull request
  needs bringing up to date". The decision script answers 4 for "only behind".
- 🐛 The group that puts all of `main`'s security updates into one pull request was ignored by GitHub, because
  the `main` entry named its target branch. That line is removed (the default branch is `main` anyway), and a
  unit test now fails if it comes back or a security group is put on another branch's entry.
- 📄 Owner decision D-147: Dependabot updates that change the upload workflow merge themselves like any other.

### 🔒 Secret scan, backport pull requests and the security policy

- ✅ The secret scan no longer reports eight made-up test values and wording names. Each is allowed by exact value
  and file in `.gitleaks.toml`.
- ✅ A backport pull request opened with `BACKPORT_TOKEN` no longer fails "Changelog updated", as long as it only
  moves action pins. Anything else is still checked.
- ✅ The security policy no longer offers GitHub's private vulnerability reporting, which this repository was then
  thought not to have. (The repository is public, D-153, so this is asked again on #419.) Reports go through the
  contact page.

### 🤖 Dependabot updates merge themselves, and a weekly security scan covers all four branches (D-142, D-143, D-146)

- ✅ A Dependabot update pull request into `main`, `alpha`, `beta` or `release-candidate` now merges itself, but
  only when it is Dependabot's own (no commit from anybody else), changes nothing but the action pins in workflow
  files, all its checks (push runs and CodeQL included) have run and passed, and it already contains the newest
  commit of its branch. No checks, a check still running or a failed check stops it; while something is still
  running it asks again each minute for up to 20 minutes. One merge into a branch at a time.
  New workflow `dependabot-auto-merge.yml`, rules in `scripts/ci-dependabot-merge.php`, tests in
  `tests/unit/ci_dependabot_merge_test.php`.
- ✅ Dependabot now offers a new action release only once it is 7 days old (security updates are not delayed).
  One pull request per branch: all version updates in the group `weekly-action-updates`, and on `main` all
  security updates in the group `security-action-fixes` (GitHub never mixes the two kinds in one pull request).
- ✅ New weekly security scan (`security-scan.yml`): a secret search, a Semgrep code scan and the copied-library
  check on each of the four branches. A failure fails the run and opens or updates one issue. `quality.yml` no
  longer has its own weekly run.
- 🔧 The workflow that copies fixes from `main` to the other branches now copies only security fixes (Dependabot
  security updates, or a pull request labelled `security`), not routine updates that already reach every branch.
  It can be started with a pull request number, adds a fix to the backport pull request already open for a
  branch instead of opening a second, treats a branch that already has the change as done instead of opening a
  "conflict" issue, and explains a refused push.
- 📄 New `docs/SECURITY_AUTOMATION.md`: what is automatic, the steps only the owner can take in GitHub (a token
  saved as `AUTOMERGE_TOKEN` and `BACKPORT_TOKEN`), GitHub's paid security features on their 30-day trial and how
  to switch each off before it ends, what GitHub cannot combine into one pull request, and the limits.
- ⚠️ **Takes effect only once these files are on `main`**, and a branch's Dependabot pull requests merge
  themselves only once that branch has all the checks. Nothing has run on GitHub yet.

### 🔧 Security fixes are copied to the other branches again

- 🐛 GitHub now blocks the `pull_request_target` trigger unless a policy allows it, so the workflow that copies a
  dependency or security fix from `main` to the other branches failed before doing anything. It now starts on a push
  to `main` and looks up the pull request that push merged. **It takes effect only once this file reaches `main`.**
- ♻️ `actions/setup-node` on this branch matches the version already on `main`.

### 📄 How to set up CueRCode's organisation (#361)

- ✅ New section in `docs/DEPLOYMENT.md`, "Setting up the organisation that CueRCode uses". Nothing is switched on
  and no account is created by the software; the live site has not been checked.

### 🔍 Staff can find a link by its QR code id (#362)

- ✅ On "Staff: find a link", a CueRCode QR code id now finds its link, and a link with a QR code shows the id.

### ⏱️ One API key can have its own per-minute limit (#359)

- ✅ New staff page `/staff/api-key-limits` (global administrators, live copy only): find a key by its first 8
  characters and give it its own number of requests each minute, or clear it. Other keys are not changed; the daily
  limit still applies. Each change is recorded in the activity log.
- 🗄️ Needs migration `062` (one new empty column, with an undo file) and seed `128` on an existing database. Without
  the migration every key simply uses the ordinary limit.

### 🚫 Short links are never cached or indexed (#363)

- ✅ Every answer to a short address (the redirect, the fallback address, "not found", "expired", "refused", the
  checking page and "database unavailable") now sends `Cache-Control: no-store, private` and
  `X-Robots-Tag: noindex`, so a browser asks again after a link is re-pointed or switched off. An organisation's
  own-domain LinksPage is not marked `noindex`: it is a page meant to be found.

### 🔎 A link read back says its short address and QR code id (#358)

- ✅ `GET /urls`, `GET /urls/{code}` and `PUT /urls/{code}` now return `short_url` and `qr_code_external_uuid`.
  `short_url` is empty (null) if the organisation's own short domain it was made on has since been removed.
- ✅ The "this QR code already has a link" refusal (409) now adds `existing_short_code` and `existing_short_url`,
  only when that link belongs to the asking organisation. Another organisation's link is never named.

### 🏷️ Every API refusal has a stable name (#360)

- ✅ Each error reply now carries `error.error_code`, a name that does not change with the wording or language (for
  example `link_limit_reached`, `plan_no_api_access`, `rate_limit_minute`). Each failed row of a bulk create has
  `error_code` too. No existing field or message changed. The names are listed in the API description.

### 🔗 Moved links of an organisation go to its administrator (D-140, #405)

- When the old data is moved, a link that belongs to an organisation now goes to that organisation's administrator, who
  can edit it. With several administrators, the one the old service named is chosen, otherwise the oldest account
  number. An organisation with no administrator: the account chosen for the links with no organisation (D-028).
- An organisation's only old account no longer receives its links unless it is the administrator.
- The check before moving counts the links of organisations with and without an administrator. The check after moving
  lists who owns the moved links, and now asks for a decision about any moved link with no owner.
- Running the move again with nothing new changes nothing.
- An administrator who arrives on a later run takes over the links the chosen account held only because there was none,
  unless they have been edited since (D-144). The check after moving lists the ones kept back.
- A click on a short link no longer changes the link's "last updated" time.

### 🧪 An upgraded older database must match a fresh install (W10, #383)

- ✅ New database test `tests/integration/same_result_upgrade_test.php`. It builds a database from the files of the
  first web installer (commit 9f58807, June 2026, kept unchanged in `tests/fixtures/older_install_9f58807/`), upgrades it
  with the plan engine, and compares it with a fresh install of today's files: structure, and every row of every table.
  It runs with the other database tests, so on MySQL and on MariaDB 11.4 in CI. Passed by hand on MySQL 8.4.13 and
  MariaDB 11.4.13; not yet run on GitHub.
- 🐛 It found two faults in the list of steps (`web/_sql/steps.json`), both fixed:
  - Migration 010 (the invitation key) could not upgrade an older database without a person: its check looked for the
    key by name, and the old key has the same name, so it read as "half done". It now looks inside the key, the way
    migration 019's check already does.
  - Seed 010 (the main English words) was taken as already there on an older database, so 102 words added to that file
    later (analytics, LinksPage, API keys, error pages) never arrived. It now has no check and simply runs again, which
    is safe because it only adds words and never changes one.
- 🐛 Review of the test (same piece): it now matches rows only by a unique key that cannot hold NULL (it had been
  matching tblFeatures by legacyColumn, which is NULL for most features, so 26 of 37 rows were compared as one), stops
  when two rows would share a label, compares each table's row count, and compares whether each date-time is set. A
  small invented pair of databases proves each rule. The same kind of fault as seed 010 was fixed in seed 095 (no check
  now; it only adds words) and seed 092 (it changes words, so it keeps a check, which now also looks for a word added
  by #253).
- 📋 Four differences remain and are reported, not fixed (each needs a new SQL file or a decision): an older database
  keeps the unused procedure `sp_logActivity` and the unused setting `analytics.geoip_enabled`, never gets the setting
  `linkspage.adult_domains` (the code falls back to its own list), and keeps the older HTML and CSS of the five LinksPage
  templates. The test lists them and fails on anything else.
- 🚧 Not yet reviewed.

### 🧙 Upgrade and recovery screens in the setup wizard (W7c, #383)

- ✨ On an installed site `admin.go2my.link/setup/` now lists the database steps that are waiting and runs them, a
  few seconds per request, with a "Continue" button. No JavaScript is needed.
- 🔒 Steps that change or remove existing data need the site closed and a backup made since it was closed (or a tick
  that you exported it in phpMyAdmin). Removing data needs a further tick. Backups can be downloaded after the
  password is typed again. A test copy runs only the steps that add; a recovery code cannot download.
- 🔒 A tick counts only for the closing its form was made for, so a double click or a resent form cannot run a step
  with an export made before the site was closed. On a test copy, a hand-made answer cannot mark a live-only step done.
- 🐛 An upgrade's 30-minute closing never shortens or lifts the old-data hold or a closing switched on by hand (#409).
- 🚧 Not tried on the real host, with a large database, or with a screen reader. Not yet reviewed.

### 🔧 A full server path is accepted by the upload again (#384)

- 🐛 The upload refused every path starting with "/" (for example `/home/USER/go2mylink`), although
  `docs/DEPLOYMENT.md` allows it. It uploaded nothing, so no harm was done.
- 🔒 The key-making script refuses a key file that is a link.

### 📦 Building and signing a release (#384, piece U3)

- ✨ `scripts/build-release.sh` builds a release from one Git commit: a zip of `web/` without the server's own files,
  and its signed-to-be list of contents (`release-manifest.json`). The version and build number are read from that
  commit's `version.php`; a version, build or tag given to it is only checked. The result is checked with the site's
  own rules before it is kept.
- 🔑 `scripts/release-keygen.php` (for the owner to run; the secret key goes only to a new private file outside any Git
  repository and is never shown) and `scripts/release-sign.php` (signs a manifest or channel list). No key has been made.
- 🔁 The upload and the release checks now read ONE list of protected paths, `web/_functions/protected_paths.txt`.
  The upload's patterns are unchanged.
- 🔒 From the U2 review: each leading part of a path is checked both as a file and as a folder; build numbers stop at
  999999; one release's files may total 256 MB at most; `version.php` can be checked against the signed version and
  build without running it; a wrong function name in `update_keys.php` is corrected.
- 🚧 No release workflow yet (U4), nothing is published, and no channel-list maker yet. Not yet reviewed.

### 🔏 Checking that a release is genuine and may be installed (#384, piece U2)

- ✨ New file `web/_functions/update_verify.php`: checks the signature on a release's list of contents (the
  "manifest") and on the list of newest releases per channel, using Ed25519 through PHP's built-in sodium functions.
  The signature is checked before the file is read. A file must be in one exact JSON form, with exactly the expected
  fields, each of the right type; file paths that climb out of the folder, or that name the server's own files
  (passwords, uploads, logs and the rest of the upload's "never touch" list), are refused.
- 🔑 New file `web/_functions/update_keys.php`: the public keys a release may be signed with, each with a key ID and
  optional start and end dates or a "revoked" mark, so the key can be changed later (D-125). **It is empty on purpose:
  until the owner adds the first key, every release is refused.** The GitHub upload is not affected.
- 🔢 The build number is now part of the signed manifest and of the signed channel list, and part of the archive's
  name (`go2mylink-<version>-build<N>.zip`, D-139). It must be a whole number: text such as `"5"`, or `5.0`, is refused,
  never converted. Changing it after signing breaks the signature, so an old release cannot be passed off as new.
- ✨ One function, `g2ml_releaseMayBeOffered()` in `web/_functions/version.php`, now decides whether a release may be
  offered to a copy: the copy follows its channel, its build is higher, and its version does not go backwards. The same
  version with a higher build is accepted (a rebuild), here and in the U1 rules alike. `g2ml_releaseIsNewer()` now
  takes build numbers as they arrived and answers "not valid" for anything that is not a whole number.
- 🚧 (Written at U2; the download, install button and screen now exist, U5 to U8.) Not yet reviewed. Not tried on the real host
  (whether its PHP has sodium is a checklist item).

### 🚧 Database backups in pieces (W6, #383)

- ✨ New file `web/_functions/setup/backup.php`: a backup of the tables an upgrade is about to change, or of every
  table (a partial one also takes the tables that foreign keys would change with them), written a few seconds at a time to `_backups/upgrade/<run>/`, one gzip file per table, split at about 20 MB
  of SQL. A request that is cut off is carried on by the next one. A backup says "complete" only when every table is
  done and every file is there.
- 🔒 The folders and files are private, only the live copy can make or download one, and a download needs a password typed
  in the last 10 minutes. The timed clean-up removes backups after seven days (D-126), whether or not retention is
  switched on.
- 🚧 No screen calls it yet (that is W7c). Not tried with phpMyAdmin or on the real host. It is not one single
  snapshot: the site keeps running while it is made. Stored procedures are not included (they come from the site's
  files).

### 🔒 The setup wizard's guess limits can no longer be beaten by sending guesses at once (#408)

- 🐛 Each request reads the clock when it starts, then waits its turn to update the record of wrong guesses. A
  request that read the clock a second earlier but got its turn later treated the newer entries as "from the future",
  dropped them, and saved the record without them. Guesses sent together across the turn of a second could therefore
  get more checks than the limit (eight or more instead of five passwords; likewise for codes and the hourly lock).
- 🔒 Such entries are now kept, so the limits hold. Only an entry dated more than two minutes ahead (the server's
  clock was put back) is reset to "now", and that reset is saved, so it expires after the usual time (D-137).
- 🧪 New tests that fail every time without the fix; the forty-at-once test now has half its requests read the clock a
  second later.

### 🏷️ The code now says which version and build it is (#384, piece U1)

- ✨ The code carries a version number (`1.0.0-rc.1` for now) and a separate build number (starting at 1) that only
  ever goes up. New file `web/_functions/version.php`.
- ✨ Rules for the future update checker: which of two releases is newer, and which releases each copy of the site
  takes (the live site only finished releases; an unrecognised copy none).
- 🚧 Nothing uses this yet, no page shows it, and nothing raises the build number automatically.

### 🚧 Maintenance mode (W5, #383, #407)

- ✨ The main site can be held closed while data is being changed. Pages still show, but forms and the API's changes
  are answered "503, try again shortly" (with `Retry-After`), the dashboard shows the maintenance page, and timed
  jobs wait. Short links and `lnks.page` are never paused, and the setup wizard stays reachable, with a button to
  open the site again.
- ✨ An installation holds the site closed from the database build, unless its box is unticked (for a site bringing
  no old data). It reopens when the moved data first passes its check, when the import is finished or discarded, or
  when the installation is finished without the import having been started. The wizard says when the site is closed
  and has a button to open it. A finished, locked site is never offered this.
- ✨ A timed pause that runs out reopens the site and e-mails the global administrators (D-127). Nothing starts one
  yet: that comes with the upgrade screens.
- 🗄️ Seed `127_maintenance_mode.sql` adds `maintenance.until` and the wording. New file
  `web/_functions/maintenance.php`.
- 🚧 Not tried in a browser or on the real host, and the e-mail has not been sent for real.

### 🚚 The setup wizard can bring the old data across (#389, #383)

- ✨ `admin.go2my.link/setup/` has a stage that reads the old MWlink database live (read only), checks it, copies it
  into a temporary database a batch at a time, checks, moves and verifies it, brings newer records, and empties the
  temporary copy when finished. It can be run during the installation or later by a signed-in global administrator.
  Every step checks who is asking again (D-134, D-135); the old password is kept only encrypted. New files:
  `web/_functions/setup/old_stage.php` and `old_stage_screens.php`; new two-server test
  `tests/two_server/09_wizard_test.php`; the new cookie `g2ml_old_source_key` is in the browser storage list.
- 🚧 Not built yet: a banner on the dashboard while the move is unfinished, entries in the activity log, and "copy
  the history again from the start". Not run with the real data, on the real host or in a browser.
- 🐛 Review fixes (#389): "Check the result" no longer runs the whole of `verify_old_data_move.sql` in one request
  (16 seconds on 620,000 invented history rows, minutes on MariaDB with the real export, where the host may stop a
  request at 30 seconds). The file is now cut into named parts (`-- @@piece` lines, which are comments, so running
  it whole by hand works as before), and the wizard runs it a part at a time, the history in ranges of numbers
  sized to take about two seconds each. Each part's answers are saved at once in the temporary database (table
  `g2ml_verify_results`), so a stopped request loses at most one part, and the result is worked out by the file's
  own last part from the saved counts. A run notes a fingerprint of the copy and the move's records and starts
  again by itself if they change, so a result never mixes two states of the data. The lists stay viewable on the
  page until Finish, and accepting them is a separate button that is refused unless that person's page has shown
  that run's lists. New file `web/_functions/setup/old_verify.php`.
- 🐛 A copy left in the temporary database by an earlier run is no longer used again without asking: the report
  says so, and the copy starts again from nothing only when the person ticks the box.
- 🐛 Every save of the wizard's note, and the statement that names the owner of old links before each move file,
  is now checked: a failure is reported and never shown as success.
- 🧪 The database tests run every check after moving both ways (whole and in parts) and insist on the same lists
  and overall line, including planted faults; a new test covers tiny ranges, a stop part way, a missing part and
  data changing under a run. The wizard's two-server test now also covers: the gate asked again inside the copy,
  move and check loops (several steps a request), the stage's own HTTPS check, the move's record tables in the
  "refused requests change nothing" comparison, a held lock, requests killed after 004, after a history batch,
  after a part of the check, at the end of the check and during Finish, and an earlier copy left behind.

### 🗄️ The old data move now runs on the real export (#402, #403)

- 🐛 The old history (`tblActivityLog`) holds short codes up to 157 characters and request methods up to 16,
  longer than the new columns (50 and 10), so the move stopped. The new `shortCode` and `requestMethod`
  columns of `tblActivityLog` now hold 255 characters, so old history is copied exactly (D-018). New
  migration `061_activity_log_old_lengths.sql` (with its undo, which refuses while a longer value is stored)
  widens an existing database. New rows are still cut to 50 and 10 as before.
- ✨ The command-line copy checks, before the long copy starts, that every old value fits its new column,
  and names any that do not (names and lengths only, never a value).
- ✨ The plan engine has a new read-only probe, `columnLength`, used by migration 061.
- 🐛 The old `[default]` organisation is no longer left behind as "handle already taken". It joins the new
  `[default]` with its accounts, categories and links (D-138); its administrator comes across as an
  ordinary user, its links go to `--links-owner` (D-028), and its short web address becomes an extra
  address of `[default]`. The dry run and verification count it correctly, and verification section 3f
  shows what it brought.

### 🏗️ A first installation in the setup wizard; the old installer is gone (#383, W7b of the install and upgrade plan)

- ✨ `admin.go2my.link/setup/` now installs a new site: it checks the server, takes the database details and
  checks them (version, rights, text rule, nothing else in the database), builds the database through the plan
  engine as many steps at a time as fit in one request, makes the first global administrator, and locks itself
  when you press "Finish the installation". It needs no command line and no JavaScript, and can be left and
  resumed. New files: `web/_functions/setup/install_steps.php` and `install_screens.php`.
- 🗑️ `web/Go2My.Link/public_html/install/` is removed. `scripts/sftp-deploy.sh` no longer protects that folder,
  so an upload that deletes old files removes a copy left on a server.
- 🐛 Changing the database details keeps the encryption keys and every line added to `auth_creds.php` by
  hand, and keeps a copy of the old file (#324).
- 🐛 The server check now includes the `dom` extension and web requests from PHP (#381).
- ⚠️ A database filled by hand (phpMyAdmin) has no record of its installation, so the wizard refuses it.
- 🚧 Not built yet: upgrade and repair (W7c). Not tried on the real host or looked at in a browser.
- 🐛 From the review of the above: the recovery screen and the install guide no longer advise deleting
  `auth_creds.php` (it holds the only copy of the encryption keys); a double click on "Create the
  administrator" now ends on the success page; a build request killed by the host no longer makes the same
  browser wait ten minutes; the kept copy of an old `auth_creds.php` is named on screen; a tested PHP version
  is shown as "OK", not "Note"; and more of the wizard's guards have their own tests.

### 🚪 The setup wizard's front door: who may open it (#383, W7a of the install and upgrade plan, D-121, D-133 to D-135)

- ✨ A new page, `admin.go2my.link/setup/` (`web/Go2My.Link/_admin/public_html/setup/index.php`), with its rules
  in `web/_functions/setup/wizard_access.php`. It decides who may use the new setup wizard and nothing more; the
  install, upgrade and repair screens come next (W7b, W7c). It does not load the rest of the site, so it works
  while the database is empty or broken. The site's state decides the way in: a new site asks for the install
  code from `_auth_keys/.install_token`; a working site asks a global administrator to sign in again on the
  wizard's own sign-in; a site nobody can sign in to offers a one-time recovery code, written to
  `_auth_keys/.setup_recovery_token` on request, which works once for 60 minutes. Once any global administrator
  exists the install code is never offered again, even if the lock file has gone.
- 🔒 It fails closed. Refused: plain HTTP; a test copy, except for a global administrator's sign-in (a test copy
  shares the live database, so it is never installed or recovered here); a lock file, credentials file or count
  of guesses that cannot be read. The sign-in refuses an account that is not a global administrator now, is
  switched off, suspended, locked or erased, must change its password, or uses two-step sign-in (the wizard
  cannot check the second step yet, so it does not let such an account in on its password alone).
- 🔒 Wrong guesses are counted in a file, not the database, before each guess is checked, so many requests at
  once cannot get more tries: five wrong passwords or ten wrong codes stop one connection for 15 minutes, and
  twenty wrong passwords in an hour, or sixty in a day, from anywhere lock the sign-in until a recovery code is
  used (#458). The file keeps no addresses, only a keyed hash of each. Wrong passwords are kept for a day and
  wrong codes for an hour.
- 🔒 A stranger cannot keep the owner out (D-137): a recovery code typed while the sign-in is locked unlocks it
  and lets that person in (on a test copy it only unlocks), a new lock does not end sessions already signed in,
  and IPv6 addresses are counted by their /64 network block. The count file is replaced whole on each change, so
  a full disk cannot leave it broken. The wizard's session files that have run out are deleted on the next visit.
- 🔒 Its own session cookie (only for `/setup/`, HTTPS only, hidden from scripts, never sent from another site),
  a new session number whenever access is granted, its own CSRF code on every form, a check that a form came
  from this site, 30 minutes after the last action and 8 hours at most, and the session ends at once when the
  site changes under it (the install finishes, the signed-in account is suspended). Pages are never stored,
  framed or indexed. Nothing it does writes to the database.
- 🧪 Tests: the decision tables, the code files (private, made once, used once, a planted link never followed,
  a wrong guess never destroying the code) and the page itself, run as a browser would in a child process on
  a copy of the folder layout; on MySQL 8.4 and MariaDB 11.4 the accounts that count, the sign-in by user name
  or e-mail address, the limits, the lock and unlocking it, a signed-in person put out when their account is
  suspended, a test copy, and that every refusal leaves every table as it was. Each protection was also
  removed once to show that a test fails without it.

### ⚙️ The plan engine for the install and upgrade wizard (#383, W4 of the install and upgrade plan, D-121, D-129, D-133)

- ✨ A new library, `web/_functions/setup/plan_engine.php`, decides which SQL steps a database needs and runs
  them. It recognises an empty database, an older one with no record of steps, one with the record, and a
  test copy. An older database is adopted by each step's read-only check, never by running a step to see.
  It builds the plan for a fresh install, an upgrade (before and after the new code) or a test copy (only
  steps that add, never one that changes rows already there), runs steps in bursts of about 20 seconds under
  the run lock, stops cleanly when the time is up, and carries on in the next request. A failed step stops
  the run with a plain sentence and is retried from the right place; a step cut off part way is waited for,
  recorded as done, run again or left for a person, depending on the server, its check and whether it is safe
  to run twice. The old-data move and the launch actions are only ever listed for a person. (Written at W4: the
  wizard's install and upgrade screens now call it.) It takes a connection and returns arrays; it never reads request
  data or prints.
- 🧪 Tests: the decisions from tables of record states with no database, and on MySQL 8.4 and MariaDB 11.4 a
  fresh install matching the command-line import row for row, a second run changing nothing, stop and
  carry on over new connections, adoption of an older database, a test copy, two runs at once, a failing
  step, cut-off steps and a stale resume.
- 🐛 Review fixes, each found on MySQL 8.4 and MariaDB 11.4 and each with a test that failed first:
  - A finished install can no longer be "installed" again. Before, asking for a fresh install on a database
    the engine had installed wrote every upgrade step added since as baseline, so it never ran. Now only an
    empty database, or an install the engine started and has not finished, takes a fresh install, and the
    baseline is written only while no upgrade step is recorded yet.
  - The engine now sets the database session itself (utf8mb4 text, the UTC time zone, foreign key checks on
    and the strict SQL mode, as `000_create_database.sql` does) on every connection it is given, when making
    a plan, when running, and again before every step. Before, steps ran with whatever the connection had, so
    stored procedures could keep the wrong SQL mode and times could be written in the wrong time zone.
  - A step that calls a stored procedure is no longer at risk of being started twice. While a procedure runs,
    the server's list of running statements shows only the statement inside it, not the marked CALL, so a
    cut-off step looked finished. Each request now holds a server "step lock" for as long as it works, which
    the server keeps until it has finished the last statement of a request that died; while another
    connection holds it, a cut-off step is waited for. The live site's own queries never take it, so they
    never hold the engine up. `docs/DEPLOYMENT.md` says exactly what this promises and what it does not.
  - A cut-off step that is safe to run twice now always runs again from its top. Before, it was recorded as
    done when its check held, though a check looks at only some of a step's changes and the step may have
    stopped part way. "Record as done" is kept only for steps that are not safe to run twice.

### 📒 The upgrade ledger and the run lock (#383, W3 of the install and upgrade plan, D-121, D-125 to D-130, D-133)

- ✨ Two new tables, `tblUpgradeLedger` and `tblUpgradeRuns` (schema `060`, migration `060` with its undo
  file), and a library, `web/_functions/setup/ledger.php`. The ledger records which SQL steps have been
  applied, with the SHA-256 of each file, who ran it and when, how many statements ran and how it ended
  (started, done, failed, interrupted, baseline, adopted or skipped). It never stores statement text or data
  values, and the one sentence it keeps has quoted values and addresses masked. A step still started when its
  run has ended or gone quiet is found as interrupted. An existing database is adopted by recording its steps
  as baseline without overwriting any real record. (Written at W3: the plan engine and the wizard now call it.)
- 🔒 The run lock stops two administrators, or two browser tabs, running the steps at once. It is a table row
  with a heartbeat, not `GET_LOCK`, which ends with each web request's connection and may be refused on shared
  hosting. A holder silent for 10 minutes is reported as stale, and another run can take it over only when
  asked; the old holder then cannot renew it and knows to stop.
- 🧪 Tests: the steps and states, interrupted detection, two connections and four racing PHP processes for the
  lock, heartbeat, stale takeover, the migration run twice, the undo, and schema file, migration and the
  library's own creation ending in the same shape, on MySQL 8.4 and MariaDB 11.4.

### 📜 The old history's four extra columns now come across (#383, L2 of the live-import plan, D-018)

- ✨ The old activity history of the 2026-12-08 export has four columns the move did not read:
  `toolVerBuildTime`, `logReqIPHex`, `logReqData` and `requestLastUpdate`. D-018 says the history
  is copied complete and unchanged, so step 007 now copies them into the new row's `logData` under
  the same names, as the old text. The verification compares them too. For an erased account's new
  rows, and when a person is erased later, the hex IP address (`logReqIPHex`) and the request data
  (`logReqData`, which probably repeats the old key, username and browser details) are replaced
  whole with `[erased]` like the IP address itself (D-038 applied). Other people's rows keep
  `logReqData` exactly.
- 🔒 The check before moving counts, and never shows, old rows whose request data holds a
  password-like word (`pass`, `pwd`, `secret`, `token`, `key`), and stops until the owner accepts
  that with the new option `--accept-request-data`.

### 🏢 An organisation answer is used only for its own organisation (#379, D-113 to D-116, D-119)

- 🐛 A person asking for their account to be erased, while the only member of an organisation, is
  asked whether its details are removed or kept. Nothing recorded which organisation the answer was
  about, so if they then moved to another organisation, the erasure applied their answer to that
  one, though they were never asked about it. Now the answer, when it was given, and each e-mailed
  question are stored with their organisation, and an answer is never used for another. Someone who
  has moved and is the only member of a new organisation is e-mailed about that one (D-040).
- ✨ A "remove" answered about an organisation the person has since left still applies to it (D-113),
  but only if nobody else has been in it since they answered, even somebody who has since left or
  been erased (D-115). That is judged from when somebody last joined it by invitation (a new
  `tblOrganisations.lastJoinedAt`) and from whether any other account in it was created or changed
  since; when it cannot be shown, nothing is removed. Every such organisation is kept in a list, so
  an earlier one is never dropped, and a newer answer about the same organisation replaces it. Each
  removal is kept in the activity log as a security record (`org_choice_left_removed`).
- 🔒 No answer by the deadline never removes an organisation the person has left (D-116). A "remove"
  from the deadline is stored with no answer time, so it is never taken for one the person gave,
  even if they leave the organisation before the erasure. For the one they are still in it still
  counts as remove (D-040), but, like a stored "remove", only if nobody else has been in it since
  they were asked (D-119); asked again about the same organisation, the first ask time is kept. Removals are measured from when the question
  was asked (a new `orgChoiceAskedAt`), which looks further back than when it was answered.
- 🔒 An answer and a running erasure lock the account first and the request second, so they cannot
  wait on each other in a circle; a database fault on the answer page asks the person to try again
  instead of calling the link invalid. Joining by invitation stops on any failed step, tries a
  deadlock again, and asks the person to try again when a lock wait runs out.
- 🔒 Every removal is decided under the same database locks as the removal itself, immediately before
  it, so somebody joining during an erasure keeps the organisation. Accepting an invitation now locks
  the organisation and the invitation and is refused for a removed organisation.
- 🔒 An answer from the e-mailed link is only taken if, at that moment, the link is still the same
  one and the question is still about the organisation the page showed. An answer that arrives once
  the account is erased, before the request is marked done, is carried out at once.
- 🐛 The Delete Account page sends which organisation it asked about; if that is no longer theirs
  when the form arrives, the answer is not stored and the page says so. While a request waits, the
  page says what will really happen about an organisation they have left, or about an old answer.
- 🔒 Answers saved before this change are read the safest way: an old "keep" is kept; an old "remove"
  is not used and the person is asked again; an old question answered on its page is saved with the
  organisation the page showed. One left to its deadline on an erased account removes nothing: the
  person is told to contact us if they want the details removed (D-114), and it is recorded in the
  activity log (`org_choice_unconfirmed`).
- 🐛 Organisation handles are compared as the database compares them (capital letters do not matter).
  The answer page no longer fails on a database fault while checking the columns.
- 📝 The data download lists the organisations an answer was about and when it was given.
- 🗄️ Existing databases need migration `059_org_choice_organisation.sql` (five columns) and seed
  `122_org_choice_organisation_words.sql` (checklist row A80). Without the migration no "remove"
  answer is carried out.

### ⏳ An expired account type grant loses its powers at once (#382)

- 🔒 A grant with an end date (for example a global administrator for a week) now stops counting the
  moment it runs out. Before, the stored role stayed as it was until somebody gave or removed a type,
  so the dashboard, the programming interface and other checks went on treating the person as an
  administrator. Every check now works the role out from the grants as it reads it.
- 🧾 A global administrator whose grants of that type have all run out or been removed counts as an
  organisation administrator (if that grant still stands) or an ordinary account. An organisation
  administrator whose Admin grant for their organisation has run out counts as an ordinary account.
  An administrator with no grant of that kind at all (a role set straight in the database) keeps it.
- 🕓 The stored role is written back when the person next uses the live site, and by the timed
  clean-up job (whether or not clean-up of old data is switched on). Test sites never write it.
- 🔁 Giving somebody a type they hold but which has run out now renews it. Before, nothing happened.
- 🛡️ A database fault while working a role out again after a change now changes nothing; before, it
  could write "User".
- 🚪 The message after a refused sign-out now says the likely reason (the page was open too long or
  already used). On a test site whose database lacks update `058`, the signed-in devices page now says
  why it lists and signs out nothing, instead of "none found" or "please try again".
- 🌍 Seed `126_expiry_and_signout_words.sql` (two sentences). Owner action **A84**.

### 🧰 Follow-ups: signing out, signed-in devices, the anti-robot check, organisations, test-site sign-in (#372, #376, #377, #380, #369)

- 🔒 Signing out now needs the "Sign out" button's form with its form token (#372). Before, any
  website could sign a person out by linking to `/logout` or loading it as an image. A plain visit
  to `/logout` now shows a page with the button. The main site and the dashboard each have their own
  `/logout` (the dashboard's security policy lets its forms post only to the dashboard itself); the
  account menu's "Log Out" is a small form on both and works without JavaScript. After signing out
  of the dashboard the browser stays on the dashboard and is told it is signed out.
- 🌍 The signed-in devices page (`/profile/sessions`) no longer has English written only in the
  code: every message, label, button and question goes through the translations (#372).
- 🔒 If the settings cannot be read, the anti-robot check is no longer treated as switched off
  (#377). The settings are tried once more; if they still cannot be read, forms that always ask for
  the check (sign-up, contact, forgotten password, a new confirmation link, the home page link form)
  are refused with "try again in a few minutes". Sign-in asks for the check only after repeated
  failed tries, so a person who types the right password still gets in.
- 🔒 A site key may no longer equal any secret key, whichever was typed last (#377): a new secret
  key equal to the other service's public site key used to be accepted. The staff page also says
  that a form open while the service is switched is refused once.
- 📝 `auth_creds.example.php` and the installer no longer define or describe CAPTCHA constants
  nothing reads, and point to `/staff/captcha` instead; the deployment guide's recovery steps now say
  that "0 rows affected" can mean "already set" as well as "row missing", with a query to tell (#377).
- 🐛 When the settings cannot be read, sign-ins are no longer cut short, ended or renewed by the
  built-in lengths, which may be shorter than the ones a global administrator set (#376).
- 🔒 An organisation administrator can no longer remove a global administrator from the
  organisation (#376). Whether an account is a global administrator now trusts the stored role only
  when it has no global-administrator account type at all, and the step that puts the role back
  after an organisation change checks again, so a revoked type is never undone by a stale role.
  Creating an organisation no longer lowers a global administrator's session role to Admin.
- 🐛 Chrome, Firefox and Opera on an iPhone or iPad are recognised by the device check (#376).
- 🔒 On a test site, if its sign-in choice cannot be read, the gate shows no password box and takes
  no password: it says the check cannot be made just now (#380). Setting a test site back to its own
  sign-in ends every sign-in on it and every unused hand-over, so nobody stays in through a
  go2my.link sign-in the site no longer accepts; the staff page says how many were ended.
- 🔒 On a test site's dashboard, the signed-in devices page lists and signs out only that test
  site's sign-ins; it used to end the person's live sign-ins too (#380). A password change still
  ends them all.
- 📝 The hand-over page's security policy was checked by reading it: the main site allows its own
  small scripts, and the page adds the one target address to where forms may go, so the automatic
  post runs (#380). A comment on `/test-sites` that overstated its 404 is corrected.
- 📝 Starting a session on the main site only when something needs one (#369) was looked at and
  left: every page makes a form token before it is sent, so it would need a larger change. The
  reason is written in `session.php`.
- 🗄️ On deploy: seed `124`; checklist row A82. Not yet reviewed by a second reviewer.

### 📚 Goals, requirements and plan documents (#315)

- 📝 New: `docs/GOALS.md`, `docs/REQUIREMENTS.md` and `docs/PLAN.md`, linked from the README and the
  assistants' entry files. The README's old progress tables were removed. Four old plan and status
  documents now end by saying they are closed.
- 📝 The owner's earlier decisions on #243 that this repository records are copied into
  `docs/decisions/older/` (43 records; numbers 24, 39 and 44 are not recorded here).
- 🧪 A new unit test checks the shape of the decision register.

### ✅ More automatic checks, and a steadier timing test (2026-12-01, #341, #375, D-054)

- ✨ New workflow `quality.yml`. One check can block: every copied library file must be listed, with
  its fingerprint, in `.github/lint/copied-libraries.json`.
- ✨ Warning only, and **none has run yet**: known faults in the copied libraries (asked of osv.dev,
  also weekly); 80% coverage of changed PHP (PCOV); HTML validity, accessibility (pa11y with axe)
  and speed (Lighthouse CI) of pages built by the local test web server; a Semgrep security scan.
- 📝 Each new check becomes blocking after its first clean run on GitHub, and the speed check stays
  a warning (D-117). Contacting osv.dev and semgrep.dev is accepted (D-118). The weekly library
  check fails its run on a finding. The outside hosts the jobs contact are listed in
  `docs/CI_CHECKS.md`.
- 📝 Still missing: CodeQL (an owner setting) and the W3C Nu HTML checker. See `docs/CI_CHECKS.md`.
- 🐛 The test that a switched-off account takes as long to refuse as a wrong password now compares
  the fastest of five timings on each side, so a busy machine is less likely to fail it (#375). It
  still requires 0.6 of one password check.

### 🧪 A staff page for a test site's own values (#158, D-056, D-070, D-071, D-086)

- ✨ New page `/staff/test-copy` on a test site's dashboard (alpha, beta, release candidate), for
  global administrators (checked against the database). For every site-wide setting, piece of
  wording, plan, feature, plan value and built-in LinksPage design it shows the live value beside
  the test site's own, and lets you change one, make one follow live again, put a whole kind back,
  or put the whole test site back (by typing its name). A view shows only what was changed, and
  the wording can be searched by language and key. Works without JavaScript.
- ✨ Only differences from live are kept; saving live's value again makes the row follow live. Each
  value is checked against what its column may hold, and a setting against the live row's type and
  allowed values. Keys live does not have are refused, except new wording in a language live knows
  and a plan value live has no row for. Shared settings are listed with live's value only; secret
  ones are not listed; neither can be saved. A setting live holds only as a Default row is saved
  under that scope, so it keeps live's type. Values are stored trimmed as they are checked, and a
  hand-typed row with other capitals or a trailing space is replaced, not kept beside the new one.
  Saving a setting removes the copy's own row at the other level, so it cannot outrank the new
  value, and new wording typed again with other capitals keeps its first spelling.
- 🔒 More settings are always live's on a test copy, because they decide what is written into
  shared records (owner decision D-112): `linkspage.adult_domains`, `legal.terms_version`, the three
  `shortcode.` settings, the two `cuercode.scan_source_` settings, `analytics.geoip_db_path`, and every `captcha.` setting (the
  site keys now go with their secret keys). A test copy ignores its own value for them.
- 🐛 A test copy's own value for a setting live holds only as a Default row now keeps live's type
  (it was read as text, so a switch set to off still counted as on).
- 🔒 The page writes only `tblTestCopyValues` and the activity log, and other test sites are never
  touched. Every change and reset is logged (`test_copy_value_changed`, `test_copy_value_reset`,
  kept even with activity logging off), never with a design's HTML. If the test site cannot read its
  values, the page warns in red and switches saving off; damaged rows can still be removed. The
  wording and design forms warn that what is saved there is shown unfiltered. On the
  live site the page only links to the three test sites, and reads none of their values; a copy
  marked neither live nor test is refused. The menu entry appears on test sites only.
- 📝 The deployment guide's hand-written SQL for changing and resetting a test site is replaced by
  the page.
- 🗄️ **On deploy to an existing database:** apply seed `121_test_copy_values_words.sql` (checklist
  row A79; the words only). No table change.

### 🔀 How people sign in on each test site (2026-12-01, #158)

- 🐛 Signing in on a test copy (alpha, beta, release-candidate) no longer sends anyone to the live
  site (D-057). The page after signing in is the copy's own `/test-sites` page; the dashboard's
  "please sign in" redirect goes to the copy's own sign-in page; the sign-in page accepts a full
  address only on the copy's own dashboard, and the live site refuses a test copy's. The
  forgotten-password, new-password and sign-up pages send someone already signed in to the same
  places. The live site behaves as before.
- ✨ A global administrator can choose, for each test site, on the live page `/staff/test-access`,
  how people sign in there (D-072, D-111): **its own sign-in** (the default), **sign in on
  go2my.link** (the test site shows only a button; the password is typed on go2my.link each time
  and the person is brought straight back; signing out of the test site leaves go2my.link signed
  in), or **one sign-in shared with go2my.link** (the same, plus one press for someone already
  signed in on go2my.link, and signing out on go2my.link signs them out of the test site). Anything
  but the default shows a warning and needs an "I understand" box ticked, checked by the server.
  Each change is logged.
- 🔒 Only go2my.link makes these hand-overs, for the test site's main address only, after checking
  that the person is named for that test site or is a global administrator; nothing on a test copy
  starts a sign-in on go2my.link. A test site accepts a hand-over posted from `https://go2my.link`
  only while its choice is "live" or "shared", and counts an unreadable choice as "stay". The
  one-press button carries a form token; the way back after a password sign-in uses a one-time code
  that works only in the same browser, within ten minutes. `?copy=` can name only the three test
  sites. Handed-over sign-ins are unticked, refused for an account that must set a new password,
  and still checked for the Terms.
- 🗄️ Seed `123` (three settings `auth.test_signin.alpha`, `.beta`, `.rc`, all "stay", and the words).
  No migration.

### 📜 Older accounts accept the Terms at their next sign-in (2026-12-01, #365)

- ✨ Accounts with no acceptance of the Terms recorded (moved from the old service, made before the
  sign-up boxes of #355, or the installer's first administrator) are shown a new page, "Accept the
  Terms to carry on", with the same two boxes as sign-up: "I accept the Terms and have read the
  Privacy Policy" (with links) and "I confirm that I am 16 or over" (D-095, D-084, D-085). Ticking
  both saves the date and the Terms version on the account, as sign-up does, and goes on to where
  the person was heading. A date already saved is never changed.
- 🔒 Until then the person reaches only that page, signing out, the legal pages, the pages opened from
  e-mailed links (confirming an address, the organisation choice before an erasure), the public
  information pages, display settings and, on the dashboard, Privacy & Data (the data download and
  the file itself, deleting the account, cookie choices) and their profile (correcting their details,
  changing their password, signing other devices out; D-109).
  Every other page and form sends them to the acceptance page; the home page's link form answers by
  script with a 403. The menu shows only what is open. Their short links and LinksPages keep working.
- 🔒 Checked on every request, so it also covers sign-ins already running, sign-ins rebuilt from the
  "Keep me signed in" cookie (#368) and the test-site hand-over (#357).
- 🔑 Their API keys are paused (D-108: 401 with their own message, and "Paused: Terms not accepted" on the API
  Keys page) and work again as soon as they accept; nothing is written to the key. The API manual
  says so.
- 🛟 Fail-safe: if the code is uploaded before migration `056`, nobody is held back and no key is paused.
  The check is told which page is asked for by the entry points themselves, not by the web server's
  `SCRIPT_NAME`, so a host that sets it differently cannot close the acceptance page.
- ℹ️ A new version of the Terms does not ask anyone again (D-110; not built before launch).
- 🗄️ Seed `120` (the words). No migration of its own.

### 🧹 Data download files are no longer left behind (#371)

- 🔒 Test copies (alpha, beta, release-candidate) and copies nothing identifies no longer make or send
  personal data downloads. Their files were never cleaned up. On a test copy the Export page says to
  use the live site, which holds the same data; on a copy nothing identifies it asks people to
  contact us. Local development with `php -S`, or with a marker file saying `live`, still works.
- 🐛 The expired-download clean-up keeps the stored path when the file is outside this copy's exports
  folder or cannot be deleted, counts it and tries again. Such rows go to the back of the queue (at
  most 50 are retried a run), so they do not hold up others, and one line per run is logged.
- 🐛 A stray file that cannot be deleted is now logged and counted. An unreadable exports folder is
  reported by its own name, not as a database failure.
- 📝 The Timed Jobs page says that half-written and unrecorded download files are removed even with
  the clean-up off.
- 🗄️ Existing databases need seed `119_data_download_copy_words.sql`.

### 🤖 A staff page for the CAPTCHA keys (#374, D-103)

- ✨ New page `/staff/captcha` for global administrators (checked against the database): set the
  Cloudflare Turnstile or Google reCAPTCHA v2 site key and secret key without a command line or
  database editing. The secret is stored encrypted, never shown again, and kept when the box is
  left empty. Removing keys, or leaving the check off or incomplete, needs a tick box.
- ✨ Both services can keep their keys, and the page chooses which is used (D-107, new setting
  `captcha.provider`). A service without both keys cannot be chosen. With no valid choice, or an
  incomplete chosen service, Turnstile comes first as before. Switching the service in use needs a
  tick box. The choice is shared by every copy and set on the live site only.
- 🔒 A site key identical to a secret key is refused, because the site key is public. Changes are
  logged without any key. Test copies can only look. The page does not contact the provider, so it
  cannot tell whether a key is right.
- 🗄️ **On deploy to an existing database:** apply seed `118_captcha_settings_words.sql`
  (checklist row A76; one setting and the words). No table change.

### 🔑 "Keep me signed in" (2026-11-30, #368)

- ✨ The sign-in page has a "Keep me signed in" box, unticked (D-100). Unticked, nothing changes: the
  sign-in ends when the browser is closed or 24 hours after signing in. Ticked, a cookie keeps the
  person signed in on that browser until they sign out or have not used the site for 30 days; using
  it renews it, at most once a day (D-099).
- ✨ Global administrators have their own length, 24 hours, ticked or not, also when promoted while
  signed in (D-101). A new staff page, `/staff/sign-in-length`, sets both lengths (1 to 365 days, 1 to
  720 hours); a shorter length applies at once; every change is logged; read-only on test copies.
- 🔒 The cookie is refused and deleted unless its sign-in is still on, in date, ticked and made on the
  same copy of the site, and the account is on, not suspended, confirmed and not waiting for a forced
  new password. A cookie used by a plainly different browser or system ends the sign-in and is
  recorded as a security event.
- 🔒 Every request now checks that the account is still on, not suspended, confirmed and not waiting
  for a forced new password, and reads the role and organisation again, so a staff change reaches a
  long sign-in at once.
- 🔒 Changing the password and "Sign Out All Others" give this device a new sign-in token. Signing out
  on a test copy ends that account's sign-ins on all of that copy's addresses. Removing someone from a
  test site ends their sign-ins there.
- 🗄️ Migration `058` (two columns on `tblUserSessions`) and seed `116` (two settings and the words).
  The settings now load before the sign-in check.
- 🔒 A sign-in longer than its account may now have (after a promotion to global administrator, or
  a shorter length) is cut back to its last use plus the new length, and ends if that has passed,
  so an old unused cookie never comes back to life. Promotion cuts back running sign-ins at once.
- 🐛 A phone switching to its "desktop site" mode (iPhone or iPad shown as macOS, Android shown as
  Linux) is not treated as another device.
- 🐛 The staff page says so, and records it as failed, when sign-ins already running could not be
  shortened; saving the same lengths again retries.
- 🐛 Calling the programming interface (`/api/v1`) from a signed-in browser no longer replaces the
  browser's session cookie and signs the person out: the API starts no session at all.
- 🐛 On a test site, the e-mails that confirm an address and set a new password link to the live
  site (the accounts are shared), because the test site's gate stops anyone not signed in. The
  gate's sign-in page links to the live site's pages for both.
- ✅ Demoted or suspended staff lose staff pages at their next request, because every request reads
  the role and account status again; tested on all staff pages.
- 🔒 A kept sign-in unused for longer than the length it may have now is refused, even when its own
  expiry is later (for example after a shortening that failed).
- 🐛 Creating, joining or leaving an organisation no longer lowers a global administrator's role.
- 🐛 Organisation invitations sent from a test site link to the live site, like the confirmation
  and password e-mails.

### 🧰 One installation runbook (2026-11-30)

- 📝 `docs/INSTALL.md` is now the one set of steps for a new installation, with or without the old data,
  each with a check. `docs/DEPLOYMENT.md` and `docs/MIGRATION_PLAN.md` point to it (#318).
- 🐛 Corrected: migrations 016 and 019 are not for a new installation (019 stops with an error there);
  server paths have no `web` folder; there is no settings screen. The database user needs `CREATE VIEW`.
- 📝 The old data move is written for web tools only: run in phpMyAdmin with a check after each file and
  a stop rule. It needs a new database user, keeps `g2my.link` untouched until the move is verified, and
  never uploads the old export (D-010, D-015).
- 🚨 No backup is restored once `g2my.link` has switched; the leaked old database password and
  `public_html_legacy` are dealt with only after the last move run (#93).

### 📦 The personal data download holds more, and says what it leaves out (#366, D-096)

- ✨ The download now also holds: user name, language, picture address, last sign-in time and
  address and other account dates; private notes, category, tags, campaign tags and other details of
  short links; your own LinksPage HTML and CSS; browser details on sign-in and cookie-choice
  records; earlier download and deletion requests; API keys (name, permissions and dates, never the
  key); account types; your organisation (more detail only if you are its only active member); and
  invitations sent to your confirmed address. The file's version is now 1.1.
- 📝 The export page, the privacy dashboard and the "export ready" e-mail no longer say the file
  holds all personal data. The export page lists what is left out. A lawyer still has to confirm
  the contents (`docs/LEGAL_REVIEW.md`, box 18).
- ⚡ Large accounts: links and LinksPages are read and written a few at a time, and the file is sent
  to the browser from disk, so memory use no longer grows with them.
- 🔒 Download files are readable by the web server's own user only, get a random ending, and are
  written under a `.part` name until whole. Half-written files, and files no request points at, are
  removed after 3 hours by the clean-up, even with retention switched off (before: unrecorded files
  waited for the download's expiry period and only with retention on). Account erasure removes both.
- 🐛 One byte of invalid text no longer blocks a download.
- 🗄️ **On deploy to an existing database:** apply seed `115_data_export_contents_words.sql`
  (checklist row A73). No table change.

### ⚖️ Policy wording matched to what is stored (#367)

- 📝 The Privacy Policy (Sections 2.1 and 2.5) and the Cookie Policy now say that a display choice
  saved while signed in is stored on the account whatever the cookie choice. The cookie list's session
  and display rows were corrected to match.
- 📝 Privacy Policy Section 2.7 now says that sending the contact form also makes activity records
  (`contact_form` and, normally, `send_email`) with the internet address, browser details, referring
  page and, if signed in, account number, and when no such records are made. How long they are kept
  is left to the Section 7 rows, which follow the settings.
- 📝 Section 2.1 also says that an account's display choice goes on being used in the same browser
  after sign-out.
- ⚖️ The new wording has not been legally reviewed (D-014).
- 🗄️ **On deploy:** apply seed `117_policy_storage_words.sql` (checklist row A75). It overwrites
  three texts of seed `111`, including any edited by hand.

### ♿ More accessibility fixes and an accessibility statement (2026-11-30)

- 🐛 Edit forms keep what was typed when a save is refused: links (edit and create), organisation
  settings, profile, link page settings, custom HTML and single links, short domains, the reason on
  account deletion and two staff timed-job forms. Passwords are never put back (#337).
- ♿ A form now stays usable for 24 hours instead of one hour, as long as today's sign-in, and the main
  site and dashboard keep each copy's session files in its own folder (`_sessions/`) for 25 idle hours,
  set by the code itself; PHP's default was 24 minutes (D-093). g2my.link and lnks.page keep the
  host's short session lifetime, so their many visitors do not leave files for a day. Not yet checked on the live server: see
  `docs/DEPLOYMENT.md`, "Session storage". The first deploy signs everybody out once.
- ♿ A form refused because it was open too long, or because the dashboard sign-in ran out, is filled
  in again with what was typed, apart from passwords, tokens, card, key and secret fields, and the
  person is asked to send it again; nothing is saved by the refusal (D-094,
  `web/_functions/form_refill.php`). Only for a request that shows it came from our own page (Origin
  or Sec-Fetch-Site) and only for the person the form was shown to. After a sign-in runs out the
  typing waits in that browser's session for at most one hour, for the same account at the same
  address. Covered: contact, register, sign in, forgot password, resend confirmation, create and edit
  link, create link page and every typed form on the link page editor, create organisation,
  organisation settings (both forms), invite a member, short domains, profile, account deletion, the
  staff switch-off reason, staff timed jobs and breach response. Not covered: forms with nothing
  typed (single buttons), passwords-only forms, the API key name (a "key" field), file uploads, and
  the pages that send by script without reloading, which keep the text on screen anyway.
- 🔒 The contact, register, sign-in, forgot-password, resend, create-link, create-organisation and
  invite forms no longer show values posted from another website after a refused token.
- ♿ Organisation, website and display-name boxes say what they are for (`autocomplete`).
- ♿ API documentation pages: visible keyboard focus, stronger contrast, 24 pixel targets and names
  for unnamed controls.
- ♿ The link page preview frame shows a focus ring; the language button's name contains the
  language shown; the faded "Always On" badge is now readable.
- ✨ New accessibility statement at `/legal/accessibility`, saying what was and was not tested.
- 📝 `docs/ACCESSIBILITY.md` now says WCAG 2.2 and no longer claims a timeout warning.
- 🗄️ **On deploy:** apply seed `113_accessibility_statement_translations.sql` (checklist row A71).

### ⚖️ A list of questions for the legal review (2026-11-30)

- 📝 `docs/LEGAL_REVIEW.md` sets out, for a lawyer, each decision and wording to be checked before
  launch, what the service does today, and the facts and documents still missing (#322, D-014).
  Nothing in the service changed.

### 🐛 Custom domain limit of 0 (2026-11-30)

- **A plan limit of 0 custom domains now always means none (#364).** An old, unused function that read it as "no limit" has been removed.

### 🖥️ The other pages follow the visitor's device (2026-11-30)

- ♿ Pages on g2my.link and lnks.page, with their error pages and the 18-or-older step, now follow
  the device's light or dark, more contrast, reduced movement and Windows high-contrast settings.
  The style sheet does this alone, so it works with scripts switched off. The five g2my.link pages
  still run a short script that deletes the item older releases stored in the browser. Nothing about
  display is stored (#354, decisions D-079, D-080).
- ♿ A person's LinksPage keeps its owner's colours. Only reduced movement and Windows high-contrast
  themes are honoured there.
- ♿ The holding pages, offline pages, installer and test-site sign-in page have more-contrast or
  Windows high-contrast rules. So does the page a browser draws from the link-creation answer,
  which was always dark.
- ♿ The API reference page (`/api/docs/`) now follows the Display settings and the device, like the
  rest of the site: light or dark, high contrast, colour-blind friendly colours, reduced movement and
  Windows high-contrast themes (decision D-097). It is no longer cached.
- 🔄 The offline pages' stored copies are renewed (`go2mylink-v5`, `go2mylink-admin-v5`,
  `lnkspage-v3`), so returning visitors get the new ones.
- 🐛 The g2my.link holding page draws its thicker focus ring on every link. The installer's success
  message is easier to read. Unused sign-up form styles are gone from the go2my.link holding page.
- 🐛 The lnks.page "not found" page now has a dark version. The installer's buttons are readable on a
  dark device. The age step's outlined button has a clearer edge.
- 📝 A Help page answer about display settings, and the accessibility documents brought up to date.
- 🗄️ **On deploy to an existing database:** apply seed `114_display_help_words.sql` (checklist row
  A72).

### 🔒 Gaps around passwords, links and API keys (2026-11-30)

- 🔒 A forced password reset no longer puts its token in the page address when the form is sent.
  The token stays in the session until it is used or no longer works (#351).
- 🔒 The breach response now cancels e-mailed organisation-choice links. Where the account is not
  yet erased, the next try of that erasure sends a new link with a new waiting time. Where it is
  already erased, no new link can be sent (the address is not kept), so the organisation's details
  are removed when the waiting time ends.
  Cancelling clears the record of when sending first failed, so the D-047 retry period starts
  again for a link that is sent again. The old deadline is kept until the new e-mail is sent.
- 🔒 Signing in gives the browser a new session ID before a forced-reset token is stored, and a
  successful sign-in forgets any such token left over.
- 🐛 If other sessions cannot be signed out while a password is changed or reset, the password is
  now left unchanged, the person is told, and the failure is recorded. "Sign out other devices"
  also reports a failure instead of saying there were none.
- 📝 A refused (paused) API key is now logged with the key's number, never the key. Refused calls
  (401) do not count towards request allowances.
- 🗄️ **On deploy to an existing database:** apply seed `112_session_signout_org_link_words.sql`
  (checklist row A70).

### 🚧 Only named people may use the test sites (#357, decision D-087)

- ✨ The alpha, beta and release-candidate copies now let in only global administrators and the
  people a global administrator names for that copy. Everyone else gets a private sign-in page
  (web pages), a JSON refusal (the API) or the line "Forbidden" (the timed-job address). The live
  site is never affected. If the database cannot be reached nobody is let in; until migration 057
  is applied only global administrators are.
- ✨ The new dashboard page `/staff/test-access` lists the names for each copy and adds or removes
  them; it can only be looked at on a test copy. Every change goes in the activity log.
- ✨ A test site's main address offers a one-time hand-over of the sign-in to its dashboard,
  short-link and LinksPage addresses (`/test-sites`): it works once, for about a minute, on one
  address only, only when posted from the main address, and carries no password. The timed clean-up
  deletes hand-overs a day after they expire.
- ✨ API keys work on a test copy only when their owner may use it.
- 🔒 Pictures, styles and scripts on a test copy need a hidden pass cookie: the upload writes a rule
  with a new random code into each `.htaccess` for test copies only (`scripts/test-copy-pass.sh`).
  Only the upload script writes that rule; administrators are warned when it is missing. The API
  reference pages and the holding pages run the full check on a test copy. The installer refuses to run
  on a test copy. Test copies now also tell search engines not to index them.
- 🗄️ New tables `tblTestCopyAccess` and `tblTestCopyHandOvers` (schema `057`, migration `057`, undo
  file, seed `110`). Account export lists the copies a person is named for; account erasure removes
  their names and hand-overs.

### 🍪 The cookie lists match the code (2026-11-30)

- 🔒 The Cookie Policy and the Privacy Policy now print their cookie tables from one list in the code,
  with each cookie's name, purpose, duration, addresses and conditions, plus the files the main site
  and dashboard store for offline use (#349). `g2ml_csrf` and `PHPSESSID` are no longer listed;
  the session, language and age-check cookies are.
- ✅ A test fails when code sets a cookie or stored files that the list does not have, or the list
  names one no code sets. It cannot see cookies set by outside scripts or bundled libraries.
- 📝 Corrected on those pages: password hashing, which requests use security tokens, screen size
  (not collected), companies the browser contacts directly, and records kept despite Do Not Track.
  All of this wording needs legal review (D-014).
- 🗄️ **On deploy:** apply seed `111_cookie_list_translations.sql` (checklist row A69).

### 🧪 Test sites keep their own wording, plans and LinksPage designs (2026-11-30)

- ✨ A test copy's own page wording, plans, features, plan values and LinksPage designs are now laid
  over the live ones when the pages read them. Anything not changed follows live. There is no screen
  for making these changes yet (#158, D-056, D-070).
- 🚨 A global administrator sees a red warning on the main site and dashboard when a test copy
  cannot read its own values (D-071). The short-link and LinksPage sites show no warning.
- 🔒 The live site and unmarked copies run the same database queries as before.
- 📝 Rule: a test branch never changes an existing live row.
- 🗄️ **On deploy:** apply seed `108_test_copy_warning.sql`.
- 🔒 When something is created or switched on on a test site, the stricter of the test and live
  limits applies (D-086).

### ✅ Sign-up requires accepting the Terms and being 16 or over (2026-11-30)

- ✨ Two unticked boxes on the sign-up page: "I accept the Terms and have read the Privacy Policy"
  (links open in a new tab) and "I confirm that I am 16 or over". The server refuses an account
  without both (#355, D-084, D-085). No date of birth is asked.
- ✨ The date and the Terms version accepted are saved on the account, included in the data export
  and emptied on erasure. The installer's administrator, moved accounts and older accounts are left
  empty and are not asked again.
- 📝 The Terms and Privacy Policy state the minimum age for an account (needs legal review).
- 🗄️ **On deploy:** before the new code, run migration `056_terms_acceptance.sql` and seed
  `109_sign_up_terms_translations.sql` (checklist row A65).

### 🛡️ Security events are recorded (2026-11-30)

- 🔐 Now recorded: failed sign-ins for addresses with no account or a switched-off account, refused
  security tokens on every form, and every public form limit that is reached (#348).
- 🔐 Security records are written even when `analytics.log_activity` is off or
  `compliance.always_assume_dnt` is on. Signing out other devices and data export requests are now
  kept for visitors who ask not to be tracked. Those records leave out the referring page, browser
  details, location and query string.
- 🙈 The log keeps a masked address only for a valid e-mail address. Anything else under an
  address entry, such as a password typed into the e-mail box, is replaced with
  `[not an email address]`.
- 🌊 Refusals for lack of rights and wrong current passwords are capped in the same way as below.
- ⏱️ Signing in to a switched-off account now checks the password too, so it takes as long as a
  wrong password.
- 🌊 Events a stranger can repeat are capped at 10 an hour for each network address and kind; the
  tenth says that further ones are not recorded. Form limits, the sign-in CAPTCHA and the account
  lock behave as before.
- 🔄 The home-page link limit is now logged as `rate_limited` (it was `create_link` / `rate_limited`).
- ℹ️ A bad token on the LinksPage age check is deliberately not a security record: it would tie an IP
  address to an adult page.
- 🗄️ **On deploy to an existing database:** seed `107_security_record_words.sql` (Privacy Policy
  wording; needs legal review).

### ✅ More automatic checks (2026-11-30)

- ✨ New checks: a scan for committed secrets, a check that a pull request updates this file, and a
  check of commit message form (#341).
- ✨ New warning-only checks: JavaScript, CSS and static HTML linting, and a third-party notices
  file (which does not exist yet).
- 🔧 Workflow linting now uses a fixed Docker image and runs on every push and pull request.
- ⚠️ None of this has run on GitHub yet. Coverage, accessibility, performance and code security
  scanning are still missing: see `docs/CI_CHECKS.md`.

### ⏪ Undo files for database migrations (#340)

- ✨ Every migration now has an undo file in `web/_sql/migrations_undo/`. Where something would be
  lost it changes nothing and says so; the real undo remains the backup. See `docs/DEPLOYMENT.md`,
  "Undoing a migration".

### 🎨 Display settings (2026-11-30)

- ✨ A Display settings page on go2my.link and the dashboard, linked from the menu and the profile,
  replaces the light/dark toggle button. It works without JavaScript. It offers colour scheme,
  high contrast, colour-blind friendly colours and reduced movement (#354, decisions D-077 to D-082).
- ♿ High contrast (also followed from the device's own request) and colour-blind friendly colours,
  with chart shapes; Windows high-contrast themes are handled. In the standard colours, text box
  edges, red and green text, some link colours, links in message boxes and footer link height are
  corrected (accessibility audit, fix-list item 3).
- 🐛 A failed save to the account no longer says the new choice applies when the old one still does.
  Signing out keeps the same look when cookies are allowed. The API console reads the choice the
  same way as other pages.
- ✨ A signed-in person's saved choice is kept on the account. Otherwise it is kept in a cookie after
  optional cookies are accepted, or on the server until the browser closes.
- 🔄 g2my.link and lnks.page follow the device only. Local storage is no longer written; the old item
  is deleted. Pages showing a personal choice are sent as "do not store".
- 🗄️ **On deploy:** migration `054_display_prefs.sql` and seed `106_display_settings_translations.sql`
  (checklist row A63). New legal wording needs review.

### 📬 Contact form messages are saved, read by staff and deleted after 12 months (2026-11-30)

- ✨ Each message (name, email address, subject, text) is saved first, then emailed. No IP address or
  browser details are stored. If saving fails the email is still sent, and the visitor is told what
  happened (#352, D-067).
- ✨ New global-admin page `/staff/contact-messages`: list, read, mark handled, delete. Test sites
  can read but not change.
- 🧹 The clean-up of old records deletes saved messages after 12 months; the period is on the Timed
  Jobs page and 0 means never (D-073).
- 🔐 Account data export includes, and account erasure deletes, the messages sent from the account's
  confirmed email address (the exact address only). A database without the new table counts as
  holding none; any other database fault still stops them.
- ✨ The form limits the name and subject to 200 characters and the message to 10,000. Anything
  longer is refused with a note of what to shorten, and the typed text stays in the form.
- 📝 The Privacy Policy describes the saved messages, including that each records which copy of the
  site (live or test) took it. **The wording needs legal review.**
- 🗄️ **On deploy:** apply migration `055_contact_messages.sql` and seed `099_contact_messages.sql`
  before using the new code (checklist row A62).

### 🙈 E-mail addresses are masked in the logs (2026-11-30)

- 🔐 The activity log, the error log table and the server error log no longer receive whole email
  addresses. Each is written as `[email:<first letter or digit>***(at)<domain>:<code>]` (#347). The code
  is a keyed hash, so account erasure finds that person's records and nobody else's. Tokens are
  still removed completely.
- 🔄 Records already written are not rewritten. Erasure finds both the old and the new form.
- 🔄 Every server log line now goes through `g2ml_serverLog()`; a test fails on a direct
  `error_log()` call. The exceptions are the installer's one line inside the file it generates, and the
  "credentials file not found" line in nine entry points, written before the application loads.
- ⚠️ Without a usable `ENCRYPTION_KEY_SECONDARY` the code is `nocode`. Erasure still cleans records
  it finds by account number, but not a signed-out record naming a person only by address.
- ⚠️ If `ENCRYPTION_KEY_SECONDARY` is changed, define `G2ML_LOG_KEY_PREVIOUS` with the old value,
  or erasure cannot find records masked before the change.
- ⚠️ The API request log's stored request body is unchanged.
- 🗄️ **On deploy to an existing database:** seed `103_masked_log_address_words.sql` (Privacy
  Policy wording; needs legal review with the rest).

### 🧪 Test sites keep their own settings (2026-11-30)

- ✨ A site-wide setting saved on alpha, beta or release-candidate now stays on that copy; all other
  settings follow live. Settings starting `cron.`, `retention.`, `gdpr.`, `security.`, `auth.` and
  `org.`, CAPTCHA secret keys, other secrets and the encryption key cannot be changed there.
  Organisation and personal settings stay shared. The live site saves as before (#158, D-056,
  D-070, D-071).
- 🔒 A copy that nothing marks as live or test shows live settings and cannot save site-wide ones
  (except under PHP's built-in development server). The web address no longer decides.
- 🚨 The breach response is refused on every copy but the live one (local development excepted):
  the page can be looked at, its form is disabled, and nothing runs (D-075).
- 🚨 A breach response that cannot save the time of the run now says it failed.
- 🚧 Not built yet in this first part: the reset screen. (The warning banner and the other copies
  are in the entry above.)
- 🗄️ **On deploy to an existing database:** migration `053_test_copy_values.sql` (checklist row A58).

### ♿ The safety check page can be stopped, and the landing pages no longer reload (2026-11-30)

- ✨ The g2my.link safety check page counts down from 30 seconds (was 5) and has a "Stop the
  countdown" button. Screen readers hear one reminder at 10 seconds and one message on stopping
  (#337, decision D-074).
- 🐛 Without JavaScript the page no longer moves by itself; it shows a link to the safe page.
- 🔒 A destination address containing a closing script tag could end that page's script early and
  run its own. The address is now encoded.
- 🐛 The three landing pages no longer reload every 15 minutes and have no countdown ring. The
  Go2My.Link and G2My.link ones have darker (light mode) and lighter (dark mode) link, heading and
  skip-link colours, and underlined links.
- 🗄️ **On deploy:** apply seed `104_checking_page_countdown.sql` (checklist row A61). No migration.

### 🚨 A timed run with a problem now shows as a failure (2026-11-30)

- 🐛 A run in which a job reports a problem now answers `409` instead of `200`, so GitHub, DreamHost
  and outside timers report it; the answer names the jobs only. This covers a missing or inactive
  recorded account, a request that could not be erased, and clean-ups that could not delete or
  update, some of which were only written to the error log before (#342).
- 🐛 A batch now stops as soon as the account recorded as carrying out erasures is erased or switched
  off, instead of recording later erasures against it.
- ✨ Active global administrators are e-mailed about a problem, at most once a day.
- ✨ The staff Timed Jobs page warns when that account is missing, not active or has its own erasure
  request waiting.
- 🔒 An existing token can be replaced while that account is missing or inactive; nothing can be
  erased in that state, so no tick is asked.
- 🗄️ **On deploy:** apply seed `102_timed_jobs_problem_notice.sql` (checklist row A59). No migration.

### 🕐 Dashboard dates use the time zone on your profile (2026-11-30)

- ✨ Dates and times on the dashboard and staff pages are shown in the zone chosen on your profile;
  an empty or unknown zone means UTC. Link start and end dates and API key expiry dates are typed in
  that zone and stored in UTC (#353, decision D-068).
- ✨ A time the clocks skip is refused. A time that happens twice means the first one. Saving a link
  without touching its dates keeps the stored values exactly. A key expiry lasts to the end of the
  chosen day in your zone.
- 🔄 These stay in UTC, and say so: daily statistics and the Analytics date range, the clicks CSV,
  the data export file, public link information and e-mails. The API is unchanged (UTC).
- 🔄 No stored value is rewritten. A start or end date typed earlier was stored as typed and acted on
  as UTC, so it now shows converted into your zone.
- 🗄️ **On deploy to an existing database:** seed `100_user_time_zone_translations.sql`.

### ✉️ The email address must be confirmed before signing in (2026-11-29)

- 🔐 Nobody can sign in until their address is confirmed (#350, D-063). After a correct password
  the sign-in page says why and offers a new link. A wrong password gets the usual answer.
- 🔐 A session of an unconfirmed account ends on its next page. Its API keys are refused with
  `401` and a message saying why, and work once the address is confirmed.
- 🔄 If an account has both an unconfirmed address and a forced password reset, it must confirm
  first.
- 🐛 The registration page says when the confirmation email could not be sent, and offers a new
  link and the contact page.
- 🧹 The profile page's "send a new link" box is removed: nobody unconfirmed can reach it now.
- 🔐 Setting a new password from an emailed reset link also confirms the address (D-066).
  Changing it from the profile page does not.
- 🔐 Confirming an address signs out every browser that was signed in before.
- 🔐 One account is sent at most one new confirmation link every 15 minutes.
- 🔒 Where the server allows it, the resend page answers before it looks the account up.
- 📝 Refusals are kept in the activity log, also for visitors who ask not to be tracked.
- 🗄️ **On deploy:** apply seed `097_email_confirmation_translations.sql` and check which accounts
  are unconfirmed (checklist row A54).

### 🧹 Old fault records, dead invitations and cookie choices are deleted after set periods (2026-11-29)

- ✨ With the clean-up on, it now deletes fault records after 90 days, invitations that were not
  accepted 30 days after their expiry date (cancelled ones too) and cookie choice records after
  6 years, a person's only choice included (#346, D-062). What is deleted cannot be brought back.
- ✨ A global administrator can change each period on the staff Timed Jobs page; `0` means never.
  A missing or unreadable setting also means never.
- 🔒 Switching the clean-up on needs a tick whenever it would delete any of these records. While it
  is on, shortening a period (or turning never into a number) needs a confirmation and a tick.
- 🐛 The Privacy Policy has a row for each, worded from the settings, and no longer says fault and
  cookie choice records are never deleted. **The wording needs legal review.**
- 🗄️ **On deploy:** apply seed `098_old_record_periods.sql` (checklist row A55). No migration.

### 🍪 The cookie choice now does what it says (2026-11-29)

- 🐛 Until you choose, and after "Essential Only", the language cookie, theme cookie and stored theme
  are not set, and existing ones are removed. "Accept All" allows them. Do Not Track and Global
  Privacy Control keep them off. Language and theme still work while you use the page; the theme then
  returns to following your device on the next page (#345, decision D-061).
- 🐛 The banner no longer comes back after about 30 minutes: the choice is kept in the necessary
  `g2ml_consent` cookie for a year. The database still records each choice. A person who chose before
  this change is asked once more, as is a signed-in person on a new device.
- 🐛 "Manage Cookie Preferences" now reopens the banner, with or without JavaScript. "Essential Only"
  is now as prominent as "Accept All".
- 🐛 The theme and cookie banner scripts are asked for with a version taken from the file, so returning
  visitors get new scripts at once. Cookies are "Secure" by the sign-in cookie's rule, so a plain-HTTP
  local copy keeps the choice. If the consent record cannot be saved, the answer says so
  (`recorded: false`) and the choice is not sent twice. The dashboard's wording says the choice
  belongs to this browser.
- 🗄️ **On deploy to an existing database:** seed `096_cookie_choice_translations.sql`.

### 🧹 Activity records are no longer anonymised by age; the Privacy Policy says what really happens (2026-11-29)

- 🔄 Activity records (clicks, sign-ups, sign-ins and the rest) are not anonymised by age (D-065):
  `retention.activity_log_anonymise_days` now defaults to `0` (never). Their IP address and
  browser details are kept with no time limit. An administrator can still set a number. Account
  erasure is unchanged.
- 🔄 A new installation still starts with the automatic clean-up off (D-064). Migration `052` is
  the launch step that switches it on, and turns an old default of `90` into `0` (#253).
- 🔒 On the staff Timed Jobs page, switching the clean-up on warns to check moved data first and,
  when it would remove or delete anything from activity records, needs a tick box.
- 🐛 The Privacy Policy's retention numbers and wording come from the settings the jobs use, and say
  when account erasure or the clean-up is not running. Test copies word it the same as the live one.
  **The wording needs legal review.**
- 🐛 The Delete Account page and request read the waiting period with the same limits as the job.
- 🗄️ **On deploy:** existing databases need seed `094_privacy_retention_translations.sql`, and seed
  `092_timed_jobs_screen.sql` run again for the new staff wording; migration
  `052_retention_on_at_launch.sql` is run on purpose at launch (checklist row A51).

### ⏸️ The breach response now pauses API keys (2026-11-29)

- 🔐 While an account must set a new password, its API keys are refused with `401` and a message
  saying so. Nothing on a key is changed, so it works again once the password is set. The breach
  screen says this, and the API Keys page shows such a key as paused (#344, decision D-060).
- 🐛 Changing a password from the profile page now also ends a pending forced reset and cancels
  any older reset link.
- 🐛 The breach response no longer reports success when a step fails. The screen names each failed
  step, what is still exposed and what to do, and the failure is logged. If passwords could not be
  cancelled, the e-mails saying they were are not sent.
- 🐛 If cancelling passwords fails, the breach response can be run again at once (nothing was
  e-mailed). The advice for cancelling them by hand now warns that it also cancels your own
  password, so check e-mail works first.
- 🔐 A new encryption salt is now saved as the last step, and is shown in the form before the run
  so it can be kept. It is no longer made up after the button is pressed.
- 🐛 The note that your own session has ended now shows whenever ending sessions worked.
- 🐛 Changing or resetting a password now reports a failed save, and sends no "password changed"
  e-mail.
- 🗄️ **On deploy to an existing database:** apply seed `095_breach_key_pause_translations.sql`.

### 🛡️ Security records are kept for visitors who ask not to be tracked (2026-11-29)

- 🐛 With Do Not Track or Global Privacy Control, failed sign-ins, lockouts, blocked sign-ins and
  password reset requests were not recorded, because the "always keep" list used names the code does
  not record. The list now uses the real names, and also covers password changes, refused access,
  erasure, data download and changes to people's access (#343).
- 🔒 This includes staff actions: a staff member sending these signals leaves a shorter record too.
- 🔒 A record kept for such a visitor no longer holds the referring page, browser details, location
  or the query part of the page address. Sign-in and reset records also leave out the e-mail address.

### 🔐 A security contact file on every site (2026-11-29)

- ✨ Each site and its test copies answer `/.well-known/security.txt` (RFC 9116) with
  `security@go2my.link`, so people know where to report a security problem. The upload now sends
  that one file and still leaves everything else in `.well-known/` alone (#339, decisions D-054
  and D-059).
- 🗄️ **Owner:** make the address receive mail and renew the date by 2027-09-01 (checklist row A50).

### 🗂️ A written list of the personal data kept (2026-11-29)

- 📝 `docs/privacy/data-inventory.md` lists each kind of personal data, where it is kept, what deletes
  it, where the published notices disagree with the code, and the questions for the legal review
  (#338).

### ⏰ Staff screen for the timed jobs (2026-11-29)

- ✨ A global administrator chooses how the timed jobs are started, switches them on and off, makes
  or removes the token and sees recent runs. Turning on real erasure needs an extra confirmation, and
  test sites can view the page but change nothing (#178, decisions D-008 and D-058).
- 🗄️ **On deploy to an existing database:** migration `051_scheduled_job_runs.sql` and seed `092`
  (checklist row A46).

### 🔘 Controls that did nothing now work or are gone (2026-11-29)

- ✨ People can ask for a new confirmation e-mail, saving a form no longer re-sends it on reload, and
  error messages and analytics date notices say what to do next (#293, #294).
- 🗄️ **On deploy to an existing database:** seed `093_unfinished_controls.sql` (checklist row A48).

### 📅 Clicks that ask not to be tracked are counted by day (2026-11-29)

- ✨ A click from a visitor who asks not to be tracked is added to that day's total, and nothing else
  about it is kept. The optional clean-up of old click records now keeps daily totals before deleting
  (#256, decisions D-044 and D-050).
- 🗄️ **On deploy to an existing database:** migration `050_daily_click_counts.sql` and seed `090`
  (checklist row A45).

### 📤 A data export that cannot be saved now says so (2026-11-29)

- 🐛 If a person's data export file cannot be saved in full, they are told so and no half-written
  file is offered for download (#311).
- 🗄️ **On deploy to an existing database:** apply seed `091_data_export_write_translations.sql`
  (checklist row A49).

### 🧯 Faults show a proper page (2026-11-28)

- 🐛 A fault now shows a branded error page instead of a blank or half-built one; when the database
  is down all sites answer "try again shortly"; list values sent where text is expected no longer
  cause errors (#292).
- 🗄️ **On deploy:** apply seed `089_error_page_translations.sql` (checklist row A47).

### 🚚 The old data move runs and is checked (2026-11-28)

- ✨ One command moves links, accounts, categories, settings and the whole click history from the
  old MWlink database, never merging or overwriting, and ends with a verification: PASS, FAIL or
  NEEDS YOUR DECISION (#317, decisions D-002, D-018, D-028, D-034, D-038).
- ⚠️ Tested only on invented data: the old table layout must be confirmed against the real export.

### ⚖️ Deleting an account removes the person's data (2026-11-28)

- 🔒 Erasure now removes personal data from every place it was kept: the account, sessions, API keys,
  activity, error and consent records, invitations and export files; erasure also works on MariaDB,
  where it would have failed (#247).
- ✨ The sole member of an organisation chooses whether its details are removed; if they were never
  asked, they are e-mailed a one-off link (retried, then erased anyway). A removed organisation's
  links and QR codes are kept but switched off unless a keep-working period was chosen, and its web
  address keeps answering "not found" (decisions D-030, D-031, D-038 to D-041, D-047).
- 🗄️ **On deploy to an existing database:** migration `047_deletion_org_choice.sql` and seed `080`
  before the code (checklist row A35). Outgoing e-mail must work. New wording needs legal review.

### 🔞 The age check applies on custom web addresses (2026-11-28)

- 🔒 A LinksPage served on an organisation's own web address showed adult-marked content without the
  18-or-older confirmation. It now asks, as lnks.page does (#229).

### 📊 Each plan sees its own window of statistics (2026-11-28)

- 🔒 Free accounts, including people in no organisation, see the last 30 days on the dashboard,
  exports, the API and the data download, and no country figures; Basic 90 days, Premium a year,
  Enterprise everything. If the plan cannot be read, 30 days are shown. Nothing is deleted (#259,
  decisions D-025, D-043, D-045, D-046, D-048).
- 🗄️ **On deploy to an existing database:** migration `049_statistics_window_plan_rows.sql` and seed
  `086` (checklist row A44). The data download change needs legal review.

### 🤖 The "are you human" check works (2026-11-28)

- 🔒 The sign-in and forgot-password pages now actually check the CAPTCHA answer, and the pages that
  show the box allow the chosen provider's addresses so it can appear. If the provider cannot be
  reached, protected forms ask the visitor to try again (#334, decision D-042).
- 🗄️ **On deploy:** apply seed `087_captcha_translations.sql` (checklist row A43), and try the box on
  the live site before relying on it: it has not been tried against a real provider.

### 🚦 "Do Not Track" no longer skips the limits (2026-11-28)

- 🔒 The sign-in "are you human" threshold and the home-page link limit now count every attempt,
  whatever the browser's tracking preference or the logging setting. Failed sign-ins for unknown
  addresses count too (#332).
- 🗄️ **On deploy:** apply seed `085_visitor_limit_translations.sql` (checklist row A41). New privacy
  wording needs legal review.

### 🔒 Odd text can no longer hide a request (2026-11-28)

- 🔒 A request whose browser name or address held invalid text, or was too long, could leave no
  record, so it escaped the API request limit and the failed sign-in counting. Every logged value is
  now made valid and cut to fit (#331).

### 🚢 A safe automatic upload, with separate test copies (2026-11-28)

- 🔒 Each branch uploads to its own complete copy (`live`, `alpha`, `beta`, `rc`) inside a folder used
  only by this service; the server's identity is checked; nothing outside the copy can be removed;
  the secrets live in a GitHub Environment (#158, decisions D-007, D-019, D-032).
- 🔒 Test copies are never treated as live: they have their own sign-in cookie, show debug output only
  to a global administrator, and run no timed jobs or automatic clean-ups on the shared database.
- 🗄️ **Before going live:** follow "Owner set-up" in `docs/DEPLOYMENT.md` (checklist rows A39 and
  A42). A live copy must contain `.g2ml-channel` saying `live`, or the erasure and clean-up jobs do
  not run.

### 🔑 No programming access on the Free plan (2026-11-28)

- 🔒 API keys can be created and used only on a plan with API access, and only while their maker is an
  administrator of that organisation; people in no organisation count as Free. Keys of someone who
  left or was demoted stop working, and work again if the role returns (#328, decisions D-025 and
  D-033).
- 🐛 Demoting a member could silently undo itself. Fixed (#328).
- 🗄️ **On deploy:** apply seed `083_api_plan_access_translations.sql` and read checklist row A38
  before uploading: some existing keys will stop working.

### 💷 The Free link limit applies to everyone (2026-11-28)

- 🐛 People in no organisation are now limited to the Free plan's active links, and switching a link
  back on is refused at the limit. Two requests at once can no longer both slip past it. Global
  administrators have no limit (#327, decisions D-024, D-035 to D-037).
- 🗄️ **On deploy:** apply seed `084_link_limit_translations.sql` (checklist row A40).

### 🐬 Tested on MariaDB, the live database type (2026-11-28)

- 🧪 The database tests now run on MariaDB 11.4 as well as MySQL 8.4 (#330).
- 🐛 Fixed on the way: a deeply nested API request body left no audit record on MariaDB, so it also
  escaped the request limit; invalid text in activity data lost the whole record; the old-data
  check script `dry_run.sql` stopped with a syntax error (#330).

### 💷 The pricing page says only what is true (2026-11-28)

- 🐛 The pricing page shows the Free plan and says paid plans are coming, with no prices. Wrong
  claims about plans, roles, statistics and API limits were corrected on the public pages, in the
  help and in the API description (#209, decision D-020).
- 🗄️ **On deploy:** apply seed `082_plans_and_pricing_translations.sql` (checklist row A37).

### 🔗 Dead short links explain themselves (2026-11-28)

- 🐛 A short link that does not exist, has expired, has not started or is switched off now shows a
  page saying why, with the right "missing" status, instead of silently going to the homepage. A
  trailing slash is accepted, the g2my.link pages are translated, and a database outage answers
  "try again shortly" (#290, decision D-006).
- 🗄️ **On deploy to an existing database:** migration `048_default_org_dead_link_page.sql` and seed
  `081` (checklist row A36).

### 🔒 Private pages are not saved by the browser (2026-11-28)

- 🔒 Signed-in pages, every dashboard page and download, and pages opened with a one-time link are
  now sent with "do not store". The lnks.page offline worker no longer saves whole pages (#213).

### 🛡️ Staff can switch any short link off (2026-11-28)

- ✨ A global administrator can find any short link at `/staff/links` in the dashboard, switch it
  off, and later remove that block; the link then returns to how it was before. A blocked link sends
  visitors nowhere, its destination is hidden on the information page, and its owner cannot switch it
  back on (#325, decisions D-023, D-026, D-027).
- 🗄️ **On deploy to an existing database:** after migration `044` (row A33): migration
  `046_staff_link_switch.sql`, then `sp_lookupShortURL.sql`, then seed `079`, then the code
  (checklist row A34).

### 🧾 Forms keep working with a second tab (2026-11-28)

- 🐛 Opening a second tab no longer makes the first tab's forms answer "Session expired", and a
  double click while creating an API key still shows the new key (#291).
- 🐛 The cookie banner's buttons now work without JavaScript, and its fallback sends a valid token
  (#291).

### 🔒 Debug details only for a global administrator (2026-11-28)

- 🔒 On every address, including alpha and beta, the debug panel and on-screen error details are now
  shown only to a signed-in global administrator. Before this, every visitor to the test sites saw
  the PHP version and database statements (#319, decision D-011).

### 🔗 Organisation members' short links work (2026-11-28)

- 🐛 A link made by a member of an organisation with no web address of its own was shown as a
  g2my.link address that never opened. Each code on g2my.link is now used once across everybody, and
  the organisation sees the link's statistics (#289, decision D-003).
- 🗄️ **On deploy to an existing database:** migration `044_shared_g2my_codes.sql`, then the code, then
  both stored procedures, then `044` again, then seed `076` (checklist row A33).

### 🔒 Secret links kept out of logs (2026-11-28)

- 🔒 Password-reset, email-verification and invitation tokens, and other secrets in web addresses,
  are replaced with `[redacted]` before anything is logged. Records already stored are not changed
  (#323).

### ⚖️ Deleting an account now deals with its short links (2026-11-28)

- 🐛 Erasing an account switches its short links off, as the page always promised. The person may
  instead keep them working for 30 days, 90 days, 1 year or for ever; kept links are no longer tied
  to them (#246, decisions D-017 and D-021).
- 🗄️ **On deploy to an existing database:** apply migration `045_deletion_link_choice.sql` and seed
  `077_deletion_link_choice_translations.sql` **before** uploading the code (checklist row A32). The
  new wording needs legal review.

### 📣 Lnks.Page is announced (2026-11-28)

- ✨ The lnks.page pages no longer say "coming soon". They, and the go2my.link home, features, pricing
  and help pages and the footer, say what a LinksPage does (#320, decision D-012).
- 🗄️ **On deploy:** apply seed `075_linkspage_announcement_translations.sql` (checklist row A31).

### 🔒 Passwords kept out of error logs (2026-11-28)

- 🔒 Error logs no longer record the values passed to functions, which could include passwords and
  keys. Very long error messages are now shortened and saved instead of being lost (#312).

### 🧰 The web installer can finish (2026-11-28)

- 🐛 A new install could not create its first administrator, so it could never finish. Fixed (#316).
- 🐛 The database import can now be run again after stopping part way; the installer creates the
  shared credentials folder if it is missing, refuses to lock itself after an incomplete install, and
  can be resumed by entering the same administrator details (#316).

### 🚦 Limits on the public forms (2026-11-27)

- 🔒 Sign-up, the contact form and forgot-password now limit how often one connection can use them
  each hour (10, 5 and 5; each is a setting, and 0 switches it off). Visitors who send "Do Not
  Track" were never limited before, because the old count used the activity log, which skips them
  (#212).
- ✉️ The contact form now sends through the shared email function, with the visitor as the reply
  address. It no longer puts the visitor's IP address in the email or their email address in the
  activity log (#212).
- 🗄️ **On deploy to an existing database:** apply migration `043_form_attempts.sql` first (without it
  all three forms refuse every attempt), then seed `057_form_rate_limit_settings.sql`
  (`PRE_LAUNCH_CHECKLIST.md`, row A30). The new Privacy Policy wording needs legal review.

### 🐘 PHP 8.6 readiness and link safety (2026-11-18 → 2026-11-23)

Get the code ready for PHP 8.6 (released on 2026-11-19) while keeping PHP 8.4 as the minimum and
8.5 working (#308), and fix a bug found on the way (#309). Each piece is one commit on
`feat/2026-09-21-linkspage-and-sweep`. The code is now tested on PHP 8.4, 8.5 and 8.6.

- 🐛 Letters and spaces are no longer deleted from links. `https://bücher.de/` used to be saved as
  `https://bcher.de/` (a different website), and a space in a link was dropped. Non-English domain
  names are now converted to their `xn--` form and non-English text in the rest of the link is
  encoded, in plain PHP, with the same result on every PHP version (#309).
- 🔒 A stricter link check when a short link is created or edited: addresses a browser would read
  as a different place are refused. These are number-like hosts (`http://1572395022/`,
  `http://0127.0.0.1/`), odd ports (`:0x50`) and broken or look-alike `xn--` names. The same check
  runs when LinksPage links, icons, avatars and social links are saved.
- 🔒 The same check also runs when a short link is followed. It always writes a line to the log when
  a link fails, but it refuses the visitor only when the new setting
  `redirect.enforce_destination_check` is on. The setting is **off by default**, so nothing changes
  for visitors until you switch it on.
- 🐛 A dropped database connection now reconnects. The old connection check was deprecated in PHP
  and, because of strict database errors, threw an error on a dropped connection, so a request
  failed instead of reconnecting.
- 🐛 Fatal errors now log a real backtrace on PHP 8.5 and later (function arguments, which could hold
  a password, are never logged).
- 🧪 CI and the deploy test more: "Backend (PHP 8.5)" is a hard check, the PHP 8.6 checks are
  advisory until they have passed twice on GitHub, and the deploy tests 8.4 and 8.5 first. A new
  strict lint fails on any deprecation notice, and so do the tests, on every version.
- ✨ The installer shows a warning (without stopping) when the PHP is a pre-release or newer than the
  tested versions, and it now sets session strict mode itself.
- 🗄️ **On deploy:** apply seed `074_destination_check.sql` to every existing database (it adds the
  setting, off, and three texts). Leave `redirect.enforce_destination_check` off until you have read
  the "fails the link check" log lines (`PRE_LAUNCH_CHECKLIST.md`, rows A27–A29).

### 🧹 Fixed — site polish sweep and the HTTP2Shell review (2026-10-05 → 2026-11-02)

A check of all three sites for anything that looks unfinished (#277–#288), plus a security review
the owner asked for. Each item is one commit on `feat/2026-09-21-linkspage-and-sweep`.

- 🐛 The homepage "Shorten" button and the Create link page could not find their own files (#277).
- 🐛 Pages now run before the header, so every page shows its own title, sign-in and log-out
  redirects work, and error pages answer with their real status code (#278).
- 🐛 "&" and apostrophes are no longer saved as `&amp;` and `&#039;` (#280).
- 🔒 Three security gaps: the homepage no longer shows text taken from its own address (anyone
  could make a go2my.link address show a message of their choosing), API
  keys sent in an `Authorization: Bearer` header are no longer dropped, and signing in returns
  dashboard users to the dashboard (#281).
- 🐛 The dashboard has its own styles and scripts, so the theme switch and cookie banner work; its
  menu links (log-out included) and error pages are fixed (#279).
- 🐛 Small broken things: a new `/legal` page, working legal links, link status badges, the info
  lookup (#284).
- ✨ Favicons, canonical addresses, share images, `noindex` on private pages, `robots.txt` and
  sitemaps (#282).
- ✨ Forms show "Working…", cannot be sent twice, keep what was typed after an error, and ask
  before risky changes (#286).
- 🔒 The service workers on go2my.link and the dashboard no longer store pages (sign-in pages and
  one-time links included); they cache static files only and show an offline page (#283).
- ♿ The navigation bar and dark-mode buttons pass WCAG AA contrast, every control has a visible
  focus ring, and LinksPage layouts are fixed (#287).
- 🧹 Unused jQuery and a 350 KB logo removed; the shared header, menu, footer, cookie banner and
  landing pages print no developer comments (the remaining page files are #305); `/pages/...` and
  the finished installer answer 404; the library fallbacks finally work (#285).
- 📝 A standing "polish check" rule, with a unit test for the parts a machine can check (#288).
- 🐛 Found by the final browser re-check (#306): Shorten without JavaScript now returns to the
  homepage with the result (browsers' form submits were being answered in XML), and the
  dashboard's breach-response page refuses non-admins inside the dashboard instead of on a bare
  page.
- 🔒 CVE-2026-111497 ("HTTP2Shell", Brotli decoder): the application is not exposed; CI moved to
  Node 24, and a test fails if anything starts decoding Brotli (#302).
- 🗄️ **On deploy:** apply seeds `067`–`073` and re-import seed `004` after the code is uploaded;
  before deploying #285, check production for a short link with the code `vendor`
  (`PRE_LAUNCH_CHECKLIST.md`, rows A19–A26).

### 🚨 BREAKING — 2026-07 launch-prep cycle (API, Component C, CI/deploy hardening)

- **BREAKING: per-component credential directory renamed `_auth_keys/` → `.auth/`.** Every
  entry point now requires `<Component>/.auth/auth_creds.php` (dot-prefixed, a deliberate
  exception to the underscore-prefix directory convention — see `patterns.md`). The
  server-wide shared file (`web/_auth_keys/auth_creds.php`) is **unchanged**. **Any existing
  deployment must run 3 `mv`s before this lands** (`<Component>/_auth_keys` →
  `<Component>/.auth`, once per component) — there is no automatic migration, and the
  installer/bootstrap will not find credentials at the old path. The web installer now
  `mkdir`s `.auth/` (0700) when absent so fresh installs bootstrap correctly (#160).
- ✨ **Public API v1** — key auth/scopes/DB rate-limiting/request log/envelope
  (`web/_functions/api_auth.php`, `api_ratelimit.php`), URL CRUD/bulk/list + org endpoints
  (BOLA-safe org-scoping), a key-management dashboard, and an OpenAPI 3.1 spec with
  self-hosted Redoc at `/api/docs` (#38, #39, #40, #75). CueRCode dynamic-QR integrates via
  `/api/v1` with a `qr:link`-scoped key (#145).
- ✨ **Analytics** — time-bucketed click aggregates, an accessible Chart.js dashboard, and a
  CSV export (#41, #42, #44).
- ✨ **IP geolocation** (#43) — vendored pure-PHP MaxMind reader (no C extension), gated OFF
  by default, a total no-op when off/absent.
- ✨ **UTM capture/forward on redirect** (#92) — settings-gated, OFF by default.
- ✨ **Custom domains** — DNS-TXT ownership verification + verified-only routing (#91).
- ✨ **Premium-tier entitlement gating** (#146) — enforces `maxLinks`/API-daily/domain-cap
  from `tblSubscriptionTiers`; the Free tier is now enforced, so migrated orgs need a paid
  tier assigned before cutover.
- ✨ **Component C (LinksPage) — 6/6 shipped** (#45–#50): renderer, management UI, template
  picker + preview, custom-domain fallback, age-gate, and a sanitised custom-HTML/WYSIWYG
  builder. Custom-HTML is premium-gated with a **kill switch OFF by default** pending a
  security sign-off — it is the product's highest stored-XSS surface (DOM allowlist
  sanitiser + `script-src 'none'` CSP as mitigations).
- 🔧 **PHPStan CI gate repaired and enforced** (#159, #76) — `phpstan.neon` had used two
  configuration keys removed in PHPStan 2.x, so the pinned 2.2.4 aborted on config while
  `continue-on-error: true` silently hid it: **CI had been running zero static analysis**.
  Repaired for 2.x; the resulting 45 real level-5 errors in shipping code were fixed
  root-cause (no baseline/ignore); the CI step is now a hard gate.
- 🐛 **SFTP deploy fixed, then re-disarmed** (#156, #158) — a `|` inside unquoted `--exclude`
  regexes was parsed by lftp as a pipe operator, aborting all four mirror phases on every
  run (fails closed; nothing was ever uploaded or deleted). After the fix, a dry run showed
  it would issue 47 removals against live Dreamhost content (component credential
  directories, `private_html/`, and an unrelated brand-assets site at the SFTP root) — fixed
  by dropping `--delete` from the shared-backend mirror phase and adding directory excludes.
  **Deploy remains disarmed** (`vars.SFTP_ENABLED=false`) pending the structural fix.
- 🐛 **Migrated custom short domains would 404 at cutover** (#160) — migration `001` inserted
  them without `verificationStatus`, defaulting to `pending`, while the router requires
  `verified`. Fixed by grandfathering migrated domains in as `verified`.
- 🐛 **`sp_logActivity` stored procedure removed** (#126) — dead code, the app does a direct
  `INSERT`; a correctly-provisioned DB now has 2 stored procedures, not 3.
- 📋 A cross-device lost-work event occurred and was recovered: ~59 issues had been closed
  citing commits that were later rewritten by a rebase during recovery; 42 issues received a
  "commit references remapped" comment with their live SHAs. See `.claude/HISTORY.md`
  (2026-07-19 entry) for the full account.
- ⚠️ **Mandatory pre-deploy migrations for any existing DB:** `016` (custom-HTML tier
  gating — without it `getOrgTier` fails open and all tier gating silently disables) and
  `019` (System-scope settings dedupe).

### 🔒 Security & 🐛 Fixed — 2026-06-04 deployment-readiness audit remediation

- 🔐 **`.gitignore` guards for plaintext credentials** — added `**/dbConfig.php` and `**/public_html_legacy/` so the legacy MWlink config (which held a plaintext production DB credential) can never be committed. The credential was verified never committed to git history; it must still be rotated out-of-band. (#93)
- 🐛 **Link editing fixed** — the admin edit-link SELECT/UPDATE referenced a non-existent `notes` column; corrected to `urlNotes` (the schema column). Editing any link was silently failing. (#94)
- 🔒 **Contact-form mail header injection fixed** — CR/LF/NUL are stripped from the email subject before it is passed to `mail()`. (#97)
- 🔒 **Contact-form CAPTCHA now verified server-side** — reuses the shared `verifyCaptcha()` (Turnstile/reCAPTCHA), matching the create API and register flows; the widget was previously cosmetic. (#96)
- 🐛 **Component B default favicon** — `favicon.php` now falls back to `img/logo.png` when no `.ico` is present; previously every default favicon request returned 404. (#102)
- 🐛 **Component B branded error pages render styled** — the CSP now permits the jsDelivr/cdnjs origins and inline FOUC/countdown scripts that `404.php`/`expired.php`/`validating.php` use. (#103)
- 🔧 **Release workflow lint tool aligned** — `release.yml` now uses `parallel-lint` (matching `php-lint.yml`) instead of `php-parallel-lint`. (#111)
- 📋 Full audit report added at `docs/AUDIT_2026-06-04.md`; 28 follow-up issues filed (#93–#120) under the **v1.0.0 — Launch Hardening** milestone.

### 🧰 Added — Installer, schema fixes & CueRCode (2026-06-04)

- 🧰 **Web installer** at `web/Go2My.Link/public_html/install/` — a self-locking, HTTPS-required, proof-of-control-token-gated full-bootstrap wizard for all three components: tests the database, imports schema + stored procedures + seeds, writes the shared `web/_auth_keys/auth_creds.php` (generating fresh encryption keys, 0600), ensures each component includes it, and creates the system-wide GlobalAdmin. Adds `docs/INSTALL.md`.
- 🐛 **Schema launch blockers fixed (empirically verified on MySQL 9.6):**
  - `sp_lookupShortURL` declared its `EXIT HANDLER` before the variable `DECLARE`s (illegal MySQL ordering) — `CREATE PROCEDURE` failed, so every Component B redirect would error. Handler moved after the variables.
  - `033_payments.sql` defined `tblPayments` with an FK to `tblPaymentDiscounts` before that table was created, aborting a clean import under `foreign_key_checks=1`. Tables reordered.
- 🔗 **CueRCode dynamic-QR integration (schema-ready):** additive provenance/QR columns on `tblShortURLs` (`createdVia`, `createdViaAPIKeyUID`, `qrCodeExternalID`/`qrCodeExternalUUID`, `qrCodeLinkedAt`) and scan-attribution columns on `tblActivityLog`, the deferred `FK_url_apikey` constraint, `cuercode.*` settings, migration `009_cuercode_qr_integration.sql`, seed `013_cuercode_settings.sql`, and the review `docs/SCHEMA_REVIEW_2026-06-04.md`. No local `tblQRCodes` (the QR record lives in CueRCode).

### ✨ Added

- 🎨 **Logo integration** — SVG logo with PNG fallback across all components using `<picture>` element
  - Navbar (`nav.php`): 36px logo in `navbar-brand` via `<source type="image/svg+xml">` + `<img>` fallback
  - Footer (`footer.php`): 32px logo replacing text heading
  - Web-accessible logos deployed to `/img/logo.svg` + `/img/logo.png` in all 4 component `public_html/` directories
  - Absolute URLs (`https://go2my.link/img/...`) for cross-domain consistency
- 🌐 **Landing page overhaul** — Converted all 3 "Coming Soon" pages from `.html` to `.php`
  - SVG + PNG logo `<picture>` elements on all landing pages
  - Auto-refresh every 15 minutes (`<meta http-equiv="refresh" content="900">`) for seamless go-live transition
  - Countdown ring indicator: 28px SVG circle with `requestAnimationFrame` animation, brand-coloured stroke, hidden on mobile (`max-width: 768px`), dynamic duration synced from meta tag
  - Footer pinned to bottom with flex `margin-top: auto`
  - Main content vertically centred with `margin-top: auto; margin-bottom: auto`
  - Reduced motion support (`prefers-reduced-motion: reduce`)
  - Dark mode support (`prefers-color-scheme: dark`)
- 🎨 **BrandKit assets** — Full brand asset library deployed to `web/assets/BrandKit/`
  - Logos: SVG (editable, embedded, vector fallback) + PNG (original, dark boost)
  - App icons: 16px–1024px standard + maskable variants
  - Favicon: ICO + PNG
  - PWA icons: 72px–512px + maskable 512px + manifest.json
  - Social: OG preview image (1200×630)
  - Documentation: BRAND_GUIDELINES.md, BRAND_LICENSE.md, EDITING_GUIDE.md, FONT_INFO.md, PRESS_KIT.md
  - HTML preview page (`index.html`) for browsing assets
- 🔍 **Dynamic favicon detection** — `header.php` checks for `favicon.png` via `file_exists()` and conditionally adds PNG favicon link alongside ICO

- 📧 **Multipart MIME email system** — Rewrote `g2ml_sendEmail()` to produce RFC 2046 multipart/alternative emails with three MIME parts: text/plain (auto-generated from HTML), text/x-amp-html (AMP for Email), and text/html (#88)
  - New `g2ml_htmlToPlainText()` — intelligent HTML-to-plaintext converter preserving structure (headings → UPPERCASE, links → `text [url]`, lists → `- item`, tables → tab-separated)
  - New `g2ml_renderAmpTemplate()` — renders AMP4Email templates with graceful fallback
  - New `g2ml_buildMultipartBody()` — assembles multipart/alternative body with correct MIME part order per AMP spec
  - New `g2ml_generateMimeBoundary()` — generates unique MIME boundary strings
  - Preheader text support via hidden `<div>` in all HTML templates
  - Modern email headers: `List-Unsubscribe`, `List-Unsubscribe-Post`, `X-Entity-Ref-ID`, `Precedence: bulk`, `Auto-Submitted: auto-generated`
  - Dark mode CSS via `@media (prefers-color-scheme: dark)` with `g2ml-*` class selectors in all 7 HTML templates
  - 8 AMP4Email templates in `web/_includes/email_templates/amp/` (one per existing template + breach notification)
  - New email + security settings seed: `web/_sql/seeds/012_email_settings.sql` (7 new settings)
- 🚨 **Mass credential reset (breach response)** — GlobalAdmin-only emergency system to invalidate all passwords, revoke all sessions, and send mass notification emails in the event of a security breach (#89)
  - New `web/_functions/breach_response.php` with 6 functions: `g2ml_breachResponse()`, `g2ml_invalidateAllPasswords()`, `g2ml_revokeAllSessions()`, `g2ml_sendMassResetEmails()`, `g2ml_rotateEncryptionSalt()`, `g2ml_logBreachResponse()`
  - New admin page at `admin.go2my.link/security/breach-response` with confirmation form, CSRF protection, and result display
  - `forcePasswordReset` flag in `tblUsers` now wired into login flow — forced users get session-based reset token and redirect to `/reset-password?forced=1`
  - ENCRYPTION_SALT rotation: re-encrypts all sensitive settings with new key in a database transaction
  - Breach notification email template (HTML + AMP) with red header styling and individual reset links
  - Batch email processing (50 users per batch) with progress tracking and configurable cooldown
  - Dedicated audit log file (`web/_uploads/logs/breach_response.log`) with UTC timestamps
- 🏷️ **Multi-account-type support** — Users can now hold multiple account types simultaneously (e.g. Admin + API User). New `tblAccountTypes` reference table and `tblUserAccountTypes` junction table replace the single-role model while maintaining full backward compatibility via `tblUsers.role` as a cached "effective role"
  - New PHP library `web/_functions/account_types.php` with 9 functions: `getUserAccountTypes()`, `hasAccountType()`, `getEffectiveRole()`, `assignAccountType()`, `revokeAccountType()`, `syncEffectiveRole()`, `refreshSessionAccountTypes()`, `getAllAccountTypes()`, `getAccountType()`
  - Admin members page updated to display multiple type badges per user
  - Profile page updated to show all assigned account types
  - Session now carries `$_SESSION['user_account_types']` array alongside the existing `$_SESSION['user_role']`
  - Junction table is org-scoped (future multi-org ready) with optional expiry and audit trail
  - Migration script backfills existing users from `tblUsers.role` into the junction table
  - JSON schemas for both new tables (`account-type.schema.json`, `user-account-type.schema.json`)
- ⚙️ **Legal review placeholder flag** — New `legal.hide_review_placeholders` setting to temporarily hide `{{LEGAL_REVIEW_NEEDED}}` alert blocks from all 5 legal pages (Terms, Privacy, Cookies, Copyright, AUP) while keeping content visible

### 🔒 Fixed (Security Hardening — Email, Breach Response, Auth)

- 🔒 **CRLF header injection prevention** — Validated `$to` with `FILTER_VALIDATE_EMAIL` + regex, stripped CRLF from `$subject`, `$fromAddress`, `$fromName`, `$replyTo`, `$unsubscribeURL`, and all extra headers; blocked sensitive header overrides (`From`, `To`, `Cc`, `Bcc`, `Content-Type`, etc.) (#79, #80)
- 🔒 **Path traversal prevention** — Added `^[a-zA-Z0-9_-]+$` validation on template names in `g2ml_sendEmail()`, `g2ml_renderEmailTemplate()`, and `g2ml_renderAmpTemplate()` (#81)
- 🔒 **Transaction wrapping for salt rotation** — Wrapped `g2ml_rotateEncryptionSalt()` in `dbBeginTransaction()`/`dbCommit()`/`dbRollback()` to prevent irrecoverable mixed-key encryption on partial failure (#82)
- 🔒 **TOCTOU race condition** — Breach response cooldown timestamp now set at START of execution via `setSetting()` before operations begin (#83)
- 🔒 **Session-based token transport** — Forced password reset token stored in `$_SESSION['forced_reset_token']` instead of URL query parameter (prevents Referer/log leakage) (#84)
- 🔒 **Control character sanitisation** — Strip `[\x00-\x1F\x7F]` from breach reason before storage and email (#85)
- 🔒 **Memory clearing** — Plaintext overwritten with null bytes (`str_repeat("\0", ...)`) after re-encryption during salt rotation (#82)
- 🔒 **UTC timestamps** — All `date()` calls in breach response replaced with `gmdate()` for consistent UTC audit logging (#85)
- 🔒 **Error suppression removal** — Removed `@` from `mail()`, `mkdir()`, and `file_put_contents()` calls for proper error visibility (#85)
- 🔒 **Admin page caching** — Added `Cache-Control: no-store` + `Pragma: no-cache` to breach response page (#86)
- 🔒 **Input validation** — Added `maxlength="500"` + server-side `mb_strlen()` + `g2ml_sanitiseInput()` on breach reason field; `adminUID <= 0` bounds check; token storage verification before email send (#85, #86)
- 🔒 **Double-encoding fix** — Removed redundant `g2ml_sanitiseOutput()` on login page email field (already escaped by `formField()`) (#87)

### 🔧 Fixed (CI/CD)

- 🔧 **PHP Lint workflow** — Fixed `php-parallel-lint: command not found` (exit code 127) by correcting binary name from `php-parallel-lint` to `parallel-lint` in both the `tools:` input and `run:` command of `.github/workflows/php-lint.yml` (#76)

### 🏗️ Changed (Phase Reshuffling)

- 📋 **Post-launch phases reordered** — Phases 7–11 reshuffled to prioritise API & Analytics first, with Advanced Auth and Payments deferred to SIGNula integration:
  - Phase 7: API & Analytics (v1.1.0)
  - Phase 8: LinksPage (v1.2.0)
  - Phase 9: Advanced Redirects (v1.3.0)
  - Phase 10: Advanced Authentication — SIGNula (v1.4.0)
  - Phase 11: Payments & Subscriptions — SIGNula (v1.5.0)
- 🏗️ GitHub milestones, issue labels, and issue titles updated to reflect new phase order

### 🔒 Fixed (Pre-Release Audit — Security Hardening, WCAG Refinements, W3C Compliance)

- 🔒 **XSS prevention** — Replaced `innerHTML` with `textContent` on copy button (DOM-based XSS vector) in admin link creation page
- 🔒 **SQL injection prevention** — Added regex validation for OUT parameter names in `dbCallProcedure()` to prevent injection via session variable names
- 🔒 **Open redirect prevention** — Added same-origin referer validation on consent API redirect (allowlist: go2my.link, admin.go2my.link, g2my.link, lnks.page)
- 🔒 **SRI hash** — Added `integrity` attribute to Bootstrap RTL CSS CDN link in `header.php` (was missing on the dynamic RTL include)
- 🔒 **Referrer leakage** — Added `noreferrer` to all external `target="_blank"` links across 7 files (home, info, dashboard, links, org pages)
- ♿ **ARIA** — Added `aria-hidden="true"` to navbar toggler icon (decorative `<span>`)
- ♿ **Contrast** — Changed `aria-live="polite"` to `"assertive"` on Component B expired page countdown (time-sensitive redirect notification)
- ♿ **Contrast** — Fixed debug panel row number colour (#666 → #999, 5.16:1 ratio on #1a1a2e background)
- ♿ **Contrast** — Fixed footer link hover/focus to use `var(--bs-light)` with underline for WCAG 1.4.1 link distinguishability
- 🔄 **Bootstrap migration** — Replaced deprecated `text-muted` with `text-body-secondary` across all footer links and paragraphs
- 📧 **Email contrast** — Changed footer text colour from `#6c757d` to `#5a6268` across all 7 email templates (4.58:1 → 5.74:1 on #f8f9fa background)

### ✨ Added (Phase 6 — Compliance, Legal & Pre-Launch — Batch 2)

- 📱 **Progressive Web App (PWA)** — Manifests, service workers, and icon sets for all 3 domains: go2my.link, admin.go2my.link, and lnks.page; offline fallback pages, install prompts (#65)
- 🌍 **en-GB translation seed** — Complete baseline of ~1,075 translation keys in `010_phase6_translations.sql` covering all UI strings across all pages; `docs/TRANSLATION.md` with contribution guidelines, key naming conventions, and language status table (#71)
- 🗄️ **Migration plan** — `docs/MIGRATION_PLAN.md` documenting strategy for migrating 480 short URLs, 7 users, 5 orgs from legacy database; includes dry-run SQL script (#67)

### ♿ Fixed (Phase 6 — WCAG 2.1 AA Accessibility Audit, #66)

- 🎨 **Colour contrast** — Fixed brand accent (`#1E88E5` → `#1976D2`, 4.60:1), `.btn-primary` background (5.46:1), navbar inactive links (0.90 opacity), footer link hover underline, `badge bg-info` text contrast, `btn-outline-warning` → `btn-warning text-dark` on validating page
- 🏗️ **Landmarks & semantics** — Added `<header>` wrapper around `<nav>`, replaced `<div role="main">` with `<main>` on Component B error pages, fixed ToC heading levels on legal pages
- 🎯 **Focus management** — Added focus to copy button after AJAX URL creation, focus to error div on failures, focus return to main content on cookie banner dismiss
- ♿ **ARIA & screen readers** — Fixed duplicate announcements on homepage, cookie banner role (`alertdialog` → `region`), homepage title duplication, `aria-label` on all icon-only buttons (edit/deactivate/remove), `aria-label` on copy buttons and result inputs
- 📝 **Form accessibility** — Fixed `for`/`id` associations on read-only fields (profile email, edit link short URL, org handle), required field markers (`aria-hidden` + visually-hidden), `aria-required="true"` on password fields, `aria-hidden` on decorative verification icons
- 🏗️ **Heading hierarchy** — Fixed dashboard stat card `<h3>` → `<p>` (heading level skip), legal page ToC `<h3>` → `<h2>`
- 📋 **Tables** — Added `scope="col"` to all table headers across admin pages, `aria-label` on data tables
- 🔧 **`formField()` textarea support** — Fixed `formField()` generating invalid `<input type="textarea">` — now renders proper `<textarea>` element with `rows` attribute
- 🔗 **Link text** — Replaced "Click here" noscript links in Component B with descriptive text

### ✨ Added (Phase 6 — Compliance, Legal & Pre-Launch — Batch 1)

- 🛡️ **DNT/GPC privacy support** — `web/_functions/dnt.php` with 3 functions: `g2ml_detectDNT()`, `g2ml_shouldTrack()`, `g2ml_isCookieAllowed()` — respects Do Not Track and Global Privacy Control browser signals (#64)
- 🔒 **Content Security Policy headers** — CSP added to all 4 component `.htaccess` files; tight policy for Component B (redirect engine), standard policy for A/Admin/C with CDN allowlists (#64)
- 🔒 **HSTS enabled** — Strict-Transport-Security headers active across all 4 components (#64)
- 🚫 **Custom error pages** — Branded 400, 403, 500 error pages at `/pages/errors/` routed through `index.php` for full template (#64)
- 🌱 **Phase 6 settings seed** — 12 new settings in `009_phase6_settings.sql`: compliance (DNT, consent, jurisdiction, deletion grace, export expiry) and legal versioning (terms, privacy, cookies, AUP) (#64)
- 🍪 **Cookie consent system** — `web/_functions/cookie_consent.php` with 7 functions: consent status, recording, revocation, summary, validation, jurisdiction detection, opt-in model check (#62)
- 🍪 **Cookie consent banner** — `web/_includes/cookie_banner.php` with Bootstrap fixed-bottom banner + customise modal, 4 category toggles (essential/analytics/functional/marketing), WCAG accessible (#62)
- 🍪 **Cookie consent JS** — `web/Go2My.Link/public_html/js/cookie-consent.js` — vanilla JS with AJAX consent recording and fallback form POST (#62)
- 📡 **Consent API endpoint** — `POST /api/consent/` — CSRF-protected, records all 4 consent categories, supports JSON and form-encoded requests (#62)
- 🔐 **Data subject rights** — `web/_functions/data_rights.php` with 6 functions: data export (JSON), deletion request (grace period), anonymisation (PII replacement), admin processing, consent history, request listing (#63)
- 📧 **Privacy email templates** — `data_export_ready.php` (download link + expiry) and `data_deletion_requested.php` (grace period + cancel link) (#63)
- 🖥️ **Privacy dashboard** — 4 pages at `admin.go2my.link/privacy/`: overview, cookie consent preferences, data export, account deletion (#63)
- 📜 **Terms of Use** — 14-section structured template replacing placeholder, with TOC navigation and `{{LEGAL_REVIEW_NEEDED}}` placeholders for lawyer review (#61)
- 📜 **Privacy Policy** — 14-section GDPR/CCPA/LGPD-compliant template with legal basis table, rights breakdown per jurisdiction, ICO complaint reference (#61)
- 📜 **Cookie Policy** — 7-section template with complete cookie inventory tables, manage preferences button, DNT/GPC cross-reference (#61)
- 📜 **Copyright Notice** — 6-section template with DMCA takedown procedure, counter-notification process, repeat infringer policy (#61)
- 📜 **Acceptable Use Policy** — 9-section template with prohibited content/activities lists, enforcement tier table, API usage limits (#61)

### 🔄 Changed (Phase 6 — Batch 1)

- 🔀 **page_init.php** — Added `dnt.php` to Layer 2; added Layer 4 with `cookie_consent.php` + `data_rights.php`; session validation refreshes user data
- 🔀 **activity_logger.php** — Added DNT check: non-critical logging skipped when DNT active; critical security actions always logged regardless
- 🔀 **header.php** — Added CSRF meta tag for AJAX requests
- 🔀 **footer.php** — Added cookie banner include, cookie-consent.js, and Acceptable Use/Copyright legal links
- 🔀 **nav.php** — Added "Privacy & Data" link to logged-in user dropdown (between Organisation and Profile)
- 📋 Version bumped to 0.7.0 across modified files

### ✨ Added (Phase 5 — Organisation Management)

- 🏢 **Organisation management functions** — 18+ functions in `web/_functions/org.php`: `createOrganisation()`, `getOrganisation()`, `updateOrganisation()`, `canManageOrg()`, member/invitation/domain management (#32)
- 👥 **Member management** — `inviteMember()`, `acceptInvitation()`, `removeMember()`, `changeMemberRole()`, `getPendingInvitations()` with email invitation flow (#32)
- 🌐 **Custom domain management** — `addOrgDomain()`, `verifyDomain()` (DNS TXT lookup), `removeOrgDomain()` with verification token system (#32)
- 🔗 **Short domain management** — `addOrgShortDomain()`, `removeOrgShortDomain()`, `setDefaultShortDomain()` (#32)
- 🗄️ **tblOrgInvitations schema** — New table for email-based org invitations with SHA-256 hashed tokens, status tracking, and 7-day expiry (#32)
- 🌱 **Phase 5 settings seed** — 12 new settings: invitation expiry, max invitations, DNS verify prefix, max domains/short domains per tier, reserved handles, handle validation, org creation control (#32)
- 🖥️ **Admin dashboard — Org pages** — 7 new pages at admin.go2my.link/org/ (#32):
  - Organisation overview with stats cards and quick links
  - Create Organisation form with handle validation
  - Organisation settings (basic info for Admin, admin controls for GlobalAdmin)
  - Member management with role change, remove, and pending invitations table
  - Invite Member form with role assignment
  - Custom domain management with DNS verification instructions
  - Short domain management with default selection
- 📧 **Invitation email template** — Branded HTML email with accept button, org name, inviter details, and 7-day expiry notice (#32)
- 🌐 **Public invitation accept page** — Token validation, login redirect for unauthenticated users, org membership check, acceptance flow (#32)
- 📐 **JSON Schema** — `org-invitation.schema.json` for tblOrgInvitations records (#32)

### 🔄 Changed (Phase 5)

- 🔀 **page_init.php** — Added `org.php` to Layer 3 function loading (after auth.php)
- 🔀 **nav.php** — Added "Organisation" link to logged-in user dropdown (between "My Links" and "Profile")
- 📋 Version bumped to 0.6.0 across modified files

### 🏗️ Infrastructure

- 🏷️ **Product rename** — Corrected product name from "GoToMyLink" to "Go2My.Link" across all ~116 files (PHP, SQL, MD, YAML, JS, CSS, HTML, htaccess)
- 🏷️ **GitHub repo renamed** — `MWBMPartners/GoToMyLink` → `MWBMPartners/Go2My.Link` (old URLs auto-redirect)
- 🏷️ **Project board renamed** — "GoToMyLink Development" → "Go2My.Link Development"
- 📋 **Issue templates** — Added 3 YAML-based issue forms: Bug Report, Feature Request, Phase Task
- 📋 **Issue chooser config** — Links to Project Board, Project Status, and Dev Notes
- 📋 **PR template** — Standardised pull request template with summary, changes, component checkboxes, testing checklist
- 📋 **Phase restructuring** — Renumbered Phases 5-11, prioritised org management + compliance before pre-release; advanced auth/API/LinksPage/payments moved to post-launch
- 📊 **Timeline estimates** — Added milestone due dates and per-issue hour estimates (512h total) to GitHub Project
- 📊 **Project board fields** — Added "Target Date" and "Estimated Hours" custom fields
- 📋 **Retrospective issue updates** — Checked all task boxes and added commit-link comments on all 42 completed issues
- 🔍 **PHP lint fix** — Renamed `setLocale()` → `g2ml_setLocale()` to resolve conflict with PHP built-in `setlocale()`
- 🔍 **PHPStan + PHPCS** — Created `phpstan.neon` (level 5) and `phpcs.xml` (PSR-12 adapted) configs; enhanced CI workflow
- 🌐 **W3C fix** — Replaced broken Bootstrap CSS fallback script in `header.php` with `onerror` attribute
- 📐 **JSON Schemas** — Created 5 JSON Schema files (draft 2020-12) in `web/_schemas/` for API responses, database columns, and external CAPTCHA responses
- 📐 **JSON validator** — Created `g2ml_validateJSON()` pure-PHP validator (no Composer) for server-side schema validation

### ✨ Added

- 🔑 **Authentication functions** — `registerUser()`, `loginUser()`, `logoutUser()`, `isAuthenticated()`, `getCurrentUser()`, `requireAuth()`, role-based access, account lockout, email verification, password reset (#25)
- 🔐 **Session management** — Database-backed sessions with `createUserSession()`, `validateUserSession()`, `listUserSessions()`, `revokeSession()`, `revokeAllOtherSessions()`, device parsing, IP masking (#26)
- 📧 **Email system** — `g2ml_sendEmail()` with templated HTML emails: verification, password reset, password changed notification, new login alert (#25)
- 📝 **Auth pages** — Register, Login (with CAPTCHA after N failures), Logout, Forgot Password (rate-limited, enumeration-safe), Reset Password, Verify Email — all with CSRF, i18n, and formField() (#28)
- 🖥️ **Admin dashboard** — auth-gated at admin.go2my.link with file-based routing (#30)
  - Dashboard home: link count, click stats, active links, recent links table
  - Link management: paginated list with search/filter, create with full options, edit with ownership check, delete with confirmation
  - Profile: personal info editing, password change, account info
  - Session management: view all active sessions, revoke individual or all others
- 🔒 **Security features** — SHA-256 hashed token storage, timing-safe email enumeration prevention, Argon2id password rehash on login, session regeneration, cross-subdomain session sharing (#25, #26)
- 🌱 **Phase 4 settings seed** — 14 new settings: password policy (4), security/lockout (4), email config (3), auth behaviour (3) (#30)

### 🔄 Changed

- 🔀 **page_init.php** — Added Layer 3 function loading (email, session, auth); cross-subdomain session cookie (`.go2my.link`); authenticated session validation + refresh; probabilistic session cleanup
- 🔀 **nav.php** — Enhanced logged-in dropdown: avatar, email display, Dashboard/My Links/Profile links to admin.go2my.link
- 🔀 **Admin index.php** — Replaced auth placeholder with `requireAuth('User')`; replaced inline HTML with file-based routing to dashboard pages
- 📋 Version bumped to 0.5.0 across modified files

### ✨ Previously Added

- 🔀 **Redirect resolver functions** — `resolveShortCode()`, `validateDestination()`, `buildRedirectResponse()` for Component B (#10)
- 🌐 **Domain resolver functions** — `getOrgByDomain()`, `getDomainFallbackURL()`, `getOrgFavicon()` for multi-domain org support (#10)
- 🚫 **Branded error pages** for Component B — self-contained 404, expired/scheduled, and destination validation pages with countdown timers and ARIA live regions (#11)
- 🤖 **Dynamic robots.txt** — settings-based, with optional suspicious bot blocking (#13)
- 🎨 **Dynamic favicon handler** — org-specific favicons from `_uploads/`, fallback to default (#13)
- ✨ **Short URL creation** — `createShortURL()` with URL validation, self-reference blocking, SP-based code generation, activity logging (#16)
- ⏱️ **Anonymous rate limiting** — IP-based hourly/daily limits via `tblActivityLog` indexes (no Redis) (#16)
- 🤖 **Bot protection** — Conditional Cloudflare Turnstile / Google reCAPTCHA with server-side verification (#16)
- 📡 **Internal API endpoint** — `POST /api/create/` with CSRF, CAPTCHA, rate limiting, JSON response, no-JS fallback (#18)
- 🏠 **Functional homepage** — URL shortening form with AJAX submission, copy-to-clipboard, conditional CAPTCHA widget, no-JS fallback via query params (#15)
- 📝 **Static pages** — About, Features, Pricing (placeholder), Contact (with email sending), Legal placeholders (Terms, Privacy, Cookies) (#20)
- 🔍 **URL info/preview page** — Look up short codes, see destination domain (masked path), status, creation date, category (#23)
- 🔗 `.htaccess` rewrite for `/info/SHORTCODE` route on Component A (#23)
- 🌱 **Phase 3 settings seed** — 14 new settings: indexer, analytics, redirect, CAPTCHA, rate limiting, short code, contact (#23)
- 🎨 Dark/light mode theme system using Bootstrap 5.3 colour modes (`data-bs-theme`) (#74)
  - CSS custom properties (`--g2ml-*`) for all brand colours with light/dark variants
  - `theme.js` client-side controller: auto/light/dark states, localStorage + cookie persistence
  - FOUC-prevention inline script in `<head>` for instant theme application
  - Theme toggle button in navbar (sun/moon/auto icon, keyboard accessible, ARIA announced)
  - Navbar and footer pinned to `data-bs-theme="dark"` for brand identity
  - WCAG 2.1 AA contrast verified for all dark mode colour pairs
- 📋 Emoji and symbol enhancement across all documentation files for visual readability

### 🔄 Changed

- 🔀 **Redirect processor refactored** — Component B `index.php` now uses resolver functions instead of direct SP calls; added DNT respect, optional destination validation gate, `lastClickAt` tracking (#8)
- 🔀 **Component A entry point** — `index.php` now auto-loads `_functions/*.php` files; version bumped to 0.4.0 (#15)
- 🔀 **Component B .htaccess** — `robots.txt` and `favicon.ico` now route to PHP handlers instead of static files (#13)
- 🔀 **Component A .htaccess** — Added `/info/SHORTCODE` rewrite rule before catch-all (#23)
- 🎨 `app.js` — Added AJAX form handler, copy-to-clipboard, CAPTCHA callbacks (~230 lines) (#15)
- 🎨 `style.css` — Added URL form result card, static page, legal placeholder, and contact form styles (#15)
- 📋 **Phase restructuring** — Merged old Phase 3 (Redirect Engine) + old Phase 4 (Main Website) into **new Phase 3: Core Product** (10 issues) for a faster path to a working URL shortener
- 📋 **Phase restructuring** — Split old Phase 5 (User System, 9 issues) into **new Phase 4: User System — Auth & Basic Dashboard** (4 issues) and **new Phase 5: Organisations, Admin & Advanced Auth** (5 issues)
- 🏗️ GitHub milestones renamed: v0.4.0 → Core Product, v0.5.0 → User System: Auth & Dashboard, v0.6.0 → Orgs/Admin/Advanced Auth
- 🏗️ GitHub milestones closed: v0.1.0 (Scaffolding), v0.2.0 (Database) — all issues already complete
- 🏷️ GitHub issue labels updated: 5 issues moved from phase-4 → phase-3, 4 issues from phase-5 → phase-4
- 🎨 `style.css` rewritten from hardcoded hex colours to CSS custom properties with dark/light variants
- 🎨 `header.php` updated: reads theme cookie, sets `data-bs-theme` on `<html>`, includes FOUC script + theme.js
- 🎨 `nav.php` updated: theme toggle button added, `data-bs-theme="dark"` on `<nav>` element, phase references updated
- 🎨 `footer.php` updated: `data-bs-theme="dark"` on `<footer>` element
- 📝 Phase references updated in `home.php`, `nav.php` to reflect restructured phases

### ✨ Previously Added

- Initial repository setup with README.md (Phase 0)
- Full `web/` directory structure for all 3 components (Phase 0.1)
- Server-wide and per-component `auth_creds.php` templates with direct-access guards (Phase 0.1)
- Overhauled `.gitignore` for PHP/MySQL project on macOS/Windows with VS Code (Phase 0.2)
- Documentation framework: README.md, CHANGELOG.md, PROJECT_STATUS.md, DEV_NOTES.md (Phase 0.3)
- Architecture, database, API, and deployment documentation stubs (Phase 0.3)
- GitHub infrastructure: 72 issues, 11 milestones, project board, labels (Phase 0.4)
- Per-component README.md and CHANGELOG.md files (Phase 0.1)
- Full documentation stubs: docs/ARCHITECTURE.md, docs/DATABASE.md, docs/API.md, docs/DEPLOYMENT.md (Phase 0.3)
- GitHub Actions: `php-lint.yml` (PHP syntax check on push), `sftp-deploy.yml` (manual SFTP deploy, disabled) (Phase 0.4)
- Dependabot configuration for GitHub Actions monitoring (Phase 0.4)
- Branch protection on `main` (block force push and deletion) (Phase 0.4)
- Secret scanning and push protection enabled (Phase 0.4)
- "Coming Soon" landing pages for all 3 domains with branded styling and email capture (Phase 0.5)
- `.htaccess` foundation for all 3 components: HTTPS enforcement, security headers, private directory blocking, clean URLs, compression, caching (Phase 0.6)
- Component-specific URL routing: `?route=` (go2my.link), `?code=` (g2my.link), `?slug=` (lnks.page) (Phase 0.6)
- Brand guidelines document (assets/BrandKit/BRAND_GUIDELINES.md) with colour palette, typography, and logo usage rules (Phase 0.7)
- New database schema `mwtools_Go2MyLink` — 30 tables across InnoDB with utf8mb4 (Phase 1.1–1.3)
  - Core: tblSettings (merged dictionary+values), tblOrganisations, tblUsers (Argon2id, 2FA, PassKey), tblUserSocialLogins, tblUserPassKeys, tblUserSessions, tblOrgDomains, tblOrgShortDomains
  - Short URLs: tblShortURLs (enhanced), tblCategories, tblTags, tblShortURLTags, tblShortURLSchedules, tblShortURLDeviceRedirects, tblShortURLGeoRedirects, tblShortURLAgeGates
  - Analytics: tblActivityLog (structured geo/UA), tblErrorLog (PHP errors with backtrace)
  - API: tblAPIKeys, tblAPIRequestLog
  - LinksPage: tblLinksPageTemplates, tblLinksPages, tblLinksPageItems
  - Payments: tblSubscriptionTiers, tblSubscriptions, tblPayments, tblPaymentDiscounts
  - Legal: tblConsentRecords, tblDataDeletionRequests
  - Translation: tblLanguages, tblTranslations
- 3 redesigned stored procedures: sp_lookupShortURL, sp_logActivity, sp_generateShortCode (Phase 1.4)
- 6 data migration scripts for existing MWlink data (orgs, users, categories, short URLs, settings, activity log) (Phase 1.5)
- Seed data: subscription tiers (Free/Basic/Premium/Enterprise), default org, 25 platform settings, 5 LinksPage templates, 10 languages (Phase 1.6)
- Admin subdomain structure: `web/Go2My.Link/_admin/public_html/` for admin.go2my.link
- Core PHP framework — 8 shared function files in `web/_functions/` (Phase 2.1–2.5, 2.7, 2.10)
  - `security.php`: AES-256-GCM encrypt/decrypt, Argon2id password hashing, CSRF token management, input sanitisation, IP detection
  - `db_connect.php`: MySQLi singleton via `getDB()`, utf8mb4 charset, UTC timezone, auto-close at shutdown
  - `db_query.php`: Prepared statement wrappers (`dbSelect`, `dbSelectOne`, `dbInsert`, `dbUpdate`, `dbDelete`, `dbCallProcedure`, `dbRawQuery`), transaction support, debug query log
  - `error_handler.php`: Custom PHP error/exception/shutdown handlers → tblErrorLog with fallback to `error_log()`
  - `settings.php`: `getSetting()`/`setSetting()` with User > Org > System > Default scope cascade, encrypted sensitive values, in-memory cache
  - `activity_logger.php`: `logActivity()` with direct INSERT populating all columns including parsed UA fields, basic regex-based browser/OS/device detection
  - `i18n.php`: `__()` translation with `{placeholder}` syntax, `_n()` pluralisation, `_e()` HTML-safe output, locale detection (URL/session/cookie/Accept-Language), language cache
  - `router.php`: `resolveRoute()` file-based routing with directory traversal prevention, route helpers
- Shared includes — 7 files in `web/_includes/` (Phase 2.6, 2.9–2.11)
  - `page_init.php`: Master bootstrap (path constants, environment detection, debug mode, function loading, error handlers, session, settings cache, locale)
  - `accessibility.php`: WCAG 2.1 AA helpers (`srOnly()`, `srHeading()`, `ariaLiveRegion()`, `skipToContent()`, `formField()`, `accessibleAlert()`)
  - `header.php`: HTML5 doctype, meta tags, Bootstrap 5.3 + Font Awesome 6 CDN with local fallback, RTL support
  - `nav.php`: Responsive Bootstrap navbar with i18n, login state placeholder, language switcher integration
  - `footer.php`: Footer with quick links/legal, jQuery + Bootstrap JS CDN with fallback, debug panel
  - `language_switcher.php`: Bootstrap dropdown for language switching, persists via cookie/session
  - `translate_widget.php`: Interim Google Translate widget for non-translated locales
- Entry points — 4 index.php files for all components (Phase 2.7)
  - `web/Go2My.Link/public_html/index.php`: Main website with file-based routing
  - `web/G2My.Link/public_html/index.php`: Shortlink redirect engine calling sp_lookupShortURL
  - `web/Lnks.page/public_html/index.php`: LinksPage placeholder (full implementation Phase 7)
  - `web/Go2My.Link/_admin/public_html/index.php`: Admin dashboard with auth placeholder
- Third-party libraries — local fallback copies in `web/_libraries/` (Phase 2.8)
  - Bootstrap 5.3.3 (CSS, RTL CSS, JS bundle)
  - jQuery 3.7.1
  - Font Awesome 6.5.1 (CSS + webfonts)
  - Chart.js 4.4.7
- Library inventory document: `web/_libraries/README.md` (Phase 2.8)
- Accessibility standards document: `docs/ACCESSIBILITY.md` (Phase 2.9)
- Test homepage: `web/Go2My.Link/public_html/pages/home.php` exercising framework features
- Custom CSS: `web/Go2My.Link/public_html/css/style.css` with brand colours and focus indicators
- Custom JS: `web/Go2My.Link/public_html/js/app.js` with screen reader announcements

### Changed

- Renamed directory `web/GoToMy.Link` to `web/Go2My.Link` to match actual domain name
- Removed tblQRCodes schema and migration — QR codes will be a separate first-party service with future integration via `hasQRCodes` feature flag in tblSubscriptionTiers
- Updated all documentation, .htaccess, and .gitignore references from GoToMy.Link to Go2My.Link
- Migration scripts reduced from 7 to 6 (QR codes migration removed)
- Database schema reduced from 31 to 30 tables (tblQRCodes removed)
