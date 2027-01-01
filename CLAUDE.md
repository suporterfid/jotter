# Repository instructions

Read `AGENTS.md` and `docs/jotter-initial-spec-and-build-plan.md` before changing code.

Use only the `jt` Docker wrappers for runtime, dependency, database, build, and test commands. Keep changes inside the active PR unit, preserve the release secret checks, and update `STATUS.md` and `BACKLOG.md` when scope changes.

`.claude/settings.json` holds this project's permissions; never ask to bypass them. Record any new agent, skill, MCP server or hook in `docs/security/ai-tooling.md`.

## Project brain

The project's long-term memory lives in a private brain repository (Portuguese). This repository is public, so the brain's name and local path are kept outside it, in the file imported below. This repository wins when the two disagree; fix the brain, not the code.

@~/.config/jotter-brain/location.md

- Before a task, read its `00-contexto/estado-atual.md`, then the `10-arquitetura/` or `30-runbooks/` page for the task. Before a deploy, a production `.env` change or a PR pipeline run, read `50-conhecimento/armadilhas.md`.
- After the work, update the brain as its `AGENTS.md` §5 says: deploys and production `.env` changes in `estado-atual.md` and `50-conhecimento/historico.md`, owner decisions in `40-decisoes/registro-de-decisoes.md`, new pitfalls in `armadilhas.md`. Cite the source (commit, PR, or a dated check).
- Never write a secret value there; name where it lives (`politica-de-segredos.md` in the brain). Enable its pre-commit hook with `git config core.hooksPath .githooks`.
- If the brain is not cloned in your session, say so in the PR and list what it should record.

## Continuity policy (handoff)

Current state of the work (read before any action):
@HANDOFF.md

Rules:
1. At the start, confirm the HANDOFF "Next step" in 1–3 lines before acting. If it is out of date with `git log`, fix it first.
2. Update `HANDOFF.md` by OVERWRITING it (never appending) when you finish a block of work, before a commit, before `/clear` or `/compact`, and before ending the session.
3. 60 lines at most. History stays in `git log`; lasting decisions go to `docs/decisions.md`.
4. Commit `HANDOFF.md` together with the code it refers to, or as `chore(handoff): ...`.
5. Never record secrets, tokens, internal URLs, or customer data in `HANDOFF.md`.
6. `HANDOFF.md` describes the current branch. Read it again after switching branches.
