# D-176 — The dangerous-link check is built and switched on for launch, sending addresses to Google

- **Date:** 2027-01-02
- **Issue:** #448
- **Question:** Should launch wait for the dangerous-link check, and may it send the addresses people type to Google?
- **Answer:** Build it now and have it on at launch, using Google Web Risk's simple lookup, which sends Google the full address. The privacy page says so, and the wording goes to the legal review (D-014). It covers links made on the website as well as through the API.
- **Rules out:** Launching with the check off; keeping a copy of Google's list on our own server.
- **Where it is implemented:** Not yet done.
- **Supersedes:** nothing.
