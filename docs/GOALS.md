# 🎯 Project goals

What Go2My.Link is for, and what "done" means. Where the work is now is in
[the handoff](../.github/HANDOFF.md); the order of the remaining work is in [PLAN.md](PLAN.md);
what is needed to build and run it is in [REQUIREMENTS.md](REQUIREMENTS.md).

## 🧭 What it is for

Go2My.Link is a web address shortener from MWBM Partners Ltd (trading as MWservices). Someone gives
it a long web address and gets a short one back. It replaces an older internal service, **MWlink**,
which still answers on `g2my.link` until the new one takes over.

| Part | Address | What a person does there |
|---|---|---|
| Main site | `go2my.link` | Learns about the service, signs up, makes short links |
| Dashboard | `admin.go2my.link` | Manages their links, statistics, organisation and account; staff tools |
| Short links | `g2my.link`, or an organisation's own checked address | Follows a short link to its destination |
| LinksPage | `lnks.page` | Publishes, or visits, one page listing several links |
| API (a way for other programs to use the service) | `go2my.link/api/v1/` | Makes and manages links with an access key |

The original wishes, including things that are not built, are in
[.claude/ProjectBrief_Chat.claude](../.claude/ProjectBrief_Chat.claude). It is a historical brief:
where it differs from the code or from [the owner's decisions](decisions/README.md), they win.

## 🏁 Done, for the first version

The first version is "essentials first": everything broken, unsafe, legally required for personal
data, or stopping a fresh install, is fixed
([D-001](decisions/D-001-install-scope.md)). Later decisions added more to that list. All of these
must be true:

| # | Done means | Decision |
|---|---|---|
| 1 | A new installation works, and the old links and accounts have been moved into it and checked | [D-002](decisions/D-002-install-starts-with-old-data.md), [D-018](decisions/D-018-old-history-copied-exactly.md) |
| 2 | All existing code meets the stricter code-writing rules | [D-053](decisions/D-053-convert-all-code-before-launch.md) (#336) |
| 3 | The sites meet WCAG 2.2 AA (a published accessibility standard) | [D-054](decisions/D-054-remaining-standards-gaps-before-launch.md) (#337) |
| 4 | There is a list of the personal data held, a security contact file, an undo script for every database change, and the further automatic checks | [D-054](decisions/D-054-remaining-standards-gaps-before-launch.md) (#338 to #341) |
| 5 | The pricing page says only what is true | [D-020](decisions/D-020-pricing-page-only-true.md) |
| 6 | The owner has reviewed the legal wording | [D-014](decisions/D-014-legal-review-before-launch.md) |
| 7 | The work has reached `alpha` through one pull request, opened when the owner agrees | [D-016](decisions/D-016-pull-request-after-essentials.md) |
| 8 | Every launch-blocking row of [the pre-launch checklist](../PRE_LAUNCH_CHECKLIST.md) is done | |

Other "before launch" answers are in [the decision register](decisions/README.md) (for example
D-023, D-042, D-046, D-049, D-061, D-068 and D-078). The register is the full list; this table is not.

**Not yet true** (as at 2026-12-01); the service has not been installed on the real host:

- Items 1, 2, 6, 7 and 8 are open.
- **Item 3 is open.** The [audit of 2026-11-30](ACCESSIBILITY_AUDIT_2.2.md) found the standard not
  met. Fixes followed, but the manual keyboard and screen-reader checks it lists as open are not
  recorded as done.
- **Item 4 is open.** The data list (`13121f7`, #338), the security contact file (`2b2f046`, #339)
  and the undo scripts (`5d2fe8a`, #340) are committed; the contact file still needs a mailbox that
  receives. The further checks (#341) are committed on the main line (`4527a08`) and run on GitHub.
  A finding now fails the run (D-117; speed only warns), but a merge is only stopped for the checks
  the owner makes required. [CI_CHECKS.md](CI_CHECKS.md) lists what is still partial or missing.

[PLAN.md](PLAN.md) gives the order.

## 📦 What the first version offers

Built in the code (not yet proved on the real host): short links with or without an account;
accounts and sign-in; the dashboard; organisations with their own checked short addresses; the Free
plan's limits (50 active links, 30 days of statistics, no API); statistics and file download; the
public API on paid plans, with its manuals; LinksPage; personal data download and account erasure;
cookie choices; display modes; staff tools; test sites for named people.

Built but **switched off** until somebody turns it on: writing your own HTML on a LinksPage
(`linkspage.custom_html_enabled`), working out a visitor's country (`analytics.geolocation_enabled`,
which also needs a data file), passing on and recording campaign tags in addresses
(`redirect.forward_utm_params`, `analytics.capture_tracking_params`), the stricter destination check
(`redirect.enforce_destination_check`), and the new pricing engine
(`billing.pricing_engine_enabled`).

## 🚫 Not part of the first version

- Taking payment, and paid prices on the pricing page (D-020). Payment provider not chosen.
- Signing in through SIGNula or social accounts, two-factor sign-in and passkeys (#34 to #37).
- Advanced redirects, such as scheduled, device-based or location-based ones and age gates on
  short links (#51 to #56).
- Staff screens for editing plans and prices, and new LinksPage features (D-001). Their plans are
  in `.claude/programme/build-plan.json`.
- Asking everyone to accept a new version of the Terms again (D-110, #378).
