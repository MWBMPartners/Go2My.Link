# ✅ Automatic checks (CI)

What the standing rules ask for (`.llm-rules/standards/B11-automated-checks.md`, with B4, B12 and
B14) and what this repository has (#341, owner decision D-054). Written 2026-11-30.

**Status words:** *present* = existed before and does the job; *partial* = does part of it;
*added now* = added by #341; *not added* = missing, with the reason. "Warning only" means a failure
shows red but does not fail the run.

> ⚠️ **Nothing added by #341 has run on GitHub yet.** See "What was tried" below.

## 📋 The checks

| Required check | Status | Where, and what is missing or why |
|---|---|---|
| Tests | present | `ci.yml`: unit tests in "Backend" jobs, database tests in "Tests (Integration)" jobs. |
| At least 80% of changed code covered | not added | Nothing measures coverage. The project's own test runner has no coverage report; it would need a PHP coverage extension (PCOV or Xdebug) and a script that compares it with the changed lines. |
| PHP lint and tests on 8.4, 8.5, 8.6 | present | `ci.yml`. 8.4 and 8.5 fail the run; 8.6 is warning only until promoted (#308). |
| Database tests on MySQL | present | `ci.yml`, `mysql:8`, on PHP 8.4, 8.5 and (warning only) 8.6. |
| Database tests on MariaDB | partial | `mariadb-import.yml`, MariaDB 11.4, PHP 8.4 only. It runs only when `web/`, `tests/` or that file change, so it must not be made a required check. |
| PHP static analysis | present | PHPStan in `ci.yml` (fails the run; 8.6 warning only). |
| PHP code style | partial | PHP_CodeSniffer, warning only. |
| JavaScript linting | added now, warning only | `standards.yml`, ESLint with `.github/lint/eslint.config.mjs`. Never run, so whether the code passes is not known. `ci.yml` also checks that each script parses. |
| CSS validity | partial; added now, warning only | `standards.yml`, Stylelint with its standard rules. Never run. The older advisory step in `ci.yml` has no rules and can never fail. |
| HTML validity | partial; added now, warning only | `standards.yml`, html-validate on the two plain `.html` files only. It is not the W3C Nu checker the rule names. Pages built by PHP are not checked: that needs a running site and database in CI. Never run. |
| Accessibility scan | not added | axe-core or pa11y needs the running site, signed-in pages included. The html-validate step catches a few markup faults on the two static files; it is not an accessibility scan. The WCAG 2.2 work is #337. |
| Performance (Lighthouse CI) | not added | Needs the running site. |
| Dependency vulnerabilities | partial | Dependabot covers GitHub Actions only (`.github/dependabot.yml`, four branches). There is no Composer or npm list, so the copied libraries (Bootstrap, Font Awesome, Chart.js, the API viewers and others under `web/`) are checked by nothing. Dependabot alerts are an owner setting. |
| Code security scanning | not added | CodeQL (JavaScript and workflows; it does not read PHP) and a PHP scanner such as Semgrep both need an action or image whose fixed fingerprint could not be checked from files on this computer. See "Owner" below. |
| Leaked secrets | added now | `standards.yml`, gitleaks over the whole history. GitHub's own secret scanning and push protection are owner settings. |
| Licences | partial; added now, warning only | There is nothing for `composer licenses` or an npm licence tool to read. The new check only looks for `THIRD-PARTY-NOTICES.md`, which **does not exist**, so it fails today. |
| Commit message format | added now | `scripts/ci-check-commits.sh`, on pull requests. A script, not commitlint. Warning only into `main`. Lets through a `backport/` branch only when `github-actions[bot]` opened the pull request. |
| Changelog updated | added now | `scripts/ci-check-changelog.sh`, on pull requests. Let through only when the branch and the author match: `dependabot/` by `dependabot[bot]`, `backport/` by `github-actions[bot]`. A backport pull request opened with `BACKPORT_TOKEN` has a different author, so it is checked. |
| Swift and Rust checks | not applicable | The project has neither. |
| Workflow linting (good practice) | present, tightened | `lint.yml`, actionlint 1.7.12. Now runs the actionlint authors' Docker image by fixed fingerprint (before: a download script fetched by version tag) and on every push and pull request (before: only when workflows changed). |

## 🔐 Rules for the workflows themselves

| Rule (B11 point 6) | State |
|---|---|
| Actions pinned to a full commit SHA | All were already pinned; a unit test now fails if one is not. Whether each SHA matches the version in its comment was not checked against GitHub. |
| Least permissions | Every workflow states them (now tested). `release.yml` and `backport-dependencies.yml` can write, which their jobs need. |
| Secrets only in GitHub's secret store | No new check uses a secret. |
| No self-hosted runner | Every job uses `ubuntu-latest`. |

**Not pinned to a fixed fingerprint:** the `mysql:8` and `mariadb:11.4` database images; the packages
that ESLint, Stylelint and html-validate depend on (only those tools' own versions are fixed, and
those version numbers were not checked against the package registry); the unversioned Stylelint in
the older advisory step of `ci.yml`; the `lftp` package in `sftp-deploy.yml`. Dependabot does not
update the version numbers or the actionlint fingerprint added here.

**Run on every push?** `ci.yml` and `standards.yml` run on pushes to `main`, `alpha`, `beta` and
`release-candidate` and on every pull request, not on pushes to a working branch. `lint.yml` runs on
every push.

## 🧪 What was tried (2026-11-30, on the owner's Mac)

| Tried | Result |
|---|---|
| actionlint 1.7.12, the fixed Docker image, same command as `lint.yml` | Passed on all workflows. The image fingerprint was only verified on this Mac (arm64); whether it runs on GitHub's x86-64 runner is unproven. |
| Unit tests, `php tests/run.php` | 1428 passed, 0 failed. |
| gitleaks 8.30.1 over the history of all local branches (345 commits scanned) | Nothing found, after allowing two made-up test values (`.gitleaks.toml`). A random key in a scratch file was still found. |
| Commit message and changelog scripts, `origin/alpha..HEAD` | Both pass. Against `origin/main` the message check fails on `317a115` and `9a5a03c`. |
| ESLint, Stylelint, html-validate | **Not run** (not installed; nothing was downloaded). |
| Anything on GitHub | **Not run.** In particular, building gitleaks with `go install` on GitHub's runner is unproven. |

⚠️ **The secret scan passing does not mean the history is clean.** gitleaks did not report the old
database password that decision D-015 deals with.

## 👤 Owner: settings only you can change

1. **Required checks** (Settings → Rules → Rulesets). After the first pull request shows the exact
   names, consider requiring: `Frontend (ubuntu-latest)`, `Backend (ubuntu-latest)`,
   `Tests (Integration) (ubuntu-latest)`, `Backend (PHP 8.5)`, `Tests (Integration, PHP 8.5)`,
   `Secret scan`, `Changelog updated`, `Commit messages`, `actionlint`. Do not require a
   warning-only check or the MariaDB one. Rule A7.2 asks for this on all four protected branches.
   **Exception: do not require `Commit messages` on `main`.** There it is warning only, because the
   old commits `317a115` and `9a5a03c` fail it: the check still shows as failed, so requiring it
   would block the pull request. Require it on `alpha`, `beta` and `release-candidate`; add it to
   `main` only once those two no longer appear in a pull request's commits and the warning-only
   setting in `standards.yml` is removed.
2. **Secret scanning** and **Push protection** (Settings → Code security).
3. **Dependabot alerts** and **security updates** (same page).
4. **Code scanning:** either switch on CodeQL "default setup" (same page; no file change), or supply
   the full commit SHA of `github/codeql-action` to use. A PHP scanner (for example Semgrep) also
   needs its image fingerprint, or your agreement to look it up.
5. If GitHub's plan does not offer one of these for this repository, say so, so it can be recorded.
