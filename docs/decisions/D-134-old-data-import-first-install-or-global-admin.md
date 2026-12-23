# D-134 — The old-data import runs only on a first install, or for a global administrator

- **Date:** 2026-12-09
- **Issue:** #389, #383
- **Question:** No question was asked: the owner stated this requirement.
- **Answer:** The old-data import (typing in the old database's details, copying, moving and the later "bring newer records") may run only (a) during a first install, before the site has been set up and has a global administrator, or (b) afterwards, only for a signed-in global administrator who has proved who they are again at the start. Nobody else can start, resume or finish it. The command-line route follows the same rule: on an already installed site it asks for a global administrator's user name and password (password from the environment or a hidden prompt, never the command line).
- **Rules out:** Anyone else, including ordinary staff and organisation owners, running the import after install; a way to start the import without being either the installer or a global administrator.
- **Where it is implemented:** `web/_functions/setup/old_import_gate.php` and the command-line route in `web/_sql/move_old_data.php` (this change). The wizard's import stage (#383 W8 with L7) must call the same gate before every step; its tests must prove a refused request does nothing.
- **Supersedes:** nothing. Adds to D-131 and D-133.
