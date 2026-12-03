#!/usr/bin/env bash
# Prints the plugin version. Fails if the three places that carry it disagree.
set -euo pipefail

header=$(sed -n 's/^ \* Version: *//p' mayhob-wp-connector.php | tr -d '\r' | head -n1)
const=$(sed -n "s/^define('MAYHOB_VERSION', '\([^']*\)');.*/\1/p" mayhob-wp-connector.php | tr -d '\r' | head -n1)
stable=$(sed -n 's/^Stable tag: *//p' readme.txt | tr -d '\r' | head -n1)

if [[ ! "$header" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo "::error::Version '$header' must be three parts, like 1.2.3" >&2; exit 1
fi
if [[ "$header" != "$const" || "$header" != "$stable" ]]; then
  echo "::error::Version mismatch: header=$header MAYHOB_VERSION=$const readme Stable tag=$stable" >&2; exit 1
fi
if ! grep -q "^= $header =" readme.txt; then
  echo "::error::readme.txt has no changelog entry '= $header ='" >&2; exit 1
fi
echo "$header"
