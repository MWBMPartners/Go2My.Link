# D-142 — The repository stays private and uses free security tools only

- **Date:** 2026-12-14
- **Issue:** #341
- **Question:** GitHub's own secret scanning, push protection and CodeQL code scanning cost extra on a private repository. Should the repository be made public to get them free, or should a paid add-on be bought, or should free tools be used instead?
- **Answer:** The repository stays private. Only free tools are used: gitleaks (secret search), Semgrep (code security scan, which reads PHP) and the OSV database (copied libraries), on every pull request and in a weekly scan of `main`, `alpha`, `beta` and `release-candidate`. Dependabot alerts and security updates (free) stay on.
- **Rules out:** Making the repository public for these features; buying GitHub Secret Protection or GitHub Code Security; adding a CodeQL workflow.
- **Where it is implemented:** `.github/workflows/security-scan.yml` (weekly, all four branches, reports by a failed run and an issue), with `standards.yml` and `quality.yml` on pull requests; owner steps in `docs/SECURITY_AUTOMATION.md`. Committed on branch `feat/2026-12-14-security-automation`; not yet on GitHub.
- **Supersedes:** nothing.
