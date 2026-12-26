# Plan for #464: count an API call when it starts, not when it ends

I read the code only. Nothing was run or measured. No facts came from memory.

## Verdict: worth doing, but not urgent and not a launch blocker
- **The harm is small.** The overshoot is at most the number of calls running at once. A daily limit of 5,000 might become about 5,027. It cannot build up, because the extra calls are counted once they finish. Link making already has its own locked limit (#439).
- **The cost is moderate.** It needs about 100 lines, no migration, and roughly three more short database statements on each allowed call. It also adds one short queue per organisation.
- **A second benefit tips it.** Only `g2mlApiV1FinishRequest()` writes the log. A call that dies part-way (a PHP fatal error or a killed process) therefore leaves no row and is never counted. This fix closes that gap too.
- **When to stop.** If step 5's measurement is bad, or review keeps finding problems, leave #464 open as a known small limit. Do not build something bigger.

## Design
Inside a short lock, run the existing check and insert the call's log row. Release the lock before any other work, then update that same row when the call ends.

- **No migration.** 069 stays free. The row starts with `responseCode = 0`, meaning "still running, or never finished". The column is `SMALLINT UNSIGNED NOT NULL`, and both counts already include 0 because they only leave out 401/429(/503).
- **Lock scope is the pool being counted.** Use the organisation, or the key itself when it has `rateLimitOverride`. A key-only lock would not protect the shared daily limit. Each key belongs to one pool, so the same lock also covers its per-minute limit.
- **Rejected: insert first, then count, with no lock.** Calls arriving together would count each other, and all could be refused while there was room.
- **Rejected: a separate counter table.** It is a second source of truth and needs a migration.

## Steps

### 1. `web/_functions/api_ratelimit.php`
Leave `g2ml_apiCheckRateLimit()` unchanged; many tests call it directly.

- **Lock constants.** Copy the pattern at lines 521-528. Use the prefix `g2ml_apirate_`, a hash of `DATABASE()|pool`, and a 5 second wait. The pool text is `key|<uid>` or `org|<orgHandle>`, with the same `[default]` fallback as lines 261-267.
- **Split the insert.** Move the insert out of `g2ml_apiLogRequest()` into a helper that returns the row number or false. Keep the redaction, the length limits and the retry without `requestId` on error 1054.
- **New `g2ml_apiRateLimitEnter(array $keyRow, string $endpoint, string $httpMethod, string $ipAddress, ?string $userAgent, string $requestId): array`**, marked `#[\NoDiscard]`:
  1. Take the lock. If it is busy or fails, return `_g2ml_apiRateLimitUnreadable()`.
  2. Call `g2ml_apiCheckRateLimit()`.
  3. If allowed, insert the row with status 0, no time and no body. If the insert fails, return the unreadable answer: never let a call through uncounted.
  4. Release the lock in `finally`.
  5. Return the check's answer plus `logUID` (0 when nothing was inserted).
- **`g2ml_apiLogRequest()`** gets a last parameter, `int $reservedUID = 0`. When it is above 0, run this instead of an insert:
  ```sql
  UPDATE `tblAPIRequestLog` SET `responseCode` = ?, `responseTimeMs` = ?,
    `requestBody` = IF(`apiKeyUID` IS NULL, NULL, ?) WHERE `requestUID` = ?
  ```
  - The `IF` stops a body being saved after the key was erased during the call (the foreign key is `ON DELETE SET NULL`).
  - Do not write the IP address or browser text again. An erasure during the call may have blanked them.
  - If the update fails, retry once without the body, then write to the server log. Never insert a second row. A row left at 0 still counts.
  - Keep the 1-in-100 clean-up where it is.

### 2. `web/Go2My.Link/public_html/api/v1/index.php`
- At line 504, call the new function.
- Set `$g2mlApiLogUID = 0` near the top, then set it from the answer. `g2mlApiV1FinishRequest()` reads it and passes it on, so every later exit updates the row without changing each call.
- Refusals (429, 503) and everything before step 8 still insert as now.
- `limit`, `remaining`, `resetAt`, the error names and the headers stay the same, because the count still runs before this call's own row is added.
- The one visible difference is that a lock wait over 5 seconds, or a log that cannot be written, now gives the existing 503 `service_unavailable` reply.

### 3. `web/_functions/link_erasure.php` (easy to miss)
- Erasing a link walks the log by row number to blank request bodies. Its last walk goes back only to rows created 120 seconds before the erasure.
- Rows will now be created at the start of a call and get their body at the end. A call that began more than 120 seconds before the erasure could keep its body.
- Raise `G2ML_LINK_ERASURE_LATE_LOG_SECONDS` from 120 to 600, matching the 10-minute settling time, and update its comment.

### 4. Documents
- Update `docs/API.md` (limits, near line 162: a call counts from when it starts), `docs/DATABASE.md` (line 112: what status 0 means), the header comments in both PHP files, `CHANGELOG.md` and the handoff.
- Leave the schema file alone, so new and existing databases stay identical.
- In key usage figures, a status 0 row counts as a request but as neither a success nor an error.

### 5. Measure before finishing
- Put 75,000 rows from the last 24 hours (the Enterprise daily limit) in one organisation. Time the lock from taken to released on MySQL 8.4 and MariaDB 11.4.
- The 24-hour count already runs on each call that passes the per-minute check. What is new is that an organisation's calls queue for it.
- My suggested cut-off is 50 ms, about 20 calls a second for one organisation. If it is slower, stop and report.

## Tests, written first
Create `tests/integration/zz_api_limit_race_464_test.php` and a small worker, `tests/fixtures/api_call_worker.php`, which waits for a start time, sends one HTTP call and prints its status and time taken. Follow `g2mlLock_race()` in `zz_api_create_lock_439_test.php`.

**The shared test site handles one call at a time, so it cannot show this fault.** Start a separate server as `zz_api_example_442_test.php` does, with `PHP_CLI_SERVER_WORKERS=32` in its environment.

**Make the race certain, not lucky.** The test holds the key's create lock (`G2ML_API_CREATE_LOCK_NAME_SQL`) while 28 `POST urls` calls start. Calls that pass the limit then wait in the handler for up to 5 seconds. Release the lock after the 429s arrive. "Let through" means any status except 429.

| # | Test | Before the fix |
|---|---|---|
| 1 | Per-minute limit of 5, 28 calls: exactly 5 let through, 23 get 429 `rate_limit_minute` | Fails |
| 2 | Same with the key's own daily limit of 5: 429 `rate_limit_daily` | Fails |
| 3 | Two keys sharing an organisation's daily limit of 5: 5 let through in total | Fails |
| 4 | While those calls wait: 5 rows at status 0, and a `ping` with another key in the same organisation answers in under 2 seconds | Fails (no rows yet) |
| 5 | Afterwards: 28 rows for 28 calls, none at 0, each `requestId` once, bodies saved on the creates let through | Passes; guards against lost or double rows |
| 6 | Pool lock held by the test: 503 `service_unavailable` with `Retry-After`, and nothing made | Fails |
| 7 | The lock is free after an allowed call, a 429 and a failed insert | Fails (function missing) |
| 8 | Key deleted between start and finish: the row stays, with no body | Fails (function missing) |
| 9 | Row made 5 minutes before a link erasure, with its body added after the first walk: the last walk empties it | Fails at 120 seconds |

In tests 1-3, set the other limits high so that only one can refuse. Keep the lock-held part under 5 seconds, or waiting creates turn into 503 `create_limit_busy` (still "let through", but nothing is made).

Then run the full suite with `.claude/programme/run-tests.sh` on both databases. Watch the 434, 435, 437, 440, 447, `api_key_test` and `erasure_complete` tests most closely. The 437 test without the `requestId` column must still pass.

## Risks and what this does not cover
- If the database connection drops while the lock is held, the lock is lost and one call could slip through. That is acceptable.
- `g2ml_apiCheckPreAuthBackoff()` counts failed sign-ins after the fact in the same way, so calls sent at once can pass it too. That is outside #464; I suggest a separate low-priority issue.

### Critical Files for Implementation
- /home/user/g2ml-wip/web/_functions/api_ratelimit.php
- /home/user/g2ml-wip/web/Go2My.Link/public_html/api/v1/index.php
- /home/user/g2ml-wip/web/_functions/link_erasure.php
- /home/user/g2ml-wip/tests/integration/zz_api_create_lock_439_test.php (pattern to copy)
- /home/user/g2ml-wip/tests/integration/zz_api_example_442_test.php (how to start a separate server)
