# 243-32 — The required collation is written into the developer documents

- **Date:** 2026-09-21 (a plan in the repository dated that day cites this decision; it may have been taken earlier that day)
- **Issue:** #243 (work: #196)
- **Question:** The wording of the question is not recorded in this repository.
- **Answer:** The required database collation, `utf8mb4_unicode_ci`, is written into the developer documents and checked by hand before the first import and again before launch.
- **Rules out:** Not recorded separately in this repository.
- **Where it is implemented:** The build plan lists it as built in `cc61e98`. Checked by `tests/unit/collation_docs_test.php`.
- **Supersedes:** nothing recorded
- **Changed since:** Nothing recorded.
- **Copied from:** `.claude/programme/build-plan.json`. Copied on 2026-12-01 for #315; issue #243 itself was not read and wins if it differs.
