# D-154 — Public for now; the owner will make it private later

- **Date:** 2026-12-15
- **Issue:** #341
- **Question:** After D-153 (the repository stays public), is that permanent?
- **Answer:** No. The owner said: "I will make it private again later." Until the owner does it, the repository is public. Only the owner changes the visibility; no assistant does.
- **Rules out:** Treating public as permanent when designing the updater and the release set-up. Changing the visibility without the owner.
- **Where it is implemented:** nothing to change now. What must be ready before the switch is tracked on the issue named above (installed copies cannot download from a private repository without a token; the owner-approval step on the signing key and free security scans may not be available).
- **Supersedes:** nothing. It adds to [D-153](D-153-the-repository-stays-public.md), which still holds for now.
