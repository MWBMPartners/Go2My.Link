# 🗺️ Plan — the order of the remaining work

The order, and which model tier does which step. **It does not say where each item has got to**:
that is [the handoff](../.github/HANDOFF.md), and finished work is closed on the issue tracker and
listed in [CHANGELOG.md](../CHANGELOG.md). What "done" means is in [GOALS.md](GOALS.md).

Written 2026-12-01 from the handoff and the decision register. GitHub was not read, so check each
issue before starting it.

## Added 2026-12-01: install, upgrade and update (before launch, D-121, D-122)

The detailed plan, in 19 pieces with the tier for each, is
[plans/2026-12-01-install-upgrade-and-updater.md](plans/2026-12-01-install-upgrade-and-updater.md)
(issues #383 and #384; owner answers D-123 to D-129). The old installer is already gone, and the
code-rule conversion (#336) is finished (2026-12-16).

## 🧠 Tiers

| Step | Model (in Claude Code; use the nearest on other tools) | Effort |
|---|---|---|
| **G** Gather facts | Sonnet or Haiku (may run side by side) | Medium |
| **P** Analyse and plan | Opus, one at a time | High |
| **B** Build | Sonnet or Haiku; Opus only if genuinely complex | Medium |
| **R** Review | **A different AI system from the one that built it, for every change**: Claude Code's work by Codex, Codex's by a fresh Claude Opus helper; repeated until nothing blocks | High |

Since 2026-12-13 ([D-136](decisions/D-136-codex-review-only-before-a-new-version.md)) the Codex review
is done when a new version is ready to upload; until then **R** is a fresh Opus helper.

Every item below is: **G**, **P**, **B**, **R**, then all tests, one commit, push, issue comment.
A fresh Opus helper may also review Claude's work first, but does not replace the other system. If
the other system cannot run, say so, use the most independent reviewer available, and review the
change again when it is back. After 5 reviews that are still not clean, ask the owner. The rules are in
[working-rules.md](../.claude/memory/working-rules.md).

## 1️⃣ Before the pull request

| Order | Work | Issues | Notes |
|---|---|---|---|
| 1 | Erasure answers stay tied to their organisation | #379 | D-113 to D-116. **B** on Opus is reasonable: erasure destroys data |
| 2 | Security follow-ups | #372, #377, #376, #380, #369 | Can run beside 1 and 3 |
| 3 | More automatic checks | #341, #375 | D-117, D-118. The #375 timing test now measures processor time and compares medians (`wt/375-351`) |
| 4 | Wording on erasure | #356 | |
| 5 | Open follow-up | #373 | Read the issue; the repository does not describe it |
| 6 | Spelling sweep | #321 | Alone: it touches many files |
| 7 | Leaked-password follow-up | #351, point 1 | Built on `wt/375-351` (not yet reviewed); the Privacy Policy paragraph needs legal review (D-014) |
| 8 | Convert all code to the stricter writing rules | #336 | D-053. **Last of the code work, and alone.** **Done 2026-12-16:** the allowed list `.github/lint/house-style-baseline.json` is empty (every file under `web/`, `scripts/` and `tests/` passes), and the check (`php scripts/ci-house-style.php`) was kept as a gate that allows no problems, so the rules cannot slip back; the safe default, to be reversed only by a new owner decision. **P** splits it into small mechanical steps; **B** on Sonnet |
| 9 | Documentation sweep | #315 | Every `.md` file, in-app help, assistant notes, `openapi.yaml` against the code |
| 10 | Codex catch-up reviews still owed | | The handoff says from which commit |
| 11 | Browser check of the whole site | | Working rule 14. Includes the manual keyboard and screen-reader passes (#337) |

Also confirm, from the tracker, that every other "before launch" decision in
[the register](decisions/README.md) is closed. The "Where it is implemented" line in a decision
file is what was true when it was written, so it is not proof either way.

## 2️⃣ Pull request

| Order | Work | Who |
|---|---|---|
| 12 | Ask the owner, then open one pull request to `alpha` (D-016) | Owner approves |
| 13 | Read the first GitHub run and fix what it finds; switch each new check to blocking after its first clean run, except the speed measurements, which stay warnings (D-117) | **B**, **R** |
| 14 | GitHub settings: required checks, private vulnerability reporting, secret scanning ([CI_CHECKS.md](CI_CHECKS.md)) | Owner |

## 3️⃣ Install and launch

| Order | Work | Who |
|---|---|---|
| 15 | Practice run of the data move with the real old export (D-010; [INSTALL.md](INSTALL.md), Part 2) | Owner supplies the export; **P** reads the results |
| 16 | Legal review of the policy pages (D-014; [LEGAL_REVIEW.md](LEGAL_REVIEW.md)) | Owner |
| 17 | Hosting, upload secrets, e-mail with SPF and DKIM, security mailbox, anti-robot keys | Owner ([DEPLOYMENT.md](DEPLOYMENT.md), "Owner set-up") |
| 17b | Sessions in the database instead of files (#433, D-161): after the first release, before the full public launch | Opus plans, Sonnet builds |
| 18 | Promote `alpha` → `beta` → `release-candidate` → `main` | Owner decides when |
| 19 | Install, move the data, switch `g2my.link` ([INSTALL.md](INSTALL.md), Parts 3 to 6) | Owner, following the runbook |
| 20 | Retire the old database user, switch on timed jobs and the clean-up (INSTALL Part 7) | Owner |
| 21 | Work through every launch-blocking row of [the checklist](../PRE_LAUNCH_CHECKLIST.md) | Owner |

Steps 15 to 17 do not depend on the code work and can start now.

## 4️⃣ After launch

Not ordered yet; **P** and the owner order it then.

- The rest of the build programme: staff screens for plans and prices, and LinksPage features
  (`.claude/programme/build-plan.json`; deferred by D-001). Re-check each item against the code
  first, because later work changed some of the same ground.
- Asking people to accept new Terms again (#378, D-110).
- Advanced redirects (#51 to #56), SIGNula sign-in (#34 to #37), payments (#57 to #60), more
  languages (#71).
- Rewriting git history to remove a personal name, only after asking the owner again
  ([HISTORY_REWRITE_PLAN.md](HISTORY_REWRITE_PLAN.md)).

When all of sections 1 to 3 have landed, end this file with one line saying so and move it to
`docs/history/`.
