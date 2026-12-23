# D-132 — The command-line copy route encrypts its link to the new database by default

- **Date:** 2026-12-09
- **Issue:** #389
- **Question:** No question was asked of the owner. Applied from the owner's standing principle that personal data must not cross a network readable, and that a preference becomes a setting with the safe default.
- **Answer:** When the command-line copy (`--copy-from-old`, `--finish`) runs on a computer other than the new database's own server, its connection to the NEW database is encrypted and the certificate is checked, the same as the connection to the old database. The default is checked encryption for any remote host and no encryption only for a local one (localhost, 127.0.0.1, ::1 or a socket). Choosing weaker encryption for a remote host needs the option typed by name (`--new-encryption`) and prints a plain warning.
- **Rules out:** Sending the new database's password and the copied old rows across the internet in readable form.
- **Where it is implemented:** `web/_sql/move_old_data.php` and `g2ml_oldSourceOpenEncrypted()` in `web/_functions/setup/old_source.php`; tested over two real servers in `tests/two_server/07_new_server_test.php` and `08_command_line_test.php`.
- **Supersedes:** nothing. Adds to D-131.
