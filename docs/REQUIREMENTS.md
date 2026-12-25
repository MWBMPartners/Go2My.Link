# 🧰 Requirements and prerequisites

What must be true, or in place, before Go2My.Link can be built, installed and run. The steps are
in [INSTALL.md](INSTALL.md) (installing) and [DEPLOYMENT.md](DEPLOYMENT.md) (server and upload);
this page lists what they need. The goals are in [GOALS.md](GOALS.md).

## 🏗️ To build it

There is **no build step**. The files under `web/` run as they are. No Composer or npm is needed;
the outside libraries are copied into `web/_libraries/`.

## 💻 To work on it

| Need | Detail |
|---|---|
| Git | Work goes to a working branch and reaches `alpha` by pull request. The flow is `alpha` → `beta` → `release-candidate` → `main` |
| PHP 8.4 or newer | 8.4 is the minimum. `php tests/run.php` runs the unit tests with no database. Two of them look up public host names, so they need working DNS (name look-up) |
| Docker | For the full checks: `sh .claude/programme/run-tests.sh all` runs the strict syntax check, unit and database tests on PHP 8.4, 8.5 and 8.6, against MySQL 8.4 and MariaDB 11.4. Settings are in [tests/README.md](../tests/README.md). The test images **need the PHP `zip` extension** (a release is a zip file): `tests/docker/Dockerfile` now adds it, but images built before that were made without it and must be rebuilt, or the update tests (unpacking, swapping, the Updates screen) **skip** instead of running. A second set of tests needs two database servers: `sh scripts/test-two-server.sh` |
| PHP `sodium` and `zip` on your own computer | Needed to make a release key or a release (`scripts/release-keygen.php`, `scripts/build-release.sh`). Never run those on the host |
| Node (optional) | One check of a browser script runs only where `node` is installed, and says it was skipped elsewhere |
| Assistant notes | After editing `CLAUDE.md` or `.claude/`, run `sh scripts/sync-ai-context.sh` |
| Local settings | `web/_auth_keys/auth_creds.php`, copied from `auth_creds.example.php` and never committed. Local copy marking is explained in [DEPLOYMENT.md](DEPLOYMENT.md), "How the software knows which copy it is" |

The working rules for people and AI tools are in `.llm-rules/` and
[.claude/memory/working-rules.md](../.claude/memory/working-rules.md).

## 🖥️ To install and run it

### The web host

| Need | Detail |
|---|---|
| Host | Written for Dreamhost shared hosting: **no command line on the host**, no Composer, no background programs ([D-103](decisions/D-103-no-command-line-on-the-host.md)) |
| Web server | Apache that obeys `.htaccess` files, with address rewriting (`mod_rewrite`) |
| PHP | 8.4 or newer. Tested on 8.4, 8.5 and 8.6. Whether Dreamhost offers 8.6 is not confirmed |
| PHP features the setup wizard checks | `mysqli`, `openssl`, `mbstring`, `dom`, `json`, `zlib`, Argon2id password hashing, and web requests from PHP (`curl` or `allow_url_fopen`, used to check the anti-robot answer) |
| Advised, not required | `sodium` and `zip` (only for the update button: `sodium` checks release signatures, `zip` unpacks the release; without them the GitHub upload still works). The setup wizard lists both as advice, not as a failure |
| Database server and rights | MariaDB 10.4 or MySQL 8.0 and newer; `SELECT`, `INSERT`, `UPDATE`, `DELETE`, `CREATE`, `ALTER`, `DROP`, `INDEX`, `REFERENCES`, `CREATE VIEW`, `CREATE ROUTINE`, `ALTER ROUTINE`, `EXECUTE`. The wizard reads them with `SHOW GRANTS`, so rights given only through a database role are reported as missing |
| Domains and HTTPS | `go2my.link`, `admin.go2my.link`, `g2my.link`, `lnks.page`, each with a certificate. Test addresses are optional |
| Folder | One folder used only by this service, holding one full copy per branch ([D-007](decisions/D-007-deploy-separate-folder.md), [D-019](decisions/D-019-test-sites-own-copy.md)). Program folders other than each `public_html` stay outside the web |
| Writable by the site | Session, upload and log folders inside each copy; see [DEPLOYMENT.md](DEPLOYMENT.md), "Folder Layout on the Server" and "Session Storage" |

### The database

| Need | Detail |
|---|---|
| Server | MariaDB or MySQL 8.0 or newer. Tests use MariaDB 11.4 and MySQL 8.4; the live host runs MariaDB. Older MariaDB versions are not tested |
| Text rule (collation) | The database **must** be `utf8mb4_unicode_ci`, or links cannot be made |
| User | A new database user with a new password, never the old service's ([D-015](decisions/D-015-old-database-password.md)). The rights it needs are listed in [INSTALL.md](INSTALL.md), Part 1 |
| Contents | Imported by the setup wizard (`admin.go2my.link/setup/`): `web/_sql/schema/`, `web/_sql/procedures/` and `web/_sql/seeds/`. An existing database also needs migrations; see [DEPLOYMENT.md](DEPLOYMENT.md) and [the checklist](../PRE_LAUNCH_CHECKLIST.md) |
| One database | All three sites, and the test sites, share it ([D-029](decisions/D-029-test-sites-shared-database.md)) |

### Moving the old MWlink data

There are two ways ([INSTALL.md](INSTALL.md), Part 4), and each has its own needs:

| Way | Needs |
|---|---|
| **A. The setup wizard** ([D-128](decisions/D-128-wizard-does-the-old-data-move.md), [D-131](decisions/D-131-wizard-reads-old-database-live.md)) | The old database may be on **another server**. You make an empty **temporary database** on the new server that the new database user can use in full, and a user on the old server that may **only read** the old database, and you allow the new web server to connect to the old one (the old server needs an IPv4 address). The wizard copies the old tables into the temporary database, runs the existing check and move on that copy, and empties it at the end. Only a first install, or a signed-in global administrator who typed their password again, may run it ([D-134](decisions/D-134-old-data-import-first-install-or-global-admin.md), [D-135](decisions/D-135-import-gate-first-install-and-password-window.md)) |
| **B. By hand in phpMyAdmin** | The old database must be on the **same database host**, and the new user needs read access to it ([D-105](decisions/D-105-move-reads-the-old-database-on-the-host.md)) |

A third, back-up route for an old server on another host is the command-line copy, run on the
owner's own computer and never on the host ([D-132](decisions/D-132-copy-route-encrypts-the-new-server-link.md)).
The owner also supplies an export for a practice run, kept off the host and never imported there
([D-010](decisions/D-010-old-data-export.md)). The export file itself is **not** what the wizard
reads: it reads the live old database.

### Services around it

| Need | Detail |
|---|---|
| Outgoing e-mail | Sent with PHP's `mail()`. Sign-in needs a confirmed address, so mail must arrive. Set up SPF and DKIM (records that show the mail is really from this domain) |
| Receiving e-mail | The reply address and `security@go2my.link` must receive mail ([D-059](decisions/D-059-security-contact-address.md)) |
| Timed jobs | Something that visits the secret address regularly: a Dreamhost timer, a GitHub scheduled task or an outside web timer ([D-008](decisions/D-008-timed-jobs-trigger-configurable.md)) |
| Anti-robot check | Keys for Cloudflare Turnstile or Google reCAPTCHA, entered on a staff page ([D-107](decisions/D-107-captcha-provider-chooser.md)) |
| Automatic upload | The GitHub secrets and settings in [DEPLOYMENT.md](DEPLOYMENT.md), "Owner set-up". It is off until armed |
| Updates by the install button (optional, off until switched on) | See [UPDATES.md](UPDATES.md). On the host: PHP `sodium` and `zip`, `curl` or `allow_url_fopen` for web requests to GitHub (https, outbound), and folders PHP can write in (`_auth_keys/`, `_logs/`, `_upgrade/`). In GitHub: a release signing key made on the owner's computer, its public half in `web/_functions/update_keys.php`, and an environment called `release` with the owner as the required reviewer ([DEPLOYMENT.md](DEPLOYMENT.md), "Making a signed release"). With no key, every release is refused. While the repository is public, copies download without a password; making it private later needs more work first ([D-154](decisions/D-154-public-for-now-owner-makes-it-private-later.md), #427) |
| Country statistics (optional) | A MaxMind GeoLite2 data file and its licence key; off by default |
| Leaked password check (on by default) | Outbound HTTPS from the host to `api.pwnedpasswords.com` (port 443), the PHP socket functions (`stream_socket_client`, `stream_select`, `gethostbynamel` and others, which some hosts switch off one by one; if one is off the check quietly does nothing), and the host's certificate store so the secure connection can be verified. The request has a 3 second limit, **except looking up the service's address (DNS): PHP cannot time-limit that, so a slow name server can hold a sign-up, password change or reset for about 10 seconds** (the server's own resolver setting). If the service cannot be reached the password is accepted. Switch off with `security.password_leak_check` = 0 ([D-120](decisions/D-120-leaked-passwords-refused-before-launch.md), #351) |
| Custom organisation domains | Each is added by hand in the hosting panel; see [CUSTOM_DOMAINS.md](CUSTOM_DOMAINS.md) |

### Secrets

Database sign-in details and the two encryption keys live only in each copy's
`_auth_keys/auth_creds.php`, written by the setup wizard. Keep a backup: if the main encryption key
is lost, what it encrypted cannot be read.

### A folder the site must be able to write in

PHP must be able to create and write files in each copy's `_auth_keys/`. Wrong passwords are counted
there, and when the count cannot be kept the password is not accepted: nobody can then change their
password, ask to have their account erased, or use the staff pages that ask for the password again
(#462, #463). The server's log gets a line saying so.

## ⚠️ Not proved

Nothing here has been run on the real host, and `.htaccess` rules, HTTPS, e-mail delivery, a real
anti-robot service and phpMyAdmin are listed as untested in [INSTALL.md](INSTALL.md), "What was
tested, and what was not".
