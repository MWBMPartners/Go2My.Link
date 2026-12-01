# 243-06 — The pricing switch depends on the environment

- **Date:** 2026-09-21 (a plan in the repository dated that day cites this decision; it may have been taken earlier that day)
- **Issue:** #243 (work: #251)
- **Question:** The wording of the question is not recorded in this repository.
- **Answer:** The master switch for the pricing engine also depends on which environment is running (alpha first, production never by accident), because the sites share one database.
- **Rules out:** Not recorded separately in this repository.
- **Where it is implemented:** The build plan does not list it as built. Check the issue before relying on this.
- **Supersedes:** nothing recorded
- **Changed since:** Nothing recorded.
- **Copied from:** `.claude/programme/build-plan.json`. Copied on 2026-12-01 for #315; issue #243 itself was not read and wins if it differs.
