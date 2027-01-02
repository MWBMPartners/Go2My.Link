# Go2My.Link — Deployment Guide

> Deployment procedures, hosting configuration, and environment setup for the Go2My.Link platform.

🧰 **Installing?** Follow [INSTALL.md](INSTALL.md), the one runbook for a new
installation and for one that brings the old data. This guide is the reference
behind it.

## 🚢 Hosting Environment

| Property | Value |
| --- | --- |
| **🏢 Provider** | Dreamhost Shared Hosting |
| **🖥️ PHP version** | PHP 8.4 or newer. Tested on 8.4, 8.5 and 8.6 (8.4 is the minimum). Whether Dreamhost offers 8.6 is not confirmed. |
| **🗄️ Database version** | MariaDB 10.4+ or MySQL 8.0+ (Dreamhost runs MariaDB) |
| **❌ CLI tools** | No Composer, npm or artisan. **There is no command line on the host** (web tools only). The old data move is run by the setup wizard, or by hand in phpMyAdmin ([INSTALL.md](INSTALL.md), Part 4) |
| **📤 File upload** | Automated — GitHub Actions [`sftp-deploy.yml`](../.github/workflows/sftp-deploy.yml) (lftp mirror over SFTP). Manual VS Code FTP-Sync is **not** the deployment path (see 🚀 Deployment Process below). |
| **⚙️ .htaccess** | Supported (`AllowOverride All`) |

### 🖥️ What Dreamhost must offer

While the old MWlink service answers on `g2my.link`, change nothing about that
domain until its switch ([INSTALL.md](INSTALL.md), step 45).

Dreamhost must offer PHP 8.4 or newer, with the `mysqli`, `openssl`, `mbstring`, `dom`, `json` and
`zlib` extensions, Argon2id password hashing, and web requests from PHP (`curl` or `allow_url_fopen`). Whether Dreamhost offers PHP 8.6 is not confirmed. Choose PHP 8.4 or
8.5 for each domain when it is pointed at the new copy (`g2my.link` only at its switch), and
choose 8.6 only after you have checked it
yourself (pre-launch checklist A28). If the setup wizard finds a PHP that is a pre-release or newer
than the tested versions, it warns but does not stop (see `docs/INSTALL.md`).

### ✅ What to do on the owner's side after the PHP 8.6 readiness work (#308)

- Apply seed `074_destination_check.sql` to every existing database (checklist A27).
- Leave the setting `redirect.enforce_destination_check` off until you have read the log lines
  that say a link "fails the link check". Switching it on makes short links that fail the
  stricter check stop redirecting.
- After the first pull request, read the names of the new checks on GitHub and add
  "Backend (PHP 8.5)" as a required check (checklist A29). The PHP 8.6 checks are advisory for now.

## 🌐 Domain Configuration

### 📡 DNS Records

| Domain | Type | Points to | Purpose |
| --- | --- | --- | --- |
| 🌐 `go2my.link` | A | Dreamhost IP | Main website (Component A) |
| ⚙️ `admin.go2my.link` | CNAME | go2my.link | Admin dashboard (Component A) |
| 🔗 `g2my.link` | A | Dreamhost IP | Shortlink redirect engine (Component B) |
| 📄 `lnks.page` | A | Dreamhost IP | LinksPage service (Component C) |
| 🧪 `rc.go2my.link`, `rc.admin.go2my.link`, `rc.g2my.link`, `rc.lnks.page` | A | Dreamhost IP | Release-candidate test copy (D-032) |
| 🧪 The same four with `alpha` or `beta` in place of `rc` | A | Dreamhost IP | Alpha and beta test copies |

While the old service answers on `g2my.link` (D-102), leave its DNS record,
certificate and website settings as they are until
[INSTALL.md](INSTALL.md) step 45.

Add only the test addresses you want. A CNAME to the matching live address also
works for a name below it (`rc.go2my.link` to `go2my.link`). If the domain's DNS
is managed by Dreamhost, adding the address as a website in the panel normally
creates the record; check that it did. Each address also needs its own HTTPS
certificate.

### 🏢 Custom Organisation Domains

Organisations can use custom short domains (e.g., `camsda.link`, `tyney.link`). These require:

1. 🌐 Organisation points their domain's DNS at Go2My.Link (CNAME to `g2my.link`
   for a subdomain, or A/ALIAS to the Dreamhost IP for an apex/root domain)
2. ✅ DNS TXT verification record: `{org.dns_verify_prefix}.{domain}` → a
   **per-domain random verification token** (the code's actual behaviour is
   `_g2ml-verify.{domain}` by default — a prior draft of this doc said the
   value was the organisation handle; it is not, it is `verificationToken`,
   see `addOrgShortDomain()` / `verifyOrgShortDomain()` in
   `web/_functions/org.php`)
3. ⚙️ Domain added in the Dreamhost panel as a hosted domain (manual step
   today — see `docs/CUSTOM_DOMAINS.md` for the full walkthrough and the
   planned Cloudflare-for-SaaS automated path)
4. 🗄️ Domain registered in `tblOrgShortDomains` (short-URL routing domains) —
   **only a `verified` + active short domain is routable** (#91); an
   unverified or unknown Host never falls back to the `[default]` org's
   namespace. (`tblOrgDomains` is a separate, ⚠️ **DEPRECATED (GT-6)** table
   — see `docs/DATABASE.md` — nothing routes off it; do not register a
   domain there expecting it to become routable.)

📖 **Full partner-facing guide:** [`docs/CUSTOM_DOMAINS.md`](CUSTOM_DOMAINS.md).

## 📁 Folder Layout on the Server

Everything lives in one folder used only by this service
([decision D-007](decisions/D-007-deploy-separate-folder.md)). Inside it, each
branch has its own complete copy of `web/`
([decision D-019](decisions/D-019-test-sites-own-copy.md)). The examples below
call the folder `go2mylink`.

```
<home folder>/go2mylink/       <- secret SFTP_BASE_PATH
├── .g2ml-service-folder       <- marker file you create once; uploads stop without it
├── live/                      <- branch main (the live site)
│   ├── .g2ml-channel          <- one word naming the copy, written by the upload
│   ├── .g2ml-build            <- commit, branch and time, written after a complete upload
│   ├── _auth_keys/            <- this copy's credentials and install lock (server only)
│   ├── _functions/  _includes/  _libraries/  _schemas/  _sql/  assets/
│   ├── _uploads/  _logs/      <- made by the application when needed (server only)
│   ├── _sessions/             <- this copy's session files, made by the application (server only, #337)
│   ├── Go2My.Link/
│   │   ├── .auth/             <- this component's credential include (server only)
│   │   ├── _functions/
│   │   ├── public_html/
│   │   ├── public_html_landing/   <- holding page, not a web directory in the table below
│   │   └── _admin/public_html/
│   ├── G2My.Link/  (.auth/, _functions/, public_html/, public_html_landing/)
│   └── Lnks.page/  (.auth/, _functions/, public_html/, public_html_landing/)
├── alpha/                     <- branch alpha, same shape
├── beta/                      <- branch beta, same shape
└── rc/                        <- branch release-candidate (manual upload only)
```

There is **no `web` folder** on the server: the repository's `web/_sql/` is
`live/_sql/` there. Folders that hold nothing in the repository are not created
by the upload, and `_sql/migrations_undo/` is never sent.

The code finds its shared folders by climbing up from the file that is running,
so a copy only ever reads its own program files, credentials, uploads and
install lock. Each copy needs its own `_auth_keys/` and `.auth/` folders.

**`_auth_keys/` must be writable by PHP.** Changing a password, asking to have an account erased and the
staff pages that ask for the password again all count wrong passwords in `_auth_keys/.update_reauth` (#462,
#463). When it cannot be written (or read), the password is not accepted and the server's log says so. If
the log says it cannot be read because it has grown past 2 MB, delete that file: it holds only counts.

## 🗄️ Session Storage

Since #337 (owner decision [D-093](decisions/D-093-forms-and-sign-in-last-24-hours.md)) a form
stays usable for 24 hours, as long as a sign-in lasts today (D-099 will change sign-ins later). For that to be true, PHP must keep an idle
visitor's session file for at least that long. PHP's own default deletes it after 24 minutes, and
on shared hosting the default folder is often shared with other sites that may delete files there
sooner.

So on go2my.link and admin.go2my.link only, the code itself, before each session starts
(`g2ml_sessionStorageSetUp()` in `web/_functions/session.php`):

- keeps session files in `<copy>/_sessions/`, made with access for this account only, outside every
  web folder, so each copy (live, alpha, beta, rc) has its own;
- sets `session.gc_maxlifetime` to 90000 seconds (25 hours: the form token's fixed 24
  hours, plus one hour);
- sets `session.gc_probability` to 1 and `session.gc_divisor` to 100, so PHP itself removes old files
  from that folder on about one request in a hundred. Nothing else cleans it.

g2my.link and lnks.page are left on the host's own settings on purpose (and, with the dashboard, still start a
session on every request): only the test-site hand-over signs
anybody in there and almost every visit lands there, so a 25-hour file for each visitor would fill the disk. Their
sessions hold only short-lived things (the LinksPage age step's one-button form, a display choice,
the redirect checker's 5-minute cache).

On go2my.link a session is started only when something needs one (#369, D-159, D-161): when the browser
already sent a session cookie whose file exists, when it sent the "keep me signed in" cookie, and otherwise at the
first thing that has to be remembered (a form's security token, a message kept for the next page, a sign-in, or a
language or display choice held without optional cookies). A plain page such as About, Features, Pricing, Help or
a legal page leaves no file in `_sessions/` and sends no session cookie. The home page, the contact page and the
sign-in and registration pages have forms, so they still make one. The dashboard, g2my.link and lnks.page start a
session on every request, as before, and the programming interface never does. To check it: ask for
`/about` with `curl -s -D - -o /dev/null https://go2my.link/about` and look for no `Set-Cookie: G2ML_SESSION`. The
cookie banner on such a visit has no form token; its answer is accepted because the browser says it came from our
own page (`g2ml_requestFromOurOwnPage()` in `web/_functions/security.php`). Run seed
`139_session_cookie_wording.sql` before uploading the code: it holds the Cookie Policy's new sentence about when
the cookie is set.

The upload never touches `_sessions/`. The first upload with this change signs everybody out once,
because their sessions are in the old folder.

**Not checked on the live server.** If the host refuses any of these, the code leaves the host's own
settings in place and writes a line starting `[Go2My.Link] WARNING: session storage` or
`the host refused the setting` to the server's error log, at most once an hour, and puts back any
setting it had already changed. Then set them by hand in the PHP settings for go2my.link and
admin.go2my.link of that copy (on DreamHost, a `phprc` file for the PHP version in use), with the
copy's real folder:

```ini
session.save_path = "/home/<user>/go2mylink/live/_sessions"
session.gc_maxlifetime = 90000
session.gc_probability = 1
session.gc_divisor = 100
```

go2my.link and admin.go2my.link share one sign-in cookie, so both must use the same folder.
To check it worked: sign in, leave the dashboard idle for more than an hour, then open another page.
You should still be signed in, and no warning should be in the error log.

## 🌐 Web Directory for Each Domain

| Domain | Web directory (relative to the home folder) |
| --- | --- |
| `go2my.link` | `go2mylink/live/Go2My.Link/public_html` |
| `admin.go2my.link` | `go2mylink/live/Go2My.Link/_admin/public_html` |
| `g2my.link` | `go2mylink/live/G2My.Link/public_html` |
| `lnks.page` | `go2mylink/live/Lnks.page/public_html` |
| `alpha.go2my.link` | `go2mylink/alpha/Go2My.Link/public_html` |
| `alpha.admin.go2my.link` | `go2mylink/alpha/Go2My.Link/_admin/public_html` |
| `alpha.g2my.link` | `go2mylink/alpha/G2My.Link/public_html` |
| `alpha.lnks.page` | `go2mylink/alpha/Lnks.page/public_html` |
| `beta.go2my.link` | `go2mylink/beta/Go2My.Link/public_html` |
| `rc.go2my.link` | `go2mylink/rc/Go2My.Link/public_html` |
| `rc.admin.go2my.link` | `go2mylink/rc/Go2My.Link/_admin/public_html` |
| `rc.g2my.link` | `go2mylink/rc/G2My.Link/public_html` |
| `rc.lnks.page` | `go2mylink/rc/Lnks.page/public_html` |

Beta's other three addresses follow the same pattern as alpha's
([D-032](decisions/D-032-release-candidate-own-copy.md) gives release-candidate
its own). The test addresses are suggestions: add only the ones you want, each
with its DNS record.

### 🏷️ How the software knows which copy it is

**1. By where the code runs.** A copy in a folder named `alpha`, `beta` or `rc`
is a test copy. Otherwise the file `.g2ml-channel` at the top of the copy (beside
`_functions/`) names it with one word: `live`, `alpha`, `beta` or `rc`.

| Set-up | Where the file comes from |
| --- | --- |
| Automatic upload | Every real upload writes it, before any code |
| New installation with the setup wizard, no file yet | When you create the first administrator, the wizard writes `live` only if the folder is named `live` or you opened it on a live address (`go2my.link`, `www.go2my.link`, and so on). Otherwise it shows a notice and you create the file yourself |
| Installation without the wizard, or an existing one | Create `web/.g2ml-channel` containing `live` yourself |
| Local development | Nothing needed to browse the site. To try timed jobs or clean-ups, to save site-wide settings, or (under a web server other than `php -S`) to make a data download, create `web/.g2ml-channel` containing `live` (git ignores it), only against a local database |

**Only a copy known to be `live` runs timed jobs and clean-ups.** A copy with no
file, or an unreadable or unrecognised one, serves pages normally but removes no
old data: no data clean-up, session clean-up, form-attempt, API log or usage
event pruning, and `/cron` answers "not found" (the server error log says why).
⚠️ On the live site that means account erasure and data retention stop, so check
the file is there. A live address on an unmarked copy writes a "critical" row to
`tblErrorLog` about once a day, titled "This copy is not marked as live: ...".
There is no on-screen warning; check with:

```sql
SELECT `createdAt`, `errorTitle` FROM `tblErrorLog`
 WHERE `errorTitle` LIKE 'This copy is not marked as live%'
 ORDER BY `createdAt` DESC LIMIT 5;
```

**2. By the web address.** On `go2my.link`, `g2my.link`, `lnks.page`,
`localhost` and `*.local`, a part of the name that is exactly `alpha`, `beta` or
`rc` marks a test address (so `rc.admin.go2my.link` and `admin.rc.go2my.link`
both work; `rc-test.go2my.link` does not). **An organisation's own domain is
always live**, even if it starts with `beta.`. A test copy stays a test copy on
any address; a test address also stops timed jobs and clean-ups.

## 🚀 Deployment Process

Deployment is automated by **`.github/workflows/sftp-deploy.yml`** (lftp mirror over
SFTP to Dreamhost). Manual VS Code FTP-Sync is no longer the deployment path.

### 🛠️ Development Workflow

1. ✏️ **Edit locally** and commit to a feature branch
2. 🔀 **Merge to `alpha`** → uploads to the `alpha/` copy on the server
3. 🧪 **Test** on the alpha, beta or release-candidate addresses
4. 🟢 **Promote to `main`** → uploads to the `live/` copy

### 🤖 CI/CD workflows

| Workflow | Trigger | Purpose |
| --- | --- | --- |
| 🔍 `ci.yml` | Push to any branch (pushes that only change documentation are skipped), all PRs | Frontend and Backend gates (JavaScript and JSON checks, PHP syntax check, PHPStan, unit tests), plus the integration tests |
| 🔍 `php-lint.yml` | Push or PR to `main`, only when a `.php` file changes | PHP syntax validation |
| 🧹 `lint.yml` | Every push / PR | `actionlint` workflow linting |
| 📏 `standards.yml` | Push to any branch (documentation-only pushes skipped), all PRs | Secret scan, changelog and commit message checks, front-end and library checks (see `docs/CI_CHECKS.md`) |
| 🔍 `quality.yml` | Push to any branch (documentation-only pushes skipped), all PRs | Copied library list, house style, known faults in the libraries, changed-code coverage, rendered pages and a PHP security scan (all fail the run; only the speed figures warn; see `docs/CI_CHECKS.md`). It has no schedule of its own; the weekly run is `security-scan.yml` |
| 🔐 `security-scan.yml` | Every Monday, and manual run | Weekly secret search, code security scan and copied-library check of `main`, `alpha`, `beta` and `release-candidate` |
| 🧠 `ai-context.yml` | Push / PR touching `CLAUDE.md`, `.claude/memory/`, `.claude/HISTORY.md`, `.OpenAI/`, the sync script or the workflow itself, and manual run | Checks the copy of the project context kept for Codex matches the Claude side |
| 📦 `backport-dependencies.yml` | Push to `main`, and manual run | When a security fix is merged into `main`, opens a pull request copying it to each other branch (routine updates are not copied) |
| 🤖 `dependabot-auto-merge.yml` | When another workflow finishes | Merges a Dependabot update that changes only the pinned versions in workflow files, once every check has passed (D-143) |
| ⏱️ `timed-jobs.yml` | Every hour, and manual run | The GitHub scheduled task that runs the site's timed jobs |
| 🐬 `mariadb-import.yml` | Push / PR touching `web/**` or `tests/**`, plus manual dispatch | MariaDB 11.4: imports schema/procedures/seeds, then runs the database suite on PHP 8.4 (#330) (**advisory, not required — see #183**) |
| 🚢 `sftp-deploy.yml` | Push to `main`/`alpha`/`beta` touching `web/**`, the workflow or its three scripts; manual run | SFTP upload by `scripts/sftp-deploy.sh` (**gated by `vars.SFTP_ENABLED`**) |
| 🏷️ `release.yml` | Manual run only | Signed release of the whole platform (#384); how it fits with the upload and the install button: [UPDATES.md](UPDATES.md) |

### 🔒 Making the integration tests a required check (owner action)

Decision 33 (#243). `.github/workflows/ci.yml`'s `tests-integration` job — the
one that imports the whole schema and runs the integration test suite against
it — stopped being `continue-on-error: true` when #196 was fixed, so it now
genuinely fails a pull request when the suite fails. It is **not yet a
required status check** on the "Protect main branch" ruleset, though — that
is a repository setting only the owner can change, and it should be done
**once the check has passed at least once on this branch's pull request**, so
the first run is not blocking a merge on an untested gate:

1. GitHub → the repository → **Settings** → **Rules** → **Rulesets** →
   **"Protect main branch"** → **Edit**.
2. Under **"Require status checks to pass"**, choose **"Add checks"**.
3. Type `Tests (Integration) (ubuntu-latest)` and select it.
4. **Save changes.**

The name must match **exactly** — GitHub's own menu labels may differ
slightly by the time you do this, but the check name will not. It is the
job's `name: Tests (Integration)` combined with the single-value
`os: [ubuntu-latest]` matrix (see the comment near the top of `ci.yml`);
changing either would silently orphan this required check, so do not rename
the job or drop the matrix without updating the ruleset to match.

### 🖥️ Pages that follow the visitor's device (#354)

The pages on g2my.link and lnks.page, including their error pages, read their light, dark,
high-contrast and reduced-movement rules from `web/_functions/device_display.php`. An upload by
the workflow includes it. **If files are ever copied by hand,** copy that file first: without it
those pages cannot be shown. The same applies to `web/_includes/api_docs_display.php`, which both
API documentation pages need; the reference page also needs `api/docs/redoc-theme.css` beside it.
No migration is needed.

### 🔀 Which branch goes where

| Branch | Copy | When |
| --- | --- | --- |
| `main` | `live/` | Every push while armed, or a manual run |
| `alpha` | `alpha/` | Every push while armed, or a manual run |
| `beta` | `beta/` | Every push while armed, or a manual run |
| `release-candidate` | `rc/` | Manual run only |
| anything else | none | The run stops with an error |

Only `main` writes to `live/`.

The `release-candidate` copy is uploaded only when you start a run by hand
([D-032](decisions/D-032-release-candidate-own-copy.md)). The software treats its
`rc` addresses as a test site.

An upload has two parts. First, everything under `web/` is added or updated in
the copy; this part removes nothing. Second, in these folders only, files that
the repository no longer has are removed: `_functions`, `_includes`,
`_libraries`, `_schemas`, `_sql`, each component's `_functions` and
`public_html`, and `Go2My.Link/_admin/public_html`. **Treat those folders as
belonging to the upload: anything you put in them by hand is removed**, unless
its name is in the table under "Files the upload never touches".

### 🚦 Owner set-up: do this once, in this order

Nobody has run these steps against the real server or on GitHub yet. Stop at
anything that does not look as described. In the commands, replace `HOST`,
`USER`, `PORT` and `RUN-ID` with your own values.

#### Step 0 — Switch off, and look for older workflow files

The older workflow file does not check the server's identity, and GitHub runs
the file that is **on the branch or tag being run**. The protection is to give
the upload secrets only to an environment that the older file does not ask for
(Step 4). Start by switching uploads off and listing where older files are:

```bash
gh variable set SFTP_ENABLED --body false --repo MWBMPartners/Go2My.Link
git fetch origin --tags
file=".github/workflows/sftp-deploy.yml"
git for-each-ref --format='%(refname)' refs/remotes/origin refs/tags |
while read -r ref
do
  if git cat-file -e "$ref:$file" 2>/dev/null
  then
    if ! git show "$ref:$file" | grep -q 'environment: sftp-deploy'
    then
      echo "OLD FILE: $ref"
    fi
  fi
done
```

- `main`, `alpha`, `beta` and `release-candidate` must **not** be listed before
  you expect them to upload: bring the new file to them first. (Until then their runs get no
  secrets and fail without uploading.)
- Other branches and tags may stay listed. They are harmless **only once Step 4
  has removed the repository and organisation copies of the secrets**. Do not
  set `SFTP_ENABLED` to `true` before then.

#### Step 1 — Get the server's host key and check it, before connecting

The host key is the server's identity card. Do this before the first sign-in, so
that you never send a password or a file to an unchecked machine.

```bash
ssh-keyscan -t ed25519 HOST > g2ml_known_hosts
ssh-keygen -lf g2ml_known_hosts
```

- Write `HOST` exactly as you will put it in `SFTP_HOST`. If the port is not 22,
  use `ssh-keyscan -p PORT -t ed25519 HOST`; the line must then begin
  `[HOST]:PORT`.
- **Check the fingerprint** (the `SHA256:...` text) against a source other than
  this command, because the command believes whatever answers it. Ask Dreamhost
  support for the fingerprint, or compare with one your computer saved on an
  earlier connection: `ssh-keygen -lF HOST`. If they differ, stop.

#### Step 2 — Make the service folder and its marker file

1. In the Dreamhost panel, note which **user** the websites run as. Use that
   same user for the upload, so that the website can write to its own folders.
2. On your computer, make the marker file:

```bash
printf 'go2mylink-service-folder\n' > .g2ml-service-folder
```

3. Sign in with the checked host key, make a new, empty folder in the home
   folder (here `go2mylink`), and upload the marker into it. It must not be the
   brand-assets website folder, or any other website's folder.

```bash
sftp -o UserKnownHostsFile=g2ml_known_hosts -o StrictHostKeyChecking=yes USER@HOST
sftp> mkdir go2mylink
sftp> cd go2mylink
sftp> put .g2ml-service-folder
sftp> ls -la
sftp> bye
```

(Add `-P PORT` if the port is not 22.) Names that start with a dot are hidden in
many file programs. You do not need to make `live/`, `alpha/`, `beta/` or `rc/`;
the first real upload of each makes it.

#### Step 3 — Make a key used only for uploads

```bash
ssh-keygen -t ed25519 -N '' -C 'go2mylink-deploy' -f g2ml_deploy
ssh-copy-id -i g2ml_deploy.pub -o UserKnownHostsFile=g2ml_known_hosts -o StrictHostKeyChecking=yes USER@HOST
sftp -i g2ml_deploy -o UserKnownHostsFile=g2ml_known_hosts -o StrictHostKeyChecking=yes USER@HOST
```

(If the port is not 22, add `-p PORT` to `ssh-copy-id` and `-P PORT` to
`sftp`.) The last command must sign in without asking for a password. If the user has no
shell access and `ssh-copy-id` fails, add the one line in `g2ml_deploy.pub` to
the file `.ssh/authorized_keys` in the user's home folder with your SFTP program.

#### Step 4 — Create the environment, add its secrets, delete the old copies

**4a. The environment.** GitHub → the repository → **Settings** →
**Environments** → **New environment** → name it exactly `sftp-deploy`. Under
**Deployment branches and tags** choose **Selected branches and tags** and add
the four branches `main`, `alpha`, `beta` and `release-candidate`. Add no tag
rule. If GitHub does
not offer this restriction (it depends on the plan and on whether the repository
is private), **stop** and report it. Check:

```bash
gh api repos/MWBMPartners/Go2My.Link/environments/sftp-deploy/deployment-branch-policies --jq '.branch_policies[].name'
```

It must print `main`, `alpha`, `beta` and `release-candidate` and nothing else. Create the
environment before arming: if a run names an environment that does not exist,
GitHub creates one with no restriction.

**4b. Its secrets** (`gh secret set NAME` asks for the value):

```bash
R=MWBMPartners/Go2My.Link
gh secret set SFTP_HOST --env sftp-deploy --repo $R
gh secret set SFTP_USER --env sftp-deploy --repo $R
gh secret set SFTP_BASE_PATH --env sftp-deploy --repo $R
gh secret set SFTP_KNOWN_HOSTS --env sftp-deploy --repo $R < g2ml_known_hosts
gh secret set SFTP_KEY --env sftp-deploy --repo $R < g2ml_deploy
```

| Name | Where | Value |
| --- | --- | --- |
| `SFTP_HOST` | environment secret | The server name, as used in Step 1 |
| `SFTP_USER` | environment secret | The user from Step 2 |
| `SFTP_BASE_PATH` | environment secret | The folder from Step 2: `go2mylink` (relative to the home folder) or `/home/USER/go2mylink`. Do not use `~`; it is refused |
| `SFTP_KNOWN_HOSTS` | environment secret | The whole contents of `g2ml_known_hosts` |
| `SFTP_KEY` | environment secret | The whole contents of `g2ml_deploy` (the private half) |
| `SFTP_PORT` | environment secret, optional | Only if the port is not 22 |
| `SFTP_PASSWORD` | environment secret, optional | Used only when `SFTP_KEY` is empty. Prefer the key. A password containing `"` or `\` is refused |
| `MAXMIND_LICENSE_KEY` | organisation or repository secret, optional | Country lookup for statistics (checklist A5) |
| `SFTP_ENABLED` | repository **variable** | `false` until Step 5; `true` switches uploads on |

**4c. Delete every other copy of the SFTP secrets.** This is what disarms the
older workflow files. List the repository secrets, then delete each one whose
name begins `SFTP_`:

```bash
gh secret list --repo $R
gh secret delete SFTP_HOST --repo $R
gh secret delete SFTP_USER --repo $R
gh secret delete SFTP_PORT --repo $R
gh secret delete SFTP_BASE_PATH --repo $R
gh secret delete SFTP_KEY --repo $R
gh secret delete SFTP_PASSWORD --repo $R
gh secret delete SFTP_KNOWN_HOSTS --repo $R
gh secret list --repo $R
gh secret list --env sftp-deploy --repo $R
```

(An error for a name that was never there is fine.) Also look in the
**organisation's** Actions secrets for names beginning `SFTP_`, and delete them
or remove this repository's access. The second-last command must then show no
`SFTP_` name. If an old password or key had been stored there, change it on the
server too.

When the secrets are saved, delete `g2ml_deploy` from your computer (or keep it
in a password manager).

#### Step 5 — Arm, then do a dry run

A dry run connects, compares and lists what it would do. It changes nothing.

⚠️ While armed, **any push or merge** to `main`, `alpha` or `beta` that touches
the uploaded files uploads for real. Do not push or merge anything until Step 7
is done.

Start with `alpha`:

```bash
gh variable set SFTP_ENABLED --body true --repo MWBMPartners/Go2My.Link
gh workflow run sftp-deploy.yml --repo MWBMPartners/Go2My.Link --ref alpha -f dry_run=true
gh run list --repo MWBMPartners/Go2My.Link --workflow sftp-deploy.yml --limit 3
```

On the website: **Actions** → **SFTP Deploy** → **Run workflow** → choose the
branch → leave the dry run box **ticked**.

#### Step 6 — Read the log and the removal list

```bash
gh run view RUN-ID --repo MWBMPartners/Go2My.Link --log
gh run view RUN-ID --repo MWBMPartners/Go2My.Link --log | grep -nE '(^|[[:space:]])(rm|rmdir)[[:space:]]|Removing'
```

GitHub hides secret values in logs, so the server name, user and service folder
appear as `***`. In the **Deploy** step check:

- It says `Copy on the server: alpha` (or the copy you expect) and `DRY RUN`,
  and notes that a real run writes `.g2ml-channel`.
- Paths are directly inside the copy. Correct:
  `***/alpha/_functions/security.php` and
  `***/alpha/Go2My.Link/public_html/index.php`. **Wrong:** a folder repeated or
  added, such as `***/alpha/_functions/_functions/...` or `***/alpha/web/...`,
  or a path that does not go through `***/alpha/`.
- The part between `===== REMOVALS` and `===== END OF REMOVALS =====`, and the
  result of the second command above. For a new, empty copy there should be no
  removals. Later there should be only files you know were deleted from the
  repository. The exact wording the upload program uses has not been seen yet,
  so also read the whole log once.

✋ If a path is wrong, or any removal is unfamiliar, or is a credential, upload
or backup, **stop**, switch uploads off (Step 7) and ask for help. Do the same,
without working round it, if a dry run of a brand-new copy fails saying a folder
does not exist, or the run says it could not tell whether the copy is installed.

#### Step 7 — Upload for real, check the files, then disarm

```bash
gh workflow run sftp-deploy.yml --repo MWBMPartners/Go2My.Link --ref alpha -f dry_run=false
gh run watch --repo MWBMPartners/Go2My.Link
gh variable set SFTP_ENABLED --body false --repo MWBMPartners/Go2My.Link
```

Wait for the run to finish before the last command, then read its log as in
Step 6. After the **first alpha upload**, sign in with `sftp` as in Step 2 and
look:

```bash
sftp> ls -la go2mylink/alpha
sftp> ls -la go2mylink/alpha/_functions
sftp> ls -la go2mylink/alpha/Go2My.Link/public_html
```

Folders must show `drwxr-xr-x` and files `-rw-r--r--`. `go2mylink/alpha` must
hold `.g2ml-channel` containing `alpha` (and later `live/` one containing
`live`). There must be no
`go2mylink/alpha/web` and no folder inside itself. If either check fails, stop:
do not upload the other copies.

Then repeat Steps 5 to 7 with `--ref beta` and, when you are ready to launch,
`--ref main`. For the release-candidate copy, use `--ref release-candidate`
whenever you want to upload it; nothing uploads it by itself. Leave `SFTP_ENABLED` at `true` only if you want every push to
upload by itself.

#### Step 8 — Point the domains at their copies

In the Dreamhost panel, open each domain's website settings and set its **web
directory** to the value in
[🌐 Web Directory for Each Domain](#-web-directory-for-each-domain). (The panel's
menu names may differ.) Choose PHP 8.4 or 8.5 and switch HTTPS on. **Not for
`g2my.link` yet** if the old service answers there: see below.

⚠️ For a live domain this changes what visitors see **at once**. Follow the
order in [INSTALL.md](INSTALL.md): with the old data, `g2my.link` changes only
after the move has passed (step 45), and nothing about it is touched before
then. Set up the
live copy's credentials (Step 9) in the same sitting; the setup wizard needs a
domain pointing at the copy. Point test addresses only after their copy has its
credentials.

If the panel adds its own placeholder files to a web directory, the next upload
removes them; the dry run lists them first.

#### Step 9 — Give each copy its credentials

Each copy (live, alpha, beta, release-candidate) has its own credential files.
All of them name the **same database**
([D-029](decisions/D-029-test-sites-shared-database.md); release-candidate is a
test site under [D-032](decisions/D-032-release-candidate-own-copy.md) and is set
up the same way).

**The live copy first**, one of:

- **New set-up:** follow [INSTALL.md](INSTALL.md), Part 3.
- **Reusing credentials from an older server layout:** as below, copying from
  the old folders.

**Then the test copies (alpha, beta, rc), by copying.** ⚠️ **Never install a test copy through the
setup wizard** (it refuses there, #357). It would work on the shared live database and make new encryption keys,
so the copy could not read the live encrypted data. Instead:

1. Copy the shared `auth_creds.php` to `<copy>/_auth_keys/`, and each
   component's include to `<copy>/<Component>/.auth/auth_creds.php` (older
   servers may call that folder `_auth_keys`). Keep `ENCRYPTION_SALT` and
   `ENCRYPTION_KEY_SECONDARY` unchanged. Set the files to `0600`.
2. Make the lock file `<copy>/_auth_keys/.installed`, containing any one line.

Do item 2 straight after the first upload of a test copy, even before it has an
address.

#### ⚠️ Test copies work on live data

Alpha, beta and release-candidate share the live database, and so share its
settings:

- **Never point a timer (scheduled job) at a test copy.** The timed-job switch
  (`cron.enabled`) and token (`cron.dispatch_token_hash`, or the older
  `cron.dispatch_token`) are the same in every copy. A test copy answers `/cron`
  with a 403 and the single line `Forbidden` (the test-site gate, #357), or "not
  found" when a copy marked live is reached by a test address, and runs none of
  the automatic clean-ups. Its staff page
  `/staff/timed-jobs` can only be looked at: every change there, including
  making or removing the token, is refused, the controls are hidden or
  disabled, and the page says so
  (owner decision D-058, #178).
- A test copy can still change live data in every other way: whatever a signed-in
  person does there is real.
- **A test copy makes and sends no personal data downloads** (#371). Its Export
  page says to use the live site, and nothing is written or e-mailed. The live
  clean-ups reach only the live copy's own `_uploads/exports/`, so a file made on
  a test copy would never be removed. A copy nothing identifies makes none
  either, and asks people to contact us. That includes a local set-up under a
  normal web server (Apache, nginx) with no marker file: create
  `web/.g2ml-channel` containing `live` (local database only). PHP's built-in
  server (`php -S`) can make one without it.
- **Test copies send real email** to real people, using the live email settings.

#### ⚠️ Limits of the test copies

- The program files are separate, but **the database is the live one**
  ([D-029](decisions/D-029-test-sites-shared-database.md)). Apart from the
  site-wide settings and the breach response described below, anything done on a test copy changes live
  data. Separate copies of page wording, plans, features and LinksPage designs
  ([D-056](decisions/D-056-test-copies-of-four-kinds-of-data.md)) are **not built
  yet** (#158). Do not apply a test branch's database change without thinking
  about what the live code will do with it.
- **The programming interface (`/api/v1`) starts no session** (#368 review):
  it never reads or replaces a browser's session or "Keep me signed in" cookie
  and leaves no session files. On a test copy it therefore needs an API key; a
  signed-in browser alone is not enough.
- **Signing in on a test copy stays on that test copy** (#158, D-057). The page
  shown after signing in is the copy's own `/test-sites` page (for example
  `https://alpha.go2my.link/test-sites`), which hands the sign-in over to the
  copy's dashboard; the dashboard's "please sign in" redirect goes to the copy's
  own sign-in page; and the sign-in page accepts a full address only on the
  copy's own dashboard (`https://alpha.admin.go2my.link/...`), never the live
  one. The live site is unchanged and refuses a test copy's dashboard. The
  forgotten-password, new-password and sign-up pages send someone already
  signed in to the same places. How people sign in on each test site can also be
  changed to go through go2my.link: see "How people sign in on each test site"
  below. Menus, links between our sites and most links in e-mails
  use the test copy's own addresses (#294). The exceptions are the e-mails
  that confirm an address, set a new password or invite someone into an
  organisation: sent from a test copy, they link to the **live** main site
  (`g2ml_accountLinkURL()`), because the test site's gate stops anyone who is
  not signed in or not named for it, and the database (so the token or the
  invitation) is shared. The gate's sign-in page links to the live site's "forgot
  password" and "send a new confirmation link" pages for the same reason; no
  page of the test site is opened past the gate. The error pages on g2my.link and lnks.page,
  and the holding pages, also still link to the live site.
- The live sign-in cookie (`G2ML_SESSION`) is set for all of `go2my.link`, so a
  browser also sends it to the test addresses. Each test copy uses its own name
  (`G2ML_SESSION_ALPHA`, `_BETA`, `_RC`) and ignores it, but code running on a
  test copy could still read it. Whether the copies share PHP's session storage
  on the server has not been checked.
- Search engines are told not to index test copies: every answer from a gated
  copy carries `X-Robots-Tag: noindex, nofollow` (#357). `robots.txt` is the
  live one, and on a test copy it needs the hidden pass like any other file.
- One server user can write to every copy. The separation comes from the
  workflow, so anyone who can change the workflow on `alpha`, `beta` or
  `release-candidate` could reach the live files.

#### 🚧 Only named people may use a test copy (#357, D-087)

Alpha, beta and release-candidate work on live data, so only these people may
use them: every **global administrator**, and anyone a global administrator
names for that copy on the live dashboard page **`/staff/test-access`** (by the
e-mail address of their account). On a test copy that page can only be looked
at. Every change is written to the activity log. Needs migration `057` (below).

What decides which copy is gated (the code is `web/_functions/test_gate.php`):

| Copy (folder or `.g2ml-channel`) | Address | Gated? |
| --- | --- | --- |
| `live` | any | ❌ Never |
| `alpha`, `beta` or `rc` | any, including a live or custom one | ✅ As that copy |
| `alpha`, `beta` or `rc`, run with `php -S` | `localhost`, `127.0.0.1`, `*.local`, `*.localhost` | ❌ Local development only |
| nothing identifies it | a test address on go2my.link, g2my.link or lnks.page | ✅ As the copy the address names |
| nothing identifies it | any other address, including custom domains and local ones | ❌ |

What a person who is not let in gets:

- **A web page:** a private sign-in page (401), or for a signed-in person not
  named for the copy a 403 that says so. Never stored by the browser, never
  indexed. Its sign-in form follows the same form-token, attempt-limit and
  CAPTCHA rules as the normal sign-in page.
- **The API (`/api/v1`):** JSON 401. A key works on a test copy only when its
  owner may use that copy; otherwise the answer says the key cannot be used on
  this test site.
- **The timed-job address:** 403 and the line `Forbidden`.
- **The setup wizard:** it never installs or repairs a test copy or test address; only a global
  administrator's sign-in is offered.

It fails closed: if the database cannot be reached, nobody is let in (503); if
`tblTestCopyAccess` is missing, only global administrators are. A command run
on the server itself (`php` on the command line) is not gated.

**One sign-in, handed over.** Each test address has its own sign-in cookie.
After signing in on `https://<copy>.go2my.link`, open **`/test-sites`** there
(also in the account menu) and choose the dashboard, short-link or LinksPage
address. The sign-in is handed over by a one-time form post: it works once,
for about a minute, only on that address, carries no password, and is checked
against the database again when used. The gate's sign-in form also works on
every test address, unless that test site's sign-in choice is "live" or
"shared" (see "How people sign in on each test site" below).

**Static files (pictures, styles, scripts).** Apache sends these without PHP,
so for test copies only the upload (`scripts/sftp-deploy.sh`, through
`scripts/test-copy-pass.sh`) replaces the marker line `# G2ML-TEST-PASS-RULE`
in each web root's `.htaccess` with a rule that refuses any file other than
PHP unless the browser sends the cookie `G2ML_TEST_PASS_<COPY>` with that
upload's random code. The same code is uploaded first, as `.g2ml-static-pass`
at the top of the copy, and PHP gives the cookie to everyone it lets in. A new
code is made on every upload, so after an upload the next page view renews
it. Everything under `.well-known/` (the security contact and certificate
renewal) stays open. The live copy keeps the marker as a comment and never gets
the rule; if writing the rule or the code fails, the upload stops before
anything is sent. The rule was checked with Apache 2.4 locally; it has not run
on the Dreamhost server yet.

⚠️ **Only the upload script protects plain files.** A test copy put on the
server any other way (an FTP or SFTP program, `rsync`, `git`, a copy in the
hosting panel, or editing a `.htaccess` by hand) **leaves its pictures, styles
and scripts open to anyone**, and can undo an earlier upload's rule. PHP pages
are still gated. Upload test copies with the script only. Global administrators
see a warning on `/test-sites` and `/staff/test-access` on a test copy when the
rule or its code is missing from one of the four web roots' `.htaccess` files.
That check only reads the files: it cannot tell whether the web server obeys
them. The `public_html_landing` and `public_html_redir` folders have no rule at
all, so a plain file in them (today the icons) is open.

**Pages that do not start the application** (the API reference under
`/api/docs/` and the three holding pages) start it on a test copy only, and are
checked against the list like any other page, so a removed person is refused at
once. With the database unreachable they answer 503 there. The live copy serves
them as before. Apache's plain files are different: a removed person's browser
can still fetch them with the pass it holds until the next upload changes the
code, or the browser is closed.

**The hand-over is accepted only from the copy's main address.** The address it
is posted to checks the browser's `Origin` header is exactly
`https://<copy>.go2my.link`, and refuses the post otherwise, including when the
header is missing, without using the hand-over up. The one exception is
`https://go2my.link` itself, accepted only when that test site's sign-in choice
(below) is "live" or "shared", and only for a hand-over posted to the copy's
main address; when the choice cannot be read it counts as "stay", so the post is
refused. Refusals are written to the
server's log without the hand-over. Used and expired hand-overs are deleted by
the timed clean-up job a day after they expire, whether or not
`retention.enforcement_enabled` is on.

#### 🔀 How people sign in on each test site (#158, D-057, D-072, D-111)

A global administrator chooses, for alpha, beta and release-candidate
separately, on the **live** page `https://admin.go2my.link/staff/test-access`
(the lower part of the page). The choice is kept in the System settings
`auth.test_signin.alpha`, `auth.test_signin.beta` and `auth.test_signin.rc`
(seed `123`). They start with `auth.`, so every copy reads the live value and no
test copy can change it; a test copy's page only shows it. A missing setting, an
unknown value or a database that cannot be read all count as "stay".

| Choice | What a person sees on the test site | Signing out |
|---|---|---|
| **stay** (the default) | The gate's own e-mail and password form, as before. | Ends the sign-ins on that test site only. |
| **live** | No password box: a button "Sign in on go2my.link". They type their password on go2my.link's sign-in page every time and are brought straight back to the test site's `/test-sites` page. Someone already signed in on go2my.link is still asked for the password. | Signing out of the test site leaves them signed in on go2my.link. |
| **shared** | The same button, plus "Continue with your go2my.link sign-in": someone already signed in on go2my.link presses one button there and is in. | As for "live", and signing out on go2my.link also ends their sign-ins on that test site. |

Choosing anything but "stay" shows a warning and is saved only with the "I
understand" box ticked; the server checks the box. Every change is written to
the activity log (`test_signin_changed`).

How it works, and what keeps it safe:

- **Only go2my.link makes the hand-over, never the reverse.** go2my.link's
  `/test-sites` page (it lists the test sites the signed-in person may use whose
  choice is "live" or "shared") makes the same one-time hand-over the test
  sites use between their own addresses (#357), for the test site's main
  address only, after checking through the go2my.link sign-in that the person
  is named for that test site or is a global administrator. Nothing on a test
  copy can start a sign-in on go2my.link.
- **"shared"** needs a press of the button, which carries a form token, so
  another website cannot make a browser open a test site.
- **"live"** needs a password sign-in on go2my.link made to come back to that
  test site. The sign-in page then sends the browser to
  `/test-sites?copy=<copy>&signed_in=<code>`: the code works once, within ten
  minutes, and only in the same browser's session.
- `?copy=` can only be `alpha`, `beta` or `rc`, and the address the hand-over
  goes to is built from that name, so the page cannot send anyone elsewhere.
- A handed-over sign-in is an unticked one ("Keep me signed in" is not carried
  over), is refused for an account that must set a new password, and the Terms
  check runs on it as on every request (D-095).
- With "live" or "shared", the gate's own password form is refused on the
  server, not just hidden.

Without seed `123` every test site keeps its own sign-in. Signing out on
go2my.link ends shared sign-ins only once migration `058` is in (it needs the
`copyName` column). See owner action **A81** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### 🧪 Settings a test copy keeps for itself

Needs `web/_sql/migrations/053_test_copy_values.sql` on an existing database
(safe to run twice). On alpha, beta and release-candidate:

- The same table can hold a copy's own page wording, plans, features, plan
  values and LinksPage designs (see below). Anything it has not changed follows
  live.
- A site-wide setting saved there goes only into `tblTestCopyValues`. Every other
  setting follows live ([D-070](decisions/D-070-test-copies-follow-live.md)).
  Saving the live value again removes the copy's own one.
- Settings starting `cron.`, `retention.`, `gdpr.`, `security.`, `auth.`,
  `org.`, `compliance.` or `captcha.` (all CAPTCHA keys, which go in pairs, and
  the chosen service), the settings that decide what is written into shared
  records the live site trusts (owner decision D-112: `linkspage.adult_domains`,
  `legal.terms_version`, `shortcode.allowed_chars`, `shortcode.default_length`,
  `shortcode.anonymous_length`, and also `cuercode.scan_source_param` and
  `cuercode.scan_source_value`, which decide whether a click is recorded as a QR
  scan, and `analytics.geoip_db_path`, which decides the country recorded in the
  shared activity log), and every secret (encrypted) setting are the same in every copy. A test
  copy shows the live value, ignores any row of its own for them, and **refuses
  to save them**; change them on the live site. `auth.` and `org.` are included
  because their values are written into shared records that the live site then
  trusts. The encryption key cannot be changed there either.
- Organisation and personal settings are shared data: saving one on a test copy
  changes it for the live site too.
- The Timed Jobs page on a test copy therefore answers that a change could not be
  saved.
- 🚨 **The breach response is refused** (owner decision D-075). On alpha, beta,
  release-candidate, a copy nothing identifies, or a test web address, the page
  can be looked at but its form is disabled, and nothing runs: no password,
  session, key, e-mail, log file or setting is touched. Run it from the live
  site. Local development with `php -S`, or with `web/.g2ml-channel` containing
  `live`, can still use it (local database only).
- If the table cannot be read, live values are shown and saving is refused
  ([D-071](decisions/D-071-test-copy-unreadable-shows-live-with-banner.md)). A
  signed-in global administrator sees a red warning at the top of the main site's
  and the dashboard's pages. The g2my.link and lnks.page pages show no warning.
- The setup wizard's installation writes live settings, so it is refused on a test copy.
- Only the folder name or `.g2ml-channel` makes a copy a test copy; the web
  address never does. A copy marked `live` never reads the table.
- A copy that **nothing identifies** (no readable `.g2ml-channel`, and not in a
  folder named after a test copy) shows live settings and refuses to save any
  site-wide setting, and to change the encryption key. So mark every copy,
  including live. For local development, create `web/.g2ml-channel` containing
  `live` (local database only), or use PHP's built-in server (`php -S`), which
  may save without it. The setup wizard does not save settings this way.

**Limits.** A test copy shows its own values. When something is created or
switched on there (links, LinksPages, custom domains, API keys and requests,
custom HTML, a design, rate limits and feature switches), the stricter of its
own limit and the live one applies (owner decision D-086). A refusal caused by
the live limit says so. Statistics history and country figures use the same
stricter plan values.

**Seeing and changing a test copy's values: the staff page `/staff/test-copy`.**
On a test copy's dashboard (for example `https://alpha.admin.go2my.link/staff/test-copy`,
menu "Staff: this test site's values"), a global administrator sees, for every
site-wide setting, piece of wording, plan, feature, plan value and built-in
LinksPage design, the live value beside the test copy's own, and can:

- **Edit** a row. Only the values that differ from live are kept; saving live's
  values again removes the row, so it follows live (D-070). Each value is
  checked against what its column may hold (an empty box means "none", or "no
  limit", only where the column allows it), and a setting against the live
  row's data type and allowed values. A key live does not have is refused,
  except new wording for a key in a language live knows (the "Add words" form)
  and a plan value for a plan and feature live has but no row for. Keys longer
  than 255 characters are refused. Shared settings are listed with live's value
  only ("Live only"); secret ones are not listed; neither can be saved. A setting
  live holds only as a Default row is kept under that scope, so it keeps live's
  type (a switch stays a switch), and any row of the copy's own at the other
  level is removed, so an older one cannot outrank the new value. New wording
  typed again with other capitals keeps the spelling first saved. Numbers, switches, addresses and values from a
  fixed list are stored without surrounding spaces, as they are checked. A row
  typed by hand with other capitals or a trailing space is replaced when the row
  is saved.
- **Follow live** for one row, **put a whole kind back**, or **put the whole
  test copy back** (type the copy's name, for example `alpha`, to confirm).
  Other test copies are never touched.
- Show **only what this test copy has changed**, and search the wording by
  language and part of the key, 50 at a time.

Every change and reset is written to the activity log (`test_copy_value_changed`,
`test_copy_value_reset`; kept even with activity logging off), never with a
design's HTML or CSS. Plan values are shown as live picks them today (the latest
row in effect). The page writes nothing but `tblTestCopyValues` and the activity
log. If some of the copy's values cannot be read, the page warns in red and
switches saving off (D-071); rows that cannot be read are listed and can still be
removed. If the table cannot be reached at all, nothing can be changed. Design
HTML and CSS saved there are shown on that copy's LinksPages unfiltered, so paste
only code you trust. The same goes for wording: many pages print it as HTML, and
some live wording holds links and bold text, so it is not filtered either; the
wording forms say so.

On the **live** dashboard the page only links to the three test copies' pages; it
reads and writes none of their values. A copy marked neither live nor test is
refused. An existing database needs seed `121_test_copy_values_words.sql`, or the
page shows the English built into the code and its menu entry shows a key name.

Behind the page, each row of `tblTestCopyValues` holds one changed live row;
`changedColumns` is a JSON object holding only the columns that differ:

| `dataKind` | `rowKey` (spelled exactly as live spells it) | Columns that may differ |
| --- | --- | --- |
| `wording` | `locale\|key`, such as `en-GB\|home.hero.title` | `translationValue` (a new key may be added) |
| `plan` | `tierID` | `tierName`, the `max…` limits, the `has…` switches, `sortOrder`, `isActive` |
| `feature` | `featureSlug` | `featureName`, `valueUnit`, `quotaPeriod`, the `default…` values, `category`, `isMeterable`, `sortOrder`, `isActive` |
| `plan_feature` | `tierID\|featureSlug` | `valueBoolean`, `valueInt`, `valueString`, `valueJSON`, `isUnlimited` (live need not have a row) |
| `linkspage_design` | `templateSlug` | `templateName`, `templateDescription`, `templateHTML`, `templateCSS`, `templateThumbnail`, `sortOrder`, `isActive` |

A test copy cannot add a new plan, feature or design this way, because shared
records point at the live row's number. Other columns, and values of the wrong
sort, are ignored. A damaged row makes that whole kind show live values.

⚠️ **Rule for a test branch: it never changes an existing live row.** Code and SQL
files on `alpha`, `beta` or `release-candidate` must not update, delete or
replace a row that live uses, because the database is shared. They may add new
rows and new tables. To show something different, store it in
`tblTestCopyValues`. Nothing enforces this: check each SQL file before applying it.

To put a test copy back to live, use "Put the whole test site back to live" at
the bottom of that copy's `/staff/test-copy` page.

### 🔒 Switching uploads off

```bash
gh variable set SFTP_ENABLED --body false --repo MWBMPartners/Go2My.Link
```

This stops new runs from uploading. A run already going carries on; cancel it
from the **Actions** page if you must, knowing the copy may be left half updated.

### 🔑 If the server's host key changes

The run fails before anything is uploaded. Confirm with Dreamhost that the
change is real, repeat Step 1, and save the new `SFTP_KNOWN_HOSTS` in the
`sftp-deploy` environment.

### 🛡️ Files the upload never touches

Never uploaded and never removed, in every copy:

| Path | Why |
| --- | --- |
| `_auth_keys/`, `.auth/`, `auth_creds.php` | Credentials |
| `.installed`, `.install_token` | Install lock and token |
| `.setup_attempts`, `.setup_attempts.lock`, `.setup_recovery_token` (inside `_auth_keys/`), `_sessions/` | The setup wizard's count of wrong guesses, its one-time recovery code, and sessions (#383) |
| `_uploads/`, `_backups/`, `_logs/` | User files, backups and logs |
| `private_html/`, `.dh-diag`, `.htpasswd` | Belong to the host |
| Everything inside `.well-known/` except `security.txt` | Belongs to the host (certificate checks live there). `security.txt` is ours: the upload replaces it (#339) |
| `error_log`, `php_errors.log` | Server error logs |
| `.g2ml-service-folder` | The marker file |
| `.g2ml-channel` | Names the copy; the upload writes it separately and never removes it |
| `.g2ml-build` | What arrived: commit, branch and time. The upload removes it first and writes it last, so it is missing after a partly finished upload. The setup wizard shows it (#383) |
| `.g2ml-static-pass` | A test copy's hidden-pass code (#357); the upload writes a new one for test copies only, before any code, and never removes it |
| `*.mmdb` | The country database is uploaded on its own, with no removals, and only when a run downloaded it |
| `_upgrade/` | The update button's work folder: downloaded releases and new copies being prepared (#384, U6), the previous release kept for going back (`previous/`), server files kept rather than deleted (`kept-server-files/`), the switching code's own copies and guard (`escape/`) and the journal of a switch in progress (`switch.json`) (#384, U7). Only the site itself writes there |
| `.git/`, `.github/`, `.vscode/`, `.idea/`, `.gitignore`, `.gitkeep`, `.gitattributes`, `README.md`, `DEV_NOTES.md`, `CLAUDE.md`, `.DS_Store`, `Thumbs.db` | Repository clutter |
| `*.env`, `.env.*` | Settings files that usually hold passwords or keys (#384) |

`.user.ini` and `.htaccess` are **not** in this list. The repository owns them
(they keep PHP error messages off the screen), so an upload replaces any change
made on the server. Make server-only PHP changes in the Dreamhost panel instead,
or change the file in the repository.

> 🧪 The patterns are kept in `web/_functions/protected_paths.txt`, which the release checks read too (#384). The
> upload script puts each one in single quotes on purpose:
> lftp treats an unquoted `|` as a pipe
> ([#156](https://github.com/MWBMPartners/Go2My.Link/issues/156)).

## 📦 Making a signed release (#384)

The site's install button (the Updates screen, below) accepts only releases signed with a key listed in
`web/_functions/update_keys.php`. That list is empty and no key has been made, so **no release can be made yet**. The
GitHub upload above is unaffected. [UPDATES.md](UPDATES.md) explains the whole update system, what each part
protects against and what it does not; this section is the owner's step-by-step.

### Once only (the owner)

1. `php scripts/release-keygen.php --secret-file=$HOME/g2ml-release.key` makes the key. The secret half goes only to
   that file. ⚠️ **When you store it (step 3) always type `--env release`.** Without it GitHub makes a
   **repository** secret that a workflow on any branch can read. If that happened by mistake, delete the secret and
   make a new key.
2. In **Settings → Environments**, make an environment called `release`. Set **both** of these:
   - **Required reviewers: yourself.** Without this rule the key has no real protection: any workflow run on an allowed
     branch that names the environment is handed the key at once, so anyone who can get a workflow onto one of those
     branches could read it. With it, nothing gets the key until you press Approve. It is free because the repository
     is public; if the repository is made private, check that the plan still offers it (#427). Leave "Prevent
     self-review" **off**: you are the only reviewer and you start the runs (#384).
   - **Deployment branches: only** `main`, `release-candidate`, `beta` and `alpha`.
3. Put the secret key into that environment, not into the repository secrets:
   `gh secret set G2ML_RELEASE_SECRET_KEY --env release < $HOME/g2ml-release.key`. Keep a safe copy somewhere private,
   then delete the file.
4. Add the printed entry (the public half only) to `web/_functions/update_keys.php` and commit it.

### Each release

1. In `web/_functions/version.php`, set the version and raise `G2ML_BUILD` above the build of every earlier release on
   any branch. It never restarts (D-139). The first release needs build 2 or higher.
2. Get that commit onto the branch: `main` for `1.4.0`, `release-candidate` for `1.4.0-rc.1`, `beta` for
   `1.4.0-beta.1`, `alpha` for `1.4.0-alpha.1`.
3. **Actions → "🚀 Create Release" → Run workflow** on that branch. Type the same version and build number, and the
   oldest version that may upgrade straight to this one.

The run stops if anything disagrees: another branch, a commit that is no longer the newest one, a version or build
that differs from the code, a build number already used, or a commit that does not come after the last release of the
same channel. The tag is `v<version>+build<N>`.

Each run waits for your approval before the build job starts. If the branch moves while it waits, the run stops; start
a new one.

The release carries the zip, `release-manifest.json`, its `.sig`, and a copy of the signed channel list. The newest
version in each channel is in `channels.json` and `channels.json.sig` on the release tagged `update-index`.

### When a run fails

- **A draft release was left behind:** nothing was published. Delete the draft, then start a new run.
- **The release is published but the channel list was not updated, or only one of its two files was** (the run says it
  "does not match what was signed"): until repaired, copies refuse the list and report that they cannot check for
  updates. Both files are also on the release just published. Download them and put the pair back:

  ```bash
  gh release download 'v1.0.0+build2' --pattern channels.json --pattern channels.json.sig --dir repair
  gh release upload update-index repair/channels.json repair/channels.json.sig --clobber
  ```

  Use the failed run's own tag. Never mix a `channels.json` from one release with a `.sig` from another.
- **The channel list is lost:** tick "start_channel_list" on the next run. The other channels show nothing until they
  are next released.

### Known limits

- **A channel branch that was reset or force-pushed cannot release again.** The run refuses a commit that does not come
  after the channel's last release, and there is no override. Bring that release's commit back into the branch (merge
  it) instead.
- **A new signing key needs a release on every channel first.** The key must be trusted by the last release of each
  channel in the published list. Add the new key beside the old one, release every channel that has one (signed with
  the old key), and only then change the secret. The workflow signs with **one** key (the comment in
  `update_keys.php` now says the same). Afterwards destroy your private backup of the old secret key.
- **A stolen key must be revoked by the GitHub upload, and the upload refuses copies marked `install-button`.**
  In this order: (1) on each such copy press *Go back to the GitHub upload* on its Updates screen (or delete
  `_auth_keys/.update-mode` by SFTP); (2) nobody presses *Prepare* or *Install* there until the revocation has
  arrived; (3) then run the upload. Details: [UPDATES.md](UPDATES.md), "A lost or stolen key".
- **If the old key is lost, that check can never pass.** The only way past is to delete the `update-index` release and
  tick "start_channel_list". Copies must then get the new key by the GitHub upload.

The paths that are never uploaded or put in a release are in `web/_functions/protected_paths.txt`. Change them there
only. They include `.env` files.

## 🔍 Environment Detection

A test copy takes its environment from where it runs; any other copy from the web
address (see
[🏷️ How the software knows which copy it is](#️-how-the-software-knows-which-copy-it-is);
the code is `web/_functions/environment.php`).

| Copy or address | Environment | Debug output for a global administrator | Sign-in cookie |
| --- | --- | --- | --- |
| 🟡 `alpha` copy or test address | Alpha | ✅ Always | `G2ML_SESSION_ALPHA`, Secure over HTTPS |
| 🟠 `beta` copy or test address | Beta | ✅ Always | `G2ML_SESSION_BETA`, Secure over HTTPS |
| 🟣 `rc` copy or test address | Release candidate | ✅ Always | `G2ML_SESSION_RC`, Secure over HTTPS |
| 🖥️ `localhost` / `127.0.0.1` / `*.local` (no port number, no test part) | Local development | ✅ Always | `G2ML_SESSION`, not Secure |
| 🟢 Everything else | Production | 🔸 Only with `?debug=true` in the address | `G2ML_SESSION`, Secure |

### 🐛 Who sees debug output

On **every** address, the debug panel (PHP version, database statements) and
any error details on screen are shown only to a signed-in **global
administrator** ([decision D-011](decisions/D-011-debug-panel-global-admin.md)).
Everyone else sees a normal page. The check is made against the database
whenever debug output is asked for (always on alpha, beta, rc and local addresses;
on the live site only with `?debug=true`), so if the database is down, or an
error happens before the sign-in has been checked, nobody sees any details. Errors are still logged
(`tblErrorLog`, or the server's PHP error log).

The setting lives in `web/_functions/debug_access.php`. Each web root also has
a `.user.ini` (for PHP running as CGI or FastCGI) and `.htaccess` lines (for PHP
inside Apache) that keep errors off the screen from the first line of a request.
PHP may take a few minutes to notice a new or changed `.user.ini`.

### 💻 Debug output in local development

1. 🗄️ Set up a local database and create a global administrator (the setup
   wizard does this).
2. 🔑 Sign in as that administrator. The panel then appears on the next page.
3. 🔢 If your address has a port number (for example `localhost:8000`), the site
   treats it as production: add `?debug=true`. The sign-in cookie is then marked
   "secure", which some browsers refuse over plain `http`.
4. 📋 To read an error that happens before anyone can be recognised (for example
   a broken credentials file), look in the PHP error log. It is never shown on
   the page.

## 🗄️ Database Setup

### 🆕 New Installation

**Follow [INSTALL.md](INSTALL.md)** for the steps and their checks. What the
setup wizard imports into the database you name (any name), listed here for
reference. No migration is part of a new installation.

1. 🚨 The database's collation is checked first — see below
2. 📋 All **25** schema files from `web/_sql/schema/`, in filename order
3. 🔧 Both stored procedures from `web/_sql/procedures/`
   (`sp_generateShortCode.sql`, `sp_lookupShortURL.sql`)
4. 🌱 All **105** seed files from `web/_sql/seeds/`, in order — the
   numbering is not continuous: `001` through `023` run in sequence, then
   eighty-two later additions sit outside that run, `029_linkspage_privacy_translations.sql`,
   `057_form_rate_limit_settings.sql`,
   `058_truthful_marketing_translations.sql`,
   `059_link_destination_translations.sql`,
   `064_linkspage_avatar_icon_translations.sql`,
   `065_linkspage_manage_error_translations.sql`,
   `066_org_members_unknown_action_translation.sql`,
   `067_dashboard_access_translations.sql`,
   `068_small_fixes_translations.sql`,
   `069_home_meta_description_translation.sql`,
   `070_offline_page_translations.sql`,
   `071_form_feedback_translations.sql`,
   `072_accessibility_translations.sql`,
   `073_linkspage_layout_translations.sql`,
   `074_destination_check.sql` and
    `075_linkspage_announcement_translations.sql`,
   `076_shared_g2my_codes_translations.sql`,
   `077_deletion_link_choice_translations.sql`,
   `079_staff_link_switch_translations.sql`,
   `080_erasure_complete_translations.sql`,
   `081_dead_link_page_translations.sql`,
   `082_plans_and_pricing_translations.sql`,
   `083_api_plan_access_translations.sql`,
   `084_link_limit_translations.sql`,
   `085_visitor_limit_translations.sql`,
   `086_statistics_window_translations.sql`,
   `087_captcha_translations.sql`,
   `089_error_page_translations.sql`,
   `090_daily_click_counts_translations.sql`,
   `091_data_export_write_translations.sql`,
   `092_timed_jobs_screen.sql`,
   `093_unfinished_controls.sql`,
   `094_privacy_retention_translations.sql`,
   `095_breach_key_pause_translations.sql`,
   `096_cookie_choice_translations.sql`,
   `097_email_confirmation_translations.sql`,
   `098_old_record_periods.sql`,
   `099_contact_messages.sql`,
   `100_user_time_zone_translations.sql`,
   `102_timed_jobs_problem_notice.sql`,
   `103_masked_log_address_words.sql`,
   `104_checking_page_countdown.sql`,
   `106_display_settings_translations.sql`,
   `107_security_record_words.sql`,
   `108_test_copy_warning.sql`,
   `109_sign_up_terms_translations.sql`,
   `110_test_gate_translations.sql`,
   `111_cookie_list_translations.sql`,
   `112_session_signout_org_link_words.sql`,
   `113_accessibility_statement_translations.sql`,
   `114_display_help_words.sql`,
   `115_data_export_contents_words.sql`,
   `116_signin_length.sql`,
   `117_policy_storage_words.sql`,
   `118_captcha_settings_words.sql`,
   `119_data_download_copy_words.sql`,
   `120_terms_next_sign_in_words.sql`,
   `121_test_copy_values_words.sql`,
   `122_org_choice_organisation_words.sql`,
   `123_test_signin_choice.sql`,
   `124_followups_sign_out_and_devices_words.sql`,
   `126_expiry_and_signout_words.sql`,
   `127_maintenance_mode.sql`,
   `128_cuercode_staff_words.sql`,
   `129_privacy_direct_contact_words.sql`,
   `130_upgrade_notice_words.sql`,
   `131_updates_screen_words.sql`,
   `132_org_choice_unnamed_words.sql`,
   `134_erasure_and_contact_wording.sql`,
   `135_leaked_password_check.sql`,
   `136_maxmind_credit.sql`,
   `137_product_name_spelling.sql`,
   `138_help_lookup_wording.sql`,
   `139_session_cookie_wording.sql`,
   `140_link_erasure.sql`, `141_emergency_access_words.sql`,
   `142_global_admin_page_words.sql`, `143_link_creates_limit.sql`,
   `144_api_key_notice_words.sql`,
   `145_api_write_scope_words.sql`,
   `146_invitation_limits.sql` and
   `147_create_unknown_words.sql` (see the table below for what each one adds). Importing "in order" means by filename, so a plain
   `for f in web/_sql/seeds/*.sql` loop picks up all 105 without needing to
   know about the gaps in the numbers.

> 📝 Counts as at 2026-12-25: 25 schema files, 2 stored procedures, 105 seeds,
> 48 migrations (each with an undo file). Import order is schema → procedures → seeds, which is the
> order `.github/workflows/ci.yml` uses. (Seed `023` and migration `021`, the
> LinksPage feature registry, were added on 2026-09-21; seeds `029`, `058`,
> `059`, `064`, `065`, `066`, `067`, `068`, `069`, `070`, `071`, `072`, `073`, `074`, `075`, `076`, `077`, `079`, `080`, `081` and `082` were added later still, outside the 001-023 run —
> see below. Seed `057`, schema `044` and migration `043`, the form
> rate-limit table, were added for #212 — see below. Migration `044` and seed
> `076`, the shared g2my.link codes, were added for #289 — see below. Seed `077` and migration
> `045`, the link choice on account deletion, were added for #246 — see below.
> Seed `079` and migration `046`, the staff screen for switching links off, were
> added for #325 — see below.)
> Migration `048` and seed `081`, the pages for links that do not open, were
> added for #290 — see below.
> Seed `082`, the words about plans and limits, was added for #209.
> Seed `084`, the words about the limit on switched-on links, was added for #327.
> Seed `087`, the CAPTCHA messages, was added for #334.
> Seed `093`, the confirmation-link limit and the words for #293, was added for #293.
> Seed `094`, the Privacy Policy's retention wording, and migration `052`, which
> switches the clean-up on at launch, were added for #253.
> Seed `095`, the words about paused API keys, was added for #344.
> Seed `097`, the words about confirming an e-mail address before signing in, was
> added for #350.
>
> Seed `098`, the periods for deleting old records and their words, was added for #346.
>
> Seed `104`, the safety check page's 30-second countdown and its Stop button, was added for #337.
> Seed `083`, the plan and role rules for API access, was added for #328.
> Seed `085`, the Privacy Policy words about attempt records, was added for #332.
> Seed `086` and migration `049`, the statistics each plan shows, were added for #259.
> Seed `080` and migration `047`, the erasure wording and the organisation
> choice on account deletion, were added for #247 — see below.
>
> Schema `050`, migration `050` and seed `090`, the daily click counts, were added for #256.
>
> Seed `092`, schema `045` and migration `051`, the staff Timed Jobs page and the
> record of runs, were added for #178.
>
> Schema `055` and migration `053`, what each test copy has changed, were added for #158.
>
> Schema `057`, migration `057` and seed `110`, who may use each test copy, were added for #357.
>
> Migration `058` and seed `116`, "Keep me signed in" and how long sign-ins last, were added for #368.
>
> Migration `059` and seed `122`, which organisation an organisation answer is about, were added
> for #379. Seed `125` belongs to a branch not yet merged.
> (Seeds `114` and `115` belong to other branches not yet merged.)
>
> Seed `123`, how people sign in on each test site (three settings and their
> words), was added for #158. It needs no migration of its own. Seeds `121` and
> `122` belong to other branches not yet merged.

#### 🚨 The collation check — do this first, every time

```sql
SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA
WHERE SCHEMA_NAME = 'mwtools_Go2MyLink';
```

It must return `utf8mb4_unicode_ci`. If it does not:

```sql
ALTER DATABASE `mwtools_Go2MyLink`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

**Why.** `web/_sql/schema/000_create_database.sql` asks for the right collation,
but it uses `CREATE DATABASE IF NOT EXISTS`. If the database already exists —
which it will, because on shared hosting you have to create it through the
control panel first — that statement does nothing at all, and the database
keeps whatever collation the host chose.

The tables are unaffected: every `CREATE TABLE` names its own collation. The
**stored procedures** are the problem. A variable declared inside a stored
procedure inherits the database's collation, so when a procedure created from
files older than #196 compares its candidate code against the `shortCode`
column under a different utf8mb4 collation (`utf8mb4_0900_ai_ci`, say),
MySQL refuses with "illegal mix of collations". Before #197, that error was
swallowed by the procedure's own error handler, so the only symptom anyone
saw was:

> Failed to generate a unique short code. Please try again.

Every attempt to create a link with a generated short code fails (a custom
alias is not affected — it is inserted directly and never calls the
procedure). Before #197, nothing was written to any log that explained it;
both procedures now let a real MySQL error reach `dbCallProcedure()`
(`web/_functions/db_query.php`), which logs it. This was measured, not
guessed: with the wrong collation the integration suite scores 182 passed /
25 failed; with the right one, 207 passed / 0 failed. See #196 and #197. The
current procedure files state `COLLATE utf8mb4_unicode_ci` explicitly on
every comparison that needs it (see their own headers) and no longer swallow
a genuine error, which is why re-importing them below still matters even
after the database itself is fixed.

**On an EXISTING database**, instead of the `ALTER DATABASE` above, you can
run `web/_sql/migrations/042_database_collation.sql` — the same statement,
committed as a migration so it is part of the repeatable upgrade path. Either
way, **afterwards re-import both stored procedure files**
(`sp_generateShortCode.sql`, `sp_lookupShortURL.sql`): a stored procedure
keeps the collation that was current when it was created, not the database's
current one, so correcting the database alone does not correct a procedure
already created under the old default.

⚠️ **Run migration `064` first** (and `044` and `046` before it): without its column the import of
`sp_lookupShortURL.sql` stops with `Unknown column 'run_migration_064_first.erasedAt'` and the old
procedure is left in place. See "Migration `064`" below.

**Re-import both procedure files on every existing database at least once
(#196), even one whose collation check above already returns
`utf8mb4_unicode_ci`.** The files themselves changed, independently of the
database's collation: every comparison between a variable and a table
column now states `COLLATE utf8mb4_unicode_ci` explicitly, on the variable
side, as a second safeguard. A database that has never re-imported these
two files since #196 does not have that safeguard yet, whatever the
collation check says — the "If it does not" step above only re-imports
them as a side effect of fixing a wrong collation, so a database that was
never wrong needs this done directly.

#### 🌱 Seeds that must also be applied to an EXISTING database

These add user-visible text. Without them the affected screens show translation
key names instead of words, or the English built into the code where the sentence
is fetched with `g2ml_words()` (the last column says which for the seeds checked):

| Seed | What it adds | Consequence if skipped |
|---|---|---|
| `021_missing_ui_translations.sql` | 5 strings that were used but never translated | The homepage browser tab reads `home.title`; four screen-reader labels read out their key names |
| `022_help_translations.sql` | Every word of the in-app Help section (367 rows) | All five `/help` pages display key names instead of text |
| `029_linkspage_privacy_translations.sql` | 8 strings: the Privacy Policy's new "LinksPage Data" subsection, plus one warning line on the Delete Account page and one list item on the Export page (#219) | The Privacy Policy page shows raw key names (e.g. `legal.privacy_s2_linkspage_title`) instead of English in that subsection; the Delete/Export pages show `delete.warning_linkspages`/`export.includes_linkspages` instead of English |
| `057_form_rate_limit_settings.sql` | The three `security.*_max_per_ip_per_hour` settings that cap registration, contact-form and password-reset attempts (10/5/5 — owner decision 43, #243), plus six texts: the sign-up limit message, the "cannot process this form" message and four lines of the Privacy Policy (#212) | The settings row and its admin-screen description are missing, but `getSetting()` still falls back to each call site's own hard-coded default, so the limits still apply; the refusal messages and the new Privacy Policy lines show key names (for example `register.error_rate_limit` and `legal.privacy_s7_forms`) instead of English |
| `058_truthful_marketing_translations.sql` | 6 strings: corrected wording for the homepage, features and about pages' security and analytics descriptions, so they no longer promise two-factor authentication or SSO and describe geographic data as available "where enabled" rather than for every visitor (#210) | The homepage, features page and about page show `home.feature_secure_desc_v2` and the other five new key names instead of English |
| `059_link_destination_translations.sql` | 3 strings: the dashboard edit-link destination-check error messages (invalid URL, our own short domain, blocked/internal host), now shared with create and the API through one function (#205) | The dashboard edit-link page shows the raw key names `links.error_destination_invalid_url`/`links.error_destination_own_domain`/`links.error_destination_blocked_destination` instead of English |
| `064_linkspage_avatar_icon_translations.sql` | 4 strings: the avatar and per-link icon fields' help text on the LinksPage create/edit pages, plus the two save-time error messages shown when one of those addresses is not https:// (#221, #273) | The two help texts show `linkspage.avatar_url_help`/`linkspage.item_icon_help` instead of English, and a refused save shows `linkspage.avatar_url_https_error`/`linkspage.item_icon_https_error` instead of a readable error |
| `065_linkspage_manage_error_translations.sql` | 41 strings: every OTHER error message the LinksPage admin dashboard's create/edit/delete/reorder/upload backend (`web/_functions/linkspage_manage.php`) can show — reserved/invalid slugs, page and item field validation, the per-plan page limit, the per-page item cap, ownership/not-found checks, and the custom-HTML editor's save/upload errors (CX-01, #218). The two save-time "must be https://" errors for the avatar and per-link icon fields are NOT in this seed — they are in `064` above, since they were already translated before CX-01 | Every one of those messages shows its raw `linkspage.error.*` key name (e.g. `linkspage.error.slug_reserved`) instead of readable English |
| `066_org_members_unknown_action_translation.sql` | 1 string: the Organisation Members page's "Unknown action." message, shown when a posted `action_type` matches none of the CSRF form names the page knows how to build — a branch the #147 fix added, which the page did not have before (#147 review round 2) | The Organisation Members page shows the raw key name `org.members_error_unknown_action` instead of "Unknown action." when this happens |
| `067_dashboard_access_translations.sql` | 10 strings: the "access refused" screen that six dashboard pages (API Keys, Custom Domains, Members, Invite Member, Organisation Settings, Short Domains) now share — a heading, a line of explanation and a button for someone with no organisation yet ("You are not in an organisation yet", "Create an organisation"), a heading and a button for someone who belongs to one but may not manage it ("Access Denied", "Back to Dashboard"), and the five pages' own refusal messages, which used to be English-only (#279) | Those six pages show raw key names such as `access.denied_heading` and `org.members_error_forbidden` instead of English when somebody is refused |
| `068_small_fixes_translations.sql` | 9 strings for the #284 fixes: the new legal hub page at `/legal` (title, description and introduction), the LinksPage editor's "Link deleted." and "Link saved." messages, the "Expired" and "Scheduled" badges on My Links, and My Links' "Prev" and "Next" page buttons (#284) | The `/legal` page shows `legal.hub_title` and the other key names; the LinksPage editor shows `linkspage.item_saved`/`linkspage.item_deleted` after saving or deleting a link; My Links shows `links.status_expired`/`links.status_scheduled` and `links.page_prev`/`links.page_next` |
| `069_home_meta_description_translation.sql` | 1 string: the home page's own search and sharing description ("Shorten long web addresses for free, with no account needed. …"), which used to be the three-word tagline (#282) | The home page's description, in search results and in link previews on social media, reads `home.meta_description` |
| `070_offline_page_translations.sql` | 3 strings: the title, message and "Try again" button of the offline page at /offline on go2my.link and the dashboard, which the service workers show when the network is down (#283) | The offline page shows its built-in English instead (it never shows key names), so it cannot be translated |
| `071_form_feedback_translations.sql` | 5 strings for #286: the "Working…" label buttons show while a form is being sent, the Organisation Members page's new role list label, "Change role" button and its confirmation, and the LinksPage list's confirmation before unpublishing a page (#286) | Busy buttons and the screen-reader announcement say `common.working`; the Members page shows `org.members_change_role_button` and its confirm box shows the key name; the Unpublish confirm box shows `linkspage.unpublish_confirm` |
| `072_accessibility_translations.sql` | 3 strings for #287: the screen-reader notice "(opens in a new tab)" on links that open a new tab, the "Copied!" label of copy buttons, and the end of the cookie banner's link name ("… about our cookie policy") | Screen readers hear `common.opens_new_tab` on new-tab links; copy buttons say `common.copied`; the cookie banner's link is named with the key `cookie.learn_more_suffix` |
| `073_linkspage_layout_translations.sql` | 1 string: "Profile picture", the alt text of an uploaded LinksPage avatar (#287) | Nothing a visitor sees breaks: the renderer falls back to the English words when the translation is missing |
| `074_destination_check.sql` | The setting `redirect.enforce_destination_check` (off) and 3 strings for #308: the refusal page's title and message, and the info page's "destination is not valid" line. The setting decides whether a short link that fails the stricter link check is refused when followed | Nothing a visitor sees breaks: until it is applied the setting counts as off, and the code's own English is used. Apply it before you switch the setting on |
| `075_linkspage_announcement_translations.sql` | 33 strings for #320: the lnks.page home page, and the Lnks.Page mentions on go2my.link (home, features, pricing, help and the footer) | The go2my.link home, features, pricing and help pages, and the footer on every main-site and dashboard page, show key names such as `footer.linkspage`; the lnks.page home page shows its built-in English instead |
| `076_shared_g2my_codes_translations.sql` | 1 string for #289: a paragraph on the Short Links help page saying that each ending on g2my.link is used once by anybody, organisation members included, and that an organisation with its own verified short web address has its own set of endings | Nothing breaks: the help page shows the English written in the page itself |
| `077_deletion_link_choice_translations.sql` | 20 strings for #246: the choice of what happens to short links on the Delete Account page, the sentence describing it (also used in the confirmation email), the corrected warning line and Privacy dashboard card, and two Privacy Policy retention texts (new legal wording, needs the owner's review) | The Delete Account page, the Privacy dashboard and the Privacy Policy show key names instead of words |
| `079_staff_link_switch_translations.sql` | 56 strings for #325: the staff "Find a Short Link" page, the menu entry, the notices an owner sees when staff have switched a link off, and the visitor wording for a disabled link | The staff page and its menu entry show built-in English or a key name; the disabled-link error page and My Links show key names such as `redirect.link_disabled_message` |
| `080_erasure_complete_translations.sql` | 33 strings and 3 settings for #247: the Privacy Policy's account-data and short-links retention rows (what erasure removes and keeps, D-030, D-039, D-040, D-041), the Delete Account page's new lines and its organisation question (D-031), the one-off organisation-choice page and its e-mail (D-040); the settings `gdpr.org_choice_wait_days` (30), `gdpr.org_choice_send_retry_days` (7) and `security.org_choice_max_per_ip_per_hour` (10). New legal wording, needs the owner's review | The Privacy Policy, the Delete Account page, the organisation-choice page and its e-mail show key names instead of words; without the settings the code uses the same defaults |
| `081_dead_link_page_translations.sql` | 32 strings for #290: the g2my.link pages for a link that does not open or cannot be looked up, the safety check page, and three corrected help paragraphs; also new descriptions for the settings `redirect.fallback_url` and `redirect.fallback_delay` | The g2my.link pages show the English written in the code; the three help paragraphs on the Short Links and Click statistics help pages show key names |
| `082_plans_and_pricing_translations.sql` | 21 strings for #209: the pricing page (the Free plan and "paid plans are coming", no prices), the corrected words about teams, custom domains, the country breakdown and the API's request limits, and the plan-limit messages that no longer ask anybody to upgrade | The pricing, features, about and help pages and the plan-limit messages show key names |
| `083_api_plan_access_translations.sql` | 19 strings for #328 (owner decision D-025): the message given when a plan has no API access or cannot be checked, the API Keys page's notice and empty state, the "Owner has left" and "Owner is not an administrator" key statuses, the refusal to make a key for a non-administrator, and two paragraphs on the API help page | The API Keys page and the API help page show key names such as `apikeys.plan_heading`; the API's own messages fall back to English |
| `084_link_limit_translations.sql` | 8 strings for #327: the pricing and help sentences about the limit on switched-on links (now covering people without an organisation and switching a link back on), and the refusal messages | The pricing page, two help paragraphs and the new limit messages show key names |
| `085_visitor_limit_translations.sql` | 2 strings for #332: the Privacy Policy lines about attempt records, which now also cover failed sign-ins and the home page link form (new legal wording, needs the owner's review). The feature needs `tblFormAttempts` (migration `043`) | Those two Privacy Policy lines show key names |
| `086_statistics_window_translations.sql` | 16 strings for #259: the notes on the Analytics page, the labels of the click figures on the dashboard and links, the pricing, help, marketing and data download sentences about the 30-day statistics window and country figures | Those pages show key names |
| `087_captcha_translations.sql` | 3 strings for #334: the CAPTCHA messages for no answer, a wrong answer, and a check that could not be made | Some of the forms that use the CAPTCHA show a key name (the home page form's messages); the others show the English built into the code |
| `089_error_page_translations.sql` | 6 strings for #292: the words on the page shown when a request cannot be finished, and on the "temporarily unavailable" page. No table change | Both pages show the English written in the code |
| `090_daily_click_counts_translations.sql` | 7 strings for #256: four help paragraphs that said or implied clicks from visitors who asked not to be tracked were not counted, the note under the Analytics page totals, and two Privacy Policy lines saying such a click is added to the day's total only (new legal wording, needs the owner's review); it also rewrites the descriptions of `retention.activity_log_purge_days` and `retention.batch_size`. The feature needs `tblDailyClickCounts` (migration `050`) | The help page, the Analytics page note and those two Privacy Policy lines show key names |
| `091_data_export_write_translations.sql` | 1 string for #311: the message given when a data export file cannot be saved | The Export page shows the key name `export.error_write` instead of the message |
| `092_timed_jobs_screen.sql` | 4 settings and 177 strings for #178: `cron.trigger_method` (which method starts the timed jobs), `cron.dispatch_token_hash` and `cron.dispatch_token_created_at` (the token made on the staff page, stored only as a hash), `cron.stale_warning_hours` (3), and every word of the staff page `/staff/timed-jobs` and its menu entry. Switches nothing on | The staff page shows key names, and the warning period is not shown on it (it falls back to 3 hours) |
| `093_unfinished_controls.sql` | The setting `security.verify_resend_max_per_ip_per_hour` (5) and the words for #293: the page that sends a new confirmation link (and a profile button that #350 removed), error messages that say what to do next, messages under form fields, and the analytics notices. No table change | The limit still applies (the code falls back to 5); the new page and messages show the English built into the code |
| `094_privacy_retention_translations.sql` | 41 strings for #253: the Privacy Policy's retention table and its IP address line, with the numbers filled in from the clean-up's own settings and a different wording when the clean-up or account erasure cannot run, or records are deleted. The wording needs legal review (D-014). No table change | The Privacy Policy shows key names in Section 2.2 and Section 7 |
| `095_breach_key_pause_translations.sql` | 37 strings for #344: the API's answer to a paused key, the status on the API Keys page, the sentences on the breach response page (including those for a step that failed), and the message for a new password that could not be saved. No table change | The API and the two pages show the English built into the code |
| `096_cookie_choice_translations.sql` | 5 strings for #345: what the cookie banner says about the current choice and about a browser that asks not to be tracked, and the dashboard consent page's wording for a per-browser choice. No table change | The banner and the dashboard consent page show key names instead of those sentences |
| `097_email_confirmation_translations.sql` | The setting `security.verify_resend_cooldown_seconds` (900) and 8 strings for #350: the sign-in refusal for an unconfirmed address, the registration message when the confirmation e-mail was not sent, the resend page's answer, the message when an address cannot be confirmed, the API's answer and the API Keys status for such an account's keys, and a help question and answer. No table change | The wait still applies (the code falls back to 900 seconds); those places and the API show the English built into the code |
| `098_old_record_periods.sql` | 3 settings and 40 strings for #346: how long fault records (90 days), unaccepted invitations (30 days after expiry) and cookie choice records (6 years) are kept, with the staff page and Privacy Policy words. **Where the clean-up is already on, its next run deletes what is older; this cannot be undone** | Nothing new is deleted, and the Privacy Policy and the Timed Jobs page show key names |
| `099_contact_messages.sql` | The setting `retention.contact_message_months` (12; 0 = never) and the words for #352: the contact page, the staff Contact Messages page, the Timed Jobs page and the Privacy Policy (legal review needed). Apply with migration `055` | Saved messages are never deleted. The new words show the English built into the code, except the menu entry and the two Privacy Policy lines, which show key names |
| `100_user_time_zone_translations.sql` | 20 strings for #353: which time zone each date on screen or in a date box is in, the messages for a date that cannot be used, the UTC notes on Analytics, its download, the data export page, public link information and the Help pages. No table change | Those places show the English built into the code, except the Analytics table's period heading, which shows a key name |
| `102_timed_jobs_problem_notice.sql` | The setting `cron.problem_email_sent_at` (empty) and 12 strings for #342: the e-mail to global administrators when a timed job reports a problem, and the new warnings on the staff Timed Jobs page. No table change | The e-mail and the warnings show the English written in the code |
| `103_masked_log_address_words.sql` | #347: the Privacy Policy's retention rows for the activity log and invitations say that logs hold a shortened form of an email address. Replaces rows of `094` and `098`. No table change | The page keeps the older wording, which says the log holds the address |
| `104_checking_page_countdown.sql` | 5 strings for #337 (D-074): the Stop button on the safety check page and its words without JavaScript. Changes the setting `redirect.fallback_delay` from 5 to 30 only where value and default are both the old 5; a chosen number is kept. No table change | An existing database keeps its old countdown, and the new words show in the English written in the code |
| `106_display_settings_translations.sql` | 34 strings for #354: the Display settings page, its menu link and profile card, and four corrected sentences about cookies and local storage in the Cookie and Privacy Policies (new legal wording, needs the owner's review). The account column needs migration `054`. No table change | Those places show the English written in the code or key names |
| `107_security_record_words.sql` | #348: the Privacy Policy's retention rows for the activity log now say that security events (including failed sign-ins for addresses with no account) are recorded even with activity logging off or when the browser asks not to be tracked. Replaces three rows of `103`. New legal wording, needs the owner's review. No table change | The page keeps the older wording, which does not mention these records |
| `108_test_copy_warning.sql` | 2 strings for #158 (D-071): the red warning a global administrator sees when a test copy cannot read its own values. No table change | The warning shows in the English written in the code |
| `109_sign_up_terms_translations.sql` | 9 strings for #355: the two sign-up boxes and their messages, and the age statements in the Terms and Privacy Policy (new legal wording, needs review) |
| `110_test_gate_translations.sql` | 59 strings for #357: the test-site gate's sign-in page, the staff page `/staff/test-access`, the hand-over page `/test-sites`, their two menu entries and the API's answer for a key whose owner may not use a test site. Apply with migration `057`. No table change | Those places show the English written in the code, or key names in the menu |
| `111_cookie_list_translations.sql` | 42 strings for #349: the cookie and stored-file tables on the Cookie and Privacy Policies, and sentences on those pages corrected to match the code (new legal wording, needs review). No table change | Those places show the English built into the code |
| `112_session_signout_org_link_words.sql` | 7 strings for #351: the messages when other sessions cannot be signed out, and what the breach response page says about organisation-choice links. No table change | Those places show the English built into the code |
| `113_accessibility_statement_translations.sql` | 26 strings for #337: the accessibility statement page and its footer link. No table change | The page shows the English built into the code; the footer link shows a key name |
| `114_display_help_words.sql` | 2 strings for #354: the Help page's question and answer about display settings. No table change | That place shows the English built into the code |
| `115_data_export_contents_words.sql` | 25 strings for #366: what the data download holds and leaves out, on the Export page, the privacy dashboard and the "export ready" e-mail. No table change | Those places show the English built into the code |
| `116_signin_length.sql` | #368: the settings `security.signin_lifetime_days` (30) and `security.signin_lifetime_admin_hours` (24), a new description for `security.session_lifetime` (now only for sign-ins without the tick), and 38 strings: the "Keep me signed in" box, the staff page `/staff/sign-in-length` and its menu entry, the cookie list's three sentences about the new cookie, the test-site gate's links to the live site for a new password or confirmation link, and two rewritten sentences of `113` about sign-in times (help page and accessibility statement). Apply with migration `058`. No table change | The lengths use their starting values from the code (30 days, 24 hours); the new places show the English written in the code, or key names in the menu; the help page and statement keep saying the change is still to come |
| `117_policy_storage_words.sql` | 5 strings for #367: the Privacy and Cookie Policies say that a display choice saved while signed in is stored on the account whatever the cookie choice, and that sending the contact form makes activity records. Replaces three rows of `111`, including any edited by hand. New legal wording, needs the owner's review. No table change | Three places keep the older wording and the two new paragraphs show the English built into the code |
| `118_captcha_settings_words.sql` | The setting `captcha.provider` (empty) and 55 strings for #374: the staff page `/staff/captcha` for the CAPTCHA keys and the choice of service (D-107), and its menu entry. No table change | The page shows the English built into the code and the menu entry shows a key name; a choice made on the page is still saved |
| `119_data_download_copy_words.sql` | 4 strings for #371: what the Export page says on a copy that makes no data downloads, and the Timed Jobs page's sentence about stray download files. No table change | The Export page shows key names on such a copy; the Timed Jobs page shows the English written in the code |
| `120_terms_next_sign_in_words.sql` | 27 strings for #365 (D-095): the `/accept-terms` page that asks accounts with no acceptance of the Terms to tick both sign-up boxes, its menu entry, the answer a script gets meanwhile, and the API's message and the API Keys page's label for a key paused until its owner accepts. No table change | Those places show the English written in the code |
| `121_test_copy_values_words.sql` | 152 strings for #158: the staff page `/staff/test-copy`, where a global administrator on a test copy sees, changes and resets that copy's own values, and its menu entry (test copies only). No table change | The page shows the English built into the code; its menu entry shows a key name |
| `122_org_choice_organisation_words.sql` | 17 strings for #379 (D-113 to D-116, D-119): on the Delete Account page, what the organisation answer is about, that an answer was not saved, and what a waiting request will really do; on the organisation-choice answer page, what an answer or the deadline really did, including when somebody else has been a member since the question was asked, when the person has left the organisation, and when nothing records which organisation it was about. Apply with migration `059`. No table change | Some of those places show key names; the rest show the English built into the code |
| `123_test_signin_choice.sql` | #158 (D-057, D-072, D-111): the settings `auth.test_signin.alpha`, `auth.test_signin.beta` and `auth.test_signin.rc` (each `stay`; a choice already made is kept) and 34 strings: the staff page's part for choosing how people sign in on each test site, the test-site gate's go2my.link buttons, go2my.link's `/test-sites` page and the note on its sign-in page. No table change | Every test site keeps its own sign-in, and those places show the English written in the code |
| `124_followups_sign_out_and_devices_words.sql` | 44 strings for #372, #376, #377 and #380: the sign-out page `/logout` on the main site and the dashboard (it now shows a "Sign out" button), the signed-in devices page (its messages were English written in the code, plus a note on test sites), a staff-page warning about forms open while the anti-robot service is switched, the refusal when an organisation administrator tries to remove a global administrator, and the test-site staff page's messages about ending sign-ins and an unreadable choice. No table change | Those places show the English written in the code |
| `126_expiry_and_signout_words.sql` | #382: two strings, the message after a refused sign-out and the reason a test site without migration `058` lists and signs out no devices. No table change | Those two places show the English written in the code |
| `127_maintenance_mode.sql` | #383 (maintenance mode): the setting `maintenance.until` (0, no end time; added only when missing) and 7 strings for the maintenance page and the e-mail sent when an upgrade pause runs out. No table change | The page and the e-mail show the English written in the code, or for the e-mail the key names |
| `128_cuercode_staff_words.sql` | #359 and #362: the words of the staff page for one API key's per-minute limit, its menu entry, and two words of the find-a-link page. No table change | Those places show the English written in the code, or the key name in the menu |
| `129_privacy_direct_contact_words.sql` | D-152: the Privacy Policy sentence about who a browser contacts directly, without Redocly. New legal wording. No table change | Run before the new code is uploaded; if the rows are missing the page shows the English built into the code |
| `130_upgrade_notice_words.sql` | #383 (W9): the 3 strings of the dashboard banner for waiting upgrade steps. No table change | The banner shows the same words from the code |
| `131_updates_screen_words.sql` | #384 (U8): the setting `updates.install_button` (0, off; added only when missing) and the words of the dashboard's Updates screen, its menu entry and its e-mails. No table change | The screen shows the same words from the code, and the install button stays off |
| `132_org_choice_unnamed_words.sql` | #379: one sentence on the Delete Account page, `delete.org_not_stored_unnamed`, saying an organisation answer was not saved because the form did not say which organisation it asked about. No table change | The page shows the same words from the code |
| `134_erasure_and_contact_wording.sql` | #356 and #373: 11 new strings (names ending `_v2`) for the Privacy Policy account data, activity log and contact messages rows of Section 7, the Delete Account page's two lists of what is kept, and the cookie banner's "refused" sentence. They say what the code does, not more. New legal wording; the older rows stay, unused. Plain `INSERT IGNORE`; apply it before the code is uploaded | Without the rows the pages show the translation keys instead of the words |
| `135_leaked_password_check.sql` | #351 point 1, D-120: the setting `security.password_leak_check` (1, on; added only when missing), the refusal sentence and the Privacy Policy paragraph about the Have I Been Pwned service. New legal wording. No table change | The check is on and the sentences show the same words from the code |
| `136_maxmind_credit.sql` | #341, D-155: the credit line for the MaxMind GeoLite2 data, shown in Section 5 of the Copyright page. Plain `INSERT IGNORE`. No table change | The page shows the translation key in place of the credit |
| `137_product_name_spelling.sql` | #321, D-013: corrects the spelling `Lnks.page` to `Lnks.Page` on a database set up before the spelling sweep, in four places the earlier seeds never update: the Copyright page sentence `legal.copyright_s5_p2`, the name and description of the feature `linkspage.hide_branding`, and the "Powered by" footer line of the five system LinksPage templates. Each `UPDATE` matches only the exact old text, so wording or a template edited by hand keeps its changes. Safe to run again | The old spelling stays in those places; a fresh install shows the new one |
| `138_help_lookup_wording.sql` | #315: replaces two sentences of the Short Links help guide (`help.short_links.s8_p3` and `help.short_links.s9_item8`) that wrongly said the /info lookup only finds links made from the homepage without signing in. Each `UPDATE` matches only the exact old sentence, so wording edited by hand is kept. Safe to run again | The help guide keeps saying a link made while signed in is not found by the lookup |
| `139_session_cookie_wording.sql` | #369, D-159: the Cookie Policy's new sentence about when the session cookie is set. Plain `INSERT IGNORE`; apply it before the code is uploaded | The page shows the English built into the code |
| `140_link_erasure.sql` | #447: the setting `api.link_erasures_per_day` (500; a number you chose is kept), the label of the `urls:erase` permission, two help sentences and the staff page's words about an erased link. Apply it after migration `064` | The words show as translation keys; erasing still works, with a limit of 500 |
| `141_emergency_access_words.sql` | #456: the words for the staff page that gives an organisation a new administrator, its menu entry and e-mail, and the two dashboard warnings about global administrator accounts. Plain `INSERT IGNORE`. No table change | The page shows the English built into the code; the menu entry shows a key name |
| `142_global_admin_page_words.sql` | #457: the words for the staff page that adds and removes global administrators, its menu entry and e-mail; the dashboard's one-administrator warning now points at the page. Apply after `141`. No table change | The page shows the English built into the code; the menu entry shows a key name |
| `143_link_creates_limit.sql` | D-174: the setting `api.link_creates_per_hour` (1000; a number you chose is kept). #451: two sentences for the organisation pages | The limit is 1,000 anyway, and cannot be changed until the row exists; the two sentences show in English |
| `144_api_key_notice_words.sql` | #438: the words of the e-mails sent when an API key is made or withdrawn. Plain `INSERT IGNORE`. Apply before uploading the code | The e-mails use the same English built into the code |
| `145_api_write_scope_words.sql` | #441: the API help page's sentence for the `urls:write` permission, which now also switches links off and on and sets dates. The `UPDATE` matches only the exact old sentence, so wording edited by hand is kept. Safe to run again | The help page says less than the permission allows |
| `146_invitation_limits.sql` | #466: the four limits on organisation invitations (20 an hour and 50 a day, per organisation and per person; a number you chose is kept) and the words shown when one is reached | The same limits apply anyway, with the refusal messages in the English built into the code; the numbers and words cannot be changed until the rows exist |
| `147_create_unknown_words.sql` | #467: two sentences for the create forms when the database connection is lost while a link is being saved | Those two messages show the English built into the code |

All eighty-four are safe to run more than once and safe on a database that already has them.
Sixty-six are plain `INSERT IGNORE`. `057`, `074`, `080`, `092`, `093`, `097`, `103`, `107`, `116`, `117` and `140` use
`ON DUPLICATE KEY UPDATE`. The first six use it for settings in a way that keeps a value you chose, and add
their texts with `INSERT IGNORE`. `103`, `107` and `117` hold only texts and use it to replace them,
including any edited by hand: `103` six Privacy Policy texts, `107` three, and `117` three texts of `111`.
`116` uses it for one setting's description (its value is kept) and for two sentences of `113`.
`081` and `090` also rewrite the descriptions of two settings each and leave their values alone.
`104` adds its texts with `INSERT IGNORE` and changes only an untouched old countdown of 5 seconds.
`142` adds its texts with `INSERT IGNORE` and changes only the one-administrator warning, and only when it
is untouched.
`116` writes its settings with `ON DUPLICATE KEY UPDATE` on the description only (a length you chose is
kept), adds its texts with `INSERT IGNORE`, and replaces two texts of `113`.
`140` uses it for one setting's description only (its value is kept).
`137`, `138` and `145` add nothing: each only runs `UPDATE`, and only where the text is exactly the old text.

**Also re-import `004_linkspage_templates.sql` on an existing database (#287), after the new code is
uploaded.** Unlike the files above, it is not INSERT IGNORE: it refreshes the five system LinksPage
templates (their HTML and CSS) by their slug, so they gain a `<main>` landmark, readable colours and
long-word wrapping. Upload the code first: the new templates use two markers (`{{avatarAlt}}`,
`{{themeText}}`) that the old code would leave on the page. Any change made by hand to those five
system templates in the database is replaced; owners' own pages are untouched (they only choose a
template).

#### 🧩 Migration `021` — the LinksPage feature registry (needed on an EXISTING database)

`web/_sql/migrations/021_linkspage_feature_registry.sql` registers every
LinksPage extra (hiding the "Powered by" line, search and sharing controls,
statistics history and so on) and gives each of the four plans a value for it.
A fresh install gets exactly the same rows from seed
`023_linkspage_feature_registry.sql`, so it does not need this file. A
database installed **before** 2026-09-21 does (issue #216).

**Why it matters.** The code checks each LinksPage extra by looking up that
feature's row. When the row is missing, the check answers "no" on purpose, so
skipping this migration quietly takes every LinksPage extra away from every
plan, paid ones included. Short links, redirects and logins are not affected.

Do these three steps, in this order:

1. 🚨 **Before deploying the code, check that the three `billing.*` switches
   are still off.** This release fixes a bug that made these switches
   impossible to turn on. Because of the fix, a stored "on" value (`1`,
   `true`, `yes` or `on`) takes effect the moment the new code is live, so a
   forgotten "on" would quietly switch on the pricing engine or usage
   metering. No admin screen writes these settings, so only a direct database
   edit could have set one, but it takes one query to be sure:

   ```sql
   SELECT settingID, settingScope, settingScopeRef, settingValue
     FROM tblSettings
    WHERE settingID IN ('billing.pricing_engine_enabled',
                        'billing.usage_metering_enabled',
                        'billing.usage_event_log_enabled');
   ```

   Every row should show `settingValue` = `0`. No rows at all is also fine,
   because a missing setting counts as off. If a row is not `0`, ask the owner
   whether it was meant, and set it back to `0` before deploying unless they
   say otherwise. The background is in [DATABASE.md](DATABASE.md), section
   "Feature Registry for LinksPage", under "Before deploying LP-01".

2. **Run `web/_sql/migrations/020_pricing_engine.sql`, even if it has been
   run before.** It creates the tables that `021` writes to. On a database
   that already has those tables, run it anyway, for a second reason: it is
   the only file that corrects the stored description of the master switch
   `billing.pricing_engine_enabled`. The old description says that with the
   switch off "the new tables are completely inert". That stopped being true
   in this release, because the LinksPage checks read three of those tables
   whether the switch is off or on (see [DATABASE.md](DATABASE.md), section
   "Feature Registry for LinksPage"). Migration `021` does not touch settings,
   so it cannot correct it.

   A re-run only adds what is missing and refreshes descriptions. It never
   changes a switch's value or a plan value someone has edited. *(Checked on
   2026-09-21 against MySQL 8.4: re-running `020` on a fully migrated
   database kept every row count the same, left the switch at `0`, kept a
   plan value that had been changed by hand, and replaced the old
   description.)*

   ⚠️ **First, confirm that migration `019` has been applied.** A re-run of
   `020` depends on it:

   ```sql
   SHOW INDEX FROM tblSettings
    WHERE Key_name = 'UQ_setting_scope'
      AND Column_name = 'settingScopeRefKey';
   ```

   One row back means `019` is in place. No rows means it is not. Without
   `019`, the database cannot tell that a platform-wide setting already
   exists, so the re-run adds a second copy of each `billing.*` setting
   instead of updating the first one (seen in the same 2026-09-21 check).
   In that case run `web/_sql/migrations/019_settings_scope_dedupe.sql`
   first, **exactly once** (it is not safe to run twice; see the skip list
   under "Migration (from MWlink)" below), and then `020`.

   **After running `020`, check that the table exists:**

   ```sql
   SHOW TABLES LIKE 'tblTierFeatures';
   ```

   One row back means it is there. ✅ **MariaDB (Dreamhost) — fixed
   2026-09-21, issue #183:** migration `020` used to fail to create
   `tblTierFeatures` on MariaDB 11.4 (its generated column was refused); the
   fix swaps a `CAST` for a plain `TIMESTAMP` literal that both engines
   accept, confirmed by importing the full schema into a throwaway MariaDB
   11.4 container with 0 errors. `.github/workflows/mariadb-import.yml`
   checks the fresh-install form of this table (schema `036`) on MariaDB
   11.4 on every change under `web/` or `tests/`. It does not run migration `020`
   itself, and it is a warning check, not a required one — so a real install
   still needs the manual check above after running `020`. If the table
   is still missing after running `020` on a real install, that install most
   likely predates the #183 fix — pull the latest schema and migration files
   and re-run `020` before continuing. **If the table is still missing after
   running the current `020`** (the one with the `TIMESTAMP` literal, not the
   old `CAST`), stop and tell the owner rather than re-running it again —
   something else is wrong (a foreign-key or permission error, or a MariaDB
   point release nobody has tested), and repeating the same migration will
   not fix it.

3. **Run `web/_sql/migrations/021_linkspage_feature_registry.sql`.** It only
   adds rows, so it is safe to run more than once. A re-run refreshes each
   feature's description and never overwrites a plan value someone has
   changed since.

#### 🧩 Migration `043` — the form rate-limit table (needed on an EXISTING database)

`web/_sql/migrations/043_form_attempts.sql` creates `tblFormAttempts`, the
table registration, the contact form and forgot-password now use to count
attempts per IP address per hour (#212). A fresh install gets the same table
from schema `044_form_attempts.sql`, so it does not need this file. A
database installed before this change (#212) landed does, together with seed
`057_form_rate_limit_settings.sql` above.

**Why it matters.** Without the table, `g2ml_formRateLimitTake()`
(`web/_functions/form_rate_limit.php`) cannot count attempts and refuses every
one ("We cannot process this form just now") — registration, the contact form
and forgot-password all stop working — until this migration has run. Since
#332 the same table also counts failed sign-ins and links made on the home
page: without it the home page link form refuses every link, and the sign-in
page asks everybody for the CAPTCHA (when a CAPTCHA key is set). See owner action **A30** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

`CREATE TABLE IF NOT EXISTS` makes this migration safe to run more than
once, including on a database that already has the table.

#### 🧩 Migration `044` — organisation links share the g2my.link codes (needed on an EXISTING database)

`web/_sql/migrations/044_shared_g2my_codes.sql` (#289, owner decision D-003)
adds the column `tblShortURLs.sharedShortCode`, a unique key on it and a
check, then fills it in for the links that belong on g2my.link. A fresh
install gets the column, key and check from schema
`020_shorturls_categories_tags.sql`.

**What it fixes.** A member of an organisation with no verified short web
address of its own used to be given a `g2my.link/CODE` address that never
opened, because g2my.link only looked among the default organisation's links.
Now each code on g2my.link is used once across everybody: the default
organisation, people with no organisation, and members of organisations
without their own domain. The click is counted for the organisation that owns
the link, so it sees the link's statistics. An organisation with its own
verified **default** short domain keeps its own set of codes on that domain.

**Which existing links it puts on g2my.link.** Every default-organisation link
first (they are the ones that open there today, so they always keep their
code); then every link of an organisation with no verified, active, default
short domain — active links before disabled ones, oldest first. When two
organisations hold the same code, the first in that order gets it, and the
migration **prints a list of the links it left out**, each beside the link
that holds the code. None of those links opened on g2my.link before either,
so nothing that worked stops working, but each needs a decision: a new code,
or a short domain for its organisation. Links on an organisation's own domain
are untouched and keep opening there.

**Order on an existing database — it matters:**

1. Run `044_shared_g2my_codes.sql`. Read the "links left off g2my.link" list
   it prints (expected: no rows) and the "mismatched codes" count
   (expected: 0).
2. Deploy the new code (the new `createShortURL()` writes the column, so the
   column must exist first).
3. Re-import **both** stored procedures, `sp_generateShortCode.sql` and
   `sp_lookupShortURL.sql`. The new redirect lookup reads the column, so it
   must not be imported before step 1. **It now also needs migrations `046` and
   `064` first** (in that order, 064 last): until they are in, import only
   `sp_generateShortCode.sql` here and `sp_lookupShortURL.sql` after `064`.
4. Run `044` once more. It is safe to repeat: it only fills in rows whose
   column is still empty, and skips a code that is already taken. This picks
   up any default-organisation link the old code created between steps 1
   and 2 (the old code does not fill the column in, so such a link would
   answer "not found" on g2my.link until this step).
5. Apply seed `076_shared_g2my_codes_translations.sql` (one help paragraph).

**Check it worked:** follow one default-organisation link and one link made by
a member of an organisation without its own domain on `g2my.link`; both should
open. Then `SELECT COUNT(*) FROM tblShortURLs WHERE orgHandle = '[default]' AND
sharedShortCode IS NULL;` should be `0`.

It needs no special database privileges: no stored procedure, trigger or
function, just `ALTER TABLE`, `UPDATE` and `SELECT`. Tested on MySQL 8.4 and
MariaDB 11.4.

It works on the database that is **selected** when it runs (phpMyAdmin: the
one chosen on the left; the `mysql` program: the name after the options),
whatever that database is called; it no longer switches to
`mwtools_Go2MyLink` by name (#317). It stops before changing anything when the
selected database is not a Go2My.Link one.

#### 🧩 Migration `045` — the link choice on deletion requests (needed on an EXISTING database)

`web/_sql/migrations/045_deletion_link_choice.sql` adds the column
`tblDataDeletionRequests.linkChoice`, which records what a person wants done
with their short links when their account is erased (#246, owner decisions
D-017 and D-021). Requests already waiting get `off`. A fresh install gets the
column from schema `034_legal_compliance.sql`, so it does not need this file.

**Run it, and seed `077_deletion_link_choice_translations.sql`, before
uploading the code.** The new code reads and writes the column. Without it the
privacy pages cannot list or record requests and the scheduled erasure job
cannot run. The migration checks for the column first, so it is safe to run
more than once. See owner action **A32** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### 🧩 Migration `046` — the staff block on short links (needed on an EXISTING database)

`web/_sql/migrations/046_staff_link_switch.sql` adds the columns
`staffDisabledAt`, `staffDisabledByUserUID`, `staffDisableReason` and
`staffPreviousIsActive` to `tblShortURLs`, and the check
`CK_url_staff_disabled_off`, which refuses any attempt to switch on a link
while staff have it switched off (#325, owner decisions D-023 and D-026). No
existing link changes. A fresh install gets all of it from schema
`020_shorturls_categories_tags.sql`, so it does not need this file.

**Do migration `044` first** (owner action **A33**): the procedure re-imported
below also reads its `sharedShortCode` column. **Then run `046`, then `064`
(the procedure now needs its column too: 064 first, then the import), re-import
`web/_sql/procedures/sp_lookupShortURL.sql`, seed
`079_staff_link_switch_translations.sql`, and upload the code.** My Links, link
editing and switching off, the link information page, the staff page and account
erasure use the new columns, so without them they fail. The migration checks for
each part first, so it is safe to run more than once. It changes
`tblShortURLs`, so run it at a quiet time. See owner action **A34** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### 🔗 Migration `048` — links that do not open show a page (needed on an EXISTING database)

`web/_sql/migrations/048_default_org_dead_link_page.sql` clears the fallback
address `https://go2my.link` that older installs gave the default organisation
(#290, owner decision D-006). While it is there, a short link that does not
exist, has expired or is switched off sends the visitor to the homepage with no
explanation. Any other address an owner set is kept, and no other organisation
is changed. A fresh install does not need it (seed
`002_default_organisation.sql` now stores no address). It is safe to run more
than once. Apply seed `081_dead_link_page_translations.sql` at the same time.
The setting `redirect.fallback_url` is not changed: it is where a bare
g2my.link visit, with no code, goes.

**Check it worked:** open `https://g2my.link/` followed by a code that does not
exist. A "Link Not Found" page should show, with status 404.

See owner action **A36** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### 🧩 Migration `047` — what happens to an organisation when its only member is erased (needed on an EXISTING database)

`web/_sql/migrations/047_deletion_org_choice.sql` adds five columns to
`tblDataDeletionRequests` and one each to `tblOrgShortDomains`,
`tblOrganisations` and `tblShortURLs` (#247, owner decisions D-031, D-039,
D-040, D-041). It changes `tblShortURLs`, so run it at a quiet time:

- `orgChoice`: the person's answer, remove or keep, about the details of an
  organisation they are the only active member of. The Delete Account page
  asks when it applies.
- `orgChoiceTokenHash` and `orgChoiceDeadline`: when the person was never
  asked, their account is still erased on time and they are e-mailed a
  one-off link to answer. Only the token's SHA-256 and the deadline are
  stored, never the address. No answer by the deadline means remove.
- `orgChoiceSendFailedAt` and `lastAttemptAt`: when that e-mail first failed
  (it is retried for `gdpr.org_choice_send_retry_days`, default 7, then the
  account is erased anyway, D-047), and when an erasure last failed (the job
  tries the others first).
- `tblOrgShortDomains.blockedAt`: a custom short web address removed with its
  organisation stays only as a blocked entry, so a visit shows "not found"
  and nobody else can claim it.
- `tblOrganisations.removedAt`: set only when an organisation's details are
  removed this way; the scheduled job finishes removed organisations by it.
- `tblShortURLs.keptByDeletionRequestUID`: which person's deletion request
  chose to keep a link working, so that removing their organisation leaves
  only those links on.

Requests already waiting get NULL. A fresh install gets the columns from
schemas `034_legal_compliance.sql`, `012_core_organisations.sql` and
`020_shorturls_categories_tags.sql`, so it does not need this file.

**Run it, and seed `080_erasure_complete_translations.sql`, before uploading
the #247 code.** The new code reads and writes the columns; without them the
Delete Account page cannot record requests and the scheduled erasure job
cannot run. Seed 080 also adds two settings a global administrator can
change: `gdpr.org_choice_wait_days` (30), `gdpr.org_choice_send_retry_days`
(7) and `security.org_choice_max_per_ip_per_hour` (10). The migration checks for each
part first, so it is safe to run more than once. See owner action **A35** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### 🗓️ Migration `049` — what statistics each plan shows (needed on an EXISTING database)

`web/_sql/migrations/049_statistics_window_plan_rows.sql` adds, for each of the
four shipped plans, how many days of statistics it may see: Free 30, Basic 90,
Premium 365, Enterprise no limit (#259, owner decision D-025), and whether it
shows country figures: not Free, yes on the other three (D-046). Run it **after
migration `020`** and when you upload the code, and apply seed
`086_statistics_window_translations.sql` at the same time. Without `049`, or
without the pricing tables of `020`, every plan, paid ones included, shows 30
days and no country figures. It only adds rows, keeps a value you have changed,
and is safe to run more than once. A new database made from the schema and
seeds, including the move from MWlink, already has the rows from seed `018` and
does not need it.

**Check it worked:** this must return eight rows.

```sql
SELECT `f`.`featureSlug`, `tf`.`tierID`, `tf`.`valueInt`, `tf`.`isUnlimited`, `tf`.`valueBoolean`
  FROM `tblTierFeatures` AS `tf`
 INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `tf`.`featureUID`
 WHERE `f`.`featureSlug` IN ('analytics.retention_days', 'analytics.geo_country');
```

See owner action **A44** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### 🧪 Migration `053` — what each test copy has changed (#158)

`web/_sql/migrations/053_test_copy_values.sql` creates `tblTestCopyValues`. Safe
to run more than once. The live site does not use it; without it, a test copy
shows live values and refuses to save site-wide settings.

#### 🗓️ Migration `050` — daily click counts (needed on an EXISTING database)

`web/_sql/migrations/050_daily_click_counts.sql` creates `tblDailyClickCounts`
(#256, owner decision D-044). When a visitor asks not to be tracked (Do Not
Track or Global Privacy Control), or activity logging is off, the redirect now
adds 1 to that link's count for the day instead of writing a detailed row, and
stores nothing else about the visit. Every count over a period (the Analytics
page, the CSV download, the API, the dashboard and link click counts, the data
download) adds these daily numbers in. Run it when you upload the code, and
apply seed `090_daily_click_counts_translations.sql` at the same time. It only
creates the table if it is missing, so it is safe to run more than once. A new
database made from the schema already has the table.

**Until it has run:** the redirect still works (the failure is written to the
error log), but those clicks are not dated and the counts over a period leave
them out; and the activity-log purge, if it is ever switched on, stops at the
first day that holds clicks instead of deleting it. Clicks from such visitors
before the migration were never dated, so they stay only in each link's
all-time counter.

**Check it worked:** `SHOW TABLES LIKE 'tblDailyClickCounts';` returns one
row. Then follow one of your own short links with Do Not Track switched on in
the browser, and run:

```sql
SELECT `statDate`, `orgHandle`, `shortCode`, `unloggedClicks`, `purgedClicks`
  FROM `tblDailyClickCounts`
 ORDER BY `updatedAt` DESC
 LIMIT 5;
```

Today's row for that link should have gone up by one.

**The activity-log purge keeps the counts (#256).** If
`retention.activity_log_purge_days` is ever set above `0` (it is `0` at launch,
#243 decision 31), the purge now works one whole UTC day at a time: in one
transaction it locks the day's rows, adds that day's clicks per link to
`purgedClicks` and then deletes the day's rows. If it cannot keep the counts it
deletes nothing. A row can therefore live up to one day longer than the setting
says (owner decision D-050). It runs only from the scheduled endpoint, never
from the page-load fallback, because one day can take longer than a visitor
should wait. The age
clean-up (`retention.activity_log_anonymise_days`, `0` and so off unless set) only blanks IP addresses and
browser details and keeps the rows, so it never changed a count.

See owner action **A45** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### 🎨 Migration `054` — the display choice on the account (#354)

`web/_sql/migrations/054_display_prefs.sql` adds `tblUsers.displayPrefs`
(`VARCHAR(32)`, empty by default). Run it on **every existing database**; a new
installation already has the column. It is safe to run more than once, on
MySQL 8.4 and MariaDB 11.4. The code works without it: the Display settings page
then says the choice was not saved to the account. Apply seed `106` too. The
number `053` belongs to the test-copy settings change (#158,
`053_test_copy_values.sql`); `054` does not depend on it.

#### 🧹 Migration `052` — switch the clean-up on (a launch step, #253)

A new installation starts with the automatic clean-up **off** (D-064), and
activity records (clicks, sign-ups, sign-ins and the rest) are **not anonymised
by age** (D-065): nothing is removed from them after 90 days or any other time.
Their IP address and browser details are kept with no time limit. Erasing an
account still removes them, as before.

`web/_sql/migrations/052_retention_on_at_launch.sql` is run on **new and
existing** databases alike, **only after the owner has confirmed the old data
moved correctly**, on purpose, at launch, never as part of a routine import. It:

1. changes `retention.activity_log_anonymise_days` to `0` (never) where it still
   holds the old default (value `90`, recorded default `90`). A different number
   somebody chose is kept. A `90` chosen after the file has run is kept too;
2. switches the clean-up on (`retention.enforcement_enabled` to `1`). The live
   copy then removes expired data download files and old sign-in sessions. No
   timer is needed: about 1 page visit in 500 on the live copy runs a short
   clean-up.

The live site and the test sites share one database
([D-029](decisions/D-029-test-sites-shared-database.md)). If somebody has set
either activity-record period above `0`, switching on removes or deletes
information that **cannot be brought back**. The switch on the staff Timed Jobs
page also switches the clean-up on: it asks for a tick when any activity-record
or deletion period is above `0`, but it does **not** change an old `90` to `0`, so on an existing database
run this file first. On an existing database where the clean-up is already on,
the old `90` stays in force until this file is run.

An administrator can still set a number of days (in `tblSettings`; there is no
field for it on the staff page).

**Switching it on also deletes old records (#346, D-062)**, once seed
`098_old_record_periods.sql` has been applied: fault records older than 90 days,
invitations not accepted 30 days after their expiry date, and cookie choice
records older than 6 years, including a person's only choice. These cannot be
brought back. A global administrator can change each period on the staff Timed
Jobs page; `0` means never. While the clean-up is on, shortening one (or turning
never into a number) asks for a confirmation with a tick before it is saved. A
database that already has the clean-up on starts
deleting them at the first run after the seed is applied.

Safe to run more than once; a second run changes nothing. If somebody has
switched the clean-up off in between, running it again switches it back on.

**Words in a database that already imported seed `092`.** Seeds never overwrite a
translation with `INSERT IGNORE`, so such a database keeps the old words about
the clean-up and about switching erasure off, and lacks the new ones. **Fix:**
run `092_timed_jobs_screen.sql` again. It adds the 4 new strings and replaces 4
old ones only where they still read as first seeded (edited words are kept).
Run `020_cron_gdpr_settings.sql` again too if you want the settings'
descriptions up to date (values are kept). Apply seed
`094_privacy_retention_translations.sql` at the same time. If an earlier draft of
`094` was ever imported (it was never released), delete its
`legal.privacy_retention_%` rows first.

**The Privacy Policy** words itself from the settings, not from which copy of the
site shows it, because all copies share one database. So the live copy must be
marked as live (`.g2ml-channel`), or the page says jobs run that do not.

**Check it worked:** the file ends by showing three rows. On a database where
nobody chose other numbers they read
`retention.activity_log_anonymise_days` `0`,
`retention.activity_log_purge_days` `0` and
`retention.enforcement_enabled` `1`. Then open `/legal/privacy` and read
Sections 2.2 and 7.

See owner action **A51** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### ⏰ Migration `051` — the record of timed-job runs (needed on an EXISTING database)

`web/_sql/migrations/051_scheduled_job_runs.sql` creates `tblScheduledJobRuns`,
the table the timed-jobs address writes a row to on every run and the staff
page `/staff/timed-jobs` reads (#178). A new database gets it from schema
`045_scheduled_job_runs.sql` and does not need this file. Apply seed
`092_timed_jobs_screen.sql` at the same time. Both are safe to run more than
once. Without `051` the jobs still run when called, but no run is recorded (the
server error log says so each time) and the staff page says the record cannot
be read.

**Check it worked:** this must return one row.

```sql
SELECT `TABLE_NAME`, `TABLE_COLLATION` FROM `information_schema`.`TABLES`
 WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblScheduledJobRuns';
```

See owner action **A46** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### ✍️ Migration `056` — acceptance of the Terms (needed on an EXISTING database)

`web/_sql/migrations/056_terms_acceptance.sql` adds `tblUsers.termsAcceptedAt`
and `tblUsers.termsVersion` (#355). On an existing database run it, after `054`,
and apply seed `109_sign_up_terms_translations.sql` **before** the new code is
uploaded: sign-up fails without the columns. It is safe to run again. Existing,
wizard-made and moved accounts are left empty; since #365 they are asked to
accept at their next sign-in (see "Accepting the Terms at the next sign-in"
below). See checklist row A65.

#### 📬 Migration `055` — saved contact form messages (needed on an EXISTING database)

`web/_sql/migrations/055_contact_messages.sql` creates `tblContactMessages`
(#352). A new database gets it from schema `046_contact_messages.sql`. Run it,
and seed `099_contact_messages.sql`, **before** the new code is used. Both are
safe to run more than once. Without the table the contact form still emails
messages but saves none; account data export and account erasure carry on,
treating it as no messages. See owner action **A62** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### 🚧 Migration `057` — who may use each test copy (needed on an EXISTING database)

`web/_sql/migrations/057_test_copy_access.sql` creates `tblTestCopyAccess` and
`tblTestCopyHandOvers` (#357). A new database gets them from schema
`057_test_copy_access.sql`. Run it, and seed `110_test_gate_translations.sql`,
**before** the new code reaches a test copy. Both are safe to run more than
once. Without the table only global administrators can use the test copies, and
`/staff/test-access` says the list cannot be read. The live site does not use
either table. See owner action **A68** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### 📜 Accepting the Terms at the next sign-in (#365, D-095) — no migration of its own

Accounts with no acceptance of the Terms recorded (`tblUsers.termsAcceptedAt`
empty: accounts moved from the old service, accounts made before #355, and the
setup wizard's first administrator) are asked to tick the two sign-up boxes the
next time they use the site. Until they do:

- every page of the dashboard and the main site sends them to `/accept-terms`
  (on the same address they are signed in on), except: signing out, the legal
  pages, the pages opened from e-mailed links (confirming an address, a new
  confirmation link, the organisation choice sent before an erasure), the
  public information pages (about, features, pricing, help, contact), display
  settings, the error pages, and on the dashboard the privacy pages (the data
  download, including the file itself, deleting the account and cookie choices)
  and the profile pages (correcting their name and time zone, changing their
  password and signing other devices out, D-109). The "forgotten password" page
  sends a signed-in person to that profile page, as it always has;
- the home page's link form, sent by script, is answered `403` with a sentence
  saying what to do;
- their API keys are paused (`401`, with their own message, D-108), with nothing
  written to the key, and work again as soon as they accept;
- their short links and LinksPages keep working.

This is checked on **every request**, so it also covers sign-ins already running
when the code arrives, sign-ins rebuilt from the "Keep me signed in" cookie, and
the test-site hand-over. Ticking both boxes saves the time and the Terms version
(the `legal.terms_version` setting) in migration `056`'s two columns; a date
already saved is never changed.

Publishing a new version of the Terms does not ask anyone again: only an empty
acceptance does (D-110; asking again is not built before launch).

The check knows which page is asked for from a constant each entry point sets
before `page_init.php` (`G2ML_PAGE_ROUTER` in the two `index.php` page routers,
`G2ML_TERMS_GATE_OPEN` in the endpoints that stay open), never from the web
server's `SCRIPT_NAME`, which differs between hosts.

Upload order: migration `056` first (already required by #355), then the code,
and seed `120_terms_next_sign_in_words.sql` at any time (without it the page
shows the English written in the code). **Fail-safe:** if the code arrives
before migration `056`, nobody is held back and no key is paused; the check
starts working as soon as the columns exist. On the test copies, which share
the live database, accepting on a test copy is the same as accepting on the
live site. See owner action **A78** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

#### 🔑 Migration `058` — "Keep me signed in" (needed on an EXISTING database)

`web/_sql/migrations/058_signin_length.sql` adds two columns to
`tblUserSessions` (#368): `copyName` (which copy of the site a sign-in was made
on, because the test copies share the live database) and `staysSignedIn` (1 when
"Keep me signed in" was ticked). Every sign-in that exists when it runs carries
on as an unticked one. A new database gets the columns from schema
`013_core_users.sql`. Run it with seed `116_signin_length.sql`; it may run before
or after the upload, and is safe to run more than once. Without it the box works
as if it were not ticked, no sign-in cookie is sent, the server's error log says
once a request that the columns are missing, and `/staff/sign-in-length` shows a
warning. See owner action **A74** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

The two lengths are set on the live dashboard at `/staff/sign-in-length`
(global administrators only; read-only on a test copy). Without the tick a
sign-in still lasts `security.session_lifetime` (24 hours) from signing in, or
until the browser closes; with it, it lasts `security.signin_lifetime_days` (30)
after its last use; global administrators always get
`security.signin_lifetime_admin_hours` (24). A kept sign-in still needs the
session storage described under "Session storage" only for its forms; the
sign-in itself comes back from the cookie when PHP has thrown the session away.

#### 📒 Migration `060` — the upgrade ledger and the run lock (needed on an EXISTING database)

`web/_sql/migrations/060_upgrade_ledger.sql` adds two empty tables, `tblUpgradeLedger` (which SQL steps have
been applied) and `tblUpgradeRuns` (one row per install or upgrade run, also the run lock) (#383, W3). Nothing
existing changes and nothing reads them until the install and upgrade wizard is built, so it is safe to run
with the upload. It uses `CREATE TABLE IF NOT EXISTS`, so running it again changes nothing. Fresh installs
already have the tables (`web/_sql/schema/060_upgrade_ledger.sql`). The library
`web/_functions/setup/ledger.php` also creates them itself when they are missing.

#### 📏 Migration `061` — room for the old history's longer values (needed on an EXISTING database before the old data move)

`web/_sql/migrations/061_activity_log_old_lengths.sql` widens two columns of `tblActivityLog`, `shortCode`
(50 to 255 characters) and `requestMethod` (10 to 255), because the old service's history holds values up to
157 and 16 characters and the move copies it exactly (D-018, #402). Nothing is cut and no index changes; new
rows are still cut to 50 and 10 by `web/_functions/activity_logger.php`. Widening a column rewrites the table,
so on a large history it takes a while. It checks the sizes first, so running it again changes nothing. Fresh
installs already have the wider columns (`web/_sql/schema/030_analytics.sql`). Its undo
(`web/_sql/migrations_undo/061_activity_log_old_lengths.sql`) refuses while any longer value is stored.

#### ⏱️ Migration `062` — a per-minute limit for one API key (#359)

`web/_sql/migrations/062_api_key_minute_limit.sql` adds one empty column,
`tblAPIKeys.perMinuteLimitOverride`. Run it before or after the upload, and load seed
`128_cuercode_staff_words.sql` with it. Until then every key uses `api.default_per_minute` and the
staff page `/staff/api-key-limits` says the migration is needed. Fresh installs already have the
column. Running it again changes nothing. Its undo file refuses while any key has its own number.

#### 📈 Migration `063` — Enterprise gets 75,000 API requests a day (D-169)

`web/_sql/migrations/063_enterprise_api_daily_limit.sql` gives the Enterprise plan 75,000 API requests a day,
both in `tblSubscriptionTiers` and in the plan's `api.requests_per_day` value, and replaces the seeded
description "Unlimited everything…", which was no longer true. It may run before or after the upload and
running it again changes nothing. **A number somebody has already chosen is kept:** if either place holds
something else (or the column was emptied after the migration ran), neither number is changed, so check the plan afterwards
(`SELECT maxAPIRequestsPerDay FROM tblSubscriptionTiers WHERE tierID = 'enterprise';`). **One exception:** on a
database with no `api.requests_per_day` plan value for Enterprise (or no pricing tables), an emptied column cannot
be told from the original, and running the migration again writes 75,000. Fresh installs do not
need it. Its undo file makes Enterprise unlimited again only while both places still hold 75,000; otherwise it
changes nothing and says so.

#### 🧽 Migration `064` — erasing a short link through the API (#447)

The order matters:

1. **Run `web/_sql/migrations/064_link_erasure.sql`**, after `044` and `046` (at a quiet time: `tblShortURLs` is large, and adding
   the check reads every row; how long that takes on the live table has not been measured).
2. **Then re-import `web/_sql/procedures/sp_lookupShortURL.sql`.** ⚠️ Never before step 1: the procedure reads
   `tblShortURLs.erasedAt`. The file now checks for that column before it drops anything: without it the
   import stops with `Unknown column 'run_migration_064_first.erasedAt'` and the old procedure stays. Do not
   tell the import tool to carry on past errors (`mysql --force`, or phpMyAdmin's "ignore errors"): it would
   then replace the procedure, and **every short link would fail**.
3. Apply seed `140_link_erasure.sql` (the daily limit and the words).
4. Upload the code. The new code also works without the migration; erasing then answers "try again" (`503`).

Putting back older code after a link has been erased is safe for visitors (the link stays "not found" while
the new procedure is in place), but older API code would show the emptied row to its organisation.

#### 🧾 Migration `065` — the API request log (#449, #437)

Run `web/_sql/migrations/065_api_request_log.sql` before or after uploading the code, at a quiet time: every
API call writes to this table, and how long the change takes on a large live log has not been measured. It adds
an index for the rate limiter, and the column that keeps each reply's request id. Without it the API works as
before and the log holds no request ids. **Until it has run, expect noise in the server's error log:** every
API call first tries to store the request id, which fails and is logged (`Unknown column 'requestId'`), and
the row is then written without it. The lines stop once the migration has run. Then apply seed `143_link_creates_limit.sql`.

#### 🔑 Migration `066` — when an API key was withdrawn, and by whom (#438)

Run `web/_sql/migrations/066_api_key_withdrawal.sql`, then apply seed `144_api_key_notice_words.sql`, then
upload the code. It adds two columns to `tblAPIKeys`, which is small. The code also works without it: keys are
made, withdrawn and e-mailed about as described, but no date or name of who withdrew a key is kept. Keys
withdrawn before it have no date. It is safe to run more than once.

#### 🔁 Migration `067` — safe retries of API creates (#440)

Run `web/_sql/migrations/067_api_idempotency.sql` **before** uploading the code. It adds one new table,
`tblAPIIdempotency`, and changes nothing already there. Until it has run, the API works as before except that a
create call which sends an `Idempotency-Key` header is refused with "try again" (`503`): the header is never
silently ignored. There is no seed to apply.

#### 🔎 Migration `068` — finding what changed (#441)

Run `web/_sql/migrations/068_link_updated_index.sql` before or after uploading the code, **at a quiet time**:
it adds one index to `tblShortURLs`, the largest table, and how long that takes on the live table has not been
measured. The new list filter `updated_since` works without it, only more slowly. There is no seed to apply.

#### 🔔 Being told that upgrade steps are waiting (#383, W9)

Database changes never run by themselves after an upload, not even ones that only add things (D-129).
Instead:

- A **global administrator sees a banner** at the top of every dashboard page, with the number of steps
  waiting and a link to the setup wizard (`/setup/`).
- **One row a day, for each copy, goes into the error log** (`tblErrorLog`, severity "warning") while steps
  wait. It is written on the first ordinary page request of the day, and again checked after an upload. The
  copy notes the last check in `_auth_keys/.upgrade_check`. If that folder cannot be written to, no row is
  written (the banner still works).
- The wizard's upgrade screen says which version and build is on the copy and, from `.g2ml-build`, when the
  last complete GitHub upload arrived.

#### 📡 Looking for a newer release once a day (#384, U5)

Each copy asks once a day whether a newer signed release exists for its channel. It only looks: nothing is
downloaded beyond a few small files and nothing is installed (preparing and installing are U6 and U7, started from
the Updates screen below).

- **Where it looks.** First MWBM Updater (not built yet, so it says "not available"), then GitHub: the signed
  list `channels.json` on the release tagged `update-index`, and only if that cannot be read, GitHub's API
  list of releases (whose release is then proved by its own signed manifest). Every address must be https and
  on `github.com`, `api.github.com`, `objects.githubusercontent.com` or
  `release-assets.githubusercontent.com`, also after a redirect. The repository is public (D-153), so no
  password is needed.
- **When.** After the page has been sent, on the main site only, never on a shortlink, LinksPage, dashboard or
  API request (those do not even load the code). It runs after the page only on a server that can send a page
  early (PHP-FPM or LiteSpeed). On other servers (for example `mod_php` or plain CGI) the page is held back
  until all work has finished, so the check is **not run on a visitor's request at all**; such a copy is not
  checked until a timed job does it (not built yet, tracked on #384). The copy notes the answer and the next
  time in `_auth_keys/.update_check` (kept private, never uploaded or overwritten). A good answer is kept a
  day, a failure six hours. If that folder cannot be written to, the check does not run. A copy that nothing
  marks as live, alpha, beta or rc makes no network call; test copies follow their own channels like any other.
- **If a wrong build number was ever signed** into a channel list, copies remember it and refuse every later
  list that names a lower build. To recover, release a list with a higher build, or delete
  `_auth_keys/.update_check` on each copy by hand (it forgets the answer and the memory; nothing else).
- **Limits.** 4 seconds to connect, 8 seconds a download, at most 7 downloads a check, 64 KB for the list,
  1 MB for the API answer or a manifest. Any failure is quiet.
- **Switching it off.** Put `define('G2ML_UPDATE_CHECK_OFF', true);` in `_auth_keys/auth_creds.php`.
- **Needs** PHP 8.4 or newer, the `sodium` extension (to check signatures), and curl or `allow_url_fopen`.

#### 📦 Preparing a new copy from a release (#384, U6)

`web/_functions/update_stage.php` takes the release the daily check found and prepares a complete, tested copy of
it beside the live site. Only the Updates screen's **Prepare** button calls it (U8, below), and switching the live site
over is U7. It never changes the live site's files, never touches the database and never installs anything.

- **What it does, in order.** Downloads the release's manifest and signature and checks them, insisting on the
  version and build the signed channel list named. Downloads the archive to disk (never more than its signed
  size, only from the GitHub hosts above, also after a redirect) and checks its fingerprint. A download cut short
  carries on from where it stopped the next time. Unpacks it one file at a time into a **new** folder,
  `_upgrade/staging/<version>-build<N>-<random>.partial/`, checking every entry first. Checks that the new
  `version.php` says the signed version and build. Copies the server's own files into it (below). For a test
  copy, writes the hidden-pass rule into the four `.htaccess` files with a new code, exactly as
  `scripts/test-copy-pass.sh` does. Then tests the new copy, records it in `_upgrade/staged.json`, and only
  then renames the folder to drop the `.partial` ending.
- **Only `staged.json` names a finished copy.** The switch (U7) must find the ready copy through
  `_upgrade/staged.json` and nothing else, never by looking at folder names. A folder still ending `.partial`
  was never finished (the run stopped part-way, for example on a time limit); the next run removes it, and
  removes unfinished downloads of other releases too.
- **Asking again reuses the ready copy.** When `staged.json` already names a copy of the same release (the same
  signed manifest, for the same copy) and that copy still passes the self-test, it is used again and nothing is
  downloaded. A copy that no longer passes is made afresh and the broken one removed.
- **At most two copies are kept**: the newest and the one before it. `staged.json` lists them under `kept`; when a
  new copy is recorded, an older one that this code made and listed is removed. A folder nobody listed is left
  alone. When U7 moves a ready copy out of `_upgrade/staging/`, it must update `staged.json` in the same step.
- **What it refuses in an archive.** Links, folders, entries the signed manifest does not list, the same name
  twice, names that differ only in capital letters (files or folders), absolute paths and `..`, anything outside
  the release's folders (`Go2My.Link`, `G2My.Link`, `Lnks.page`, `_functions`, `_includes`, `_libraries`,
  `_schemas`, `_sql`, `assets`), any protected name used as a file or as a folder, encrypted entries, other
  permissions or sizes than signed, more entries than files, and any file that unpacks bigger than it says (a
  "zip bomb"). Any refusal removes the half-made folder.
- **Which server files are copied in.** Every protected item found *inside* those folders on the live site:
  for example `Go2My.Link/.auth/`, certificate checks under `public_html/.well-known/`, `.htpasswd`,
  `error_log` files and the GeoIP database (`*.mmdb`). They are read, never changed, and keep their permissions.
  Items at the top of the copy (`_auth_keys/`, `_uploads/`, `_backups/`, `_logs/`, `_sessions/`,
  `.g2ml-channel` and so on) are not copied: they stay where they are. A link anywhere inside the release's
  folders on the live site stops the job, so that a person can look at it first.
- **What is never copied from the server.** A PHP script (`.php`, `.php5`, `.phtml`, `.pht`, `.phar`) found
  among the server files inside a public web folder (`public_html`), for example under `.well-known/`. The
  release never contains such a file there, so copying it would let something planted on the server run again
  from the new copy. It is left behind, named in the answer, in `staged.json` and in one line of the server's
  log, for a person to look at. The same goes for a rule file (`.htaccess` or `.user.ini`) among the server
  files in a public web folder (added in U7): such a file could make another file run as PHP, and the release's
  own `.htaccess` files are not server files, so nothing needed is lost.
- **Size limits on the server files.** A log file (`error_log`, `*.log`) over 5 MiB is not copied (the old copy
  keeps it) and is named. Any other server file over 128 MiB, or all of them together over 512 MiB, stops the
  job before anything is downloaded, because something is wrong.
- **The self-test.** Every listed file is there with its signed fingerprint; every PHP file is read by the
  running PHP as PHP (without running it, and without a command line); the files every release needs are
  there; the list of database steps matches its signed fingerprint and loads; every copied server file arrived
  intact; nothing else is in the folder and nothing in it is a link.
- **Room.** It wants free disk space of three times the archive, or twice the archive plus the unpacked files,
  whichever is more, **plus** the server files it will copy in. Where the host does not let PHP measure free
  space, a release whose files add up to more than **64 MiB** is refused (today's whole site folder, server
  files included, is about 21.6 MB, so a normal release still goes ahead). Each request downloads for at most
  25 seconds.
- **Needs** the `zip` extension as well as `sodium`. Without either, the GitHub upload still works.
- **Not done here.** Copying again any server file written after the copy was prepared is done by U7 (below).
- **While a switch is unfinished** (U7's journal `_upgrade/switch.json` is there), it refuses to start.

#### 🔀 Putting the prepared copy in place, and going back (#384, U7)

`web/_functions/update_switch.php` (with `update_switch_core.php`) puts the copy U6 prepared in place of the live
site's code, checks the site, and puts the old code back if anything is wrong. The dashboard's Updates screen (U8, below) is
the only thing that calls it. It uses only PHP's own folder renames, so it needs no
command line (D-103). It never touches the database: after a switch the administrator is sent to the setup
wizard (`/setup/`) to run any waiting upgrade steps, which never run by themselves (D-129).

- **What it does, in order.** Takes the one lock that U6 also uses (a second request at the same time is told
  to wait). Puts right any swap left part-way before. Checks that `version.php` on the server is the version this
  page is running, that no release folder on the live site is a link or holds one, and that the server files can
  be measured. Then finds the prepared copy **through `_upgrade/staged.json` only**, and checks it all again: its
  signature, every file against its signed fingerprint, nothing extra, and U6's self-test. A copy that changed or
  went missing since it was prepared is refused, and nothing is moved.
- **The site is closed for the swap** with W5's maintenance file (`_auth_keys/.maintenance`, reason
  `update-switch`, for at most 30 minutes). Only the file is used, never the database setting, so a test copy's
  swap never pauses the live site. Short links and LinksPage pages are never paused (W5). If the site is already
  closed for another reason (for example the setup wizard running steps), the switch and both kinds of rollback
  refuse, and that hold is left as it is.
- **Late server files.** Server files the live site wrote after the copy was prepared (a new certificate check, a
  grown `error_log`) are copied in again; ones removed from the live site are removed from the copy; `staged.json`
  is updated to match.
- **A fresh `.g2ml-build`** is written into the copy, with `via=install-button`, the commit, version and build.
  The setup wizard then says "Last installed with the update button".
- **The swap.** One folder at a time, shared code first and the web folders last: each live folder is renamed into
  `_upgrade/previous/<old version>-build<N>-<random>/`, then the new one is renamed into its place. The test-copy
  pass file `.g2ml-static-pass` moves right after the web folders, so it always matches their `.htaccess` files.
  Server folders at the top (`_auth_keys/`, `_uploads/`, `_logs/`, `.g2ml-channel` and the rest) never move. Every
  step is recorded first in a journal, `_upgrade/switch.json`. Before the journal is written, the switch keeps
  copies of its own code, of the logger it uses and of a small `guard.php` in `_upgrade/escape/` (see "If the
  update button stops part-way").
- **The self-check.** The live files must match the signed list, `version.php` must say the new version and build,
  and the carried server files and (on a test copy) the pass file must be right. Logs (`error_log`, `*.log`) and
  certificate checks under `.well-known/` are not compared: the live site and the host keep writing them, even
  while the site is closed. Then the four key pages are asked
  for (`https://[test-copy.]go2my.link/`, `g2my.link/`, `lnks.page/` and `admin.go2my.link/setup/`), without
  following redirects. A page counts as working if it answers 200 with a page, a redirect, 401, 403 or 503
  (the site is still closed while they are asked). Anything else (a blank page, 404, 500, no answer) fails.
- **Automatic going back.** If any move fails, or the self-check fails, every move is undone, last first, and the
  site is exactly as before; the prepared copy stays ready to try again. The reason is kept in
  `_upgrade/last-attempt.json`.
- **When it worked.** The site opens again, the prepared copy's record is removed, only **one** previous release
  is kept in `_upgrade/previous/`, and `_upgrade/last-switch.json` records what changed. Each kept release has a
  `release.json` saying its version and where its server files are. Before an older kept release is removed, any
  server file in it that exists nowhere else (the live site has none there, or an older one) is moved into
  `_upgrade/kept-server-files/` instead of being deleted, for a person to look at. A kept release without that
  note (one made by hand, for example) is never removed automatically.
- **The escape hatch.** Each switch writes a page with a random name, `recover-<32 letters and digits>.php`, into
  the new dashboard folder, and shows the administrator its address and a one-time code **once**. Posting the code
  on that page puts the previous release back, using a copy of the switching code kept in `_upgrade/escape/`
  (outside the release), so it works even if the new code is broken. It stops working after one hour, removes
  itself after five wrong codes or once used, and only accepts the code by form (never in the address). It does
  not change the database.
- **Going back from the dashboard.** `g2ml_updateRollback()` (for U8's screen) puts the kept previous release
  back, with the same self-check, if the code on the server is still the one the switch put there. It can be used
  once; after it, the release that was rolled back is kept until the next switch, but is not offered again.
- **Server files come back with a rollback.** Both ways of going back first bring the server's own files inside
  the release folders (uploads, certificate checks, logs, `.htpasswd`, the credentials include, the GeoIP
  database) from the live site into the kept release, so nothing written since the install is lost. A file that
  differs is copied; a file the live site no longer has, or a kept copy that is newer than the live one, is moved
  into `_upgrade/kept-server-files/rollback-<job>/` rather than deleted. A PHP script or rule file in a public web
  folder is never copied. The dashboard measures the live site again with U6's rules; the escape hatch uses the
  list in the kept release's `release.json`. A kept release without that list is not put back automatically.
- **Needs** what U6 needs, plus curl or `allow_url_fopen` for the self-check pages.

#### 🖥️ The Updates screen (#384, U8)

The dashboard page **Staff: updates** (`/staff/updates`, global administrators only; anyone else gets the usual
"no permission" page) is the only door to U5, U6 and U7. The rules are in `web/_functions/update_admin.php`.

- **What it shows.** The version and build this copy runs, its channel, how the code arrived, the answer of the
  daily check (the newest release this copy may take, or none) and when it was last checked, the prepared release,
  the last change made here, and whether the install button is on (and if not, why).
- **What it does.** *Check now* (once every five minutes), *Prepare* (download, check the signature, unpack and
  self-test; a big download may need more than one press), *Install*, *Roll back*, a button to delete a swap that
  was set aside (after ticking that the folders were checked by hand), and the switch for the install button.
  Install shows only when a release is prepared and the button is on; Roll back only when an earlier version is
  kept. Database steps never run here: after an install the answer links to the setup wizard (D-129).
- **Every action needs** the page's own token (a different one for each button) **and the signed-in
  administrator's password typed again.** Five wrong passwords for **one account**, each within 15 minutes of the last, lock that account out of the screen
  for 15 minutes, even for the right password afterwards (other administrators are not locked); older wrong passwords are forgotten, two requests cannot count at once (a lock file), and the counts are in `_auth_keys/.update_reauth` (numbers and times, never a password; a row is dropped, the next
  time the file is written, once its lock has ended and its last wrong password is 15 minutes old).
  If that file cannot be written, no action is allowed.
- **The install button is off until it is switched on (D-124).** It works only when all three are true: the setting
  `updates.install_button` is on (it starts off; on the live copy it is the live setting, and a test copy keeps its own value unless it follows live's, #158), **this
  copy's own marker** `_auth_keys/.update-mode` says `install-button`, and the server can check signatures
  (`sodium`). The *Switch the install button on for this copy* button writes the marker and the setting together;
  *Go back to the GitHub upload* removes the marker only, so other copies keep theirs. A copy's marker missing, or
  saying `github-upload`, means the normal GitHub upload. Only signed releases can ever be installed.
- **The upload never overwrites a copy marked `install-button`.** `scripts/sftp-deploy.sh` looks for the marker on
  the server before it builds anything, also on a rehearsal. A missing marker or `github-upload` carries on; an
  `install-button` marker, a marker it does not know, or a listing that fails for any reason other than "no such
  folder" stops the run with a message and uploads and removes nothing. To let the upload update that copy again,
  use *Go back to the GitHub upload* or delete `_auth_keys/.update-mode` by hand.
- **After an install** the answer is printed once: the escape hatch's address (on the dashboard's own address) and
  its one-time code, valid for an hour. **The code is not kept, logged or e-mailed**; write it down. The page's
  header, menu and footer and every word of that answer are read before the folders are swapped, so the answer
  never loads a file of the new release.
- **The log** is `_logs/upgrade.log` (one line per event: time, event, account number, plain words; names from a
  release are cleaned of line breaks and control characters, and any run of 32 or more hexadecimal digits is
  replaced, so a code cannot be written there). It works when the database does not, is moved to
  `upgrade.log.1` at 1 MB, and is never uploaded. The activity log also gets one staff record (`update_action`).
- **E-mails.** Every active global administrator is e-mailed (one message each, plain words, a link to the screen,
  no secret) when a release is prepared, installed or rolled back, or when one of those fails. A failed send never
  stops the work. After an install the e-mail is made by the template of the newly installed release
  (`update_event.php`), so a release that removes it would send none.
- **Needs** what U5, U6 and U7 need, a writable `_auth_keys/` and `_logs/`, and seed 131 for the translations
  (without it the screen shows the same English from the code).

##### If the update button stops part-way

The host can stop a PHP request at any moment. The journal `_upgrade/switch.json` says how far the swap got, and
**the next request to any page** (or to the setup wizard) finishes the job before anything else: it puts the old
folders back, or, if the new ones had already passed their self-check, just finishes the tidying. That request
answers "try again in a moment" (503); the next one is normal.

- **Every page entry point** (each `index.php` and the other files that name the site's folder before loading
  `_includes/page_init.php`) first looks for the journal and, when it is there, loads `_upgrade/escape/guard.php`.
  The guard does nothing while the shared files a page needs are in place: `page_init.php` then puts the swap
  right with the code in `_functions`. If the stop came while `_functions` or `_includes` was moved out, a page
  could not load at all, so the guard loads the kept copy of the switching code from `_upgrade/escape/`, puts the
  swap right, and stops that request with 503 (also while another request is still working on it).
- **A swap that cannot be put right** (a folder the site may not write to, for example) is tried by three
  requests. Then the journal is set aside as `_upgrade/switch-damaged-<date>-<time>-<code>.json`, the site's
  maintenance hold is lifted, one line goes in the server's error log and `_upgrade/last-attempt.json` says
  `set-aside`. The folders may be half swapped, so no new switch or rollback starts until a person has checked them
  (as below) and deleted that file. The escape hatch, while it works, tries once more to put it right first (after
  the cause has been fixed), and then goes back.
- **A journal that cannot be read** is never acted on: nothing is moved, and it is set aside in the same way.

##### Going back by hand

If a switch went wrong and the escape hatch cannot be used (it expired, or the dashboard folder is not there),
use SFTP. Nothing here touches the database.

1. Look in `_upgrade/previous/`. There is one folder, named after the version it holds (for example
   `1.0.0-build72-1a2b3c4d`); its `release.json` says the version and build.
2. If `_upgrade/switch.json` is there, keep a copy of it to look at, then delete it.
3. For each item in that folder (`_libraries`, `_schemas`, `_sql`, `_functions`, `_includes`, `assets`,
   `Lnks.page`, `G2My.Link`, `Go2My.Link`, and `.g2ml-static-pass` and `.g2ml-build` if present): rename the item at
   the top of the site out of the way (for example add `-broken` to its name), then move the one from
   `_upgrade/previous/<name>/` to the top of the site. Do not touch `_auth_keys`, `_uploads`, `_logs`, `_backups`,
   `_sessions` or `.g2ml-channel`.
4. Delete `_auth_keys/.maintenance` if its reason is `update-switch`, and delete
   `Go2My.Link/_admin/public_html/recover-*.php` if one is left.
5. **Bring the server's own files across before deleting anything.** The `-broken` folders hold what the site
   wrote since the update. From each one, copy into the folder that is now in place: `Go2My.Link/.auth/`,
   everything under any `public_html/.well-known/`, any `_uploads/`, `_backups/` or `private_html/` folders, any
   `.htpasswd`, `.env` and `error_log` or `*.log` files, and `_libraries/maxminddb/*.mmdb`. Where both have a
   file, keep the newer one. Do not copy PHP files, `.htaccess` or `.user.ini` files from inside `.well-known/` or
   other server folders in a `public_html`.
6. Open the site and the setup wizard to check them. Only then delete the `-broken` items (or keep them
   somewhere outside the web folders for a while).

#### ⚙️ The plan engine — how the setup wizard runs the SQL steps (#383, W4)

`web/_functions/setup/plan_engine.php` is the part of the new install and upgrade wizard that decides which
SQL files to run and runs them. It has no page of its own: the setup wizard's install and upgrade screens (below)
call it. The manual steps in this document remain the fallback when the wizard cannot be used.

What it does, in plain words:

- **Looks at the database first, and changes nothing while it looks.** It says whether the database is empty
  (a fresh install), holds the site's tables but no record of steps (an older database from before the
  record), or already has the record (`tblUpgradeLedger`). It also says whether this copy of the site is a test
  copy (alpha, beta or rc), from the copy's folder name or its `.g2ml-channel` marker; nothing can make a test
  copy count as live.
- **An older database is "adopted" by read-only checks.** Each step in `web/_sql/steps.json` has a check
  that looks for what the step adds (a table, a column, a key, a procedure, a setting, a wording row or a
  row with given values). A step whose check finds everything in place is recorded as adopted and not run.
  It never runs a step just to find out whether it has run. If a step that is not safe to run twice is only
  partly there, or its check cannot be completed, it waits for a person.
- **Builds a plan for one of three modes**: a fresh install, an upgrade, or a test copy. A test copy only
  runs steps marked safe to share with live, and never one that changes rows already there; everything else
  is listed as waiting for the live copy. Steps are ordered by the list. An upgrade has a "before the new code"
  phase and an "after the new code" phase; each call runs one phase and says which is next. Migration 044
  runs a second time after the code, with link-making paused. Steps that may apply by themselves (D-129) are
  kept apart from those that wait for an administrator.
- **Runs the steps in short bursts.** Each request takes the run lock, then runs steps for up to 20 seconds
  (a setting, never more than 300), renewing the lock at every step, and stops cleanly when the time is used.
  The wizard then calls it again. A long file that can be stopped part way is carried on from where it
  stopped; a file that must run in one go is never cut.
- **Sets the database session itself.** At the start of every request, and again before every step, the
  engine gives its connection the settings the SQL files are written for, the same ones
  `web/_sql/schema/000_create_database.sql` sets: utf8mb4 text, the UTC time zone (`+00:00`),
  `foreign_key_checks = 1` and the strict SQL mode. It never relies on a file to have set them, and if the
  server refuses them, it runs nothing.
- **Stops when a step fails**, records it as failed with a plain sentence (never the statement or any value
  from it), and gives the lock back. Run again after fixing the cause, it carries on from the statement that
  failed when that is safe, otherwise from the top of the file when the step is safe to run twice, otherwise
  it asks a person.
- **A step cut off part way** (the request died) is found from the record. If the server may still be working
  on it (see below), the engine waits and starts nothing. Otherwise: a step that is safe to run twice runs
  again from its top, even when its check shows its changes in place, because a check looks at only some of a
  step's changes and cannot prove the step reached its end. A step that is not safe to run twice is recorded
  as done when its check shows its changes in place; if not, a person decides "done" or "run again" after
  looking in phpMyAdmin.
- **How it tells that the server may still be running a step, and exactly what that promises.** Each request
  holds a "step lock" on its database connection (a MySQL and MariaDB user-level lock, `GET_LOCK`) from before
  its first step until it ends. The server keeps that lock for as long as the connection lives, and a
  connection whose PHP request was stopped lives on until the server has finished the statement it was
  running. So while another connection holds the step lock, the engine treats any step recorded as started as
  "maybe still running": it waits, and a run asked for meanwhile starts nothing. This also works while a step
  is inside a stored procedure (13 migrations call one), where the server's list of running statements shows
  only the statement inside the procedure. As a second check, every statement the engine sends starts with a
  short comment naming the step, and a statement with that comment in the server's list also counts as running.
  What this promises: a step the engine started is never started again while the server is still working on
  it for an earlier request. What it does not promise:
  - It does not cover a step somebody runs by hand (for example in phpMyAdmin): that holds no step lock and
    has no comment. Do not run a step by hand while the wizard is in use.
  - The live site's own queries never take the step lock, so however busy the site is (it uses the same
    database user), they never make the engine wait. The engine waits only as long as the server is still
    working for an earlier engine request. If a statement of a step hangs for good, the wait lasts until a
    person ends it: after an hour, look in phpMyAdmin (the Processes tab) and stop the statement there.
  - The engine must be given an ordinary connection, not a "persistent" one (`p:` in front of the host name),
    because a persistent connection outlives the request and would keep the step lock if a request died.
  - If the lock or the server's list cannot be read, it never guesses: a person decides.
- **Never runs the old-data move or the launch actions** (for example `052`). They appear in the plan as
  "needs a person", with the reason. The old-data import has its own stage and its own access check (D-134).
- **Running it again changes nothing.** A finished install records every upgrade step it already contains as
  baseline, so the next upgrade runs only the new ones. Once an install has finished, asking for a new
  installation on that database is refused (only an install the engine started and has not finished can be
  carried on), so an upgrade step added later is always run by the upgrade and never written off as baseline.

Not yet checked: the real Dreamhost host and its time limits. Its tests run on MySQL 8.4 and MariaDB 11.4
(see `tests/README.md`).

#### 🚪 The setup wizard — who may open it, and the first installation (#383)

The new setup wizard lives at `admin.go2my.link/setup/` (`web/Go2My.Link/_admin/public_html/setup/index.php`,
rules in `web/_functions/setup/wizard_access.php`). It performs a **first installation** (screens in
`web/_functions/setup/install_screens.php`, the work in `install_steps.php`; steps in
[INSTALL.md](INSTALL.md), Part 3). The old `install/` installer has been removed. On an installed site the
same page runs upgrades and repairs (below).
It does not load the rest of the site, so it works while the database is empty or
broken. The state of the site decides the way in; nobody chooses it:

- **A new site** (no lock file `_auth_keys/.installed`, and no global administrator and no ordinary account
  in the database; accounts the old-data import brought in do not count, as D-135 says): the install code
  from `_auth_keys/.install_token`. Once any global administrator exists,
  the install code is never offered again, even if the lock file has gone.
- **A working site**: the wizard's own sign-in, for a global administrator only, typed again even when already
  signed in to the dashboard. The account must be switched on, not suspended, not erased, must not
  be waiting for a forced password change, and must not use two-step sign-in (the wizard cannot check the
  second step yet, so such an account is refused rather than let in on its password alone). A lock from wrong
  passwords on the ordinary sign-in page does not apply here (#455): the wizard counts its own wrong guesses.
- **A site nobody can sign in to** (the credentials file or the database cannot be read, the accounts table is
  broken, or no global administrator could sign in): a **recovery code**. A button writes it to
  `_auth_keys/.setup_recovery_token`; read it with SFTP or the file manager and paste it in. It works once, for
  60 minutes, and a new one cannot be made while one is still waiting.
- **Restoring an administrator** (#456) uses the same code from a working site; see "Locked out: emergency access".
- **A test copy** (alpha, beta or rc, by its folder, its marker or its address) is never installed or recovered
  through the wizard, because it shares the live database: only a global administrator's sign-in is offered.

Wrong guesses are counted in `_auth_keys/.setup_attempts` (no addresses are stored, only a keyed hash of each,
and a wrong password is forgotten after a day, a wrong code after an hour). Five wrong passwords from one
connection stop it for 15 minutes; ten wrong codes likewise. For IPv6 addresses "one connection" means the whole /64 network block, not one address.
**Twenty wrong passwords in an hour, or sixty in a day, from anywhere lock the wizard's sign-in**
until somebody uses a recovery code; the lock does not end by itself. So that a stranger cannot keep the owner out
(D-137): the recovery code unlocks the sign-in **and lets that person into the wizard** (on a test copy it only
unlocks), and a new lock does not put out anybody already signed in. If that file is damaged, the sign-in is
locked the same way, because nobody can tell how many guesses it held.

Each change is written to a temporary file which then replaces `.setup_attempts`, so a full disk leaves the old
record as it was. `.setup_attempts.lock` is an empty file beside it that makes requests take turns. If a guess
cannot be counted it is not checked. If there is no record yet and one cannot be written, the wizard does not
open. Both need PHP to be able to create and rename files in `_auth_keys/`.

**Upgrading and repairing (W7c).** After new files are uploaded, sign in at `admin.go2my.link/setup/`. The page
lists the database steps that are waiting and what each will do. Screens are in
`web/_functions/setup/upgrade_screens.php`. Nothing needs JavaScript: each press does up to about ten seconds of
work, then you press "Continue".

1. **Steps that only add** can be run straight away. The site stays open.
2. **Steps that change or remove data that is already there** need the data saved first. The wizard closes the main
   site and dashboard (short links keep working), then makes a backup of the tables concerned, or of every table.
   You may instead export the database in phpMyAdmin **after** the site is closed, and tick that you did. A step
   that removes data needs a further tick.
3. A backup counts only if it was made while the site has been closed without a break. If 30 minutes pass with no
   action the site opens again by itself (D-127), and the data must be saved again.
4. When nothing is left, the wizard opens the site again. It never ends or shortens a closing made for the old-data
   move or switched on by hand (#409).

**Backups** are in `web/_backups/upgrade/` for seven days (D-126). A signed-in global administrator can download
them one file at a time, within 10 minutes of typing their password. To restore a table, import its files in
phpMyAdmin in number order. The wizard does not restore anything itself.

**A recovery code** (see above) can run the steps too, but cannot download a backup. It will not install over an
empty database: import a backup first. **A test copy** runs only the steps that add, never closes the site and
never makes a backup. The wizard makes backups only where the copy says it is the live one (`.g2ml-channel`).

Not yet tried: the real Dreamhost host, a large database, and restoring a backup made on a real upgrade.

**Bringing the old data across (#389).** The same page has a stage that reads the old MWlink database over the
network and moves it into the site ([INSTALL.md](INSTALL.md), Part 4A). It is shown only to a signed-in global
administrator on the live site over HTTPS, and every step asks again who they are and that their password was typed
recently (15 minutes, 8 hours at most; D-134, D-135). It needs a temporary database on the new server, which the new
database user can use in full, and a read-only user on the old server. It keeps in `_auth_keys/`:
`.old_import_state.json` (where the move has got to, with the old server's address and user name, never the password)
and `.old_source_tries` (the times of recent connection tries). The temporary database holds personal data until "Finish the
old-data import" empties it; delete it in the panel afterwards. Each request does as many batches or files as fit in about ten
seconds (less where the host's own time limit is short); if the host cuts requests off in the middle of one batch or
file, that has not been tested there.

**How an installation is kept safe.** The database details are saved to `_auth_keys/auth_creds.php` (`0600`)
as soon as they have been checked, with two new keys; changing them later keeps the keys and every line added
by hand (#324), and leaves a copy of the old file (`auth_creds.before-…php`) beside it. The database must be
empty or hold this site's own recorded steps; tables with accounts, other people's tables and a hand import
with no record are refused. The build does as much as fits in one request and is safe to leave and resume.
No script runs in the browser. The lock file is written by the last button, "Finish the installation".

Everything is refused over plain HTTP, and a refused request gets no cookie. The wizard's session has its own
cookie (`g2ml_setup`, only for `/setup/`), is kept in `_sessions/setup/` where the host allows it, ends 30
minutes after the last action and 8 hours after it began, and ends at once when the site changes under it (for
example the install finishes, or the signed-in account is suspended). Session files not used for 30 minutes are
deleted on the next visit to the wizard (only where they are in `_sessions/setup/`; otherwise the host's own
clearing applies). Every form carries its own CSRF code.
Apart from the installation itself, the sign-in check and restoring an administrator ("Locked out", below), the wizard does not write to the database. The upload never touches any of these files (`_auth_keys/` and
`_sessions/` are excluded).

Tested on MySQL 8.4 and MariaDB 11.4 with the page run as a browser would (`tests/unit/setup_wizard_access_test.php`,
`tests/integration/setup_wizard_access_test.php` and `setup_wizard_install_test.php`). Not yet checked on the real host: the session folder
setting, file permissions of the files PHP makes, and reading the code files through the file manager.

#### 🏢 Migration `059` — which organisation an organisation answer is about (needed on an EXISTING database)

`web/_sql/migrations/059_org_choice_organisation.sql` adds four columns to
`tblDataDeletionRequests` and one to `tblOrganisations` (#379):

- `orgChoiceOrgHandle`: the organisation that the stored answer (`orgChoice`),
  or the waiting e-mailed question, is about. Before it, nothing said which
  organisation, so the erasure applied a "remove" answer to whatever
  organisation the person was in by then, even one they had moved to and were
  never asked about. Now an answer is never used for another organisation; if
  the person has moved and is the only member of a new one, they are e-mailed
  about that one (D-040).
- `orgChoiceAskedAt`: when the e-mailed question was asked (asked again about
  the same organisation, the first time is kept).
- `orgChoiceAnsweredAt`: when that answer was given. A "remove" from the
  deadline has none: it is silence, and never removes an organisation the
  person has left (D-116).
- `orgChoiceLeftOrgs`: a list (JSON text) of organisations the person has LEFT
  but asked to have removed, each with when they answered (D-113). Each is
  removed at erasure only if nobody else has been in it since they answered
  (D-115). A newer answer about the same organisation replaces its entry.
- `tblOrganisations.lastJoinedAt`: when somebody last joined the organisation
  through an invitation, stamped when the invitation is accepted.

Every removal on a person's answer or on the deadline is checked, under the
same database locks as the removal, against "nobody else has been in it
since": for an organisation they have left (D-115), and for the one they are
still in, both on a stored "remove" and on the deadline (D-119). It is measured
from the earlier of when they were asked and when they answered (for a
question saved before the migration, from when the request was made). It means:
nobody is an active member now; nobody joined by invitation at or after that
time (`lastJoinedAt`); and no other account in it now was created or changed at
or after it. If the time is unknown, or any of these cannot be shown, nothing is
removed. The one thing
this cannot see is an account moved into the organisation and out again other
than by an invitation (for example by editing the database by hand), because
nothing stored records that. No answer by the deadline never removes an
organisation the person has left (D-116). Each removal of a left organisation is
a kept security record in the activity log (`org_choice_left_removed`).

An answer from the e-mailed link is only taken if the link and the organisation
the page showed are still the same at that moment. Requests already saved get
NULL, and are read the safest way: an old "keep" is kept, an old "remove" is not
used and the person is asked again, an old question answered on its page is
saved with the organisation the page showed, and an old question on an erased
account left to its deadline removes nothing; the person is told to contact us
if they want the details removed (D-114) and the activity log gets an
`org_choice_unconfirmed` record naming the request. A new database gets the
columns from schemas `034_legal_compliance.sql` and `012_core_organisations.sql`.

**Run it, and seeds `122_org_choice_organisation_words.sql` and
`132_org_choice_unnamed_words.sql`, with the upload.** An answer that arrives
without the organisation the page asked about (a page opened before the
organisation was sent with it) and says "remove" is not saved, and the person is
asked by e-mail at erasure instead. One that says "keep" is saved against the
organisation the person is the only member of at that moment (D-160).
The code works without the columns, but then no organisation answer can be tied
to its organisation, so no "remove" answer is carried out (the details stay,
and the server's error log says once per run that the migration is missing).
It is safe to run more than once. See owner action **A80** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

### ⏪ Undoing a migration (#340)

Every file in `web/_sql/migrations/` has an undo file with the same name in
`web/_sql/migrations_undo/`. Nothing runs them on a real database by itself: the
setup wizard and the data move do not use them, and the upload script does not send
them to the server, so run them from your own copy of the repository. The
automatic checks (CI) do run them, on throwaway databases only.

⚠️ **Not for a data move after `g2my.link` has switched:** restoring then wipes
what people have done since. Follow [INSTALL.md](INSTALL.md), "Starting the move
again".

**The real undo is the backup.** Take one, and check it can be restored, before
running any migration. An undo file cannot bring back anything that was deleted
or overwritten.

**When to use an undo file.** Only when a migration has just been run, something
is wrong, and restoring the backup would throw away newer data worth keeping.
Running one on a live database needs the owner's approval each time.

**How.**

1. Stop everything that writes to the database:
   - close the site;
   - stop the g2my.link redirects too, because each visit adds to the daily
     click counts;
   - close the alpha, beta and release-candidate copies, because they share the
     live database
     ([D-029](decisions/D-029-test-sites-shared-database.md));
   - switch the timed jobs off.

   There is no single switch for this, so do it at the web host.
2. Take another backup.
3. Put back the older code and stored procedures first if they read what the
   undo removes (the file's header says so).
4. Undo the newest migration first. Select the database (the file names none):
   `mysql --default-character-set=utf8mb4 DATABASE_NAME < web/_sql/migrations_undo/045_deletion_link_choice.sql`,
   or choose the database in phpMyAdmin and import the file.
5. Read each file's `outcome` line, and check that the `database` beside it is
   the one you meant. **Stop at the first `REFUSED`**: nothing was changed by that
   file, because something would have been lost, so do not go on to older ones.
   Stop too at `NOT COMPLETED`, at an error, or if no line appears: that file may
   be partly done.

Each file is safe to run twice. They need the same rights as the migrations,
including the right to create a stored procedure.

| Migration | What its undo does |
| --- | --- |
| `000` | Removes the two data move record tables only when both are empty |
| `001`, `002`, `003`, `004`, `006`, `007` | Changes nothing; restore the backup |
| `008` | Removes only the account type grants the move made that are still unchanged |
| `042`, `048` | Changes nothing, because the old value was never recorded |
| `052` | Switches the clean-up off; removed records stay removed and the periods are left alone |
| `021`, `049` | Removes only plan values (and unused features) that are still unchanged |
| `020` | Removes the pricing tables only when nothing was added or changed; undo `049` and `021` first |
| `019` | Puts the old key back; the deleted duplicate settings are not restored |
| `011`, `012`, `014`, `017`, `018` | Puts the old index or table description back |
| `010` | Puts the old key back, unless existing invitations would break it |
| `009`, `013`, `015`, `016`, `043` to `047`, `050`, `051`, `053`, `054`, `055`, `056` | Removes the new columns or tables only when they hold nothing that would be lost |
| `057` | Removes the list of people named for test copies and the one-time hand-over table, only when nobody is on the list |
| `061` | Narrows the two history columns again only when no row holds a value that would be cut short |
| `062` | Removes the per-minute limit column only when no key has its own number |
| `063` | Makes Enterprise unlimited again only when both places still hold 75,000; otherwise changes nothing |
| `064` | Removes the erasure column, its rule and its table only when no link has been erased and the redirect lookup does not use the column |
| `065` | Removes the request id column and the two indexes only when no request id is stored (they age out with the log) |
| `066` | Removes the two withdrawal columns, their index and link only when no key has a date or name of who withdrew it |
| `067` | Removes `tblAPIIdempotency` only when it is empty: its rows are kept records |
| `068` | Removes the index `IDX_url_org_updated`; nothing is lost |
| `058` | Removes the two sign-in columns only when no sign-in that is still on has "Keep me signed in" ticked |
| `059` | Removes `tblDataDeletionRequests.orgChoiceOrgHandle`, `orgChoiceAskedAt`, `orgChoiceAnsweredAt` and `orgChoiceLeftOrgs`, and `tblOrganisations.lastJoinedAt`, only when none of them holds a value |
| `060` | Removes `tblUpgradeLedger` and `tblUpgradeRuns`, only when both are empty |

On a database that has been in use, many of the guarded files will refuse. That
is intended.

**A new migration needs its undo file in the same change**, and
`tests/unit/migration_undo_files_test.php` fails without it. Add it to
`tests/integration/migrations_undo_test.php` as well.

### 🔄 Migration (from MWlink)

> 📋 [MIGRATION_PLAN.md](MIGRATION_PLAN.md) holds the pre-migration checklist, DNS cutover, rollback and post-launch monitoring.

**The steps are in [INSTALL.md](INSTALL.md)** (Part 2: a practice run on your own
computer; Part 4: the real move by hand, with a check after each file; Parts 6
and 7: the switch and what follows). [MIGRATION_PLAN.md](MIGRATION_PLAN.md), Phase D, explains what
each file does and what is left behind. ⚠️ **Historical:** `sp_logActivity.sql`
was **deleted**; the application writes to `tblActivityLog` itself.

Migrations `009`–`019` are **not** part of the data move: see the list below.
Apart from the data move's files and `044`, every migration from `009` upwards
starts with ``USE `mwtools_Go2MyLink`;``, so delete that line first if your database
has another name.

#### 🧭 Fresh-install migration skip list

**A new installation runs none of `009`–`019`** (nor any later catch-up file;
`052` is a launch step, above). Today's `web/_sql/schema/*.sql` files already
contain what they add. Run on a new database made from today's files
(MariaDB 11.4, 2026-11-30): `009`, `010` and `019` **stop with an error**;
`011`–`018` run and change nothing that was needed.

The table is for a database **made from OLDER files**. Check what yours has
(`SHOW COLUMNS`, `SHOW CREATE TABLE`) rather than assuming:

| Migration | New database from today's files | On a database made from older files |
| --- | --- | --- |
| `009_cuercode_qr_integration.sql` | Must not run (errors) | Run once. NOT idempotent: errors if the CueRCode columns already exist |
| `010_org_invite_pending_key.sql` | Must not run (errors) | Run once. NOT idempotent: errors if `pendingKey` already exists |
| `011_api_request_log_index.sql` | Not needed | Safe to run again |
| `012_api_request_log_ip_index.sql` | Not needed | Safe to run again |
| `013_short_domain_verification.sql` | Not needed | Safe to run again; also grandfathers existing domains to `verified` |
| `014_activitylog_analytics_indexes.sql` | Not needed | Safe to run again |
| `015_org_short_domain_linkspage.sql` | Not needed | Safe to run again |
| `016_linkspage_custom_html.sql` | Not needed (the column is in schema `011`) | 🚨 **MANDATORY.** Safe to run again. Without it `tblSubscriptionTiers.hasCustomHTML` is missing, `g2ml_getOrgTier()`'s lookup errors, and the function fails OPEN — **all tier gating (link, domain and API limits, feature switches) silently stops for every organisation** |
| `017_apikey_prefix_unique.sql` | Not needed | Safe to run again |
| `018_deprecate_org_domains.sql` | Not needed | Part 1 (table comment) is safe to run again; Part 2 is a manual, owner-reviewed audit — **never auto-run** |
| `019_settings_scope_dedupe.sql` | Must not run (errors; the column is in schema `010`) | 🚨 **MANDATORY**, exactly once. Without it duplicate site-wide `tblSettings` rows can exist and `getSetting()` may read the wrong one |

> 🧩 **Migrations `020` and `021`** work differently from the ones in this
> table: they add whole tables and rows rather than patching a column. A
> new installation needs neither, because schema `036` and seeds `018`, `019`
> and `023` already contain the same things. An existing database needs both,
> in that order — and needs the `billing.*` switch check **before** the code is
> deployed. See **Migration `021` — the LinksPage feature registry** above.

## 🔑 Credentials Setup

The setup wizard does all of this ([INSTALL.md](INSTALL.md), Part 3). By hand, for
local development or a repair (the upload never sends `_auth_keys/`, so the
template exists only in the repository):

1. 📋 Copy the template — `auth_creds.php` itself is gitignored and **absent
   from a fresh clone/deploy** (only the template is tracked):

   ```bash
   cp web/_auth_keys/auth_creds.example.php web/_auth_keys/auth_creds.php
   ```

2. 🗄️ Set database credentials: `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`
3. 🔐 Set encryption salt: `ENCRYPTION_SALT` (generate a random 64-character hex string)
4. 🔑 Set third-party API keys as needed (OAuth providers). The CAPTCHA keys
   (Cloudflare Turnstile or Google reCAPTCHA v2) are **not** set in this file:
   set them after the first sign-in, on the staff page described in "Setting the
   CAPTCHA keys" below. Fill in BOTH the site key and the secret key of a
   service; with only one of a pair (and no other complete pair), every form
   that uses the CAPTCHA refuses (#334).
5. 🔗 Ensure each component's thin include exists —
   `<Comp>/.auth/auth_creds.php` for `Go2My.Link`, `G2My.Link`, and
   `Lnks.page` — each just `require_once`s the shared file above so all three
   sites use the same database and keys. The setup wizard creates these
   automatically (0700 directory, 0600 file); the automatic upload never
   creates them (see Step 9 of the owner set-up above).

## 🤖 Setting the CAPTCHA keys (#374, D-103)

A global administrator sets the keys of the "are you human" check on the live
dashboard page **`https://admin.go2my.link/staff/captcha`** (account menu,
"Staff: anti-robot check"). No command line and no database editing is needed.

- Get a site key and a secret key from one provider: Cloudflare Turnstile, or
  Google reCAPTCHA version 2 (the tick box kind). Add the website's address
  (`go2my.link`) to the key's list of allowed domains at the provider.
- Type **both** keys and save. With only one of a pair, and no other complete
  pair, every form that uses the check is refused (#334).
- **Which service is used (D-107).** Both services can keep their keys. Choose
  one under "Which service to use" (the setting `captcha.provider`). A service
  can be chosen only when both of its keys are saved. The chosen service is used
  while both are set; if they are not, or nothing is chosen (or the stored value
  is neither `turnstile` nor `recaptcha`), Turnstile is used when both of its
  keys are set, then reCAPTCHA. Any change that switches the service in use asks
  for a tick box. Removing the chosen service's keys therefore moves the check
  to the other service if that one is complete; the choice is remembered and
  applies again when both keys are saved. The choice is shared by every copy and
  can be changed on the live site only.
- To change service without a gap: first choose the service in use (this
  switches nothing), then save the second pair (the first stays in use), then
  choose the second.
- The page cannot test a key: it never contacts the provider. Stay signed in,
  open the contact form in a private window and send a message. A wrong key can
  stop sign-up, contact, password reset, home page links, and sign-in after
  repeated failed tries. To undo it, correct the keys, choose the other service,
  or remove both keys.
- The secret key is stored encrypted with `ENCRYPTION_SALT` and is never shown
  again; an empty secret box keeps it. Removing keys asks for a tick box.
- Each change is written to the activity log without any key. Test copies can
  only look at the page.
- An existing database needs seed `118_captcha_settings_words.sql` (it adds the
  `captcha.provider` setting and the words), or the page shows key names. A key
  typed straight into `tblSettings` earlier still works, but the page reports
  that it is not stored encrypted: type it again and save.

### 🆘 If a wrong key stops you signing in

After repeated failed tries, sign-in asks for the check too, so a wrong key can
keep you out of the dashboard. To switch the check off, open the live database in
**phpMyAdmin**, choose the SQL tab and run:

```sql
UPDATE `tblSettings`
SET `settingValue` = ''
WHERE `settingID` IN (
    'captcha.turnstile_site_key',
    'captcha.turnstile_secret_key',
    'captcha.recaptcha_site_key',
    'captcha.recaptcha_secret_key',
    'captcha.provider'
)
AND `settingScope` = 'System';
```

MySQL and MariaDB count only the rows whose value really changes, so it reports
five rows changed when all five held something, fewer when some were already
empty, and none when all five were empty already. A row that is missing is not
counted either. With the four keys empty no form asks for the check, so
automated programs are not stopped by it; the choice of service is cleared too.
Sign in, then set the keys and the choice again on `/staff/captcha`.

If you know the **other** service's keys are right and are already saved, you can
switch to it instead and keep the check on. Replace `turnstile` with `recaptcha`
if that is the good one:

```sql
UPDATE `tblSettings`
SET `settingValue` = 'turnstile'
WHERE `settingID` = 'captcha.provider'
AND `settingScope` = 'System';
```

"0 rows affected" does not tell you which of two things happened: the choice
already held that value, or the `captcha.provider` row is missing (seed `118`
not applied). To tell them apart, run:

```sql
SELECT `settingValue`
FROM `tblSettings`
WHERE `settingID` = 'captcha.provider'
AND `settingScope` = 'System';
```

If it shows the service you wanted and the check still uses the wrong one, that
service's two keys are not both saved, so the other service is used: use the
first statement instead. If it shows no row at all, the row is missing: use the
first statement instead too.

While the settings table cannot be read at all, every form that always asks for
the check is refused with "try again in a few minutes", and sign-in asks for it
(and so refuses) only after repeated failed tries (#377). Nothing needs doing:
it stops when the database answers again.

> 🔒 **Security:** `auth_creds.php` (shared) and `.auth/auth_creds.php`
> (per-component, thin) are excluded from git via `.gitignore` and blocked
> from web access via `.htaccess`.

## 🚨 Breach response and organisation-choice links (#351)

The breach response cancels every outstanding e-mailed organisation-choice link. If the account
is not yet erased (the request is still pending), the next try of that erasure e-mails a new link
with a new waiting time. To do that the response clears `orgChoiceSendFailedAt` (when sending
first failed), so **the D-047 retry period starts again**: if the new e-mail cannot be sent, the
erasure waits for up to the full `gdpr.org_choice_send_retry_days` counted from that new try.
Clearing that column by hand has the same effect. The old deadline is kept until the new e-mail
is sent; if it ends first, the question counts as unanswered. If the
account is already erased, its address is not kept and nothing can be sent again: the
organisation's details are removed when the waiting time ends. Apply seed
`112_session_signout_org_link_words.sql` to an existing database.

## ✉️ Confirmed email addresses (#350, D-063)

Nobody can sign in until their email address is confirmed. A session of an unconfirmed account
ends on its next page, and its API keys are refused (not deleted) until it is confirmed.
Clicking the confirmation link confirms an address. So does setting a new password from a reset
link sent by email, including the one in a breach notice (D-066); changing the password from the
profile page does not. Confirming ends the account's older sessions. One account is sent at most
one new confirmation link every 15 minutes (`security.verify_resend_cooldown_seconds`). The
resend page does its work after sending the answer only where PHP offers
`fastcgi_finish_request` or `litespeed_finish_request`; elsewhere a visitor timing it may be able
to tell that an address is waiting to be confirmed. Which applies on Dreamhost is not checked. Accounts
moved from the old service and the administrator made by the setup wizard are already confirmed.
An account created by hand in the database is not, unless `emailVerified` is set to `1`.

Before uploading to an existing database, list the accounts this affects:

```sql
SELECT `userUID`, `email`, `role` FROM `tblUsers`
WHERE `emailVerified` = 0 AND `isActive` = 1;
```

Each of those people can get a new link at `/resend-verification`. The sign-in page offers it
after a correct password. **If email cannot be sent**, first fix email sending. If one person
must get in before then, and you have checked by some other means that the address is theirs,
whoever runs the database can confirm that one account:

```sql
-- Sign out first, so no old sign-in comes back.
UPDATE `tblUserSessions` SET `isActive` = 0
WHERE `userUID` = 123; -- the number from the list above

UPDATE `tblUsers` SET `emailVerified` = 1, `emailVerifiedAt` = NOW(),
    `emailVerifyToken` = NULL, `emailVerifyExpiry` = NULL
WHERE `userUID` = 123; -- the number from the list above
```

## 🔗 Setting up the organisation that CueRCode uses (#361)

CueRCode (the QR code service) calls the API with one key. **Nothing below is done by the software, and
none of it has been checked on the live site.** Do it on the live copy, and tick each point when seen.

1. **A dedicated account.** Sign up an account used by nobody in person, with an e-mail address that will
   stay working, confirm the address, and accept the Terms. Signed in as it, create the organisation
   (this makes it that organisation's administrator).
2. **The plan: Enterprise.** It has API access, no limit on switched-on links (CueRCode "switches off" a
   code by re-pointing it, so its link stays on) and no statistics window, so click totals never go down.
   The dashboard only lets a global administrator change the plan of their own organisation, so set it
   in the database (put the organisation's handle in place of `HANDLE`):

   ```sql
   UPDATE `tblOrganisations` SET `tierID` = 'enterprise' WHERE `orgHandle` = 'HANDLE';
   ```

   - [ ] The organisation page shows Enterprise.
   - [ ] Nobody has changed the Enterprise plan's values: unlimited links, unlimited statistics window.
3. **The key.** Signed in as the dedicated account, make a key with the permissions "View short links",
   "Create & edit short links" and "Link dynamic QR codes (CueRCode)" (`urls:read`, `urls:write`, `qr:link`; add
   `analytics:read` only if CueRCode reads the statistics routes, and "Permanently erase short links"
   (`urls:erase`) only if CueRCode is to erase links when people ask, #447). The key is shown once. Hand it over
   privately; never put it in a file in this repository.
4. **How often it may call.** Enterprise allows 75,000 requests a day, shared by the whole organisation
   (D-169; on an existing database run migration `063`, or the site-wide `api.default_daily_limit`, 5,000 as
   shipped, still applies). For a busy service, raise the per-minute limit on
   `/staff/api-key-limits`. A daily figure for one key has no screen:

   ```sql
   UPDATE `tblAPIKeys` SET `rateLimitOverride` = 100000 WHERE `apiKeyPrefix` = 'FIRST8';
   ```

5. **The two switches.** Both are off as shipped and have no screen. Switch them on only when CueRCode is
   ready. `cuercode.allow_external_shortcode` matters for retries: without it a retried create is quietly
   given a different short code.

   ```sql
   UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingID` IN ('cuercode.integration_enabled', 'cuercode.allow_external_shortcode');
   ```

   - [ ] `api.public_enabled` is on as well.
   - [ ] A test create returns `201` with the short code that was asked for, and reading it back shows the
     same `short_url` and `qr_code_external_uuid`.
6. **Keep the account alive.** The key stops working if the account is suspended or removed, stops being
   the organisation's administrator, has its e-mail address unconfirmed, is made to set a new password
   (a breach response does this), or has Terms waiting to be accepted. Do not ask for the account to be
   deleted: removing an organisation's last administrator can close the organisation, and a closed
   organisation's links are switched off (D-041). Consider a second, human administrator.

## 🔐 Wrong passwords at sign-in (#455, D-171)

Nothing to set up: no migration and no new setting. `tblFormAttempts` (migration `043`) holds the counts.

- **A connection the account has signed in from before** (the address of its last sign-in or of a kept
  sign-in, made since the password was last changed or reset; for IPv6 the whole /64 block) has its own count.
  So does the connection that made the latest change or reset, including a reset forced on screen. It is read
  from that change's record in the activity log, so it stops counting once retention has blanked the address.
  It can try `security.max_login_attempts` (5, and never read as less than 1) wrong passwords in
  `security.lockout_duration` (15 minutes), and is not held by a lock that strangers caused. Once it has used
  those, or the known connections' share of the day, it is treated like everybody else.
- **Everybody else:** five wrong passwords in a row lock the account for 15 minutes. When the lock runs out the
  count starts again.
- **The day's limit per account** is one wrong password for each lock-out period in a day, and never more than
  96. A fifth is for known connections and the rest for strangers (19 and 77 by default; 4 and 20 with a lock of
  one hour). The known connections' share is **one pot for the whole account**, not one for each connection.
  When the strangers' share is used up they are refused until the day has passed, even with the right
  password.
- **When no counts are used.** If the strangers' share would be smaller than
  `security.max_login_attempts` (with 5 tries, a lock of more than 4 hours), only the account lock applies, to
  everybody, exactly as before #455: known connections are held by it too, and after it runs out one wrong
  password locks again.
- **Guesses sent at the same moment** are each added to the account's count before the password is tried, so they
  get no more tries than the lock allows.
- **Locked out on a new connection during an attack?** Reset the password: a new password starts fresh counts,
  clears the lock, and the connection that resets it is trusted.
- **Password changes and resets made before this release were not recorded.** Addresses used before one of those
  are still trusted until the password is next changed or reset.
- If `tblFormAttempts` cannot be used, only the account lock applies, and it locks again after one wrong
  password, as it did before #455. If a count is only busy (many attempts at the same moment), the attempt is
  refused.

## 🚨 Locked out: emergency access (#456, D-172)

Start with the ordinary way. Use these only when it does not work.

| What happened | What to do |
|---|---|
| A global administrator forgot the password, and e-mail works | "Forgot password" on the sign-in page |
| Too many wrong passwords, perhaps a stranger's | Sign in from a connection the account has used before, or reset the password (see "Wrong passwords at sign-in") |
| The administrator cannot get in and the reset e-mail does not arrive, or every password was cancelled by the breach response | **Restore an administrator** (below) |
| No global administrator account can be used at all (switched off, suspended or erased) | The setup wizard's recovery code, then repair the account in the database |
| An organisation's administrator is lost | A global administrator gives another **member** the role (below) |

### Restore an administrator (setup wizard)

It needs access to the server's files (SFTP or the host's file manager). It works only on the live site, over HTTPS.

1. Open `admin.go2my.link/setup/` and choose **"Forgotten the password? Restore an administrator"**. If the page
   shows no sign-in but asks for a recovery code straight away, use that; the same restore screen follows.
2. Press **Make a recovery code**. Open `web/_auth_keys/.setup_recovery_token` on the server, copy the code and
   paste it in. It works once, for 60 minutes.
3. Choose the account. Press **Email the reset link**, or, when e-mail is not working, **show the link here**.
4. Open the link, set a new password, and sign in. If the site is closed for maintenance, open it first (the
   button on the same page), or the link answers "closed". Somebody still signed in who opens a reset link is
   sent to their profile instead of the reset form: sign out first, or use a private browser window.

What it does and does not do:

- The old password keeps working until a new one is set. Nothing else about the account changes.
- Setting a password with this link also confirms the account's e-mail address, because a person with control of
  the server's files has vouched for it.
- The restore is written to the activity log **before** the link exists (if it cannot be written, no link is
  made), the other global administrators are e-mailed without the link, and every global administrator's
  dashboard shows it for 30 days. Both say a link was asked for, not that the account was restored. The page is
  shown before those e-mails are sent, and no further one is started after 5 seconds.
- The link works for as long as any reset link (`auth.password_reset_expiry`, one hour). While it waits, "Forgot
  password" for the same account sends nothing (the visitor sees the usual answer), so a stranger cannot cancel
  it. The breach response cancels it, and a sign-in that is forced to reset replaces it: then restore again. If
  the server's mail system refuses the link, it is cancelled at once.
- It cannot restore an account that is switched off, suspended or erased, and it does not change two-step
  sign-in.

Somebody who can read the server's files can do this, and could already change the database directly. Keep the
server's passwords as safe as the administrators' own.

### A new administrator for an organisation

`admin.go2my.link/staff/org-administrators` (account menu, "Staff: organisation administrators").

1. Check the request first, by a route you already trust (not only a message from the person asking).
2. Type the organisation's handle, choose one of its members, say how you checked, and type your own password.
   The page lists 200 members; in a larger organisation, search by user name or e-mail address.
3. The member becomes an administrator. Nobody is demoted or removed. The member and the other administrators of
   the organisation are e-mailed, and the change is recorded.

Only an existing member whose account is switched on, not suspended and confirmed can be chosen. Bringing in
somebody from outside, for an organisation with nobody else in it, is not possible in this version (D-172).

### Adding a second global administrator

With only one, losing that account leaves the server's files as the only way back.

1. The person registers an ordinary account and confirms its e-mail address.
2. Sign in as a global administrator and open `admin.go2my.link/staff/global-administrators` (account menu,
   "Staff: global administrators").
3. Search for them by user name or e-mail address, choose them, type your own password and press
   "Make this person a global administrator".
4. They sign in again, and the dashboard shows the staff pages. Every global administrator is e-mailed. The
   "only one global administrator" warning goes.

The same page removes one. It refuses unless at least one other global administrator is left who can sign in
and whose role has no end date ([D-173](decisions/D-173-global-administrator-page.md)).

If the page itself cannot be used, the same can be done in the database (phpMyAdmin). This way is not
recorded and nobody is told, so use the page when you can.

1. Export `tblUsers` and `tblUserAccountTypes` first.
2. Find the account's number: `SELECT userUID, username, email, isActive, isSuspended, emailVerified FROM tblUsers WHERE email = 'their@address';`
3. Run both statements, with the account's number in place of `0` in the first line:

```sql
SET @newAdmin = 0;
UPDATE `tblUsers` SET `role` = 'GlobalAdmin' WHERE `userUID` = @newAdmin AND `isActive` = 1 AND `isSuspended` = 0 AND `emailVerified` = 1;
INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `grantedByUserUID`, `grantedAt`, `expiresAt`, `isActive`)
    SELECT `userUID`, '[default]', 'global-admin', NULL, NOW(), NULL, 1 FROM `tblUsers` WHERE `userUID` = @newAdmin AND `role` = 'GlobalAdmin'
    ON DUPLICATE KEY UPDATE `isActive` = 1, `expiresAt` = NULL;
```

## 🔒 SSL / HTTPS

- ✅ All three domains use HTTPS (Let's Encrypt via Dreamhost)
- ✅ HTTPS is enforced via `.htaccess`:
  ```apache
  RewriteCond %{HTTPS} off
  RewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
  ```
- ✅ HSTS headers set in `.htaccess`

## 🛡️ Security Headers

Applied via `.htaccess` on all domains:

```apache
Header set X-Content-Type-Options "nosniff"
Header set X-Frame-Options "SAMEORIGIN"
Header set X-XSS-Protection "1; mode=block"
Header set Referrer-Policy "strict-origin-when-cross-origin"
Header set Permissions-Policy "camera=(), microphone=(), geolocation=()"
```

Content Security Policy (CSP) is configured per-component to allow required CDN sources.

## ⏰ Scheduled Jobs (GDPR Deletion + Retention)

The account-deletion (#163) and data-retention (#167) jobs run from a
token-guarded endpoint, `https://admin.go2my.link/cron`
(`web/Go2My.Link/_admin/public_html/cron.php`), meant to be hit by an
external scheduler — Dreamhost Panel's own cron, cron-job.org, or a GitHub
Actions `schedule:` job. Until #198 was fixed, that endpoint could never run
anything: its shared library (`web/_functions/cron.php`) has the same file
name as the endpoint, and the library's direct-access guard compared file
names only, so the guard mistook the endpoint's own request for someone
opening the library directly and redirected before any job code ran. Every
direct-access guard in the codebase now compares real, resolved file paths
instead, which tells the two files apart.

The endpoint answers "not found" unless the copy is marked live (see "How the
software knows which copy it is") and the address is not a test address,
because test copies share the live database
([D-029](decisions/D-029-test-sites-shared-database.md)). Point the scheduler at
the live address only.

The endpoint itself ships switched off (`cron.enabled` and
`cron.dispatch_token` both default to off/empty in
`web/_sql/seeds/020_cron_gdpr_settings.sql`), and so do account erasure and the
clean-up of old records. Once the clean-up has been switched on at launch
(migration `052`), the live copy also runs it now and then on ordinary page
visits, even with no timer. Deleting whole old records (switched off, `0` days)
would still need the timer.

### 🧭 Setting it up: the staff Timed Jobs page (#178, D-008)

Owner decision [D-008](decisions/D-008-timed-jobs-trigger-configurable.md): a
global administrator chooses what starts the timed jobs. Everything is done on
the staff page **`https://admin.go2my.link/staff/timed-jobs`** (in the account
menu as "Staff: timed jobs", global administrators only):

1. **Choose the method:** a DreamHost Panel timer, a GitHub scheduled task, or
   an outside web timer (such as cron-job.org). The page opens the exact steps
   for the one chosen. Set up only one, or the jobs are started twice as often
   (harmless, because two runs never overlap, but wasteful); the page warns
   when the newest run came from another method.
2. **Make the secret token.** It is shown once, on the page that made it. Only
   its SHA-256 hash is stored (`cron.dispatch_token_hash`), so it cannot be
   shown again; make a new one if it is lost, which stops the old one at once.
   A token set by hand the older way (`cron.dispatch_token`) still works until
   a token is made on the page, which clears it.
3. **Give the token to the timer**, following the page's steps. The address
   takes it in the `X-G2ML-Cron-Token` header (preferred), in a POST field
   named `token`, or as `?token=` in the address (last resort: it then appears
   in the web server's access log). Each method's address carries
   `&via=dreamhost`, `&via=github` or `&via=webcron`, which only labels the run.
4. **Switch timed jobs on**, then the jobs you want. Account erasure starts in
   report-only mode. Any change that would let accounts really be erased
   (choosing to really erase, or switching account erasure or timed jobs on
   while report-only is already off) needs a tick box and an active account
   recorded as carrying out erasures (`gdpr.deletion_job_actor_uid`), both on
   the page. While timed jobs and real erasure are both on, making a new token
   needs the same two things (except replacing an existing token while that
   account is missing or not active, see "When a run has a problem"), and changing the recorded account needs the tick
   box and an active account. A real erasure run also refuses to start when the
   recorded account is not active. Changes are made on the live copy only: on
   a test copy, or a copy not marked live, the page can only be looked at
   (owner decision D-058).
5. **Check it is running:** the page lists the last runs (from
   `tblScheduledJobRuns`) and warns when none has been recorded for
   `cron.stale_warning_hours` hours (3 by default), or when the last one
   reported a problem.

Switching something on or off, moving between report-only and really erasing,
and making or removing the token take two steps (choose, then confirm). The
method, the recorded account and the periods are saved in one step. Every
change is written to the activity log with the staff member's account, even
when activity logging is off.

The address answers a run with counts only. It does not send back the numbers
of the erasure requests a report-only run found; those are in the activity log
(`data_deletion_due_dryrun`).

### 🚨 When a run has a problem (#342)

| Answer | What it means |
| --- | --- |
| `200` | The run finished, stopped early because its time ran out, or was skipped because another run was still going |
| `409` | The jobs ran, but at least one reported a problem. `problemJobs` in the answer names them (`deletion`, `retention`); the other jobs' work was done |
| `404` | Timed jobs are off, the token is wrong, or the copy is not live |

A `409` makes every kind of timer show a failure: the GitHub task fails, a
DreamHost cron job using `curl -fsS` prints an error (and e-mails it, if an
address was given), and an outside web timer counts a failed run. It repeats on
every run until the cause is put right. Active global administrators are also
e-mailed, at most once a day (`cron.problem_email_sent_at`); if no e-mail can be
sent, the next run tries again.

Problems that answer `409`: the account recorded as carrying out erasures is
missing, erased or not active (real erasure only); the due erasure requests
could not be read; a request could not be erased (including while the question
about a person's organisation still cannot be e-mailed); and a clean-up that
could not delete or update (form attempts, activity records, expired data
downloads, fault records, invitations, cookie choices).

Not covered, still `200`: a failure inside the erasure follow-ups (organisation
questions past their deadline, freed web addresses) or the removal of old
sign-in sessions (both only write to the server's error log), and a run whose
record could not be saved.

**The recorded account.** If the batch erases the recorded account itself, or it
stops being active during a run, no further request is carried out and the run
answers `409`. The Timed Jobs page warns when that account is missing, not
active, or has its own erasure request waiting.

**A leaked token** can always be replaced on the page. While the recorded account
is missing or not active, replacing an existing token needs no tick and no
account, because nothing can be erased in that state. Removing the token is also
always possible.

**The GitHub scheduled task** is `.github/workflows/timed-jobs.yml`. It runs at
17 minutes past each hour from the `main` branch only, and does nothing unless
the repository variable `G2ML_TIMED_JOBS_METHOD` is `github`. The token goes in
the secret `G2ML_CRON_TOKEN` of an environment named `timed-jobs`, which should
be limited to the `main` branch. It uses no actions and has no repository
permissions; the token is passed to curl on standard input and the answer's
details are not printed.

⚠️ **GitHub can switch the task off.** GitHub switches off scheduled workflows
in a public repository after 60 days with no repository activity. Account
erasure could then stop without anyone being told. While this method is in use,
check at least every few weeks that the staff page lists recent runs (it warns
when none has been recorded, but only to somebody who opens it). If runs have
stopped, open **Actions** on GitHub, choose "Timed jobs" and, if GitHub says
the workflow is switched off, switch it on again.

**Not checked yet:** none of the three methods has been tried against the
real DreamHost panel, GitHub's scheduler or an outside timer service; the menu
names in the page's steps are written from their documentation as known, not
from a fresh look. See owner action **A46** in
[PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md).

## 📊 Monitoring

- 🐛 **PHP errors:** Logged to `tblErrorLog` (custom error handler)
- 📊 **Activity:** Logged to `tblActivityLog` (all requests)
- 📋 **Server logs:** Dreamhost provides access/error logs via panel
- ⏱️ **Uptime:** External monitoring recommended (e.g., UptimeRobot)

## ⏪ Rollback Procedure

🚨 During the old data move, follow [INSTALL.md](INSTALL.md) ("Starting the move
again") instead: never restore the database once `g2my.link` has switched.

🔀 If the code was installed with the update button, use its escape hatch, or
"Going back by hand" in the U7 section above, which puts back the release the
button kept in `_upgrade/previous/`.

1. 🔍 Identify the issue and affected files
2. 🔄 Revert files via SFTP (restore from `_backups/` or git)
3. 🗄️ If database changes are involved, restore from backup
4. ✅ Verify rollback resolved the issue
5. 📝 Document the incident in `DEV_NOTES.md`

## ✅ Pre-Launch Checklist

- [ ] ✅ All 480 migrated URLs resolve correctly
- [ ] 🌐 Custom organisation domains working
- [ ] 🔒 HTTPS enforced on all domains
- [ ] 🛡️ Security headers in place
- [ ] 🚨 Each copy in use has its own `_auth_keys/` and `<Component>/.auth/`, all naming the same database (Step 9 of the owner set-up)
- [ ] 🚨 #93 — **after the last data move run, not before** ([INSTALL.md](INSTALL.md) step 49): old database credential rotated or its user deleted, and `public_html_legacy/` removed from the server
- [ ] 🔒 Private directories (`_auth_keys`, `.auth`, `_includes`, `_functions`) not web-accessible
- [ ] 🐛 Error logging to database working
- [ ] ❌ Debug mode disabled in production
- [ ] 🔒 `auth_creds.php` not accessible via browser
- [ ] 📋 `.gitignore` excludes all sensitive files
- [ ] 🌐 DNS cutover plan documented and tested
- [ ] ⏪ Old service rollback procedure documented

## 📚 Related Documentation

- 📋 [ARCHITECTURE.md](ARCHITECTURE.md) — System architecture overview
- 🗄️ [DATABASE.md](DATABASE.md) — Database schema reference
- 📡 [API.md](API.md) — API endpoint reference
- 🚀 [MIGRATION_PLAN.md](MIGRATION_PLAN.md) — Migration execution plan & launch checklist
- 🌍 [TRANSLATION.md](TRANSLATION.md) — Translation guide
- ♿ [ACCESSIBILITY.md](ACCESSIBILITY.md) — Accessibility standards
