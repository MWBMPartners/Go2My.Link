# 🔄 Go2My.Link — How new versions reach a copy (updates)

> One page that says how a new version of the program files gets onto a copy of the site, who can
> stop a fake one, and what the owner must do before any of it can work. The details of each
> piece are in [DEPLOYMENT.md](DEPLOYMENT.md); this page ties them together. The plan it came
> from is [plans/2026-12-01-install-upgrade-and-updater.md](plans/2026-12-01-install-upgrade-and-updater.md)
> (issues #383 and #384). Owner decisions: D-007, D-103, D-123 to D-129, D-139, D-153, D-154 in
> [decisions/](decisions/README.md).

## 📋 What this is, and where it stands

A **copy** is one full set of the program files on the server: `live`, `alpha`, `beta` or `rc`
(see [INSTALL.md](INSTALL.md), "Words used here"). **Updating** means replacing a copy's program
files with a newer version. Updating **never changes the database by itself**: after new files
arrive, any waiting database steps are run by a global administrator in the setup wizard
(`https://admin.go2my.link/setup/`), and the dashboard shows a banner until they are (D-129).

**Where it stands (checked against the code on 2026-12-15):**

- ✅ Built: the signed release workflow, the checks a copy makes, the daily look for a newer
  release, the download and safe unpacking, the swap with automatic reversal, the escape hatch,
  rollback, and the **Staff: updates** screen (`/staff/updates`).
- ⏳ **Cannot do anything real yet.** The list of trusted signing keys
  (`web/_functions/update_keys.php`) is empty on purpose, so every release is refused until the
  owner makes a key (checklist A85). No release has been made by the new workflow (it needs the key first).
- ⏳ **Not tested against the real thing:** the workflow has never run on GitHub, the downloader
  has never fetched from GitHub, nothing has run on the real host, and the Updates screen has
  not been looked at in a browser. See "What was tested, and what was not" below.
- 🔜 **MWBM Updater** (a later service that could tell copies about updates) is not built. Only an
  empty placeholder for it exists in the code; it always answers "not available" and GitHub is asked next.

**Words used on this page**

- **Signature (Ed25519):** a short code made with a secret key that anyone holding the matching public key
  can check but cannot copy. Ed25519 is the name of the method.
- **opcache:** PHP's memory of files it has already read. If it is not told that a file changed, the server
  can keep running the old code for a while.
- **PHP-FPM, LiteSpeed:** two ways a web server can run PHP. Both can finish sending a page to the visitor
  and carry on working afterwards; some other set-ups cannot.
- **503:** the web server's "try again in a moment" answer.
- **`frame-ancestors`:** a page setting that says whether other sites may show the page inside theirs.
- **Releasing the session:** letting go of the signed-in record so other requests are not held waiting.
- **Compile-time error:** a mistake PHP finds only when it first reads the file, so a quick "is this
  file well-formed" check can miss it.

## 🛣️ The three routes

| Route | What happens | Status |
|---|---|---|
| **1. GitHub upload** (D-007) | A person starts the upload workflow. It copies the files to the host by SFTP (a file-copy tool), one copy per branch. This is the normal route and the default for every copy | Works today as before. Not changed by the update work, except that it now refuses to touch a copy marked for route 2 |
| **2. Install button** (D-124) | A global administrator opens **Staff: updates** on the dashboard, checks for a release, prepares it, then installs it. The site downloads a **signed** release from GitHub and swaps its own folders. **Off until switched on, per copy** | Built, not yet used. Needs the owner's signing key first |
| **3. MWBM Updater** (D-123) | A later service would be asked first, with GitHub as the fallback | Not built. An empty placeholder only |

A copy uses **one** route at a time. The marker file `_auth_keys/.update-mode` on the server says
which: `github-upload` (or no file) is the normal upload; `install-button` means the button is in
charge. The upload script reads that file before it builds anything and **stops with a message,
uploading and removing nothing,** when it says `install-button`, or says something the script does
not know, or cannot be read. The Updates screen's two buttons ("Switch the install button on for
this copy" and "Go back to the GitHub upload") change the marker.

## 📦 How a release is made

A release is the **whole platform** (no single-component releases), signed. It is made by the
**"🚀 Create Release"** workflow (`.github/workflows/release.yml`), started by hand from the
Actions page. Nothing else starts it: no push, no merge, no tag.

| Branch | Version form | Channel |
|---|---|---|
| `main` | `1.4.0` | stable |
| `release-candidate` | `1.4.0-rc.1` | rc |
| `beta` | `1.4.0-beta.1` | beta |
| `alpha` | `1.4.0-alpha.1` | alpha |

**Before starting it**, in `web/_functions/version.php`: set `G2ML_VERSION` and raise `G2ML_BUILD`
above the build of every earlier release on any branch. The build number is one counter that only
goes up and is never reset when the version changes (D-139). It is the same number in the code,
the tag, the zip's name, the release notes and on screen. Today the file says version `1.0.0-rc.1`,
build `1`; the owner sets the real numbers when the first release is made. The first release
needs build 2 or higher: the code in the repository already says build 1, and a copy running build 1 would
never be offered a release that is also build 1 (a release is offered only if its build is higher).

**What the run does**, in three jobs:

1. **Checks** (no secrets): PHP lint and the unit tests on PHP 8.4 and 8.5.
2. **Build and sign.** This job belongs to the GitHub environment `release`, which holds the
   secret key and where the owner must press Approve. It checks the branch, the typed version and
   build against `version.php`, builds a zip from one commit (with the same "never include" list the
   upload uses, `web/_functions/protected_paths.txt`), writes the list of contents
   (`release-manifest.json`), signs it, writes and signs the new channel list, and then **checks
   everything again with the site's own checking code**, the way a copy would. If that fails, nothing
   is published.
3. **Publish.** This job can write to the repository but never sees the key. It checks again,
   makes a **draft** release, reads back what GitHub holds and compares it, publishes it, and only
   then updates the channel list.

**What is published.** On the release, tagged `v<version>+build<N>`: the zip
(`go2mylink-<version>-build<N>.zip`), `release-manifest.json`, its `.sig`, and a copy of the signed
channel list. On a fixed release tagged **`update-index`**: `channels.json` and `channels.json.sig`,
which give the newest version and build in each channel. Copies read this small list first so they do
not use GitHub's API limit (60 calls an hour, shared with every site on the same host address).

**What makes a run stop** (all checked in `scripts/release-workflow-lib.php`): any branch but the
four above; not the branch's newest commit; a version or build that differs from `version.php`; a
build number already used by any earlier release; a commit that does not come after the last
release of the same channel; a signing key that is not trusted by the code being released **and**
by the last release of every channel in the published list; an existing release or draft with the
same tag; or a channel list that changed while the run waited.

**Making one**, step by step (owner), is in [DEPLOYMENT.md, "Making a signed release"](DEPLOYMENT.md#-making-a-signed-release-384).
What to do when a run fails part-way is in the same place.

## 🔒 The threat model, in plain words

This says what each part protects against and, as plainly, what it does not.

| What could go wrong | What protects against it | What it does **not** do |
|---|---|---|
| Someone reads or changes a download on its way | Only https addresses on GitHub's own hosts are fetched (`github.com`, `api.github.com`, `objects.githubusercontent.com`, `release-assets.githubusercontent.com`), also after every redirect. The archive must match its signed size and fingerprint | If GitHub itself serves wrong files, https does not help; the signature below is what catches that |
| Files on GitHub are replaced with fake ones, or a fake list is served | Every release carries a signature (Ed25519, see "Words used"; checked with PHP's `sodium`) made with a key whose **public half** is in `update_keys.php`. The signature covers the exact bytes of the list of contents, which holds the fingerprint of the zip and of every file inside it. A different label is signed in front of a release list and a channel list, so one cannot pass for the other. The signature is checked **before** the file is read as JSON | A thief who holds the secret key can sign anything (see "A lost or stolen key" below) |
| An old, genuine release is sent again to take a copy back to a worse version | The build number is inside the signed list. A release is offered only if its build is higher **and** its version is not older. A channel list older than one already seen, or naming a lower build, is refused (the newest list time and the highest build per channel are remembered in `_auth_keys/.update_check`) | The same version with a higher build is accepted (that is how a rebuild works). If a wrong, too-high build number was ever signed, copies refuse every lower one until the file is deleted by hand |
| A test release lands on the live site | The channel is inside the signed list, not taken from GitHub's "pre-release" tick. `live` takes stable only; `rc`, `beta`, `alpha` take their own channel and anything more finished. A copy nothing identifies takes nothing | |
| A booby-trapped zip | Every entry is checked before anything is written: links, folders, names not in the signed list, repeated names, names that differ only in capitals, `..`, absolute paths, anything outside the release's folders, any server-owned name, encrypted entries, wrong sizes or permissions, and files that unpack bigger than they say are all refused. Files are written one at a time and each is checked against its signed fingerprint, and again just before the swap | A release signed by the real key can still contain bad code. The signature proves who made it, not that the code is good |
| A stolen sign-in (someone else's signed-in session) | The install needs a global administrator **and** their password typed again for each action; five wrong passwords on one account, within 15 minutes of each other, lock that account out of the screen for 15 minutes. So a thief who only has a signed-in browser session cannot act without the password. Only signed releases can be installed, so even a signed-in administrator cannot put arbitrary files on the server through the button | **A stolen password is not stopped by any of this.** Whoever has an administrator's password has full use of the button: they can switch it on, install a **genuine** release that the copy may take, or roll back. The only limit is "signed releases only". There is no second factor yet. Wrong guesses lock only the account they are made against, and only someone already holding that administrator's sign-in can trigger it, so a stranger cannot lock the real administrator out |
| The button used against another site | The download goes only to the host list above | |
| GitHub account broken into | The signing key is held by the `release` environment, so a run cannot get the key until the owner presses Approve | **Only as strong as the owner's settings on GitHub; the code does not check them.** The branch check runs inside the workflow of whichever branch was started, so the real gate is the environment's "Deployment branches" setting. If "Required reviewers" is not set to the owner, any run on an allowed branch is handed the key at once. Someone who can also approve a run, or who can change the environment, can get the key. Separately, any workflow with write access can delete or replace the `update-index` release **without** the key: copies then stop seeing updates (or see only an older list), but nothing wrong gets installed, because every list and release is still checked against its signature |
| Another customer on the same server reads private files | The work folder `_upgrade/` and each new staging folder are made `0700`, and its records `0600` (the unpacked site files themselves get the normal 755 and 644) | Not a guard against the server's own administrators or a broken host |
| The program folders can be written by PHP | Already true for the upload (D-007) and not made worse | A flaw in the site could in principle replace files. The button does not add this |
| A half-finished swap | Every move is written to a journal first; any failed move or failed self-check reverses all moves; the next request to almost any page finishes or undoes an interrupted swap | Five pages that use `test_gate_standalone.php` and `404.php` do not load the recovery guard, so they do not trigger it. A swap the server's own settings stop from being put right is set aside after three tries and needs a person (see "If the update button stops part-way" in DEPLOYMENT.md) |
| A mistake in the database after an update | The button **never** touches the database. Database steps wait for an administrator in the wizard (D-129), and the add-only rule keeps older code working with newer tables | Rolling back files does not undo database steps. The database is never rolled back by the site (undo files stay off the server, #340) |

## 🔑 The signing key

### What it is

A pair of keys made on the owner's own computer. The **secret** half signs releases. The **public**
half is written into `web/_functions/update_keys.php`, committed, and goes out to every copy. A copy
trusts a key only once that file, with the key in it, is on the copy. D-125: GitHub holds the secret
key first; later the owner may hold it and sign with a command.

### Making the first key (the owner does this, once)

Full steps are in [DEPLOYMENT.md](DEPLOYMENT.md#-making-a-signed-release-384). In short:

1. On your own computer, not the host: `php scripts/release-keygen.php --secret-file=$HOME/g2ml-release.key`.
   The secret goes only to that file and is never shown. The script prints the public key, its ID
   (the first 16 characters of the key's SHA-256 fingerprint) and the entry to paste.
2. In GitHub, **Settings, Environments**: make an environment called `release`. Set **Required
   reviewers** to yourself (without it the key has no real protection) and **Deployment
   branches** to only `main`, `release-candidate`, `beta` and `alpha`. Leave "Prevent self-review"
   off, because you are the only reviewer and start the runs yourself (#384). Put the secret in the
   environment, not in the repository secrets:
   `gh secret set G2ML_RELEASE_SECRET_KEY --env release < $HOME/g2ml-release.key`.
   ⚠️ **Never leave out `--env release`.** Without it the command makes a **repository** secret, which a
   workflow on any branch can read. If you did it by mistake, delete that secret and make a new key.
   Keep a private backup of the key, then delete the file.
3. Paste the printed entry (public half only) into `update_keys.php` and commit it.
4. Get that file onto every copy by the **GitHub upload**. A release is trusted only by copies that
   already hold its key.

Each entry in `update_keys.php` has exactly six fields (`keyId`, `publicKey`, `validFrom`,
`validUntil`, `revoked`, `note`); anything else makes the whole list invalid and every release is
refused. Up to 8 keys are allowed. The file explains each field.

### Changing to a new key

The workflow signs each release with **one** key. (The script `scripts/release-sign.php` can add a second
signature, but the workflow does not use it, so follow the order below; the comment in `update_keys.php` now
says the same.) The rule the workflow enforces is that the signing key
must already be trusted by the last release of **every channel**, so nobody is stranded:

1. Make the new pair on your own computer. Keep the new secret half.
2. Add the **new** public key to `update_keys.php`, beside the old one. Release every channel that
   has a release, each signed with the **old** key. Copies that install these now trust both keys.
3. Only then replace the secret in the `release` environment with the new one. From now on sign
   with the new key.
4. When every copy has a release that trusts the new key, set the old entry's `validUntil` to a date,
   or `revoked` to `true`, in a later release. Then destroy your private backup of the old secret key.

Write every key change in `docs/decisions/` and on #384.

### A lost or stolen key

- **Stolen:** set `revoked` to `true` on its entry (and add a new key). Send that out by the **GitHub
  upload**, not the install button, because a thief holding the old key could sign a release that
  undoes the change. **But the upload refuses any copy whose marker says `install-button`, and those are
  exactly the copies at risk.** So, in this order: (1) on each such copy press **Go back to the GitHub
  upload** on its Updates screen (or delete `_auth_keys/.update-mode` by SFTP); (2) nobody presses
  **Prepare** or **Install** on that copy until the change has arrived; (3) then run the upload. A revoked key in the newest release of a channel, a release tag that was deleted
  but is still in the published list, and a stolen key are cleared only by deleting the `update-index`
  release and ticking "start_channel_list" on the next run (known limit, #384).
- **Lost:** the workflow's check that the new key is trusted by every channel's last release can never
  pass. The only way past is to delete the `update-index` release and tick "start_channel_list";
  copies then get the new key by the GitHub upload.

## 🖥️ Using the install button on a copy (owner)

1. A copy needs PHP's `sodium` (checks signatures) and `zip` (unpacks the release), plus `curl` or
   `allow_url_fopen`, and PHP must be able to write in `_auth_keys/`, `_logs/` and `_upgrade/`. Without
   `sodium` or `zip` the upload route still works. The setup wizard lists `sodium` and `zip` as advised, not required.
2. As a global administrator open **Staff: updates**. It shows the version and build the copy runs, how
   the code arrived, the daily check's answer, and why the button is on or off.
3. **Switch the install button on for this copy.** This writes the marker and the setting
   `updates.install_button` together (it starts off, D-124). Until then the GitHub upload carries on
   for that copy.
4. **Check now** (once every five minutes), **Prepare** (download, check the signature, unpack and
   self-test; a big download may need more than one press), then **Install**. Each action asks for your
   password again.
5. After an install, the page shows once the **escape hatch's** address and its one-time code. Write them
   down: the code is not kept, logged or e-mailed.
6. Then open the setup wizard and run any waiting database steps. They never run by themselves.

The site closes for the swap (at most 30 minutes) using the maintenance file. Short links and LinksPage
pages are never paused. Global administrators are e-mailed when a release is prepared, installed, rolled
back or fails. Every event is also written to `_logs/upgrade.log`.

The daily check runs only on the main site, after the page has been sent, and only on a server that can
send a page early (PHP-FPM or LiteSpeed, see "Words used"). Elsewhere a copy is not checked until someone presses **Check
now** (the timed-job route is not built). It can be switched off with `define('G2ML_UPDATE_CHECK_OFF',
true);` in `_auth_keys/auth_creds.php`.

## 🆘 The escape hatch and rollback

- **Automatic going back.** If any move fails or the self-check after the swap fails, every move is
  undone and the site is as before. The reason is kept in `_upgrade/last-attempt.json`.
- **Rollback from the dashboard** puts the one kept previous release back, with the same self-check,
  after your password. It can be used once; the release rolled back is kept until the next switch but is
  not offered again. Server-owned files written since the install (uploads, certificate checks, logs and
  so on) come back with it, or are set aside in `_upgrade/kept-server-files/`, never deleted.
- **The escape hatch.** Each install writes a page with a random name (`recover-<32 characters>.php`)
  into the new dashboard folder. Posting the one-time code on it puts the previous release back, using a
  copy of the switching code kept outside the release, so it works even when the new code is broken. It
  lasts one hour, stops after five wrong codes or one use, removes itself, accepts the code only by form,
  and does not touch the database.
- **By hand.** If neither works, the same folder renames can be done by SFTP:
  [DEPLOYMENT.md, "Going back by hand"](DEPLOYMENT.md#going-back-by-hand).
- **After the GitHub upload route**, nothing here applies; use the old rollback in DEPLOYMENT.md,
  "Rollback Procedure".

## 🧪 What was tested, and what was not

**Tested by automated tests** (per the reviews on #384; the numbers below are the ones reported there on
2026-12-14, not rerun for this page): the version rules, signature checks with test keys made for the
test, the release scripts, the manifest and path checks, unpacking harmful zips made at test time, the
download and unpack code against fake fetchers, the swap, reversal and recovery on temporary folders with
failures forced, and the Updates screen's rules and log. The database tests ran on MySQL 8.4 and MariaDB
11.4 with PHP 8.4. The workflow file has static checks. Tests that need `zip` **skip** in the local test
images, which were built without it; the test Dockerfile now adds it, but the old images must be rebuilt
(needs the owner's approval).

**Not tested** (say so in any release note):

- the **release workflow on real GitHub** (it has been rehearsed only with a stand-in), and the real
  `release` environment and its approval;
- the **real downloader** fetching from GitHub, GitHub's certificates and the shared API limit;
- **DreamHost**: renaming web folders while the web server serves them, opcache behaviour and whether
  `opcache_reset` is allowed, PHP time limits, the process watcher, disk quota, whether `sodium` and `zip` exist
  in the host's PHP, file permissions PHP creates, e-mail delivery, the swap under real traffic;
- PHP 8.5 and 8.6 database runs of the update tests;
- the **Updates screen in a browser**, at every screen size, by keyboard and with a screen reader;
- the upload reading `.update-mode` over real SFTP (the script's refusal logic is tested, not a real upload).

## ⚠️ Known limits

**From the reviews on #384** (each is open on the tracker unless it says otherwise):

- **Key list reader.** The workflow reads `update_keys.php` as text and can disagree with PHP if that file
  gets extra code (a second `return`, a `${` string) or double-quoted strings with a backslash. Keep the file
  to the plain list.
- **Stale or false list entries.** A deleted release tag still in the published list, a revoked or expired
  key in a channel's newest release, and a stolen key are all cleared only by deleting the `update-index`
  release and ticking "start_channel_list".
- **Daily check.** Claiming a check is not one locked step, so two requests can both check. A stale genuine
  list answers "none" with no clearer message. The list route can offer a release that cannot be installed
  (the API route marks it invalid). It is not run on a server that cannot send a page early.
- **Unpacking.** No file-identity check between looking at a file and opening it; a compile-time PHP error
  is not caught by the syntax check; a `.htaccess` inside a carried server folder under a public web folder is
  not carried.
- **Swap and recovery.** Five pages that use `test_gate_standalone.php` (the API manual pages and three
  landing pages) and `404.php` do not load the recovery guard. The escape hatch does not re-measure server
  files, so items first appearing after the install are not carried back. The switch refuses on any
  maintenance hold, stricter than the site's own 30-minute limit, and also refuses if the site is already
  closed for another reason. Only **one** previous release is kept. A journal in state "switched" whose last
  step keeps failing answers 503 for ever. A swap set aside by recovery is cleared by deleting its
  `switch-damaged-*.json`, which the screen offers a button for (after ticking that the folders were checked).
- **Updates screen.** No record in `tblUpgradeRuns` for an install or rollback; no "last successful check"
  time or warning after days of failed checks; **Prepare** is offered on copies that cannot install; times are
  in UTC only; no second factor; `frame-ancestors` is `none` on that page; the after-page e-mail does not
  release the session; an unwritable `_auth_keys/` blocks every action, including **Roll back**; Prepare's
  messages are English only.

**Public repository, for now (D-153, D-154; issue #427).** The repository is public, so copies download
without a password. The owner will make it private later, and **before that** these must be settled:

1. Copies download releases and the channel list from GitHub. A private repository needs a token or another
   route. **The token is not built**: the code has one place for the request headers
   (`g2ml_updateRequestHeaders()` in `update_sources.php`) where a token could be added, and the repository
   name `MWBMPartners/Go2My.Link` is fixed in that file. Until this is done, **do not make the repository
   private** while copies depend on the install button.
2. The `release` environment's required reviewer may not be available on a private repository on the
   current plan. Check, and decide a replacement before the switch, or the key is unprotected.
3. Free security scans and Actions minutes change ([SECURITY_AUTOMATION.md](SECURITY_AUTOMATION.md)).
4. Private vulnerability reporting and `.github/SECURITY.md` (#419).
5. Re-check the secret-scan history, since public copies may already exist.

## 🗺️ Where the code is

| Job | File |
|---|---|
| Version and build, channels, "may this be offered" | `web/_functions/version.php` |
| Trusted keys (public halves only) | `web/_functions/update_keys.php` |
| Signature and manifest checks | `web/_functions/update_verify.php` |
| Where updates come from, the daily check | `web/_functions/update_sources.php` |
| Download, safe unpacking, self-test | `web/_functions/update_stage.php` |
| The swap, reversal, rollback, escape hatch | `web/_functions/update_switch.php`, `update_switch_core.php` |
| The Updates screen, route marker, log, e-mails | `web/_functions/update_admin.php`; page in `web/Go2My.Link/_admin/public_html/pages/staff/updates/`; e-mail `web/_includes/email_templates/update_event.php`; words in seed `131` |
| Release scripts (run on a computer or runner, never on the host) | `scripts/release-keygen.php`, `release-build.php`, `release-sign.php`, `release-workflow.php`, `build-release.sh` |
| The release workflow | `.github/workflows/release.yml` |
| Paths never uploaded and never put in a release | `web/_functions/protected_paths.txt` |
| The upload's refusal for `install-button` copies | `scripts/sftp-deploy.sh` |
