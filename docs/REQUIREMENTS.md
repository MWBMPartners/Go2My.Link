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
| Docker | For the full checks: `sh .claude/programme/run-tests.sh all` runs the strict syntax check, unit and database tests on PHP 8.4, 8.5 and 8.6, against MySQL 8.4 and MariaDB 11.4. Settings are in [tests/README.md](../tests/README.md) |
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
| Advised, not required | `sodium` and `zip` (only for the update button: `sodium` checks release signatures, `zip` unpacks the release; without them the GitHub upload still works) |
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

The old database must be on the same database host, and the new user needs read access to it
([D-105](decisions/D-105-move-reads-the-old-database-on-the-host.md)). The owner also supplies an
export for a practice run, kept off the host ([D-010](decisions/D-010-old-data-export.md)).

### Services around it

| Need | Detail |
|---|---|
| Outgoing e-mail | Sent with PHP's `mail()`. Sign-in needs a confirmed address, so mail must arrive. Set up SPF and DKIM (records that show the mail is really from this domain) |
| Receiving e-mail | The reply address and `security@go2my.link` must receive mail ([D-059](decisions/D-059-security-contact-address.md)) |
| Timed jobs | Something that visits the secret address regularly: a Dreamhost timer, a GitHub scheduled task or an outside web timer ([D-008](decisions/D-008-timed-jobs-trigger-configurable.md)) |
| Anti-robot check | Keys for Cloudflare Turnstile or Google reCAPTCHA, entered on a staff page ([D-107](decisions/D-107-captcha-provider-chooser.md)) |
| Automatic upload | The GitHub secrets and settings in [DEPLOYMENT.md](DEPLOYMENT.md), "Owner set-up". It is off until armed |
| Country statistics (optional) | A MaxMind GeoLite2 data file and its licence key; off by default |
| Custom organisation domains | Each is added by hand in the hosting panel; see [CUSTOM_DOMAINS.md](CUSTOM_DOMAINS.md) |

### Secrets

Database sign-in details and the two encryption keys live only in each copy's
`_auth_keys/auth_creds.php`, written by the setup wizard. Keep a backup: if the main encryption key
is lost, what it encrypted cannot be read.

## ⚠️ Not proved

Nothing here has been run on the real host, and `.htaccess` rules, HTTPS, e-mail delivery, a real
anti-robot service and phpMyAdmin are listed as untested in [INSTALL.md](INSTALL.md), "What was
tested, and what was not".
