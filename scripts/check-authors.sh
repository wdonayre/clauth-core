#!/bin/sh
# Every commit checked must be authored by wdonayre <2247980+wdonayre@users.noreply.github.com>,
# committed by the same (or by GitHub for web merges), and carry no AI attribution,
# employer identity, personal email or literal \n in its message.
# Usage:
#   scripts/check-authors.sh <rev-range>      e.g. origin/main..HEAD  (CI and by hand)
#   scripts/check-authors.sh --list <sha>...  (used by .githooks/pre-push)
root="$(git rev-parse --show-toplevel)"
. "$root/.githooks/blocked.sh"

if [ "$1" = "--list" ]; then shift; commits="$*"; else commits="$(git rev-list "${1:-HEAD}")"; fi

bad=0
tmp="$(mktemp)"
for c in $commits; do
  an=$(git log -1 --format='%an' "$c"); ae=$(git log -1 --format='%ae' "$c")
  cn=$(git log -1 --format='%cn' "$c"); ce=$(git log -1 --format='%ce' "$c")
  if [ "$an" != "$ALLOWED_NAME" ] || [ "$ae" != "$ALLOWED_EMAIL" ]; then
    echo "::error::$c author is '$an <$ae>' (must be $ALLOWED_NAME <$ALLOWED_EMAIL>)"; bad=1
  fi
  if ! { [ "$cn" = "$ALLOWED_NAME" ] && [ "$ce" = "$ALLOWED_EMAIL" ]; } \
     && ! { [ "$cn" = "GitHub" ] && [ "$ce" = "noreply@github.com" ]; }; then
    echo "::error::$c committer is '$cn <$ce>' (must be $ALLOWED_NAME <$ALLOWED_EMAIL>)"; bad=1
  fi
  git log -1 --format='%B' "$c" > "$tmp"
  if why="$(msg_blocked "$tmp")"; then
    echo "::error::$c message contains $why"; bad=1
  fi
done
rm -f "$tmp"
exit $bad
