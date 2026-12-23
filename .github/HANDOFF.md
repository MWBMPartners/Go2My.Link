# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-12-23. Current state only; overwrite it.
Older notes: [docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).
**Every AI tool reads this file** (start at [AGENTS.md](../AGENTS.md)).

## Goal

First version ready to install and launch, then connect our own apps (#443, D-163): server-to-server
first, CueRCode first. Owner's decisions: [docs/decisions/](../docs/decisions/README.md) (to D-163) and #243.
Rules: `.llm-rules/`, [working-rules.md](../.claude/memory/working-rules.md).

## Where the work is

- **Branch now:** `feat/2026-09-21-linkspage-and-sweep`, pull request #432 into `alpha`. The owner asked
  (2026-12-23) for it to be merged once its checks are green, and for what runs after the merge to be watched.
- **After the merge:** the one working branch is `work-in-progress`, cut from `alpha`.
- Done for #432: `alpha` merged in; coverage crash, page/style/accessibility checks fixed; Redoc 3.4.2;
  Swagger UI built by us with fixed DOMPurify (D-162, `scripts/swagger-ui-build/`).
- "Changed code coverage" may stay under 80% on #432: the owner chose to merge and add tests afterwards
  (log an issue with the figure).
- Commit with `G2ML_ALLOW_COMMIT=1`, push with `G2ML_ALLOW_PUSH=1`.

## Next, in order

1. Push, watch every check on #432, fix, merge, watch the runs on `alpha`.
2. Close the issues #432 fixes (see its description, plus #421); note on #428 and #431 what is done.
3. On `work-in-progress`: #434, #435, #436, #429, then #437 to #442.
4. Check whether CodeQL now scans more than `main` (#444). The session cannot read CodeQL alerts (403);
   a local CodeQL run on 2026-12-23 found nothing.

## Waiting on the owner

How much each app may call; whether apps may erase links; which link-safety check (all in #443).
`AUTOMERGE_TOKEN` and `BACKPORT_TOKEN` (D-149); signing key and `release` environment (D-125); legal review
(D-014); hosting, e-mail and #361 live set-up; a GitHub billing warning seen on two CodeQL runs of 2026-12-14.

**Next free numbers:** decision D-164, migration 063, seed 140.

## Not tested anywhere

The real host; the real data; a screen reader or keyboard-only pass (#337). The database dump on the
owner's computer is real customer data: never print, copy or commit a row.
