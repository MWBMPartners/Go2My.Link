# D-166 — Link destinations are checked with Google Web Risk

- **Date:** 2026-12-23
- **Issue:** #448, #276
- **Question:** Which service should check link destinations for phishing and malware?
- **Answer:** Google Web Risk, in one shared check for the site and the API, before apps let the public make links. Price and terms are confirmed first. An earlier choice recorded for CueRCode (#276, 2026-09-25) also named Google Safe Browsing as a backup and room to add other checkers; build the check so that others can be added, and add Safe Browsing only if its terms allow our use.
- **Added note:** on 2026-11-27, issue #276 recorded that CueRCode does its own safety check before calling Go2My.Link (Google Web Risk plus a second paid provider; Safe Browsing is for non-commercial use only). Go2My.Link's own shared check is still wanted here.
- **Rules out:** A check built into only one of the site or the API. A key kept in the code.
- **Where it is implemented:** Not built yet (#448).
- **Supersedes:** nothing.
