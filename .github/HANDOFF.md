# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-11-29. Current state only; overwrite it, keep it to about one screen. Older notes:
[docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).

## Goal

Carry on without stopping until the first version can be installed and launched, with the old data
moved across. Put every question to the owner as a question. Scope: essentials first (D-001),
widened by D-053 and D-054. Search [docs/decisions/](../docs/decisions/README.md) (D-001 to D-091)
and #243 before asking anything. The owner's rules are in `.llm-rules/`; at most 3 helper agents.

## Where the work is

- **Working branch:** `feat/2026-09-21-linkspage-and-sweep` (push finished pieces, D-005). One pull
  request to `alpha` when everything below is done (D-016). Last code commit: `0f45681` (#158).
- **Done:** see the closed and commented issues and `CHANGELOG.md` → Unreleased.
- **In flight** (`.claude/worktrees/w<issue>`, branch `wip/launch-<issue>`, nothing committed):
  `w357` test sites for named people only (migration 057, seed 110, row A68) · `w349` cookie and
  privacy page facts (seed 111, row A69) · `w351` leftover account security (seed 112, row A70) ·
  `w322` legal-review list (`docs/LEGAL_REVIEW.md`; reviewed, to be corrected against the main line
  once the others have landed).

## Next, in order

#337 fix-list groups left over (`docs/ACCESSIBILITY_AUDIT_2.2.md`) · #354 steps 8–9 · #158 staff
page and sign-in setting (D-057, D-072) · #356 erasure wording · #364 zero domain limit · #321
spelling sweep (alone) · #318 install guide · #341 missing checks · #336 convert all code (last,
alone) · goals, requirements and plan documents and the documentation sweep (#315) · pull request,
then read the first GitHub run · rehearsal with the owner's old-database export.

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
  everything since #319; its allowance returns after 2026-11-30 23:15 (run it then).

## Last verified

1458 unit and 589 database tests, PHP 8.4, 8.5 and 8.6, MySQL 8.4 and MariaDB 11.4: all passed
(#158). On GitHub only the lint and database-import checks run on pushes. No page has been checked in the owner's browser.

## Waiting on the owner

The old database export (D-010) · outgoing e-mail with SPF and DKIM · security@go2my.link receiving
mail (D-059) · legal review (D-014) · Dreamhost folder and GitHub environment (`docs/DEPLOYMENT.md`,
"Owner set-up") · CAPTCHA keys · retiring the old database user (D-015) ·
`PRE_LAUNCH_CHECKLIST.md` rows A1 to A67 · a disk clean-up (about 87 GB free; about 50 old worktrees under `.claude/worktrees/`).
