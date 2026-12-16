# 🤝 HANDOFF — Go2My.Link

**Updated:** 2026-12-16. Current state only; overwrite it.
Older notes: [docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).

## Goal

First version ready to install and launch, old data moved across. Ask the owner in plain words;
search [docs/decisions/](../docs/decisions/README.md) (D-001 to D-161) and #243 before asking.
Rules: `.llm-rules/`; at most 3 helper agents at once. Done means [docs/GOALS.md](../docs/GOALS.md);
needs [docs/REQUIREMENTS.md](../docs/REQUIREMENTS.md); order [docs/PLAN.md](../docs/PLAN.md).

## Where the work is

- **Branch:** `feat/2026-09-21-linkspage-and-sweep` (work here directly). Nothing is on `alpha`; one pull
  request later (D-016), only when the owner says. Overrides on this branch: commit with `G2ML_ALLOW_COMMIT=1`,
  push with `G2ML_ALLOW_PUSH=1`. Never push `alpha`, `beta`, `release-candidate` or `main`.
- **The repository is PUBLIC** (D-153); the owner makes it private later (D-154, #427).
- **GitHub checks are watched after every push.** Pushing again cancels the run in progress, so batch pushes.
  CI on this branch was red from about 17:45 on 2026-12-15 (PHPStan, then two unit tests that depended on the
  server's `php.ini` and time zone data, then the secret scan); all fixed, first fully green run was `1dd73bd`.
  Stylelint and the W3C Nu checker are "warning only" and report findings (BrandKit `alt` text, one
  `calc(var(...))` value, about 190 CSS style points): not yet an issue; open one.

## Done since the last handoff

- Updater, docs, #379, #375, #351 point 1, #341, #321: done (see PLAN.md).
- **#336 (the stricter writing rules in all code) is converted everywhere:** every file under `web/`, `scripts/`
  and `tests/` is at zero problems; `.github/lint/house-style-baseline.json` is empty (total 0). The check
  `php scripts/ci-house-style.php` stays as a zero-allowance gate (decision to keep it rather than delete it:
  safe default, recorded as applied from the owner's principles; D-053 itself is unchanged).
- Opus reviewed every piece; PHPStan fixes were reviewed. Documentation sweep (#315) done (CI green on `e9b9f07`); #351 points 2 to 5 were already fixed.
- **Whole-site browser check run locally (Edge, throwaway copy):** public pages and 34 signed-in dashboard pages, seven widths, no sideways scroll, no console errors, no debug text. Only finding: the API manual page's accessibility (new issue). NOT RUN: dark mode on the dashboard, keyboard-only and screen-reader passes (#337), real hosting. Next free seed is 140 (139 is the session cookie wording, #369).

- **#369 (sessions only when needed, D-159, D-161) built on branch `feat/369-sessions`, NOT yet reviewed or merged:** code, unit tests, a database test over a web server and seed 139 are in; sign-in and the keep-me-signed-in cookie are covered by unit tests only (no browser run yet). The decision files say "in progress"; where D-159 is implemented is `web/_functions/session.php`, `web/_includes/page_init.php` and `web/Go2My.Link/public_html/api/consent/index.php`.

## Next, in order

1. Collect the T4/T5 review, merge its fixes, push; check the GitHub run is green.
2. Close out #336: comment on the issue, CHANGELOG line, `patterns.md` and `docs/CI_CHECKS.md` say the baseline
   is empty (not "shrinking"). Open an issue for the Stylelint/Nu findings. Do not edit D-053; if the owner
   wants the check deleted instead, that is a new decision.
3. #351 other points, #369 (left open), #315 documentation sweep (every `.md`, in-app help, `openapi.yaml`
   against the code), Codex review from `cff6d78` when ready to upload (D-136), whole-site browser check
   (working rule 14, includes #337 keyboard and screen-reader passes).
4. Then ask the owner before the single pull request to `alpha`; afterwards close the fixed issues
   (#372, #376, #377, #375, #356, #373, #379, parts of #380, #321, #336) and label them done.
5. Do not remove the older worktrees in `.claude/worktrees/` (`w351b` leaked passwords #351; `w384u` and branch
   `backup/384-u1u2-from-w384u` updater work) without approval.

## Waiting on the owner

Save `AUTOMERGE_TOKEN` and `BACKPORT_TOKEN` (D-149); make the signing key and `release` environment (D-125) and
put the public key in `update_keys.php`; legal review (D-014) of all new wording (seeds 129, 134 to 137, Privacy
paragraphs); what happens after the 30-day security-feature trial (D-145); hosting, e-mail and #361 live set-up;
the "G2My.link" spelling on the G2My landing page; the `#379` "keep without organisation" point; #427 when
making the repository private.

**Next free numbers:** decision D-157, migration 063, seed 138.

## Not tested anywhere

The real Dreamhost host; the real 2026-12-08 data; any page in a browser or with a screen reader; PHP 8.5/8.6
database runs (CI runs the integration tests there); the real Nu checker and Stylelint locally. The dump on the
owner's Desktop is real customer data: never print, copy or commit a row.
