# D-177 — Make the API's 24-hour count faster, then add the exact daily limit

- **Date:** 2027-01-02
- **Issue:** #464
- **Question:** Calls arriving at the same instant can slip under an organisation's daily API limit. The fix built so far makes calls queue. How exact should the limit be?
- **Answer:** Make the counting faster first (one database change), then add the fix. It does not hold up the launch.
- **Rules out:** Merging the fix as it is; leaving the limit inexact.
- **Where it is implemented:** Not yet done. The unreviewed fix is kept as `.claude/programme/unmerged/464-limit-race.patch`.
- **Supersedes:** nothing.
