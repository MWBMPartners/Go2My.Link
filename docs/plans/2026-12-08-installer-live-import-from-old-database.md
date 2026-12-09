> Plan made on 2026-12-08 by an Opus planner, for the owner's request of the same day. It adds detail to
> work item W8 of [the wizard plan](2026-12-01-install-upgrade-and-updater.md) (#383) and to decision
> D-128. Where a recorded decision differs from this plan, the decision wins.

# Plan: the wizard brings the old MWlink data across live, even from another server

**What was done to make this plan.** Reading only. No code was changed, nothing was imported or run,
and nothing was committed. The owner's file
`MWServices_MWlink_DB-2026-12-08 23h13m.sql` (on the owner's Desktop) was read **only** for its
`CREATE TABLE` lines and for counts of rows. No row of data was printed or copied into this plan.
Nothing here has been tested.

## 1. 🎯 What the owner asked, in plain words

The first-time install wizard gets a stage where the owner types how to reach the **old** MWlink
database: server name, port, user name, password and database name. The wizard then reads the old
records **as they are at that moment** and brings them into the new Go2My.Link database, so a new
installation starts with the newest data. The export file on the Desktop is **not** imported.

## 2. 🔍 What I found that shapes the design

- **The old database is on its own server.** The dump's header says it came from the server
  `mysql.mwservices.it`, running MySQL 8.4.11 (an Ubuntu build). Whether that server is part of the same
  Dreamhost account as the new database is not known.
- **The existing move needs one connection that sees both databases.** `web/_sql/move_old_data.php`
  and the files it runs (`dry_run.sql`, migrations `000`–`004`, `006`–`008`,
  `verify_old_data_move.sql`) write the old database's name as `mwtools_mwlink`. A function swaps that
  word for the real old name, and every statement then reads `old_name.table` and writes the new
  tables **in the same statement**. Several statements also join old rows to new rows (for example
  `007` joins old history to the new `tblUsers` to find erased accounts). SQL cannot join tables on
  two different servers. So the existing files cannot work across servers as they are.
- **What those files read from the old database** is exactly the list between
  `-- BEGIN LIST: old columns` and `-- END LIST` in `dry_run.sql` (77 columns in 7 tables). I checked
  that no move file reads any other old column (the only other name found, `categoryUID`, is the
  **new** table's column).
- **The files also look the old tables up in `information_schema`** (the database's own catalogue of
  tables and columns), with the old database's name written as text, for example
  `TABLE_SCHEMA = 'mwtools_mwlink' AND TABLE_NAME = 'tblShortURLs'`. The same table names
  (`tblShortURLs`, `tblSettings`, `tblCategories`, `tblActivityLog`) exist in the new database too.
  This matters for the choice in section 4.
- **The history is bigger than the documents say.** The dump holds about **621,000** history rows.
  `docs/INSTALL.md`, `docs/MIGRATION_PLAN.md` and the header of `007` say about 429,000, so "about 43
  batches". At 10,000 rows a batch it is now about **63 batches**, and it grows while the old service
  runs.
- **The wizard does not exist yet.** The plan for it (#383) has the parts this stage needs: a list
  of steps, a record of what has run (the "ledger", W3), an engine that works about 10 seconds per
  web request and carries on in the next one (W4), the wizard's own sign-in, token and limits on
  attempts (W7a), and the install screens (W7b). W8 was "the old-data move as a stage". This plan
  replaces W8's design.
- **Reusable pieces.** `g2ml_encrypt()` and `g2ml_decrypt()` in `web/_functions/security.php`
  (AES-256-GCM, a strong standard encryption method; the key may be passed in). The project already
  marks secret function arguments with `#[\SensitiveParameter]`, which hides them from error traces
  (for example in `web/_functions/captcha_settings.php`).

## 3. 🧪 The 2026-12-08 schema compared with what the move expects (facts only)

All seven tables the move reads are present, and every one of the 77 columns it reads is present
with a suitable kind of value. The differences:

| # | What the dump shows | What the move and its test copy assume | What it means |
|---|---|---|---|
| 1 | Every table is MyISAM (an older storage method without transactions). Table and column collation `utf8mb4_unicode_ci`; the database's own default is `utf8mb3` | Test copy `tests/fixtures/legacy_mwlink_fixture.sql` uses `utf8mb4_general_ci` | Harmless for the move (it compares text the new database's way). Assumption 10 in `MIGRATION_PLAN.md` is answered: every moved column is utf8mb4 |
| 2 | **Every date the move reads is `TIMESTAMP`**, none is `DATETIME` | Assumption 11 feared local UK times in `DATETIME` columns | Answered: `TIMESTAMP` values are stored as UTC and convert correctly. **New rule for the copy:** both connections must set the time zone to UTC (`+00:00`), or every time shifts |
| 3 | `tblActivityLog` has **four columns the move does not read**: `toolVerBuildTime` (timestamp), `logReqIPHex` (text), `logReqData` (long text, described in the old database as "all the original data sent as part of the request"), `requestLastUpdate` (timestamp, changes whenever the row changes) | Not in the list | **At odds with D-018** ("the old click history is copied across complete"). Settled in section 12 |
| 4 | `tblActivityLog.errorCode` and `logLicenseID` are text (`varchar(255)`), not whole numbers. `custAPIKey` and `toolID` may not be empty (`NOT NULL`) | The test copy has them as whole numbers | Harmless: `007` copies them as text exactly. The test copy should follow the real shape |
| 5 | `tblCustomers` has `custUserSalt` and `custUserPassHash` (old passwords; the migration notes say they were plain text) and no `custPassword` | The test copy has `custPassword` | Not read, on purpose. **They must never be copied anywhere** (section 6) |
| 6 | `tblShortURLs.urlReferer` (`varchar(2000)`) is not read | Not in the list | Left behind and listed by the check. What it holds is unknown (assumption 5 asked whether the old links record their maker; this column does not look like that) |
| 7 | `tblCategories.custNotes` (long text) is not read. The new `tblCategories` has no notes column | Not in the list | Left behind and listed by the check |
| 8 | `tblCustomerOrg.custOrgHandle` **may be empty** (`NULL` allowed, unique otherwise). Each table has its own number column (`custOrgUID`, `custUID`, `categoryUID`, `settingsUID`) | Test copy: handle is the main key and never empty | The check before moving already stops on an empty handle. Whether one exists is a fact only the check can show |
| 9 | `tblSettings.settingsScope` may hold `''` (empty), `[Default]`, `System`, `Organisation` or `User` | Assumption 7: only `System`, `Organisation`, `User` | `006` treats anything other than `Organisation` or `User` as `System`, so `''` and `[Default]` become site-wide settings. Correct as far as the schema shows |
| 10 | Other tables: `tblQRCodes`, `tblLicenses` (licence holders' names and e-mail addresses), `tblCustomerAPIs` (old API keys; empty in this dump) | Left behind on purpose | Not copied (section 6) |
| 11 | No old column whose name suggests "switched off", "deleted" or "confirmed" is outside the list (the check's word list matches only `urlValidateRedirURL`, which the move reads) | The check stops on such a column | The check should not stop for this reason. Not tested |
| 12 | The dump starts with `CREATE DATABASE IF NOT EXISTS` and `USE` for `mwtools_mwlink`, and holds three old stored procedures | `INSTALL.md` step 7 expects no such lines | Only matters for the practice run on the owner's computer: the file picks its own database name |

Things only the real old database can still show (lengths of real values, empty or repeated keys,
how the old service wrote clicks) are what the existing check before moving (`dry_run.sql`) tests.
The wizard runs it (section 5, step O5).

## 4. 🧭 The design: copy first, then move

### Recommendation

**The wizard copies the old tables, through PHP, into a temporary database on the new server. Then it
runs the existing check, move and verification files unchanged, with the temporary database's name
swapped in where they say `mwtools_mwlink`.**

- The **temporary database** is one extra, empty database that the owner makes in the hosting panel
  (a minute's work), on the same database server name as the new database, with the new database's
  user added to it. Dreamhost lets customers make several databases. The wizard cannot make one
  itself, because database users on shared hosting are not allowed to.
- The wizard reads the old database through a **second, read-only connection** with the details the
  owner types. It writes only into the temporary database.
- Then one connection sees both the temporary copy and the new database, which is exactly what
  the existing files need. **Not one line of `dry_run.sql`, `000`–`008` or
  `verify_old_data_move.sql` changes for this design.** They are already tested and reviewed (#317).
- When the move is finished and checked, the wizard empties the temporary database. The owner then
  deletes it in the panel.

### Why, and what was rejected

| Choice | Verdict | Reason |
|---|---|---|
| **(B) copy into a temporary database, then the existing files** | **Chosen** | Works whether the old database is on the same server or another. Reuses the reviewed SQL unchanged. The check and verification compare against a copy that does not change while they run, so the known false `FAIL` "because the old service added rows since you ran the files" (`INSTALL.md` step 37) cannot happen inside one run. The new site's database user never needs any right on the old database |
| (B, other form) copy into tables **inside the new database** with a name prefix | Rejected | The new database already has `tblShortURLs`, `tblSettings`, `tblCategories` and `tblActivityLog`, so the copies would need other names. Then every reference would need rewriting, **including the table names written as text** in about 30 catalogue lookups, where the same text (`'tblShortURLs'`) sometimes means the old table and sometimes the new one. A missed or wrong rewrite would silently check or copy the wrong table. That is the risk the project's own SQL rules warn against (no rewriting of SQL while running) |
| (A) a same-server shortcut: one connection reads the old database directly | Not built in the wizard | It only works when both databases are on one server with one user allowed into both. That is the existing back-up route (phpMyAdmin, or the command-line program), and it stays. Building it into the wizard as well would mean two routes to build and test for no gain the owner would notice |
| (C) PHP does all the mapping itself | Rejected | It would mean writing the whole move again in PHP: about 2,000 lines of reviewed SQL with many decisions in it (D-003, D-018, D-028, D-034, D-038, D-104). Very high risk of a different result |

## 5. 🧩 How the stage works, screen by screen

The stage appears in the wizard's **install** mode after the first administrator is made (it must
exist first: old links with no organisation go to `Salem874`, D-028 and D-104). It also appears in
the signed-in **upgrade** mode as an "Old data" screen, because the move is run again after
`g2my.link` switches (`INSTALL.md` step 47), long after the install is locked.

| Step | Screen | Writes anything? |
|---|---|---|
| O1 | **What this does.** What is copied, what is not, where it goes, how long it stays (section 8). What the owner needs first: a read-only user on the old server, the new server allowed to connect to it, and the empty temporary database | No |
| O2 | **Connection details.** Old server name, port (3306 unless changed), old database name (filled in as `mwtools_mwlink`), user name, password, encryption choice (section 7), a tick "the old database is on this hosting's private network" (off), and the name of the temporary database | No |
| O3 | **Test and check (changes nothing).** Connects to both. Shows: encrypted or not, the old server's version, the old user's rights (a warning if more than reading), every old table with its storage method and **exact** row count, the 77 columns compared with what the move needs (the same rules as sections 1 and 2 of `dry_run.sql`, including the stop for columns that may say "switched off"), the old columns the move does not read, the expected number of history batches, rough time and the space the copy needs, and that the temporary database is empty (or holds only an earlier copy by this wizard) and the new user may create tables in it | **No** |
| O4 | **Copy.** Progress bar through the seven tables; carries on by itself between requests; a "Continue" button works without JavaScript | Temporary database only |
| O5 | **Check before moving.** Runs `dry_run.sql` against the copy. Shows each list in full (no 25-row limit as in phpMyAdmin). Ticks to accept columns, like `--accept-columns` | No (it is read-only) |
| O6 | **Move.** `000`, `001`, `002`, `003`, `004` (with the links owner set to `Salem874`, D-028), `006`, `008`, then `007` batch by batch | New database |
| O7 | **Verification.** Runs `verify_old_data_move.sql`. Shows the overall result, sections 1 to 4 in full, the "already taken" lists of `INSTALL.md` step 38, and ten random moved links beside their old values (step 39). Ticks to accept link and history questions. Also says **when the copy was taken and how many old rows are newer than it** (section 6) | No |
| O8 | **Bring newer records.** Checks the old database against the copy, brings the copy up to date, then runs O5 to O7 again. Used right before and straight after `g2my.link` switches | Temporary and new databases |
| O9 | **Finish.** Only when the latest verification says `PASS` or `PASS (accepted)`. Empties the temporary database, forgets the connection details, records the finish, and lists what the owner does next: delete the temporary database in the panel; delete or change the old read-only user and the old service's user (D-015); remove the new server from the old server's allowed list; keep the old database at least 30 days | Temporary database (emptied) |

While the copy is not finished, the dashboard shows a banner saying so, with a link to O8.

**Holding the main site closed during an install with old data.** `INSTALL.md` warns that once
`go2my.link` points at the new copy, the public can take codes, user names and e-mail addresses before
the old data arrives. The wizard plan (#383, W5) adds a maintenance mode. In an install that brings
old data, the wizard keeps the main site and dashboard in maintenance from the database build until
the move's first verification, or until the owner skips the stage. Short links are not affected,
and `g2my.link` is still the old service at that point (D-102).

## 6. 🔁 Batches, resuming, running again, and "the latest records"

**Copy in batches.**
- The six small tables (a few hundred rows in all) are copied whole in one request each. Each is
  emptied and filled again **inside one transaction**, so the copy of a table is never half there.
- The history is copied in batches ordered by its number (`logUID`, which the old table keeps
  unique): "the next rows after number N". Each batch stops at whichever comes first: 10,000 rows,
  about 8 MB of data, or about 8 seconds. Each insert statement stays under half of the new server's
  largest allowed message size (`max_allowed_packet`).
- **Each batch and the note of how far the copy has got are saved in the same transaction**, in a
  small state table inside the temporary database. A request that is cut off mid-batch leaves
  nothing behind, and the next request starts from the last saved point. This is why the temporary
  tables use InnoDB (the storage method with transactions), not MyISAM.
- Writing the same batch twice is harmless: rows are written "replace by number".
- One run at a time, using the run lock and heartbeat of the wizard plan (W3, W4).

**Copy exactly.**
- Values are read as text and written through prepared statements, so nothing is converted.
- Both connections use `utf8mb4` and the time zone UTC.
- The writing connection uses a strict mode that refuses to cut values short but allows the old
  "zero" dates (`0000-00-00 00:00:00`), which `007` already handles. Without this, the new server's
  usual settings would refuse those rows.
- The temporary tables are built **by the wizard's own code** from the old server's catalogue. Only
  the 77 listed columns are copied, each with its old type and collation, and only after each type
  passes a strict allow-list (whole numbers, `varchar(n)`, `char(n)`, the text types, `enum` with
  simple values, `timestamp`, `datetime`, `date`). The wizard never runs table definitions sent by
  the old server. No unique rules are added except on the history number, so the check before moving
  still sees repeated keys if the old data has any.

**The latest records.** "Real time" here means: the wizard reads the live old database, not an
export, so the data is as new as the moment of the run. And "Bring newer records" (O8) can be
pressed as often as needed. Continuous syncing was rejected: it would keep the old password on the
server and would need a timed job, for a service that is retiring.

What O8 does:
1. The six small tables are copied whole again (it takes seconds).
2. History rows with a number above the highest copied one are added.
3. History rows the old service changed since the last copy are copied again: rows whose
   `requestLastUpdate` is later than the last copy's start, less five minutes for safety. If that
   column ever disappears, O8 offers "copy the history again from the start" instead.
4. A count compares old and copy for each table. Rows that have gone from the old database are
   shown as a number; **nothing is removed from the copy or the new database** because of it.
5. Then O5 to O7 run again. The move files already skip what has arrived
   (`tblLegacyImportMap`), and list old rows that changed rather than overwrite them
   (`INSTALL.md` step 47), so running them again is safe.

**What the final verification shows.** The verification's overall line and its lists, as today;
plus one line: "Copy taken at HH:MM. At HH:MM the old database had N rows newer than the copy." A
`PASS` means the new database matches the copy, and that line says how far the copy is behind the
live old database.

## 7. 🔐 Security

**The old password.**
- Never written to disk, to the credentials file, to a URL, into the page (the field is never filled
  in again), into any error message, the activity log, the wizard's log file or the server's error
  log.
- It has to last through about 130 web requests (the copy and the move), so typing it again each time
  is not workable.
- **Chosen: kept encrypted, with the key split from the encrypted text.** On "Test and check" the
  wizard makes a new random key and sends it to the browser **only** as a cookie (secure, not
  readable by scripts, sent only to the wizard's own pages and only from the site itself, gone when
  the browser closes). The password is encrypted with that key using `g2ml_encrypt()` and kept in the
  wizard's server-side session. Someone who can read the server's session files does not have the key;
  someone who steals the cookie does not have the encrypted password.
- **Wiped** when the stage finishes, when the owner presses Cancel or signs out, when a step stops and
  needs the owner, and in every case 60 minutes after it was typed. A request merely cut off by the
  time limit does not wipe it, so the run carries on by itself. After a wipe, the screen asks for the
  password once more and carries on from where the copy stopped.
- Every PHP function argument that carries it is marked `#[\SensitiveParameter]`. The wizard's error
  handler never records form fields.

**What the old user may do.**
- The owner is asked to make a **new user on the old server that may only read** the old database.
- O3 reads that user's rights (`SHOW GRANTS`) and shows a plain warning if it may do more. The owner
  can still carry on with a tick, for when the old service's own user is all there is (its password
  has leaked and it is retired after the move, D-015).
- Whatever the rights, the wizard protects the old database itself in two ways:
  - every statement on the old connection must start with `SELECT`, `SHOW` or `SET SESSION`, or it
    is refused before it is sent;
  - every read runs inside a read-only transaction, which makes the old server refuse any write.

**Encryption on the way (TLS).** A setting with three choices:
- **Encrypted, server's certificate checked** (the default);
- **Encrypted, certificate not checked** (needs a tick that says what it means);
- **Not encrypted** (offered only with the "private network" tick, because otherwise the password
  and people's personal data would cross the internet readable).

After connecting, the wizard confirms that encryption is really in use. Encryption also avoids a
sign-in problem: MySQL 8.4's standard sign-in method needs extra steps over an unencrypted line.

**Being allowed to connect.** A remote database server usually accepts only listed computers. On
Dreamhost each database user has a list called "Allowable Hosts". If the old server refuses (MySQL
error 1130), the message it sends names the address it saw. The wizard shows that address in plain
words: "add this to the old user's allowed hosts". Before the first try, it shows this server's
name and address as a hint.

**Not a tool for probing other computers.** A form that connects wherever it is told could be used to
look for machines inside the hosting company's private network. This kind of attack is called
"server-side request forgery". Rules:
- The server name must be a plain host name or address. No slashes, `@` or `:`, and no `p:` (a
  mysqli prefix that opens long-lived connections). `localhost` is refused, because mysqli would
  then use a local socket file.
- The name is looked up first. Every address it gives must be public. These are refused: loopback,
  private ranges, link-local (which includes the `169.254.169.254` address that cloud servers use for
  their secret settings), the shared carrier range `100.64.0.0/10`, multicast, reserved ranges, and
  the IPv6 forms of all of these, including IPv4 addresses written as IPv6. The "private network"
  tick lifts this rule.
- Port 3306, or any port from 1024 to 65535.
- The connection gives up after 5 seconds; each read after 30.
- At most 10 connection tries per 15 minutes in one wizard session, and 30 a day in all, counted in a
  file.
- What is left: the name could point somewhere else between the look-up and the connection (called
  "DNS rebinding"). This is accepted, because only the signed-in owner can use the form, the attempts
  are limited and the ports are restricted. Connecting by the looked-up address would break the
  certificate check.

**Access to the stage.** The wizard's own rules (#383, W7a):
- install mode needs the token file and HTTPS;
- upgrade mode needs a global administrator signed in to the wizard, with the password typed again
  for the stage (valid for 15 minutes, renewed by each allowed step, never beyond 8 hours after the
  password was typed; see section 14a);
- POST only, with a token against forged requests (CSRF);
- the page cannot be shown inside another site's frame.

**Logging.** The wizard's log and the activity log record:
- who started the stage and when;
- the old server's name, port and database name;
- whether the connection was encrypted and checked;
- the old user name masked to its first letter;
- each step's result and row counts.

Never the password, and never a row's contents.

**Errors.** mysqli's messages are turned into fixed plain sentences by error number, for example:
1045 wrong user or password; 1044 no right to that database; 1049 no such database; 1130 this server
is not allowed; 2002/2003 cannot reach the server; 2026 encryption failed. Each keeps its number for
support.

## 8. 🛡️ Personal data: what the wizard tells the owner (screen O1)

- **Copied:**
  - organisations' names, web addresses and notes;
  - account user names, first and last names, e-mail addresses and notes;
  - categories;
  - links with their destinations, descriptions, notes and campaign tags;
  - old settings;
  - the **whole activity history**: IP addresses, browser details, referring pages, old usernames and
    old API keys inside the history (D-018).
- **Never copied:**
  - old passwords and password salts (`custUserPassHash`, `custUserSalt`);
  - the old API key table, the licence table (licence holders' names and e-mail addresses) and the QR
    code table;
  - the old link column `urlReferer` and category notes (section 12).
- **Where it goes:**
  - over an encrypted connection;
  - into the temporary database on the host, until Finish;
  - then into the new database, for good, under its own clean-up rules;
  - the record tables `tblLegacyImportMap` and `tblLegacyImportSkipped` keep a SHA-256 fingerprint
    of each old user name.
- **What the owner should know:** whether re-using the old service's data under the new service's
  terms is lawful still needs review (`docs/privacy/data-inventory.md`, row "Old-service import").
  Moved users are told to set a new password (D-034, D-095).
- `docs/privacy/data-inventory.md` gains two rows: "Temporary copy of the old tables" (host; from O4
  to O9; emptied by the wizard, then the database is deleted by the owner) and "Old database connection
  details" (wizard session only, encrypted, wiped at the latest after 60 minutes). The row for the old
  database notes that the old passwords never leave it.

## 9. 🧭 How it fits the install paths, and the back-up routes

- `docs/INSTALL.md` path B ("an installation with the old data") becomes:
  - Part 1, step 2: make the new database, **plus the empty temporary database with the same user**;
    on the old server, make a read-only user and allow the new server to connect;
  - Part 3: the wizard install, which now includes the old-data stage;
  - Parts 5 to 7 as today. Step 47 becomes "press Bring newer records";
  - step 49 adds: delete the temporary database and the old read-only user.
- Part 2 (the practice run on the owner's own computer, D-010) stays. It gains a two-server version:
  two throwaway databases, one acting as the old server.
- **Back-up routes** (D-128 keeps the hand method):
  1. **Same server:** today's Part 4 in phpMyAdmin, or the command-line program, unchanged.
  2. **Different server, wizard not usable:** the copy library gets a command-line entry,
     `php web/_sql/move_old_data.php --copy-from-old ...`. It runs on the **owner's own computer**
     (never on the host, D-103). It reads the old connection details from the environment, with the
     password typed at a prompt, and copies through memory only into the temporary database on the
     host. It needs the new database to accept connections from the owner's computer. It writes no
     file, so D-010 and D-105 hold.
  3. Never: uploading or importing an export to the host (D-010, D-105).

## 10. 🧪 Tests (throwaway local databases only; no real data in the repository)

**Unit tests (no database):**
- Server name, address and port rules, including every refused range, IPv6 and IPv4-written-as-IPv6
  forms, `localhost`, `p:` and names with `/`, `@` or `:`.
- Database and user name rules.
- The column type allow-list, including attempts to slip in SQL (`int); DROP …`) and `enum` values
  with quotes.
- The list of columns to copy is read from `dry_run.sql`'s `BEGIN LIST` block at run time (one
  source, no second copy). A test checks the reader against the file, and that `custUserPassHash`,
  `custUserSalt` and `custPassword` can never be on it.
- The split-key secret: encrypt and decrypt, tampered text refused, the wrong cookie refused, the
  wipe, and the 60-minute limit.
- An exception thrown inside a function holding the password has no trace of it.
- The plain error sentences for each error number. The rate-limit counter.
- The old-connection guard refuses `INSERT`, `UPDATE`, `DELETE`, `DROP`, `CALL` and statements hidden
  behind comments.

**Database tests (Docker), in the style of `tests/integration/legacy_data_move_test.php`:**
- Two database servers:
  - an "old" MySQL 8.4 with an invented fixture **shaped like the 2026-12-08 tables** (a new file
    beside `tests/fixtures/legacy_mwlink_fixture.sql`, with the real column types and invented rows
    only), its own time zone set to something other than UTC, and a user that may only read;
  - a "new" one (MySQL 8.4 and MariaDB 11.4), with the new database and the temporary database.
- **Two routes, one result:** the command-line move (one connection, old and new on one server)
  and the wizard route (copy across servers, then move) give identical new databases. Compare:
  moved rows, `tblLegacyImportMap`, `tblLegacyImportSkipped`, and the verification's lists.
- A copy stopped after batch k, then resumed, gives the same copy. Running the whole stage twice
  changes nothing.
- Zero dates and `TIMESTAMP` values arrive identical despite the old server's different time zone.
- "Bring newer records": rows added and rows changed in the old database after the first move
  arrive or are listed, as the existing files do. Nothing is duplicated.
- Encryption: required and checked against a test certificate authority; required and not checked;
  refused when the server offers none. The MySQL 8.4 standard sign-in with and without encryption.
- The temporary database holding a table that is not the wizard's own: refused, nothing written.
- The read-only guard against a user that **is** allowed to write: still nothing written in the old
  database.

**In the browser:** the stage at every screen size, by keyboard, with a screen reader and without
JavaScript. The polish check (working rule 14).

## 11. 📝 Documents to update (as part of each work item, not afterwards)

- `docs/INSTALL.md`: path B as in section 9. Also:
  - "about 43 runs for 429,000" becomes "about 63 runs for about 621,000, and growing";
  - step 7 says this export **does** name its own database;
  - "What was tested" is updated.
- `docs/MIGRATION_PLAN.md`:
  - Phase D gains "Through the wizard, from another server";
  - "What only the real export can confirm" records the answers from section 3 (items 1, 2, 5, 7, 10
    and 11 are now known from the schema);
  - the batch count is corrected.
- `web/_sql/migrations/007_migrate_activity_log.sql` and `move_old_data.php`: the row count in their
  comments.
- `docs/DEPLOYMENT.md`: the wizard's old-data stage, and the temporary database in the list of
  databases.
- `docs/privacy/data-inventory.md`: section 8.
- `CHANGELOG.md`, `.github/HANDOFF.md` (current state), `docs/decisions/README.md` (D-131), and
  #383 (W8 now points here).
- The pre-launch checklist gets rows for the host-only checks (section 15). Use the next free
  numbers when building.

## 12. ✅ Settled from the owner's principles and earlier decisions (listed, not asked)

1. **The temporary database.** Settled: the owner makes one extra empty database. It holds no data
   that the new database will not hold anyway. It is emptied at Finish. D-126 already accepts
   short-lived copies of personal data on the host.
2. **The four history columns the move does not copy** (section 3, row 3). D-018 says the history
   comes across "complete and unchanged". It was decided before anyone knew these columns existed, and
   it applies as written: they are added to `007`'s `logData` exactly as they are, and to the
   verification. To show the owner the scale before they accept, the check before moving adds one
   **count** (never the values) of history rows whose `logReqData` holds a word such as `password` or
   `pass=`. If that count is above 0, the owner must tick to accept it, as with the history questions
   today. If the owner then wants something else, that is a new decision based on a measured fact.
3. **`urlReferer` and category notes** (rows 6 and 7). "When unsure, change nothing": they stay
   behind and are listed by the check. They are not lost: the old database is kept for at least 30
   days, and the owner holds the 2026-12-08 export. **Open a tracker issue** to decide later whether
   either should come across.
4. **Old passwords and the three tables left behind** are never copied: privacy, and the existing
   design.
5. **The old service's own database user** may be used if no read-only user can be made, with a
   warning. It is retired after the move anyway (D-015).
6. **Encryption:** checked by default, and the lower settings need a tick (a preference becomes a
   setting with a safe default).
7. **Holding the main site closed during an install with old data:** on by default, with a button to
   release it.
8. **Nothing is deleted** from the copy or the new database because rows vanished from the old one
   (never lose the only good copy). They are counted and shown.

## 13. 🗳️ Draft decision record (to be saved as `docs/decisions/D-131-...md` when the owner's request is recorded; not created by this plan)

```text
# D-131 — The wizard reads the old database live, even on another server, through a temporary copy

- Date: 2026-12-08
- Issue: #383 (work item W8), and the new issue for this stage
- Question: No question was asked: the owner stated this requirement.
- Answer: The first-time install wizard has a stage where the owner types the old MWlink database's
  server, port, user name, password and database name. It reads the old records as they are at that
  moment and brings them into the new database, so a new install starts with the newest data. The
  wizard copies the old tables it needs into a temporary database on the new server through a
  read-only, encrypted connection, runs the existing check, move and verification on that copy, can
  bring newer records as often as needed, and empties the temporary database at the end. The
  password is kept only for the run, encrypted, and is never written anywhere.
- Rules out: Importing the export file (D-010, D-105 still apply); rewriting the move's SQL for a
  second server; keeping the old password after the stage; copying old passwords or the old API key,
  licence and QR code tables.
- Where it is implemented: Not yet built. Plan:
  docs/plans/2026-12-08-installer-live-import-from-old-database.md.
- Supersedes: nothing. Adds to D-128 (the wizard does the move) and to D-105 (the move reads the live
  old database, which may now be on another server; the export is still never uploaded).
```

## 14. 🛠️ Work items, in order

Every item: build, review by Opus, review by Codex (a different AI system, working rules 6 and 13),
all tests, commit and push to the working branch. Builders use **Sonnet at medium effort** unless
stated.

| # | Item | Needs | Builder |
|---|---|---|---|
| L1 | New invented test fixture shaped like the 2026-12-08 tables; the unit test that checks it against `dry_run.sql`'s list; documents' facts from section 3 and the batch count | — | Haiku (mechanical) |
| L2 | `007` and the verification carry the four history columns into `logData` (section 12, point 2); the `logReqData` count in the check; their tests | L1 | Sonnet; **Opus review must check "copied exactly"** |
| L3 | Old-source library `web/_functions/setup/old_source.php`: name, address and port rules; connecting with the three encryption settings and time limits; the read-only guard; error sentences; the split-key secret store; `#[\SensitiveParameter]` everywhere | — | Sonnet (security-heavy; Opus review) |
| L4 | Schema-fit check in PHP on the old server's catalogue (sections 1 and 2 of `dry_run.sql`, reading its list at run time) and the column allow-list | L1 | Sonnet |
| L5 | Copier: build the temporary tables from checked metadata; batch copy with the state table and transactions; "Bring newer records"; empty at Finish | L3, L4 | Sonnet (Opus review) |
| L6 | Two-server Docker tests (section 10), including "two routes, one result" | L5 (L2 for its parts) | Sonnet |
| L7 | Wizard screens O1 to O9 on the wizard engine; the hold of the main site; dashboard banner; logging | L5, and #383 W4, W5, W7a, W7b | Sonnet |
| L8 | Command-line entry `--copy-from-old` for back-up route 2 | L5 | Haiku |
| L9 | Documents (section 11), D-131 saved, decisions index, the new tracker issue, the `urlReferer`/category-notes issue, checklist rows | with each item; final pass last | Haiku |

**Order:** L1 → L3 and L4 (can be built side by side) → L5 → L6 → L2 → L7 (once W7b exists) → L8 → L9.
L1 to L6 do not need the wizard, so they can be built and tested before the wizard work reaches W8.

### 14a. Who may run the import (D-134, tightened by D-135), a rule for L7 and W8

The import may run only (a) on a first install, or (b) for a signed-in global administrator.
Anyone else is refused with one fixed sentence. Any doubt refuses.

- **First install** means: the install lock file (`web/_auth_keys/.installed`) is not there, AND the
  users table holds nothing except accounts whose role in effect now is global administrator (a
  stored administrator whose grant has run out counts as an ordinary row) and accounts the import
  itself brought in (rows of `tblLegacyImportMap`; if that table is not there, there are none), AND, for
  a web request, the install token was checked, the request is over https and the site is not a
  test copy. Any other account row (even a suspended or erased one) means the site is in use. The
  first administrator already exists during a real wizard install (the old links with no owner go
  to Salem874), so administrator rows are allowed.
- **Global administrator** means a current, active, not suspended, not locked out, not erased
  global administrator who typed their password within the last 15 minutes. Each allowed step
  renews that window (the result carries the new times), but never beyond 8 hours after the password
  was typed. A step is refused when the account is no longer an active global administrator.
- **The right database.** The gate checks that the connection is on the site's own database
  (`SELECT DATABASE()` equals the name the caller gives) and refuses otherwise.

**The rule for the wizard (L7 and W8).** Before EVERY import step (start, copy batch, resume,
bring newer records, move, finish) the request handler must call

`g2ml_oldImportAllowed(mysqli $db, string $lockFile, array $request): array`

in `web/_functions/setup/old_import_gate.php`. `$request` holds `site_database` (the configured
database name, required), `channel` (`'web'`), `install_token_ok`, `https` and `test_copy` (booleans,
for first-install mode), `user_uid` (the signed-in account), `reauth_at` and `typed_at` (the two Unix
times kept in the wizard's SERVER-SIDE session only, never taken from a form, cookie or address, and
never the password) and optionally `max_minutes` (which can only shorten the 15 minute window). The
gate always uses `time()` as the clock: a `now` in the request is ignored, so a caller cannot move the
clock. The `command_line` channel is believed only when PHP really runs on the command line; the wizard
always uses `web`. It returns
`allowed`, `mode` (`first_install`, `global_admin` or `refused`), `reason`, `message`, and, for an
allowed `global_admin` step, the new `reauth_at` and `typed_at` that the wizard MUST store. When
`allowed` is false the step does nothing at all, shows `message`, and writes nothing (no state row, no
copy, no log entry that holds a value). The re-typed password screen calls
`g2ml_oldImportReauthenticate(mysqli $db, string $lockFile, string $siteDatabase, int $userUID,
string $password)` and keeps the two times it returns. A page that shows an import screen
without calling the gate is a fault, even when the screen "does nothing yet".

**What the gate does NOT do, so the wizard must.** It writes nothing, so it cannot count wrong
passwords: the wizard limits attempts itself (the existing form rate limit). It does not check
two-step sign-in (2FA) or "must change password" (`forcePasswordReset`): the wizard checks both. For
first-install mode the wizard must check the install token, https and the test-copy flag before it
passes them as true. It must clear `reauth_at` and `typed_at` whenever the session's account changes
or the session is renewed for another account. The command-line gate is a second line of defence
(anyone who can run it already holds database credentials) and does not replace the wizard's own
sign-in.

**Test requirement for the L7 tests.** For each step above: a request with no session, an ordinary
signed-in account, a suspended or switched-off administrator, an administrator whose last step is
older than 15 minutes, one past the 8-hour cap, and a request after the site is locked must each be
refused AND leave the database (including the copier's state table and the temporary database)
exactly as it was, proved by comparing before and after. One request by a fresh global administrator
and one on a first install with every proof must be allowed. The gate's own tests are
`tests/unit/old_import_gate_test.php` and `tests/integration/old_import_gate_test.php`.

## 15. ⚠️ Risks, and what cannot be tested here

**Risks:**
1. **Dreamhost may not allow** connections from outside to the old server, or encryption to it, or
   a second database for the same user. Each is a host check before the rehearsal. If remote access
   is impossible, back-up route 1 needs both databases on one server.
2. **Time limits on the host.** `dry_run.sql` and the verification each scan the whole history in one
   go. If one takes longer than the host allows a request, run it a section per request (the runner
   from W1 can split it). Measure in the rehearsal.
3. **Old short links may pause briefly** while the old server reads a history batch (MyISAM locks a
   table while reading). This is already noted in `INSTALL.md`. Batches are short.
4. **Space.** The copy roughly doubles the history's size on the new server until Finish. The host's
   limit is not known.
5. **The copy is behind the live database** by however long has passed. The verification says by
   how much (section 6), and O8 closes the gap.
6. **The password could leak through a path not foreseen** (a host error page, a crash dump).
   Defences: it is held only encrypted, arguments are marked sensitive, fields are never logged, and
   it is wiped after 60 minutes.
7. **A hostile or wrong "old server"** could send strange table definitions. Defences: the allow-list,
   names checked, values always passed as data and never as SQL.
8. **IPv6-only old servers are not supported.** The name check refuses a server name that has only an
   IPv6 address (the sentence says so), because the connection looks names up through the system, which
   finds IPv4 only. Not expected to matter for the old Dreamhost server.
9. **The history grows** past the estimate. Batches adapt, and the progress bar counts from the real
   number.

**Only the real host can show (checklist rows):**
- whether the new server can reach `mysql.mwservices.it` and is allowed to;
- whether that server offers encryption, with a certificate that passes the check;
- whether the panel can add the new user to a second database;
- the host's request time limits with real batch sizes;
- space limits;
- how long the full copy and move take;
- whether the old service slows down while being read.

## 16. ❓ Questions for the owner

**None needs an answer before building starts.** Everything above is settled by recorded decisions
or by the owner's principles (section 12).

What the owner will need to **do**, when the rehearsal comes (instructions, not decisions):
- make the empty temporary database with the new user;
- on the old server, make a read-only user and allow the new server to connect.

**Decision records checked before writing this:**
- D-002, D-010, D-015, D-018, D-028 (from the move's documents), D-034, D-102, D-103, D-104, D-105,
  D-121, D-125, D-126, D-127, D-128, D-129 and D-130;
- the index in `docs/decisions/README.md` up to D-130.

Issue #243 was not read (`gh` was not used).

**Three points where a recorded answer is applied to something it did not foresee.** Each is a
measured fact from the 2026-12-08 schema, applied rather than re-asked:
- D-018 applied to the four history columns (section 12, point 2);
- D-105 extended to an old database on another server (D-131 draft);
- D-128 carried out by this design.
