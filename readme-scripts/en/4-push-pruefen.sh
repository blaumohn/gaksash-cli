# ## Check before pushing
#
# The pre-push hook (`sh scripts/install-hooks.sh` sets it up) checks
# the state in a clone: `lint:neu`, `ci:dev` and `ci:preview`. This
# takes 20 to 30 minutes. Git opens the connection to GitHub before the
# hook runs; it can drop while waiting, and the push fails although the
# checks passed.
#
# So the checks can be separated from the push: `push:pruefen` runs the
# same steps as the hook, without a connection to GitHub. `REF` is
# optional (default `HEAD`); the commit of that ref is checked.
#
# ```bash
composer run push:pruefen
composer run push:pruefen -- REF
# ```
#
# After a green check, the shared Git directory holds the marker
# `push-geprueft/<commit>` (an empty file; the main folder and
# worktrees share it). A `git push` of that commit does not check again
# and finishes at once. Without a marker the hook checks as before and
# creates it afterwards; if the connection drops then, repeating `git
# push` is enough. If a step fails, no marker is created. An unknown
# `REF` ends with an error message and no check. There is no switch to
# skip the checks.
#
# After a push to `dev` and for pull requests, the same checks also run
# on GitHub (`.github/workflows/tests.yml`): `lint:neu`, `ci:dev` and
# `ci:preview` as three separate jobs. The local check stays the first
# step; then hardly any runs fail on GitHub.
