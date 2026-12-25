# Go2My.Link — API Documentation

> An overview of the public API, written for a person deciding whether and how to use it.
> **Last checked against the code:** 2026-12-25 (#440, #441); 2026-12-23 (#436, #429); the plan rule was added and checked on 2026-11-28 (#328).

> 🔌 **Building one of our own apps on it?** Start with [API_INTEGRATION.md](API_INTEGRATION.md): keys, retries,
> privacy, keeping in step, test sites and a PHP example.

## 📋 Overview

The public API lets another program do the things you would otherwise do by hand in the
dashboard: create short links, read them back, change where they point, remove them, and read
your click figures.

| Property | Value |
| --- | --- |
| **🌐 Address** | `https://go2my.link/api/v1/` |
| **🔑 Proving who you are** | An API key, sent as `Authorization: Bearer <key>`. `X-API-Key: <key>` also works. |
| **📄 Reply format** | JSON by default. XML if you ask for it. |
| **⏱️ How often you can call it** | A shared daily allowance per organisation, plus a per-key burst limit. See below. |
| **📊 How many routes** | 12 |

### 📖 Three ways to read the reference

There is one specification file, `web/Go2My.Link/public_html/api/openapi.yaml`, and three ways
to look at it. They cannot disagree with each other, because they are all reading the same file.

| Where | What it is | Best for |
| --- | --- | --- |
| **[`/api/docs/`](https://go2my.link/api/docs/)** | Redoc 3 — a reference manual: a menu, the descriptions, and the examples beside them | Reading the API end to end, comparing schemas |
| **[`/api/docs/swagger/`](https://go2my.link/api/docs/swagger/)** | Swagger UI — an interactive console | Trying a request and seeing the real reply |
| `/api/openapi.yaml` | The specification file itself | Feeding into your own tooling or code generator |

> ⚠️ **The Swagger console sends real requests.** There is no practice mode. If you create a
> link there, you have created a link. It needs a real API key, and every call it makes is
> counted against that key's allowance and written to the audit log just like any other.

**This page is a plain-English overview, not the authoritative reference.** Where this page and
the specification disagree, the specification is right. It is written by hand. Automated tests
(#429) check it against the code: the routes, scopes and query parameters, and what real calls
send back. They do not check most of the written explanations, so those are still kept in step
by hand.

## 🔑 Proving who you are

Every route needs a valid API key. There is no anonymous access to `/api/v1/`.

```http
Authorization: Bearer g2ml_<8 characters>_<43 characters>
```

`X-API-Key` is accepted as an alternative, and is only looked at when there is no
`Authorization: Bearer` header.

A key looks like `g2ml_`, then an 8-character prefix, then the secret. The prefix is not
secret — it exists so the server can find the right row quickly. Only a one-way hash of the
whole key is stored, so a stolen copy of the database does not hand anybody a working key.

Keys are created and withdrawn in the dashboard, under **API Keys**. Each time, the organisation's
active administrators are e-mailed (in the shared `[default]` organisation, only the key's owner); the
e-mail never holds the key. At most 20 new keys and 20 withdrawals are e-mailed about in one clock hour
(for each organisation, or each owner in `[default]`); every one is still recorded.

> ⚠️ **A key is shown once, when it is created, and cannot be retrieved afterwards.** If it is
> lost, withdraw it and make a new one.

### 💷 Which plans include API access

Not every plan includes API access (owner decision D-025, #328). The rule is checked **when a
key is created** and **on every call**.

| Who | API access |
| --- | --- |
| An organisation whose plan has `hasAPIAccess` on | Yes |
| An organisation whose plan has it off (Free, as shipped) | No |
| People with no organisation (the shared `[default]` organisation) | No: they count as Free |
| Anyone who is not an administrator of the key's organisation (global administrators excepted) | No: see below |
| A key owned by a global administrator | Yes, whatever the plan |
| The owner or the plan cannot be read | No: refused until it can (`503`) |

Without access, no key can be created, and a key made earlier is refused on every route,
`ping` included: `403` with "The current plan does not include API access, so API keys cannot
be created or used.", or `429` if it is over its rate limit, which is checked first. The key is
not deleted, so it works again if the organisation moves to a
plan with access. The API Keys page says the same and still lets keys be revoked.

The plan read is the one stored on the organisation. A switched-off plan, or none, counts as
the first active plan. With the pricing engine **off** (the launch state) the answer is
`tblSubscriptionTiers.hasAPIAccess`; with it on, the engine's `api.access` feature, including
any per-organisation grant or refusal, and a failure of the engine refuses.

**Giving the CueRCode integration (or any partner) access.** CueRCode asks for no particular
plan: it needs an ordinary API key with `urls:write` and `qr:link`, the setting
`cuercode.integration_enabled` on, **and now a key that passes the rule above**. A global
administrator can arrange that in either of two ways:

1. Put CueRCode's organisation on a plan that includes API access, then create the key from
   its **API Keys** page. The plan is chosen in **Organisation Settings** (administrator
   section), which only shows the organisation the signed-in person belongs to; for any other
   organisation, change `tblOrganisations.tierID` in the database.
2. Have a global administrator create the key from their **API Keys** page. The key always
   belongs to the organisation that administrator is in (the page offers no other, and is not
   available to somebody with no organisation), so links made with it belong to that
   organisation. It works whatever that organisation's plan. If the account loses the global
   role, the key then works only if the account is still an administrator of that
   organisation and its plan includes API access. It is also refused while the account is
   switched off or suspended.

**A key works only while its owner is an administrator of its organisation** (owner decision
D-033; global administrators excepted). When the owner is demoted to ordinary member, removed,
or moves to another organisation, their keys are answered `401` on every call, and the API Keys
page shows "Owner is not an administrator" or "Owner has left". The keys are not revoked, so
they work again if the role is restored; revoke them if that is not wanted.

**A key is paused while its owner must set a new password** (owner decision D-060, #344). This
applies to global administrators too. It happens to everybody when the breach response is used.
Every call, `ping` included, is answered `401` with "This API key is paused until the account
that owns it sets a new password." The key is not deleted or changed: it works again as soon as
the owner has set a new password, with no new key needed. Every key has one owning account, so a
key made for an organisation follows the account that created it: other administrators setting
their passwords does not unpause it. That message is only given for a key that would otherwise
work; any other refusal gets the usual `401`. These `401` answers count towards the
failed-attempt guard, so a program that keeps retrying will start to get `429`; stop and wait.
A paused key's refusals are logged against the key's number (never the key). `401` answers do not
count towards any request allowance (#351).

**A key is paused until its owner confirms their email address** (owner decision D-063, #350).
This applies to global administrators too. Every call is answered `401` with "This API key is
paused until the account that owns it confirms its email address." The key is not deleted or
changed: it works once the address is confirmed. As above, the message is only given for a key
that would otherwise work. If the account also has to set a new password, this message comes
first.

**A key is paused until its owner has accepted the Terms** (owner decision D-095, #365). This
applies to accounts made before sign-up asked for the Terms, to accounts moved from the old
service and to the first administrator made when the site was set up. Every call is answered `401` with "This API key is paused until the account that owns it
accepts the Terms. The owner can do this by signing in at go2my.link." The key works again as soon
as the owner accepts, and short links made with it keep working throughout. As above, the message
is only given for a key that would otherwise work.

### 🎫 Permissions

Each key carries a list of permissions, and a route refuses a key that does not hold the right
one. Grant a key only what the program using it actually needs.

| Permission | Lets the key |
| --- | --- |
| `account:read` | Read the key's own account summary |
| `org:read` | Read the organisation summary |
| `urls:read` | List links, and read one link |
| `urls:write` | Create and change links, including switching them off and on again and setting their start and end dates. **Keys given this permission before those were added gain them too** |
| `urls:delete` | Remove links |
| `urls:erase` | Erase a link for good. `urls:delete` does not include it, and no key has it unless it was ticked |
| `analytics:read` | Read click figures |
| `qr:link` | Attach a link to a QR code managed elsewhere (the CueRCode integration) |

Custom-domain scopes (`domains:read`, `domains:write`) are not offered yet. They will be added
back once the custom-domain routes themselves exist (#91).

### ⏱️ How often you can call it

Two separate limits apply, and both are measured over a *rolling* window rather than resetting
at midnight.

**A daily allowance, shared across the organisation.** Every key belonging to an organisation
draws from one pot, so creating more keys does not buy more requests. The size of the pot comes
from the organisation's tier:

| Tier | Requests per rolling 24 hours |
| --- | --- |
| Free | 100 in the plan data, but Free has no API access (see above) |
| Basic | 5,000 |
| Premium | 50,000 |
| Enterprise | 75,000 |

If the tier does not set a figure, the site-wide default `api.default_daily_limit` is used
(5,000 as shipped).

**A burst limit, per key.** 60 requests per rolling 60 seconds, from
`api.default_per_minute`. A global administrator can give one key its own number instead, on the
staff page `/staff/api-key-limits` (#359); no other key changes.

A single key can be given its own daily allowance (`rateLimitOverride`). When it is, that key
is carved out of the shared pot entirely — its requests neither draw from nor count against the
organisation's allowance.

There is also a guard in front of authentication: 20 failed attempts a minute from one address
(`api.preauth_fail_per_minute`), which slows down anyone guessing at keys.

Going over any limit gives you `429` and a `Retry-After` header saying how long to wait: the time
until enough earlier calls have left the window (up to 60 seconds for the per-minute limit, up to
24 hours for the daily one). The guard against failed sign-ins always says 60 seconds. If both
request limits are used up, you are told about the per-minute one first.

Calls refused with `429` use up neither allowance (they are still recorded in the log), so a
program that waits and tries again gets back in. Calls answered `503` count towards the
per-minute limit but not the daily one, so a fault on our side does not use up your day.

**Links made per hour** (D-174). One key may make at most 1,000 short links in any hour, whether
one at a time or in bulk (`api.link_creates_per_hour`; 0 switches it off, any other number below
100 counts as 100). A call that would go over is refused whole, so nothing is made: `429`,
`create_limit_hourly`, with `Retry-After`. Create calls made with one key take turns, so calls made at
the same moment cannot go over. Destinations are checked before a call takes its turn, so a long bulk
call does not spend its turn looking addresses up. A call that waits more than 5 seconds for its turn is
answered `503` `create_limit_busy` with `Retry-After: 5`: nothing was made, so send it again.

## 📄 What a reply looks like

Every successful reply is wrapped the same way:

```json
{
    "status": "success",
    "data": { },
    "meta": {
        "timestamp": "2026-09-08T11:59:00Z",
        "requestId": "…",
        "rateLimit": {
            "limit": 100,
            "remaining": 59,
            "resetAt": "2026-09-08T12:00:00Z"
        }
    }
}
```

In the `meta.rateLimit` block, `limit` is the daily limit that applies to your key, `remaining`
is the smaller of what is left under the daily and per-minute limits, and `resetAt` is 60
seconds after the check (not the time the daily allowance frees up).

`meta.requestId` is 16 characters (`0`-`9`, `a`-`f`), different on every request. Every error
reply has a `meta` too, with `timestamp` and `requestId` (no rate-limit figures), and every reply
sends the same id in the `X-Request-Id` header. The service keeps it in the request log (30 days
unless changed), so quote it when you report a problem. An id you send yourself is ignored.

The `meta` times look like `2026-09-08T11:59:00Z`. **Every other date** (`created_at`,
`updated_at`, `start_date`, `end_date`, `click_count_since`, and the click figures' `from`,
`to` and `earliestAllowed`) is UTC written as `2026-09-08 11:59:00`: a space, and no `Z`. An organisation's `tier_id`
is text (for example `premium`), not a number.

For XML instead, send `Accept: application/xml` or add `?format=xml` to the address.

An error looks like this. `field` is `null` unless the problem is one specific value you
sent, in which case it names that value:

```json
{
    "status": "error",
    "error": {
        "code": 422,
        "message": "Custom alias must be 3 to 50 characters using only letters, numbers, hyphens, and underscores.",
        "field": "custom_code",
        "error_code": "alias_invalid"
    }
}
```

`error_code` is a name for the refusal that stays the same whatever the wording or language of
`message` is (#360). Programs should test it, not the message. Every name is listed in the API
description (`openapi.yaml`, "Error names").

## 📡 The routes

All 12, exactly as the code defines them.

### Housekeeping

| Route | Permission needed | What it does |
| --- | --- | --- |
| `GET /api/v1/ping` | any valid key on a plan with API access | Confirms the API is up and your key works |
| `GET /api/v1/account` | `account:read` | The key's own account: user, email, display name, organisation, key name, permissions |
| `GET /api/v1/org` | `org:read` | The organisation: handle, name, tier, whether it is verified, when it was created |

`GET /account` takes no parameters and cannot be pointed at anybody else's account — it always
describes the key being used.

### 🔗 Links

| Route | Permission needed | What it does |
| --- | --- | --- |
| `GET /api/v1/urls` | `urls:read` | List your organisation's links |
| `POST /api/v1/urls` | `urls:write` | Create one link. Replies `201` |
| `POST /api/v1/urls/bulk` | `urls:write` | Create up to 100 links at once. Replies `201` |
| `GET /api/v1/urls/{code}` | `urls:read` | Read one link |
| `PUT /api/v1/urls/{code}` | `urls:write` | Change one link |
| `DELETE /api/v1/urls/{code}` | `urls:delete` | Remove one link |
| `POST /api/v1/erasures/{code}` | `urls:erase` | Erase one link for good |

### 🧽 Erasing a link for good

`DELETE /urls/{code}` only switches a link off and keeps it. `POST /erasures/{code}` erases it, for
when a person asks an app to (owner decisions D-165 and D-170, #447). **It cannot be undone.**

Send `{"confirm": "erase"}`. A link with a QR code also needs its `qr_external_uuid` (or, when it
has only the number, its `qr_external_id`). Any QR identifier you send must be the link's own: one
sent for a link that has none, or has another, is refused and nothing is erased. You may send
a `reference` of your own (letters, digits and `. _ : -`, at most 64); we keep it in the record of
the erasure, so it must not be personal data. The reply is
`{short_code, erased, erased_at, history_erased}`.

**What goes:** the destination, title, notes, tracking tags, QR code details, who made it, tags
(with the tag's name, when no other link uses it), schedules, device and country rules, age check
and LinksPage entries. Then the destination and visitor details in the link's activity history, and
the logged request bodies that held them.
`history_erased` is `false` until that has finished, which takes at least ten minutes; send the
same request again to see. The timed job finishes it. A repeat request does not check the QR
identifier: the erased link no longer holds one to check it against.

**What stays:** the code, so that it is never given out again (following it gives "not found"), the
organisation, the dates, which key made it, click counts (country, browser, system and device), and
a record of who asked for the erasure and when.

**What it does not reach:** backups; server log files; error-log entries (kept 90 days);
data-export files already made; LinksPage items typed in by hand; your own app's data; and copies
anyone else made. Also: clicks that came through **another code that forwards to this one** (only
links brought from the old service do this) keep the destination in that code's history; a tag you
took off the link before erasing it keeps its name; and the logged body of a **refused create call**
that did not ask for this code by name, made more than two minutes from the link's creation or with
another key, stays until the request log's 30-day clean-up. In the shared `[default]` organisation only the
logged calls of your own keys are looked at, because nobody else there can reach your link.
**Do not put names or addresses in custom codes**, because the code stays.

| Refusal | `error_code` |
| --- | --- |
| `404` | `link_not_found` (no such link, or not yours) |
| `409` | `link_blocked_by_staff` (not while staff have it blocked), `qr_uuid_mismatch` |
| `403` | `link_not_erasable` (not made through the API), `not_on_test_site`, `erasing_disabled` |
| `429` | `erase_limit_daily`: each organisation may erase 500 links in any 24 hours, and in the shared `[default]` organisation each key owner has their own 500 (the setting `api.link_erasures_per_day`; 0 switches erasing off, though asking again about a finished erasure still answers). `Retry-After` says when |
| `503` | `service_unavailable`: nothing was changed; try again |

**Listing** accepts `limit`, `after` (a cursor for paging), `active` (`0` or `1`), `tag`,
`updated_since`, `qr_external_uuid` and `qr_external_id`.
`limit` is 50 when left out or `0`, and anything over 100 is cut to 100.

**Keeping in step** (#441). `updated_since` (a UTC date, or date and time) lists only links changed
at or after then; a click is not a change. Ask from the `meta.timestamp` of the first page of your
last look, less a few minutes, and expect to see some links twice. Every link in a reply carries
`start_date`, `end_date` and `blocked_by_staff` (yes or no, never why).

**Creating** takes a JSON body. The fields the code actually reads are:

| Field | Required | Notes |
| --- | --- | --- |
| `destination_url` | ✅ | Where the link should send people |
| `custom_code` | ❌ | Your own ending instead of random letters. Refused with `409` when it is taken: on g2my.link each ending is used once across everybody, so one somebody else holds there is taken for you too, unless your organisation has its own verified default short domain, where only your organisation's own endings count (#289) |
| `title` | ❌ | A label, for your own benefit. At most 255 characters |
| `tags` | ❌ | Tags to file it under |
| `start_date` | ❌ | When it starts working: `YYYY-MM-DD` or `YYYY-MM-DD HH:MM:SS`, in UTC |
| `end_date` | ❌ | When it stops working, in the same forms; a date alone means the end of that day. After the start |
| `qr_external_id` | ❌ | Only for the QR integration; needs `qr:link` as well |
| `qr_external_uuid` | ❌ | Only for the QR integration; needs `qr:link` as well |

**Bulk creation** takes `{"items": [ … ]}` with at most 100 entries. Each entry is checked on
its own, and the reply's `results` array says what happened to each one, so a single bad entry
does not lose the rest. The link allowance is applied per row. A title over 255 characters
fails that row with `validation_failed`.

**Safe retries** (#440). If a reply to a create is lost, you cannot tell whether the link was made.
Send `POST /urls` or `POST /urls/bulk` with an `Idempotency-Key` header, a value you never use for
another request (a UUID is a good one; 1 to 255 visible ASCII characters, no spaces). The same
request with the same value then gets the same status and `data`, with
`Idempotency-Replayed: true`, and nothing new is made. A value belongs to one API key and is kept
for 24 hours.

| Refusal | `error_code` | What to do |
| --- | --- | --- |
| `400` | `idempotency_key_invalid` | Fix the value |
| `409` | `idempotency_key_reused` | That value was used for a different request: use a new one |
| `409` | `idempotency_in_progress` | The first call is still running: wait for `Retry-After`, send it again |
| `409` | `idempotency_unfinished` | The first call stopped part-way, ended in `500`, had a bulk row whose outcome is unknown, or made a link that could not then be checked: check `GET /urls`, then use a new value |
| `409` | `idempotency_reply_removed` | It succeeded before, and the stored reply has since been removed (the link was erased) |
| `503` | `service_unavailable` | The value could not be tracked, so nothing was run: try again (see below if it then answers `idempotency_unfinished`) |

Only successful replies are kept: after a refusal or a `503` the same value may normally be used
again. If the database was failing when the `503` was sent, the value may not have been freed, and a
repeat can answer `409` `idempotency_unfinished` for up to 24 hours: check your list, then use a new
value. After any `idempotency_unfinished`, wait a minute before listing your links, so that work
still being saved has time to appear. A bulk reply is replayed whole, failed rows included, so send
failed rows again with a new value. After 24 hours the value is forgotten, so sending it again makes
a new link.

**When nobody knows whether a link was made** (#440). If the database connection is lost while a
link is being saved, `POST /urls` replies `500` `create_outcome_unknown`, and a bulk row carries
that `error_code` with its own sentence. List your links before sending it again. With an
`Idempotency-Key`, a repeat of the whole call answers `409` `idempotency_unfinished`.

**The link allowance** counts switched-on links: your organisation's together, or, for a key
belonging to somebody in no organisation, that person's own (50 on the Free plan). At the limit
`POST /urls` replies `403`, and each bulk row that does not fit fails with the same message. If
other creates for the same person or organisation are in progress for more than a few seconds,
`POST /urls` replies `503` and a bulk row fails with a "try again" message.

**Changing** a link (`PUT`) takes any of `destination_url`, `title`, `tags`, `is_active`,
`start_date` and `end_date` (#441). `"start_date": null` or `"end_date": null` removes the date.
`"is_active": false` switches the link off; `true` switches it on again, within the same link
allowance (`403` `link_limit_reached`, or `503` `link_limit_busy`) and never while staff have it
blocked (`409` `link_blocked_by_staff`). A refused call saves nothing, with one exception:
`503` `tags_not_saved` means the other changes were saved and some tags were not.

**Nothing is saved on a guess** (#434). If our own short domains, or your organisation's short
domain, cannot be read, `POST /urls` and `PUT /urls/{code}` reply `503` without saving anything,
and a bulk row has the `error_code` `service_unavailable`. If the database cannot save a new
link, `POST /urls` replies `503` with `Retry-After: 60` and the `error_code` `create_failed` or
`code_generation_failed`. The same two names come with `422` when the cause was not a database
failure. The one exception (decision D-037): if the link allowance itself cannot be checked, the
link is allowed and the fault is recorded.

**A code belonging to another organisation gives exactly the same `404` as a code that does not
exist**, so the API never reveals whether somebody else's link exists. The same applies inside the
shared `[default]` organisation (people with no organisation): a key there lists, reads, changes,
removes and counts only the links its owner made (#453).

**Reading a link back** (`GET /urls`, `GET /urls/{code}`, `PUT /urls/{code}`) gives `short_url` and
`qr_code_external_uuid` (#358). `short_url` is null when the organisation's own short domain the link
was made on has since been removed. When a create is refused because the QR code already has a link
in your own organisation, the reply also gives `error.existing_short_code` and
`error.existing_short_url`.

`DELETE` deactivates the link rather than erasing it; `PUT` with `"is_active": true` switches it on again.

**When a change cannot be saved** (#451). If the database cannot save a `PUT` or `DELETE`, the
reply is `503` `service_unavailable` with `Retry-After: 60` (`500` if the database refuses a value,
which would happen every time). If a `PUT` saves the other changes but not every tag, the reply is
`503` `tags_not_saved`: send the same request again, which is safe.

### 📊 Click figures

| Route | Permission needed | What it does |
| --- | --- | --- |
| `GET /api/v1/analytics` | `analytics:read` | A summary across the organisation, plus its top links |
| `GET /api/v1/analytics/{code}` | `analytics:read` | One link: totals, clicks over time, scan sources |

The summary takes `from`, `to` and `limit` (default 10, also for `0`; anything over 100 is cut
to 100).

Dates are `YYYY-MM-DD` or `YYYY-MM-DD HH:MM:SS` (a `T` also works). A value of another shape,
or a date or time that does not exist (such as `2026-02-31`), is `422`, and `error.field` says
whether it was `from` or `to` (#454).

### 🗓️ How far back the figures go

Each plan shows only its **statistics window** (#259): on the seeded plans, Free
30 days, Basic 90, Premium 365, Enterprise no limit. A global administrator's
key has no limit. The window starts at midnight UTC that many days ago.
Everything is still stored. If the plan cannot be read, the API replies `503`
(`service_unavailable`); the dashboard shows 30 days.

- Both routes above shorten an older `from` to the
  oldest moment allowed. This is never an error. A range wholly before the
  window gives empty figures.
- Both reply with `meta.range`: `from`, `to`, `clamped` and `earliestAllowed`
  (`null` when there is no limit). `data.period` holds the same shortened dates.
- `click_count` on `GET /urls`, `GET /urls/{code}` and `PUT /urls/{code}` counts
  clicks inside the window, and `click_count_since` says from when. With no
  limit, `click_count` is the link's all-time counter and `click_count_since` is
  `null`. A windowed count adds the detailed click records to the daily
  totals kept for clicks that left no detailed record (#256, decision D-044):
  visitors who asked not to be tracked (Do Not Track or Global Privacy
  Control), times when activity logging (`analytics.log_activity`) was off,
  and records the clean-up later deleted. A daily total has no time of day,
  so it counts from the day `click_count_since` falls on. Visits made before
  migration `050` was run by visitors who asked not to be tracked were never
  dated, so they are only in the all-time counter.
- The totals in both routes include `total_only_clicks`, the part of
  `total_clicks` that came from those daily totals. They are not in
  `unique_ips`, `bot_clicks`, `human_clicks`, `unknown_clicks` or any
  breakdown, because nothing else is known about those visits.
- `dimension=countryCode` is answered only on a plan with country figures (on
  the seeded plans: Basic, Premium and Enterprise, not Free), or for a global
  administrator's key. Otherwise the reply is `403` "Country breakdown is not
  included in this plan." If the plan cannot be read, the reply is `503`.

The per-link route takes `from`, `to`, `bucket` (`day`, `week` or `month`), `limit`, and
`dimension`. Setting `dimension` adds a `breakdown` to the reply and may be one of
`browserName`, `osName`, `deviceType`, `requestReferer`, `scanSource` or `countryCode`.

> 📝 For a key belonging to an individually-registered user (the `[default]` organisation),
> both routes are narrowed to that person's own links, as the link routes are.
>
> 📝 **There is no analytics export route.** Downloading figures as a CSV file is a dashboard
> feature only. An earlier version of this document listed
> `GET /api/v1/analytics/export/{code}`; that route has never existed.

## ⚠️ What can come back

| Status | What it means |
| --- | --- |
| ✅ 200 | It worked |
| ✨ 201 | Created — a new link, or a bulk batch |
| ⚠️ 400 | On `POST` and `PUT`: the body is not JSON, or is a single value instead of an object or list (`invalid_json`) |
| 🔒 401 | No key, or the key is invalid, expired, withdrawn, suspended, its owner or organisation is inactive, its owner is no longer an administrator of the organisation, or it is paused until its owner confirms their email address, sets a new password or accepts the Terms |
| 🚫 403 | The plan does not include API access or the country breakdown, or the key lacks the permission this route needs, or the limit on switched-on links is reached, or a QR link was asked for while the CueRCode integration is switched off, or the request was sent over plain HTTP (`https_required`) |
| 🔍 404 | No such route, or no such link *for you* |
| ⚔️ 409 | Something clashes — usually a custom ending already in use, or an `Idempotency-Key` value that cannot be used (see "Safe retries") |
| 📦 413 | On `POST` and `PUT`: the request body is over 1 MB (`body_too_large`). It is not read further or logged |
| 📋 422 | A value you sent is not acceptable. `error.field` names it |
| ⏱️ 429 | Too many requests, or the key has made too many links this hour. Check `Retry-After` |
| 🔧 503 | The operator has switched the public API off (`api.public_enabled`), the plan could not be checked (`Retry-After: 60`), the database cannot be reached (`Retry-After: 120`), something needed for the answer could not be read (`Retry-After: 60`, `service_unavailable`), a new link could not be saved (`Retry-After: 60`, `create_failed` or `code_generation_failed`), a change or removal could not be saved (`Retry-After: 60`, `service_unavailable`), not every tag was saved (`tags_not_saved`), or the service is in maintenance and the call would change something (`POST`, `PUT`, `DELETE`; reading carries on; `Retry-After` 60 to 1800) |
| 💥 500 | Something went wrong at our end. The cause is never revealed to the caller |

**A failed read is never shown as missing data.** If the service cannot read its database while
answering, you get `503` with `Retry-After: 60`, not an empty list, "not found", "invalid key" or
zero clicks. This includes the rate limits: if a plan, a limit or the request log cannot be read,
the call is refused with `503` rather than judged on a guess. Wait and send the call again; keep
your key and anything you have stored. In a bulk
create, a row that was not made because the database could not be read or could not save it has
the `error_code` `service_unavailable`.

## 🔒 What happens before your request reaches a route

Every call runs the same gauntlet, and every outcome is written to the audit log whether it
succeeded or not, with a few exceptions. When the database cannot be reached, the call is answered
`503` with `Retry-After: 120` before any of these steps, and cannot be logged there. A call refused
because the service is in maintenance is not logged either.

1. HTTPS. A plain HTTP request is answered `403` `https_required`. The API is not redirected to
   HTTPS, as the website is, so that a program using the wrong address is noticed at once (#439).
   A key sent this way travelled unencrypted: revoke it and make a new one.
2. An unrecognised or malformed route is treated as `404`, never as a more specific error.
3. The master switch `api.public_enabled` — `503` when the operator has switched the API off, or
   when the settings, and so the switch, cannot be read.
4. The failed-attempt guard, by address, before any key is looked at — `429`, or `503` when the
   failed attempts cannot be counted.
5. The key is read from `Authorization: Bearer`, or failing that `X-API-Key` — `401` if neither.
   A `401` sends `WWW-Authenticate: Bearer realm="Go2My.Link API"`, with `error="invalid_token"`
   added when a key was sent.
6. The key is checked — `401` if invalid, expired, withdrawn, suspended, its owner or
   organisation is inactive, its owner is no longer an administrator of the organisation, or
   the key is paused until its owner confirms their email address, sets a new password or accepts the Terms.
   `503` if the key cannot be checked.
7. The rate limits — `429` with `Retry-After`, or `503` if a limit, the plan or the request log
   cannot be read. So when the plan cannot be read, a key with no daily limit of its own is told
   `service_unavailable` here, not `plan_check_failed` at the next step.
8. The plan — `403` if it does not include API access, `503` if it cannot be checked.
9. Route and permission — `404` for an unknown route, `403` for a missing permission.
10. For `POST` and `PUT`, the body is read: `413` if it is over 1 MB, then `400` if it is not
   JSON. An empty body is
   treated as `{}`; a missing required field is then reported by the route itself as `422`.
11. The route runs.

## 📚 Related documentation

- [API_INTEGRATION.md](API_INTEGRATION.md): the guide for our own apps

- 📖 [`/api/docs/`](https://go2my.link/api/docs/) — the full reference manual
- ⚙️ [`/api/docs/swagger/`](https://go2my.link/api/docs/swagger/) — the interactive console
- 📋 [ARCHITECTURE.md](ARCHITECTURE.md) — how the three components fit together
- 🗄️ [DATABASE.md](DATABASE.md) — the database schema
- 🚢 [DEPLOYMENT.md](DEPLOYMENT.md) — deploying and hosting
- 🌐 [CUSTOM_DOMAINS.md](CUSTOM_DOMAINS.md) — using your own short domain
