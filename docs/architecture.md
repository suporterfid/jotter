# Architecture

## Source of truth

Jotter's vault data lives as plain `.md` files in a workspace-specific vault. By default that vault is a directory under `vault_path` that PHP reads and writes directly; a tenant may instead place a workspace's vault in an S3-compatible bucket or a private Git repository (`docs/decisions.md`, "Pluggable vault stores"), or, once their drivers ship, in the app folder of a Dropbox, OneDrive or Google Drive account connected over OAuth ("Cloud-drive vault stores over OAuth"), always with the same portable file layout. Those files—not database rows—are authoritative, whichever store holds them, and every access goes through the `VaultStore` interface (`App\Domain\Vault\Store`). MySQL stores application state and a rebuildable projection for metadata, links, tags, and full-text search. Removing or rebuilding the index must never destroy note content.

The initial hierarchy is tenant → workspace → note/attachment, with note links, tags, identities, memberships, and an append-only audit log. Tenant and workspace foreign keys make ownership explicit, while paths and tag names are unique only within their owning workspace.

Per §13 Q1's default, `notes.search_content` is a nullable `LONGTEXT` search projection. It is not canonical note content and can be rebuilt from disk. The schema deliberately has no `body` or `content` column. PR4 adds a MySQL `FULLTEXT(title, search_content)` index over that metadata/projection pair; deleting or rebuilding the index never changes the vault files.

PR2's vault storage service reads and writes Markdown under each workspace `vault_path`, parses YAML front-matter with Symfony YAML, and refreshes the `notes` / tag projection on every write. Nested folders are allowed (Q4) only when the canonical path remains inside the vault root. Path-traversal attempts are rejected before candidate filesystem access and appended to `audit_log` as `vault.path_traversal_rejected`. `php artisan vault:reindex --workspace=<id>` reconciles the projection from disk in bounded batches for shared-hosting limits.

PR3 extracts `[[note]]`, `[[note|alias]]`, and `[[note#heading]]` from Markdown bodies into the rebuildable `note_links` projection. `target_ref` retains the raw in-bracket reference; aliases and headings are removed only when resolving the target. A link whose target is missing or ambiguous remains stored with a `NULL target_note_id`; later writes and reindexation reconcile all workspace links against the MySQL note index. Backlinks are therefore `note_links` queries, never filesystem scans. TODO(spec: PR3): confirm a user-facing resolution policy for duplicate titles and case-insensitive link names; until then, exact workspace-relative paths take precedence, exact unique titles are supported, and ambiguous references remain unresolved.

PR4's read-only `GET /api/workspaces/{workspace}/search?q=` endpoint executes a parameter-bound MySQL FULLTEXT query scoped by `workspace_id`, ranks by the returned relevance score, and returns only note metadata plus a bounded excerpt derived from the projection. The endpoint never reads vault files and never exposes `search_content`.

PR5's workspace-scoped notes API creates, reads, updates, and deletes vault files through `VaultStorage`; it does not accept an absolute path or access the filesystem directly. Create and update project metadata incrementally, while a single-note read returns the current Markdown file contents rather than a MySQL body. Route note IDs are always resolved through the route workspace so cross-workspace IDs are not visible. Its `workspace.authorization` middleware is deliberately fail-closed until PR7 adds local identity and membership enforcement. TODO(spec: PR5): confirm a future path rename/move contract; PR5 updates content at the existing path only.

Foreign keys cascade deletion for owned projection/state rows. Nullable references that can safely lose their target (`note_links.target_note_id` and identities' local user) use `SET NULL`. Membership workspaces use restricted deletes because MySQL cannot combine `SET NULL` with the stored workspace-scope uniqueness expression; scoped memberships must be explicitly removed first. Audit scopes also use restricted deletes so tenant or workspace removal cannot mutate or erase historical entries. Audit entries have `created_at` only. Their final event vocabulary, context, and retention policy remain a required specification decision before PR7.

Membership uniqueness uses a generated workspace scope key so MySQL also rejects duplicate tenant-level memberships when `workspace_id` is `NULL`. A composite tenant/workspace foreign key prevents memberships from crossing tenant boundaries.

Audit-log models reject instance updates and deletes, while restricted scope foreign keys prevent cascading history changes. Query-builder or direct-SQL mutation is not blocked at the database layer yet; the least-privilege/trigger and retention contract remains a required security decision before PR7.

### Vault stores

`VaultStoreResolver::for($workspace)` returns the workspace's `VaultStore`: `LocalVaultStore` over `vault_path` when `workspaces.vault_store_id` is null (always, unless an operator lists a remote driver in `JOTTER_VAULT_DRIVERS`), otherwise the driver of its row in `vault_stores` under `vault_prefix`. Nothing outside the resolver knows the driver. `vault:move` copies a workspace between stores in cron batches while the workspace is `moving` (writes answer 423), verifies every file by SHA-256, swaps atomically and keeps the source for rollback (`JOTTER_VAULT_MOVE_RETAIN_DAYS`).

## Modular monolith and provider seams

Laravel is the shared-hosting-compatible modular monolith; Vue is a separately built SPA served by Laravel's public web root. Feature code will depend on Jotter-owned interfaces where identity or background-work boundaries are needed.

Only local providers may perform work in v0. Jotter must remain fully useful without GrandpaSSOn or TaskConnect. Neighbor integrations are optional seams, not runtime dependencies, and PR0 contains no provider or protocol implementation.

## Shared-hosting constraints

- The deployable web root is `public/`; vault content must never be placed there.
- Requests cannot rely on daemons, workers, websockets, or long-lived processes.
- Cron-invoked, bounded Artisan commands are the scheduling boundary (`vault:reindex` in PR2).
- Application code must not call `exec`, `shell_exec`, `proc_open`, or external command-line tools.
- Work must fit ordinary PHP execution, memory, upload, inode, and disk quotas.
- Deployment is a zip containing `vendor/` and built public assets, followed by migrations.

Docker is a development and build tool only. Production runs PHP 8.5, the version the Docker images and `jt ci` use (also the minimum: `composer.json` requires `^8.5`), MySQL 8, and a document root pointed at `public/`.

## Scope boundary

PR4 originally added only the MySQL FULLTEXT index and read-only search endpoint. That boundary is long since superseded: `routes/api.php` now carries ~100 routes (note CRUD, attachments, comments, checklists, sharing, PDF export, and OIDC auth among them), identity providers include a second (`OidcIdentityProvider`) beyond local, and the Vue SPA lives under `frontend/src/components/`. See [STATUS.md](../STATUS.md) for the authoritative delivered-state list.

## Model Context Protocol (MCP)

For AI assistant integration, Jotter provides a Model Context Protocol server over HTTP JSON-RPC 2.0 (`POST /api/mcp`). Read-only tools (`list_workspaces`, `list_notes`, `read_note`, `search_notes`, `get_backlinks`) are implemented with per-workspace authorization. Write tools are intentionally deferred and gated per security policy §8 S2 & S5. See [docs/mcp.md](mcp.md) for details.

## Hosted mode

Jotter (MIT) is one engine. Offering it as a hosted service — for example under
the "Cadernia" brand — is configuration of that engine, never a fork
(`docs/decisions.md`, "Single engine; hosting is configuration"). Every hosted
feature has a default that leaves a self-hosted installation byte-for-byte
unchanged, and none of it involves payment code: billing is external and the
operator reflects it with an Artisan command.

**Branding** (`config/jotter.php` → `brand`, env `JOTTER_BRAND_*`): name
(defaults to `APP_NAME`), logo URL (empty = bundled mark from `assets/brand/`),
support/terms/privacy URLs, a `powered_by` flag (default `true`), and a visual
theme preset (`JOTTER_BRAND_THEME`: `jotter` by default, or `ttai`; rendered as
`<html data-brand>` and styled by `frontend/src/styles/themes/`). The values
are served by `GET /api/auth/config` (`data.brand`) and consumed by the SPA
(tab title, sidebar header, login screen, footer links, "Powered by Jotter"), by
the Laravel shell (`app.blade.php` title/OG tags), and by published static pages
(`publish/page.blade.php` footer).

**Plan** (`tenants.plan_status`, `trial_ends_at`, `plan_name`, `plan_seats`):
`self_hosted` (default) disables every rule. `trial` writes until
`trial_ends_at`; the SPA shows a discreet "Trial ends in N days" banner
(`GET /api/tenants` → `plan`). An expired `trial`, `past_due`, or `read_only`
tenant keeps login, reading, search, and ZIP/JSON/PDF export, while writes
behind `workspace.write`, WebDAV `PUT`/`MKCOL`/`DELETE`, and import answer
`402 Payment Required` with a localized message (`App\Domain\Plan\TenantPlan`).
`plan_seats` refuses a membership for a new subject beyond the limit with 402;
existing members can still change role. Group, ACL, review, and notification
writes are metadata and stay outside the gate (see `BACKLOG.md`).

**Operations**: `tenant:plan {slug} --status= --trial-days= --seats= --name=`
and `tenant:show {slug}` (both `--json`) are the only way plan state changes;
each change is an `audit_log` row (`tenant.plan_changed`). The scheduled
`tenant:expire-trials` (daily, via the single `schedule:run` cron) moves overdue
trials to `read_only` and records `tenant.trial_expired`. Blocked writes and
refused seats are audited as `plan.write_blocked` / `plan.seat_limit_reached`.

## Visual Identity

The user interface follows the shared visual identity specification, documented in [docs/visual-identity.md](visual-identity.md) and asset inventory in `assets/brand/`.

There is no v1 work in this implementation. WebDAV, publishing, graph views, GrandpaSSOn integration, TaskConnect delegation, daily notes, and related features remain out of scope.
