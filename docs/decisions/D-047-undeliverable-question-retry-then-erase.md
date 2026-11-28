# D-047 — If the organisation question cannot be e-mailed, retry, then erase anyway

- **Date:** 2026-11-28
- **Issue:** #247
- **Question:** The question about a sole member's organisation is e-mailed before erasure. What if it can never be sent?
- **Answer:** Retry for a number of days set by a global administrator (default 7). Then erase the account anyway, treat the organisation question as unanswered, remove its details after the wait, and record it for the administrator.
- **Rules out:** Waiting for ever; erasing at once without retrying.
- **Where it is implemented:** Not yet built.
- **Supersedes:** nothing. Adds to D-040
