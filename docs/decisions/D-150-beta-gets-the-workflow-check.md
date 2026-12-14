# D-150 — beta gets the workflow-file check so its updates can merge themselves

- **Date:** 2026-12-14
- **Issue:** #341
- **Question:** Updates merge themselves on `main`, `alpha` and `release-candidate`, but not on `beta`, which lacks the check of the automation files. Should that check be added to `beta`?
- **Answer:** Yes, with one pull request to `beta` and one to `main`. The owner is asked again before either is merged. The three library-list pull requests (#422, #423, #424) were approved and merged the same day.
- **Rules out:** Leaving `beta` to be merged by hand; merging the two new pull requests without asking.
- **Where it is implemented:** Branches `feat/2026-12-14-beta-workflow-check` and `feat/2026-12-14-beta-merge-rules`.
- **Supersedes:** nothing.
