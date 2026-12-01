# 243-07 — Counts are kept for ever; addresses are removed after 90 days

- **Date:** 2026-09-21 (a plan in the repository dated that day cites this decision; it may have been taken earlier that day)
- **Issue:** #243 (work: #256, #253)
- **Question:** The wording of the question is not recorded in this repository.
- **Answer:** Click counts are kept for ever. Internet addresses are removed after 90 days, a period that can be changed. The location worked out at the time of the click is kept.
- **Rules out:** Not recorded separately in this repository.
- **Where it is implemented:** Daily counts were built in `6d5659a` (#256). The 90-day removal was overturned by D-065.
- **Supersedes:** nothing recorded
- **Changed since:** Superseded in part by D-065: nothing is removed from activity records because of age.
- **Copied from:** `.claude/programme/build-plan.json`. Copied on 2026-12-01 for #315; issue #243 itself was not read and wins if it differs.
