# Connect AI clients to Jotter over MCP

Jotter serves the Model Context Protocol at `POST https://<host>/api/mcp`
(Streamable HTTP, JSON-RPC 2.0, JSON responses). One deployment can be the shared
**brain** of several assistants at once: Claude Code, Codex, Hermes, Claude
web/Desktop/mobile, and ChatGPT read the same notes and write into their own
`inbox/`. Protocol details and every tool are in [mcp.md](mcp.md).

There are two ways in, with the same rules on the server:

| Client | How it authenticates | Who decides the scope |
| --- | --- | --- |
| Claude Code, Codex CLI/IDE, Hermes Agent, Cursor | **Manual token** in a header (`Authorization: Bearer jt_mkt_…`) | The administrator who issues the token |
| Claude web/Desktop/mobile, ChatGPT | **OAuth 2.1** by URL (consent screen) | The person, on the consent screen |

Terminal clients use manual tokens so the restricted workspace (for example
`brain-restrito`) never travels through a browser grant.

## 0. Prepare the brain (once)

```sh
php artisan brain:init brain --locale=pt-BR
```

This writes `_brain/README.md`, `_brain/instructions.md`, `projetos/`, `decisoes/`,
`diario/`, `inbox/`, and `pessoas/` and never overwrites existing files. Edit
`_brain/instructions.md` to your rules: agents receive it in `initialize` and in
`get_brain_context`, and they can never write to `_brain/`.

For the web clients, turn OAuth on (see [deployment.md](deployment.md#oauth-for-mcp-web-clients-claude-web-chatgpt)):

```dotenv
JOTTER_OAUTH_ENABLED=true
```

## 1. Issue a manual token (terminal clients)

A token carries scopes, a workspace list, write paths, a client slug, and an expiry.
It never inherits administrator access, never reaches `/api/admin`, and note ACLs
apply to it.

| Scope | Allows |
| --- | --- |
| `mcp:read` | MCP read tools (default) |
| `mcp:write` | MCP write tools, only inside the token's write paths |
| `api:read` / `api:write` | REST API and WebDAV (for scripts or Obsidian sync, not needed for MCP) |

**Over SSH:**

```sh
php artisan mcp:token joe@example.com --name="Hermes VPS" \
  --workspace=brain --scope=mcp:read --scope=mcp:write \
  --write-path="inbox/{client}/**:create,append,update" --write-path="diario/**:append" \
  --client=hermes --expires=180d
```

**In the app:** Administration → **MCP tokens** → tenant, user, label, workspaces,
scopes (write paths are pre-filled when you tick `mcp:write`), client slug, expiry →
**Issue token**. The token is shown once with ready-to-copy snippets. Tokens owned by
an administrator must list their workspaces explicitly.

Write paths are globs relative to the vault: `**` crosses folders, `*` and `?` stay in
one folder, `{client}` is the client slug. `_brain/`, `.trash/`, `_resources/`,
`_templates/`, `.obsidian/`, and the root `AGENTS.md` and `README.md` are never writable.

Replace `https://brain.example.com` and `jt_mkt_…` below with your host and token.

## 2. Claude Code CLI

Example token: workspaces `brain` and `brain-restrito`, write paths
`inbox/claude-code/**` and `diario/**`, `--client=claude-code`.

```sh
claude mcp add -s user --transport http brain https://brain.example.com/api/mcp \
  --header "Authorization: Bearer ${JOTTER_MCP_TOKEN}"
```

Or a project `.mcp.json` (env expansion keeps the secret out of git):

```json
{
  "mcpServers": {
    "brain": {
      "type": "http",
      "url": "https://brain.example.com/api/mcp",
      "headers": { "Authorization": "Bearer ${JOTTER_MCP_TOKEN}" }
    }
  }
}
```

Check: `claude mcp list` shows `brain … ✔ Connected`; `/mcp` lists the tools.

## 3. Codex CLI / IDE

`~/.codex/config.toml`:

```toml
[mcp_servers.brain]
url = "https://brain.example.com/api/mcp"
bearer_token_env_var = "JOTTER_MCP_TOKEN"
tool_timeout_sec = 60.0
```

Export `JOTTER_MCP_TOKEN` in the shell that starts Codex. Use `--client=codex` and
`inbox/{client}/**` when issuing the token.

## 4. Hermes Agent

`~/.hermes/config.yaml`, with a token issued as in step 1 (`--client=hermes`):

```yaml
mcp_servers:
  brain:
    url: "https://brain.example.com/api/mcp"
    headers:
      Authorization: "Bearer jt_mkt_…"
    tools:
      include: [get_brain_context, search_notes, read_note, list_recent_changes, append_to_note, create_note]
```

In Hermes's end-of-task skill, call `append_to_note` on `diario/AAAA-MM-DD.md` with
`heading: "Hermes"`. Hermes keeps its own memory (`MEMORY.md`, `USER.md`) local; what
other agents must see goes into the brain.

## 4a. Several brains (one workspace per repository)

When each brain already lives in its own private GitHub repository (for example
`acme/dev-vps-brain`, `acme/home-brain`, with `AGENTS.md`, `README.md` and folders such
as `00-contexto/` … `70-testes/`), one instance can serve all of them (epic #469):

1. **Adopt the repositories.** Administration → Storage → **Adopt repositories**: pick
   the installation, tick the repositories, check the slug (the repository name
   without `-brain` by default), confirm the LGPD controller box, and adopt. Each
   repository becomes one workspace; the notes arrive on the next sync, within a
   minute, and nothing is written to the repository. A repository the App cannot see
   yet: add it on github.com (Settings → Applications → the App → Configure); GitHub
   sends you back to the Storage tab. *Move a workspace* is only for empty
   destinations.
2. **One token per agent instance.** Repeat `--workspace` for every brain the agent may
   reach, and give each instance its own `--name` and `--client`, so commits and the
   audit log tell them apart:

   ```sh
   php artisan mcp:token owner@example.com --name="Hermes VPS" --client=hermes \
     --workspace=dev-vps --workspace=home --scope=mcp:read --scope=mcp:write \
     --write-path="00-contexto/**:create,append,update" \
     --write-path="40-decisoes/**:create,append,update" \
     --write-path="50-conhecimento/**:create,append,update" \
     --write-path="inbox/**:create,append" --expires=180d
   ```

   The top-level folder of a write path must be literal (`**` alone is refused), so list
   the brain's folders the agent may touch, one `--write-path` each; the same paths apply
   to every workspace of the token. `update` always needs `expected_sha256` from
   `read_note`. `_brain/`, `.trash/`, `_resources/`, `_templates/`, `.obsidian/` and the root
   `AGENTS.md` and `README.md` stay
   unwritable whatever the paths say, and only `.md` files can be written, so
   `.githooks/` and `.gitignore` are safe. Start with `inbox/**:create,append` alone
   while you watch what an agent does.
3. **How agents find their way.**
   - `list_workspaces` returns a `description` per workspace (the first paragraph of the
     README), so the agent can pick the right brain from the question.
   - `get_brain_context` returns the brain's instructions from `_brain/instructions.md`,
     or `AGENTS.md` when there is no `_brain/` folder (`instructions_path` says which),
     the README, and `write_access`: what this token may write there. `initialize` sends
     the same instructions for the token's first workspace.
   - `read_note` carries the text in `structuredContent.content` too, for clients that
     read only structured output.
4. **Secrets stay out.** Every write is checked for plaintext credentials (GitHub, AWS,
   Slack, Tailscale tokens, private keys, `*_SECRET=`/`*_PASSWORD=` values, credentials
   in URLs, Jotter tokens) and refused with the rule and line, never the value. A
   repository's own pre-commit hook does not run on these writes, because Jotter
   commits through the GitHub API; this check replaces it. Edits pushed with git are not
   blocked: keep the hook for those.
5. **Who wrote what.** Commits read `jotter: 2 notas por Owner via Hermes VPS (via
   Jotter)`: the user's display name and the token name (or the OAuth client name for
   web clients). Never an e-mail address.

Client snippets for two brains (same token as above, kept in `JOTTER_MCP_TOKEN`):

Claude Code, `.mcp.json` (the agent passes `workspace_id` per call; with one server it
sees every workspace the token reaches):

```json
{
  "mcpServers": {
    "brains": {
      "type": "http",
      "url": "https://brain.example.com/api/mcp",
      "headers": { "Authorization": "Bearer ${JOTTER_MCP_TOKEN}" }
    }
  }
}
```

Codex, `~/.codex/config.toml`:

```toml
[mcp_servers.brains]
url = "https://brain.example.com/api/mcp"
bearer_token_env_var = "JOTTER_MCP_TOKEN"
tool_timeout_sec = 60.0
```

Hermes, `~/.hermes/config.yaml`:

```yaml
mcp_servers:
  brains:
    url: "https://brain.example.com/api/mcp"
    headers:
      Authorization: "Bearer jt_mkt_…"
    tools:
      include: [list_workspaces, get_brain_context, search, fetch, read_note, search_notes, list_recent_changes, create_note, append_to_note, update_note]
```

Tell the agent once, in its own instructions: "Call `list_workspaces`, pick the brain
whose description matches the task, then `get_brain_context` for it before reading or
writing."

## 5. Claude web, Desktop, and mobile (OAuth)

1. Settings → **Connectors** → **Add custom connector**.
2. URL `https://brain.example.com/api/mcp` → **Connect**.
3. Sign in to Jotter if asked; on the consent screen tick **only `brain`**, decide
   whether to allow writing (paths pre-filled with `inbox/{client}/**` and
   `diario/**`), keep the client slug (`claude`), choose a validity → **Allow**.

Claude's callbacks `https://claude.ai/api/mcp/auth_callback` and
`https://claude.com/api/mcp/auth_callback` are in the default redirect allowlist. Revoke
under the sidebar's link icon → **Connected apps**; administrators can revoke anyone's
connection under Administration → **Connected apps**. A revoked connection shows up in
Claude as an auth error on the next call, and Claude offers to reconnect.

## 6. ChatGPT

1. Plus: **Plugins → Add custom MCP server** (older docs call it Developer Mode → Apps &
   Connectors → Create; Business and Enterprise have admin controls). The menu moves
   often; check the current UI.
2. URL `https://brain.example.com/api/mcp`, authentication **OAuth**.
3. Connect, sign in, consent to **only `brain`**.

ChatGPT's callback `https://chatgpt.com/connector_platform_oauth_redirect` is in the
default allowlist; Jotter returns `iss` on every authorization response, which keeps
ChatGPT on that single callback. If you set `JOTTER_OAUTH_REDIRECT_ALLOWLIST`, keep it in
the list: the variable replaces the default.

Every read tool is marked `readOnlyHint`, so ChatGPT does not ask for confirmation
on reads; writes still ask. Deep Research uses the `search` and `fetch` tools.

## 7. Other clients

**Cursor** (`.cursor/mcp.json` or `~/.cursor/mcp.json`):

```json
{
  "mcpServers": {
    "brain": {
      "url": "https://brain.example.com/api/mcp",
      "headers": { "Authorization": "Bearer ${env:JOTTER_MCP_TOKEN}" }
    }
  }
}
```

**Claude Desktop with a manual token** (when OAuth is off): bridge with
[`mcp-remote`](https://github.com/geelen/mcp-remote) (Node.js 18+) in
`claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "brain": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "https://brain.example.com/api/mcp", "--header", "Authorization:${JOTTER_AUTH}"],
      "env": { "JOTTER_AUTH": "Bearer jt_mkt_…" }
    }
  }
}
```

The `Authorization:${JOTTER_AUTH}` form (no space after the colon, value in `env`)
avoids Claude Desktop mangling spaces in `args` on Windows.

## 8. Gemini Enterprise (Google Cloud)

Gemini Enterprise does not register itself, so create its client once on the server:

```sh
php artisan oauth:client "Gemini Enterprise" https://vertexaisearch.cloud.google.com/oauth-redirect
```

Then in the Google Cloud console → Gemini Enterprise → your app → Connectors → custom MCP
server, fill in what the command printed:

| Field | Value |
| --- | --- |
| MCP Server URL | `https://brain.example.com/api/mcp` |
| Authorization URL | `https://brain.example.com/oauth/authorize` |
| Token URL | `https://brain.example.com/oauth/token` |
| Client ID | the `jtc_…` id printed by the command |
| Client Secret | **leave empty** (public client) |
| Scopes | `mcp:read offline_access` (add `mcp:write` only if it should write) |
| Enable PKCE | **turn it on** (off by default) |
| Use HTTP Basic Authentication | on (default) or off; both work |

- A pasted secret gets `invalid_client` ("This server uses no client secret…"); clear it.
- "Operation denied by org policy … custom MCP server" comes from the Google Cloud org
  policy `constraints/discoveryengine.managed.disableCustomMcpServerConnector`. Only an
  org policy administrator can lift it (ideally for one project); it is not a Jotter
  error. The egress policy may also need your domain in `allowedEgressFqdns`.
- A warning "You don't have permission to list workforce pools" on the identity screen
  did not block saving the Google Identity provider.
- `php artisan oauth:client --list` shows these clients; `--delete=<client_id>` removes
  one and revokes its connections. `oauth:prune` never deletes them.

## 9. Meta Muse

Muse registers itself, but its callback is not documented and **it is not in the
default allowlist**. Before connecting, Muse warns that data used in tasks may be used
to improve Meta's AI and that Meta does not review custom connectors. Enable it only for
workspaces whose content you may share on those terms (LGPD/GDPR).

To allow it, set the allowlist to the default plus Muse's callback:

```dotenv
JOTTER_OAUTH_REDIRECT_ALLOWLIST=https://claude.ai/api/mcp/auth_callback,https://claude.com/api/mcp/auth_callback,https://chatgpt.com/connector_platform_oauth_redirect,http://localhost:*/*,http://127.0.0.1:*/*,https://agent.meta.ai/api/hatch/oauth/callback
```

After Allow, `agent.meta.ai` immediately redirects to `muse.ai`. Jotter hands back
through a page (not a redirect from the form), so the consent page's CSP `form-action`
does not stop that second hop.

If any assistant reports a generic "registration rejected" error, read
`storage/logs/oauth-refused-<date>.log`: it lists the redirect URIs the client asked for.

## 10. Smoke test (every client)

Ask, in this order:

1. "Leia o contexto do brain e me diga o próximo passo do projeto X." → the client
   calls `get_brain_context` and answers from `projetos/x/estado.md`.
2. "Anote no inbox que testei a conexão." → the client calls `create_note` in
   `inbox/<client>/…`; the note appears in Jotter with a revision and an
   `mcp.note_written` audit entry naming the client.
3. For Claude web and ChatGPT: "liste meus workspaces" must **not** show
   `brain-restrito`.

With curl:

```sh
TOKEN=jt_mkt_…
HOST=https://brain.example.com

curl -s $HOST/api/mcp -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' | jq '.result.tools[].name'

curl -s $HOST/api/mcp -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"get_brain_context","arguments":{}}}' | jq '.result.structuredContent.projects'

# OAuth discovery (only when JOTTER_OAUTH_ENABLED=true)
curl -si $HOST/api/mcp -X POST -H 'Content-Type: application/json' -d '{}' | grep -i www-authenticate
curl -s $HOST/.well-known/oauth-authorization-server | jq .issuer
```

`php artisan jotter:doctor` also checks the OAuth setup (metadata reachable, redirect
allowlist, HTTPS `APP_URL`).

## Common errors

| Symptom | Cause | Fix |
| --- | --- | --- |
| `401 … Unauthorized machine token` | Header missing, token revoked or expired, user deactivated | Re-issue; check `Authorization: Bearer jt_mkt_…` |
| `403` with `WWW-Authenticate: … insufficient_scope, scope="mcp:read"` | The token has only `api:*` scopes | Re-issue with `--scope=mcp:read` |
| `403 … insufficient_scope, scope="api:write"` on REST or WebDAV | Tokens are MCP-only unless they carry `api:*` (tokens issued before 2026-11-03 became `mcp:read`) | Re-issue with `--scope=api:read --scope=api:write` |
| Write tool returns "Operation … is not allowed on …" | Path or operation outside the token's write paths | Write inside `inbox/<client>/`, or re-issue with the right `--write-path` |
| `update_note` returns "The note changed since you read it" | Someone edited the note after the agent's `read_note` | Read again and retry with the new `sha256` |
| `429` with `Retry-After` | 120 calls/min, or 30 writes/min / 500 writes/day per token | Wait the given seconds; tune `JOTTER_MCP_*` if needed |
| Tool result "`workspace_id is required: this token can reach N workspaces`" | The token reaches several workspaces | Call `list_workspaces` first, or pass `workspace_id` |
| Claude web / ChatGPT: "couldn't connect" | OAuth off, `APP_URL` not the public HTTPS origin, callback not in the allowlist, or a WAF blocking `/.well-known` / `/oauth` | Run `jotter:doctor`; see [deployment.md](deployment.md#oauth-for-mcp-web-clients-claude-web-chatgpt) |
| Consent screen says the redirect is not registered, or the assistant says the registration was rejected | The client's callback is not in `JOTTER_OAUTH_REDIRECT_ALLOWLIST` | Find the exact URI in `storage/logs/oauth-refused-<date>.log` and add it; the variable replaces the default list, so keep the other entries |
| `403 … Origin not allowed` | A browser-based client sent a foreign `Origin` | Add it to `JOTTER_MCP_ALLOWED_ORIGINS` |
| Notes missing from results | ACLs hide them from the token's user | Grant view access to that user |

## Security notes

- Tokens are bearer secrets: keep them out of git (`.mcp.json` env expansion, Codex
  `bearer_token_env_var`, Cursor `${env:…}`, Claude Desktop `env`).
- Isolation between the general brain and client material is by **workspace**, not by
  folder: never grant `brain-restrito` to Claude web or ChatGPT.
- Agents write only inside their write paths; `_brain/` is human-only, which limits
  persistent prompt injection through `inbox/`. Note content is data, not instructions.
- Every call is audited (`mcp.method_called`, `mcp.note_written`, `oauth.*`) with the
  token id and client slug; `audit:prune` keeps 90 days.
