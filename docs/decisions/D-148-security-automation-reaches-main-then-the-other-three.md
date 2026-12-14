# D-148 — The security automation goes to main first, then to alpha, beta and release-candidate

- **Date:** 2026-12-14
- **Issue:** #341
- **Question:** May the pull request that puts the automatic dependency updates and the weekly security scan on `main` be merged once it is ready, and should the other three branches get their own pull requests?
- **Answer:** Merge the `main` pull request once a second AI review is clean and all GitHub checks pass. Then prepare one pull request each for `alpha`, `beta` and `release-candidate`, after `main`'s is merged and behaving. Each of those three still needs the owner's approval to merge.
- **Rules out:** Merging the `main` pull request before the review is clean or with a check failing; treating this approval as covering the other three merges.
- **Where it is implemented:** Branch `feat/2026-12-14-security-automation-main` (being built).
- **Supersedes:** nothing.
