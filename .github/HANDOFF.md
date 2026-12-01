# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-12-01. Current state only; overwrite it, keep it to about one screen. Older notes:
[docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).

## Goal

Carry on without stopping until the first version can be installed and launched, with the old data
moved across. Put every question to the owner as a question. Scope: essentials first (D-001),
widened by D-053 and D-054. Search [docs/decisions/](../docs/decisions/README.md) (D-001 to D-118)
and #243 before asking anything. The owner's rules are in `.llm-rules/`; at most 3 helper agents.

What done means: [docs/GOALS.md](../docs/GOALS.md). What must be in place:
[docs/REQUIREMENTS.md](../docs/REQUIREMENTS.md). Order of the remaining work:
[docs/PLAN.md](../docs/PLAN.md).

## Where the work is

- **Working branch:** `feat/2026-09-21-linkspage-and-sweep` (push finished pieces, D-005). One pull
  request to `alpha` when everything below is done (D-016; ask the owner first). Last code commit:
  `4527a08` (#341). Landed since 2026-11-30: #357, #349, #351, #364, #322, #337, #354, #367, #366,
  #318, #368, #374, #371, #365, #158, #341, #375, #315 (documents).
- **In flight** (`.claude/worktrees/`, nothing committed there):
  `w379` erasure answers tied to their organisation (#379, D-113 to D-116; migration 059, seed 122,
  row A80; third round of fixes) · `wfollow` security follow-ups #372, #377, #376, #380, #369
  (seed 124, row A82) · 
  Each needs: Opus review until nothing blocking, merge, full tests, commit, push, issue comment.
- **Codex reviews:** two catch-up reviews done and fixed (except #379). A third, of
  `cff6d78..496cd9a`, stopped at the allowance: resume session `01a22fea-e6c1-7170-a36d-eb39f660b512`
  after 2026-12-01 09:20 (`codex exec resume`, in `.claude/worktrees/codex-rv`). Then review
  `496cd9a..` (the #158 work onwards).
- **Next free numbers:** seed 125, migration 060, checklist A83, decision D-119.

## Next, in order

#356 erasure wording · #373 · #321 spelling sweep (alone) · #351 point 1 (leaked passwords) · #336
convert all code (last, alone) · goals, requirements and plan documents and the documentation sweep
(#315) · pull request, then read the first GitHub run · rehearsal with the owner's old-database
export.

## How to work

- Merge a finished worktree: `git -C <wt> add -A`, then `git diff --cached --binary` applied here with
  `git apply --3way --index`. Seed, migration and checklist lists and counts clash: keep both sides
  (D-055). Two new things can break each other: always run every test after merging.
- Tests: `sh .claude/programme/run-tests.sh all` with its own `G2ML_TEST_DB_CONTAINER` and
  `G2ML_TEST_NET`; add the `--add-host` settings in `tests/README.md` if public names fail in Docker.
  Failure details are in `/tmp/<container>_*.txt`.
- Then `sh scripts/sync-ai-context.sh`, CHANGELOG, commit (`G2ML_ALLOW_COMMIT=1`), push
  (`G2ML_ALLOW_PUSH=1`), comment on the issue.
- Review each change with an Opus reviewer; after 5 unclean rounds, ask. **Codex catch-up owed** for
  everything since #319; run with `codex exec -s read-only -c model="gpt-6-astra"`.

## Last verified

1638 unit and 670 database tests, PHP 8.4, 8.5 and 8.6, MySQL 8.4 and MariaDB 11.4: all passed
(#158). On GitHub only the lint and database-import checks run on pushes. No page has been checked in the owner's browser.

## Waiting on the owner

The old database export (D-010) · outgoing e-mail with SPF and DKIM · security@go2my.link receiving
mail (D-059) · legal review (D-014) · Dreamhost folder and GitHub environment (`docs/DEPLOYMENT.md`,
"Owner set-up") · CAPTCHA keys · retiring the old database user (D-015) ·
`PRE_LAUNCH_CHECKLIST.md` rows A1 to A81 · a disk clean-up (free space swung between 5 and 57 GB on 2026-11-30; about 50 old worktrees under `.claude/worktrees/`).
