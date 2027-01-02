# 🧰 Go2My.Link — Installation Runbook

> The one set of steps for (A) a fresh installation and (B) an installation that
> brings the old MWlink links and accounts with it. All three sites
> (go2my.link, g2my.link, lnks.page) share one database and one credentials
> file.

[DEPLOYMENT.md](DEPLOYMENT.md) is the reference for the server and the upload.
[MIGRATION_PLAN.md](MIGRATION_PLAN.md) is the reference for the old data move.
**Where either seems to give different steps from this page, follow this page.**
Owner decisions referred to as D-001 and so on are in
[decisions/](decisions/README.md). D-002 says the real install must bring the
old data, so the owner's own launch is path B. D-102 to D-105 (recorded on the
main line, 2026-11-30) say: the old service still answers on `g2my.link`; the
host has web tools only; the owner's old account is listed, not merged; and the
move reads the old database already on the host. Later decisions add a second
way: D-128 and D-131 let the setup wizard do the move itself, reading the old
database live and, if need be, from **another server** (Part 4, way A). The
by-hand way in phpMyAdmin (way B) still needs both databases on one server.

**How you work with the host:** through web tools only (the hosting panel, its
file manager or an SFTP program, and phpMyAdmin). **There is no command line on
the host.** Every command on this page runs on your own computer, in a terminal
in the repository folder.

## 🧭 Which parts to follow

| You want | Parts, in order |
| --- | --- |
| A. A fresh, empty installation | 1, 3, 5, 6, 7 |
| B. An installation with the old data | 1, **2 (practice, on your own computer)**, 3, 4, 5, 6, 7 |

## 🚨 Path B: read this first

- **The old short links answer on `g2my.link` today. Touch nothing about
  `g2my.link`** (web folder, PHP version, DNS, certificate) until step 45, after
  the move has been checked (D-102).
- **Never restore a database backup once `g2my.link` has switched** (step 45).
  It would wipe everything people have done since. Fix the cause and run the
  failed move file again; every file is safe to run again.
- **Once `go2my.link` points at the new copy (step 14), the public can register
  and make short links there, before the old data has arrived.** Maintenance
  mode can hold the site closed (the old data stage of the setup wizard starts
  it, or set the System setting `maintenance.enabled` to 1 and back to 0), but
  the move files run by hand in phpMyAdmin do not. While it is off, whatever a
  visitor takes first stays theirs, and the old link or account is left behind.
  **Run the move (Part 4) immediately after
  installing**, in the same sitting, then read the list of codes, user names and
  e-mail addresses already taken (step 38). Links made there before step 45 do
  not open, because `g2my.link` is still answered by the old service.
- **Never upload or import the old database export to the host** (D-010). The
  real move reads the old database that is already there.
- ⚠️ **Export and backup files can contain `DROP TABLE` and `USE` lines, and the
  old and new databases share table names** (for example `tblShortURLs`,
  `tblSettings`, `tblCategories`, `tblActivityLog`). Importing a file with the
  wrong database selected, or one that names its own database, can wipe real
  tables. Before any import, check which database the file names and which one
  is selected.

## 📖 Words used here

- **Service folder:** the one folder on the server used only by this service
  (D-007). These examples call it `go2mylink`.
- **Copy:** a complete set of the program files inside it: `live`, `alpha`,
  `beta` or `rc`. This page installs `live`.
- **Folder names:** the server has **no `web` folder**. The folder
  `web/_sql/` in the repository is `go2mylink/live/_sql/` on the server.
- **NEW_NAME / OLD_NAME:** the names of the new and old databases. Use your own.
- **Temporary database:** an extra, empty database on the new server that the
  wizard (or the command-line copy) fills with a copy of the old records while it
  checks and moves them, then empties. Only path B, way A needs it.
- **Old read-only user:** a user on the old server that can only read the old
  database. The wizard connects to the old server as this user.
- **SQL:** commands typed to the database, in phpMyAdmin (the database tool in
  the hosting panel).

## 🔑 Steps only the owner can do

Nobody else, and no assistant, should do these.

1. Hosting panel: create databases and database users (path B, way A: also the
   temporary database and the old server's read-only user), set each domain's web
   folder, PHP version, HTTPS certificates, mailboxes and DNS records.
2. GitHub: the upload secrets, merging to `main`, and switching uploads on.
3. Export the old database for the practice run (D-010) and keep the file on
   your own computer, outside the project folder.
4. Keep every password and the new encryption keys, and take backups.
5. Create the first administrator (username `Salem874` for path B).
6. Obtain the CAPTCHA keys.
7. Run the move in phpMyAdmin, and read and decide its lists.
8. Delete or change the old service's database user (D-015).
9. Legal review of the policy pages before launch (D-014).
10. Decide when the domains switch to the new copy, and when the clean-up and
    the timed jobs go on.
11. Only if you will use the dashboard's install button for later updates: make
    the release signing key and the GitHub `release` environment
    ([UPDATES.md](UPDATES.md)). Not needed to install.

## 1️⃣ Part 1 — Before you start

1. **PHP.** In the hosting panel choose PHP 8.4 or 8.5 for `go2my.link`,
   `admin.go2my.link` and `lnks.page` (tested on 8.4, 8.5 and 8.6; 8.4 is the
   minimum; whether Dreamhost offers 8.6 is not confirmed). **Path B: leave
   `g2my.link` alone** until step 45; path A sets it too.
   **Check:** the panel shows the version. The setup wizard checks the rest
   (step 17).
2. **Database and user.** Create a new, empty MySQL 8.0 or MariaDB database and
   **a NEW database user with its own new password. Never reuse the old
   service's database user**: its password has leaked (D-015, #93).
   - On the new database the new user needs `SELECT`, `INSERT`, `UPDATE`,
     `DELETE`, `CREATE`, `ALTER`, `DROP`, `INDEX`, `REFERENCES`, `CREATE VIEW`,
     `CREATE ROUTINE`, `ALTER ROUTINE` and `EXECUTE`, plus `LOCK TABLES` and
     `SHOW VIEW` for backing up and restoring. A panel-created user normally has
     all of these. Without `CREATE VIEW` the import stops at
     `036_pricing_engine.sql`.
   - **Path B, way A (the setup wizard, Part 4):** also make a second, **empty
     temporary database** on the new database's server, and give the new user
     every right listed above on it too. The wizard copies the old records into
     it (they are personal data) and empties it at the end; you delete it in the
     panel afterwards. On the **old** server make a separate user that may only
     read the old database (`SELECT`), with a new password, and allow the new
     web server to connect to the old server. Nothing needs to be shared
     between the two servers. The old server must have an IPv4 address: a
     server name that has only an IPv6 address is refused, because the
     connection looks names up through the system, which here finds IPv4 only.
   - **Path B, way B (by hand in phpMyAdmin, Part 4):** the new database must be
     on the **same database host** as the old one. Give the new user **read
     access** (`SELECT`) to the old database. It needs no right to change it.

   **Check (way B only):** sign in to phpMyAdmin as the new user. You see the new
   database and the old one. Then run:

   ```sql
   SHOW GRANTS FOR CURRENT_USER();
   ```

   Way B: the line for the old database grants `SELECT` and nothing else, and no
   line grants more than `USAGE` on `*.*` (every database). (How the panel offers
   these rights has not been checked.) Way A: sign in to phpMyAdmin as the new
   user and check that you see the new database and the temporary one; the old
   server's read-only user is tested by the wizard's "Test and check" screen.
3. **Collation** (the rule for comparing text). It must be
   `utf8mb4_unicode_ci`; panels usually pick another.

   ```sql
   SELECT `DEFAULT_COLLATION_NAME` FROM `information_schema`.`SCHEMATA`
    WHERE `SCHEMA_NAME` = 'NEW_NAME';
   ```

   If it differs, the setup wizard tries to correct it, and otherwise shows this
   command, which you can also run yourself:

   ```sql
   ALTER DATABASE `NEW_NAME` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

   **Check:** the first query returns `utf8mb4_unicode_ci`. A wrong collation
   makes link creation fail (#196, #197).
4. **Mailbox.** The site sends e-mail with PHP's `mail()` from
   `noreply@go2my.link`, with replies to `support@go2my.link`. Make sure the
   domain may send mail and the reply and security addresses are received.
   **Check:** send a test message to each receiving address.
5. **DNS and HTTPS certificates for `go2my.link` and `admin.go2my.link`** must be
   in place **before** you open the setup wizard: both names point at the host and
   each has a working certificate. The wizard refuses plain `http`. (If the panel issues a certificate only once the domain is set up as
   a website, set it up now; the web folders are set in step 14.)
   **Check:** `https://go2my.link/` and `https://admin.go2my.link/` open with no
   certificate warning.
6. **Upload the code.** Follow
   [DEPLOYMENT.md → Owner set-up](DEPLOYMENT.md#-owner-set-up-do-this-once-in-this-order),
   Steps 0 to 7 (service folder, marker file, upload key, GitHub secrets, dry
   run, real upload). The live copy comes from the `main` branch. Those commands
   run on your own computer.
   **Check, in the file manager or SFTP program:** `go2mylink/live/.g2ml-channel`
   contains the one word `live`;
   `go2mylink/live/Go2My.Link/_admin/public_html/setup/index.php` exists; there is no
   `go2mylink/live/web` folder. Names that start with a dot are hidden until you
   ask to see hidden files.

## 2️⃣ Part 2 — Practice run and preparation (path B only)

All of this is on your own computer, before the real install. The old tables'
shape is a guess until the real export has been through it
([what only the real export can confirm](MIGRATION_PLAN.md#-what-only-the-real-export-can-confirm)).
You need Docker, running. The export holds personal data: keep it outside the
project folder and upload it nowhere (D-010).

7. **Export the old database** from phpMyAdmin to a file on your computer, for
   example `$HOME/g2ml-private/old.sql`. Then:

   ```bash
   grep -nE '^(CREATE DATABASE|USE )' "$HOME/g2ml-private/old.sql"
   ```

   **Check:** the export of 2026-12-08 does **not** come out clean. It prints a
   `CREATE DATABASE` line and a `USE` line, both naming `mwtools_mwlink`, because
   the file chooses its own database name. Use the name the command prints
   instead of `g2ml_old` in step 9 and the steps after it. A file that prints
   nothing needs no change: keep `g2ml_old`.
8. **Start a throwaway database and build the new one in it.**

    ```bash
    docker build -q -t g2ml-php:8.4-test --build-arg PHP_TAG=8.4-cli - < tests/docker/Dockerfile
    docker network create g2ml-rehearsal
    docker run -d --name g2ml-rehearsal-db --network g2ml-rehearsal \
      -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes mariadb:11.4 \
      --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci
    until docker logs g2ml-rehearsal-db 2>&1 | grep -q "Version:.*port: 3306"; do sleep 2; done
    for folder in schema procedures seeds; do
      for file in web/_sql/$folder/*.sql; do
        docker exec -i g2ml-rehearsal-db mariadb --default-character-set=utf8mb4 -uroot < "$file" || echo "FAILED: $file"
      done
    done
    ```

    **Check:** no line starts `FAILED` (one seed prints a small table; that is
    normal).
9. **Load the export.**

    ```bash
    docker exec g2ml-rehearsal-db mariadb -uroot -e 'CREATE DATABASE `g2ml_old`'
    docker exec -i g2ml-rehearsal-db mariadb --default-character-set=utf8mb4 -uroot g2ml_old < "$HOME/g2ml-private/old.sql"
    ```

    **Check:** no error.
10. **Make the practice administrator**, as the setup wizard would. Replace
    `owner@example.test` with the address you will use in step 21, so that the
    same clashes show up.

    ```bash
    docker run --rm --network g2ml-rehearsal -v "$PWD":/app:ro -w /app g2ml-php:8.4-test php -r '
    require "web/_functions/security.php";
    require "web/_functions/setup/install_steps.php";
    $db = new mysqli("g2ml-rehearsal-db", "root", "", "mwtools_Go2MyLink");
    var_export(g2ml_installCreateAdmin($db, ["username" => "Salem874", "email" => "owner@example.test", "password" => bin2hex(random_bytes(16)), "firstName" => "Practice", "lastName" => "Owner"]));'
    ```

    **Check:** it prints `'ok' => true`.
11. **Practise the move.**

    ```bash
    docker run --rm --network g2ml-rehearsal -v "$PWD":/app:ro -w /app \
      -e G2ML_MOVE_DB_HOST=g2ml-rehearsal-db -e G2ML_MOVE_DB_USER=root -e G2ML_MOVE_DB_PASS= \
      g2ml-php:8.4-test php web/_sql/move_old_data.php \
      --old-db=g2ml_old --new-db=mwtools_Go2MyLink --links-owner=Salem874
    ```

    If the check before moving stops on an old column that looks like an on/off
    or confirmation switch, read what it holds. Only when it is harmless, add
    `--accept-columns=TABLE.COLUMN` (more than one: separate with commas) to the
    command, and note the names for step 28.

    If it stops on "old request data holds password-like words", the old
    history's request data (`logReqData`) has rows with such a word in it. Only
    a number is shown, never a value. The data is copied exactly (D-018); when
    the owner accepts that, add `--accept-request-data` to the command.

    If it stops because an old value is too long for its new column, the new
    database is older than the move expects. The old history holds short codes
    up to 157 characters and request methods up to 16 (#402); a database built
    from today's files keeps them, and an older one needs migration
    `061_activity_log_old_lengths.sql` first. Only the names and the two
    lengths are shown, never a value.

    The old organisation called `[default]` is not left behind: it joins the new
    `[default]`, with its accounts, categories and links (D-138, #403). Its
    administrator comes across as an ordinary user, because running `[default]`
    means running the whole site. Its own short web address becomes an extra
    address of `[default]`, so its old links keep working there. Verification
    section "3f" shows what it brought.

    **Check:** the last table, "5. Overall", reads `PASS`, `PASS (accepted)` or
    `NEEDS YOUR DECISION` (step 37 explains each). Read every list. If the check
    before moving stops, nothing was moved: it names the problem. Report it
    rather than editing the old data by guesswork.
12. **Make the files for the real move.** Use the real name of the old database
    on the host in place of `OLD_NAME`:

    ```bash
    mkdir -p "$HOME/g2ml-move-sql"
    docker run --rm -v "$PWD":/app:ro -v "$HOME/g2ml-move-sql":/out -w /app g2ml-php:8.4-test \
      php web/_sql/move_old_data.php --old-db=OLD_NAME --write-sql=/out
    ls "$HOME/g2ml-move-sql"
    ```

    These files are SQL only and hold no data from the export.
    **Check:** ten files, `01_dry_run.sql` to `10_verify_old_data_move.sql`, and
    `grep -c mwtools_mwlink "$HOME"/g2ml-move-sql/*.sql` shows `0` for each
    (unless that is the old database's real name).
13. **Remove the practice database** when you have finished reading.

    ```bash
    docker rm -f -v g2ml-rehearsal-db
    docker network rm g2ml-rehearsal
    ```

    **Check:** `docker ps -a` no longer lists it.

**Practising way A (the wizard's old-data stage, path B).** Step 11 practises the
check, the move and the result against the real export on one throwaway
database. The wizard runs the same check and move files, unchanged, on its own
copy of the old tables (D-131), so step 11's lists are the ones you will read
there. What step 11 does **not** practise is the wizard itself: the connection to
an old server, the copy, the screens and the encryption choice. Those have been
run only with invented data, on two throwaway database servers started by
`sh scripts/test-two-server.sh` (it needs Docker; see
[the tests' README](../tests/README.md)). There is **no written practice** of
the wizard with the real export yet. If you want one, it needs a local copy of
the site and two database servers; ask for it to be written first.

## 3️⃣ Part 3 — Install

14. **Point the domains** at the new copy, in the panel, with HTTPS on:

    | Domain | Web folder | When |
    | --- | --- | --- |
    | `go2my.link` | `go2mylink/live/Go2My.Link/public_html` | Now |
    | `admin.go2my.link` | `go2mylink/live/Go2My.Link/_admin/public_html` | Now |
    | `g2my.link` | `go2mylink/live/G2My.Link/public_html` | A: now. **B: step 45, not before** |
    | `lnks.page` | `go2mylink/live/Lnks.page/public_html` | A: now. B: step 45 |

    This changes what visitors see at once. Do steps 14 to 26, and for path B
    Part 4, in one sitting.
    **Check:** `https://admin.go2my.link/setup/` shows "Install Go2My.Link" and asks for
    the install code.
15. **Folders PHP must be able to write to:** `go2mylink/live/` (so that the
    wizard can create `_auth_keys/`; the upload never sends that folder) and
    the three folders `Go2My.Link/`, `G2My.Link/` and `Lnks.page/` (it creates
    `.auth/` in each). Using the same server user for uploads and the websites
    normally gives this.
    **Check:** on the screen after the install code, no line is marked
    "Missing" (the list is under "What the server has").
16. Open `https://admin.go2my.link/setup/` on the live address. **Never run the
    install for a test copy** (alpha, beta, rc); the wizard refuses there. Test
    copies are set up by copying files
    ([DEPLOYMENT.md, Step 9](DEPLOYMENT.md#step-9--give-each-copy-its-credentials)).
    The wizard needs no JavaScript and no command line. Every step is a button;
    you can close the page at any time and carry on later.
17. In the file manager, open `go2mylink/live/_auth_keys/.install_token` (the
    first visit to the page writes it) and copy its contents. Only somebody who
    can read the server's files can do this. Paste it into the box.
    **Check:** it is one line of 64 letters and digits, and the next screen is
    "The database" (or "Check the server", listing what to put right).
18. **If your browser session ends** (30 quiet minutes) before the first
    administrator exists, type the same install code again. A build that was
    cut off can be taken over, with a tick, after ten quiet minutes.
19. **Database:** enter the server, port, new database name, **new** user and its
    password, and press "Check and save". The wizard checks the server version
    (MariaDB 10.4 or MySQL 8.0 and newer), the user's rights, the database's
    text rule and that it holds nothing else, then writes
    `live/_auth_keys/auth_creds.php` with two new encryption keys. A file that
    is already there is changed only when you tick "Replace the details"; its
    keys and any lines you added are kept, and a copy of the old file is left
    beside it. The page names that copy; delete it once the site works.
    **Check:** "The database details are right and have been saved on the
    server."
20. **Build:** press "Build the database", then "Continue" until the
    administrator screen appears. Each press does as much as fits in one
    request. If the wizard says a step needs your decision, read what it says
    before choosing. **Check:** then, in phpMyAdmin with the new database
    selected:

    ```sql
    SELECT `TABLE_TYPE`, COUNT(*) FROM `information_schema`.`TABLES`
     WHERE `TABLE_SCHEMA` = DATABASE() GROUP BY `TABLE_TYPE`;
    SELECT `ROUTINE_NAME` FROM `information_schema`.`ROUTINES`
     WHERE `ROUTINE_SCHEMA` = DATABASE();
    SELECT COUNT(*) FROM `tblSubscriptionTiers`;
    SELECT COUNT(*) FROM `tblLanguages`;
    ```

    As at 2026-12-13: 53 base tables and 1 view (more if later changes add
    tables); `sp_generateShortCode` and `sp_lookupShortURL`; 4; 10.
21. **Administrator:** enter a username, a real e-mail address you can read, and
    a password of at least 12 characters twice, then press "Create the
    administrator". This also writes a `.auth/auth_creds.php` in each of the
    three folders.
    **Path B: the username must be `Salem874`**, because the old links with no
    organisation are given to that account (D-028). An old account of yours with
    the same user name or e-mail address is **listed, not moved**. An old
    organisation's links then get another owner or none (step 37).
    **Check:** "The administrator account was made" and a "Finish the
    installation" button.
22. **Finish:** press "Finish the installation". It writes
    `live/_auth_keys/.installed`, which closes the install for good, and removes
    the install code file. If you left before this, sign in on the wizard with
    the account from step 21 and press the button.
    **Check:** "Installation complete", and no notice about `.g2ml-channel` (the
    notice calls it `web/.g2ml-channel`; on the server it is
    `live/.g2ml-channel`).
23. **Keep a private copy** of `live/_auth_keys/auth_creds.php` on your own
    computer, for example in `$HOME/g2ml-private/`. Without its keys, encrypted
    values cannot be read.
    **Check:** the saved file contains `ENCRYPTION_SALT`.
24. **Nothing to delete.** The old `install/` folder is no longer part of the
    code, and an upload that deletes old files removes a copy left on the server
    by an earlier upload.
    **Check:** `https://go2my.link/install/` shows "not found" or a refusal.
25. **Check the site.** Open `https://go2my.link/`; sign in at
    `https://go2my.link/login` with the account from step 21; then open
    `https://admin.go2my.link/`. The wizard does not ask the first
    administrator to accept the Terms, so the dashboard first shows "Accept the
    Terms to carry on" (D-095, #365): tick both boxes and press the button. Path
    B: make no short links yet.
    **Check:** the home page loads and, after accepting, the dashboard opens. Opening
    `https://go2my.link/_functions/security.php` shows a refusal or "not found"
    page, never code. This shows no row marked `error`, `critical` or
    `exception` that you cannot explain:

    ```sql
    SELECT `createdAt`, `errorSeverity`, `errorTitle` FROM `tblErrorLog`
     ORDER BY `createdAt` DESC LIMIT 10;
    ```

26. **Back up the new database**, signed in as the new user (phpMyAdmin Export,
    "Custom", with the stored procedures option ticked, and without the options
    that add "create database" or "use" lines). Keep the file on your own
    computer, with the date in its name. Then, using your file's name:

    ```bash
    grep -nE '^(CREATE DATABASE|USE |DROP TABLE)' "$HOME/g2ml-private/new-backup.sql"
    ```

    **Check:** the file is not empty and mentions `tblUsers`. Path B, this first
    backup: it does not mention `tblLegacyImportMap` (it was taken before the
    move). The command shows no `CREATE DATABASE` or `USE` line; if it does,
    export again without them, because such a file chooses its own database. A
    `DROP TABLE` line means that importing the file deletes tables of those
    names, in whichever database is selected.

### 🚫 Migrations: what a new installation does not need

The schema and seed files already contain what the migrations add. **Run none of
them after a fresh import**, except `052` in step 50.

- `009`, `010` and `019` **stop with an error** on a new database ("Duplicate
  column name" or "Duplicate key name"). That includes `019`.
- `016` and the other catch-up files are not needed.
- `000`–`004` and `006`–`008` are the old data move (Part 4).
- Catch-up migrations are only for a database built from **older** files:
  [DEPLOYMENT.md → Database Setup](DEPLOYMENT.md#️-database-setup).

## 4️⃣ Part 4 — Move the old data (path B only)

There are two ways. Use **one** of them.

- **A. In the setup wizard** (below). No SQL to paste. The wizard reads the old
  database over the network, so it may be on another server.
- **B. By hand in phpMyAdmin** (steps 27 onwards). The old database must be on
  the same database host as the new one.

Neither has been run on the real host or with the real old data yet. **Do the
practice run (Part 2) first.** Way A has been tested only with **invented** data
on two throwaway database servers (see "What was tested, and what was not"), and
not in a browser.

### 🧙 A. The old data stage of the setup wizard

After step 21 the wizard shows "Old data from the old service" above "Finish the
installation". Open "Bring the old data across". You may also leave it, finish the
installation, and come back later: sign in at `https://admin.go2my.link/setup/`
as a global administrator (D-134). It is not offered on a test copy.

**Get ready in the hosting panel first:**

- a **new, empty temporary database** on the new database's server, which the new
  database user can use in full (it creates, fills and empties tables there). It
  holds a copy of the old records, which are personal data, until you finish;
- a user on the **old** database that may **only read** it (`SELECT`), with a new
  password;
- permission for the new web server to connect to the old database server. The
  old server needs an IPv4 address.

**Then, on the screen:**

1. Enter the old server, port, database, user, password and the temporary
   database's name. Leave encryption at the checked choice if you can; the other
   two need a tick. Press "Test and check (changes nothing)". Nothing is changed. Read what was
   found. If old columns are listed for you to accept, tick each one you have
   read and agree to leave behind.
2. Press "Copy the old records", then "Continue" until the copy is complete. Each
   press does as many pieces of work as fit in about ten seconds (the history
   goes about 10,000 rows at a time, so about 621,000 rows is at least 63 pieces;
   how many presses that takes on the host is not known). The pages do not reload by
   themselves. You can close the browser and carry on later. If the temporary
   database still holds a copy from an earlier run, the page says so, and the
   copy starts again from nothing only once you tick the box that allows it.
3. Press "Run the check before moving" and read every table. If it stops, put the
   old data right, then press "Bring newer records".
4. Choose who owns old links that belong to no organisation, or to an
   organisation with no administrator: **`Salem874`** (D-028, D-140). Links of
   an organisation with an administrator go to that administrator. Press "Move the records into the site", then "Continue" until done.
5. Press "Check the result", then "Continue checking" until the result shows.
   The check is the same file as step 37, run in short parts: each press checks
   as much as fits in about ten seconds and keeps what it found in the temporary
   database, so a request the host stops loses at most one part. If the copy or
   the moved records change while it runs, it starts again from the beginning by
   itself, so a result never mixes two states of the data. The result, every
   list and ten moved links then stay on the page (read again each time it is
   opened) until you finish. Read them; tick what you accept and press "Accept
   what is ticked". The overall result must be `PASS` or `PASS (accepted)`.
   "Check the result again" starts from the beginning, and anything accepted
   must then be accepted again. Finishing deletes the lists with the temporary
   database: save the page first if you want to keep them.
6. Use "Bring newer records" (then the check, the move and the result again) just
   before and just after `g2my.link` switches (steps 45 to 47). In way A this
   button takes the place of running the move files again in step 47.
7. Press "Finish the old-data import". It empties the temporary database and forgets the old
   connection details. Then delete the temporary database and the old read-only
   user in the panel.

**Things to know.** You must have typed your wizard password within the last 15
minutes of work (the page asks again), and 8 hours at most. The old password is
kept only encrypted, with the key in your browser, and only for an hour after you
typed it; if you use another browser, or the hour has passed, type it again.

**Holding the site closed (maintenance mode).** During an install the build screen
has a box, ticked, that closes the main site and dashboard to sign-ups and new
links from the database build on. **Untick it if you are bringing no old data.**
The old data screen has the same box (only while installing: a finished, locked
site is never closed from the wizard). The site reopens when the moved data first
reads `PASS` or `PASS (accepted)`, when you finish or discard the import, or when
you finish the installation without having started the import. It has no time
limit: if you finish the installation part way through the import it stays closed
until the check passes. To open it sooner, press "Open the site to visitors now"
at the top of the wizard. Short links and `lnks.page` are never closed. Run the
move straight after installing all the same.

### 📋 B. By hand in phpMyAdmin

Do this immediately after step 26. The move reads the old database where it is
on the host (D-105) and changes nothing in it. Nothing is ever merged into, or
written over, a row the new site already has. While a file reads the old tables,
the old short links may pause for a few seconds (not measured).

27. **Get ready.** Sign in to phpMyAdmin as the new user and select the **new**
    database. You will run the ten files from step 12 in number order. For each:
    open the SQL tab, paste the **whole** file, press Go, then run the check
    shown. Never run part of a file, and never two files at once. Keep the
    results of each (copy them into a document on your computer).

    > 🛑 **Stop rule.** Stop at the first red error message, time-out, or check
    > that does not match (step 37 explains the one `FAIL` with a known cure).
    > Run no later file. **Do not go on to step 45 (`g2my.link`).** Copy the
    > message. A file that stopped changed nothing, and the files before it stay
    > done: **fix the cause and run that file again.** Every file is safe to run
    > again.
    >
    > **After a time-out**, the database may still be working. Wait a few
    > minutes, run that step's check, and paste the file again only if the check
    > shows it did not finish.
    >
    > Restoring a backup is **not** the normal answer, and is ruled out once
    > `g2my.link` has switched. Read
    > [Starting the move again](#-starting-the-move-again) before even
    > considering it.

    **Check:** this shows the new database's name and the number of old links:

    ```sql
    SELECT DATABASE() AS `selected`, (SELECT COUNT(*) FROM `OLD_NAME`.`tblShortURLs`) AS `oldLinks`;
    ```
28. **`01_dry_run.sql`** changes nothing.
    **Check:** no error, and the last table reads `=== DRY RUN PASSED ===`. A
    problem appears as an error naming a table `STOP: …`; the tables above it
    say why. (A column that looks like an on/off switch is explained in
    [MIGRATION_PLAN.md](MIGRATION_PLAN.md#-what-only-the-real-export-can-confirm);
    after reading it, put
    `SET @g2ml_dry_accept_columns = 'TABLE.COLUMN';` above the contents of
    `01_dry_run.sql` and run them together; more than one name goes in the same
    quotes, separated by commas. It does the same as the practice run's
    `--accept-columns` (step 11).)
29. **`02_000_prepare_old_data_move.sql`**.
    **Check:** this lists two tables:

    ```sql
    SHOW TABLES LIKE 'tblLegacyImport%';
    ```

30. **`03_001_migrate_organisations.sql`**.
    **Check** (the same shape is used below): `oldRows` equals `brought` plus
    `leftBehind`. The old `[default]` organisation counts as `brought`: it joins
    the new `[default]` rather than becoming a new organisation (D-138).

    ```sql
    SELECT (SELECT COUNT(*) FROM `OLD_NAME`.`tblCustomerOrg`) AS `oldRows`,
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomerOrg') AS `brought`,
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCustomerOrg') AS `leftBehind`;
    ```

31. **`04_002_migrate_users.sql`**.
    **Check:** `oldRows` equals `brought` plus `leftBehind`.

    ```sql
    SELECT (SELECT COUNT(*) FROM `OLD_NAME`.`tblCustomers`) AS `oldRows`,
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomers') AS `brought`,
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCustomers') AS `leftBehind`;
    ```

32. **`05_003_migrate_categories.sql`**.
    **Check:** `oldRows` equals `brought` plus `leftBehind`.

    ```sql
    SELECT (SELECT COUNT(*) FROM `OLD_NAME`.`tblCategories`) AS `oldRows`,
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCategories') AS `brought`,
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCategories') AS `leftBehind`;
    ```

33. **`06_004_migrate_shorturls.sql`**. Add this as the **first line**, above the
    file's contents, and run them together (D-028):

    ```sql
    SET @g2ml_move_links_owner = 'Salem874';
    ```

    **Check:** `oldRows` equals `brought` plus `leftBehind`, and
    `noOwnerNoOrg` is `0`. If it is not `0`, the first line was left out: run the
    file again with it.

    ```sql
    SELECT (SELECT COUNT(*) FROM `OLD_NAME`.`tblShortURLs`) AS `oldRows`,
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblShortURLs') AS `brought`,
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblShortURLs') AS `leftBehind`,
           (SELECT COUNT(*) FROM `tblShortURLs`
             WHERE `createdVia` = 'import' AND `orgHandle` = '[default]' AND `createdByUserUID` IS NULL) AS `noOwnerNoOrg`;
    ```

34. **`07_006_migrate_settings.sql`**.
    **Check:** on both lines, `oldRows` equals `brought` plus `leftBehind`.

    ```sql
    SELECT 'definitions' AS `what`,
           (SELECT COUNT(*) FROM `OLD_NAME`.`tblSettingsDictionary`) AS `oldRows`,
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblSettingsDictionary') AS `brought`,
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblSettingsDictionary') AS `leftBehind`
    UNION ALL
    SELECT 'values',
           (SELECT COUNT(*) FROM `OLD_NAME`.`tblSettings`),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblSettings'),
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblSettings');
    ```

35. **`08_008_migrate_account_types.sql`**.
    **Check:** `withoutType` is `0`.

    ```sql
    SELECT COUNT(*) AS `withoutType` FROM `tblLegacyImportMap` AS `m`
     WHERE `m`.`legacyTable` = 'tblCustomers'
       AND NOT EXISTS (SELECT 1 FROM `tblUserAccountTypes` AS `a` WHERE `a`.`userUID` = `m`.`newKey`);
    ```

36. **`09_007_migrate_activity_log.sql`**, **again and again**: each run copies up
    to 10,000 history rows (about 63 runs for about 621,000, and growing).
    **Check:** the file's own report shows `rowsLeft`; stop repeating at `0`.
    Then `oldRows` equals `copied`. (While the old service is still answering,
    it adds rows, so a few more may appear; run the file once more.) If a run
    copies nothing but `rowsLeft` is above `0`, stop.

    ```sql
    SELECT (SELECT COUNT(*) FROM `OLD_NAME`.`tblActivityLog`) AS `oldRows`,
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog') AS `copied`;
    ```

37. **`10_verify_old_data_move.sql`** changes nothing. It prints many tables.
    **Check:** the last one, "5. Overall":

    | Result | What to do |
    | --- | --- |
    | `PASS` or `PASS (accepted)` | Go on, after reading the lists |
    | `NEEDS YOUR DECISION` | Everything is accounted for; some old links will not work or have no owner (sections 2 and 3), or history needs a look (section 4). Decide each |
    | `FAIL` | **Stop.** Do not switch `g2my.link`. See the one known cure below |

    **A `FAIL` only because the old service added rows since you ran the files**
    looks like this, all together:

    - in "1. Counts", the only line with a number above `0` under `neither` is
      "Short links" (or none is);
    - in "4. Activity history", `different` is `0`, `goneForNoKnownReason` is
      what it was before, and either `notCopied` is `0` or `status` reads
      `FAIL: not all copied yet (run step 007 again)`;
    - at least one of "Short links" `neither` or `notCopied` is above `0`.

    Cure it by running `06_004_…` again (with its first line, step 33), then
    `09_007_…` until `rowsLeft` is `0` (step 36), then this file. If instead
    "neither" is above `0` for another kind of row, run files `03` to `09` again
    in order (each with its first line where its step has one, such as step 33
    for file `06`), then this file. Any other `FAIL`, or the same one again after
    those re-runs, is a real stop.

    phpMyAdmin usually shows only **25 rows** of a result. Choose "Show all" (or
    raise the number of rows) before you read or copy any list here and in steps
    38 and 39.

    Read every list in sections 2, 3 and 4, even after a PASS. To accept only
    what you have actually decided, put one or both of these above the file and
    run it again:

    ```sql
    SET @g2ml_verify_accept_links = 1;
    SET @g2ml_verify_accept_history = 1;
    ```

    If phpMyAdmin shows only the last table, step 38 gives the most urgent lists;
    do not accept lists you could not see.
38. **Read what was already taken**, including anything the public took since
    step 14:

    ```sql
    SELECT `o`.`urlID` AS `oldCode`, `o`.`urlOrgID` AS `oldOrganisation`, `o`.`urlLong` AS `oldDestination`, `s`.`reason`
      FROM `tblLegacyImportSkipped` AS `s`
     INNER JOIN `OLD_NAME`.`tblShortURLs` AS `o` ON CONVERT(`o`.`urlUID` USING utf8mb4) = `s`.`legacyKey`
     WHERE `s`.`legacyTable` = 'tblShortURLs';

    SELECT `o`.`custUsername`, `o`.`custContactEmail`, `s`.`reason`, `s`.`detail`
      FROM `tblLegacyImportSkipped` AS `s`
     INNER JOIN `OLD_NAME`.`tblCustomers` AS `o`
        ON SHA2(CONVERT(IFNULL(`o`.`custUsername`, '') USING utf8mb4), 256) = `s`.`legacyKey`
     WHERE `s`.`legacyTable` = 'tblCustomers';
    ```

    Also read section "3c. Links left off g2my.link" of step 37: those links will
    not open there. `code-taken`, `username-taken`, `email-taken`,
    `handle-taken` and `domain-taken` mean the new site already holds it
    ([all reasons](MIGRATION_PLAN.md#-what-is-left-behind-and-listed-instead)).
    Your own old account appears here as `username-taken` or `email-taken`; that
    is intended.
    **Check:** you have an answer for every row.
39. **Spot-check the data.**

    ```sql
    SELECT `shortCode`, `orgHandle`, `destinationURL`, `createdByUserUID`
      FROM `tblShortURLs` WHERE `createdVia` = 'import' ORDER BY RAND() LIMIT 10;
    ```

    **Check:** the ten match the old service.

What the move does and who ends up owning each link:
[MIGRATION_PLAN.md → Phase D](MIGRATION_PLAN.md#phase-d-the-old-data-move-317).
If you ever have command-line PHP with access to both databases, one command
does steps 28 to 37 instead
([One command](MIGRATION_PLAN.md#️-one-command)).

### 🌐 Old database on another server (command-line copy, back-up route 2)

Use this only when the old database is on a different server from the new one
and the wizard cannot be used. Run it on your own computer, not on the host, with
the new database accepting connections from your computer. It copies the old
tables into a temporary database on the new server, then runs the move on that copy.

1. Make a temporary database on the new server (for example `TEMP_NAME`), with the same user.
2. On the old server, make a read-only user for the copy and note its name.
3. Run the copy, and type the old password when asked (or set `G2ML_OLD_PASSWORD`):

   ```bash
   php web/_sql/move_old_data.php --copy-from-old --old-host=OLD_HOST --old-user=READER \
     --old-db=OLD_NAME --temp-db=TEMP_NAME --new-db=NEW_NAME --then-move
   ```

4. When it says 0, the move and the check have run on the copy. When you have
   finished, empty the temporary copy with `--finish` (same options, no `--then-move`),
   and delete the temporary database and the old read-only user in the hosting panel.

**Who may run it (owner decisions D-134 and D-135).** The copy, the move and `--finish`
run only (a) on a first install: `web/_auth_keys/.installed` is not there, and the site's users
table holds only global administrators and accounts the import itself brought in, or (b) for a
global administrator on a site in use. For (b) the program needs their user name and password: set
`G2ML_ADMIN_USER` and `G2ML_ADMIN_PASSWORD` for the run, or leave them out and it asks (the password
with the typing hidden). A password is never accepted on the command line. The connection must be on
the `--new-db` database. If the answer is "no", it changes nothing and stops with exit code 4. The
read-only `--step=check` and `--step=verify` stay open to anyone with database access. This check is a
second line of defence: anyone who can run the program already holds the database credentials, and it
does not replace the wizard's own sign-in.

Before the copy starts, the program also measures the longest old value in each
column the move fills and compares it with the new column's size, reading only.
If one would not fit, it names the columns and the two lengths and copies
nothing (#402), so you find out in seconds rather than after the long copy.

The old password is never put on the command line. The program stops with
exit code 3 and tells you which old column needs `--accept-columns=TABLE.COLUMN`
if it is harmless. Full options are in [MIGRATION_PLAN.md](MIGRATION_PLAN.md), Phase D.
The connection to the new server is encrypted, and the certificate is checked
by default when the new server is remote. On your own computer (`localhost`) the
default is no encryption, because nothing leaves the computer. A plain connection
to a remote server needs `--new-encryption=none` typed by name, and prints a warning.

**The command-line entry has not yet been run end to end over two real servers.**
The two-server tests (work item L6, `scripts/test-two-server.sh`) exist, but this
entry is tested only for its refusals and option checks so far.

### 🔁 Starting the move again

> 🛑 **This wipes data.** Restoring a backup removes everything written to the new
> database after that backup, including accounts and links the public made.
> - **At step 45 or 47, or whenever `g2my.link` has switched: do not restore.**
>   Fix the cause and run the failed file again.
> - If a restore after a switch cannot be avoided, first **put `g2my.link` back**
>   (its old web folder, PHP version and settings, noted in step 45), so that it
>   is no longer switched. This is possible **only before step 49**. Accept that what was made on the new site
>   since the backup is lost.
> - Before the switch, restore only when running the failed file again cannot
>   put things right.

Do all of this **signed in as the new user**. Restore the **new** database from
the backup you chose. Importing it over the top is **not enough**: tables that are
not in the backup stay, and with `tblLegacyImportMap` left behind the next run
believes rows were already brought across and leaves them out. Do one of:

- Restore into a **new, empty** database (check its collation and the new user's
  rights, then change `DB_NAME` in `live/_auth_keys/auth_creds.php`); or
- in the new database, **drop every table and the view, including
  `tblLegacyImportMap` and `tblLegacyImportSkipped`** (when dropping in
  phpMyAdmin, untick "Enable foreign key checks"), drop the two stored
  procedures, then import the backup:

  ```sql
  DROP PROCEDURE IF EXISTS `sp_generateShortCode`;
  DROP PROCEDURE IF EXISTS `sp_lookupShortURL`;
  ```

Check which database is selected before dropping or importing anything: the old
database has tables with the same names. Check the backup file for the lines in
step 26.

**Check:** the routines query in step 20 lists both procedures (if one is
missing, import its file from `web/_sql/procedures/`, without its `USE` line;
see "Importing by hand"). After restoring the first backup, from before the move,
`SHOW TABLES LIKE 'tblLegacyImport%';` returns nothing.

## 5️⃣ Part 5 — Settings

Apart from timed jobs, there is **no screen for site settings** in this version.
The ones below are rows in `tblSettings`, changed in phpMyAdmin with the new
database selected.

40. **E-mail addresses**, only if the defaults are wrong.

    ```sql
    SELECT `settingID`, `settingValue` FROM `tblSettings`
     WHERE `settingID` IN ('email.from_address', 'email.from_name', 'email.reply_to', 'site.contact_email');
    -- To change one:
    UPDATE `tblSettings` SET `settingValue` = 'noreply@go2my.link'
     WHERE `settingID` = 'email.from_address' AND `settingScope` IN ('Default', 'System');
    ```

    **Check:** use `https://go2my.link/forgot-password` with the administrator's
    address; the message arrives.
41. **CAPTCHA** (bot protection). Sign in as the global administrator and open
    `https://admin.go2my.link/staff/captcha` (menu: Staff: anti-robot check).
    Enter **both** the site key and the secret key of a service, Cloudflare
    Turnstile or Google reCAPTCHA, and save. If you save keys for both, choose
    which one to use on the same page. With all keys empty the forms work with
    **no** bot protection; with only one key of a pair (and no other complete
    pair), every form that uses the check refuses; it also refuses while the
    service cannot be reached. The key constants in `auth_creds.php` are not
    read. The page cannot test a key. If a wrong key stops you signing in, see
    [DEPLOYMENT.md](DEPLOYMENT.md), "If a wrong key stops you signing in".
    **Check:** straight afterwards, send a message from the contact form in a
    private window.
42. **Behind a reverse proxy only** (not Dreamhost's default): define
    `TRUSTED_PROXIES` in `auth_creds.php`, a comma-separated list of the proxy's
    addresses. Otherwise forwarded address headers are ignored, so they cannot
    be forged.
    **Check:** nothing to do if there is no proxy.
43. **Sessions:** sign in, leave the dashboard idle for over an hour, open another
    page.
    **Check:** still signed in, and no `session storage` warning in the server's
    error log ([DEPLOYMENT.md → Session Storage](DEPLOYMENT.md#️-session-storage)).
44. **Optional:** country statistics need a MaxMind key
    ([checklist](../PRE_LAUNCH_CHECKLIST.md) A5). Leave every `billing.*` switch
    at `0`.
    **Check:** this shows `0` on every row:

    ```sql
    SELECT `settingID`, `settingValue` FROM `tblSettings` WHERE `settingID` LIKE 'billing.%enabled';
    ```

## 6️⃣ Part 6 — Switch g2my.link and open

45. **Path B: only when step 37 reads `PASS` or `PASS (accepted)`.** Take a fresh
    backup of the new database (step 26's method). Run Part 4's files once more
    (steps 28 to 39); if one fails, fix the cause and run it again, **do not
    restore**, and do not switch until it passes. Then **write down
    `g2my.link`'s old web folder, old PHP version and every other setting you are
    about to change** (certificate, DNS, redirects), so that all can be put back.
    Then at once point `g2my.link` at `go2mylink/live/G2My.Link/public_html`,
    with PHP 8.4 or 8.5 and a working certificate, and `lnks.page` at its folder.
    **Path A:** do this only if not done in step 14.
    DNS and timing: [MIGRATION_PLAN.md → DNS Cutover](MIGRATION_PLAN.md#4️⃣-dns-cutover-plan).
    **Check:** `https://g2my.link/` followed by a made-up code shows "Link Not
    Found"; `https://lnks.page/` loads.
46. **Test links.** Create one on the home page and open it. Path B: open ten old
    links from step 39.
    **Check:** each goes to the right place and its click count rises.
47. **Path B: run the move one last time** (steps 28 to 39), straight away, to
    pick up what the old service recorded before the switch. Take a fresh backup
    first (step 26's method). **Do not restore any backup now:** if a file fails,
    fix the cause and run that file again. Old rows that
    changed are listed, not copied. A link made on the new site in the meantime
    can hold an old code (step 38).
    **Check:** `PASS` or `PASS (accepted)`, and step 38's lists read again.
48. **Path B: tell moved users to use "Forgot password".** Old passwords do not
    work (they were stored as plain text). Moved e-mail addresses count as
    confirmed (D-034). After signing in they are asked to accept the Terms and
    confirm they are 16 or over (D-095, #365); until they tick both boxes they
    can reach only that page, their profile (to correct their details or
    change their password), their data download, account deletion and signing
    out, and their API keys are paused. Their short links keep working.
    **Check:** one moved account you control can set a password and sign in,
    is shown the "Accept the Terms to carry on" page, and reaches the dashboard
    after ticking both boxes.

## 7️⃣ Part 7 — Retire the old user, then switch on the rest

49. **Path B: straight after step 47 has passed,** and you are sure you will not
    go back:
    - delete the old service's database user, or change its password (D-015,
      #93), and only now remove `public_html_legacy` and any other old file that
      holds that password from the server;
    - remove the **new** user's access to the old database (the panel). **The new
      user stays: the site runs on it.**
    - **Way A (the wizard):** also delete the **temporary database** in the panel
      (the wizard emptied it at "Finish the old-data import"), delete the old
      server's read-only user, and take the new server off the old server's list
      of allowed connections.

    Keep the old database for at least 30 days. The move cannot be run again
    without that read access, and pointing `g2my.link` back at the old service no
    longer works.
    **Check:** the old user can no longer sign in to phpMyAdmin with its old
    password; signed in as the new user, `SHOW GRANTS FOR CURRENT_USER();` shows
    no line for the old database; the new site still works.
50. **Clean-up of old records** (starts off, D-064). Only now, and for path B
    **only after you have confirmed the old data moved correctly**. What it
    removes cannot be brought back; read
    [DEPLOYMENT.md → Migration 052](DEPLOYMENT.md#-migration-052--switch-the-clean-up-on-a-launch-step-253).
    The file starts with the line ``USE `mwtools_Go2MyLink`;``. Make a copy
    without it, then paste the copy into phpMyAdmin with the new database
    selected:

    ```bash
    sed '/^USE `mwtools_Go2MyLink`;/d' web/_sql/migrations/052_retention_on_at_launch.sql > "$HOME/g2ml-052.sql"
    ```

    **Check:** the file ends by showing `retention.enforcement_enabled` as `1`
    and, unless somebody chose otherwise, both activity periods as `0`.
51. **Timed jobs** (account erasure and clean-up): follow
    [DEPLOYMENT.md → Scheduled Jobs](DEPLOYMENT.md#-scheduled-jobs-gdpr-deletion--retention)
    on the staff page `https://admin.go2my.link/staff/timed-jobs`.
    **Check:** the page lists a successful run.
52. Finish the [pre-launch checklist](../PRE_LAUNCH_CHECKLIST.md) and the
    [launch checklist](MIGRATION_PLAN.md#7️⃣-launch-checklist).
    **Check:** every row that applies is ticked. Rows written for upgrading an
    **existing** database do not apply to one installed today.

## 🔄 After the install: later updates

New versions of the program files arrive by the GitHub upload (the normal route)
or, if you switch it on for a copy, the dashboard's install button. Either way
the database steps that come with a new version wait for a global administrator
in the setup wizard. How it works, what each part protects against, how to make
the signing key and how to go back: [UPDATES.md](UPDATES.md). The install needs
none of it.

## 🧯 If something goes wrong

🔑 **Nobody can sign in as administrator?** See "Locked out: emergency access" in [DEPLOYMENT.md](DEPLOYMENT.md). After installing, add a second global administrator (same file).

- **The setup wizard stopped:** read what the page says, put that right, and
  press the button again. To start completely again, use a new empty database
  (tick "Replace the details" when you type them).
- **The wizard offers only a recovery code on a new site:** the
  `auth_creds.php` on the server is wrong. Keep a copy of it, correct the
  database details in it, then reload. **Never delete it:** it holds the only
  copy of the keys that unlock the site's encrypted data, and once the
  administrator exists the site cannot be recovered without them.
- **The wizard no longer offers to install:** it is closed by
  `live/_auth_keys/.installed`, or an administrator already exists. That is
  intended.
- **Data move:** follow the stop rule (step 27): fix the cause and run the file
  again. [Starting the move again](#-starting-the-move-again) says when a
  restore is allowed at all.
- **After `g2my.link` moved:** put its web folder, PHP version and settings back
  ([rollback](MIGRATION_PLAN.md#5️⃣-rollback-procedure)). Only possible before
  step 49.

## ✋ Importing by hand (practice databases only)

For a practice or throwaway database only. Check the collation (step 3) first: nothing
on this path checks it. Every schema, procedure and seed file starts with the
line ``USE `mwtools_Go2MyLink`;``. **Do not edit the repository's files by hand**
(there are about a hundred). Make one combined copy without that line, leaving
out `000_create_database.sql`:

```bash
for folder in schema procedures seeds; do
  for file in web/_sql/$folder/*.sql; do
    if [ "$(basename "$file")" != "000_create_database.sql" ]; then
      sed '/^USE `mwtools_Go2MyLink`;/d' "$file"
      echo
    fi
  done
done > "$HOME/g2ml-import.sql"
grep -c '^USE ' "$HOME/g2ml-import.sql"
```

The last command must print `0`. Signed in as the new user, with the **new**
database selected, import the
file in phpMyAdmin (whether the panel accepts a file of that size has not been
checked).
**Check:** the queries under step 20.

This makes **no administrator, no credentials files and no record of the
installation**, and the setup wizard **refuses** such a database, because it
cannot tell whether the import was complete. To install the live site, empty the
database and use the wizard (steps 14 to 24). There is no supported way to set
up a live site without it.

## 🧪 What was tested, and what was not

The setup wizard (2026-12-13, #383): a whole first installation through the page,
one step per request, is part of the database tests, against throwaway MySQL 8.4
and MariaDB 11.4 databases. It has **not** been run on the real host or looked at
in a browser.

The wizard's old data stage (2026-12-13, #389): a whole installation and import
through the page, one piece of work per request, from a separate old MySQL 8.4
server to a new one, with **invented** data (about 30,000 history rows), including
a killed request, a closed browser, "Bring newer records", the refusals, finish,
and starting it again on the finished site. That run used MySQL 8.4 on both sides
only; it has not been run through the page with MariaDB, the real old data, the
real host, or a browser.

Updating (the install button, signed releases): see "What was tested, and what was
not" in [UPDATES.md](UPDATES.md). None of it has run on the real host.

The list below is the earlier run of **the old installer, which has since been
removed**.

Run on 2026-11-30 against a throwaway MariaDB 11.4 database, with PHP 8.4 and
**made-up old data** (`tests/fixtures/legacy_mwlink_fixture.sql`), using the
`mariadb` program wherever this page says phpMyAdmin:

- the installer's wizard, driven over HTTP on a local PHP server with the files
  arranged as `live/`, including a stop for the missing `CREATE VIEW` right and a
  successful re-run;
- the combined file for importing by hand, as a user with step 2's rights;
- every catch-up migration against a new database;
- step 12's command, then Part 4's ten files in order with each step's check and
  the step 38 and 39 queries, with read-only access to the old database;
- the move by command, a second run, and moved links redirecting;
- restoring a backup: over the top (the record tables stayed), after dropping
  everything, and into an empty database (both clean, procedures present). The
  backup was made by `mariadb-dump`, not phpMyAdmin;
- the practice run's import, load, administrator and move commands (steps 8 to
  11), using an already running container and its network. The commands that
  build the image, create the network, start and remove the container were not
  run as written;
- step 37's one cure: a made-up old link and three history rows added after the
  move gave exactly that `FAIL`, and files 06 and 09 then cleared it;
- `SHOW GRANTS FOR CURRENT_USER();` before and after removing the old database
  access, and the restore's two `DROP PROCEDURE` lines;
- the queries of steps 20, 25, 40 and 44, and step 50's file. The staff page
  that step 41 now uses was added afterwards and has not been tried in a browser.

**Not tested:** phpMyAdmin at all (whether it shows every result table, runs
these files without timing out, or accepts the combined file); anything on
Dreamhost, GitHub or a real domain; Apache and the `.htaccess` rules; HTTPS;
MySQL for these steps; sending e-mail; a real CAPTCHA provider; a browser; the
real old database.
