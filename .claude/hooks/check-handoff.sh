#!/usr/bin/env bash
input=$(cat)
echo "$input" | grep -q '"stop_hook_active": *true' && exit 0
cd "$CLAUDE_PROJECT_DIR" || exit 0
changes=$(git status --porcelain -- . ':!HANDOFF.md' | wc -l)
touched=$(git status --porcelain -- HANDOFF.md | wc -l)
if [ "$changes" -gt 0 ] && [ "$touched" -eq 0 ]; then
  echo "$changes file(s) changed and HANDOFF.md was not updated. Follow the Continuity policy in CLAUDE.md before ending." >&2
  exit 2
fi
exit 0
