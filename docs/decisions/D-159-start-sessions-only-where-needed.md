# D-159 — Pages on go2my.link start a session only when they need one

- **Date:** 2026-12-16
- **Issue:** #369
- **Question:** Every main-site page starts a session (a file the server uses to remember a visitor), so robots and monitors leave one file each, kept 25 hours. Leave it, shorten the time, or start sessions only where needed?
- **Answer:** Start a session only where something needs one. Pages with no form and no sign-in leave no session file. This means changing how the form security tokens and the cookie banner work.
- **Rules out:** Leaving it for after launch. Only shortening the time the files are kept.
- **Where it is implemented:** not yet; plan and build tracked on #369.
- **Supersedes:** nothing.
