# D-117 — New automatic checks block merges once they have run cleanly

- **Date:** 2026-12-01
- **Issue:** #341
- **Question:** The new GitHub checks (test coverage of changes, page validity, accessibility, speed, security scan) have never run and only warn. Once each one's first findings are fixed, should it block a merge?
- **Answer:** Yes, each is switched to blocking after its first clean run; speed measurements stay as warnings.
- **Rules out:** Warnings only for the other checks.
- **Where it is implemented:** Being built (#341).
- **Supersedes:** nothing
