#!/bin/sh
# Shared by commit-msg, pre-push and scripts/check-authors.sh.
# Commit messages may not carry AI attribution, the employer identity, personal
# emails, or a literal backslash-n (a sign of a message passed through -m with "\n").
ALLOWED_NAME="wdonayre"
ALLOWED_EMAIL="2247980+wdonayre@users.noreply.github.com"
BLOCKED_MSG='^co-authored-by:|generated[ -]with|claude|anthropic|wdonayredilate|wdonayredroid@gmail\.com|@dilate\.com\.au'

# msg_blocked <file>: exit 0 (and print why) if the message in <file> is not allowed.
msg_blocked() {
  if grep -qiE "$BLOCKED_MSG" "$1"; then
    echo "co-author / generated-by line, Claude/Anthropic, wdonayredilate or a personal email"
    return 0
  fi
  if grep -qF '\n' "$1"; then
    echo 'a literal backslash-n (write the message to a file and use git commit -F)'
    return 0
  fi
  return 1
}
