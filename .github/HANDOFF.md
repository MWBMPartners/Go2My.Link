# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-12-25. Current state only; overwrite it.
Older notes: [docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).
**Every AI tool reads this file** (start at [AGENTS.md](../AGENTS.md)).

## Goal

First version ready to install and launch, then connect our own apps (#443, D-163): server-to-server
first, CueRCode first. Owner's decisions: [docs/decisions/](../docs/decisions/README.md) (to D-174) and #243.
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

1. Done, reviewed clean and pushed: #436, #429, #453, #454, #455 (sign-in lock, D-171) and #447 (erasing a
   link through the API, D-170, migration 064, seed 140). Upload order for #447: migration 064, then
   `sp_lookupShortURL`, then seed 140, then the code.
2. Done and reviewed: #456 (restore a global administrator or give an organisation a new one, D-172, seed 141).
3. Built and reviewed: #457 (second global administrator, D-173, seed 142) with its review points, #461 (the only
   global administrator's erasure is held, D-173), #462 (wrong current passwords are limited on the
   change-password form), #463 (the same limit on the delete-account page) and #465 (cancelling during an
   erasure). The Codex review is not done (D-136).
4. Built and reviewed: API batch 1 (#437, #439, #449, #451, D-174, migration 065, seed 143). The Codex review is
   not done (D-136).
5. Built: API batch 2 (#438, e-mails and records for API keys, migration 066, seed 144), merged into
   `local/api-batch3`; review findings fixed (`37d725b`, `d318dbb`, `935ce77`). The Codex review is not done
   (D-136). Upload order: migration 066, seed 144, then the code.
6. Built: API batch 3 (#440 safe retries, migration 067; #441 keeping in step, migration 068; #442 the guide,
   `docs/API_INTEGRATION.md`; seed 145). Reviewed; the findings are fixed (a lost connection while saving is
   "unknown", replays read the row first, the late staff block answers `409`, help and guide words). The Codex
   review is not done (D-136). Upload order: 067 before the code, 068 at a quiet time, seed 145 at any time.
7. Next: #448, #446 (changed-code coverage 79.7% to 80%), #458, #459, #460, #464.

## Waiting on the owner

**Switch off CodeQL "default setup"** in the repository's settings **before** `codeql.yml` reaches `alpha` or `main`
(D-167).
Also: accept the 0BSD licence (#445); `AUTOMERGE_TOKEN` and `BACKPORT_TOKEN` (D-149); signing key and
`release` environment (D-125); legal review (D-014); hosting, e-mail and #361 live set-up; a GitHub billing
warning seen on two CodeQL runs of 2026-12-14.

**Next free numbers:** decision D-175, migration 069, seed 146.

## Not tested anywhere

The real host; the real data; a screen reader or keyboard-only pass (#337). The database dump on the
owner's computer is real customer data: never print, copy or commit a row.
