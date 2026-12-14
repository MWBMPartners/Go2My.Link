# 🔐 Security automation: what runs by itself, and what only you can switch on

Written 2026-12-14 for owner decisions **D-142** (free tools only, the repository stays private) and **D-143**
(Dependabot update pull requests merge themselves on all four branches once every check has passed). The
checks on every pull request are described in [CI_CHECKS.md](CI_CHECKS.md).

> ⚠️ **None of this has run on GitHub yet.** It was tested on a Mac only (see "What was tested" at the end). It
> also does nothing until its files reach each branch by pull request (see "When it starts working").

## ✅ What is automatic

| What | What it does | Where |
|---|---|---|
| Dependabot version updates | Every Monday, one pull request per branch (`main`, `alpha`, `beta`, `release-candidate`) that moves the GitHub Actions the workflows use to their newest release. A new release is only offered once it is **7 days old** (the "cooldown"), so a release that turns out to be malicious is usually withdrawn before it reaches us. | `.github/dependabot.yml` |
| Dependabot security updates | When an action the workflows use has a known security fault, Dependabot opens a pull request at once (no 7-day wait). GitHub only ever opens these against `main`. | Repository setting (on) |
| Dependabot alerts | GitHub lists known faults in the actions the workflows use, on the **Security** tab. | Repository setting (on) |
| Merging themselves (D-143) | A Dependabot pull request into any of the four branches merges itself once **all** its checks have run and passed. See "How the merge decides" below. | `.github/workflows/dependabot-auto-merge.yml` and `scripts/ci-dependabot-merge.php` |
| Copying security fixes to the other branches | When a Dependabot **security** update (or a pull request a person labelled `security`) is merged into `main`, a pull request with the same change is opened on `alpha`, `beta` and `release-candidate`. Routine weekly updates are not copied: Dependabot already sends those to every branch. If a branch already has the change, it says so and does nothing. If the change does not fit, it opens an issue instead. | `.github/workflows/backport-dependencies.yml` |
| Weekly security scan (D-142) | Every Monday morning, all four branches are checked as they are at that moment: a **secret search** (gitleaks, over that branch's history), a **code security scan** (Semgrep, over that branch's `web/` folder) and the **copied libraries** (the list compared with the files, then each version sent to the public OSV database). Any failure fails the run (GitHub e-mails you about a failed scheduled run) and opens, or adds to, one issue called "Weekly security scan found problems". A later clean run closes it. | `.github/workflows/security-scan.yml` |
| Checks on every pull request | Tests, PHP checks, the secret scan, the library checks and the others. | `ci.yml`, `standards.yml`, `quality.yml`, `lint.yml`; see [CI_CHECKS.md](CI_CHECKS.md) |

### How the merge decides

The merge workflow starts each time one of the four pull request workflows (CI, Standards, Quality, Lint
Workflows) finishes. It merges only when **every one** of these is true, and it writes the reasons in the run's
summary when it does not:

1. The pull request is open, not a draft, opened by Dependabot itself, from a `dependabot/github_actions/...`
   branch of this repository, into `main`, `alpha`, `beta` or `release-candidate`.
2. Every commit in it was written by Dependabot and signed by GitHub. If a person adds a commit, it waits for a
   person.
3. It only changes workflow files, and in them only the `uses:` lines that name an action by its full commit
   fingerprint (SHA).
4. All four workflows ran on its newest commit, have finished and passed. **"No checks" never counts as a
   pass.**
5. These checks each ran and passed: `Frontend (ubuntu-latest)`, `Backend (ubuntu-latest)`,
   `Tests (Integration) (ubuntu-latest)`, `Backend (PHP 8.5)`, `Tests (Integration, PHP 8.5)`, `Secret scan`,
   `Changelog updated`, `actionlint`, `Copied libraries listed`. Every other check has finished, and anything
   not made by GitHub Actions passed.

Checks marked "warning only" may show red without stopping the merge, the same as for a person merging.
GitHub is told to merge only the exact commit that was checked, so a commit arriving at the last moment stops
it. The pull request's own code is never run by the merge workflow.

## 🚦 When it starts working

GitHub reads `dependabot.yml`, the merge workflow's trigger and the weekly schedule **only from `main`**. So:

- **Nothing changes until these files are on `main`.**
- A Dependabot pull request on a branch merges itself only once that branch has **all four** pull request
  workflows and the checks above (they come with this working branch). Today `main`, `alpha`, `beta` and
  `release-candidate` have only `ci.yml` (an older one) and, on three of them, `lint.yml`, so **nothing would
  merge itself yet**. That is the safe direction: the pull requests wait for a person, as now.
- The weekly scan reports a branch that does not yet have `.github/lint/copied-libraries.json` as a failure, with
  a sentence saying why. That keeps appearing until the files reach that branch.

## 👤 Steps only you can do in GitHub

Do them in this order. Each says what, where, why and how to check it worked.

### Step 1: make one token for the robots

**Why.** Every Dependabot pull request here changes workflow files. GitHub may refuse to let a workflow's own
built-in token merge or push such a change, and changes made with that token do not start other workflows (so
copied fixes would arrive without their checks running). A token you create does not have those limits.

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
4. **Grouped security updates:** leave **off**. The copying workflow tells a security update from a routine one
   because security updates arrive one at a time.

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

## 💷 Paid, and therefore not used (D-142)

The repository is private, so GitHub charges extra for these. Prices: **check GitHub's pricing page**
(<https://github.com/pricing> and <https://github.com/security/plans>); none are quoted here because they
change.

| Paid feature | What it would add | What is used instead |
|---|---|---|
| **GitHub Secret Protection** (secret scanning, push protection) | Spots secrets on every push and can stop a push that contains one. | gitleaks on every pull request and push (`standards.yml`) and weekly on each branch. It cannot stop a push; it reports afterwards. |
| **GitHub Code Security** (CodeQL code scanning, Copilot Autofix, dependency review) | Code scanning results on the Security tab. **CodeQL does not read PHP**, so most of this project would not be scanned anyway; it reads JavaScript and the workflow files. | Semgrep (free) on every pull request (warning only, `quality.yml`) and weekly on each branch. |
| Private vulnerability reporting | GitHub says it is not available for this private repository (checked 2026-12-14: the setting is not found). | Nothing yet. **`.github/SECURITY.md` still tells people to use it**; see "Known findings". |

Actions minutes: on a private repository each run uses the organisation's monthly allowance of minutes; above it,
minutes are charged. Check the allowance on GitHub's pricing page and under the organisation's **Settings →
Billing**. The merge workflow uses about a minute per decision (up to four per Dependabot pull request); the
weekly scan about 30–60 minutes in total each week. These figures are estimates; nothing has run.

## ⚠️ Limits

- **Nothing is checked on a branch until the files reach it.** See "When it starts working".
- **Dependabot only looks at GitHub Actions.** The libraries copied into `web/` have no package list, so
  Dependabot never sees them; the OSV check covers them, and only as well as `.github/lint/copied-libraries.json`
  describes them (libraries inside the Swagger UI and Redoc bundles are listed only in part).
- **Dependabot alerts and security updates only look at `main`.** The other branches are covered by the weekly
  version updates, the copying workflow and the weekly scan.
- **Scheduled workflows run only from `main`**, and GitHub may switch off a schedule in a repository with no
  activity for 60 days.
- gitleaks recognises known shapes and random-looking text; a short or ordinary-looking password can get past
  it. Semgrep's rule sets are fetched from semgrep.dev when it runs, so results can change without any change
  here.
- The merge workflow trusts GitHub's own record of who wrote and signed each commit.
- **Uploads (once `SFTP_ENABLED` is `true`).** A merge made with `AUTOMERGE_TOKEN` counts as a push, so a
  Dependabot update that changes `sftp-deploy.yml` on `main`, `alpha` or `beta` starts that file's upload run,
  which re-uploads the same `web/` files (on `main`, to the live site). A merge made with the workflow's own token
  starts nothing. Upload is off today. Before switching it on, decide whether that is acceptable; if not, the
  next session can stop the upload when only workflow files changed.
- If you add another kind of dependency to `dependabot.yml` later (for example npm), its pull requests will
  **not** merge themselves: rule 3 only allows workflow files. Change `scripts/ci-dependabot-merge-lib.php`
  (and its tests) if that is wanted.

## 🔎 Known findings (2026-12-14)

- **gitleaks finds 8 things on this working branch** (all "generic-api-key", in test files,
  `scripts/test-two-server.sh` and `web/_sql/steps.json`, added 2026-11-30 to 2026-12-09). They may be made-up
  test values, but nobody has checked. Until each is checked (and, if made-up, allowed in `.gitleaks.toml`, or
  if real, changed at its source), the `Secret scan` check fails on **every** pull request (it reads every
  branch's history), so **no Dependabot pull request will merge itself**, and the weekly scan will report them.
- `.github/SECURITY.md` offers GitHub's private vulnerability reporting, which this private repository does not
  have.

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
workflows yet, or a person added a commit. Merging by hand is always allowed.

## 🧪 What was tested (2026-12-14, on the owner's Mac)

| Tried | Result |
|---|---|
| Unit tests, `php tests/run.php` (PHP 8.6) | All pass, including the new `tests/unit/ci_dependabot_merge_test.php`: the merge rules with a made-up pull request and 38 unsafe variations, the script's exit codes, and the workflow files' rules, each broken in memory to prove it is noticed. |
| The merge rules on a real, already merged Dependabot pull request (#386, into `alpha`), read with read-only `gh api` calls | Refused, for the right reasons: not open, and Standards, Quality and five checks never ran there. Its commit and file passed rules 2 and 3, so GitHub's real answers have the shape the rules expect. |
| actionlint 1.7.12 on all workflows | Passes at the severity `lint.yml` uses; the two new workflows pass at every severity. |
| The "already has this change" test in the copying workflow | Tried in a throwaway git repository: an empty copy is recognised; a real conflict is not mistaken for it. |
| Anything on GitHub | **NOT RUN.** In particular: whether the merge works with each token, whether Dependabot accepts the cooldown setting for GitHub Actions (GitHub's documentation says it does), and the weekly scan. |
