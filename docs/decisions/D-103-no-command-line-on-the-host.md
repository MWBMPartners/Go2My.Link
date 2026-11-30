# D-103 — The host is set up with web tools only

- **Date:** 2026-11-30
- **Issue:** #318
- **Question:** Can the owner sign in to the hosting by remote command line (SSH) and run PHP there?
- **Answer:** No, web tools only. The data move is done in phpMyAdmin, and the secret key of the anti-robot check gets a staff settings page.
- **Rules out:** Any install or running step that needs a command line on the host.
- **Where it is implemented:** Guide: being written (#318). Settings page: not yet built.
- **Supersedes:** nothing
