# D-140 — Moved links with an organisation but no person go to that organisation's administrator

- **Date:** 2026-12-14
- **Issue:** #405
- **Question:** When the old data is moved, 45 links belong to an organisation (a company or group account) but to no particular person. Who should own them in the new system?
- **Answer:** That organisation's administrator, who can then edit them. If an organisation has no administrator, the owner's account (`Salem874`).
- **Rules out:** Giving all of them to `Salem874`, and leaving them with no owner.
- **Where it is implemented:** `web/_sql/migrations/004_migrate_shorturls.sql` (step 3, the owners), with
  `web/_sql/verify_old_data_move.sql`, `web/_sql/dry_run.sql` and the setup wizard's wording. The finer rules
  are in `docs/MIGRATION_PLAN.md` ("Who owns the old links").
- **Supersedes:** nothing. It narrows how D-028 (links with no owner go to the owner's account) applies: D-028 still covers links with no organisation of their own.
