# D-111 — What the two other test-site sign-in choices do

- **Date:** 2026-12-01
- **Issue:** #158
- **Question:** What should "send to the live sign-in page" and "one shared sign-in" do now that test sites have their own locked sign-in? Proposed: live page - the test site shows only a button, the person signs in on go2my.link and is brought straight back, and signing out of the test site leaves them signed in on go2my.link. Shared - the same, plus someone already signed in on go2my.link gets in with one click, and signing out on go2my.link signs them out of the test site. Signing in on a test site never signs anyone in on live.
- **Answer:** Yes, build both with these meanings.
- **Rules out:** Signing in on a test site starting a live sign-in; leaving the two choices unbuilt.
- **Where it is implemented:** Not yet built (#158).
- **Supersedes:** nothing
