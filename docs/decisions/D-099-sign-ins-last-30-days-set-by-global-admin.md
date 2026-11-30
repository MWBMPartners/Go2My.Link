# D-099 — Sign-ins last 30 days, renewed by use, with the length set by a global administrator

- **Date:** 2026-11-30
- **Issue:** #368 (also CueRCode #213 and SIGNula.id #151)
- **Question:** Re-asked because a measured fact showed D-093's question was wrong: a sign-in ends 24 hours after signing in, even while in use, not after 24 hours of not using it. Should it stay, become 24 hours idle with a 7-day limit, or 24 hours idle with no limit?
- **Answer:** None of those. Have a 30-day sign-in like the iHymns one, and ideally let a global administrator set the length. The same applies to CueRCode and SIGNula.id.
- **Rules out:** A 24-hour sign-in.
- **What "like iHymns" means (read from its code):** the sign-in lasts 30 days and using it renews it for another 30 days; signing out ends it. So there is no final cut-off.
- **Where it is implemented:** Not yet built (#368).
- **Supersedes:** the sign-in half of D-093. Forms still last 24 hours (D-093), and D-094 stands.
