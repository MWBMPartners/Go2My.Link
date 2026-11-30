# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-11-30. Current state only; overwrite it, keep it to about one screen. Older notes:
[docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).

## Goal

Carry on without stopping until the first version can be installed and launched, with the old data
moved across. Put every question to the owner as a question. Scope: essentials first (D-001),
widened by D-053 and D-054. Search [docs/decisions/](../docs/decisions/README.md) (D-001 to D-099)
and #243 before asking anything. The owner's rules are in `.llm-rules/`; at most 3 helper agents.

## Where the work is

- **Working branch:** `feat/2026-09-21-linkspage-and-sweep` (push finished pieces, D-005). One pull
  request to `alpha` when everything below is done (D-016). Last code commit: `d3b95fb` (#364). Landed today: #357, #349, #351, #364, #322.
- **Done:** see the closed and commented issues and `CHANGELOG.md` → Unreleased.
- **In flight** (`.claude/worktrees/`, nothing committed there):
  `w337b` (#337 remaining groups, D-093, D-094; seed 113, row A71; review fixes being made) ·
  `w354b` (#354 steps 8–9, D-097, D-098; seed 114, row A72; review fixes being made) ·
  `w366` (#366 data download, D-096; seed 115, row A73; review fixes being made).
  Each needs: fixes checked by an Opus reviewer, merge, full tests, commit, push, issue comment.
  When #354 lands, correct the old theme-button text in `.claude/memory/patterns.md` and `MEMORY.md`.
- **Next free numbers:** seed 116, migration 058, checklist A74, decision D-100.

## Next, in order

#368 30-day sign-in set by a global administrator (D-099; plan with Opus first) · #365 old accounts
accept the Terms at next sign-in (D-095) · #158 staff page and sign-in setting (D-057, D-072) ·
#367 privacy wording mismatches · #356 erasure wording · #321 spelling sweep (alone) · #318 install
guide · #341 missing checks · #351 point 1 (leaked passwords) · #336 convert all code (last, alone) ·
goals, requirements and plan documents and the documentation sweep (#315) · pull request (ask the
owner first), then read the first GitHub run · rehearsal with the owner's old-database export.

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

1489 unit and 612 database tests, PHP 8.4, 8.5 and 8.6, MySQL 8.4 and MariaDB 11.4: all passed
(#364). On GitHub only the lint and database-import checks run on pushes. No page has been checked in the owner's browser.

## Waiting on the owner

The old database export (D-010) · outgoing e-mail with SPF and DKIM · security@go2my.link receiving
mail (D-059) · legal review (D-014) · Dreamhost folder and GitHub environment (`docs/DEPLOYMENT.md`,
"Owner set-up") · CAPTCHA keys · retiring the old database user (D-015) ·
`PRE_LAUNCH_CHECKLIST.md` rows A1 to A70 · a disk clean-up (about 87 GB free; about 50 old worktrees under `.claude/worktrees/`).
