# 🤝 HANDOFF — Go2My.Link

**Updated:** 2027-01-02. Current state only; overwrite it.
Older notes: [docs/history/HANDOFF-up-to-2026-11-29.md](../docs/history/HANDOFF-up-to-2026-11-29.md).
**Every AI tool reads this file** (start at [AGENTS.md](../AGENTS.md)).

## Goal

First version ready to install and launch, then connect our own apps (#443, D-163). Owner's decisions:
[docs/decisions/](../docs/decisions/README.md) (to D-178) and #243. Rules: `.llm-rules/` (3.8.0),
[working-rules.md](../.claude/memory/working-rules.md).

## Where the work is

- **Branch:** `work-in-progress` (the one working branch). Pushed to `ce35a65`; all GitHub checks green.
  Newer commits are local until the next batch push.
- **Next pull request into `alpha`:** only after all pre-launch building (D-175). Merging needs a separate yes.
- **Landed on 2027-01-02, reviewed by Opus:** checks fixed (incl. `js-yaml` 4.3.3), warning-only checks now
  block (D-117), rules copy 3.8.0, #460, #466, #467, #459, #458, #397, #395, #313.
- Commit with `G2ML_ALLOW_COMMIT=1`, push with `G2ML_ALLOW_PUSH=1`. Run all checks on this Mac first, and
  push finished work in batches, to save GitHub minutes.

## In flight (worktrees under `.claude/worktrees/`)

- `webrisk-448`: dangerous-link check (D-176), migration 069, seed 148. Review found two faults; being fixed,
  then needs a re-check. The organisation fallback address and hand-typed LinksPage links must be checked too.
- `limit-464`: faster 24-hour count, then the exact limit (D-177), migration 070. Built on top of `webrisk-448`.
- `dash-303`: #303, #307, #304, part of #305, seed 149.

## Next

1. Review and combine the three above.
2. #391 and #404 (old-data move; #404 needs facts before a question), #431, #445, #385.
3. Documentation sweep (#315-style; includes the leftover points in #466's comment, `docs/PLAN.md`,
   `docs/GOALS.md`), whole-site browser check, Codex review (D-136), then ask about the pull request.
4. Just before that pull request, the owner switches off CodeQL "default setup" (D-167). Merge `alpha`
   into `work-in-progress` once #470 is in `alpha`.

## Waiting on the owner

- By about **2027-01-13**: switch off trial security features that would cost money (D-145, D-158).
- Disk: approve removing 3 finished copies (`agent-aad3523370796bbd6`, `codex-rv`, `main-line`, about 105 MB).
- Review rounds: the project says ask after 5, rules 3.8.0 say 3 and only serious faults (not yet asked).
- CodeQL setup (above); accept the 0BSD licence (#445); `AUTOMERGE_TOKEN`, `BACKPORT_TOKEN` (D-149); signing
  key and `release` environment (D-125); legal review (D-014); hosting, e-mail, Google Web Risk project and
  key, #361 live set-up; wizard rehearsal (D-178); keyboard and screen-reader test (#337); API test page
  tried by hand.

**Next free numbers:** decision D-179, migration 071, seed 150.

## Not tested anywhere

The real host; the real data; a screen reader or keyboard-only pass (#337). The database dump on the
owner's computer is real customer data: never print, copy or commit a row.
