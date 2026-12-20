# Agent guide

- The authoritative build plan is `docs/jotter-initial-spec-and-build-plan.md`.
- Follow its PR sequence. Do not implement a later PR before the current PR is merged and green.
- Run PHP, Composer, Node, npm, MySQL, tests, and builds only through Docker Compose V2 via `scripts/jt.sh` or `scripts/jt.ps1`.
- There is no hosted CI. Before pushing, run `./scripts/jt.sh ci` (or `.\scripts\jt.ps1 ci`) on a clean tree and paste `dist/ci/last-run.txt` into the PR; "CI green" means that summary reads `result: passed` for the PR's head commit. `./scripts/jt.sh ci:install-hook` enables a pre-push hook that enforces it.
- `./scripts/jt.sh ci:docker` runs the same `jt ci` inside a throwaway Docker-in-Docker runner (needs only Docker with `--privileged`), on a clean clone of `HEAD`, and removes the runner, its volume and image at the end.
- If `jt ci` cannot run where you are (for example a cloud sandbox where Docker Hub answers 429), write "jt ci: not run" and the reason in the PR and keep it draft. Never call a PR green without the summary.
- State the PR's level in the PR template (L1 trivial, L2 standard, L3 critical) and fill the checklist for that level; pick the higher level when unsure. Changes to this file, `CLAUDE.md`, `.github/`, `.githooks/`, `scripts/jt.*` and `scripts/check-design-tokens.sh` are L3. An agent may propose an L3 change but never approves or merges it.
- Never commit `.env`, credentials, private keys, `vendor/`, `node_modules/`, `public/build/`, or `dist/`.
- Keep Markdown files on disk as the future source of truth and MySQL as a rebuildable index.
- Respect shared-hosting limits: no daemons, websockets, or shelling out from application code.
- Keep GrandpaSSOn and TaskConnect optional seams. Do not implement either neighboring system here.
- v0 (PR0–PR9) is complete and v1 is in progress. Sequence new work from `STATUS.md` §4 and `BACKLOG.md`, within spec §14 — not from the roadmap's gap analysis, whose baseline describes a different product (spec §14.1).
- Do not re-litigate a resolved entry in `docs/decisions.md`. Superseding one requires a new dated entry that references the old.
