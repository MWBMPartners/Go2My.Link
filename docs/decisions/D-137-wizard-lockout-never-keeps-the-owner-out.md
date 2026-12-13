# D-137 — Wrong guesses by a stranger never keep the owner out of the setup wizard

- **Date:** 2026-12-13
- **Issue:** #383
- **Question:** No question was asked of the owner. Applied from the owner's principles (sensible and user-friendly behaviour) after a review found that a stranger could keep the owner out of the wizard by sending wrong passwords, and that a recovery code did not let the owner back in.
- **Answer:** (1) A correct recovery code used while sign-in is locked also lets the person in. (2) A new lock does not end sessions already signed in. (3) Wrong guesses from IPv6 addresses are counted for the whole network block (/64), not for each address. The lock itself still lasts until a recovery code is used.
- **Rules out:** A stranger being able to shut the owner out for as long as they keep guessing.
- **Where it is implemented:** `web/_functions/setup/wizard_access.php`.
- **Supersedes:** nothing.
