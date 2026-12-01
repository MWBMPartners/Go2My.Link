# D-106 — Personal data downloads are refused on test sites

- **Date:** 2026-12-01
- **Issue:** #371
- **Question:** A data download file made on a test site (which uses the live data) is never deleted, because clean-up runs only on the live site. Refuse downloads there, or allow them and have the live site delete them from the test sites' folders?
- **Answer:** Refuse on test sites and point people to the live dashboard.
- **Rules out:** Test sites making personal data files, and the live site deleting outside its own folder.
- **Where it is implemented:** Being reviewed (#371).
- **Supersedes:** nothing
