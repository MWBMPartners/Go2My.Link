# D-167 — A CodeQL workflow is added, and runs only while the repository is public

- **Date:** 2026-12-23
- **Issue:** #444
- **Question:** Should we add our own CodeQL workflow, so that alpha, beta and release-candidate are scanned too?
- **Answer:** Yes. The repository is public only temporarily, so the workflow skips itself once it is private, when the scan would cost money. GitHub's automatic setup must be switched off in the repository's settings.
- **Rules out:** Paying for CodeQL because of this workflow.
- **Where it is implemented:** `.github/workflows/codeql.yml`; `docs/SECURITY_AUTOMATION.md`.
- **Supersedes:** [D-142](D-142-private-repository-free-security-tools-only.md) in part: "adding a CodeQL workflow" is no longer ruled out. It also adds to [D-153](D-153-the-repository-stays-public.md): the owner now calls the public state temporary.
