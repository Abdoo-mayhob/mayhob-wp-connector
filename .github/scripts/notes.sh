#!/usr/bin/env bash
# Prints the readme.txt changelog entry for one version, used as the release notes.
set -euo pipefail
awk -v want="= $1 =" '
  { sub(/\r$/, "") }
  /^== / { in_log = ($0 == "== Changelog ==") }
  in_log && /^= / { on = ($0 == want); next }
  in_log && on
' readme.txt
