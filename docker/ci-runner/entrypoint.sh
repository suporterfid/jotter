#!/usr/bin/env bash
# Inside the runner: start the inner Docker daemon, get a private copy of the
# code from /src (mounted read-only), run `jt ci` there and copy dist/ci/ to /out.
#
# Environment (set by scripts/jt-ci-docker.sh / jt.ps1):
#   JT_CI_SHA          commit to check (required)
#   JT_CI_BRANCH       branch name to show in the summary
#   JT_CI_ALLOW_DIRTY  1 = copy the working tree as it is, uncommitted changes included
#   JT_CI_OWNER        uid:gid that should own the files written to /out
#   JT_CI_REGISTRY_MIRROR  optional Docker Hub mirror for the inner daemon
set -euo pipefail

: "${JT_CI_SHA:?JT_CI_SHA is required}"

if [[ -f /usr/local/share/ca-certificates/jt-ci-extra.crt ]]; then
  update-ca-certificates >/dev/null 2>&1 || true
  # System CAs + the extra one, handed to the app, node and release images
  # through compose.ca.yaml (see scripts/jt.sh).
  mkdir -p /jt-ca
  cat /etc/ssl/certs/ca-certificates.crt > /jt-ca/ca-bundle.pem
  export JOTTER_EXTRA_CA=/jt-ca/ca-bundle.pem
fi

echo "==> runner: starting the inner Docker daemon"
dockerd_args=(--host=unix:///var/run/docker.sock)
# JT_CI_REGISTRY_MIRROR: pull Docker Hub images through a mirror (e.g.
# https://mirror.gcr.io) when Docker Hub rate-limits this machine (HTTP 429).
[[ -n "${JT_CI_REGISTRY_MIRROR:-}" ]] && dockerd_args+=("--registry-mirror=${JT_CI_REGISTRY_MIRROR}")
dockerd-entrypoint.sh dockerd "${dockerd_args[@]}" >/var/log/dockerd.log 2>&1 &
for _ in $(seq 1 60); do
  docker info >/dev/null 2>&1 && break
  sleep 1
done
if ! docker info >/dev/null 2>&1; then
  echo "runner: the inner Docker daemon did not start (is the runner privileged?)" >&2
  tail -n 40 /var/log/dockerd.log >&2 || true
  exit 2
fi

git config --global --add safe.directory '*'

echo "==> runner: copying the code to /work"
ci_args=()
if [[ "${JT_CI_ALLOW_DIRTY:-0}" == "1" ]]; then
  # The working tree as it is, without local secrets or build output.
  mkdir -p /work
  tar -C /src --exclude=./.env --exclude=./vendor --exclude=./frontend/node_modules \
    --exclude=./node_modules --exclude=./dist --exclude=./public/build -cf - . | tar -C /work -xf -
  ci_args+=(--allow-dirty)
else
  # A fresh clone of the commit: no .env, no vendor/, no untracked files.
  git clone --quiet --no-hardlinks /src /work
  if [[ -n "${JT_CI_BRANCH:-}" && "$JT_CI_BRANCH" != "HEAD" ]]; then
    git -C /work checkout --quiet -B "$JT_CI_BRANCH" "$JT_CI_SHA"
  else
    git -C /work checkout --quiet --detach "$JT_CI_SHA"
  fi
fi
cd /work

status=0
JT_CI_RUNNER=docker ./scripts/jt.sh ci "${ci_args[@]}" || status=$?

if [[ -d dist/ci ]]; then
  mkdir -p /out
  cp -a dist/ci/. /out/
  if [[ -n "${JT_CI_OWNER:-}" ]]; then
    chown -R "$JT_CI_OWNER" /out 2>/dev/null || true
  fi
fi
exit "$status"
