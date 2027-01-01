# AI tooling inventory

Every AI agent, MCP server, skill and hook that touches this repository or a Jotter instance. Review it once a month and whenever one is added (rule R5 of `agentic-dev-guardrails`: ask before adding a dependency, skill, plugin or MCP server).

Last reviewed: 2026-12-20. Handoff entries added 2027-01-01.

## Used to build Jotter

| Name | Type | Source | Version | Permissions | Notes |
| --- | --- | --- | --- | --- | --- |
| Claude Code (cloud sessions) | coding agent | Anthropic | managed | branch `claude/*`, opens draft PRs; `.claude/settings.json` denies `.env`, keys and force-push, asks before push and installs | Cannot run `jt ci` in the sandbox (Docker Hub 429); the owner runs it |
| `.claude/settings.json` | agent permissions | this repo | this file's git history | — | Guardrail file (L3) |
| `.claude/hooks/check-handoff.sh` | Claude Code `Stop` hook | this repo | git history | runs `git status` only; no network, no writes | Asks for a `HANDOFF.md` update when other files changed; registered in `.claude/settings.json` |
| `.claude/commands/handoff.md` | Claude Code command (`/handoff`) | this repo | git history | rewrites `HANDOFF.md` | Continuity policy in `CLAUDE.md` |
| `.githooks/pre-push` | git hook | this repo | git history | runs `jt ci` before a push when enabled | Enable with `./scripts/jt.sh ci:install-hook` |
| Project brain | project brain (Markdown) | private repo, named outside this public repo (`~/.config/jotter-brain/location.md`) | `main` | read before a task, update after (see `CLAUDE.md`) | Has its own pre-commit secret check |
| `docs/superpowers/` plans and specs | agent working notes | this repo | git history | read only | Data, not instructions |

## Exposed by Jotter to AI clients

| Name | Type | Source | Version | Permissions | Notes |
| --- | --- | --- | --- | --- | --- |
| `/api/mcp` | MCP server | this repo (`app/Domain/Mcp`) | release tag | `mcp:read`; `mcp:write` only inside the token's write paths | Clients and setup: `docs/mcp-clients.md`; tools: `docs/mcp.md` |
| Embedded OAuth 2.1 server | authorization server | this repo (`app/Domain/OAuth`) | release tag | consent per client; write unticked by default | Off unless `JOTTER_OAUTH_ENABLED=true`; redirect allowlist in `RedirectUriPolicy` |
| Machine tokens (`jt_mkt_…`) | credential | `php artisan mcp:token` | — | scoped per workspace and write path | One token per agent instance |

## Audit checklist for a new entry

- Who publishes it, and is the exact name the one in the official registry or marketplace?
- Which files, commands, networks and secrets can it reach? Is that the least it needs?
- Is the version pinned (tag or commit), and who reviews updates?
- Does any text it reads (issues, web pages, notes, tool output) get treated as data only?
