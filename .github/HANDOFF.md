# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-12-01, at a pause point. Current state only; overwrite it. Older notes:
[docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).

## Goal

Get the first version ready to install and launch, with the old data moved across. Put every
question to the owner as a question, naming the records, what happens today and what each choice
leaves. Search [docs/decisions/](../docs/decisions/README.md) (D-001 to D-130) and #243 before
asking anything. The owner's rules are in `.llm-rules/`; at most 3 helper agents at once.

What done means: [docs/GOALS.md](../docs/GOALS.md). What must be in place:
[docs/REQUIREMENTS.md](../docs/REQUIREMENTS.md). Order of the work:
[docs/PLAN.md](../docs/PLAN.md). Wizard and updater:
[docs/plans/2026-12-01-install-upgrade-and-updater.md](../docs/plans/2026-12-01-install-upgrade-and-updater.md).

## Where the work is

- **Working branch:** `feat/2026-09-21-linkspage-and-sweep`, worked on locally as `work/2026-11-27`
  in `.claude/worktrees/main-line`. Push finished pieces there (D-005). One pull request to `alpha`
  when everything is done (D-016; ask the owner first). Nothing has been merged to `alpha`.
- **Last code commit:** `48492dc` (#379), pushed; this handoff is committed on top of it.
- **Landed 2026-11-30 and 2026-12-01:** #357, #349, #351 (points 2–5), #364, #322, #337, #354,
  #367, #366, #318, #368, #374, #371, #365, #158, #341, #375, #315, #372, #376, #377, #380, #382, #379.

## Unfinished work (not committed; it exists only on this Mac)

Folders are under `.claude/worktrees/`. Their changes are staged there at most. Do not remove,
reset or reuse these folders.

| Folder (branch) | What | State at the pause | To finish |
|---|---|---|---|
| `w351b` (`wt/351-leaked`) | #351 point 1: refuse leaked passwords (D-120); seed 125, row A83 | Finished and staged (29 files). Reviewed twice by Opus (nothing blocking). Fixes made after that (own connection code with a 3-second limit, hidden sensitive values, limits on password change and reset, breach-page guidance, test runner safety) passed the helper's full test run (1666 unit, 675 database) but are **not reviewed**. The real leaked-password service has never been contacted (row A83) | Opus review of those fixes (including which rate limit the breach guidance should name), merge (seed lists and counts will clash), run all tests, commit |
| `w383a` (`wt/383-w1`) | #383 piece W1: new SQL reader and runner (`web/_functions/setup/sql_runner.php`; nothing uses it yet) | Built and staged; the builder's full test run passed. Not reviewed; no changelog entry | Opus review, merge. For W3/W4: apply the session settings of `schema/000_create_database.sql` on every new connection, and store the runner's `resumeAt` |
| `w384u` (`wt/384-u1`) | #384 pieces U1 and U2: version and signature checks (`web/_functions/version.php`, `update_keys.php` with no key yet, `update_verify.php`) | Built and staged; unit tests passed. Not reviewed; no changelog entry. `G2ML_VERSION` is set to `1.0.0-rc.1` as a stand-in (the owner has not chosen it) | Opus review, merge. U3 must write manifests with `g2ml_updateCanonicalJson()`. Ask the owner about signing with both keys while moving to their own key |

If a helper was cut off by the pause, read what is in its folder against its brief in the plan or
issue before trusting it, and finish it with a new helper.

## Next, in order

1. Finish the three folders above.
2. Wizard and updater (#383, #384), in the plan's order: W2, W3, W4 (Opus for W2 and W4), then
   W5–W10 and U3–U8. Owner answers: D-123 to D-129. The release signing key is kept by GitHub at
   first, later by the owner (D-125), so key changing must work from the start.
3. Small follow-ups: #356 erasure wording (needs the lawyer's view) · #373 · #370 · #378 (after
   launch) · #381 and #324 (inside W7b) · #385.
4. #321 spelling sweep (on its own, nothing else in flight).
5. #336 convert all code to the owner's rules (last, on its own; leave out the old installer).
6. Documentation sweep, then ask the owner and open the one pull request to `alpha`; read the first
   GitHub run (the #341 jobs have never run; D-117).
7. Rehearse the install with the owner's old-database export (D-010).

**Next free numbers:** seed 127, migration 060, checklist A85, decision D-131. (Seed 125 and row A83
belong to `w351b`.)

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
