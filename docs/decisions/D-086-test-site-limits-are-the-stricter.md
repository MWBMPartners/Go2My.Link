# D-086 — On a test site, creating things obeys the stricter of the test and live limits

- **Date:** 2026-11-30
- **Issue:** #158
- **Question:** Test sites share the live database but may have their own plan limits. How should limits work when something is created on a test site?
- **Answer:** The stricter of the two applies.
- **Rules out:** Letting a test site raise a real limit.
- **Where it is implemented:** Being built (#158).
- **Supersedes:** nothing
