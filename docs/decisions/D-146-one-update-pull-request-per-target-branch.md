# D-146 — Dependency and security updates make one pull request per target branch

- **Date:** 2026-12-14
- **Issue:** none; asked for directly by the owner.
- **Question:** When GitHub's security features or Dependabot update dependencies, how many pull requests should they open?
- **Answer:** One for each target branch, holding every update for that branch, so that pull requests do not race each other to merge.
- **Rules out:** A separate pull request for each dependency or alert.
- **Where it is implemented:** `.github/dependabot.yml` and the update workflows (being built).
- **Supersedes:** nothing.
