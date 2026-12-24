# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-12-24. Current state only; overwrite it.
Older notes: [docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).
**Every AI tool reads this file** (start at [AGENTS.md](../AGENTS.md)).

## Goal

First version ready to install and launch, then connect our own apps (#443, D-163): server-to-server
first, CueRCode first. Owner's decisions: [docs/decisions/](../docs/decisions/README.md) (to D-170) and #243.
Rules: `.llm-rules/`, [working-rules.md](../.claude/memory/working-rules.md).

## Where the work is

- **Branch:** `work-in-progress` (the one working branch), cut from `alpha`. No pull request until the
  owner asks for one.
- Pull request #432 was merged into `alpha` (merge commit `35dbfb7`); everything that ran afterwards passed.
- On `work-in-progress`: #434 (database faults answer "try again") and #435 (refused calls do not count),
  the CodeQL workflow (#444) and Enterprise's 75,000 API requests a day (D-169, migration 063, #452). Three
  reviews are done and their findings fixed. #452 stays open until the work reaches `alpha`.
- Commit with `G2ML_ALLOW_COMMIT=1`, push with `G2ML_ALLOW_PUSH=1`.

## Next, in order

1. #436 (correct the API description) and #429 (check it matches the code): in progress.
2. Then #437 to #442, #448. #447 (erasing a short link) is built on local branch `local/447-erase`, not yet
   combined or reviewed; it needs migration 064, **then** `sp_lookupShortURL`, then seed 140, then the code.
3. #446: tests to bring changed-code coverage from 79.7% to 80%.
4. Smaller follow-ups: #449 (its index is now migration 065, as #447 took 064), #451.

## Waiting on the owner

**Switch off CodeQL "default setup"** in the repository's settings **before** `codeql.yml` reaches `alpha` or `main`
(D-167).
Also: accept the 0BSD licence (#445); `AUTOMERGE_TOKEN` and `BACKPORT_TOKEN` (D-149); signing key and
`release` environment (D-125); legal review (D-014); hosting, e-mail and #361 live set-up; a GitHub billing
warning seen on two CodeQL runs of 2026-12-14.

**Next free numbers:** decision D-171, migration 065, seed 141.

## Not tested anywhere

The real host; the real data; a screen reader or keyboard-only pass (#337). The database dump on the
owner's computer is real customer data: never print, copy or commit a row.
