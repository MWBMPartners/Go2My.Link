# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-12-23. Current state only; overwrite it.
Older notes: [docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).
**Every AI tool reads this file** (start at [AGENTS.md](../AGENTS.md)).

## Goal

First version ready to install and launch, then connect our own apps (#443, D-163): server-to-server
first, CueRCode first. Owner's decisions: [docs/decisions/](../docs/decisions/README.md) (to D-166) and #243.
Rules: `.llm-rules/`, [working-rules.md](../.claude/memory/working-rules.md).

## Where the work is

- **Branch:** `work-in-progress` (the one working branch), cut from `alpha`. No pull request until the
  owner asks for one.
- Pull request #432 was merged into `alpha` (merge commit `35dbfb7`); everything that ran afterwards passed.
- On `work-in-progress`: #434 (database faults answer "try again") and #435 (refused calls do not count),
  committed and being reviewed.
- Commit with `G2ML_ALLOW_COMMIT=1`, push with `G2ML_ALLOW_PUSH=1`.

## Next, in order

1. Fix what the review of #434 and #435 finds; push.
2. #436 (correct the API description), #429 (check it matches the code), then #437 to #442, #447, #448.
3. #446: tests to bring changed-code coverage from 79.7% to 80%.
4. CodeQL workflow (#444). Wait for the answer below first.

## Waiting on the owner

**Is the repository meant to be public?** GitHub shows it as public; D-142 says it stays private and rules
out a CodeQL workflow. On 2026-12-23 the owner said yes to adding CodeQL (free only while public).
Also: accept the 0BSD licence (#445); `AUTOMERGE_TOKEN` and `BACKPORT_TOKEN` (D-149); signing key and
`release` environment (D-125); legal review (D-014); hosting, e-mail and #361 live set-up; a GitHub billing
warning seen on two CodeQL runs of 2026-12-14.

**Next free numbers:** decision D-167, migration 063, seed 140.

## Not tested anywhere

The real host; the real data; a screen reader or keyboard-only pass (#337). The database dump on the
owner's computer is real customer data: never print, copy or commit a row.
