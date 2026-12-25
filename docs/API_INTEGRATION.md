# 🔌 Go2My.Link — Guide for our own apps

> How one of our own apps (CueRCode, iHymns, NetPLAYERapp) should use the API safely.
> The full description of every route is in [API.md](API.md) and in the OpenAPI file
> (`web/Go2My.Link/public_html/api/openapi.yaml`). This guide says what to *do*.
> **Checked against the code:** 2026-12-25 (#440, #441, #442). Nothing here has been tried on the live site.

## 🏠 Server to server only

Your app calls us from **its own server**. A key is a password for your whole organisation's links:

- **never** put it in a phone app, a desktop app, a web page or anything else you hand to people
  ([D-163](decisions/D-163-our-own-apps-connect-through-their-servers-first.md)). Anything shipped to people can be read by them.
- your phone or web app talks to your server; your server decides what that person may do, then calls us.

Direct calls from phones and browsers are a later stage and are not built.

## 🔑 Keys

| Question | Answer |
| --- | --- |
| How many? | One key for each app (and another for its test set-up), so one can be withdrawn without stopping the rest |
| Which permissions? | The fewest that work. Most apps need `urls:read` and `urls:write`. Add `urls:delete`, `urls:erase`, `analytics:read` or `qr:link` only if the app uses them |
| Where to keep it? | In your server's secret store or an environment variable. Never in the code, a repository, a log, a ticket or a chat |
| How to change it? | Make a new key in the dashboard (**API Keys**), switch the app to it, check it works, then revoke the old one |
| It leaked, or was sent over plain `http://`? | Revoke it at once and make a new one. Then list what changed (`updated_since`) to see whether anybody used it, and tell us |

A key stops working when the account that owns it stops being the organisation's administrator, is
suspended, has an unconfirmed email address, must set a new password or has Terms waiting to be
accepted. So give each app's organisation a dedicated account and keep it in order. Only the
`https://` address works: a plain HTTP call is refused with `403` `https_required`, and the key in it
must be treated as leaked.

## 🧱 Every call

- Send `Authorization: Bearer <your key>`.
- Judge a reply by its HTTP status and `error.error_code`, never by the words in `error.message`.
- Log `meta.requestId` (also in the `X-Request-Id` header), and quote it when you report a problem.
- All dates are UTC.

## 🔁 When to try again

Give each thing you want made its own `Idempotency-Key` (a UUID), **save it with your own record before
sending**, and use the same value on every retry. The value lasts 24 hours. **A retry later than
that makes a new link**, so before retrying old work, look for the link first (by QR id, or with
`updated_since`).

| What you got | What to do |
| --- | --- |
| No reply at all (timeout, dropped connection) | Send the same call with the same `Idempotency-Key`. `GET`, `PUT` and `DELETE` are safe to send again as they are |
| `429` `rate_limit_minute`, `rate_limit_daily`, `create_limit_hourly`, `erase_limit_daily`, `too_many_failed_attempts` | Wait for `Retry-After` seconds, then send it again. After `too_many_failed_attempts`, check your key first |
| `503` with `Retry-After` (`service_unavailable`, `plan_check_failed`, `create_limit_busy`, `link_limit_busy`, `create_failed`, `code_generation_failed`, `maintenance`) | Wait that long, then send the same call with the same value. If the database was failing, the same value may then answer `409` `idempotency_unfinished` for up to 24 hours: treat it as the row for that below |
| `503` `tags_not_saved` | Send the same `PUT` again |
| `503` `api_disabled` | The API is switched off. Do not hammer it: try much later |
| `409` `idempotency_in_progress` | Your first call is still running. Wait for `Retry-After`, send it again |
| `409` `idempotency_unfinished`, a `500` on a create (`create_outcome_unknown` among them), or a bulk row with `create_outcome_unknown` | A link may or may not exist. After `idempotency_unfinished`, wait a minute, then look with `GET /urls?updated_since=` (or by QR id) before making another with a **new** value |
| `409` `idempotency_key_reused` | A fault in your program: one value was used for two different requests |
| `409` `idempotency_reply_removed` | It worked earlier and the link has since been erased. Nothing to do |
| `409` `alias_taken` | Choose another custom code |
| `409` `qr_uuid_already_linked` | The QR code already has a link: use `error.existing_short_code` when it is given |
| `409` `link_blocked_by_staff` | Do not retry. Ask us |
| `409` `qr_uuid_mismatch` (erasing) | The QR code id you sent is not the link's own, so nothing was erased. Check which link you mean; do not send it again unchanged |
| `403` `link_limit_reached` | Switch other links off, or ask us about your plan |
| `401`, any other `403`, `404`, `422`, `400`, `413` | Sending it again will not help. Fix the cause |

Stop after a few attempts, wait longer each time, and put the work in a queue rather than keeping a
person waiting. **One bulk call** (`POST /urls/bulk`) is replayed whole, failed rows included: send the
rows that failed again as a new request with a new value. **First list your links** for any row with
`create_outcome_unknown`: that link may already exist.

**Limits** that matter to an app: requests per minute (per key) and per day (per organisation), and
1,000 new links per key per hour. See [API.md](API.md).

## 🕵️ Privacy

- **No personal data in short codes, titles, tags, your erasure `reference` or `Idempotency-Key`
  values.** Use numbers or random ids. A code stays for ever, even after its link is erased.
- A destination address can hold personal data. Do not put names, email addresses or passwords in it
  if you can avoid it.
- Your app decides who may see which link: the API only knows your organisation.

**Erasing**, when a person asks your app to remove their data (the key needs `urls:erase`, and only
links made through the API can be erased):

```http
POST /api/v1/erasures/abc123

{"confirm": "erase", "reference": "request-5012"}
```

A link with a QR code also needs `qr_external_uuid` (or `qr_external_id`). It cannot be undone.
`history_erased` is `false` until the click history has been cleared too, which takes at least ten
minutes: send the same call again to see. What goes, what stays and what is not reached is listed in
[API.md](API.md). Remove your own copies as well.

## 🔄 Keeping in step

1. The first time, read everything: call `GET /urls` **without** `updated_since`. On each later look,
   call `GET /urls?updated_since=<time>`. Either way, follow `nextCursor` with `after` until it is
   `null`.
2. For the next look, use the `meta.timestamp` of the **first page** of this one, less a few minutes.
3. Expect to see some links twice; store them by `short_code`.

A click is not a change. A link that was switched off is listed with `is_active: false`;
`blocked_by_staff: true` means you cannot switch it on. **An erased link is not listed at all**:
`GET /urls/{code}` answers `404`. Look up one QR code's link with `qr_external_uuid` or
`qr_external_id`.

## 🧪 Trying it on a test site

- Ask us for the test address (for example `https://beta.go2my.link/api/v1`) and to be named for it:
  only keys of administrators and named people work there
  ([D-090](decisions/D-090-named-peoples-api-keys-work-on-test-sites.md)).
- **Test sites use the live database.** A link you make there is a real link. Use made-up addresses,
  and switch the links off when you have finished.
- When something is created on a test site, the stricter of the test and live limits applies
  ([D-086](decisions/D-086-test-site-limits-are-the-stricter.md)).
- Links **cannot be erased** from a test site (`not_on_test_site`).

## 📷 CueRCode: setting up

The full check-list, for whoever looks after our server, is in
[DEPLOYMENT.md, "Setting up the organisation that CueRCode uses"](DEPLOYMENT.md#-setting-up-the-organisation-that-cuercode-uses-361).
In short:

1. A dedicated account and organisation, on the Enterprise plan.
2. A key with `urls:read`, `urls:write` and `qr:link` (add `analytics:read` or `urls:erase` only if used).
3. Switch on `cuercode.integration_enabled`, and `cuercode.allow_external_shortcode` if CueRCode
   chooses the short codes.
4. Create with `qr_external_uuid` and `qr_external_id`, and an `Idempotency-Key`. Change the destination
   with `PUT` when the QR code's target changes. Read totals with the statistics routes.

## 🐘 A small PHP example

[examples/go2mylink_api_example.php](examples/go2mylink_api_example.php) makes a link safely, changes
it and finds the link of a QR code, with the retry rules above. It reads the address and the key from
`G2ML_API_BASE` and `G2ML_API_KEY`:

Do not type the key on the command line: it stays in the shell's history and can be seen in the
list of running programs. Let your server's secret store set the variable, or read it in:

```sh
export G2ML_API_BASE=https://go2my.link/api/v1
export G2ML_API_KEY="$(cat /path/to/your/key-file)"   # a file only your app's account can read
php go2mylink_api_example.php record-5012
```

It is an example to learn from, not a library: a real app would queue long waits instead of sleeping.
