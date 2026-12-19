#!/usr/bin/env bash
# Is there something to release, and is it ready? Used by release.yml (on main)
# and release-check.yml (on pull requests into main), so a merge can never
# again carry code that no version publishes.
#
#   tools/release_check.sh [ref]      # ref = the commit to check (default HEAD)
#
# `result=release` — src/Version.php's version has no tag yet (tags are bare:
#   1.12.0) and CHANGELOG.md has its `## [<version>]` section (no
#   `## [Unreleased]` above it)
# `result=nothing` — already released, and no package code changed since its
#   tag (README / docs / CI / tests only)
# Exits 1 when package code (src/ except Version.php, composer.json) changed since the released
# tag without a version bump, or the CHANGELOG isn't ready. Needs the tags.
set -euo pipefail
REF="${1:-HEAD}"
cd "$(dirname "$0")/.."

out() { echo "$1=$2"; [ -n "${GITHUB_OUTPUT:-}" ] && echo "$1=$2" >> "$GITHUB_OUTPUT"; return 0; }
fail() { echo "::error::$1"; exit 1; }

VERSION=$(git show "$REF:src/Version.php" | sed -n "s/.*const VERSION = '\(.*\)';.*/\1/p" | head -1)
[ -n "$VERSION" ] || fail "No VERSION in src/Version.php."
out version "$VERSION"

if git rev-parse -q --verify "refs/tags/$VERSION" >/dev/null; then
  # src/Version.php itself is the bump, not a change to publish.
  CHANGED=$(git diff --name-only "$VERSION" "$REF" -- src composer.json ':(exclude)src/Version.php' || true)
  if [ -n "$CHANGED" ]; then
    echo "Package files changed since $VERSION:"
    echo "$CHANGED" | sed 's/^/  /' | head -30
    fail "The package changed since $VERSION, but src/Version.php still says $VERSION, so nothing would be published. On dev run: tools/release.sh patch|minor|major — it bumps the version and dates CHANGELOG's [Unreleased] section — then merge again."
  fi
  echo "::notice::$VERSION is already released and no package code changed since — nothing to publish."
  out result nothing
  exit 0
fi

FIRST=$(git show "$REF:CHANGELOG.md" | grep -m1 -E '^## ' || true)
case "$FIRST" in "## [Unreleased]"*) fail "CHANGELOG.md still starts with '## [Unreleased]'. Run tools/release.sh — it renames it to '## [$VERSION] — <date>'." ;; esac
git show "$REF:CHANGELOG.md" | grep -qF "## [$VERSION]" || fail "CHANGELOG.md has no '## [$VERSION]' section for the new version."
echo "::notice::Ready to release $VERSION."
out result release
