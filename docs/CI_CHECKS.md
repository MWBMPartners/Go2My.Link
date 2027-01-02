# ✅ Automatic checks (CI)

What the standing rules ask for (`.llm-rules/standards/B11-automated-checks.md`, with B4, B12 and
B14) and what this repository has (#341, owner decision D-054). Written 2026-11-30, last changed
2026-12-14. Dependabot, the automatic merging of its pull requests and the weekly security scan of all four
branches are described in [SECURITY_AUTOMATION.md](SECURITY_AUTOMATION.md) (D-142, D-143, D-145, D-146).

**Status words:** *present* = existed before and does the job; *partial* = does part of it;
*added now* = added by #341; *not added* = missing, with the reason. "Added 2026-12-01" marks the second round
(`quality.yml`). "Warning only" means a failure shows red but does not fail the run.

> ℹ️ The `standards.yml`, `quality.yml` and `lint.yml` checks run on GitHub. The checks that were
> warning only became blocking on 2027-01-02, after a clean run on `d80e6a0` (D-117). The release
> workflow (`release.yml`) has never run. The weekly scan (`security-scan.yml`) has run, but none
> of its first three runs passed. "What was tried" below records the earlier local trials and is
> not updated.

## 📋 The checks

| Required check | Status | Where, and what is missing or why |
|---|---|---|
| Tests | present | `ci.yml`: unit tests in "Backend" jobs, database tests in "Tests (Integration)" jobs. |
| At least 80% of changed code covered | added 2026-12-01, blocking | `quality.yml`, on pushes and pull requests. PHP's PCOV extension records which lines of `web/` the unit and database tests run; `scripts/ci-coverage.php` compares them with the lines the pull request adds or alters. PHP under `web/` only: not JavaScript, SQL or copied libraries. A changed file no test loads counts as not run (its code lines are estimated). A test web server's copy counts only where the file is identical. PHP 8.4 only. First clean run: 2424 of 2747 changed lines run (88.2%), with one unfinished recording file not read. Clean on GitHub at `d80e6a0`, so blocking since 2027-01-02 (D-117). |
| PHP lint and tests on 8.4, 8.5, 8.6 | present | `ci.yml`. 8.4 and 8.5 fail the run; 8.6 is warning only until promoted (#308). |
| Database tests on MySQL | present | `ci.yml`, `mysql:8`, on PHP 8.4, 8.5 and (warning only) 8.6. |
| Database tests on MariaDB | partial | `mariadb-import.yml`, MariaDB 11.4, PHP 8.4 only. It runs only when `web/`, `tests/` or that file change, so it must not be made a required check. |
| Upgrade gives the same database as a fresh install (W10, #383) | added 2026-12-14 | `tests/integration/same_result_upgrade_test.php`, part of the database tests above, so it runs on MySQL (`ci.yml`, `mysql:8`) and on MariaDB 11.4 (`mariadb-import.yml`) with no workflow change. It starts from the first installer's files (`tests/fixtures/older_install_9f58807/`). Run by hand on MySQL 8.4.13 and MariaDB 11.4.13; not yet run on GitHub. |
| Update and release code (#384) | added 2026-12-14, runs inside the unit and database tests above | Unit tests for the signature checks, release scripts, unpacking, swap, recovery and the Updates screen (`tests/unit/update_*_test.php`, `release_scripts_test.php`, `release_workflow_test.php`). **Those that need PHP's `zip` extension skip loudly when it is missing**: the local test images were built without it, so they must be rebuilt or the tests do not run there; `release.yml` installs `zip` (and `sodium`) in every job, so its own checks do run; the other workflows' runners were not checked for `zip`. Not run on real GitHub. |
| A release is checked before it is published (#384, U4) | added 2026-12-14, never run on GitHub | `release.yml`: PHP lint and unit tests on 8.4 and 8.5, then a "check everything as a copy of the site would" step that runs the site's own verify code against the public key in the repository; if it fails, nothing is published. The workflow file is also read by `lint.yml` (actionlint) and by `tests/unit/release_workflow_test.php`. |
| PHP static analysis | present | PHPStan in `ci.yml` (fails the run; 8.6 warning only). |
| House style: no shorthand and the comment rules (D-053, D-156, #341, #336) | added 2026-12-15, blocking, runs on GitHub | `quality.yml` job "House style (shorthand, headers and comments baseline)". PHP_CodeSniffer 3.13.6 (pinned by SHA-256) with `.github/lint/house-style.xml` reports `??`, `??=`, `match`, ternaries, ifs without braces, alternative syntax (`endif` and the like), `<?=` and short open tags in `web/`, `tests/` and `scripts/` (copied libraries, secrets and `vendor` folders left out). **Since #336 finished (2026-12-16) the allowed list `.github/lint/house-style-baseline.json` is empty, so the check allows no problems at all; do not add entries.** `scripts/ci-house-style.php` compares the count per file and kind with that list: it **fails if a count rises or a file not in the baseline has any**, and says how to lower the baseline when a count falls. `--write-baseline` refuses to write anything higher. Since #336 piece P0 it also counts three comment kinds per file: `Comments.FileHeader` (the first comment block must contain the word "Copyright"), `Comments.FunctionDocBlock` (every named function and method has a `/** */` block directly above it, with modifiers and attributes skipped, closures not checked) and `Comments.GroupComment` (D-156: every group of code lines between blank lines, inside a function body or at file level, has a comment on one of its lines or directly above it; one finding per group without one). **Group comment rules:** the doc block above a function counts as the comment for the first group of its body when nothing separates them (D-156 allows it). Not counted, because a comment there would say nothing: a group made only of `declare`, `namespace`, `use`, `require`, `require_once`, `include` or `include_once` lines; a lone `return ...;` directly before the closing brace of a function; and a line holding only closers such as `}` or `});`. In a page template, empty lines inside plain HTML count as blank lines, so each block of HTML and `<?php ... ?>` lines is its own group; members of a class (also an anonymous one) are not counted. A file may start with `<?php declare(strict_types=1);` before its header block. **Two guards stop the baseline rising:** `--write-baseline` refuses any rise, and the job also fails when any count in this branch's baseline is higher than in the same file on the target branch (`scripts/ci-house-style.php --compare-base=`; for a push the target is `alpha`, and a push is also compared with the commit before it; a target branch that does not exist fails the job, and only a file missing from a branch that does exist counts as first introduction and passes). **When the check's own rules change** (a sniff is added or reads code differently) the counts can legitimately rise without any new bad code. For that the baseline file carries a whole number `rulesVersion` (a missing one counts as 0; the first comment rules were 1, the template and exemption changes are 2) and a one-line `rulesNote` saying what changed. A rise is written only with `--write-baseline --new-rules-version=N --rules-note="..."` where N is higher than the version in the file; with an equal or lower N it is still refused. In the same way the target-branch comparison lets a rise pass only when this branch's `rulesVersion` is higher than the target's, and it prints that the rules changed. **A pull request into alpha that shows a changed `rulesVersion` needs the reviewer or owner to approve it:** the job prints a warning in the pull request, and also fails unless something else under `.github/lint/` (not the baseline file) changed in the same range, so the version cannot be bumped on its own. Read the `rulesNote`, check that the rules really changed, and look at the rise. With equal versions any rise fails. A rewrite keeps the existing note, version and rules note. `phpcs:disable` and `phpcs:ignore` comments are ignored by this check (`--ignore-annotations`), so they cannot hide a finding. A `require`, `include`, `use`, `namespace` or `declare` is exempt from the group-comment rule only when it begins a statement, and only up to its own semicolon (so `$x = require 'f.php';` is not exempt). The sniff tests in `tests/unit/ci_house_style_test.php` run PHP_CodeSniffer when `G2ML_PHPCS_PHAR` points at a phar (or `phpcs.phar` is in the repository root) and say NOT RUN otherwise. **#336 brought the list to empty; the baseline file and the script were kept, not deleted, so the rules cannot slip back (#336).** It does not judge line length or whether a comment is a real one; those stay with the reviewer (B11 allows). The old PSR-12 PHP_CodeSniffer steps and `phpcs.xml` were removed: PSR-12 contradicted the Allman braces. Comparison logic is unit tested (`tests/unit/ci_house_style_test.php`). |
| JavaScript linting | added now, blocking | `standards.yml`, ESLint with `.github/lint/eslint.config.mjs`. 14 files, no findings. Clean on GitHub at `d80e6a0`, so blocking since 2027-01-02 (D-117). `ci.yml` also checks that each script parses. |
| CSS validity | partial; changed 2026-12-15, blocking | `standards.yml` job "HTML and CSS validity" runs the W3C Nu checker in its CSS mode on the project's own `.css` files (9 found by the same file filter the Stylelint step uses). Stylelint now uses `stylelint-config-recommended` 14.0.1 (the "standard" set was dropped: on a trial run the plan counted 194 real problems under the recommended set: 130 empty comments, 41 order of specificity, 12 duplicate custom properties, 11 duplicate selectors). The rule-less "CSS lint (advisory)" step was removed from `ci.yml`. Messages about valid modern CSS the checker does not know yet may be hidden only in `.github/lint/vnu-filter.txt`, each with a reason (B03.2); the file starts empty. 9 files, no findings from Stylelint or the Nu checker. Clean on GitHub at `d80e6a0`, so blocking since 2027-01-02 (D-117). |
| HTML validity | partial; changed 2026-12-15, blocking | The W3C Nu checker (`vnu-jar` 26.12.12, installed with install scripts off, run with `java -jar ... --errors-only --filterfile .github/lint/vnu-filter.txt`) replaces html-validate everywhere. `standards.yml` checks the two plain `.html` files; `quality.yml` "Rendered pages" (through `scripts/ci-page-checks.sh`) checks the pages the site builds (public, signed-in and staff pages listed in `scripts/ci-rendered-pages.php`, first state only; not g2my.link or lnks.page; a redirecting page is reported and skipped). It uses the Java the runner image already has: no `setup-java` action is pinned in this repository, so none was added. Java is not installed on the owner's Mac, so it runs on GitHub only: no errors on the two plain files or on 41 built pages. Clean on GitHub at `d80e6a0`, so blocking since 2027-01-02 (D-117). |
| Accessibility scan | added 2026-12-01, blocking | `quality.yml` "Rendered pages": pa11y-ci with axe's WCAG A and AA rules on the same pages, in the runner's own Chrome. It does not claim WCAG 2.2 (that work is #337), does not try other display modes, and no scan replaces a person checking. 41 of 41 pages passed. Clean on GitHub at `d80e6a0`, so blocking since 2027-01-02 (D-117). |
| Performance (Lighthouse CI) | added 2026-12-01, warning only | Same job: home, sign-in and pricing pages, one run each, on the test web server. Only ever a warning (D-117): a GitHub warning note appears below a performance score of 0.9, above 2.5 s for the main content, or above 0.1 layout shift. Interaction delay is not measured. Nothing is uploaded; figures are in the job log. Runs on GitHub; at `d80e6a0` three pages were just over the 2.5 s target. |
| Dependency vulnerabilities | added 2026-12-01 | Dependabot covers GitHub Actions only. The copied libraries are now listed with file fingerprints in `.github/lint/copied-libraries.json`. "Copied libraries listed" fails when a file under a `vendor/` or `_libraries/` folder changes or appears without the list being updated (the unit tests check this too). "Copied library vulnerabilities" (blocking on pull requests and pushes; also weekly for each of the four branches in `security-scan.yml` once that file is on `main`, where a finding or no answer fails the run and opens an issue, D-142) asks the public OSV database (osv.dev) about each version. Downloaded files git ignores there (`*.mmdb`) are skipped. Libraries inside the Swagger UI bundle are listed from its own build (D-162); those inside the Redoc bundle are listed **only in part**. Versions come from the files' own headers or code comments. The question to OSV has never been sent. Dependabot alerts and security updates are on (they look at `main` only). "Copied library vulnerabilities" found 0 of 139 libraries with known faults. Clean on GitHub at `d80e6a0`, so blocking since 2027-01-02 (D-117). |
| Code security scanning | partial: PHP added 2026-12-01, blocking | `quality.yml` "PHP security scan": Semgrep with its `p/php` and `p/javascript` rule sets, fetched from semgrep.dev when it runs (not fixed). Also weekly on each of the four branches (`security-scan.yml`, D-142), where a finding fails the run. 91 rules on 268 files, no findings (one file only partly read). Clean on GitHub at `d80e6a0`, so blocking since 2027-01-02 (D-117). **CodeQL** (GitHub Actions workflows and JavaScript/TypeScript) runs from our own `codeql.yml` (D-167): on pushes and pull requests to the four branches and every Monday on `main`, and only while the repository is public. GitHub's "default setup" must be switched off, or GitHub refuses the results. It does not read PHP. Semgrep is the lasting cover (D-142). |
| Leaked secrets | added now | `standards.yml`, gitleaks over the whole history; weekly per branch in `security-scan.yml` (D-142). GitHub's own secret scanning, push protection, non-provider patterns and validity checks are on only for a 30-day trial from about 2026-12-14 (D-145); gitleaks is the lasting cover (D-142). With `.gitleaks.toml`, gitleaks finds nothing on this branch (2027-01-02; see [SECURITY_AUTOMATION.md](SECURITY_AUTOMATION.md)). |
| Licences | added 2026-12-15, blocking | `.github/lint/copied-libraries.json` now gives every library a `licence`. Two offline checks in `standards.yml` use it (`php scripts/ci-check-libraries.php licences` and `cdn`). "Third-party notices and licences" fails when an entry has no licence, when a licence is not on B14's approved list (MIT, BSD-2-Clause, BSD-3-Clause, Apache-2.0, ISC, Zlib, Unlicense, CC0-1.0) and the entry has no owner decision number (Font Awesome and GeoLite2 point to D-155), or when `THIRD-PARTY-NOTICES.md` does not name an entry with its version on one line. "Libraries loaded from a CDN are listed" fails when a `cdn.jsdelivr.net/npm/name@version` or `cdnjs.cloudflare.com/ajax/libs/name/version` link under `web/` has no matching entry. They cannot tell whether a licence written in the list is the true one: that was read by hand from each library's own files, and the holders of the libraries inside the Swagger UI and Redoc bundles were taken from each project's public page. No problems from either. Clean on GitHub at `d80e6a0`, so blocking since 2027-01-02 (D-117). |
| Commit message format | added now | `scripts/ci-check-commits.sh`, on pull requests. A script, not commitlint. Warning only into `main`. Lets through a `backport/` branch only when `github-actions[bot]` opened the pull request. |
| Changelog updated | added now | `scripts/ci-check-changelog.sh`, on pull requests. Let through only when the branch and the author match: `dependabot/` by `dependabot[bot]`, `backport/` by `github-actions[bot]`. A backport pull request opened with `BACKPORT_TOKEN` has the token owner as its author; it is let through only when it is from this repository, has the workflow's branch name for its target, was committed by `github-actions[bot]` and only moves action pins. |
| Swift and Rust checks | not applicable | The project has neither. |
| Workflow linting (good practice) | present, tightened | `lint.yml`, actionlint 1.7.12. Now runs the actionlint authors' Docker image by fixed fingerprint (before: a download script fetched by version tag) and on every push and pull request (before: only when workflows changed). |

## ⚖️ Owner decisions

- **D-117:** each new check becomes blocking after its first clean run on GitHub. The speed check
  stays a warning.
- **D-118:** contacting osv.dev and semgrep.dev from these checks is accepted.

## 🌐 Outside hosts the `quality.yml` jobs contact

As far as is known; nothing has run, so this has not been observed.

| Host | Why |
|---|---|
| `api.osv.dev` | Sent library names and versions (D-118). |
| `semgrep.dev` | Scanning rule sets, usage reporting switched off (D-118). |
| `registry.npmjs.org` | The page checking tools. |
| `pypi.org`, `files.pythonhosted.org` | Semgrep. |
| `nodejs.org` | setup-node looking for the newest Node 24. |
| `cdn.jsdelivr.net`, `cdnjs.cloudflare.com` | The pages load libraries from them when opened by the scan and the speed check. |
| `translate.google.com`, `www.google.com`, `challenges.cloudflare.com` | Only if the settings switch those page widgets on; whether any is on in a fresh test database was not checked. |
| GitHub, Docker Hub, setup-php's package sources | The checkout and actions, the `mysql:8` image, PHP and PCOV. |

The runner's Chrome may also contact its maker's services on its own.

## 🔐 Rules for the workflows themselves

| Rule (B11 point 6) | State |
|---|---|
| Actions pinned to a full commit SHA | All were already pinned; a unit test now fails if one is not. Whether each SHA matches the version in its comment was not checked against GitHub. |
| Least permissions | Every workflow states them (now tested). `release.yml`, `backport-dependencies.yml`, the "Merge" and "Ask for a rebase" jobs of `dependabot-auto-merge.yml` (the second may only comment and open an issue) and the "Report" job of `security-scan.yml` (issues only) can write, which they need; `quality.yml` only reads. |
| Secrets only in GitHub's secret store | No check uses a secret. `dependabot-auto-merge.yml` and `backport-dependencies.yml` use `AUTOMERGE_TOKEN` and `BACKPORT_TOKEN` when the owner adds them. |
| No self-hosted runner | Every job uses `ubuntu-latest`. |

**Not pinned to a fixed fingerprint:** the `mysql:8` and `mariadb:11.4` database images; the packages
that ESLint, Stylelint, vnu-jar, pa11y-ci, Lighthouse CI and Semgrep depend on (only those
tools' own versions are fixed, and none of those version numbers was checked against the package
registry); Semgrep's rule sets; the runner's Chrome; the `lftp` package in `sftp-deploy.yml`. Dependabot does not
update the version numbers or the actionlint fingerprint added here.

**Run on every push?** Yes. `ci.yml`, `standards.yml` and `quality.yml` run on a push to **any** branch
(including the working branch, which has no pull request by design) and on every pull request. A push that
changes only notes and documents (`**.md`, `docs/**`, `.claude/**`, `.OpenAI/**`) does not start them; that
filter is on the push trigger only, never on a pull request, because a required check on a pull request that
touched only those files would then wait for ever. `lint.yml` runs on every push as before. A push to a branch
that also has an open pull request runs the checks twice (once for the push, once for the pull request); that is
accepted. A newer push to the same branch cancels the older run.

On a push there is no pull request to give a starting point, so two jobs work it out themselves: "Commit
messages" and "Changed code coverage" start from `git merge-base origin/alpha HEAD` (where the branch left
`alpha`), with the whole history fetched. If `origin/alpha` is missing they fall back to the commit before the
push, and failing that to the parent of the newest commit, and say so in the log. On a push to `alpha` itself
that range is empty, so the commit check has nothing to check. "Changelog updated" still runs on pull requests
only. Not tried on GitHub (see below).

## 🧪 What was tried (2026-11-30, on the owner's Mac)

| Tried | Result |
|---|---|
| actionlint 1.7.12, the fixed Docker image, same command as `lint.yml` | Passed on all workflows. The image fingerprint was only verified on this Mac (arm64); whether it runs on GitHub's x86-64 runner is unproven. |
| Unit tests, `php tests/run.php` | 1428 passed, 0 failed. |
| gitleaks 8.30.1 over the history of all local branches (345 commits scanned) | Nothing found, after allowing two made-up test values (`.gitleaks.toml`). A random key in a scratch file was still found. |
| Commit message and changelog scripts, `origin/alpha..HEAD` | Both pass. Against `origin/main` the message check fails on `317a115` and `9a5a03c`. |
| ESLint, Stylelint, the Nu checker | **Not run** (not installed; nothing was downloaded). |
| Anything on GitHub | **Not run.** In particular, building gitleaks with `go install` on GitHub's runner is unproven. |

⚠️ **The secret scan passing does not mean the history is clean.** gitleaks did not report the old
database password that decision D-015 deals with.

## 🧪 What was tried (2026-12-01, on the owner's Mac, PHP 8.5)

| Tried | Result |
|---|---|
| Unit tests, `php tests/run.php` | 1645 passed, 0 failed. |
| actionlint 1.7.12 (installed copy) | All workflows pass at the severity `lint.yml` uses (errors only). `quality.yml` also passes with every severity. |
| YAML read by Ruby; `sh -n`, `php -l`; ShellCheck on the two new shell scripts | Passed. |
| Licence and CDN checks | Pass on the real list; unit tests show each failure (missing licence, unapproved licence without a decision, notices missing an entry, unmatched CDN link). Not yet run on GitHub. |
| Library list against the files | Passes. A changed, missing or unlisted file is reported (unit test). |
| Reading an OSV answer | Tried with made-up answers only. |
| Coverage report | Tried with made-up data in a throwaway git repository (unit test). Recording with PCOV **not run**. |
| Page builder | Only that its page list matches real pages and that it fails without a database. **No page was built.** |
| Database tests, including the changed timing test (#375) | **Not run** (no database used). The new timing method was tried with real password hashing and stand-in sign-ins: 5 of 5 passed with the password check, 0 of 5 without. |
| PCOV, pa11y-ci, Lighthouse CI, Semgrep, OSV, PHPStan on the new files | **Not run.** |

## 👤 Owner: settings only you can change

1. **Required checks** (Settings → Rules → Rulesets). After the first pull request shows the exact
   names, consider requiring: `Frontend (ubuntu-latest)`, `Backend (ubuntu-latest)`,
   `Tests (Integration) (ubuntu-latest)`, `Backend (PHP 8.5)`, `Tests (Integration, PHP 8.5)`,
   `Secret scan`, `Changelog updated`, `Commit messages`, `actionlint`,
   `Copied libraries listed`, `House style (shorthand, headers and comments baseline)`, `JavaScript lint`,
   `CSS lint`, `HTML and CSS validity`, `Third-party notices and licences`,
   `Libraries loaded from a CDN are listed`, `Copied library vulnerabilities`, `Changed code coverage`,
   `Rendered pages`, `PHP security scan`.
   **Exception: do not require `Changed code coverage` on `beta`, `release-candidate` or `main`** until it has
   been measured on a promotion there. A promotion counts every line changed since that branch, and the
   last figure for a large pull request was 79.7% (#432, into `alpha`; #446), under the 80% needed.
   Do not require the MariaDB check. Until a check is required,
   a failure fails its run but does not stop a merge by hand. Rule A7.2 asks for this on all four protected branches.
   **Exception: do not require `Commit messages` on `main`.** There it is warning only, because the
   old commits `317a115` and `9a5a03c` fail it: the check still shows as failed, so requiring it
   would block the pull request. Require it on `alpha`, `beta` and `release-candidate`; add it to
   `main` only once those two no longer appear in a pull request's commits and the warning-only
   setting in `standards.yml` is removed.
2. **Secret scanning and push protection:** on for a 30-day trial from about 2026-12-14
   (D-145). Before it ends, keep and pay or switch each off. **CodeQL "default setup":** switch it
   off **before** `codeql.yml` reaches `alpha` or `main` (D-167). Steps for both:
   [SECURITY_AUTOMATION.md](SECURITY_AUTOMATION.md). The free checks are the lasting cover (D-142).
3. **Dependabot alerts** and **security updates:** on (checked 2026-12-14).
4. **The robots' token, notifications and the other settings** for Dependabot and the weekly scan:
   numbered steps in [SECURITY_AUTOMATION.md](SECURITY_AUTOMATION.md).
5. **Plan:** the repository is **public** (D-153) and the owner will make it private later (D-154).
   Actions minutes, the free security scans and the `release` environment's required reviewer may
   change when it does: what must be settled first is on #427 (see also [UPDATES.md](UPDATES.md)).
   Check GitHub's pricing page for the organisation's plan.
6. **After the first runs (D-117):** done on 2027-01-02 for every check except speed, which stays a
   warning. The coverage job still carries on when tests fail while recording; that is acceptable
   only because `ci.yml` runs the same tests as a blocking check.
