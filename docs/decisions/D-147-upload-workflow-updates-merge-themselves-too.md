# D-147 — Dependabot updates that touch the upload workflow merge themselves like any other

- **Date:** 2026-12-14
- **Issue:** #341
- **Question:** A Dependabot update can change the action versions inside the upload workflow (`sftp-deploy.yml`, which copies the site's files to the web host). Once uploading is switched on, merging such an update starts an upload run, and on `main` that run re-uploads the same files to the live site. Should those updates still merge themselves, or wait for a person?
- **Answer:** They merge themselves like any other Dependabot update, under the same rules as every other update (D-143, which this adds to): only a genuine Dependabot pull request, only once every check has run and passed. The upload run that follows re-sends files that have not changed.
- **Rules out:** Holding back Dependabot updates that touch `sftp-deploy.yml` for a person to merge; making the upload skip itself when only workflow files changed (not needed under this decision).
- **Where it is implemented:** Nothing extra: `scripts/ci-dependabot-merge-lib.php` treats every workflow file the same. Stated in `docs/SECURITY_AUTOMATION.md` (Limits). Committed on branch `fix/2026-12-14-automerge-review-2`; not yet on GitHub.
- **Supersedes:** nothing.
