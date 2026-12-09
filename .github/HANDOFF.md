# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-12-09, written in a hurry before a system reboot. Current state only; overwrite it.
Older notes: [docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).

## Goal

First version ready to install and launch, old data moved across. Ask the owner in plain words;
search [docs/decisions/](../docs/decisions/README.md) (D-001 to D-135) and #243 before asking.
Rules: `.llm-rules/`; at most 3 helper agents at once. Done means [docs/GOALS.md](../docs/GOALS.md);
needs [docs/REQUIREMENTS.md](../docs/REQUIREMENTS.md); order [docs/PLAN.md](../docs/PLAN.md).
Wizard and updater: [docs/plans/2026-12-01-install-upgrade-and-updater.md](../docs/plans/2026-12-01-install-upgrade-and-updater.md).
Old-data import: [docs/plans/2026-12-08-installer-live-import-from-old-database.md](../docs/plans/2026-12-08-installer-live-import-from-old-database.md).

## Where the work is

- **Branch:** `feat/2026-09-21-linkspage-and-sweep` (work here directly). Nothing is on `alpha`; one pull
  request later, only when the owner says.
- **Last reviewed-and-pushed code commit:** `28feab3` (#383 W1 SQL runner, W2 `steps.json`, W3 ledger and
  run lock). Old-data import libraries and the access gate (D-134, D-135, #389) are pushed and tested;
  no wizard screen uses them yet.
- **The owner's overrides** (this feature, this branch only): commit with `G2ML_ALLOW_COMMIT=1`, push with
  `G2ML_ALLOW_PUSH=1`. Never push `alpha`, `beta`, `release-candidate` or `main`.

## IN FLIGHT AT THE REBOOT — the working tree held UNREVIEWED, UNTESTED, half-done edits

They were committed as one "WIP" commit just so nothing is lost. **Do not trust them until re-tested.**
Two helpers were working at the same time; the reboot stopped both. Check each against its brief:

1. **Fix pass for the review findings on `28feab3`: FINISHED by the builder, not yet re-checked by Opus.**
   All W1, W2 and W3 findings are fixed, with tests (it did not commit; the edits are in `93cacb8`/`4ff51bb`).
   Tests it ran: unit 1984 pass, 1 fail (the "#158 query readers" test, because W4's new
   `plan_engine.php` query on `tblTranslations` is not registered there); `ledger_test` 16/16 and
   `sql_runner_test` 22/22 on MySQL 8.4 and MariaDB 11.4 (PHP 8.4); full database suite on 8.4 had 2 fails
   on MySQL and 1 on MariaDB (W4's "steps that were cut off are run again" test, expected 'run' got 'skip';
   plus a one-off "installer: finishing writes the credentials files" on MySQL that passed alone).
   NOT RUN: PHP 8.5/8.6 database suites, `scripts/test-two-server.sh`, 8.6 unit run.
   Differences to know: 013's probe uses a new `noRow` check instead of being made rerunnable (its final
   UPDATE is NOT a no-op the second time); `RecordStart` refuses done/baseline/adopted rows unless
   `$reRunnable` is true; message cleaning cuts text after any apostrophe.
   **W4 must add** to `g2ml_planProbeCheck`: `indexColumn` (use `g2ml_stepsIndexColumnQuery()`, holds when
   count above 0) and `noRow` (reuse `g2ml_planRowValueQuery()`, holds when count is 0).
   Next: Opus re-check of these fixes only, then commit properly.
2. **#383 W4 plan engine: BUILT and tested, NOT reviewed.** `web/_functions/setup/plan_engine.php` plus unit
   and integration tests, docs in `docs/DEPLOYMENT.md` ("The plan engine") and CHANGELOG. It already handles the
   `indexColumn` and `noRow` probe checks. Tests run by its builder: unit 1986 pass (PHP 8.4, 8.5, 8.6); lint
   0 problems; plan-engine database tests 11/11 on MySQL 8.4 and MariaDB 11.4; full database suite on PHP 8.4
   798 pass, 0 fail on both engines. NOT RUN: database suites on PHP 8.5/8.6, `scripts/test-two-server.sh`.
   Because the review-fix pass (item 1) and W4 were built together, the 798/0 run also covers item 1's code,
   which clears item 1's earlier two database failures (on PHP 8.4 only).
   Next: Opus review of W4 and of the item 1 fixes together, then Codex.
   Side finding: `tests/integration/signin_length_test.php` lines 875 and 881 print an
   "Undefined array key error" warning but pass; open an issue.

Known small follow-ups to open as issues if not already: clearing/keeping user numbers on erasure (decide), W1
scan gaps (`MODIFY`/`CHANGE`, `KILL`), `VALUES()` deprecation, `stepID` collation.

## Next, in order

1. Finish and verify the two in-flight items above; commit properly (replace the WIP state), push.
2. W7a (wizard access, Opus), W7b (install mode on the engine), then W8 with L7 (the old-data stage; call
   `g2ml_oldImportAllowed()` before every import step). Then W5, W6, W7c, W9, W10, U1–U8, docs (D1, L9).
3. Codex (different-AI) review of all of this is **still owed**; only Opus reviews have been done.
4. The older unfinished worktrees in `.claude/worktrees/` (`w351b` leaked passwords #351; `w384u` update
   checks #384) are still there, unmerged, unreviewed. Do not remove or reset them. `w383a` (W1) is now superseded by `28feab3`.
5. Open issues from this work: #391, #392, #393, #394, #395, #396.

**Next free numbers:** decision D-136, migration 061.

## Not tested anywhere

The real Dreamhost host; the real 2026-12-08 data and timings; any wizard screen; the hidden password
prompt; the full two-server matrix for the latest gate fixes on every pair. The dump on the owner's Desktop is
real customer data: never print, copy or commit a row.

## Reviews owed

- **Codex** (a different AI system must review Claude's work). Done: two catch-up reviews, and their
  findings fixed. A third, of `cff6d78..496cd9a`, stopped at the usage allowance: resume session
  `01a22fea-e6c1-7170-a36d-eb39f660b512` after 2026-12-01 14:23, from `.claude/worktrees/codex-rv`
  (checked out at `496cd9a`), with `codex exec resume -c sandbox_mode="read-only"
  -c model="gpt-6-astra" <session> "<prompt>"`. The first limit was about 04:47 that day; the
  owner's rule allows resuming for 12 hours, after that ask the owner. Then review `496cd9a..HEAD`.
- Commit messages say where a change is not yet reviewed.

## Issues and records

- **Many fixed issues are still open** on GitHub (each has a comment naming the commit). They are on
  the working branch only. Closing them, and labelling them done, is still to do: ask the owner
  whether to close now or when the pull request merges.
- Open questions not yet put to the owner are in comments on #379, #365 and #366's legal box (#322).
- `docs/privacy/data-inventory.md` and `docs/LEGAL_REVIEW.md` feed the legal review.

## How to work

- Build with a helper in its own worktree; review with an **Opus** helper until nothing blocking
  (after 5 unclean rounds, ask); then merge: in the worktree `git add -A`, then
  `git diff --cached --binary` applied in `main-line` with `git apply --3way --index`.
- Seed, migration and checklist lists and counts clash on merge: keep both sides (D-055). Counts are
  checked by `tests/unit/unfinished_controls_test.php`. Always run every test after merging.
- Tests: `sh .claude/programme/run-tests.sh all` with its own `G2ML_TEST_DB_CONTAINER` and
  `G2ML_TEST_NET` (needs Docker; never start or stop it without asking). Failure details are in
  `/tmp/<container>_*.txt`.
- Then `sh scripts/sync-ai-context.sh`, CHANGELOG, commit (`G2ML_ALLOW_COMMIT=1`), push
  (`G2ML_ALLOW_PUSH=1`) to the working branch, comment on the issue.
- Each decision: one new file in `docs/decisions/` plus a README row and an issue comment; the
  register test checks that a replaced or narrowed record's status names the new one.

## Last verified

On this Mac, at `48492dc` on 2026-12-01: 1678 unit tests (PHP 8.4, 8.5, 8.6) and 716 database tests (the same three, each with MySQL 8.4 and MariaDB 11.4): all passed. On GitHub only the lint and database-import checks run on pushes. No page has been
checked in the owner's browser, on a real server, or with real outside services.

## Waiting on the owner

The old database export (D-010) · outgoing e-mail with SPF and DKIM · security@go2my.link receiving
mail (D-059) · legal review (D-014, `docs/LEGAL_REVIEW.md`) · Dreamhost folder and GitHub
environment (`docs/DEPLOYMENT.md`, "Owner set-up") · anti-robot keys (staff page
`/staff/captcha`) · retiring the old database user, only at the end of the move (D-015) · the release
signing key (D-125, when #384 is built) · GitHub settings in `docs/CI_CHECKS.md`, including CodeQL ·
`PRE_LAUNCH_CHECKLIST.md` rows A1 to A84 · whether to delete this session's leftovers (temporary
folder about 1.6 GB, and finished worktrees under `.claude/worktrees/`, about 31 MB each; nothing has
been deleted).

## Disk cleanup done 2026-12-09

Removed only rebuildable test leftovers: 53 orphaned MySQL/MariaDB test-data Docker volumes (made from
2026-11-28 on, attached to no container) and the unused Docker build cache (about 6 GB). Kept: the
owner's `g2ml-local-*` containers, three older orphan volumes, `meedyadl-review-*` and other projects'
volumes, the central Cache and Staging folders (12 GB and 53 GB, not this project's to clear), and all
`.claude/worktrees/` (2.1 GB, holds unfinished work). Candidates still waiting for the owner's decision:
those Cache/Staging folders and the other volumes.
