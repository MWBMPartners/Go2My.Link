# D-065 — Activity records are not anonymised by age: nothing is removed from them after 90 days

- **Date:** 2026-11-29
- **Issue:** #253
- **Question:** Click records (date, link, internet address, browser, previous page, approximate town) and sign-up and sign-in records (account number, sometimes e-mail address, internet address): what should happen to them once older than 90 days? Account deletion was stated to be a separate matter that already strips identity.
- **Answer:** Remove nothing, from click records or from the account records (the second answer was 'same as clicks'). In the owner's words on the first asking: "we shouldnt delete clean up such analytics data".
- **Rules out:** Removing IP addresses, browser details, account numbers or e-mail addresses from activity records because of their age. Account erasure is unchanged. The clean-up of other things (export files, sessions, form attempts, API request records, and the periods of D-062) is not covered by this answer.
- **Where it is implemented:** Being built with #253: the anonymise period defaults to 0 (never); an administrator can still set one.
- **Supersedes:** #243 decision 7 (removal of IP addresses after 90 days) and decision 31 in that respect; the sentence in D-018 saying the 90-day clean-up applies to moved rows
