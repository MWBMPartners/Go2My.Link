# D-143 — Dependabot update pull requests merge themselves on all four branches once every check has passed

- **Date:** 2026-12-14
- **Issue:** #341
- **Question:** Should Dependabot's update pull requests be merged automatically, and on which branches, as in the MeedyaDL repository?
- **Answer:** Yes, on all four branches (`main`, `alpha`, `beta` and `release-candidate`), but only a genuine Dependabot pull request from this repository, with no commit from anybody else, and only once all its checks have run and passed. Checks that did not run, are still running or failed stop it; on a branch that does not have the checks yet, nothing merges. New releases are offered only once they are 7 days old.
- **Rules out:** Merging a pull request a person opened or added a commit to; merging when no checks ran; waiting for a person to merge every Dependabot update.
- **Where it is implemented:** `.github/workflows/dependabot-auto-merge.yml` with `scripts/ci-dependabot-merge.php` (the rules) and `tests/unit/ci_dependabot_merge_test.php`; the 7-day cooldown in `.github/dependabot.yml`; security fixes copied to the other branches by `backport-dependencies.yml`. Owner steps (a token) in `docs/SECURITY_AUTOMATION.md`. Committed on branch `feat/2026-12-14-security-automation`; not yet on GitHub.
- **Supersedes:** nothing.
