# ⚖️ Go2My.Link — questions for the legal review

**Issue:** #322. **Why:** launch waits for this review
([D-014](decisions/D-014-legal-review-before-launch.md)).
**Written:** 2026-11-30, from the program code and starting data at commit `093e804`.
**Checked again:** the same day, boxes 1, 6, 8, 12, 17 and 18 and missing fact M6 against the newer
commits `e806fd7` and `c3938f3`, and parts of boxes 3, 5, 13, 14, 16, 21, 23, 24, 25 and 26 corrected
from that code. Everything else still describes `093e804`.

## 📘 The service

Go2My.Link is run by MWBM Partners Ltd (trading as MWservices). It makes long web addresses short
(`g2my.link/abc`) and sends anyone who opens a short link on to the long one. People can use the
home page without an account, or create an account to manage links, see click statistics, work in an
organisation (a team), and use a programming interface (an "API", for other software) on a plan that
allows it. They can also publish a "LinksPage": one public page of links at `lnks.page/theirname`.
Account holders and organisations are the customers; people who click links, view pages, use the
contact form or are invited to a team are affected without having an account. The company is
described as being in the United Kingdom, with hosting in the United States (DreamHost).

## 🧭 How to read this

- **Nothing here is legal advice.** It sets out facts and asks questions.
- "Today" means what the code does at the commit named above for that box, with the settings a new
  installation starts with. It was read, not tried on a live server or in a browser. A live database may differ.
- "Wording" is the English written into the pages. The database can replace it; the legal page texts
  in the starting data were compared, and the only differences found were in link labels such as
  "Contact Us".
- ⚠️ **Look first** marks a choice the project team thinks is the most likely to be refused. It is a
  guide to reading order, not a legal opinion.
- "Owner" is the person who runs the project (`Salem874`). `D-065` and similar are the owner's
  written decisions in [decisions/](decisions/README.md). `#348` and similar are issue numbers.
- "For the developer" names the file to change.
- "Review box" means one of the 18 yellow `{{LEGAL_REVIEW_NEEDED}}` boxes now shown to visitors on
  the legal pages (13 at `093e804`; five were added since). A setting
  (`legal.hide_review_placeholders`, off today) can hide them. D-014 rules out launching with them
  hidden and the wording unchecked.
- Three technical terms used below: **Do Not Track ("DNT")** and **Global Privacy Control ("GPC")**
  are settings a browser can send with every request, asking websites not to track the person. A
  **CSRF token** ("cross-site request forgery" token) is a secret code put into each form, so that
  another website cannot make a visitor's browser send the form without them knowing.
- The full list of personal data held is in [privacy/data-inventory.md](privacy/data-inventory.md).

## ⚠️ Look first

| Box | Choice |
| --- | --- |
| [11](#box-11) | Internet addresses and other details in the activity log are kept with no time limit (D-065) |
| [12](#box-12) | A disguised form of an e-mail address that has no account is kept with no time limit (D-083) |
| [8](#box-8) | A display choice is remembered on the server when optional cookies are not allowed (D-077) |
| [16](#box-16) | Nobody is erased at the starting settings |
| [10](#box-10) | Old records, including internet addresses and old keys, are copied across unchanged (D-018) |
| [23](#box-23) | Security records keep the internet address of visitors who ask not to be tracked |
| [1](#box-1) | The Privacy Policy makes statements the code does not meet |

---

## 🔐 Privacy notice

<a id="box-1"></a>

### 1. Statements in the Privacy Policy that do not match the service ⚠️ Look first

- **Question:** How should each statement below be reworded, or must the service change instead?
- **Today and wording:**

| Section | The page says | What happens |
| --- | --- | --- |
| 3 | "Generating aggregate, anonymised usage statistics" | Detailed records with internet addresses are kept (box 11) |
| 5 | The table of service providers lists only DreamHost; a paragraph under it names companies the visitor's browser contacts directly | Whether that is complete is box 3 |
| 7 | Data is kept "only for as long as necessary to fulfil the purposes for which it was collected, or as required by law" | Several kinds have no time limit (boxes 11 to 15) |
| 8.4 | In the dashboard you can "download, modify, or delete your data" | The download does not hold everything (box 18), no screen for changing the e-mail address was found, and erasure needs a job that is off (boxes 16 and 17) |
| 12 | With a "do not track" signal we "Disable non-essential analytics collection" and "Do not record detailed click metadata beyond what is necessary for the redirect service" | Security records, fault records and cookie-choice records are still made, with the internet address. Section 2.6 now says so; Section 12 does not (box 23) |

  Five statements listed here at `093e804` have since been corrected in the pages (#349, commit
  `176e8f3`): screen resolution (2.2), the cookie names `PHPSESSID` and `g2ml_csrf` (2.5 and 11,
  now one list shared with the Cookie Policy, box 6), "bcrypt" (10.1, now "Argon2id, or bcrypt on a
  server where Argon2id is not available"), the claim that every API request uses CSRF tokens (10.1),
  and "strictly necessary" in Section 2.6.
- **Owner decision:** None on these statements.
- **Risk if wrong:** A published notice that is untrue.
- **For the developer:** `web/Go2My.Link/public_html/pages/legal/privacy/index.php` and the
  translation seeds in `web/_sql/seeds/`.
- **Answer:**

<a id="box-2"></a>

### 2. Legal bases for using personal data

- **Question:** Is each basis right? In particular, may click records about people who are not
  customers be made without their consent?
- **Today:** A click is recorded whatever the visitor chose in the cookie banner, unless the browser
  asks not to be tracked. The record holds the full internet address, browser details, the referring
  page and more. Link owners see totals, referrers, countries (paid plans), browsers and a count of
  different addresses, not the raw records. Looking up country from the address, and recording
  advertising tags, are both off.
- **Wording (Section 4):** Consent is given as the basis for "Optional marketing communications,
  non-essential cookies, analytics beyond basic service operation". Legitimate interest covers
  "Security monitoring, abuse prevention, service improvement, aggregate analytics". No optional
  marketing messages were identified in the service.
- **Owner decision:** None. Proposed bases per kind of data are in the data inventory, section 3.
- **Risk if wrong:** Data collected with no valid basis; the notice lists the wrong one.
- **For the developer:** `web/_functions/activity_logger.php`, `web/G2My.Link/public_html/index.php`.
- **Answer:**

<a id="box-3"></a>

### 3. Who receives data (review boxes: Privacy, Section 5, two boxes)

- **Question:** Are all recipients disclosed correctly, and is an agreement needed with each?
- **Today:** DreamHost hosts the web pages, database, files and e-mail. Visitors' browsers also fetch
  files from jsDelivr and cdnjs (Cloudflare). A LinksPage owner can show pictures from any web
  address, which then receives the visitor's internet address. When switched on (off today),
  Cloudflare Turnstile or Google reCAPTCHA ("are you human" checks) receive data. A Google Translate
  tag is added for other languages; the site's own security rules should block it (not tried in a
  browser). The public API documentation no longer contacts anyone else: Redoc's logo from
  `cdn.redoc.ly` is blocked (D-152, seen in a browser on 14 December 2026, #421).
- **Wording:** "We use trusted third-party providers to help operate the Service. These providers
  only process data on our behalf and under our instructions:" followed by DreamHost only, "Web
  hosting, database hosting, and email services", "United States". Since #349 a paragraph under the
  table says: "Your browser also contacts some companies directly, which gives them your IP address
  and details of your browser: jsDelivr and cdnjs (Cloudflare), which deliver design files for our
  pages; whoever hosts a picture or icon that a LinksPage owner has added to their page; Gravatar, only if we switch on its profile
  pictures; and, when a CAPTCHA check is switched on for a form, Cloudflare or Google." It does not
  mention Google Translate. Also: "We do not sell your
  personal data. We have never sold personal data and have no plans to do so. We do not share your
  data with third parties for their own marketing purposes." Further headings cover law enforcement
  and business transfers.
- **New wording to review (#351, D-120):** a paragraph, shown only while the leaked password check is on,
  under the one above: "When you choose a new password (when you sign up, change it or reset it), our
  server asks the Have I Been Pwned service (api.pwnedpasswords.com) whether that password is on its
  list of passwords leaked from other websites. We send it only the first five characters of a
  scrambled form of the password (a SHA-1 hash) and compare the rest ourselves. We do not send it
  your password, your name, your email address or your internet address; like any web request, ours
  shows it our server's internet address. We do not check passwords when you sign in." It is new text
  (seed 135), not yet reviewed by a lawyer. Questions for the review: is the service a recipient that
  needs a data agreement, is the sentence about the internet address enough, and does the service's
  location need a line in Section 6. The checking is on by default; setting
  `security.password_leak_check` to 0 stops it and hides the paragraph.
- **Review box text:** "This section should be reviewed by a qualified legal professional to ensure
  all data sharing arrangements are accurately disclosed, and that appropriate Data Processing
  Agreements (DPAs) are in place with all third-party providers." The second box, under the new
  paragraph: "How these companies are described, and the safeguards for sending data to them, needs
  legal review."
- **Owner decision:** None. The CAPTCHA checklist row A43 asks for the pages to name the provider
  ([D-042](decisions/D-042-fix-captcha-before-launch.md) fixes the check).
- **Risk if wrong:** Undisclosed sharing; missing agreements.
- **For the developer:** the privacy page; `web/_functions/` (CAPTCHA), `web/_includes/header.php`,
  `web/_includes/translate_widget.php`.
- **Answer:**

<a id="box-4"></a>

### 4. Transfers outside the UK and Europe (review box: Privacy, Section 6)

- **Question:** Which safeguard covers each transfer, and is a written transfer assessment needed?
- **Today:** The code cannot show any safeguard. Where backups are held is not known.
- **Wording:** "MWBM Partners Ltd is based in the United Kingdom. However, our hosting
  infrastructure is located in the United States (DreamHost)..." and "we ensure that appropriate
  safeguards are in place", listing adequacy decisions, "Standard Contractual Clauses (SCCs)" and
  "Supplementary technical and organisational measures".
- **Review box text:** "A legal professional should review the specific transfer mechanisms in use
  (e.g., UK International Data Transfer Agreement, EU SCCs, or adequacy decisions) and confirm that
  a Transfer Impact Assessment (TIA) has been conducted for US transfers, particularly in light of
  the UK-US Data Bridge and EU-US Data Privacy Framework."
- **Owner decision:** None.
- **Risk if wrong:** Unlawful transfer; the notice claims protections that do not exist.
- **For the developer:** the privacy page.
- **Answer:**

<a id="box-5"></a>

### 5. Children and minimum age (review boxes: Privacy, Section 2.1; Terms, Section 3)

- **Question:** Is 16 the right minimum age, is a tick box enough to check it, and how should the
  other ages in the pages be brought into line?
- **Today:** Since #355 (commit `ec375f8`) the sign-up form has a box to tick, "I confirm that I am
  16 or over", and the sign-up form makes no account without it. No date of birth is asked or
  stored. Three kinds of account never ticked it: accounts that existed before this change,
  accounts copied from the old service (box 10), and the first administrator made by the installer.
  Since #365 (D-095) those accounts are shown the same box, with the Terms box, the next time they
  use the site, and cannot use their dashboard, make links or use their API keys until both are
  ticked. Until then their short links and LinksPages keep working, and they can still download
  their data, delete their account, correct their details on their profile (D-109) and sign out. Nothing is done about someone who never comes
  back, and nothing checks whether an existing account holder is under 16; the page does not say
  what someone under 16 should do. A LinksPage with a link marked as adult content asks visitors to
  confirm they are 18 or older; nothing else checks age.
- **Wording:** Privacy, Section 2.1, and Terms, Section 3 (new): "You must be 16 or over to create an
  account..." The older sentences below are still on the pages. Privacy, Section 9: "The Service is
  not directed at children." "We do not knowingly collect personal information from children under
  the age of 13." "We do not knowingly process personal data of individuals under the age of 16 without parental consent. In jurisdictions where
  the age of digital consent is lower (but not below 13), we comply with the local threshold." It
  promises to "take immediate steps to delete such data". Terms, Section 1: "You must be at least 13
  years of age to use the Service... If you are under 18, you represent that your parent or legal
  guardian has reviewed and agreed to these Terms on your behalf." Age check: "This page contains
  age-restricted content. Please confirm you are of legal age (18+) to continue."
- **Review box text (both pages):** "The minimum age of 16 for an account needs legal review,
  including how it fits with the other ages stated in the Terms and the Privacy Policy."
- **Owner decision:** D-085 (minimum age 16 at sign-up) and D-084 (sign-up requires accepting the
  Terms). Both are in the newer code line's `docs/decisions/`.
- **Risk if wrong:** Children's data held unlawfully; a self-declared age check may not be enough.
- **For the developer:** privacy and terms pages, `pages/register/index.php`,
  `web/_includes/terms_accept_page.php` (#365), `web/_functions/adult_content.php`.
- **Answer:**

---

## 🍪 Cookies

<a id="box-6"></a>

### 6. The cookie list and the Cookie Policy (review boxes: Cookie Policy, Section 3; Privacy, Section 11)

- **Question:** Is the list below enough, and which items need consent? In particular, is the
  "Keep me signed in" cookie (`G2ML_SIGNIN`, #368) strictly necessary because the person asked for it
  by ticking the box, or must the cookie choice also allow it? Today it is listed as essential and the
  tick alone decides (D-100).
- **Today:**

| Name | Holds | Lasts | When set |
| --- | --- | --- | --- |
| `G2ML_SESSION` | A random session number. On our server it leads to the sign-in (for a signed-in person: e-mail address, name, role, organisation and more; see M6), form security tokens, the language, and a display choice: one made while optional cookies are not allowed, the account's saved choice while signed in, or the one carried on after sign-out (box 8) | Until the browser closes. Signing out deletes it and a new one is set at once | On go2my.link only when a page has a form, when a person signs in, or when a language or display choice is held without optional cookies (#369, D-159); on g2my.link, lnks.page and the dashboard, every request, including short links and LinksPages. The cookie choice does not switch it off |
| `G2ML_SIGNIN` | A random sign-in code matching a record of the sign-in on our server (no name, e-mail address or password). Keeps the person signed in after the browser closes (#368) | Until sign-out, or 30 days after the last use (global administrators: 24 hours); both are settings. Using the site renews it at most once a day | Only when the person ticks "Keep me signed in" as they sign in (the box starts unticked, D-100), whatever the cookie choice |
| `g2ml_consent` | The cookie answers and the policy version answered | 365 days (a setting) | When a choice is made |
| `g2ml_locale` | Language | 30 days from the latest page visit | Only while optional cookies are allowed |
| `g2ml_theme` | The display choice: colour scheme, contrast, colour-blind colours, reduced movement | 365 days | Only while optional cookies are allowed; main site and dashboard only |
| `g2ml_agegate` | A signed expiry time, no birth date | 24 hours | After confirming age on a LinksPage |
| Offline files (`go2mylink-v4`, `go2mylink-admin-v4`) | Copies of a few of the site's own files | Until replaced or cleared | Main site and dashboard, whatever the choice |

  "Optional cookies are allowed" means the visitor accepted them or, where an administrator has
  switched the banner off, did not refuse them; never while the browser sends Do Not Track or Global
  Privacy Control (at the normal setting). The browser-storage copy of the theme (`g2ml-theme`) is no
  longer written; the code now deletes it. Test copies add their own name to the session, consent
  and display cookies, and give people allowed in a pass cookie (`G2ML_TEST_PASS_ALPHA` and similar)
  that the public pages leave out (D-091).
- **Wording:** Since #349 (commit `176e8f3`) the Cookie Policy, Section 3, and the Privacy Policy,
  Section 11, print the same list from the code, with the details above. The policy says of
  third-party cookies: "Our own code sets none. When a CAPTCHA check (Cloudflare Turnstile or Google
  reCAPTCHA) is switched on for a form, that company's script runs in the page and may set its own
  cookies or store its own data. We have not checked which." Essential cookies "hold a random session
  number, your cookie answers or a signed age confirmation, not your name or email address"; the
  session row says what the number leads to on our server. Since #367 that row also names the account's
  saved display choice and the one carried on after sign-out (box 8).
- **Review box text (both pages):** "The list of cookies and stored files, and the wording that goes
  with it, needs legal review, including which of them need consent."
- **Owner decision:** [D-061](decisions/D-061-cookie-choice-made-real.md) (the choice really
  controls optional cookies).
- **Risk if wrong:** Cookies set without consent or not disclosed.
- **For the developer:** `web/_functions/browser_storage.php` (the one list), cookie and privacy
  pages; #333, #349.
- **Answer:**

<a id="box-7"></a>

### 7. The cookie banner and preferences (review box: Cookie Policy, Section 4)

- **Question:** Are the banner, its categories and the re-asking periods acceptable?
- **Today:** Nothing optional is stored before a choice. "Accept All" accepts Analytics, Functional
  and Marketing, although there are no analytics or marketing cookies. In "Customise", a switch is on
  only if that browser accepted it before. A choice lasts one year. A browser that asks not to be
  tracked keeps optional cookies off. Declining does not stop click records (box 2).
- **Wording:** Banner: "We Use Cookies" / "We use cookies to improve your experience. Essential
  cookies are required for the site to function. You can choose which optional cookies to allow." /
  buttons "Accept All", "Essential Only", "Customise". Categories: "Help us understand how visitors
  use the site so we can improve it." (Analytics); "Used to deliver relevant advertising and track
  campaign effectiveness." (Marketing). The policy says "We do not use marketing or advertising
  cookies" and, under "Analytics (Future)", that such cookies "will only be set with your consent".
- **Review box text:** "Cookie consent mechanism details (banner behaviour, granularity of controls,
  re-consent intervals) should be reviewed for compliance with UK GDPR, the Privacy and Electronic
  Communications Regulations 2003 (PECR), and ePrivacy requirements."
- **Owner decision:** D-061.
- **Risk if wrong:** Consent collected for unused or unclear purposes may not count.
- **For the developer:** `web/_includes/cookie_banner.php`.
- **Answer:**

<a id="box-8"></a>

### 8. Remembering a display choice after cookies are refused ⚠️ Look first

- **Question:** May a visitor who has not allowed optional cookies have their display choice
  remembered on our server until the browser closes, using the essential session cookie to find it?
  May a signed-in person's choice be saved on their account whatever their cookie choice?
- **Today:** **Built** (#354, commit `e77df43`). A display choice is four settings: colour scheme,
  higher contrast, colour-blind-friendly colours and reduced movement. While optional cookies are not
  allowed (refused, not yet answered while the banner is on, or a Do Not Track or GPC signal), a
  choice is held in the visitor's session on our server, found through the session cookie, and used
  until the browser closes. A signed-in person who saves a choice on the Display settings page also
  has it stored on their account, whatever their cookie choice, and it is used when they next sign
  in; after signing out it is held in the session for the rest of the visit. Once optional cookies
  are allowed, the choice goes into the `g2ml_theme` cookie for a year. g2my.link and lnks.page
  follow the device only. The account's choice is in the data download and is cleared at erasure.
  The session file on the server is not deleted when the browser closes; how long the host keeps it
  is not known (M6).
- **Wording** (changed by #367, seed `117`; not yet reviewed): Cookie Policy, display cookie row:
  "Remembers your display choice: colour scheme, contrast, colours and movement. If optional cookies
  are not allowed, the choice is held on our server and used until you close your browser. If you
  save a choice while signed in, it is also stored on your account, whatever your cookie choice."
  Privacy Section 2.1 has a new line: "Your display choice (colour scheme, contrast, colours and
  movement), if you save one on the Display settings page while signed in. It is stored on your
  account whatever your cookie choice, including when your browser sends Do Not Track or Global
  Privacy Control, and is used on the main website and dashboard while you are signed in, and in the
  same browser after you sign out (until you close it, or for a year if you allow optional cookies).
  It is kept until you change it or your account is erased." Privacy Section 2.5 now says: "While
  they are not allowed, a display choice you make is held on our server, found through the session
  cookie, and used until you close your browser. If you save a display choice while signed in, it is
  also stored on your account, whatever your cookie choice." The Display settings page says "Saved
  until you close your browser." or "Saved to your account." The banner, reopened after refusing,
  says "At the moment, remembering your language and theme is refused."
  **Changed by #373 (seed `134`, key `cookie.current_refused_v2`; not yet reviewed).** The refused
  sentence read as untrue for a signed-in person, whose saved display choice is kept on their account
  whatever the banner says. **Old:** "At the moment, remembering your language and theme is refused."
  **New:** "At the moment, remembering your language and theme in cookies in this browser is refused. A display choice you save while signed in is still kept on your account." The "allowed" and "Do Not Track" banner
  sentences are unchanged.
- **Owner decision:** [D-077](decisions/D-077-display-choice-storage.md) (changes D-061 in part),
  with [D-078](decisions/D-078-all-display-modes-before-launch.md),
  [D-079](decisions/D-079-short-sites-follow-the-device-only.md) and
  [D-082](decisions/D-082-account-display-choice-wins-at-sign-in.md). Choices such as high contrast
  or reduced motion may suggest something about a person's health or disability.
- **Risk if wrong:** Doing something the visitor refused.
- **For the developer:** `web/_functions/display.php` (`g2ml_displaySave()`); #354.
- **Answer:**

<a id="box-9"></a>

### 9. "Do not track" signals and changes to the Cookie Policy (review boxes: Sections 5 and 6)

- **Question:** What legal effect do the two browser signals have (Do Not Track, "DNT", and Global
  Privacy Control, "GPC"), and how must people be told of changes or asked again?
- **Today:** With either signal, optional cookies stay off and a click only adds to a daily total.
  Some records are still made (box 23). No re-asking on a policy change was tested.
- **Wording:** "When we detect that DNT is enabled, we will not set any non-essential cookies or
  engage in any cross-site tracking." GPC is treated "as a request to opt out of non-essential
  cookies and any data sharing". Privacy, Section 12, calls GPC "A valid opt-out of the sale or
  sharing of personal information (CCPA)" and "An objection to processing for targeted advertising
  purposes". Changes: "If we make material changes to this policy... we will notify you by displaying
  a prominent notice on our service or, where appropriate, requesting your consent again."
- **Review box texts:** "DNT/GPC implementation details and the legal effect of these signals under
  UK GDPR and applicable regulations should be confirmed by legal counsel." and "Notification and
  re-consent requirements for material cookie policy changes should be reviewed for UK GDPR and PECR
  compliance."
- **Owner decision:** [D-044](decisions/D-044-dated-tallies-for-no-tracking-visits.md) (daily totals
  with no personal details).
- **Risk if wrong:** A promise about signals or notices that is not kept.
- **For the developer:** cookie and privacy pages, `activity_logger.php`.
- **Answer:**

---

## 🗓️ Retention (how long data is kept)

<a id="box-10"></a>

### 10. Copying the old service's records unchanged ⚠️ Look first

- **Question:** May old accounts, links and the whole click history be reused, complete with old
  internet addresses, user names and old secret keys? When must the old database be destroyed?
- **Today:** A one-off command copies everything. It has been tried only on invented data. Moved
  accounts arrive switched on and treated as confirmed; people set a new password by e-mail. Project
  notes say the old database holds passwords in readable form; nothing in the code deletes it. Links
  with no organisation go to the owner's account.
- **Wording:** The Privacy Policy says nothing about the move.
- **Owner decision:** [D-010](decisions/D-010-old-data-export.md),
  [D-015](decisions/D-015-old-database-password.md) (retire the old database user after the move),
  [D-018](decisions/D-018-old-history-copied-exactly.md),
  [D-028](decisions/D-028-old-links-without-organisation.md),
  [D-034](decisions/D-034-old-accounts-arrive-confirmed.md),
  [D-038](decisions/D-038-erasure-cleans-moved-history.md) (erasure cleans moved records).
- **Risk if wrong:** Unlawful reuse; old passwords exposed.
- **For the developer:** `web/_sql/move_old_data.php`, `docs/MIGRATION_PLAN.md`.
- **Answer:**

<a id="box-11"></a>

### 11. Activity records, including internet addresses, kept with no time limit ⚠️ Look first

- **Question:** May these records be kept for ever? If not, what period applies to which details?
- **Today:** One log holds clicks, LinksPage views, sign-ups, sign-ins, changes and e-mails sent:
  full internet (IP) address, browser details, referring page, device, account number, organisation,
  destination and further details. New e-mail addresses are disguised; older and moved records can
  hold them in full. Nothing is removed because of age. An administrator can set a period; both are
  "never" by default. Only erasing an account removes identifying details, and that is off (box 16).
  This also covers people with no account.
- **Wording (Section 2.2 at starting settings):** "IP address, kept with your browser details in the
  record of a click or other action, such as signing up or signing in, with no time limit. Neither is
  removed because of the age of the record..." **Section 7:** "These records, including the IP
  address and browser details, are kept with no time limit: they are not deleted automatically, and
  nothing is removed from them because of their age..." The same section opens with "only for as long
  as necessary". The exact sentences change with the settings.
- **Owner decision:** [D-065](decisions/D-065-activity-records-are-not-anonymised-by-age.md) (remove
  nothing by age; reverses an earlier 90-day removal),
  [D-064](decisions/D-064-clean-up-starts-off-until-moved-data-checked.md),
  [D-050](decisions/D-050-purge-may-keep-a-row-one-day-longer.md).
- **Risk if wrong:** Keeping more than needed, for longer than needed; the removal cannot be applied
  to records the public has been told are kept without a new notice.
- **For the developer:** `web/_functions/legal_facts.php`, settings
  `retention.activity_log_anonymise_days` and `retention.activity_log_purge_days`.
- **Answer:**

<a id="box-12"></a>

### 12. Failed sign-ins for e-mail addresses with no account ⚠️ Look first

- **Question:** May we keep, with no time limit, a disguised form of an e-mail address typed at
  sign-in that has no account (first letter, domain and a keyed code), with the internet address?
  Its owner has no account through which to ask for removal.
- **Today:** **Built** (#348, commit `3d567cc`). Such an attempt is now written to the activity log as
  a security record: the disguised address (first letter or digit, domain and a keyed code, or the
  word "nocode" if the server's secret key is missing), the internet address and, normally, browser
  details and the referring page. At most 10 records of this kind an hour are written for one
  network address. With Do Not Track, GPC, or activity logging switched off, the record is still
  made, but without the disguised address, browser details, referring page or location; the internet
  address stays (box 23). Like other activity records it has no time limit (box 11). Separately, a
  scrambled form of the internet address is kept about a day to limit attempts. The disguised form is
  still personal data.
- **Wording:** Section 7's activity row says sign-in records "hold the account number and sometimes
  a shortened form of the email address used: the first unaccented letter or digit before the @ sign
  (if there is one), the domain and, normally, a code that lets account erasure find it", and now
  adds: "Security events (such as failed sign-ins, including those using an address that has no
  account and so no account number, ...) are also recorded when general activity logging is switched
  off or your browser asks not to be tracked; those records then leave out the page you came from,
  your browser details and your location, but keep your IP address." It does not say how somebody
  with no account could ask for such a record to be removed.
- **Owner decision:**
  [D-083](decisions/D-083-unknown-address-sign-in-failures-keep-the-masked-form.md) (keep it; says
  it needs this review's approval).
- **Risk if wrong:** Data about non-customers, who cannot easily use their rights.
- **For the developer:** `web/_functions/auth.php`, `web/_functions/log_redaction.php`, #348.
- **Answer:**

<a id="box-13"></a>

### 13. Periods for fault records, invitations, cookie choices and contact messages

- **Question:** Are these periods right, including deleting a person's only proof of a cookie choice?
- **Today:** Fault records 90 days; invitations not accepted 30 days after expiry; cookie choice
  records 6 years; saved contact messages 12 months. All can be changed; 0 means never. **None is
  deleted until the clean-up is switched on** (a launch step). Accepted invitations are kept with no
  limit. Notes of choices and invitations can stay in the activity log with no limit. The e-mailed
  copy of a contact message is never deleted by the code. Saved contact messages are read by global
  administrators. The saved message itself holds no internet address, but sending the form also
  writes activity records: `contact_form` and, normally, `send_email` (the e-mail to the team,
  `web/_functions/email.php`). Between them they hold the sender's **internet address**, browser
  details, referring page and, if signed in, account number, with whether a subject was given,
  whether a copy was saved and whether the e-mail went. They hold no name, sender's e-mail address,
  subject or message text. They are not made when the browser sends Do Not Track or GPC, or when
  activity logging is off, and have no time limit (box 11). Privacy Section 2.7 says this since
  #367.
- **Wording:** Section 7 table rows "Fault records", "Organisation invitations", "Cookie choice
  records" and "Contact form messages", for example "An automatic clean-up deletes a saved message
  once it is older than the number of months kept (12)... The copy sent by email to our team is not
  deleted by these steps." While the clean-up is off they say "kept with no time limit at present".
  Section 2.7: "When you send us a message with the contact form, we collect your name, email
  address, subject (if you give one) and message. We email it to our team and also save a copy, so
  that we can read it and reply. Our global administrators can read saved messages."
  Section 2.7, second paragraph (added by #367, seed `117`; not yet reviewed): "When you send a
  message that passes our checks, we also make records in our activity log: one of the message being
  sent and, normally, one of the email to our team. They are made even if the email or the saved
  copy then fails. Between them they hold the date and time, your internet (IP) address, your
  browser details (and the browser, operating system and type of device worked out from them), the
  address of the page that referred you, the address of our page that received the form, your
  account number if you are signed in, whether you gave a subject, whether a copy of your message
  was saved and whether the email was sent. We do not put your name, email address, subject or
  message into these records. They are not made if activity logging is switched off, if your browser
  sends Do Not Track or Global Privacy Control while we are set to honour those signals (our normal
  setting), or if we are set to treat every visitor as asking not to be tracked. The
  'Click/analytics data' and 'Activity/audit logs' rows in Section 7 say how long these records and
  the details in them are kept." The Section 7 "Contact form messages" row still says "We do not
  store your IP address or browser details with it", which is about the saved message only.
  **Changed by #373 (seed `134`, keys `legal.privacy_retention_messages_notes_v2`, `_v2_pending` and
  `_v2_kept`; not yet reviewed).** The sentence read as a flat denial although the activity records
  made when the form is sent do hold an IP address and browser details. **Old:** "We do not store
  your IP address or browser details with it." **New:** "The saved message itself holds no IP address
  or browser details. Sending the form also writes records in our activity log, which do hold them;
  Section 2.7 says what those records hold and when they are not made." The rest of the row (the
  three variants for the clean-up being on, off or at no limit) is unchanged.
- **Owner decision:** [D-062](decisions/D-062-retention-periods-configurable.md),
  [D-067](decisions/D-067-contact-messages-are-saved.md),
  [D-073](decisions/D-073-contact-messages-kept-12-months.md).
- **Risk if wrong:** Kept too long, or proof deleted too soon.
- **For the developer:** `legal_facts.php`, seeds `098`, `099`; `contact_messages.php`;
  `pages/contact/index.php` (the activity record).
- **Answer:**

<a id="box-14"></a>

### 14. Things with no time limit and no clean-up

- **Question:** What period, if any, is needed for each?
- **Today:** Accounts, including unused or unconfirmed ones; the last sign-in internet address (until
  replaced); short links, even after expiry; daily click totals (no visitor details); records of
  rights requests and staff notes on them; accepted invitations; the list of people named for the
  test sites (box 25); the log kept by the data-breach tool
  (administrator, internet address, reason); the e-mail inbox; the web server's own logs and backups
  (not checked); the web server's own session files (M6). Session records are deleted some time
  after they expire, or 30 days after last use once ended: about 1 page load in 100 on the live site
  starts this, and the timed clean-up job does it too when running. API request records older than
  30 days are deleted **only by chance**: about 1 API request in 100 on the live site starts the
  deletion, and no timed job does it, so while the API is little used old records stay longer.
  Form-attempt codes, and the test sites' one-time sign-in hand-overs, become due for deletion about a
  day after they stop working, and are deleted by the timed job or, now and then, on a page load,
  whether or not the clean-up is switched on.
- **Wording:** Section 7: short links "No automatic time limit"; "Daily click counts... These totals
  are not deleted." Session data: "Duration of session", "Signing out ends the session at once. The
  record of it is deleted later by an automatic clean-up." API records: "deleted once they are more
  than 30 days old, by a clean-up that runs now and then while the API is being used." The breach
  log, rights requests, mailbox, server logs and backups have no row.
- **Owner decision:** None. D-062 covers only the four kinds in box 13.
- **Risk if wrong:** Missing retention periods in the notice.
- **For the developer:** data inventory, sections 1, 3 and 5.
- **Answer:**

<a id="box-15"></a>

### 15. Wording for a clean-up or erasure that is not running

- **Question:** May the notice say erasure requests wait with no end date? May we launch like that?
- **Today:** On a new installation both the clean-up and erasure are off, and no timer calls the
  jobs. The page words itself from the settings, so it says so.
- **Wording:** "Accounts are not being erased automatically at present, so after that period your
  request waits and your account is kept until erasure is running." and "Requests are not being
  carried out automatically at present..." Elsewhere Section 8 still says "We will respond to all
  verified rights requests within 30 days."
- **Owner decision:** D-064; [D-008](decisions/D-008-timed-jobs-trigger-configurable.md) (the owner
  chooses what starts the jobs).
- **Risk if wrong:** Legal deadlines missed; contradictory notice.
- **For the developer:** `legal_facts.php`; checklist rows A46 and A51.
- **Answer:**

---

## 🧽 Erasure and access

<a id="box-16"></a>

### 16. Nobody is erased at the starting settings ⚠️ Look first

- **Question:** What must be in place at launch for erasure requests to be met in time?
- **Today:** A person asks and can cancel for 30 days. Only a timed job erases, and it is off and in
  report-only mode; no screen erases an account. The job works in limited batches. Active global
  administrators are e-mailed if a run has a problem. If runs stop, nobody is e-mailed: the staff
  timed-jobs page (global administrators only) shows a warning when timed jobs are switched on and no
  run has been recorded for more than 3 hours (a setting, 1 to 168 hours), or none at all. Only
  someone who opens that page sees it, and it is about timed jobs as a whole, not the erasure job on
  its own.
- **Wording:** Delete-account pages and Section 7 (box 15). Privacy dashboard: "You can ask for your
  account to be erased, and choose whether your short links are switched off or keep working. This
  cannot be undone after the grace period."
- **The hold on the last global administrator (#461, D-173; added 2026-12-25, not part of the reading
  dated above):** a global administrator's request is accepted but not carried out while no other global
  administrator can be relied on (able to sign in, with no end date on the role, and not waiting to be
  erased). The page and the confirmation e-mail say so and say what to do. It has **no end by itself**, so
  it can run past the time limit for answering an erasure request (in the UK and EU, normally one month).
  **To confirm:** is the hold lawful, is the wording enough, and must it end after a set time?
- **Owner decision:** D-008, D-064, D-173.
- **Risk if wrong:** Erasure requests not carried out.
- **For the developer:** `web/_functions/data_rights.php`, `cron.php`, `timed_jobs.php`; checklist
  row A46.
- **Answer:**

<a id="box-17"></a>

### 17. What erasure keeps

- **Question:** Is each item below lawful to keep, and does the wording say so? In particular, can a
  record that still carries the account number be described as kept "with nothing that identifies
  you"?
- **Today:** Kept after erasure:
  - **The account row itself, emptied.** Its account number, organisation, role, suspended flag and
    the dates it was made and last changed stay. Name, e-mail address, user name, password, last
    sign-in time and address, and the staff notes on the account are cleared.
  - **Cookie-choice records, with the account number.** The internet address, browser details and
    session number are cleared.
  - **Every rights request, with the account number**, its type, status, dates and link and
    organisation choices. The reason the person gave is cleared. A staff-notes field on the request
    (`adminNotes`) is not cleared; no screen writes to it today.
  - **Activity records.** On the person's own records the internet address, browser details,
    location, referring page and page address are removed, and so is the account number, except on
    records of things the person did to other people's accounts, memberships or links
    (`G2ML_ERASURE_AUDIT_ACTIONS`, which includes the breach tool), where it stays. **The details
    written with each record (its `logData`) are kept on all of them**; only the person's e-mail
    address (in full or disguised) and their LinksPage addresses are replaced inside it. Clicks made
    while signed in keep country, place, browser and system names and referrer.
  - **Fault records:** the error text stays, with the e-mail address and user name replaced.
  - Every short link's code and destination (which may contain personal data); links the person
    chose to keep working (30 days, 90 days, 1 year or for ever); an organisation's links when others
    remain in it, and that organisation's API keys made by the person, switched off and renamed
    "[erased]"; staff block and plan-change "who did it" numbers; account type grants; a blocked
    entry for a removed web address; contact messages sent from an address the person never
    confirmed; sent e-mails, server logs, backups and the old database.

  A sole member chooses whether organisation details are removed; if asked by e-mail and silent for
  30 days, they are removed. A breach response (box 21) cancels every e-mailed link of this kind. A
  person not yet erased is sent a new link, with a new waiting time, when their erasure is next
  tried. A person already erased cannot be sent one, because their address is no longer held, so
  their organisation's details are removed at the original deadline (D-092).
- **Wording, changed by #356 (seed `134`; not yet reviewed).** The code is the final word: erasure
  keeps the account number on records of things the person did to other people's accounts,
  memberships or links (`G2ML_ERASURE_AUDIT_ACTIONS`), keeps the person's account number among the
  details of records of things OTHER people did to them (removing them from an organisation, changing
  their role, giving or taking away an account type), keeps the details written with every activity
  record (`logData`, with the person's e-mail address and LinksPage addresses replaced), and keeps
  the account number on cookie-choice and erasure-request records. So the sentence "kept only with
  everything that identifies you removed" was untrue, and so was "nothing that identifies you" on
  the delete page. The wording now says what is kept; the code is unchanged. The decision to keep
  those things is the owner's, and the question to you stays as above.

  **Privacy, Section 7, account data row** (keys `legal.privacy_retention_account_notes_v2` and
  `_v2_waiting`; the second starts "Accounts are not being erased automatically at present..."):
  - **Old:** "...any notes our staff wrote about you, and the internet (IP) addresses and browser
    details recorded about you are removed. Records of what was done with your account, such as
    sign-ins and changes, are kept only with everything that identifies you removed. We keep a record
    that you accepted or refused cookies (which kind, when, and under which version of our notice),
    without your IP address or browser details, so that we can show we asked you properly. We also
    keep the record of your request to be erased. If you are the only member of an organisation..."
  - **New:** "...any notes our staff wrote about you, and the internet (IP) addresses recorded about
    you are removed. Records of what was done with your account, such as sign-ins and changes, are
    kept, but the IP address, browser details, location and page you came from recorded in them are
    removed, and your email address and your LinksPage addresses are replaced wherever they appear in
    them. Your account number is also removed from them, except on records of things you did to other
    people's accounts, memberships or links (such as changing a member's role or inviting someone to
    an organisation), which keep it. Records of things other people did to you, such as changing your
    role in an organisation or removing you from one, also keep your account number among their
    details. The details of what was done, written inside each record (for example which link,
    organisation or role), are kept. Records of clicks you made while signed in are treated a little
    differently: they keep the country and place, the names (but not the exact versions) of the
    browser and system, the type of device, the page you came from, how the link was reached (such as
    a QR code scan) and any tracking tags, which are part of the link owner's statistics. We keep a record that you accepted or
    refused cookies (which kind, when, and under which version of our notice), with your account
    number but without your IP address or browser details, so that we can show we asked you
    properly. We also keep the record of your request to be erased, with your account number. If you
    are the only member of an organisation..." (the rest is unchanged).

  **Delete-account page** (seed `134`):
  - `delete.warning_kept_records` **Old:** "A few records are kept with nothing that identifies you:
    the record of your request to be erased, your cookie choices (without your IP address or browser
    details), and counts of activity and clicks that cannot be connected to you." **New**
    (`delete.warning_kept_records_v2`): "A few records are kept, with your account number: the record of your request to be erased and your cookie choices (without your IP address or browser details). Records of what you did in your account are kept too, without your IP address or browser details, and without your account number except on records of things you did to other people's accounts, memberships or links. Records of things other people did to you, such as a role change or being removed from an organisation, keep your account number among their details. Counts of activity and clicks that cannot be connected to you are kept as well."
  - `delete.warning_analytics` **Old:** "Click analytics and usage data associated with your account
    will be anonymised." **New** (`delete.warning_analytics_v2`): "Your IP address and browser details are removed from the click and usage records connected to your account, and so is your account number, except on records of things you did to other people's accounts, memberships or links. Records of things other people did to you, such as a role change or being removed from an organisation, keep your account number among their details. Records of clicks you made while signed in keep the country and place, the names (but not the exact versions) of the browser and system, the type of device and the page you came from."
  - Unchanged: "Your profile and personal information will be permanently removed." and "Every link
    keeps its short code and the address it points to...".

  **Privacy, Section 7, activity log row** (keys `legal.privacy_retention_activity_notes_v2_kept`,
  `_v2_kept_all` and `_v2_purged`; only the last sentence changed, the rest of each is as seed `107`):
  - **Old:** "If your account is erased, the details that identify you are removed as described in the
    account data row."
  - **New:** "If your account is erased, what is removed from these records and what is kept is
    described in the account data row."

  **Not changed, for the reviewer to see:** the delete page's "Your feedback is anonymous and helps us
  improve our service." (the reason is stored with the account number, see below). Two things are
  also kept as they are in the code and not mentioned in these sentences: the API keys of an
  organisation that still has other members (switched off and renamed "[erased]"), and a referring
  page that is the person's own LinksPage address.

- **Old wording, before #356:** Privacy, Section 7: "Your name, email address, username, password, sign-in sessions,
  API keys, any notes our staff wrote about you, and the internet (IP) addresses and browser details
  recorded about you are removed. Records of what was done with your account, such as sign-ins and
  changes, are kept only with everything that identifies you removed." The kept account number,
  the kept `logData` and an organisation's kept API keys differ from this.

  Delete-account page: "Your profile and personal information will be permanently removed."; "Click
  analytics and usage data associated with your account will be anonymised."; "A few records are
  kept with nothing that identifies you: the record of your request to be erased, your cookie
  choices (without your IP address or browser details), and counts of activity and clicks that
  cannot be connected to you."; "Every link keeps its short code and the address it points to,
  including a link that is switched off, so check that those addresses contain nothing personal."
  The request and cookie-choice records still carry the account number, which is also on the emptied
  account row and on the activity records that keep it. Under the box for a reason for leaving, the
  page says "Your feedback is anonymous and helps us improve our service." The reason is stored with
  the account number on the request; it is cleared only at erasure, so a request that is cancelled
  keeps it.
- **Owner decision:** [D-017](decisions/D-017-erased-account-links.md),
  [D-021](decisions/D-021-kept-links-one-choice.md),
  [D-022](decisions/D-022-team-links-stay-with-team.md),
  [D-030](decisions/D-030-erased-link-addresses-kept.md),
  [D-031](decisions/D-031-sole-member-organisation-choice.md), D-038,
  [D-039](decisions/D-039-removed-address-shows-not-found.md),
  [D-040](decisions/D-040-org-choice-asked-later.md),
  [D-041](decisions/D-041-deleted-organisation-keeps-links-inactive.md),
  [D-047](decisions/D-047-undeliverable-question-retry-then-erase.md).
- **Risk if wrong:** Personal data kept after erasure; an untrue promise.
- **For the developer:** `data_rights.php` (list `G2ML_ERASURE_AUDIT_ACTIONS`).
- **Answer:**

<a id="box-18"></a>

### 18. The data download (right of access)

- **Question:** What must the download contain, and may Free users get only 30 days of click counts?
- **Today:** It holds: the account (account number, organisation handle, user name, e-mail address,
  names, picture address, time zone, language, role, active and suspended flags, confirmation,
  password-change and account dates, whether two-step sign-in is on, last sign-in time and internet address, the display choice,
  and the date and version of accepting the Terms); every link the account created, with private
  notes, category, tags, campaign tags, settings, any staff block date and click counts; cookie
  choices and sessions with internet addresses and browser details; earlier download and deletion
  requests; API keys (name, permissions and dates, never the key); account types; the
  organisation's handle and name, and for its only active member also its details, web addresses
  and categories; invitations and contact messages for the confirmed address; the test sites the
  person is named for; and their LinksPages, including their own HTML and CSS, with the links on
  them. It leaves out, and the page names: secrets; security details (failed sign-ins, locks,
  forced resets, checking codes, file locations, short-lived records); activity, error and API
  request records, including the person's own with their internet addresses; visitor statistics
  (each visit, last click time, daily totals, counts older than the plan's period); staff notes,
  reasons and who acted; other people's details, including invitations the person sent and changes
  they made to other accounts; other organisation records; messages and invitations for
  unconfirmed or other addresses; and copies outside the database (e-mails, server records,
  backups, old files, the old service). The field-by-field list is in the data inventory,
  section 5.1. A Free user's click counts cover 30 days although older figures are stored. The link
  expires after 48 hours; the file is deleted only if the clean-up is on, or at erasure.
  (A half-written file, or one no request points at, goes once 3 hours old when any clean-up runs.)
- **To confirm:** May activity, error and API request records, and staff notes about the person, be
  left out of an access request? May the answer to a request for them be given by hand?
- **Wording:** Export page: "Under data protection laws such as GDPR and CCPA, you can ask for a
  copy of the personal data held about you. This page makes a JSON file... holding the items listed
  below. It does not hold everything..." followed by the lists "What's Included" and "What's Not
  Included", ending "To ask about anything left out, contact us." Privacy dashboard: "Download a
  copy of your account data, links, LinksPages and other records as a JSON file. Some records are
  left out; the export page lists them." The e-mail sent when it is ready: "...It does not hold
  everything: the export page lists what is left out." The full words are in
  `web/_sql/seeds/115_data_export_contents_words.sql`. The links item says: "...The counts cover the
  period your plan shows, which is the last 30 days on the Free plan."
- **Owner decision:** [D-048](decisions/D-048-export-click-counts-30-days-on-free.md) (asks for this
  review), [D-096](decisions/D-096-data-download-gains-the-missing-items.md) (add the missing
  items, name what is left out, a lawyer confirms).
- **Risk if wrong:** An incomplete answer to an access request, presented as complete.
- **For the developer:** `data_rights.php` (`g2ml_requestDataExport()`), `data_export.php`,
  `_admin/public_html/pages/privacy/export/`, `_includes/email_templates/data_export_ready.php`.
- **Answer:**

<a id="box-19"></a>

### 19. Rights, how to use them, and people without accounts

- **Question:** Are the listed rights and time limits right, and how must requests from people with
  no account be handled?
- **Today:** Signed-in people can request a download or erasure, change name and time zone, and set
  cookie choices. The e-mail address cannot be changed on screen. There is no tool for restricting
  use, objecting, or serving a person with no account; those are by e-mail, with no written
  procedure found.
- **Wording:** Section 8 lists rights under UK and EU GDPR (access, rectification, erasure,
  restriction, portability, objection, withdrawal of consent), California (know, delete, opt out of
  sale, non-discrimination) and Brazil. "We will respond to all verified rights requests within 30
  days. If the request is complex or we receive a large number of requests, we may extend this period
  by an additional 60 days, and we will inform you of the extension." Its introduction speaks of
  "the key frameworks we comply with".
- **Owner decision:** None.
- **Risk if wrong:** Rights missed or wrongly stated; laws claimed that are not met.
- **For the developer:** privacy page; data inventory, sections 5 and 11.
- **Answer:**

---

## 🛡️ Security records and incidents

<a id="box-20"></a>

### 20. Security claims on the legal and sales pages (review box: Privacy, Section 10)

- **Question:** May each claim be made as written, and is the disclaimer suitable?
- **Today:** Sensitive settings (secret values) are encrypted; names, e-mail addresses and internet
  addresses are stored without field-by-field encryption. Whether every site forces HTTPS depends on
  the host and was not checked. No record of staff reading personal data was found. No written
  incident procedure beyond the breach tool and the inventory's proposal.
- **Wording:** Privacy, Section 10: "All communication between your browser and our servers is
  encrypted using TLS/SSL. All three domains... enforce HTTPS."; "Access to personal data is
  restricted to authorised personnel on a need-to-know basis"; "Regular review of security practices
  and access controls"; "Incident response procedures..."; "...We cannot guarantee absolute
  security..." Sales pages: "Sensitive data encrypted with AES-256, role-based access for teams, and
  an activity log of important actions." / "Sensitive data encrypted at rest with AES-256..." /
  "Encryption for sensitive data, role-based access and an activity log."
- **Review box text:** "A security professional and legal counsel should review this section to
  ensure all technical and organisational measures are accurately described, and that the disclaimer
  language is appropriate for the jurisdictions in which the Service operates."
- **Owner decision:** None.
- **Risk if wrong:** Misleading security statements.
- **For the developer:** privacy, home, features and about pages.
- **Answer:**

<a id="box-21"></a>

### 21. Data breaches: who is told, and when

- **Question:** What must be recorded and reported, by whom, how fast, and in what words?
- **Today:** A global administrator can cancel all passwords, sign everyone out, e-mail reset links
  and pause API keys. Since #351 (commit `c3938f3`) it also cancels the e-mailed links that ask a
  person whose account is being erased what should happen to their organisation's details; people already
  erased cannot be asked again, so those details are removed at the original deadline (box 17).
  It is refused on test sites. Reporting to a regulator or to people is manual.
  Nothing alerts anyone automatically that a breach happened. No named contact, deputy, breach
  register or notice wording exists.
- **Wording:** The reset e-mail comes from the tool and may not contain what a legal notice needs.
- **Owner decision:** [D-060](decisions/D-060-breach-pauses-api-keys.md),
  [D-075](decisions/D-075-breach-response-refused-on-test-sites.md), and D-092 (cancelled links of
  erased accounts are not re-sent; in the newer code line's `docs/decisions/`).
- **Risk if wrong:** Deadlines missed; incomplete notices.
- **For the developer:** `web/_functions/breach_response.php`; data inventory, section 10.
- **Answer:**

<a id="box-22"></a>

### 22. The promise not to sue security researchers, and reply times

- **Question:** Is this commitment acceptable? It takes effect when published in the public code
  repository's default branch, which may be before launch (checklist row A3).
- **Today:** Written in `.github/SECURITY.md`. Each site publishes `security@go2my.link` as the
  contact; whether that address receives mail has not been confirmed.
- **Wording:** "Testing for a vulnerability is welcome, and treated as authorised, as long as it
  stays inside these limits:" (own account and data only; no disruption; no social engineering;
  report at once). "Research that stays inside these limits will not lead to a legal claim from us,
  even where it technically involves accessing a system without prior permission for that specific
  test." Targets "not promises": reply within 5 working days, a fix or plan within 30 days.
- **Owner decision:** [D-059](decisions/D-059-security-contact-address.md) (address only).
- **Risk if wrong:** The company gives up claims, or appears to permit more than intended.
- **For the developer:** `.github/SECURITY.md`.
- **Answer:**

<a id="box-23"></a>

### 23. Security records for visitors who ask not to be tracked ⚠️ Look first

- **Question:** May these be kept, with the internet address and no time limit, and what must both
  policies say?
- **Today:** With DNT or GPC, failed sign-ins, lockouts, password resets, consent choices, erasure
  and download events, staff and membership changes and similar are still recorded with the internet
  address. Browser details, referring page and location are left out; sign-in and reset records also
  leave out the e-mail address. Sessions, fault records, API records, consent records and scrambled
  form-attempt codes are also still made. Since #348 the same security records are also made when
  activity logging is switched off.
- **Wording:** Section 3 mentions only the scrambled form-attempt codes: "This is recorded even if
  your browser sends Do Not Track or Global Privacy Control". Section 12 says we "Disable
  non-essential analytics collection" and, for a click: "Still count your click on a short link, by
  adding one to that link's total for the day. Nothing else about the visit is stored with it..."
  Since #349, Privacy Section 2.6 and Cookie Policy Section 5 say that with either signal we "still
  keep some records that include your IP address, such as security records, fault records and
  records of your cookie choices", and Section 7's activity row says security events keep the IP
  address (quoted in box 12). Sections 3 and 12 were not changed to match.
- **Owner decision:** D-065 (no age limit); D-044 (daily totals; also needs this review, checklist
  row A45).
- **Risk if wrong:** Tracking people who objected, without telling them.
- **For the developer:** `activity_logger.php`, `g2ml_activitySecurityRecords()`.
- **Answer:**

<a id="box-24"></a>

### 24. Limits on the public forms

- **Question:** Is keeping a scrambled internet address to limit form use acceptable and described?
- **Today:** A keyed code of the address, the form and the time, deleted after about a day. Used for
  sign-up, contact, password reset, failed sign-ins, home-page link making and also the request for a
  new confirmation e-mail, which the wording does not name (checklist row A48). Since #348 (commit
  `3d567cc`) the same table (`tblFormAttempts`) is also used to cap security records: at most 10 of
  one kind an hour are written for one network address (for example failed sign-ins with an unknown
  address, refused security tokens and reached limits). Nobody is refused or let in because of this
  count; it only limits what is logged.
- **Wording:** "Limiting how often the sign-up, contact, password-reset and home page link forms can
  be used from one connection, and asking for a CAPTCHA after repeated failed sign-ins, using a
  scrambled (keyed hash) form of your IP address..." and the "Form attempt records", "About 1 day"
  row. About the cap, Section 7's activity row says only: "Repeats from one connection are not all
  recorded."
- **Owner decision:** None.
- **Risk if wrong:** An incomplete notice.
- **For the developer:** privacy page; seed `085`; `form_rate_limit.php`,
  `g2ml_securityLogPlace()` in `activity_logger.php`.
- **Answer:**

<a id="box-25"></a>

### 25. Test sites using live personal data

- **Question:** Is it acceptable that pre-release versions of the software use the live database?
- **Today:** Alpha, beta and release-candidate sites share it. Some settings are kept separately;
  personal data is not. Since #357 (commit `bcbf89b`) only signed-in global administrators and
  people named for that test site may use it; everyone else gets a sign-in or "not allowed" page.
  An API key works on a test site only if its owner may use that site, and the site's pictures,
  styles and scripts need a hidden pass cookie given to people let in. Anyone let in still reaches
  live data with unfinished code. Two new tables hold personal data:
  - `tblTestCopyAccess`: who is named for which test site, who named them and when. Kept until staff
    remove the name or the account is erased, with no time limit (box 14). Each change is also
    written to the activity log as a staff record.
  - `tblTestCopyHandOvers`: one-time codes (stored only scrambled) that carry a sign-in from the
    main test address to the test dashboard, short-link and LinksPage addresses, with the account
    number and the address. Each works once for about a minute and is deleted about a day after it
    expires.
- **Wording:** The contact-message note mentions "which copy of the site (live or test) took it",
  and the Cookie Policy says some cookie names differ on test sites. The Privacy Policy does not
  mention the list of named people or the sign-in hand-overs.
- **Owner decision:** [D-029](decisions/D-029-test-sites-shared-database.md),
  [D-056](decisions/D-056-test-copies-of-four-kinds-of-data.md); D-086 to D-091 (who may use the
  test sites and how; in the newer code line's `docs/decisions/`).
- **Risk if wrong:** Personal data exposed to less-tested software.
- **For the developer:** `docs/DEPLOYMENT.md`, `web/_functions/test_gate.php`, migration `057`.
- **Answer:**

---

## 📜 Terms and pricing claims

<a id="box-26"></a>

### 26. How people agree to the Terms and see the notices

- **Question:** Is the sign-up tick box enough to bind account holders, and is use of the site enough
  to bind anyone else? Must short-link and link pages carry a privacy link?
- **Today:** Since #355 (commit `ec375f8`) the sign-up form has a box to tick, "I accept the Terms and
  have read the Privacy Policy", with a link to each, and the sign-up form makes no account without
  it. The date and time and the Terms version are saved on the account. Accounts that existed before
  this change, accounts copied from the old service and the installer's first administrator have no
  acceptance recorded. Since #365 (D-095) they are shown both boxes (the same words, with links to the
  Terms and the Privacy Policy) at their next use of the site, on every page and every way of being
  signed in, and the date and version are saved in the same way when they tick them; until then
  only the acceptance page, the legal and help pages, pages opened from e-mailed links, their
  profile (correcting their details, D-109), the data download, account deletion and signing out
  are open to them, their API keys are paused (D-108), and their short links and LinksPages keep
  working. Until they come back they have accepted nothing, yet their links stay live. Changing the
  Terms version does not ask anyone again (D-110: not built before launch). Links are in the footer of the main
  site. None was found in the lnks.page page builder or the short-link page program (not checked
  again).
- **Wording:** Terms, Section 1: "By accessing or using the services... you agree to be bound by
  these Terms of Use". Privacy, Section 1: "If you do not agree with our data practices, please do
  not use the Service." Terms, Section 13, and Privacy, Section 13: continued use "constitutes your
  acceptance" of changes. All pages show version 1.0, last updated 2026-02-23, although the text has
  changed since; Privacy Section 13 promises both change with the policy.
- **Owner decision:** D-084 (sign-up requires accepting the Terms) and D-095 (older accounts are
  asked at their next sign-in), in the newer code line's `docs/decisions/`.
- **Risk if wrong:** Terms not binding; notice not given.
- **For the developer:** `pages/register/index.php`, `web/_includes/terms_accept_page.php`,
  `web/_functions/terms.php` (#365), migration `056`
  (adds the empty columns), `web/_sql/migrations/002_migrate_users.sql`, the setup wizard (`web/_functions/setup/`),
  `linkspage_renderer.php`, settings
  `legal.*_version` and `legal.last_updated` (checklist row A3).
- **Answer:**

<a id="box-27"></a>

### 27. Disclaimers and warranties (review box: Terms, Section 9)

- **Question:** What statutory disclaimer wording is needed?
- **Today:** Shown as below.
- **Wording:** "The Service is provided on an "as is" and "as available" basis, without warranties of
  any kind, either express or implied. We do not guarantee that the Service will be uninterrupted,
  error-free, secure, or free from viruses or other harmful components." and "We do not guarantee any
  specific level of uptime or availability..."
- **Review box text:** "This section requires professional legal review to include specific statutory
  disclaimer language applicable under the laws of England and Wales, including but not limited to
  disclaimers of implied warranties of merchantability, fitness for a particular purpose, and
  non-infringement."
- **Owner decision:** None.
- **Risk if wrong:** Disclaimer ineffective or unfair.
- **For the developer:** `pages/legal/terms/index.php`.
- **Answer:**

<a id="box-28"></a>

### 28. Limits on liability (review box: Terms, Section 10)

- **Question:** Are the exclusions and cap enforceable for consumers and businesses?
- **Today:** Only a Free plan can be used; nothing is paid.
- **Wording:** Excludes "indirect, incidental, special, consequential, or punitive damages, including
  but not limited to loss of profits, data, use, goodwill, or other intangible losses." Cap: "the
  greater of: (a) the total amount you have paid to us in the twelve (12) months preceding the claim,
  or (b) one hundred pounds sterling (£100)." Carve-out for death or personal injury caused by
  negligence, fraud and anything that cannot be limited.
- **Review box text:** "...ensure the limitation of liability provisions are enforceable under the
  laws of England and Wales, comply with the Consumer Rights Act 2015 and the Unfair Contract Terms
  Act 1977, and appropriately address both consumer and business users."
- **Owner decision:** None.
- **Risk if wrong:** The company's liability is not limited.
- **For the developer:** terms page.
- **Answer:**

<a id="box-29"></a>

### 29. Indemnity (review box: Terms, Section 11)

- **Question:** Is this reasonable, especially against consumers?
- **Wording:** "You agree to defend, indemnify, and hold harmless MWBM Partners Ltd... from and
  against any and all claims, damages... (including but not limited to legal fees) arising from:" use
  of the Service, breach of the Terms or law, breach of third-party rights, and content submitted.
- **Today:** Shown as above.
- **Review box text:** "...ensure the indemnification clause is reasonable and enforceable under the
  laws of England and Wales, particularly with respect to consumer users where such clauses may be
  considered unfair terms."
- **Owner decision:** None.
- **Risk if wrong:** An unfair term.
- **For the developer:** terms page.
- **Answer:**

<a id="box-30"></a>

### 30. Governing law, right to change or stop, and content licence

- **Question:** Are these clauses acceptable?
- **Today:** Shown as below.
- **Wording:** "laws of England and Wales" with exclusive courts there, plus a consumer saving
  (Section 12). "We reserve the right to modify, suspend, or discontinue any part of the Service at
  any time, with or without notice." (Section 2). Licence over user content "to use, host, store,
  reproduce, and display your content solely for the purpose of operating and providing the Service",
  continuing "for a reasonable period thereafter" (Section 5). The Copyright Notice's version adds
  "distribute" and "cache" and says it "terminates when your content is deleted". "We are not liable
  for any loss or damage arising from your failure to protect your account credentials." "Each
  individual may maintain only one personal account."
- **Owner decision:** None. Links people keep after erasure continue to be used (D-017, D-021).
- **Risk if wrong:** Unfair or conflicting terms.
- **For the developer:** terms and copyright pages.
- **Answer:**

<a id="box-31"></a>

### 31. Terms about links, plans and the API that the service may not match

- **Question:** How should these be worded?
- **Today:** No code deletes or expires a link for inactivity. Only the Free plan is available; paid
  plans cannot be bought. Free has no API access.
- **Wording:** "Free-tier short URLs may be subject to expiration after a period of inactivity or if
  the Service is discontinued. Paid plans may offer extended or permanent URL retention..." "Certain
  features may only be available to users on paid subscription plans." "API access... (subject to
  plan limits)"; "rate limits that vary by subscription plan". Acceptable Use Policy, Section 7, says
  the same about limits.
- **Owner decision:** [D-020](decisions/D-020-pricing-page-only-true.md),
  [D-025](decisions/D-025-free-no-api-30-day-statistics.md),
  [D-033](decisions/D-033-demoted-admin-keys-stop.md).
- **Risk if wrong:** Misleading terms.
- **For the developer:** terms and acceptable use pages.
- **Answer:**

<a id="box-32"></a>

### 32. Pricing page and sales claims

- **Question:** Are the claims and the way limits are described fair and complete?
- **Today:** Free allows 50 switched-on links, 30 days of statistics without country figures and no
  API. Older figures are stored but not shown. If the limit cannot be checked, the link is allowed;
  a staff unblock may take someone over it.
- **Wording:** "The Free plan is available now. Paid plans are coming." / "You can create a link, or
  switch one back on, while fewer than 50 are switched on. A link past its end date still counts
  until it is switched off. Without an organisation the 50 are your own; in an organisation they are
  shared by all members." / "Click statistics for your links, showing the last 30 days, without
  country figures. This limits what you can see; it does not delete older figures." / "Paid plans are
  coming. They cannot be bought yet." / "You can also shorten links on the home page without an
  account. Hourly and daily limits apply." Home page: "Fast Redirects", "Lightning-fast URL
  resolution", "Detailed Analytics", "Enterprise Security". Help pages were not checked for this
  list.
- **Owner decision:** D-020, D-025,
  [D-024](decisions/D-024-enforce-free-link-limit.md),
  [D-036](decisions/D-036-unblock-may-exceed-limit.md),
  [D-037](decisions/D-037-limit-check-fault-allows.md),
  [D-043](decisions/D-043-free-click-counts-30-days.md),
  [D-046](decisions/D-046-hide-countries-on-free-before-launch.md).
- **Risk if wrong:** Misleading advertising.
- **For the developer:** `pages/pricing/`, `pages/home.php`.
- **Answer:**

---

## ©️ Copyright, acceptable use and published content

<a id="box-33"></a>

### 33. Copyright takedown (review box: Copyright Notice, Section 3)

- **Question:** Is the American-style (DMCA) procedure wanted, must an agent be registered with the US
  Copyright Office, and what does UK law need?
- **Today:** No form or tracking exists; notices go to the contact e-mail (`support@go2my.link` in
  the starting data). Staff can switch a link off by hand. No agent registration is known.
- **Wording:** Lists what a notice must contain, including a statement "under penalty of perjury"; the
  agent is "MWBM Partners Ltd, Attn: Copyright Agent" with an e-mail only. Counter-notices: we "will
  forward it to the original complainant and restore the removed content within 10 to 14 business
  days" unless a court action is filed; the sender consents to "the jurisdiction of the courts in your
  locality".
- **Review box text:** "Formal DMCA agent designation and registration details require professional
  legal review and must be filed with the U.S. Copyright Office if applicable."
- **Owner decision:** None.
- **Risk if wrong:** Loss of protection from liability; promises not met.
- **For the developer:** `pages/legal/copyright/index.php`.
- **Answer:**

<a id="box-34"></a>

### 34. Repeat infringers (review box: Copyright Notice, Section 4)

- **Question:** What thresholds, appeals and steps are needed?
- **Today:** No count of infringements and no appeal process exist in the service.
- **Wording:** "MWBM Partners Ltd maintains a policy for the termination of accounts belonging to
  users who are repeat copyright infringers..." and "We reserve the right to disable any short link,
  LinksPage profile, or user account at any time if we reasonably believe..."
- **Review box text:** "Repeat infringer policy thresholds, appeals processes, and specific
  procedural details require professional legal review to ensure compliance with applicable safe
  harbour provisions."
- **Owner decision:** None.
- **Risk if wrong:** The claimed policy does not exist in a usable form.
- **For the developer:** copyright page.
- **Answer:**

<a id="box-35"></a>

### 35. Ownership, trade marks and other people's software

- **Question:** Are the marks and credits correct and complete?
- **Wording:** Marks listed: "GoToMyLink", "Go2My.Link", "G2My.Link", "Lnks.Page". The page calls the
  service "GoToMyLink" throughout. Credits list only Bootstrap and Font Awesome.
- **Today:** The project also contains other third-party libraries (for example a charting library
  and a location-lookup reader); their notices were not checked.
- **Owner decision:** [D-013](decisions/D-013-brand-spelling.md) (spelled Go2My.Link and Lnks.Page).
  Whether the marks are registered is not recorded.
- **Risk if wrong:** Wrong claims of rights; missing licence notices.
- **For the developer:** copyright page, `web/_libraries/`.
- **Answer:**

<a id="box-36"></a>

### 36. Enforcement discretion (review box: Acceptable Use Policy, Section 6)

- **Question:** Are the discretion and penalty table suitable, do they create promises, and what must
  the Online Safety Act 2023 add (reporting, complaints, risk assessment)?
- **Today:** A global administrator can switch a link off and later restore it. The information page
  then says staff switched it off and hides the destination. No warning, appeal or notice to the link
  owner is built.
- **Wording:** Tiers: Minor "Written warning and request to remediate"; Moderate "URL deactivation
  and/or temporary account suspension"; Severe "Immediate URL removal and account suspension";
  Critical "Permanent ban and referral to law enforcement". Reports to "the National Crime Agency
  (NCA), the Internet Watch Foundation (IWF), and Action Fraud". Section 4: violating links "may be
  disabled... without prior notice. We are under no obligation to notify the URL creator".
- **Review box text:** "...review: (a) the extent of discretion reserved by the Company in
  determining violation severity, (b) whether the enforcement tiers create any binding obligations or
  implied commitments, and (c) compliance with the Online Safety Act 2023 reporting requirements."
- **Owner decision:** [D-023](decisions/D-023-admin-link-switch-before-launch.md),
  [D-026](decisions/D-026-unblocking-restores-state.md),
  [D-027](decisions/D-027-blocked-link-hides-destination.md).
- **Risk if wrong:** Duties under the Act not met; unintended commitments.
- **For the developer:** `pages/legal/acceptable-use/index.php`.
- **Answer:**

<a id="box-37"></a>

### 37. Acceptable use promises the service may not support

- **Question:** Should these be reworded or built?
- **Today:** Reports are by e-mail only, with no tracking of response times. Only LinksPage links can
  be marked as adult (known adult sites are marked automatically); short links have no such control.
  The three-step limit in the code applies to short links that point at other short links on this
  service.
- **Wording:** "We aim to acknowledge all violation reports within 24 hours and to complete our
  investigation within 48 hours of receipt." "URLs linking to legal adult content must be flagged
  appropriately using the content classification tools provided by the Service." "Redirect chains
  consisting of more than three (3) hops may be blocked... This includes chains where multiple URL
  shortening services are used". "We report all instances [of child sexual abuse material] to the
  relevant authorities". The list of banned content includes "Content that is illegal under the laws
  of England and Wales, or under the laws of the jurisdiction in which the user is located."
- **Owner decision:** None.
- **Risk if wrong:** Duties users cannot meet; promises the company cannot keep.
- **For the developer:** acceptable use page, `adult_content.php`, `sp_lookupShortURL.sql`.
- **Answer:**

<a id="box-38"></a>

### 38. LinksPages: sensitive subjects, adult content and impersonation

- **Question:** Are extra conditions, consent or an impact assessment needed?
- **Today:** Public pages may reveal sensitive things (health, beliefs, sexuality) or link to adult
  content. Custom page code is switched off by default. A freed page name can be taken by someone else
  at once (#244). Collecting visitors' e-mail addresses and tracking pixels are not built.
- **Wording:** Privacy, Section 2.4: "A published LinksPage is a public page: everything on it is
  visible to anyone who opens its address, not only to you". Terms, Section 7: pages "that impersonate
  other individuals, brands, or organisations are strictly prohibited", and may be removed "at any
  time and for any reason, including... inactivity".
- **Owner decision:** [D-012](decisions/D-012-announce-linkspage.md).
- **Risk if wrong:** Special-category data without a proper basis; harm to people impersonated.
- **For the developer:** `linkspage_manage.php`, `linkspage_renderer.php`.
- **Answer:**

---

## 🧩 Other

<a id="box-39"></a>

### 39. Our role towards link owners and organisations

- **Question:** For data about people who click a customer's links or are invited by a customer, is
  the company the "controller" (decides why data is used) or a "processor" (acts for the customer),
  and what agreement is needed?
- **Today:** Customers see totals and some details about visitors. Organisation administrators see
  members' names, e-mail addresses and last sign-in, and can invite any e-mail address.
- **Wording:** Privacy, Section 1, names the company as controller. No customer data agreement exists
  in the project.
- **Owner decision:** None.
- **Risk if wrong:** Missing contracts; unclear responsibility.
- **For the developer:** privacy and terms pages.
- **Answer:**

<a id="box-40"></a>

### 40. Impact assessment and which laws apply

- **Question:** Which countries' laws apply to a service open to everyone, is an EU representative
  needed, and is a written data protection impact assessment needed (tracking, sensitive pages, adult
  content, location)?
- **Today:** No assessment is in the project.
- **Wording:** The Privacy Policy names UK, EU, Californian and Brazilian law (Sections 1 and 8) and
  US children's law (Section 9).
- **Owner decision:** None.
- **Risk if wrong:** Duties missed.
- **For the developer:** data inventory, section 2.
- **Answer:**

---

## 📭 Missing facts, documents and checks

These are not wording choices. Someone must supply or confirm each one.

| No. | Missing | Where it matters | Answer |
| --- | --- | --- | --- |
| M1 | Registered company address and company number | Privacy Sections 1 and 14, Terms 14, Copyright 3, e-mails | |
| M2 | Registration with the UK Information Commissioner's Office (ICO), and its number | Privacy, Cookie Policy | |
| M3 | Whether a Data Protection Officer exists. The page tells people to "contact our Data Protection Officer" at the general contact address | Privacy, Section 14 | |
| M4 | Signed processing agreements: DreamHost, and any CAPTCHA, delivery-network or timer provider used | Boxes 3 and 4 | |
| M5 | Transfer safeguard and transfer assessment for the United States | Box 4 | |
| M6 | Where data and backups are really held, and how long host logs, backups, the support mailbox and the web server's session files are kept. A session file holds, for a signed-in person, their account number, e-mail address, name, role, organisation, time zone, picture address and account types; during a forced password reset, a working reset code (it works for an hour at the starting settings); and, for a visitor who has not allowed optional cookies, their display choice. The code sets no clean-up of its own for these files, so the host's settings decide when they are deleted | Boxes 8 and 14 | |
| M7 | EU representative, if needed | Box 40 | |
| M8 | Data protection impact assessment, if needed | Box 40 | |
| M9 | Record of processing, rights-request procedure, breach register, breach contact and deputy, notice wording | Boxes 19 and 21 | |
| M10 | Customer data processing agreement, if needed | Box 39 | |
| M11 | US copyright agent registration, if wanted | Box 33 | |
| M12 | Confirmation that `support@go2my.link` and `security@go2my.link` receive mail. The legal pages take their address from a setting (`support@go2my.link` in the starting data) | All pages | |
| M13 | Trade mark position for the listed names | Box 35 | |

**The 18 review boxes** are covered above: Privacy Sections 2.1, 5 (two boxes), 6, 10 and 11 (boxes
5, 3, 4, 20, 6); Cookie Policy Sections 3, 4, 5, 6 (boxes 6, 7, 9) and 7 (below); Terms Sections 3, 9,
10, 11 (boxes 5, 27 to 29); Acceptable Use Section 6 (box 36); Copyright Sections 3 and 4 (boxes 33,
34).

**Cookie Policy, Section 7 review box:** "Contact information, registered address, and data protection
officer details (if applicable) should be confirmed. Consider whether an ICO registration number should
be included." Answer with M1 to M3 and M12.

## ✍️ Sign-off

| Reviewed by | Date | Commit reviewed | Notes |
| --- | --- | --- | --- |
| | | | |
