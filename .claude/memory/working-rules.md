# 🧭 Standing working rules — Go2My.Link

> **Who this is for:** any AI coding assistant working on this repository (Claude Code, Codex,
> or whatever comes next) and any person working alongside them.
> **Why it lives in the repository:** the owner keeps the same rules machine-wide in
> `~/.claude/CLAUDE.md` (which `~/.codex/AGENTS.md` links to), but that file only exists on the
> owner's own computers. This copy travels with the code, so the rules still apply on a fresh
> clone, a cloud session, or another tool.
> **Last revised:** 2026-12-23, rules 10 to 12 (questions while work carries on; the
> `work-in-progress` branch; one update pull request per branch). Before that: 2026-11-18, rule 4 (the three tiers, each with a model and an effort level —
> gather, plan, implement). Before that: 2026-11-02, rule 14 (the polish check the owner asked for
> on 2026-10-05, #288), with one-line additions to rules 7 and 8. Before that: 2026-09-22, for owner decisions 16–19 (#243) — parallel fact-gathering (rule 4),
> the handoff's move to `.github/HANDOFF.md` (rule 3), the dev-team plugin's code-writing skills
> allowed on a branch or worktree of their own (rule 5), and the plugin's own files moving to
> `docs/dev-team/`, done the same day in `#249` (rule 5). Before that: 2026-09-21, from the owner's
> instructions that day, and corrected the same day after an independent review found a wrong claim
> about the dev-team plugin and several sub-rules that had been left out. Nothing that was already a
> standing rule has been removed — the older project rules are listed at the end.
> **Codex sees this file** through the `.OpenAI/memory/` copy, refreshed by
> `scripts/sync-ai-context.sh`. Edit this file, never the copy.

---

## 1. 🗣️ Plain, everyday English — in everything

No technical jargon when feeding back or explaining, even to a technical reader. Jargon confuses
capable developers too. Write the way you would explain something to a capable colleague who does
not work on this system: ordinary words, short sentences, the "why" as well as the "what", and a
plain explanation the first time a technical name is unavoidable.

This covers chat replies, progress updates, code comments, commit messages, issue and pull request
text, every `.md` file, the in-app help, and any text a user sees. It changes how work is
*explained*, never how careful the work is. The full rule, with examples, is in
[patterns.md → Plain, Everyday English](patterns.md).

When reporting, say plainly what is finished, what is not, what was not checked, and what went
wrong.

## 2. 👤 Never write the owner's real name

Use the GitHub username **`Salem874`** everywhere: commit messages, issue and pull request text,
code comments, documentation, handoff notes, anything sent to an outside service. A private
repository can become public, and git history cannot be quietly corrected afterwards.

If the real name has already been written down somewhere, **say so plainly** rather than quietly
correcting it. For commits that have already been pushed, fixing it means rewriting history — that is
a deliberate decision for the owner, never done on the quiet.

## 3. 🤝 Keep the handoff document current — as you go

The one handoff for this project is **[`.github/HANDOFF.md`](../../.github/HANDOFF.md)**. There is
exactly one. Do not create a second copy anywhere else "for convenience" — two copies drift apart and
then nobody knows which is true.

*Why it is not at the repository root:* the dev-team plugin writes its own short "resume card" at
`HANDOFF.md` in the repository **root**, replacing whatever is there, and commits it during its runs.
With the project's handoff at the root, every plugin run would have wiped it. The root `HANDOFF.md` is
listed in `.gitignore`, so it is only the plugin's scratch file: an ordinary `git add` will not pick it
up (only a forced `git add -f` would — never do that for it). The plugin's own handoff card only ever
goes to that root file; nothing in the plugin writes to `.github/HANDOFF.md`, so a plugin run cannot
touch the project's real handoff there. **Never write the project handoff at the root.**

*Where it has lived (decision 17, #243):* first at the repository root; moved to `.claude/HANDOFF.md`
on 2026-09-21 for the reason above; moved again to `.github/HANDOFF.md` on 2026-09-22, as the owner
asked, so it sits where the sister project MeedyaDL keeps its own handoff. Every pointer to it in this
repository was updated in the same commit as that second move, **except** `.gitignore` and
`.dev-team/config.yml`, which still name the old `.claude/HANDOFF.md` path on purpose — issue `#249`
(a separate, later piece of work that also moves the plugin's own files, see decision 19 below)
updates both. A few lines describing history — in this file, `.claude/HISTORY.md`, `.claude/README.md`
and the handoff itself — are left with the path that was true when they were written. They are a
record of the past, not a current instruction to follow, and read plainly as that: past tense, an
old date, or both — not every one of them carries its own note saying so.

Update it:

- after each piece of work, before starting the next;
- the moment something is learned that would change how somebody continues — a wrong assumption,
  a trap, a decision, an approach tried and rejected;
- before starting anything long-running, so an interruption in the middle loses nothing.

It must carry what a replacement needs: what is being attempted and why, what is established, which
files matter, **what was tried and rejected**, what is verified versus assumed, and what to do next.
Interruptions are never scheduled — whatever is written down at that moment is all the next session
gets.

## 4. 🧠 How to think, plan and build

- **Think hard first.** The owner's word for this is "ultrathink". Use the planning and
  orchestration features the tool offers (in Claude Code: workflows and agents) — the owner has
  opted in.
- **Fact-gathering may run in parallel (decision 16, #243).** Reading code, listing issues and
  collecting other evidence — work that only finds out what is already true — can be split across
  several agents running at the same time, because none of them is making a judgement the others
  need to see first.
- **Deep analysis and deep planning use the strongest reasoning model, one agent at a time, in
  sequence — never several in parallel**, because each planning step should see what the one
  before it established. This is the part decision 16 leaves unchanged: a judgement call — what a
  finding means, what to build, in what order — still waits for the previous judgement, even though
  the fact-gathering that feeds it did not have to. **Today in Claude Code that model is Opus** (the
  `opus` alias, so it always resolves to the current Opus). *(Changed 2026-09-23 by the owner: this
  used to say Fable first, then Opus as a fallback. The current Opus is cheaper and at least as
  effective as the current Fable, so Opus is now the first choice for deep analysis and planning, not
  the fallback.)* If Opus itself is unavailable, use the strongest reasoning model that is available,
  say plainly which one was used, and try Opus again on the next planning run (limits reset).
- **Building uses the cheapest model that can do the job well:** Sonnet or Haiku, whichever fits.
  **Opus only when the build is genuinely complex.** Haiku is for genuinely mechanical edits only —
  renames, formatting, a find-and-replace. *(Learned 2026-09-23: a Haiku builder given a multi-step
  brief ignored "do not commit" and made seven unreviewed commits, and failed to fix the same review
  finding seven rounds running. None reached GitHub, and the work was redone on Sonnet.)*
- **Checking is never done by a weaker model than the building** — in Claude Code, never below
  Opus.
- **The three tiers, each with a model and an effort level (owner, 2026-11-18).** Every piece of
  work that is not a one-line fix goes through them in this order, and the effort level is set on
  purpose, not left to the default:

  | Tier | What it does | Model (in Claude Code) | Effort |
  |---|---|---|---|
  | 1. **Gather** | Finds out what is already true: reads code, lists issues, fetches documents. No judgement. May run in parallel. | Sonnet or Haiku | **Medium** |
  | 2. **Analyse and plan** | Decides what the facts mean, what to build, in what order. One agent at a time. | **Opus** | **High** |
  | 3. **Implement** | Builds exactly what the plan says. | Sonnet or Haiku (Opus only when the build is genuinely complex, as above) | **Medium** |

  Checking and review keep the rule above (never weaker than the building) and are not changed by
  this table. **On other tools** (Codex, Ollama, Kimi, Grok, Gemini and whatever comes next) the same
  three tiers apply with the closest equivalents: a small, fast model with moderate reasoning to
  gather; the strongest reasoning model available, at its highest routine reasoning setting, to plan;
  a small or mid-sized model with moderate reasoning to implement. If a tool has no effort setting,
  say so in the plan and use the nearest thing it offers (for example a "thinking" or "reasoning"
  mode). The owner keeps the same table machine-wide, outside this repository, so it reaches every
  project and every tool.
- The aim is **GIRFT — Get It Right First Time**: spend effort where judgement is needed and save it
  where it is not. Verify before asserting; prefer designs that refuse when unsure over ones that
  guess.

## 5. 🔌 Use the helper plugins where they fit

Use helper plugins where they fit — to plan, build, review, document and **suggest** further fixes,
tweaks, enhancements and new features. Anything outside the task in hand is raised as a suggestion (an
issue, or a line in the report) — not built unless the owner says so.

**A helper must not create a second handoff or a competing plan.** Where a helper writes its own
handoff or plan files, switch that off where it can be, and keep those files out of the repository
(for example with `.gitignore`), so the project's own handoff stays the only one.

**The dev-team plugin stays in use here (decision 18, #243).** Two things follow from that decision,
and they hold regardless of which of the plugin's skills is run:

- **This project's rules win wherever they differ from the plugin's own habits.** The plugin's
  defaults, its settings file, and what it would normally do on its own are all second to the
  no-shorthand rule, plain English, the review loop, and everything else in this file.
- **Its work never lands on the working branch directly, and it never pushes.** That covers its
  code-writing skills too (orchestrator, iterate, autopilot, migrate) — they are not banned, but
  whatever they run happens on a branch or worktree of the plugin's own, never on the project's
  working branch. Bringing a result across is then an ordinary, reviewed piece of work done by the
  lead: one GitHub issue, one commit, through the same cross-system review loop as anything else
  (rule 6) — never a wholesale merge of the plugin's own commits, which carry no issue number, no
  type prefix, and no review of their own. Getting the plugin's commits onto the working branch
  safely, any other way, took a procedure that kept failing review in new ways (2026-09-21, six
  review rounds); isolating them to their own branch or worktree is what makes decision 18 safe to
  follow. **Review, security and docs never write product code here: they only ever run in their
  report-only setting. Even then, they can still update the plugin's own notes files — see "Before
  any plugin run" below, a few points down, for what those are and how to handle them. The same care
  applies to ci-medic and featurefind, neither of which is review, security or docs, but both of which
  can still touch files here:**
  - review: `remediate=report` (its default is to fix);
  - security: `report-only` (its default is `fix=auto`; it may still create a branch of its own — see
    the "after any plugin run" point below);
  - docs: `mode=audit` only, never a writing mode (left unset, it guesses one and writes files);
  - ci-medic (`/dev-team-watch-prs`): `autofix=off` (its default, `autofix=safe`, pushes straight onto
    an open pull request's branch);
  - featurefind has no fix step, but it writes `FEATURES.md` and also updates the "Proposed-Features
    ledger" section of `PROJECT.md` — both now fresh, root-level, git-ignored scratch files (decision
    19, below); check `git status --ignored` afterwards, not plain `git status` (below).
- **Its settings file: `.dev-team/config.yml`.** Read it first. It points the plugin at `alpha`
  (without it, the plugin would use GitHub's default branch, `main`), builds with Sonnet and checks
  with Opus, and switches off the plugin's extra per-task handoff rewrite and per-task commit. It
  cannot stop the plugin's checkpoint commits. (Until this change is merged, `alpha` itself does not
  have the file.)
- **Its handoff card cannot reach the project's handoff.** The plugin's card goes to the root
  `HANDOFF.md`, which git ignores (rule 3); the project's handoff is `.github/HANDOFF.md`. If the
  plugin reports that `HANDOFF.md` is ignored, that is expected: never force it in with `git add -f`.
- **Deep analysis and planning stay outside the plugin.** The `economy` setting, which is the only one
  that builds with Sonnet, also moves the plugin's own reasoning agents from Fable down to Opus, and the
  plugin's "debate" step runs several planning agents at once. Both clash with rule 4. So do deep
  analysis and planning with Fable agents one after another, outside the plugin, and do not use the
  plugin's debate step for planning.
- **Before any plugin run, commit your own work and check `git status` is clean; after it, look at
  `git status --ignored` and `git log`.** (Plain `git status` is not enough since decision 19, below —
  four of the plugin's notes files now live at root paths that git ignores, so it no longer lists
  them.) Even its analysis skills may update its own notes files (`PROJECT.md`, `FEATURES.md`,
  `SECURITY.md`, `.dev-team/autopilot.json`, and, where the repository has them, `VERIFICATION.md`,
  `verdict.json`, `MIGRATION.md`). Those four now-ignored root files (`PROJECT.md`, `FEATURES.md`,
  `SECURITY.md`, `.dev-team/autopilot.json`) are scratch copies, so git is not tracking that path any
  more: they cannot be committed the normal way, and `git restore` does not apply to them. Never leave
  such a file in place, and never delete one without reading it first. A fresh copy worth keeping is
  brought across by hand, as its own reviewed piece of work: into a GitHub issue, the handoff, or a
  new dated file. It is never copied
  onto the June–July 2026 copies kept under `docs/dev-team/` (decision 19, below) — those stay a
  historical record of that one run and are not updated with newer runs' notes (see
  `docs/dev-team/README.md`). The other files this point covers (`VERIFICATION.md`, `verdict.json`,
  `MIGRATION.md`, and anything still tracked) are not ignored: keep changes to them deliberately, as
  a normal reviewed commit, or put a
  file back with `git restore -- <file>` — allowed by rule 12 **only if that file had no uncommitted
  changes before the run** (`git restore` puts back the whole file, and people edit some of these by
  hand); otherwise undo the plugin's part by hand. A code-writing skill making commits on a branch or
  worktree of its own is expected under decision 18 (above) — leave that branch alone and bring across
  only what is worth keeping, the reviewed way. If instead it committed onto the working branch itself,
  stop and tell the owner rather than pushing or deleting anything.
- **The plugin's own plan and state files moved (decision 19, #243, done in `#249`).**
  `PROJECT.md`, `FEATURES.md` and `SECURITY.md`, which the plugin wrote at the repository root, and
  `.dev-team/autopilot.json` (its other files, such as `VERIFICATION.md` and `MIGRATION.md`, are not
  in the repository today) held useful history from earlier runs (`SECURITY.md` especially), so the
  owner's decision was not to drop them: they were moved with `git mv`, so their history followed, to
  **[`docs/dev-team/`](../../docs/dev-team/README.md)**, where they stay tracked and a README explains
  what they are. A fresh copy the plugin writes at those same four original paths afterwards — its
  habit, unchanged — is now ignored by git and is scratch only, the same treatment the root
  `HANDOFF.md` already gets (rule 3 above). `docs/dev-team/SECURITY.md` is that old findings register,
  **not** a vulnerability-reporting policy — that is
  **[`.github/SECURITY.md`](../../.github/SECURITY.md)**, a new file `#249` also added, naming GitHub's
  private vulnerability reporting and the in-app report form (`#268`, built separately).
- **Autopilot starts a fresh run at iteration 0 right after the move above — and needs the same
  clearing-out done again after every run that follows.** Before the move, `.dev-team/autopilot.json`
  sitting at that path — tracked in git, recording the June 2026 run as finished — stopped a fresh
  autopilot run from starting, because autopilot reads that exact path first and a "finished" run
  there makes it only report and stop. The move cleared that path, so the very next run will start
  clean. That only lasts until a run finishes: autopilot writes its own `.dev-team/autopilot.json`
  back to this same path while it works, and — because that path is git-ignored (`.gitignore`, above)
  — leaves the finished file behind without it ever showing up in `git status`. Left there, it puts
  the project back in the exact situation this move was meant to end, invisibly: the next run reads a
  "finished" state and stops. **Once a run has finished and anything worth keeping has been brought
  across the reviewed way (see "Before any plugin run", above), delete the leftover file**
  (`rm .dev-team/autopilot.json`) so the next run starts at iteration 0 again.
- **Its safety guard tracks the same file, not "a run in progress".** The plugin's guard checks every
  shell command for pushes to the main branch whenever `.dev-team/autopilot.json` exists at that exact
  path — full stop, whether or not a run is actually running. While the file sat there tracked from
  the June 2026 run, the guard was active in every session, run or no run, and could misfire — it once
  blocked a harmless command purely because the command's text contained the words "push" and "main".
  Deleting the leftover file, as the point above describes, is what switches the guard off between
  runs — unless a `guard: on` line is added to `.dev-team/config.yml` (which forces it on even with
  no file present), or the `DEV_TEAM_GUARD` environment variable is set (same effect); neither is
  set in this repository today, and a `guard: off` line there would switch it off everywhere,
  file or no file. Leaving the leftover file in place after a run has finished leaves the guard on
  too, for exactly the same reason it leaves the next run unable to start clean. If a command is ever blocked this way, write its
  text to a file with the editor (in Claude Code, the Write tool — not a shell `echo` or heredoc, whose
  text the guard still sees) and run the file; never switch the guard off to get round it.

## 6. 🔁 Cross-system code review, until a round comes back clean

*(2026-12-13, [D-136](../../docs/decisions/D-136-codex-review-only-before-a-new-version.md): the Codex
review is done when a new version is ready to upload and put in place. Until then a fresh Opus
helper reviews each piece of work.)*

*(Added 2026-11-29, from the owner's standing rules, A6.5: after 5 rounds that are still not clean,
stop and ask the owner.)*

Every change is reviewed by a **different** system from the one that built it: Claude Code's work
by Codex, Codex's work by Claude Code (a fresh agent that did not build it). The reviewer must never
be the builder.

- Before a commit: `codex review --uncommitted`. For the whole working branch:
  `codex review --base alpha`. A focused review with custom instructions:
  `codex exec -s read-only "<what to check>"`.
- ⚠️ **On this machine Codex must be told which model to use, or it refuses outright** (found
  2026-09-23): it defaults to a model this account cannot use and fails with *"The 'gpt-6-sol' model
  is not supported when using Codex with a ChatGPT account"*. Add `-c model="gpt-6-astra"` to every
  Codex command — for example `codex review --uncommitted -c model="gpt-6-astra"`. A Codex refusal is
  therefore not proof that its credit has run out: read the actual message. A credit message names a
  reset time ("try again at ...").
- **Codex's allowance is small** (roughly one review per reset). Spend it where a second opinion is
  worth most: the whole-branch catch-up review, and anything touching security, privacy, money or
  data loss. **The allowance is shared with the owner's other projects** (found 2026-09-25: it was
  used up at the start of a session although no Go2My.Link session had touched it). So try it once
  at the start, read the reset time from the refusal, schedule the catch-up for just after it, and
  keep the item reviewers off Codex meanwhile with the build workflow's `codexLockFile` (see
  `.claude/programme/README.md`). Its first real review on this project found two faults in a history-rewrite plan that
  four Claude review rounds had missed, so it is worth the queueing.
- **The loop:** run the review, read every finding, fix the real ones automatically, run the review
  again, and **stop only when a round finds no real problems.** Record how many rounds it took (in
  the commit message and the handoff).
- A finding you are sure is wrong does not keep the loop going and is never "fixed" just to quiet
  the reviewer — write down why it is wrong and move on.
- **When a comment is found to be false, make it shorter and true** — usually by deleting the claim,
  not by adding a paragraph that explains the correction. Review-round history belongs in the commit
  message, never in code or data files. *(Added 2026-09-25: one item's code was right from the first
  round, but it took eight rounds because each fix lengthened its comments and the next round found a
  new false statement in them.)*
- **What counts as a finding, and so blocks a commit:** a statement that is false; a contradiction
  with another file; a correctness, security or privacy defect; a breach of a house rule (shorthand, a
  user-facing string not passed through `__()` and seeded, a schema change without its migration, and
  so on); or an acceptance criterion that is plainly not met. **What does not count:** wording,
  phrasing, tone, "this could be clearer", or asking for a longer list where the text already says it
  is not exhaustive. Those are recorded as notes and do not block. *(Added 2026-09-23: without this
  line a documentation item ran nine review rounds over eight hours, entirely on phrasing, while real
  work waited.)*
- **Reviewers run the quick unit tests, not the database suite.** The database run takes minutes with
  no output, which the runtime mistakes for an agent that has stopped responding, and it kills the
  run. The builder and the finaliser both run everything before anything is committed.
- If the usual reviewer is unavailable, see rule 13: say so, use the most independent reviewer
  available, name it, and treat the change as not fully reviewed until the usual reviewer has
  caught up.

## 7. ✅ Steps after each piece of work

One piece of work = one GitHub issue and one commit. When it is finished:

1. **Verify it yourself.** Run the checks and read their real exit codes — never pipe a check into
   `grep` or `tail` and then rely on `&&`, because the pipe hides the real result. PHP 8.5 is
   installed on the owner's Mac through Homebrew (found 2026-09-21; older notes say it is not). The code
   is supported on PHP 8.4 (the lowest), 8.5 and 8.6, so run the tests in Docker on all three:
   `sh .claude/programme/run-tests.sh all` (the strict lint, the unit suite and the database suite
   on each version, the database suite on both MySQL 8.4 and MariaDB 11.4, the live host's engine; `tests/README.md` has the details and the settings). Format only the files
   you touched (the tree has older formatting drift, tracked in #153 — do not reformat unrelated
   files). Read the diff once with security in mind. If the work changes what visitors see, also run
   the polish check (rule 14) on the pages it touches.
2. **Review loop** (rule 6).
3. **Update the Claude memory and context** in `.claude/` (`memory/MEMORY.md`, the topic files,
   `HISTORY.md`, and the root `CLAUDE.md` when a house rule changes).
4. **Update the Codex memory and context** in `.OpenAI/` by running
   `sh scripts/sync-ai-context.sh` (it copies the files across; never edit the copies by hand), and
   update the root `AGENTS.md` if a rule it summarises has changed.
5. **Update the handoff** ([`.github/HANDOFF.md`](../../.github/HANDOFF.md)).
6. **Commit and push to the working branch** — the one branch that will later be merged into
   `alpha` by a single pull request. The commit title starts with its type (`feat:`, `fix:`,
   `docs:` …), the message ends with any closing lines the project or tool requires (for example the
   co-author line), and it uses `Salem874`, never a real name. *(Changed 2026-09-21: this used to say "commit,
   don't push — the owner pushes manually". The owner now wants each piece pushed to the working
   branch.)*
7. **Update that task's GitHub issue individually**: what landed and the commit; keep it on project
   board #4 (say so if that fails rather than skipping quietly); close it once the work has merged;
   open follow-up issues for anything found and not done.
8. **Show the progress table** (rule 11).

## 8. 📚 The documentation sweep is a standing task

After each real body of work, before its pull request is opened, update thoroughly: every `.md`
file; the in-app help (the Help section under `web/Go2My.Link/public_html/pages/help/` and its
translation strings); and the memory and context files for every assistant (`.claude/`, `.OpenAI/`,
`CLAUDE.md`, `AGENTS.md`).

This project has a public API, so also update the OpenAPI description
(`web/Go2My.Link/public_html/api/openapi.yaml`) whenever the API changes, **and check it against the
code in every documentation sweep** even when nothing seems to have changed (the 2026-09-07 sweep found
`docs/API.md` describing routes that did not exist). It is published two ways,
both self-hosted as plain files so they work on shared hosting with no Docker or other container
software: **Redoc** (a readable manual) at `/api/docs/` and **Swagger UI** (a try-it-out console) at
`/api/docs/swagger/`. Keep both working.

Every documentation sweep also runs the full polish check (rule 14) in a browser across all three sites.

## 9. 🔀 Order and bundle the work sensibly

The order of tasks in a brief is a suggestion. Reorder and combine where that is more efficient —
one documentation pass after several related fixes, one review round over two small changes — as
long as nothing is dropped and the progress table shows what was bundled.

## 10. 🤖 Work autonomously; raise every question up front

Do all the queued work without pausing unless a decision or approval is genuinely needed from the
owner. When it is, ask **at the start**, in one numbered block: what is being asked, why it matters,
the recommended answer, and what will be done meanwhile — worded as simply as possible. Then carry on
with everything that is not blocked. A decision the owner has already taken is final.

*(2026-12-23, asked for by the owner.)* Put every question and decision through the tool's question
feature (in Claude Code, "Claude Questions" cards). While an answer is awaited, keep other work going
in the background, so waiting never stops the queue.

## 11. 📊 Progress tables

Give frequent updates as a table of the queued tasks, one row per task:

| # | Task | Issue | Status | Notes |
| --- | --- | --- | --- | --- |
| 1 | Plain-English name | #nnn | Done — pushed `abc1234` | review: 2 rounds, last clean |

Status words: **Queued · In progress · In review · Blocked (say on what) · Done (say the commit) ·
Dropped (say why)**. Show it at least after each finished piece and whenever the queue changes.

*(2026-12-23, asked for by the owner.)* Showing a table is never a pause: carry straight on.

## 12. 🌿 One working branch, one pull request, never stacked

- All work goes to **one working branch** cut from `alpha`. Commit and push each finished piece
  there. *(2026-12-23:)* from the merge of pull request #432 onwards that branch is
  **`work-in-progress`**; do not open others.
- **Dependency and security updates: one pull request per target branch** (D-146), holding every
  update for that branch, so updates do not race each other to merge.
- **One pull request to `alpha`, opened later, when the owner says so.** Never open a second pull
  request against the same base while one is open, and never build a pull request on top of another
  pull request's branch — two open pull requests race each other: the moment one merges, the other is
  built on an out-of-date copy of `alpha` and may carry a conflict that neither one's checks could
  see.
- When several pull requests are combined into one, and only once the combining pull request is
  open: close each original with a comment naming its replacement, and delete that original's
  branch after checking its changes really are on the combining branch — only in this project's own
  repository, and never a release branch or the combining branch. Closing an automated update (a
  Dependabot pull request, for example) can stop it being offered again, so if the combining pull
  request is abandoned, reopen the originals.
- Branch flow: `alpha → beta → release-candidate → main`. **Never merge `main` down** into the other
  branches. *Why:* in July 2026 a stale local copy of `main` still held the old legacy engine and the
  leaked-credential file, and merging it down would have brought them back. Today's `main` no longer
  holds either (checked 2026-09-21: its only commits missing from `alpha` are Dependabot and CI
  changes), but the flow only works in one direction, so the rule stands.
- **Never force-push, hard-reset, or change a remote without an explicit instruction**, and never
  push directly to `alpha`, `beta`, `release-candidate` or `main` without one — work reaches them only
  by merging a pull request. (Branch protection often blocks force-pushes but not a plain push, so do
  not rely on GitHub to stop a mistake.)
- **Never run any other destructive git operation without an explicit go-ahead** — deleting a branch,
  discarding uncommitted work (`git checkout -- .`, `git clean`), rebasing, or rewriting history. The
  standing exceptions:
  - deleting the branches of replaced pull requests, as described above;
  - deleting a local branch whose GitHub copy has already been merged and deleted (the repository
    re-alignment step) — with `git branch -d` only, which refuses if the branch holds unmerged work,
    never `git branch -D` (this project has lost work to an unpushed branch before);
  - putting back uncommitted changes that a dev-team skill made to its own notes files
    (`git restore -- <file>`, rule 5) — only when that file had no uncommitted changes before the
    plugin ran, because `git restore` puts back the whole file.

## 13. 🔄 When one AI service runs out: hand over, and hand back

This rule deliberately names no particular tool. Today it means Claude Code and Codex, and within one
tool it means falling back from one model or agent to another. Tomorrow it may mean something else.

- **When to hand over:** the service or agent refuses the work — out of credit, a spend cap, rate
  limited, a quota used up, or an outage — and retrying once has already failed for a reason that
  will not fix itself. Not merely because something is slow, or because another system might do it
  better — that is a different decision.
- **Only if the work survives the move:** hand over only when enough context can go with it — what is
  being attempted, what is established, which files matter, what was tried and rejected, and how the
  result will be checked. That is only possible because the handoff document (rule 3) is kept up to
  the minute. If the context cannot go with it, say plainly that the work is blocked and why.
- **Why this is reasonably safe:** every change is already checked by a different system from the one
  that built it (rule 6), which catches differences in habit between services. If that review is
  skipped, the safety argument disappears with it.
- **Go back promptly.** A fallback is a detour. Return at the next natural break, and **always try the
  usual service first at the start of each new run**, even if it failed last time — limits reset.
- **When the usual service is back, run a FULL review of everything done while it was away** — the
  whole body of work, not just the last change — and do this often rather than once at the end. It is
  a real review to the usual standard, **checking each point against the code rather than taking the
  reviewer's word**.
- **A review never changes hands silently.** If the usual reviewer cannot run, say so in the report and
  the commit message, use the most independent reviewer available (a different model, or a fresh agent
  with no memory of building the thing) and name it, and include the change in the catch-up review.
- **Write down every fallback** — in the commit message, the handoff and the progress report — so the
  catch-up review knows what to look at and a pattern of repeated fallbacks gets noticed.

## 14. 🔎 The polish check — nothing that looks thrown together

*(Asked for by the owner on 2026-10-05, written in on 2026-11-02, #288. The owner wants the same rule
machine-wide, for all projects.)*
Visitors decide in a few seconds whether a site was built with care, and small unfinished details
make them doubt everything else. So every change a visitor can see passes this check.

**What it covers** (each item passes or fails):

1. No default, preview or placeholder address or text anywhere that is served.
2. Every page has its own title and description, a canonical address, share tags with a real image,
   and a favicon that loads. Private and error pages say `noindex`.
3. The "boring" pages exist and look like the rest of the site: 404, 403 and 500 pages with a way
   back; a working state for every slow action; an empty state with a next step for every list and
   chart; error messages that say what happened and what to do next.
4. One `h1` per page, no skipped heading levels, alt text on meaningful images, a label on every field
   and icon-only button, and AA contrast in light and dark mode.
5. A `robots.txt` and a sitemap per site, listing only real public pages.
6. No console errors, no debug output, no development files a visitor can fetch, and no large library
   on a page that does not use it.
7. Nothing breaks at 280, 320, 375, 768, 1024, 1440 and 1920 pixels wide, on a landscape phone, in dark
   mode, with very long text, or with no data: no sideways scrolling, nothing cut off or overlapping.
8. Buttons, spacing, fonts, corner rounding, icons and components follow the same pattern on every page.
9. Every button, link and form does something real.

**When it runs:** the parts a machine can check are unit tests (`tests/unit/site_polish_test.php`,
which lists the other tests for the machine-checkable parts), so they run with the whole suite before every commit (rule
7, step 1), and in CI on every pull request and every push to `alpha`, `beta`, `release-candidate` and
`main`. The rest is a browser run at the widths above: on the pages the work touches, before reporting
any piece of work that changes what visitors see; on the whole site, before each pull request; and in
every documentation sweep (rule 8).

**Done means:** the unit tests pass; the browser run shows no console errors and no sideways scrolling;
each problem found is either fixed in the same piece of work (when small) or has its own issue; and
anything that could not be checked is listed as NOT RUN in the report.

---

## 📌 Older project standing rules (still in force)

These were standing rules before 2026-09-21 and are unchanged:

- **GitHub project board #4** (MWBMPartners organisation) is kept current; every piece of work has an
  issue; issues are closed with commit or pull request references and evidence.
- **No shorthand notation** in any language (no ternaries, no alternative PHP syntax, full braces) —
  see [patterns.md](patterns.md).
- **Lint everything** and fix every error, warning and recommendation.
- **MySQLi prepared statements only**; InnoDB with `utf8mb4_unicode_ci`; sensitive values encrypted.
- **Never write or commit real credentials.**
- **WCAG 2.2 AA** built in (was 2.1; D-054, #337) (issues use the `compliance` label); **every UI string through `__('key')`**;
  **dark and light mode** via `data-bs-theme`.
- **No `.php` (or any language extension) in any web address** — links, form targets, redirects and
  background requests use the clean address. Where a project has an automated check suite, add a
  check for this; this project does not have one yet — tracked in **#203**.
- **Comment code properly in every language** — explain why, record what was tried and rejected, say
  what the code cannot do. File headers carry the path, a description, and the usual authorship and
  licence lines. JSON has no comment syntax, so never put `//` in a `.json` file: explain it in its
  schema (`description` on every property, `$comment` for maintainers). Where inline notes are really
  needed, use a `.jsonc` file or a `_comment` key by convention, and say which is being done.
- **Every JSON and XML file the project produces or consumes gets a schema** kept beside it, and the
  validation is wired into something that runs.
- **`.gitignore` is kept current** as new tools are introduced.
- **CI jobs run on `ubuntu-latest`** and actions are pinned by commit — see patterns.md.
- **`.md` files use the emoji vocabulary** in patterns.md.
