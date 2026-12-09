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

1. **Fix pass for the review findings on `28feab3`** (Sonnet builder; edits to `ledger.php`,
   `sql_runner.php`, `steps.json`, `steps_manifest.php`, migration/schema 060, their tests, and
   `docs/privacy/data-inventory.md`). The Opus reviews found, and this pass was to fix:
   - **W3:** a run that lost the lock can still write the ledger (make writes conditional on holding the
     lock, in the same statement); ledger/lock writes inside a step's open transaction vanish (needs a
     separate autocommit connection, plus a guard); the "cleared on erasure" comment on
     `appliedByUserUID` and `startedByUserUID` is untrue (say the number is kept; add inventory rows);
     message-cleaning gaps; `RecordStart` can reset a finished row; `runLockAcquire` can hide an error as "held".
   - **W1:** classifier misses quoted `@variables` and `LAST_INSERT_ID()`/`ROW_COUNT()` etc; a stateful list
     can be resumed half-way; a failed stateful run leaves its transaction open (needs ROLLBACK); executable
     comments (`/*!99999 … */`) and backticked lock functions mis-read; `USE` counts as stateless; header not honest.
   - **W2:** probe for migration 019 true when the step stopped half-way (needs an `indexColumn` check);
     probe for 013 cannot see its last UPDATE; migration 044 appears twice so `after` names are ambiguous.
   After it: run unit suite, then ledger + sql_runner integration, then the full integration suite on MySQL 8.4
   and MariaDB 11.4 (all must end 0 failed), then an Opus re-check of the fixes only.
2. **#383 W4 plan engine** (Opus builder): `web/_functions/setup/plan_engine.php`,
   `tests/unit/plan_engine_test.php`, `tests/integration/plan_engine_test.php` (new). Detects fresh /
   adoptable / tracked / test-copy databases, adopts by probes, builds the plan per mode, runs steps in a
   ~20 s budget under the run lock, never auto-runs data-move or action steps. Needs: its tests run, a fresh
   install through the engine matching the command-line import, full integration 0 failed, then Opus review.
   It depends on the ledger signatures (kept backward compatible).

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
