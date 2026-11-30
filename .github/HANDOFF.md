# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-11-30. Current state only; overwrite it, keep it to about one screen. Older notes:
[docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).

## Goal

Carry on without stopping until the first version can be installed and launched, with the old data
moved across. Put every question to the owner as a question. Scope: essentials first (D-001),
widened by D-053 and D-054. Search [docs/decisions/](../docs/decisions/README.md) (D-001 to D-105)
and #243 before asking anything. The owner's rules are in `.llm-rules/`; at most 3 helper agents.

## Where the work is

- **Working branch:** `feat/2026-09-21-linkspage-and-sweep` (push finished pieces, D-005). One pull
  request to `alpha` when everything below is done (D-016; ask the owner first). Last code commit:
  `98b2a12` (#366). Landed 2026-11-30: #357, #349, #351, #364, #322, #337, #354, #367, #366.
- **In flight** (`.claude/worktrees/`, nothing committed there):
  `w368` 30-day sign-ins (D-099 to D-101; seed 116, migration 058, row A74; fixing an Opus review
  and the three findings of Codex run 1, including: calling `/api/v1` signs a browser out, and test
  site e-mails lead to a page testers cannot pass) ·
  `w318` install guide (#318, D-102 to D-105; second review round being fixed) ·
  `w374` anti-robot settings page (#374; seed 118, row A76).
  Each needs: fixes checked by an Opus reviewer, merge, full tests, commit, push, issue comment.
- **Codex catch-up:** run 1 (security) done; run 2 (data, migrations, test copies) running.
  Findings go to issues or fixes.
- **Next free numbers:** seed 119, migration 059, checklist A77, decision D-106.

## Next, in order

#365 old accounts accept the Terms at next sign-in (D-095; after #368) · #158 staff edit/reset page
and sign-in setting (D-057, D-072) · #356 erasure wording · #371 test-copy export files · #373,
#369, #370, #372 small follow-ups · #321 spelling sweep (alone) · #341 missing checks · #351 point 1
(leaked passwords) · #336 convert all code (last, alone) · goals, requirements and plan documents and
the documentation sweep (#315) · pull request, then read the first GitHub run · rehearsal with the
owner's old-database export.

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

1551 unit and 616 database tests, PHP 8.4, 8.5 and 8.6, MySQL 8.4 and MariaDB 11.4: all passed
(#366). On GitHub only the lint and database-import checks run on pushes. No page has been checked in the owner's browser.

## Waiting on the owner

The old database export (D-010) · outgoing e-mail with SPF and DKIM · security@go2my.link receiving
mail (D-059) · legal review (D-014) · Dreamhost folder and GitHub environment (`docs/DEPLOYMENT.md`,
"Owner set-up") · CAPTCHA keys · retiring the old database user (D-015) ·
`PRE_LAUNCH_CHECKLIST.md` rows A1 to A75 · a disk clean-up (free space swung between 5 and 57 GB on 2026-11-30; about 50 old worktrees under `.claude/worktrees/`).
