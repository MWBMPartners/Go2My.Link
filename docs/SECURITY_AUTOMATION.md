# 🔐 Security automation: what runs by itself, and what only you can switch on

Written 2026-12-14 for owner decisions **D-142** (free tools are the lasting cover; its "stays private" part was replaced on 2026-12-15 by **D-153**: the repository is public),
**D-143** (Dependabot update pull requests merge themselves on all four branches once every check has passed),
**D-145** (GitHub's paid security features on a 30-day trial) and **D-146** (one update pull request per branch).
The checks on every pull request are described in [CI_CHECKS.md](CI_CHECKS.md).

> ⚠️ **None of this has run on GitHub yet.** It was tested on a Mac only (see "What was tested" at the end). It
> also does nothing until its files reach each branch by pull request (see "When it starts working").

## ✅ What is automatic

| What | What it does | Where |
|---|---|---|
| Dependabot version updates | Every Monday, **one** pull request per branch (`main`, `alpha`, `beta`, `release-candidate`) that moves all the GitHub Actions the workflows use to their newest release. A new release is only offered once it is **7 days old** (the "cooldown"), so a release that turns out to be malicious is usually withdrawn before it reaches us. | `.github/dependabot.yml` |
| Dependabot security updates | When an action the workflows use has a known security fault, Dependabot opens a pull request at once (no 7-day wait), with **all** such fixes in one pull request. GitHub only ever opens these against `main`. | Repository setting (on) and `.github/dependabot.yml` |
| Dependabot alerts | GitHub lists known faults in the actions the workflows use, on the **Security** tab. | Repository setting (on) |
| Merging themselves (D-143) | A Dependabot pull request into any of the four branches merges itself once **all** its checks have run and passed. See "How the merge decides" below. | `.github/workflows/dependabot-auto-merge.yml` and `scripts/ci-dependabot-merge.php` |
| Copying security fixes to the other branches | When a Dependabot **security** update (or a pull request a person labelled `security`) is merged into `main`, the same change is copied to `alpha`, `beta` and `release-candidate`, into **one** backport pull request per branch (a later fix is added to the one already open). Routine weekly updates are not copied: Dependabot already sends those to every branch. If a branch already has the change, it says so and does nothing. If the change does not fit, it opens an issue instead. | `.github/workflows/backport-dependencies.yml` |
| Weekly security scan (D-142) | Every Monday morning, all four branches are checked as they are at that moment: a **secret search** (gitleaks, over that branch's history), a **code security scan** (Semgrep, over that branch's `web/` folder) and the **copied libraries** (the list compared with the files, then each version sent to the public OSV database). Any failure fails the run (GitHub e-mails you about a failed scheduled run) and opens, or adds to, one issue called "Weekly security scan found problems". A later clean run closes it. | `.github/workflows/security-scan.yml` |
| Checks on every pull request | Tests, PHP checks, the secret scan, the library checks and the others. | `ci.yml`, `standards.yml`, `quality.yml`, `lint.yml`; see [CI_CHECKS.md](CI_CHECKS.md) |

The free tools above are the **lasting** cover. The paid GitHub features are on only for a trial; see "GitHub's
paid features: on for a 30-day trial".

### How the merge decides

The merge workflow starts each time a workflow that can run on a Dependabot commit finishes. It merges only when
**every one** of these is true, and it writes the reasons in the run's summary when it does not:

1. The pull request is open, not a draft, opened by Dependabot itself, from a `dependabot/github_actions/...`
   branch of this repository, into `main`, `alpha`, `beta` or `release-candidate`.
2. Every commit in it was written by Dependabot and signed by GitHub. If a person adds a commit, it waits for a
   person.
3. It only changes workflow files, and in them only the `uses:` lines that name an action by its full commit
   fingerprint (SHA).
4. CI, Standards, Quality and Lint Workflows ran on its newest commit as a pull request and passed, and
   **every** other run on that commit (for example the run started by Dependabot's push, or CodeQL while it is
   on) has finished and passed. **"No checks" never counts as a pass.**
5. These checks each ran and every copy of them passed: `Frontend (ubuntu-latest)`, `Backend (ubuntu-latest)`,
   `Tests (Integration) (ubuntu-latest)`, `Backend (PHP 8.5)`, `Tests (Integration, PHP 8.5)`, `Secret scan`,
   `Changelog updated`, `actionlint`, `Copied libraries listed`. Every other check has finished, and anything
   not made by GitHub Actions (CodeQL's summary, for example) passed.
6. It already contains the newest commit of its branch. So when two update pull requests are open for one
   branch, the second can only merge after Dependabot has brought it up to date and its checks have run again.
   Merges into one branch happen one at a time, and each checks this rule **again** just before merging,
   because another pull request may have merged in the meantime. (Nothing else enforces it: no branch
   protection here requires pull requests to be up to date.)

When being behind its branch is the **only** reason not to merge, the workflow asks Dependabot to bring the pull
request up to date by commenting `@dependabot rebase` on it, **once** for each commit, using `AUTOMERGE_TOKEN`
(Dependabot may ignore a request written by the workflow's own token). Dependabot does not always do this by
itself. The updated pull request gets fresh checks and a fresh decision. If the workflow cannot ask (no
`AUTOMERGE_TOKEN`, or GitHub refused the comment), it opens, or adds to, the issue **"Dependabot update pull
request needs bringing up to date"**, which says what to do.

If the only obstacle is something still running, it asks again every minute for up to 20 minutes. A job
set to carry on after an error (`continue-on-error`; today the PHP 8.6 jobs and, on pull requests into `main`,
"Commit messages") may show red without stopping the merge, the same as for a person merging. GitHub is told
to merge only the exact commit that was checked, so a commit arriving at the last moment stops it. The pull
request's own code is never run by the merge workflow.

### One update pull request per branch (D-146), and what GitHub cannot combine

Dependabot puts all version updates for a branch into one pull request, and all security updates into one.
GitHub cannot do better than this:

- **Version updates and security updates never share a pull request.** On `main` there can be one of each at
  the same time. The merge workflow then merges one, and asks Dependabot to bring the other up to date (rule 6).
- **Security updates only ever go to `main`.** Their copies to the other branches arrive as one backport pull
  request per branch, which is separate from that branch's Dependabot pull request (GitHub has no way to add our
  copy to Dependabot's pull request).
- **A second kind of dependency** (npm, Composer...) would need `multi-ecosystem-groups` in `dependabot.yml` to
  share the branch's pull request. GitHub documents that for version updates; whether it also joins security
  updates of different kinds was not checked.

## 🚦 When it starts working

GitHub reads `dependabot.yml`, the merge workflow's trigger and the weekly schedule **only from `main`**. So:

- **Nothing changes until these files are on `main`.**
- A Dependabot pull request on a branch merges itself only once that branch has **all four** pull request
  workflows and the checks above (they come with this working branch). Today `main`, `alpha`, `beta` and
  `release-candidate` have only `ci.yml` (an older one) and, on three of them, `lint.yml`, so **nothing would
  merge itself yet**. That is the safe direction: the pull requests wait for a person, as now.
- The weekly scan reports a branch that does not yet have `.github/lint/copied-libraries.json` as a failure, with
  a sentence saying why. That keeps appearing until the files reach that branch.

## 💷 GitHub's paid features: on for a 30-day trial (D-145)

From about **2026-12-14**, these are switched on as a **free 30-day trial**: **GitHub Code Security**,
**secret scanning** with **push protection**, **non-provider patterns** and **validity checks**, and **CodeQL
default setup** (for GitHub Actions workflows and JavaScript/TypeScript, with the extended queries). Default setup
is replaced by our own workflow, `.github/workflows/codeql.yml` (D-167): **switch default setup off** (step 1
below), or GitHub refuses the workflow's results. CodeQL itself is free while the repository is public; the
workflow skips itself on a private repository. The exact
end date is on the organisation's **Settings → Billing and licensing** page; put a reminder in your calendar a
week before it.

**Before the trial ends, decide for each one: keep it and pay, or switch it off**, so that nothing is billed
unexpectedly. Prices: **check GitHub's pricing page** (<https://github.com/pricing> and
<https://github.com/security/plans>). The menu names below are as GitHub described them in December 2026 and were
not clicked through for this guide.

1. **CodeQL:** repository → **Settings** → **Advanced Security** (on some accounts **Code security**) → **Code
   scanning** → **CodeQL analysis** → the **…** button → **Disable CodeQL**.
2. **Secret scanning, push protection, non-provider patterns, validity checks:** same page → switch off
   **Secret Protection** (this covers all four). If they appear as separate switches, switch each off.
3. **Code Security:** same page → switch off **Code Security**.
4. **Check:** the organisation's **Settings → Billing and licensing** shows no paid security licences in use
   for this repository; the repository's **Security** tab no longer offers secret scanning. While the
   repository is public, code scanning stays there: it shows the results of `codeql.yml`, which is free.

What each adds while it is on, and what covers the same ground once it is off:

| Paid feature | What it adds | Lasting free cover |
|---|---|---|
| Secret scanning and push protection | Spots secrets on every push and can **stop** a push that contains one. | gitleaks on every pull request and push (`standards.yml`) and weekly on each branch. It cannot stop a push; it reports afterwards. |
| CodeQL (`codeql.yml`) | Code scanning of the workflow files and the JavaScript, shown on the Security tab and as checks on pull requests. **CodeQL does not read PHP.** | Semgrep (reads PHP and JavaScript) on every push and pull request (a finding fails the run, `quality.yml`) and weekly on each branch; actionlint for the workflow files. |
| Code Security (other parts, such as dependency review) | Not used by any workflow here. | Dependabot alerts and security updates (free). |

**Nothing added here depends on the paid features.** `codeql.yml` is skipped on a private repository, and there
is no dependency review step. While the repository is public, CodeQL's checks on a Dependabot pull request must
finish and pass like any other (rules 4 and 5). On a private repository the scan's check still appears, marked
"skipped", and the merge rules accept that, so nothing fails because of it.

Private vulnerability reporting is a separate, free feature. On 2026-12-15 GitHub showed it as switched on for
this public repository (D-153). `.github/SECURITY.md` still points people at the contact page; see #419 about
pointing it at private reporting instead.

**Actions minutes:** on a public repository standard runs cost nothing; if it were private, each run would use the
organisation's monthly allowance and above it minutes are charged (check GitHub's pricing page and the organisation's **Settings → Billing and licensing**). The
merge workflow uses about a minute per decision, up to 20 when it waits; the weekly scan about 30–60 minutes in
total each week. These figures are estimates; nothing has run.

## 👤 Steps only you can do in GitHub

Do them in this order. Each says what, where, why and how to check it worked.

### Step 1: make one token for the robots (needed in practice)

**Why.** Every Dependabot pull request here changes workflow files. GitHub normally refuses to let a workflow's
own built-in token merge or push such a change, and changes made with that token do not start other workflows
(so copied fixes would arrive without their checks running). A token you create does not have those limits.
Without it, nothing will merge itself or be copied.

1. On github.com, click your picture (top right) → **Settings**.
2. Left menu, at the bottom: **Developer settings** → **Personal access tokens** → **Fine-grained tokens** →
   **Generate new token**.
3. **Token name:** `Go2My.Link robots`. **Resource owner:** `MWBMPartners`. **Expiration:** the longest your
   organisation allows; put a reminder in your calendar a week before it ends.
4. **Repository access:** **Only select repositories** → `MWBMPartners/Go2My.Link`.
5. **Permissions** → **Repository permissions**, set each of these to **Read and write**: **Contents**,
   **Pull requests**, **Issues**, **Workflows**. (Metadata: read is added by itself.) Leave everything else as
   "No access".
6. Click **Generate token** and copy it. You will not see it again.
7. If the organisation asks for approval of tokens: open the organisation's **Settings** → **Personal access
   tokens** → **Pending requests**, and approve it.

**Check:** the token is listed under Fine-grained tokens with status "Active" (not "Pending").

### Step 2: save the token as two repository secrets

1. Open the repository → **Settings** → (left) **Secrets and variables** → **Actions** → **New repository
   secret**.
2. **Name:** `AUTOMERGE_TOKEN`, **Secret:** paste the token, **Add secret**.
3. **New repository secret** again: **Name:** `BACKPORT_TOKEN`, same token, **Add secret**.
4. **Do not** add it under **Secrets and variables → Dependabot**. Those secrets are given to the checks that run
   on Dependabot's own pull requests, which run the newly offered action code; the token must not be reachable
   there.

**Check:** the Actions secrets list shows both names. After the next Dependabot pull request has merged itself,
open **Actions → Dependabot auto-merge**, the run, the **Merge** job: it says "Merged pull request #…".

**Without these secrets:** the merge is tried with the workflow's own token. If GitHub refuses, the run fails
with a plain message and nothing is merged. Copied security fixes are then not pushed either (the run fails and
says so).

### Step 3: leave "Allow auto-merge" off

Nothing to do. Settings → General → Pull Requests → **Allow auto-merge** is the button-based feature; this
workflow merges directly after its own checks, so it does not need it. It is off today.

### Step 4: make sure you hear about failures

**Why.** The weekly scan tells you by failing its run and by an issue.

1. Repository page → **Watch** (top right) → **Custom** → tick **Issues** → **Apply**.
2. Your picture → **Settings** → **Notifications** → **System** → **Actions**: tick e-mail (or web), and
   **Only notify for failed workflows**.

**Check:** after the first weekly run (Monday), you receive either nothing (all clean) or an e-mail about a
failed run and an issue labelled `security`.

### Step 5: run the weekly scan once by hand

Only after `security-scan.yml` is on `main`.

1. **Actions** → (left) **Weekly security scan** → **Run workflow** → branch `main` → **Run workflow**.
2. Wait for it to finish (about 10 minutes).

**Check:** 12 checks (3 checks × 4 branches) and a **Report** job. Read any failure's log. Today some failures
are expected: see "Known findings" below.

### Step 6: Dependabot settings

Repository → **Settings** → **Advanced Security** (called **Code security** on some accounts).

1. **Dependency graph:** Enabled.
2. **Dependabot alerts:** Enabled (it is).
3. **Dependabot security updates:** Enabled (it is).
4. **Grouped security updates:** either setting works. `dependabot.yml` already puts all security updates for
   `main` into one pull request (the group `security-action-fixes`). That group only works because the `main`
   entry in `dependabot.yml` has **no** `target-branch` line: GitHub ignores an entry's settings for security
   updates once it names a target branch, so never add `target-branch: "main"` there (a unit test stops it). The
   copying workflow recognises a security update by its branch name not containing the routine group's name,
   which is true either way.

**Check:** **Insights → Dependency graph → Dependabot** lists the four update entries from `dependabot.yml`,
after the file is on `main`.

### Step 7: workflow permissions, read-only by default (after the files reach all four branches)

**Why.** Today a workflow that does not say what it needs gets write access to the code. Every workflow on this
working branch says what it needs, but on `beta` `php-lint.yml`, `release.yml` and `sftp-deploy.yml` do not, and
`release.yml` needs to write. So change this **only after** the current workflows are on all four branches.

1. Repository → **Settings** → **Actions** → **General** → **Workflow permissions**.
2. Choose **Read repository contents and packages permissions**.
3. Keep **Allow GitHub Actions to create and approve pull requests** ticked (the copying workflow opens pull
   requests).
4. **Save**.

**Check:** the next CI run on a pull request passes, and **Actions → Create Release** still works when you next
use it.

### Step 8: branch protection is not needed for this

Nothing to do. `main` is already protected by the ruleset "Protect main branch" (pull request needed, and
`Frontend (ubuntu-latest)` and `Backend (ubuntu-latest)` must pass); the merge workflow checks everything above
by itself on all four branches. Two things to know:

- The ruleset lets administrators skip its rules. If the token in Step 1 is yours (an administrator), its merges
  could skip them, so the workflow's own checks are what protect `main`. That is why they are strict.
- The ruleset has "extra approval for unattributed changes" switched on. What GitHub counts as unattributed was
  not checked. If a merge into `main` is refused with a message about approval, nothing is merged; tell the
  next session, so it can be looked at.

Adding the required checks listed in [CI_CHECKS.md](CI_CHECKS.md) ("Owner" item 1) is still a good idea for
people's pull requests; it does not change the merge workflow.

## ⚠️ Limits

- **Nothing is checked on a branch until the files reach it.** See "When it starts working".
- **Dependabot only looks at GitHub Actions.** The libraries copied into `web/` have no package list, so
  Dependabot never sees them; the OSV check covers them, and only as well as `.github/lint/copied-libraries.json`
  describes them (those inside the Swagger UI bundle are listed from the build itself, see below; those inside the Redoc 3.4.2 bundle were looked for one by one, with the versions Redoc's own
  release locks, so a very small helper could be missing).
- **Dependabot alerts and security updates only look at `main`.** The other branches are covered by the weekly
  version updates, the copying workflow and the weekly scan.
- **Scheduled workflows run only from `main`**, and GitHub may switch off a schedule in a repository with no
  activity for 60 days.
- gitleaks recognises known shapes and random-looking text; a short or ordinary-looking password can get past
  it. Semgrep's rule sets are fetched from semgrep.dev when it runs, so results can change without any change
  here.
- The merge workflow trusts GitHub's own record of who wrote and signed each commit. Somebody who can already
  push to the repository could imitate a Dependabot commit, but such a person can merge by hand anyway.
- A pull request that is behind its branch is not merged (rule 6). The workflow asks Dependabot once per
  commit to bring it up to date. If Dependabot does not answer that request, nothing asks again until the pull
  request changes; it then stays open until somebody comments `@dependabot rebase` or merges it by hand.
- **Uploads (once `SFTP_ENABLED` is `true`).** A merge made with `AUTOMERGE_TOKEN` counts as a push, so a
  Dependabot update that changes `sftp-deploy.yml` on `main`, `alpha` or `beta` starts that file's upload run,
  which re-uploads the same `web/` files (on `main`, to the live site). Upload is off today. **The owner decided
  on 2026-12-14 that such updates merge themselves like any other (D-147)**, so this re-upload of unchanged
  files is expected and accepted.
- If you add another kind of dependency to `dependabot.yml` later, its pull requests will **not** merge
  themselves: rule 3 only allows workflow files. Change `scripts/ci-dependabot-merge-lib.php` (and its tests) if
  that is wanted.

## 🧱 The one file we build ourselves: Swagger UI

`web/Go2My.Link/public_html/api/docs/swagger/vendor/swagger-ui-bundle.js` is built from the locked packages in
`scripts/swagger-ui-build/` (decision D-162), because the official file carries a DOMPurify with known faults. The same build also forces a
fixed `js-yaml` (4.3.3, for GHSA-2xrw-5p2q-h55j), through `overrides` in `package.json`.
**Nobody rebuilds it for us.** Dependabot is set up to offer new versions for GitHub Actions only, but GitHub's
security updates can still propose a change to this folder's lock file once it reaches `main` (#445). Such a change does
nothing until the file is rebuilt with `build.sh`. The weekly scan of `.github/lint/copied-libraries.json` reports
faults in what is actually shipped.

To update it:

1. Change the version in `scripts/swagger-ui-build/package.json`, run `npm install --package-lock-only --ignore-scripts`
   there, then `npm audit`.
2. Run `sh scripts/swagger-ui-build/build.sh` (the same lock file always gives the same bytes).
3. Update `.github/lint/copied-libraries.json` (versions and SHA-256 fingerprints) and `THIRD-PARTY-NOTICES.md`
   from the headings in `swagger-ui-bundle.js.LICENSES.txt`, and check each licence is on B14's list.
4. Change the `?v=` on the script line in `api/docs/swagger/index.php` (browsers keep the file for a year).
5. Try the console in a browser: endpoints open, **Authorize**, and **Try it out** with a GET and a POST.

Two packages have licences that are not on B14's list. `minimatch` (BlueOak-1.0.0) is left out and replaced by a
small stand-in of ours, as nothing on the page calls it. `tslib` (0BSD) is not pulled in as a package, but a few of its
small helper functions are written inside `autolinker`'s own ready-made file, so they are in our file. 0BSD asks for no
credit; accepting it formally is waiting on the owner (#445). Check both again after an update.

## 🔎 Known findings (2026-12-14)

- What gitleaks found on the working branch (all "generic-api-key") was checked on 2026-12-14 and 2027-01-02:
  made-up test values and names (of wording entries, a constant and a function). They are allowed in
  `.gitleaks.toml`, and with that file gitleaks finds nothing. A branch that does not yet have the newest
  entries will still report them.
- A backport pull request opened with `BACKPORT_TOKEN` is opened in the token owner's name. The
  `Changelog updated` check lets it through only when it is from this repository, is named the way the backport
  workflow names it, was committed by `github-actions[bot]` and only moves action pins. A backport that carries
  anything else, or that a person added a commit to, needs a changelog line like any other pull request.

## 🧯 When the weekly scan reports a problem

The issue lists each failed check with its branch and a link to its log.

- **Secret search (branch):** something that looks like a password, key or token is in that branch's history. If
  it is real: change it where it is used (a new password or key) first; removing it from the code does not make
  it safe. If it is made-up test data: add that exact value to `.gitleaks.toml`.
- **Code security scan (branch):** Semgrep found code that looks unsafe. Read the finding; fix it, or if it is
  wrong, note why in a tracker issue.
- **Copied libraries (branch):** either the list does not match the files (update the list), or a listed
  version has a known fault (update the library, then the list), or the list is not on that branch yet.

## 🙋 When a Dependabot pull request does not merge itself

Open **Actions → Dependabot auto-merge**, the newest run for it, then its summary: it lists every reason. The
usual ones: a check failed (fix it, or merge by hand after reading it), the branch does not have all four
workflows yet, a person added a commit, or it is behind its branch (the workflow then asks Dependabot to bring it
up to date, or opens an issue when it cannot). Merging by hand is always allowed.

## 🧪 What was tested (2026-12-14, on the owner's Mac)

| Tried | Result |
|---|---|
| Unit tests, `php tests/run.php` (PHP 8.6) | All pass, including the new `tests/unit/ci_dependabot_merge_test.php`: the merge rules with a made-up pull request and its unsafe variations, when to wait, the script's exit codes, and the workflow files' rules, each broken in memory to prove it is noticed. |
| The merge rules on a real, already merged Dependabot pull request (#386, into `alpha`), read with read-only `gh api` calls | Refused, for the right reasons: not open, Standards, Quality and five checks never ran there, and `alpha` has moved on since. Its commit and file passed rules 2 and 3, and its passed push run did not count against it, so GitHub's real answers have the shape the rules expect. |
| actionlint 1.7.12 on all workflows | Passes at the severity `lint.yml` uses; the new and changed workflows also pass with ShellCheck warnings switched on. |
| The "already has this change" test in the copying workflow | Tried in a throwaway git repository: an empty copy is recognised; a real conflict and a missing commit are not mistaken for it. |
| An independent review (a second Claude Opus session) | Found no way to merge an unsafe pull request. Its findings (stalls when another workflow finished last, push runs not counted, the "already there" test too loose, the report job on a cancelled run) were fixed. |
| Anything on GitHub | **NOT RUN.** In particular: whether the merge works with each token, whether Dependabot accepts the cooldown and the security-update group for GitHub Actions, whether GitHub starts the merge workflow when CodeQL finishes, and the weekly scan. |
