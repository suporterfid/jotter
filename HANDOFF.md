# HANDOFF
> Updated: 2027-01-01 13:51 (UTC-3) · Branch: claude/project-thread-rj2e42 · Last commit: c922f7d

## Current goal
Add a continuity policy, so a new session picks up the work from this file. Requested by the owner on 2027-01-01.

Project-wide status and deferred work are not repeated here: see `STATUS.md` (§0 has the owner actions) and `BACKLOG.md`.

## Next step (only one)
Run `./scripts/jt.sh ci:docker` on the commit that holds this policy and paste its summary into the draft PR.

## State
- The branch starts at `main` (`c922f7d`, #566); no other PR was open on 2027-01-01.
- Written: the policy section in `CLAUDE.md`, this file, the `Stop` hook, the `/handoff` command, and `HANDOFF.md merge=ours` in `.gitattributes`.
- Also changed: `docs/security/ai-tooling.md` lists the hook and the command; `docker/release/Dockerfile` keeps `HANDOFF.md` and `.claude/` out of the release ZIP; `docs/decisions.md` records the decision.
- The hook was tested by hand. `jt ci` and a release build have not run on these changes.

## Pending and blocked
- The merge waits for the owner. The commit, push and draft PR were approved on 2027-01-01.
- The PR is L3 (it changes `CLAUDE.md`): an agent does not approve or merge it.
- Each clone needs `git config merge.ours.driver true`, run by its user.
- `STATUS.md` §0 is behind: it names `main` at `5046411`, before #561 and #564–#566.

## Decisions made (and why)
- Written in English, the language of `CLAUDE.md`.
- Lasting decisions go to `docs/decisions.md`, which the project already uses, not to a new `docs/decisions/` folder.
- `HANDOFF.md` and `.claude/` stay out of the release, like `AGENTS.md` and `CLAUDE.md`: the application does not use them.

## Pitfalls / do not
- This repository is public, and so is this file: no secrets, internal URLs, or private repository names.
- GitHub ignores the `merge=ours` driver, so a PR can still conflict on this file.
- The hook sees only uncommitted changes; it does not notice a commit made without updating this file.

## Done when
- `jt ci` reads `result: passed` for the PR's head commit.
- The owner has merged the PR.
