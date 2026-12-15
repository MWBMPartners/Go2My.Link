# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-12-14. Current state only; overwrite it.
Older notes: [docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).

## Goal

First version ready to install and launch, old data moved across. Ask the owner in plain words;
search [docs/decisions/](../docs/decisions/README.md) (D-001 to D-147) and #243 before asking.
Rules: `.llm-rules/`; at most 3 helper agents at once. Done means [docs/GOALS.md](../docs/GOALS.md);
needs [docs/REQUIREMENTS.md](../docs/REQUIREMENTS.md); order [docs/PLAN.md](../docs/PLAN.md).
Wizard and updater: [docs/plans/2026-12-01-install-upgrade-and-updater.md](../docs/plans/2026-12-01-install-upgrade-and-updater.md).
Old-data import: [docs/plans/2026-12-08-installer-live-import-from-old-database.md](../docs/plans/2026-12-08-installer-live-import-from-old-database.md).

## Where the work is

- **Branch:** `feat/2026-09-21-linkspage-and-sweep` (work here directly). Nothing is on `alpha`; one pull
  request later, only when the owner says.
- **Last reviewed code:** W5, merged after `f6b75cc`.
- **The owner's overrides** (this feature, this branch only): commit with `G2ML_ALLOW_COMMIT=1`, push with
  `G2ML_ALLOW_PUSH=1`. Never push `alpha`, `beta`, `release-candidate` or `main`.

## In flight

- **U8 (Updates screen, #384) is built and NOT yet reviewed:** branch `wt/384-u8` (from `1e95470`), seed 131, page
  `/staff/updates`, route marker check in `scripts/sftp-deploy.sh`. Never looked at in a browser. Needs an Opus review,
  then merging into the working branch.
- **API manual (D-152):** its Copy menu is hidden and Redoc's logo is blocked; seed `129` goes with it (#421).

- **Code scanning alerts fixed on all four branches** (#412 to #415, merged 2026-12-14 with the owner's approval,
  after billing was fixed). Checks after the merges all passed; no open code, secret or Dependabot alerts.
  The temporary folders and branches used for those fixes were removed with the owner's approval.
- **Security automation is on `main`** and all four branches have their library lists and merge rules (#418,
  #422 to #426, merged 2026-12-14 with approval; D-148, D-150). Still to do: the owner saves the access key
  (D-149, steps in `docs/SECURITY_AUTOMATION.md`); until then nothing merges itself reliably. The weekly scan
  keeps failing until newer code reaches those branches (#417, #420). Also open: #419, and #421 (fixed on the
  working branch: manual on Redoc 3, console on Swagger UI 5.36.0; D-151, D-152).
- **The repository is PUBLIC** and stays so (D-153, replacing D-142's "private"). The owner will make it private later (D-154); what must
  change first is tracked in the issue opened that day.
- **A 30-day trial of GitHub's paid security features is on** (D-145, from 2026-12-14): CodeQL default setup,
  secret scanning, push protection. What happens at the end is not decided.
- The backport workflow fix is on `main` (pull request #411).
- Merged and reviewed by Opus: CueRCode's requests #358 to #363 (migration 062, seed 128). #361's live set-up is
  not done: it needs the real site (steps in `docs/DEPLOYMENT.md`).
- Done: D-140 and D-144, moved links with no person go to their organisation's administrator (#405).
  Reviewed by Opus; the delete-one-link fix in My Links has not had its own review.
- Merged and reviewed by Opus: the upgraded-equals-fresh test (W10, #383; differences left on #410).
- Merged and reviewed by Opus: upgrade screens (W7c; points on #409), database backups (W6), release
  signature checks and release scripts (U2, U3; points on #384). The release key file is empty until the owner
  makes a key (D-125), so every release is refused.
- The wizard's guess limits could be beaten by guesses sent together; fixed in `1a2f65e` (#408).
- Done and reviewed by Opus: maintenance mode (W5, `d9a45bf`; smaller points #409) and the updater's version
  handling (U1; points for U2 to U5 are on #384). Earlier unreviewed U2 work is saved on the local branch
  `backup/384-u1u2-from-w384u`.
- Done and reviewed by Opus: W8 with L7, the old-data stage in the wizard (`54f8524`; smaller points #407).
- Done and reviewed by Opus: plan engine (#383 W4), wizard access (W7a, D-137), first install through the
  wizard (W7b; `install/` removed), and the fixes that let the real export move (#402, #403, D-138).
- Practice move of the 2026-12-08 export: all counts pass on MySQL 8.4 (not tried on MariaDB since the
  fix). Never reuse a database moved by code older than `54dc54a`.
- Answered 2026-12-14: D-140 (45 links) and D-141 (site stays closed). The two cautious data-move choices
  (old `[default]` administrator becomes an ordinary user; its short address becomes an extra one) still stand.
- Smaller findings: #397, #398, #399, #400, #401, #404, #406, #407, #409.

## Next, in order

0. W9 (upgrade-step banner, daily error-log row, `.g2ml-build`, seed 130) is reviewed and pushed (#383).
   U4 (release workflow, #384) is built and fixed after one review: worktree `agent-a92ea3dc9b484abd7`, branch
   `wt/384-u4`, commit 21ae6e7; it needs a second review, then merging into the working branch.
1. U1 to U8 are merged on the working branch (#384). The updater documents (docs/UPDATES.md and others, D1/L9) are merged. Left in the updater: the browser check of the Updates screen, and the tracker points in the #384 comments. The local test images g2ml-php:*-test were built without the zip extension, so the update tests (U6, U7, U8) SKIP in them; the Dockerfile now adds zip, but the old images must be deleted and rebuilt to run those tests (needs the owner's approval). Then the pre-release list in [docs/PLAN.md](../docs/PLAN.md).
2. Codex review only when a new version is ready to upload (D-136), covering everything from `cff6d78`.
3. The older unfinished worktrees in `.claude/worktrees/` (`w351b` leaked passwords #351; `w384u` update
   checks #384) are still there, unmerged, unreviewed. Do not remove or reset them.

**Next free numbers:** decision D-153, migration 063.

## Not tested anywhere

The real Dreamhost host; the real 2026-12-08 data and timings; any wizard screen in a browser; the hidden password
prompt; the full two-server matrix for the latest gate fixes on every pair. The dump on the owner's Desktop is
real customer data: never print, copy or commit a row.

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

On this Mac, 2026-12-14, at `3965845`: 2112 unit tests (PHP 8.4, 8.5, 8.6) and 857 database tests (the same
three, each with MySQL 8.4 and MariaDB 11.4): all passed. The later one-line workflow fix (`7fa5656`) passed the
unit tests only. On GitHub only the lint and database-import checks run on pushes. No page has been
checked in the owner's browser, on a real server, or with real outside services.

## Waiting on the owner

access token for self-merging updates · The old database export (D-010) · outgoing e-mail with SPF and DKIM · security@go2my.link receiving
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
