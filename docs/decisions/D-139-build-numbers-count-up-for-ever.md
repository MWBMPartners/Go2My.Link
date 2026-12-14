# D-139 — Build numbers count up for ever

- **Date:** 2026-12-14 (the owner set the rule for every project on 2026-12-07)
- **Issue:** #384
- **Question:** No question was asked for this project. The owner's machine-wide rule says each project records it.
- **Answer:** The build number is one counter that only goes up. It is never reset when the version number changes. It is the same number in the code, the release tag, the download's file name, the release notes and on screen.
- **Rules out:** Restarting the count for a new version, and showing a date or other made-up number in its place. A reset would need a new decision.
- **Where it is implemented:** `web/_functions/version.php` holds and compares the number. Raising it, showing it and putting it in releases are not built yet (#384).
- **Supersedes:** nothing.
