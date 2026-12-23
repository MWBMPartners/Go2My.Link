# D-164 — The API request limits stay as they are

- **Date:** 2026-12-23
- **Issue:** #443, #436
- **Question:** Are today's API request limits enough for our own apps?
- **Answer:** Keep today's limits: 60 requests a minute for each key and, on the top plan, 5,000 a day. Raise them only if an app actually reaches them.
- **Rules out:** Raising or removing the limits now. Documents saying the top plan has no limit: it falls back to 5,000 a day.
- **Where it is implemented:** No change to the limits. Correcting the documents is #436.
- **Supersedes:** nothing.
