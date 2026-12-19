#!/usr/bin/env bash
# Prepare a release on dev — the one place the version is bumped:
#
#   tools/release.sh minor     # 1.12.0 → 1.13.0 (new features)
#   tools/release.sh patch     # 1.12.0 → 1.12.1 (fixes)
#   tools/release.sh major     # 1.12.0 → 2.0.0  (breaking changes)
#   tools/release.sh 1.13.0
#
# Sets src/Version.php and renames CHANGELOG.md's `## [Unreleased]` to
# `## [<version>] — <today>`. Then commit, push dev, merge dev → main:
# release.yml tests it, tags it, and Packagist publishes the tag.
# Refuses without release notes under `## [Unreleased]`.
set -euo pipefail
cd "$(dirname "$0")/.."
die() { echo "$1" >&2; exit 1; }
[ $# -eq 1 ] || die "Usage: tools/release.sh patch|minor|major|<x.y.z>"
CURRENT=$(sed -n "s/.*const VERSION = '\(.*\)';.*/\1/p" src/Version.php | head -1)
IFS=. read -r MA MI PA <<< "$CURRENT"
case "$1" in
  patch) NEXT="$MA.$MI.$((PA + 1))" ;;
  minor) NEXT="$MA.$((MI + 1)).0" ;;
  major) NEXT="$((MA + 1)).0.0" ;;
  *) [[ "$1" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || die "Unknown bump \"$1\"."; NEXT="$1" ;;
esac
[ "$NEXT" != "$CURRENT" ] || die "Already $NEXT."
grep -qE '^## \[Unreleased\][[:space:]]*$' CHANGELOG.md || die 'CHANGELOG.md has no "## [Unreleased]" section. Write the release notes under one at the top first.'
grep -qF "## [$NEXT]" CHANGELOG.md && die "CHANGELOG.md already has a \"## [$NEXT]\" section."
sed -i.bak "s/const VERSION = '[^']*';/const VERSION = '$NEXT';/" src/Version.php && rm -f src/Version.php.bak
sed -i.bak "s/^## \[Unreleased\][[:space:]]*$/## [$NEXT] — $(date +%Y-%m-%d)/" CHANGELOG.md && rm -f CHANGELOG.md.bak
echo "$CURRENT → $NEXT (src/Version.php, CHANGELOG.md)."
echo "Next: commit, push dev, merge dev → main — release.yml tags it and Packagist publishes it."
