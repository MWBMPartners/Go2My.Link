# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-12-24. Current state only; overwrite it.
Older notes: [docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).
**Every AI tool reads this file** (start at [AGENTS.md](../AGENTS.md)).

## Goal

First version ready to install and launch, then connect our own apps (#443, D-163): server-to-server
first, CueRCode first. Owner's decisions: [docs/decisions/](../docs/decisions/README.md) (to D-169; D-170 and D-171 are on the local branches) and #243.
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

1. Done, reviewed clean and pushed: #436, #429, #453, #454 (last commit `7f72217`).
2. In progress, not pushed: #447 (erasing route, local branch `local/447-erase`; review round 1 being fixed) and
   #455 (sign-in lock, local branch `local/455-lockout`; review round 1 being fixed). #447 takes migration 064,
   seed 140 and decision D-170; #455 takes D-171.
3. Planned: #456 (restore an administrator), after #447 lands; #457 (second global administrator).
4. Then #437 to #442, #448, #446 (changed-code coverage 79.7% to 80%), #449 (now migration 065), #451, #458.

A rule added to CLAUDE.md on 2026-12-24 by another session (keep records and flag them, do not delete) bears
on #447: check it before merging that work.

## Waiting on the owner

**Switch off CodeQL "default setup"** in the repository's settings **before** `codeql.yml` reaches `alpha` or `main`
(D-167).
Also: accept the 0BSD licence (#445); `AUTOMERGE_TOKEN` and `BACKPORT_TOKEN` (D-149); signing key and
`release` environment (D-125); legal review (D-014); hosting, e-mail and #361 live set-up; a GitHub billing
warning seen on two CodeQL runs of 2026-12-14.

**Next free numbers:** decision D-172, migration 065, seed 141.

## Not tested anywhere

The real host; the real data; a screen reader or keyboard-only pass (#337). The database dump on the
owner's computer is real customer data: never print, copy or commit a row.
