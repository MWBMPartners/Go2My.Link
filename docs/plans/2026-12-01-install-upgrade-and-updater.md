> Plan made on 2026-12-01 by an Opus planner for #383 and #384 (owner decisions D-121 to D-124).
> The owner's answers to its questions are D-125 to D-129 in `docs/decisions/`; where they differ
> from what this plan recommends, the decision wins. Work items are tracked on those two issues.

# Plan: the install and upgrade wizard (#383) and the update checker and installer (#384)

This was planning only. Nothing was changed, nothing was run against a server or Docker, and `gh` was not used. Issues #324 and #381 could not be read without `gh` and the repository says little about them. What I say about them comes from the code and from your brief. Check both issues before building pieces W7b and W1.

## 1. What I found that shapes the design

- **Installer** (`web/Go2My.Link/public_html/install/index.php`, 1994 lines):
  - It splits SQL files line by line. Comments count only at the start of a line, a line starting `#` is always skipped (even inside a string), and `/* */` comments are not understood. No file in the tree trips over this today, but it is fragile (#324, "splitter").
  - On a fresh install it imports schema, then procedures, then seeds, and **never runs migrations**.
  - The finish step rewrites `auth_creds.php` every time. It keeps the two encryption keys but loses anything added by hand, such as `TRUSTED_PROXIES`, and it would silently point at a different database if different details were typed (#324, "credentials overwrite").
  - The requirements step checks only mysqli, openssl, mbstring and Argon2id. `dom`, `allow_url_fopen`/curl, and anything the updater will need are not checked (#381).
  - The lock file (`_auth_keys/.installed`) and the token file (`_auth_keys/.install_token`) already work. The installer refuses on test copies (#357).
- **No ledger and no version exist.** Nothing records which SQL files have been applied, and there is no version constant. `docs/DEPLOYMENT.md` (lines 1206–1969) is a hand-kept record of which seeds and migrations an existing database needs:
  - `009`, `010` and `019` are not safe to run twice.
  - `018` part 2 must never be run by a script.
  - `052` is a launch step the owner takes on purpose (D-064).
  - `000`–`008` are the old-data move.
  - Some files must run before the code arrives (`056`), some after (`004` templates).
  - Seeds `103`, `107` and `117` overwrite wording, including hand edits.
- **The data-move functions can be reused.** `web/_sql/move_old_data.php` refuses to run from a web page, but its functions load safely (`G2ML_MOVE_FUNCTIONS_ONLY`). `007` already copies one batch of 10,000 rows per run (about 43 batches). That splits naturally into one web request per step.
- **The upload is not atomic.** `scripts/sftp-deploy.sh` copies files straight over the live ones, then removes old files inside the 12 `OWNED_FOLDERS`. Its `EXCLUDES` list is in effect the "never overwrite" list:
  - credentials (`auth_creds.php`, `_auth_keys/`, `.auth/`), `.installed`, `.install_token`
  - `_uploads/`, `_backups/`, `_logs/`, `_sessions/`, `private_html/`, `.well-known/`, `.htpasswd`, `error_log`
  - `.g2ml-channel`, `.g2ml-static-pass`, `.g2ml-service-folder`, `*.mmdb`, `migrations_undo/`

  It skips `install/` once `.installed` exists. **Test copies get a different `.htaccess`**: `scripts/test-copy-pass.sh` writes a hidden-pass rule with a new random code on every upload. An installed release has to do the same.
- **Copies.** `g2ml_copyChannel()` (`web/_functions/environment.php`) trusts a folder named `alpha`, `beta` or `rc` above anything written inside it. Moving copies behind a switchable link (symlink) would break that safety rule, so I rejected that layout.
- **The rule for test copies already exists.** The header of `web/_functions/test_copy.php` says a test branch's code and SQL "never change or delete an existing live row… It may add new rows and tables."
- **Maintenance.** `maintenance.enabled` and `maintenance.message` exist only as seed rows (`web/_sql/seeds/003_default_settings.sql`); no code reads them.
- **Short links.** `web/G2My.Link/public_html/index.php` already answers 503 with Retry-After when the lookup fails, rather than 404.
- **Release workflow.** `.github/workflows/release.yml` makes tags and releases for whole-platform or single-component versions. It uploads no files and signs nothing.
- **MWBM Updater and IntAppsAPI.** The Updater has only a brief. IntAppsAPI's `GET /v1/updates/{app_slug}/{channel}?version=` needs an app key and returns `{channel, current_version, update_url, updated_at, update_available}`. It has no hash and no signature, which is consistent with D-123.

## 2. Design: the wizard (#383)

### Shape

There will be **one permanent wizard** at `admin.go2my.link/setup/`, a page that runs on its own and does not load `page_init.php`. The engine sits outside the web folders, in `web/_functions/setup/`. It has three modes:

- **Install**: no lock and no global administrator yet. Needs the token file, HTTPS, and not a test copy (the current rules).
- **Upgrade and updates**: needs a global administrator's username and password typed on the wizard's own sign-in. That sign-in doubles as the password re-entry. Its session lasts 30 minutes and has its own CSRF token.
- **Recovery**: for when sign-in is impossible (database unreadable, or the users table broken). The token file is made on request and lasts 60 minutes. It is used once and then replaced. Being able to read that file already means having control of the server's files.

The `install/` folder is then retired, which fixes the "folder comes back" part of #324:
- Remove it from the repository.
- Remove the two `install/` exclusions from `sftp-deploy.sh`, so the upload's delete pass removes any old copy.
- As a second guard, install mode also refuses if the credentials file opens a database that already has a GlobalAdmin, even if the lock file has gone.

### List of steps (manifest)

A new file, `web/_sql/steps.json`, lists every schema, procedure, seed and migration file once. Each entry has:
- **kind**: schema / procedure / seed / migration / data-move / action
- **when**: fresh / upgrade / both
- **re-runnable**: yes or no
- **sharedSafe**: adds only, never changes an existing live row
- **phase**: before code / after code / any
- **probe**: a structured "is it already there?" check (table / column / index / setting / wording key / procedure). It is never free SQL.
- **touches**: the tables it touches, used for targeted backups

`052` and `018` part 2 are entries of kind "action", which are never run automatically. A unit test fails if any file is missing from the list or listed twice. A static scan fails if an entry marked sharedSafe contains `UPDATE`, `DELETE`, `REPLACE` or `ON DUPLICATE KEY UPDATE`. That scan enforces the test-copy rule automatically.

### Ledger

New tables, from schema `060` and migration `060` (plus its undo file). The engine also creates them itself first, with `CREATE TABLE IF NOT EXISTS`, so there is no chicken-and-egg problem.

- **`tblUpgradeLedger`**:
  - `stepID` (key, for example `migration:060_upgrade_ledger`), `kind`, `fileName`
  - `checksum` (SHA-256 of the file, line endings made the same)
  - `status`: started / done / adopted / baseline / skipped / failed
  - `startedAt`, `finishedAt`, `durationMs`, `statementsDone`
  - `appliedByUserUID`, `appliedVia` (installer / wizard / token / manual), `copyName`
  - `codeVersion`, `codeCommit`, `message` (errors with addresses masked)
- **`tblUpgradeRuns`**: one row per run, also used as the lock. It holds who started it, which copy, a heartbeat time, the versions from and to, whether maintenance was on, and the backup used.

On a **fresh install**, every schema, procedure and seed file is recorded as done. Every migration that exists at that moment is recorded as `baseline`, so later upgrades never run it. The exceptions are actions and data-move files.

A **changed checksum** on a migration that has already run is reported as "this file changed after it was applied" and is never run again. A changed checksum on a re-runnable seed or procedure means it is offered again.

### Recognising the state of an installation

| State | How it is recognised | What the wizard does |
|---|---|---|
| Empty | No credentials file, or no `tblSettings` | Install |
| Half-installed | Credentials file, some tables, no GlobalAdmin | Resume the install (today's logic) |
| Installed before the ledger existed | Credentials, `.installed`, a GlobalAdmin, no ledger table | Adoption, see below |
| Normal | Ledger table exists | Plan from the ledger |

Adoption: create the ledger, run each probe, and record what is found as `adopted`. Show the plan before doing anything. Re-runnable seeds that have no probe simply run again.

### Running the steps: timeouts, stopping cleanly, recovering

- Each request works for about 10 seconds, then returns. The browser continues by itself, and a "Continue" button works without JavaScript. `ignore_user_abort(true)` is set.
- A step is marked `started` before it runs and `done` after. Each statement carries a marker comment (`/* g2ml-upgrade step=… */`).
- When a step is found stuck at `started`:
  - first look in `information_schema.PROCESSLIST` for the database still running that statement. PHP can be stopped by its time limit while MySQL carries on. If it is still running, wait.
  - otherwise, a re-runnable step runs again; any other step is decided by its probe.
  - if the probe cannot decide, stop and show plainly what to check in phpMyAdmin.
- `GET_LOCK` inside each request stops a step running twice at once. The run row stops two administrators or two browser tabs running at the same time. A stale lock (no heartbeat for 10 minutes) can be taken over after a tick and a password.
- New SQL statements use the new runner (piece W1). It reads the SQL character by character: quotes, backticks, escapes, `--`, `#`, `/* */` and `DELIMITER`. It skips `USE` and `CREATE DATABASE`.

### Backups within shared-hosting limits

- PHP writes the backup in chunks, by key ranges, to `<copy>/_backups/upgrade/<run>/`. There is one gzip file per table, split at about 20 MB so that phpMyAdmin can import each one.
- The required backup covers the tables that the pending non-additive steps touch, plus every table the database changes by itself because of them: any table with a foreign key set to CASCADE, SET NULL or SET DEFAULT (on delete or on update) that points at a table already in the backup, repeated until none is left. A full backup is offered, and recommended before the first upgrade.
- The other route: the administrator ticks "I exported in phpMyAdmin".
- After a password, the backup can be downloaded. It is deleted after N days (owner question 2).
- It is not one consistent snapshot, because short links keep writing. The guide says so.

### Maintenance

- A new file, `web/_functions/maintenance.php`, is called from `page_init.php` once settings are loaded. It reads the `maintenance.enabled` setting and a per-copy file flag (`_auth_keys/.maintenance`). The flag holds an end time.
- `maintenance.` is added to the settings test copies always read from live (`G2ML_TEST_COPY_SHARED_PREFIXES`). The database is shared, so test copies must pause too.
- While it is on:
  - **g2my.link (short links) is never paused.**
  - lnks.page pages keep showing.
  - The main site serves read-only pages and answers forms with 503 and Retry-After.
  - The dashboard shows a maintenance page.
  - API calls that write get 503; reads carry on.
  - `/cron` and the occasional clean-up skip their run.
- Maintenance is switched on **only** for steps marked as needing it. Additive steps do not need it, and nearly every upgrade is additive.
- What happens when it runs out is owner question 3.

### Test copies (D-029)

- Install mode is refused on a test copy (as now).
- Upgrade mode on a test copy applies only steps marked sharedSafe. Steps that change existing rows wait for the live copy.
- A migration that removes things (a column, say) runs only from live, and only with a tick.

### Old-data move (D-002, D-105)

It becomes an optional install stage, using the existing functions:
- the check, then one file per request, with `007` as one batch per request;
- `SET @g2ml_move_links_owner` again on each request (a new connection);
- the same "accept" ticks the command-line program has;
- then the verification;
- phpMyAdmin stays as the fallback.

This changes the method D-103 chose (owner question 4).

### Undo files

They stay off the server (#340). Rolling back code never needs a database undo, because of the rules below. In an emergency the wizard shows which undo file to import in phpMyAdmin.

### Rules for SQL written from now on

These go in `patterns.md` and are enforced by tests:
- Migrations only add things. Old code must keep working with the new schema, and new code must cope when a step has not run yet. The code already does this for `056`.
- Every statement can run twice safely.
- A file is frozen once applied anywhere; fixes come as a new file.
- Changes to large tables state `ALGORITHM` and `LOCK`.

### #324 and #381 fixes (inside piece W7b)

- **Credentials file:** if it exists and names the same database, it is left untouched. If it names a different one, the wizard refuses unless a tick says "replace, keeping both keys and the lines you added".
- **Requirements checks:** add `dom`, curl or `allow_url_fopen`, `zlib`, `json`, and for the updater only `sodium` and `zip`.
- **Database checks:** the version, the collation, the user's rights (`SHOW GRANTS`: CREATE, ALTER, INDEX, DROP, CREATE ROUTINE, ALTER ROUTINE, REFERENCES).
- **PHP limits:** `max_execution_time` and `memory_limit` (shown and used to size each request's work).
- **Files:** writable folders, the copy marker, HTTPS, and free disk space where PHP is allowed to measure it.

## 3. Design: the updater (#384)

### Which route a copy uses (D-124)

- A per-copy file, `<copy>/_auth_keys/.update-mode`, holds `github-upload` (the default, and what a missing file means) or `install-button`.
- `sftp-deploy.sh` reads it, the same way it reads `.installed`. If it says `install-button`, the upload to that copy stops with a clear message.
- The install button refuses on a copy set to the GitHub upload. It still shows that a newer release exists.
- The file is changed on the wizard's Updates screen, after a password. **Off by default** (D-124).

### Version and channels

- `web/_functions/version.php` holds `G2ML_VERSION`. The release workflow refuses a version that does not match it.
- `sftp-deploy.sh` writes `.g2ml-build` (commit, branch, time) beside `.g2ml-channel`, so the wizard can say what code arrived.
- Each copy follows a channel: `live` takes stable releases only, `rc` takes release candidate and above, `beta` beta and above, `alpha` alpha and above.
- Only whole-platform releases can be installed. Component-only tags stay as notes.
- The channel is read from the **signed** list of release contents (the manifest), never from GitHub's "pre-release" tick.

### Signature scheme

- **Ed25519**, checked with PHP's built-in sodium functions (`sodium_crypto_sign_verify_detached`). No Composer.
- The signature covers `"go2mylink-release-v1\n"` followed by the exact bytes of `release-manifest.json`. The channel index uses the prefix `"go2mylink-channels-v1\n"`, so a signature made for one can never pass as the other.
- The public keys live in `web/_functions/update_keys.php`: a key ID (the first 8 bytes of SHA-256 of the key), the key, and optional dates for changing keys. A new key arrives inside a release signed by the old one. If the key is lost or stolen, the fix arrives by the GitHub upload route.
- If sodium is missing on the host, the button is unavailable and the upload route still works.
- Where the private key is held is owner question 1.

### What the release workflow must produce

- Started by hand from `main` (stable) or `alpha` / `beta` / `release-candidate` (pre-release channels), whole platform only.
- `scripts/build-release.sh` builds a zip from `web/` with **the same exclusion list as the upload**. A test fails if the two lists differ. Entries are sorted and file times fixed, so the same code gives the same zip.
- `release-manifest.json` holds exactly these fields, written in one exact JSON form (`g2ml_updateCanonicalJson()` in `web/_functions/update_verify.php`, which U3 must use):
  - `schema` (1), `product` (`go2mylink`), `version`, `build`, `channel` (must match the version's stage), `commit`, `created` (time made, UTC)
  - `build` is the build number (D-139): a JSON whole number of 1 or more, **inside the signed file** so it cannot be raised in the middle (#384 review point 1)
  - `minimumFromVersion` (the lowest version it can upgrade from; the same as the release's own version is allowed, for a rebuild), `minimumPhp`, `extensions` (needed)
  - `archive`: `name` (must be `go2mylink-<version>-build<build>.zip`), `size`, `sha256`
  - `files`: every file's `path`, `sha256`, `size`, `mode` (`0644` or `0755`), sorted, each once
  - `stepsSha256` (a hash of the step list) and `keyIds` (the keys that sign it, one to four)
- `release-manifest.json.sig`: one to four lines, each `ed25519 <key ID> <signature in base64>`.
- Whether a release may be offered or installed is decided by one function, `g2ml_releaseMayBeOffered()` in `web/_functions/version.php`: the copy follows the release's channel, the build is higher, and the version does not go backwards (so the same version with a higher build is accepted). U5 and U8 must use it too.
- A **check step that runs the site's own verify code** against the public key in the repository. If it fails, no release is published.
- The files are attached to the release. A signed `channels.json` is attached to a fixed release, tag `update-index`, giving the newest version and its build number per channel (each channel is empty or `{"version", "build", "released"}`). This avoids GitHub's API limit of 60 calls an hour, which on shared hosting is shared with every other site on the same address. The API is only a fallback.
- Helper scripts, run on the owner's computer or a GitHub runner, never on the host: `scripts/release-keygen.php`, `scripts/release-sign.php`.

### Where updates come from

The interface is defined now; only GitHub is built:

```php
g2ml_updateSourceLatest(string $source, string $channel, string $currentVersion): array
// status: 'found'|'none'|'unreachable'|'invalid'; version, manifestUrl (signature = manifestUrl.'.sig'),
// notes, required (shown only, never forces), error
```

- Sources are asked in a set order: `github` now, `mwbm-updater` first later.
- `found` and `none` are taken as the answer, so MWBM Updater can hold a release back. Only `unreachable` or `invalid` moves on to the next source.
- Nothing a source says is trusted. If the version in the signed manifest differs from what the source said, the update is refused.
- The later MWBM Updater adapter maps `update_url` to the manifest address and the copies' channels to its channel names. It reads its app key from the credentials file. That adapter is not built now.

### Download, check, unpack

- **Download:**
  - https only, to hosts on a list (`github.com`, `objects.githubusercontent.com`, `release-assets.githubusercontent.com`, `api.github.com`), with every redirect checked again
  - the manifest is capped at 1 MB and the archive at its signed size
  - it is written to disk, never held in memory, using curl or a stream, and can resume with Range requests across several page requests
  - the disk-space check needs about three times the size
- **Unpacking**, into `<copy>/_upgrade/staging/<version>/` (folder `0700`, which the upload must never touch: add `_upgrade/` to `EXCLUDES`):
  - one file at a time with `ZipArchive::getStream`, never `extractTo`
  - refuse absolute paths, `..`, symlinks, repeated names and names that differ only in case
  - refuse anything outside the allowed folders, and **any protected path** (its presence means the release was tampered with or packed wrongly)
  - check each file against its hash in the manifest, then set permissions (folders 755, files 644)
- **Before the switch**, copy each protected item from the live folders into the unpacked copy. For a test copy, write the hidden-pass rule with a PHP version of `test-copy-pass.sh` (a test checks it gives the same output) and a new `.g2ml-static-pass`.

### Switch, rollback, escape hatch

- **Switch.** Each owned folder is swapped by renaming: the live folder moves to `_upgrade/previous/<old>/…`, the unpacked one takes its place. Shared code goes first, the web folders last. A rename that fails reverses the ones already done. Files are checked against their hashes again just before. `opcache_reset()` runs if the host allows it.

  The window where old and new code are mixed is milliseconds long. A short-link lookup that lands in it gets a 503 that tells the browser to retry, not a 404.
- **Escape hatch.** Before the switch, a small self-contained `recover-<random>.php` is written into the *new* dashboard web folder. It needs a one-time code shown to the administrator, lasts one hour, can only swap the folders back, and then deletes itself. So rollback works even if the new code is broken. The written guide also gives the same renames to do by SFTP.
- **After the switch**, the next request runs the new code, checks itself (loads every function file, connects to the database, checks the procedures exist) and passes control to the wizard's upgrade mode. From there it is the same flow as after a GitHub upload.
- **Rollback** is files only, back to the previous version, after a password. The database is never rolled back; the add-only rule makes that safe. One previous version is kept.

### Access and logging

- Global administrators only, with the password typed again for each install or rollback (valid 10 minutes), CSRF, POST only, and `frame-ancestors 'none'`.
- Every check, download, failed signature check, switch and rollback is recorded in four places:
  - `tblUpgradeRuns`
  - the activity log, as security events
  - `<copy>/_logs/upgrade.log`, which works even when the database does not
  - an e-mail to the global administrators; a failed send does not stop the work

### Threat model

| Threat | Defence |
|---|---|
| Someone reading or altering the download on the way | HTTPS plus the signature |
| Release files altered on GitHub, or MWBM Updater broken into later | Signature with a key the attacker does not hold (owner question 1) |
| A GitHub account broken into | Same exposure as the upload route today. Keeping the key off GitHub stops it reaching button copies |
| An older signed release sent back, or a beta release sent to live | Signed version and channel; older versions refused; lowest-from version |
| Being kept unaware of new releases | "Last successful check" shown; a warning after N days of failed checks |
| A harmful archive | The unpacking rules above |
| A stolen administrator sign-in | Password typed again. Only **signed** releases can be installed, so even a global administrator cannot use the button to put arbitrary code on the server |
| Password guessing on the wizard sign-in or token | Limits per address and overall, counted in a file. Too many failures lock the wizard until the token is used |
| Abuse of the download to reach other addresses | Host list, https only |
| Other customers on the same server | Folders `0700`, secrets `0600` |
| A file changed between the check and the switch | Hashes checked again before the switch |
| The program folders can be written by PHP | True today too (D-007 step 2); not made worse |

## 4. Risks

1. **Size before launch.** About 19 pieces. If time runs short: the wizard (install, upgrade, ledger, runner, maintenance) is what launch needs. The updater can launch complete but switched off. MWBM Updater stays an interface only.
2. **A step put in the wrong class** could change live from a test copy, or skip a migration that is needed. Defences: the static scan, and the "upgrade gives the same database as a fresh install" test (piece W10).
3. **The host stopping PHP while the database carries on** with a schema change (the PROCESSLIST check), or DreamHost's process watcher killing long requests.
4. **Old code served after the switch** if the host keeps compiled code without checking file times and blocks `opcache_reset`. The GitHub upload has the same weakness today.
5. **Rebuilding a stored procedure** leaves a moment with no procedure, so short links get 503s for that moment.
6. **Backups hold personal data** on the host.
7. **The signing key** being lost or stolen.
8. **The GitHub upload and the button both used on one copy**, which the route marker prevents.
9. **The API limit on a shared address**, which the signed channel index avoids.
10. **A permanent wizard page** is a target for attack, hence the extra GlobalAdmin check and the rate limits.

## 5. Build plan (each piece can be reviewed on its own; every piece: build, Codex review, all tests, commit)

These go after PLAN.md item 7 and **before #336**, which should skip the old installer because it is being replaced.

| # | Piece | Needs | Tier |
|---|---|---|---|
| W1 | New SQL runner and statement reader, replacing the old splitter (`web/_functions/setup/sql_runner.php`) | — | Sonnet (Opus review) |
| W2 | `web/_sql/steps.json`, sorting every existing file into its class, completeness test, static safety scan | W1 | **Opus** |
| W3 | Ledger: schema 060, migration 060, undo 060, ledger library, run lock, heartbeat | W1 | Sonnet |
| W4 | Plan engine: detect state, adoption probes, plan, run steps within the time limit, resume, interrupted-step handling | W2, W3 | **Opus** |
| W5 | Maintenance mode in `page_init.php`; short links and lnks.page left alone; API, cron and test copies; expiry (owner question 3); seed 127 | W4 | Sonnet |
| W6 | Backups in chunks: targeted or full, split per table, removed after a set time, download (owner question 2) | W4 | Sonnet (Opus review) |
| W7a | Wizard access: own sign-in, token, recovery, rate limits, CSRF, refusal on test copies | W4 | **Opus** |
| W7b | Install mode moved onto the engine; #324 credentials and splitter fixes; #381 checks; `install/` retired; `sftp-deploy.sh` changes | W7a | Sonnet |
| W7c | Upgrade and recovery screens, progress, no-JavaScript route, accessibility | W7a | Sonnet |
| W8 | Old-data move as a wizard stage (owner question 4) | W7b | Sonnet |
| W9 | Notices: dashboard banner and daily error-log row when steps are waiting; `.g2ml-build`; optional automatic additive steps (owner question 5) | W7c | Sonnet |
| W10 | Same-result test (older database upgraded = fresh install), MySQL 8.4 and MariaDB 11.4, in CI | W4 | Sonnet (Opus picks the starting database) |
| U1 | `version.php`, version comparison, mapping copies to channels | — | Sonnet |
| U2 | Signature check, key file with key IDs and changes, strict manifest checks, downgrade and channel checks | U1 | **Opus** |
| U3 | Build, manifest, sign and key-making scripts; shared protected-path list and parity test | U2 | Sonnet |
| U4 | `release.yml` rewrite: allowed branches, version check, build, sign (owner question 1), verify with the PHP code, files attached, signed `channels.json` | U3 | Sonnet (Opus review) |
| U5 | Update sources: GitHub (channel index, API fallback, caching, host list) plus the empty MWBM Updater interface; daily check | U2 | Sonnet |
| U6 | Download, unpacking, protected-file carry-over, PHP version of `test-copy-pass.sh` | U5 | **Opus** |
| U7 | Folder swap with automatic reversal, escape hatch, self-check after switch, hand-over to the wizard, rollback | U6, W7c | **Opus** |
| U8 | Route marker and the upload refusing it, Updates screen, password re-entry, logging and e-mails, seed 128 | U7 | Sonnet |
| D1 | Documents: INSTALL, DEPLOYMENT, REQUIREMENTS, a new `docs/UPDATES.md` (threat model, making and changing keys), patterns.md SQL rules, checklist rows, decisions | all | Sonnet |

## 6. Tests

**Unit tests (no database):**
- Statement reader against awkward inputs, plus every SQL file in the repository.
- Manifest completeness and the safety scan.
- The plan engine across a table of ledger states:
  - fresh, adoption, test copy
  - interrupted step, frozen file changed
- Signature known-answer tests with a key made for the test, never the real key:
  - altered manifest, wrong key, expired key
  - wrong prefix, older version, wrong channel
- Unpacking with harmful zips. They are made at test time; the test **skips loudly** if `zip` is missing.
- Protected-path list the same in bash and PHP; hidden-pass output the same.
- Folder swap on a temporary folder with failures forced at each folder, then rollback.
- Maintenance decisions for each part of the site.
- Rate-limit counter and token expiry.
- Static checks of `release.yml`.

**Database tests (Docker, MySQL 8.4 and MariaDB 11.4):**
- A fresh install through the engine gives the same "fingerprint" as the client import CI does today. The fingerprint covers tables, columns, indexes, procedure bodies, setting keys and wording keys.
- **An older database (adopted, then upgraded) gives the same fingerprint as a fresh one.**
- Running everything a second time changes nothing.
- Every migration from 060 on runs twice without harm.
- Stop after statement k, resume, same result.
- On copy `alpha`, steps that are not sharedSafe are never applied.
- The run lock works, and a stale lock can be taken over.
- The wizard's data move gives the same verify result (PASS) as the command-line program on the existing old-data test data.
- Backup, restore into an empty database, `CHECKSUM TABLE` matches.
- A short link is followed while maintenance is on.

**In the browser:** the wizard at every screen size, by keyboard, with a screen reader, and without JavaScript.

**Cannot be tested without the real DreamHost host:**
- the real PHP time limit and process-watcher kills
- renaming web folders while Apache serves them
- opcache settings and whether `opcache_reset` is allowed
- outbound HTTPS to GitHub from the host, its certificates, and the shared API limit
- whether `sodium`, `zip` and `zlib` exist in the host's PHP 8.4 and 8.5
- the disk quota and DreamHost's policy on backups kept on the account
- default permissions of files PHP creates
- phpMyAdmin's import size limit
- the MariaDB version, instant ALTER, and seeing your own statements in PROCESSLIST
- the switch under real traffic
- the upload reading `.update-mode` over SFTP
- e-mail delivery
- reading the token through the file manager or SFTP

Each needs a checklist row.

## 7. Next free numbers

What I checked in this tree: seeds go up to 124, migrations to 058, schema files to 057, checklist rows to A82, decisions to D-124. Allowing for the work in flight you listed:

- **Seed 127** (then 128)
- **Migration 060**
- **Schema 060** (suggested, to stay clear of anything in flight; check again)
- **Checklist A85** onwards. For example: A85 make the signing key, A86 first signed release, A87 host-only checks, A88 choose the route for each copy.
- **Decision D-125** onwards, for the owner's answers below.

## 8. Questions only the owner can answer

1. **Who keeps the secret signing key?**
   - (a) GitHub keeps it, and the release run waits for your approval each time.
   - (b) It stays on your own computer, and you run one command to sign each release (about 2 minutes).

   *Example:* someone gets into the GitHub account. With (a) they could take the key and sign fake releases until it is replaced. With (b) they cannot. *Recommended: (b).*

2. **May the wizard keep a database backup on the hosting for a few days?** The backup includes people's e-mail addresses and visit records.

   *Example:* before an upgrade the wizard saves `tblUsers` and `tblActivityLog` to `live/_backups/` and deletes them after 7 days. The other choice is that you export in phpMyAdmin to your own computer every time. *Recommended: yes, 7 days, with a download button.*

3. **If an upgrade stops halfway and nobody finishes it, should the site reopen by itself?**

   *Example:* maintenance starts at 02:00 and the browser is closed at 02:05. Either the main site and dashboard reopen at 02:35 on a part-upgraded database, or they stay closed until an administrator acts. Short links work in both cases. *Recommended: reopen after 30 minutes, with an e-mail to global administrators.*

4. **Should the wizard do the old-data move with buttons?** D-103 says phpMyAdmin, which would stay as the fallback.

   *Example:* "Move old data", then a progress bar through about 50 steps, then the verification page. Instead of importing 8 files and running batch 007 about 43 times by hand. *Recommended: yes.*

5. **After a GitHub upload, should changes that only add things apply by themselves, or always wait for an administrator's button?**

   *Example:* an upload adds 40 new help sentences. Without the button, the help pages show key names until someone opens the wizard. *Recommended: wait for the button, with a banner on the dashboard.*

## 9. Critical files for implementation

- `web/Go2My.Link/public_html/install/index.php`
- `scripts/sftp-deploy.sh`
- `.github/workflows/release.yml`
- `web/_includes/page_init.php` (with `web/_functions/test_copy.php` and `web/_functions/environment.php`)
- `web/_sql/move_old_data.php` (with `docs/DEPLOYMENT.md` lines 1206–1969, the hand-kept list of migrations and seeds that W2 turns into `steps.json`)
