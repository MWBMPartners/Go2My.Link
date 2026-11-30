# D-091 — Plain files on test sites are protected by a hidden pass the web server checks

- **Date:** 2026-11-30
- **Issue:** #357
- **Question:** How should plain files (styles, scripts, icons) on test sites be protected?
- **Answer:** A hidden pass: after a named sign-in the browser holds a long random code that the web server checks; new on every upload. A removed person can still fetch plain files (never pages or data) until the next upload.
- **Rules out:** Checking every file with the program; a shared password.
- **Where it is implemented:** Being built (#357).
- **Supersedes:** nothing
