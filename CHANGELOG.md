# Changelog

All notable changes to Jotter will be documented here. Decision records live in `docs/decisions.md`; security-audit findings live in `docs/security-audit-2026.md`; visual-identity rollout tracking lives in `docs/visual-identity.md`. Split from a single overloaded `BACKLOG.md` in #208.

## Unreleased

### Changed — delete a workspace from Administration; Archive removed — 2026-12-29

- **Administration › Workspaces › Delete** replaces **Archive**. Archive only wrote an audit row, and the workspace stayed.
  - The dialog shows how many notes go and where the files live.
  - It offers to delete the storage connection too, and says why when the deletion is refused.
  - The admin types the slug back to confirm.
  - It runs the same deletion as `workspace:delete` (#564): the files in the store are never touched.
- **API:** `GET /api/admin/workspaces/{id}/deletion` (the plan) and `DELETE /api/admin/workspaces/{id}` (`confirm_slug`, `with_store`), for administrators only.
  - Neither route has the `workspace.write` middleware, so a read-only workspace can still be deleted.
  - `POST /api/admin/workspaces/{id}/archive` is removed.
- Refusal messages of `workspace:delete` are translated (en, pt-BR).
- **Decided:** S3 and Dropbox move sources are still deleted after the retention; only a GitHub source is kept (`docs/decisions.md`). The GitHub guide says the repository stays after a move away, and that deleting a workspace makes no commit.

### Changed — `semantic_search` ranks by words and meaning together — 2026-12-29

- **One ranking:** the MCP tool `semantic_search` joins the full-text and the semantic results, so exact terms (`R2`, names) and other wordings are both found. It answers `mode: "hybrid"` (was `"semantic"`), each result has `matched` (`text`, `meaning` or both), and `score` is now the position-based score, 1.0 for a note that is first in both. On the 30 test questions the right note is in the first five in 29 (26 with words alone). Only for workspaces that opted in to semantic search; nothing changes for the others.
- **Memory:** vectors are read in batches: about 10 MB for 20,000 passages instead of 170 MB.
- **No silent gap:** when a workspace has more passages than `JOTTER_SEMANTIC_MAX_CHUNKS`, `reason` says so, and the older notes are still searched by their words.
- **Snippets** show the part of the passage that has the query's words, without repeating the title.

### Added — `workspace:delete`; a GitHub move source is never emptied — 2026-12-28

- **`php artisan workspace:delete <workspace> [--with-store] [--dry-run] [--force]`** removes a workspace from Jotter. That covers its notes, history, comments, memberships, audit rows, token allowlist entries and local folder. With `--with-store`, its vault store goes too, when no other workspace uses it. The files in the store (GitHub repository, S3 prefix, Dropbox folder) are not touched. It is refused for a tenant's only workspace, during a move, and while saves still wait in the journal. Before, a GitHub-backed workspace could not be removed: archive only writes an audit row, and a store with a workspace answers 409.
- **Fixed — `vault:finalize-moves` emptied the GitHub repository a workspace moved away from.** Moving a GitHub workspace to another store made the daily finalize commit the deletion of every file in the repository once the retention ended (7 days by default). A GitHub source is now released with its files kept (`source_kept` in the audit row).

### Fixed — a backup that misses a remote vault now says so — 2026-12-28

- **Alert:** when `jotter:backup` cannot read a remote workspace, the backup still finishes, but the command prints `INCOMPLETE`, the log gets a warning (the nightly run has no reader) and the `backup` check of `jotter:doctor` warns until a later backup with vault files succeeds.
- **Manifest and `--json`:** new `failed_vaults` lists those workspaces. `includes.remote_vaults` is true when the archive holds at least one remote vault; it was false for S3 vaults copied by the default rule.
- The exit code is still 0, and archives restore as before.

### Added — a search quality test with 30 Portuguese questions — 2026-12-28

- **`SearchQualityTest`** runs 30 questions over 38 fictional notes and fails when fewer of them find the right note or show the answer in the snippet. Today 21 find it first and 26 in the first five, all 26 with the answer in the snippet; the search before the 28 Dec fix scores 16, 23 and 9 on the same set. No change to the application.

### Security — MCP: refused requests limited per IP, root instruction files protected — 2026-12-28

- **Refused requests:** a request without a valid token, or from a foreign `Origin`, wrote one audit row each time with no limit. An IP address now gets 30 per minute (`JOTTER_MCP_REJECTED_PER_MINUTE`), then 429 with `Retry-After` and no more rows. Valid tokens are not affected, even from the same address.
- **`AGENTS.md` and `README.md` at the root** are no longer writable by any token over MCP, whatever its write paths. In a brain without `_brain/` they are served to every agent as instructions, so one agent could change the rules of the others. A new token or consent with such a path is refused; an existing token keeps working and loses only those two files. People still edit them in the app.
- **Protected folders** are compared without case (`_Brain/` is `_brain/` on a case-insensitive disk). `get_brain_context` lists `protected_files`.

### Security — Composer advisory of 26 Dec 2026 (nette/utils) — 2026-12-28

- **nette/utils** 4.1.6 → 4.1.7: one low advisory (quadratic CPU use in `Strings::toAscii()` and `webalize()`). Comes in through league/commonmark; Jotter does not call it.

### Fixed — search finds short terms and shows the right passage — 2026-12-28

- **Short terms and versions:** `R2`, `IA` or `v1.9` found nothing, because the FULLTEXT index skips words under three characters. Those terms are now looked up in the text as whole words (up to five per query), in the app's search and in the MCP tools `search_notes`, `search` and the `semantic_search` fallback.
- **Snippets:** the snippet is the passage with the most query terms, ignoring function words and accents. Before, one letter of a question ("o que foi decidido…") could match the title and hide the answer.
- **Results** carry `updated_at`, so an agent can tell an old note from a current one.
- **MCP:** `search_notes` accepts `limit` (at most 50) and returns 20 results by default instead of 50. `list_notes` accepts `folder` and `after_id`; before, notes past the first 100 could not be listed.

### Security — Composer advisories of 28 Dec 2026 — 2026-12-28

- **egulias/email-validator** 4.0.5 → 4.0.7: two high advisories (SMTP command injection through a quoted local part, quadratic CPU use on long Unicode domains).
- **league/commonmark** 2.11.5 → 2.12.0 (medium, unlimited fetching in the Embed extension) and **masterminds/html5** 2.13.0 → 2.14.0 (medium, sanitizer bypass through parsing defects).

### Fixed — a generated password could be printed wrong on the console — 2026-12-28

- **`tenant:provision` and `jotter:install`:** the one-time administrator password is printed exactly as stored. Symfony's console formatter read a `\<` or `\>` inside it as an escape and dropped the backslash, and removed whole tags such as `</>`, so an occasional new administrator would have received a password that does not work.
- **`--json` on every command:** the document is written without that formatter. The same two characters turned it into invalid JSON; this explains the `JsonException: Syntax error` seen once in `TenantProvisionCommandTest` in November.
- **`jotter:install --password-file`** was not affected. Whoever got a password that does not work can set a new one with `platform:bootstrap-admin`.

### Fixed — an edit in Live no longer rewrites the whole note — 2026-12-27

- **Live view:** an edit re-serializes only the top-level blocks it touched (a heading, a paragraph, a list, a table). Every other block keeps its original text byte for byte, with the blank lines between blocks. Before, one edit saved the whole note in Milkdown's style (padded tables, `\*` escapes, `***` rules), so each save of a GitHub-backed note was a whole-file commit. The spliced text is parsed back before it is saved; if it does not read as the edited document, the full serialization is saved as before.
- **Bullets:** Live writes `-` bullets, Jotter's convention, instead of `*`. An edited list keeps `-`; a `*` list that is not edited is not touched.

### Fixed — opening a note in Live no longer saves it reformatted — 2026-12-26

- **Live view:** switching to a note fired a change with Milkdown's serialization (`*` bullets, padded tables), and the autosave wrote it although nothing was edited. On a GitHub store that meant a commit rewriting the file. The editor now compares with the serialization of the note as loaded and keeps the original text when they match. A real edit still rewrites the file's formatting (see `BACKLOG.md`).
- **GitHub store:** a save whose bytes match the repository adds nothing to the journal, so no commit follows.

### Security — Composer advisories of 21 Dec 2026 — 2026-12-26

- **phpseclib/phpseclib** 3.0.59 → 3.0.60: 13 advisories, one critical (X509 AIA caIssuers certificate trusted without CA checks) and four high (RSA/DSA key size, ASN.1 nesting, SSH agent channel, SFTP local file name). Pulled in by `jumbojett/openid-connect-php`.
- **league/commonmark** 2.10.14 → 2.11.5 (limits sidestepped), **nesbot/carbon** 3.15.2 → 3.17.0 (two quadratic-time parsers). Symfony stays on 7.4.
- **axios** 1.21.1 → 1.23.0 (moderate advisory on 1.0.0–1.21.1; it no longer needs `proxy-from-env`).
- `composer audit` and `npm audit --omit=dev`: clean.

### Changed — no private repository names in the public repository — 2026-12-26

- Docs, comments and `CLAUDE.md` no longer name private repositories (the project brain, the TTAI dashboard, the GitHub vault spike repositories, a GrandpaSSOn PR link). `CLAUDE.md` imports the brain's name and path from `~/.config/jotter-brain/location.md`, kept outside the repository. Names already in the git history stay there.

### Added — `jt ci:docker` — 2026-12-20

- **`./scripts/jt.sh ci:docker`** and **`.\scripts\jt.ps1 ci:docker`** run `jt ci` inside a throwaway Docker-in-Docker runner (`docker/ci-runner/`) on a fresh clone of `HEAD` (`--allow-dirty` copies the working tree, without `.env`, `vendor/`, `node_modules/`, `dist/`). `dist/ci/` is written back; the runner container, its volume (every image, container and volume of the run) and its image are removed at the end, also on failure (`--keep-image` keeps the image). Proxy support: `HTTPS_PROXY`, `JT_CI_CA_BUNDLE`, `JT_CI_DOCKER_NETWORK`, and `JT_CI_REGISTRY_MIRROR` for a Docker Hub mirror.
- **`JOTTER_EXTRA_CA`** (every `jt` verb): a PEM bundle with the system CAs plus a TLS-intercepting proxy's CA. `jt` adds `compose.ca.yaml`, so Composer, npm, curl and git in the app and node containers trust it; the release build receives it as a build secret.
- **`jt ci` summary** gains a `runner:` line (`host` or `docker`).

### Changed — `STATUS.md` starts with a short index — 2026-12-20

- **`STATUS.md` §0 "At a glance"**: code, CI, open PRs and epics in five lines, then one table of owner actions with the date each was first recorded and an empty due-date column. The old owner action to drop the `test` required check is marked done (no required checks on `main` as of 2026-12-20).

### Added — agent permissions and AI-tooling inventory — 2026-12-20

- **`.claude/settings.json`**: Claude Code may not read or edit `.env`, `.env.production`, `.env.backup`, `.env.local`, private keys, `auth.json`, `vendor/` or `frontend/node_modules/`, and may not force-push, push to `main` or skip the pre-push hook. It asks before any `git push`, Composer or npm install, `curl`/`wget`, web fetch, and edits of guardrail files (`AGENTS.md`, `CLAUDE.md`, `.claude/`, `.github/`, `.githooks/`, `scripts/jt.*`, `scripts/check-design-tokens.sh`). `.env.example` stays readable and editable. `.claude/settings.local.json` is ignored by git.
- **`CLAUDE.md` → Project brain**: agents read the private project brain (`estado-atual.md`, the runbook for the task, `armadilhas.md` before a deploy) and update it after the work, with sources and no secret values.
- **`docs/security/ai-tooling.md`**: inventory of the agents, hooks, MCP server and OAuth server, with a short audit checklist for new ones.

### Changed — PR levels, `jt ci` evidence and the design-token step — 2026-12-20

- **PR template** asks for a level (L1 trivial, L2 standard, L3 critical) with a checklist per level, and a `jt ci` line that reads `result: passed` or says "jt ci: not run" and why.
- **`jt ci`** runs a new `tokens` step (`jt tokens`, `scripts/check-design-tokens.sh` in the app container) before `up`.
- **Fixed** the design-token guard's palette check: it used a lookahead that `grep -E` does not support, so direct `--color-neutral-N` tokens in components were never reported.

### Fixed — `vault:reindex` no longer trashes notes it could not check — 2026-12-18

- A failure to ask the store whether a note's file exists (anything but an outage, which already stopped the run) used to count as "missing" and sent the note to the trash. The note is now kept and a warning logged; only a definite "not there" trashes it.
- A note the reindex trashed because its file had gone kept its path, so when the file came back the insert hit the unique `(workspace_id, path)` and the reindex aborted. That note is now restored and updated instead, with its history.
- `vault:reindex --all` (hourly) went on to the next workspace only after an outage. Any other error in one workspace is now reported and the run goes on; the command exits non-zero when one failed.
- Found by the 2026-12-18 audit of the "AI Brain connectors" report. Tests: `VaultReindexerFailureTest`.

### Added — Dropbox launch: guide, privacy text, beta list (#530) — 2026-12-18

- **Guide** `docs/guia-conectar-dropbox.md` (pt-BR): the operator registers the app (App folder, scopes, redirect URL, webhook, `.env` or the Storage page panel) and the tenant admin connects, moves, reconnects and disconnects; with the production-status checklist (required within 2 weeks of 50 linked accounts). `docs/deployment.md` gains a Dropbox section.
- **Beta list** `JOTTER_DROPBOX_BETA_TENANTS`: when set, only those tenant slugs or ids may connect a new Dropbox (403 with a message for the others). A store already connected keeps working and can still be reconnected.
- **Privacy policy draft** (`docs/legal/`): the Dropbox item in §4 and §5. The content stays in the customer's Dropbox account, the customer's controller of that copy; Jotter keeps only the encrypted token, the account id and an index of the files.

### Changed — minimum PHP 8.5 — 2026-12-18

- **`composer.json`** requires `"php": "^8.5"` (was `^8.2`), matching the version every environment runs and tests (owner decision, 2026-12-18). On PHP 8.2–8.4 the release now stops at Composer's platform check; move the host to 8.5 before upgrading.
- **Doctor** `php_version` fails below 8.5.0.

### Added — move a workspace to and from Dropbox, lifecycle (#529) — 2026-12-18

- **`vault:move` local ↔ Dropbox** (and from Administration → Storage → Move a workspace). Each copy is checked against the `content_hash` Dropbox answered the upload with, computed locally in 4 MiB blocks, so nothing is downloaded again. Moving away from Dropbox pulls the folder first, so edits made there are not lost.
- **Preflight:** paths that only differ in case are refused and listed (Dropbox would merge them); so are files over 150 MB, an account without enough free space (`users/get_space_usage`), and a store that is not connected.
- **LGPD:** `tenant:delete` revokes the Dropbox token and forgets the index; the files stay in the customer's Dropbox (decision O8), and the deletion plan and audit name where. Disconnect warns when workspaces still use the store and points to "Move a workspace" first.
- **Backups** skip Dropbox workspaces ("Dropbox keeps the file versions") unless `--with-remote-vaults`; a restore forgets the Dropbox index so the next pull reloads it.
- Not done: batched uploads (`upload_session/finish_batch`) wait for the spike's D-V4 numbers; moves upload one file at a time with the rate-limit retries of #527.

### Added — edits made in Dropbox come into Jotter (#528) — 2026-12-18

- **Webhook `/webhooks/dropbox`:** the `GET` verification echoes `challenge` as `text/plain` with `nosniff`; a `POST` must carry `X-Dropbox-Signature` (HMAC-SHA256 of the body with the app secret, constant-time compare). The payload only names accounts; Jotter reads the changes with its own token.
- **Pull** (`DropboxSync`): `list_folder/continue` from each workspace's cursor until `has_more=false`. An expired cursor (`reset`), or a workspace never listed, compares a full listing with the index. Changed notes are projected with a revision by `dropbox`. A `rev` Jotter already has (its own write, a repeated delivery) is skipped, so nothing is duplicated. Deleted files and folders send their notes to the trash; a file that comes back restores its note.
- **Mass-deletion guard:** a pull that would remove more than half of a workspace's files (10 or more indexed) applies nothing, the store turns `failed`, its workspaces turn read-only, and the organization's admins get a notification. `vault:pull --store=ID --accept-deletions` applies it once confirmed.
- **Polling:** `vault:pull` (every 5 minutes, and every minute with `--pending`) now covers Dropbox stores, for instances without a public URL.
- Case changes and NFD names from macOS map to the same note; unsafe paths, Paper docs and files over 150 MB are skipped and listed in the doctor warnings.

### Changed — PHP 8.5 on every environment — 2026-12-18

- **Docker images** on `php:8.5.14-apache` (dev and `jt ci`) and `php:8.5.14-cli` (release vendor stage), replacing 8.2.37. The production site and its cron entry move to PHP 8.5 too (owner decision, 2026-12-18), so dev, CI, the release build and production run the same branch.
- **Doctor** `php_security` names PHP 8.5 as the branch to move to, and notes on another supported branch that Jotter is built and tested on 8.5.

### Added — Dropbox vault driver (#527) — 2026-12-18

- **`DropboxVaultStore`** (`App\Domain\Vault\Store\Dropbox`): a workspace lives in its own folder of the Dropbox App folder. Writes are synchronous (decision O3): `files/upload` with `mode=update` + `rev` when a version is expected, `add` for "must not exist", always `strict_conflict` and never `autorename`. A stale `rev` is a 409 and nothing is written over an edit made in Dropbox.
- **Versions:** the `rev` stays in the storage layer (`notes.remote_version`); the editor, MCP and WebDAV keep comparing the SHA-256 of the content. Editing one note in two tabs gives 409 on the second save.
- **Rate limits** (`429`, `503`, `too_many_write_operations`): up to 3 attempts within 5 seconds, honouring `Retry-After`; then 503 and the workspace turns `degraded` until a save gets through. An expired access token is renewed once; a refused one turns the store `reauth_required` (423).
- **Listing** is served from the `vault_remote_files` index (now also holding `rev` and Dropbox's `content_hash`), loaded with one recursive `list_folder` per workspace; the change cursor is kept in `vault_remote_cursors` for the pull (#528). Disconnect forgets the index; the files stay in the customer's Dropbox.
- Moving a workspace to Dropbox stays refused until #529.

### Added — connect Dropbox from the Storage page (#526) — 2026-12-18

- **Dropbox provider** (`App\Domain\Vault\Store\Dropbox\DropboxOAuthProvider`): App folder access, offline refresh token, scopes `account_info.read files.metadata.read files.content.read files.content.write`; Connect reads the account (`users/get_current_account`) and probes the App folder; Disconnect revokes the token. Enabled when `dropbox` is in `JOTTER_VAULT_DRIVERS` and the app key/secret are set (`.env` or Administration → Storage).
- **Storage page:** "Connect Dropbox" per organization, Reconnect and Disconnect on the store card, a warning when the grant was revoked (`reauth_required`), and a panel to register each provider app (redirect and webhook URLs to copy). The Add form no longer offers OAuth drivers.
- **Test** on an OAuth store checks the account still answers and is the same one; a store waiting for Reconnect keeps its status.
- Notes are not stored in Dropbox yet: `DropboxVaultStore` comes with #527, and moving a workspace there is refused until then.

### Added — encrypted tenant export — 2026-12-18

- **`tenant:export --encrypt`** AES-256 encrypts every entry of the ZIP, so it can go to a customer (LGPD portability) and open in 7-Zip, WinRAR or Keka. The command generates a 24-character password and prints it once (also in `--json`). With `--password-env=NAME` it reads the password, of at least 12 characters, from that environment variable instead, so it stays out of the shell history and the process list. The `tenant.exported` audit records whether the ZIP is encrypted, never the password. Entry names stay readable, because ZIP does not encrypt them.

### Security — PHP security releases of 17 December 2026 — 2026-12-18

- **Docker images** pinned to `php:8.2.37-apache` (dev and `jt ci`) and `php:8.2.37-cli` (release vendor stage). The floating `php:8.2-*` tags let a cached image keep PHP 8.2.35, without the 17 Dec 2026 fixes: mod_php use-after-free and memory corruption (CVE-2026-151113, CVE-2026-150630, the dev image runs mod_php), mysqlnd gb18030 escaping bypass (CVE-2026-151070), shell escaping bypass (CVE-2026-128988), JIT and opcache crashes, and others.
- **Doctor** check `php_security` (warning): the running PHP is older than the patched release of its branch (8.2.37, 8.3.38, 8.4.29, 8.5.14, 8.6.1), or its branch is past the end of security support (8.2 on 2026-12-31). A warning, not a failure, because on shared hosting the host owns the PHP binary.
- **Doctor** check `database_charset`: `DB_CHARSET` set to `gb18030` (CVE-2026-151070) or another escaping-unsafe multibyte charset (`gbk`, `big5`, `sjis`, `cp932`, …) fails; any other charset than `utf8mb4` warns.
- **`public/index.php`** drops the `X-Powered-By` header, which advertised the exact PHP version (`PHP/8.3.38` in production); a shared host does not let a site turn `expose_php` off.
- Checked and not affected: the application never calls `escapeshellarg`/`escapeshellcmd`, `setlocale`, `virtual()`, SOAP, PDO_Firebird or `DateTimeZone::getTransitions()`; the connection charset defaults to `utf8mb4`; opcache JIT is off in the Docker image (`opcache.jit_buffer_size` 0). Production (Hostinger, PHP 8.3.38) already had the fixed PHP.

### Fixed — flaky page-load unit tests — 2026-12-18

- **Frontend tests** that wait for a lazily loaded page give it 5 seconds instead of 1 (`PAGE_LOAD_WAIT`), and Vitest's per-test timeout is 15 seconds. `App.spec.ts` "opens Settings › Security for Change password" had failed once under load on `jt ci`.

### Added — common OAuth base for cloud-drive vault stores (#525) — 2026-12-17

- **OAuth client base** in `App\Domain\Vault\Store\OAuth` (decision "Cloud-drive vault stores over OAuth", O1/O2): an `OAuthProvider` contract, Connect with a single-use `state` (hash only, 10 minutes, bound to the tenant and the admin) and PKCE S256 always, Reconnect that must return with the same account, Disconnect that revokes the token. One store per connected account.
- **Tokens:** only the refresh token is stored (encrypted in `vault_stores.credentials`); access tokens are cached encrypted until 5 minutes before they expire and refreshed under a per-store lock, keeping rotated refresh tokens. A revoked grant turns the store `reauth_required` and its workspaces read-only (423) until Reconnect.
- **Operator apps** per provider in `oauth_app_registrations` (secrets encrypted), from `/api/admin/oauth-vault-apps`; `.env` wins.
- **Webhook** `GET|POST /webhooks/{provider}`: no session or CSRF, body ≤ 1 MB, provider signature, `pull_pending` and a pull after the response.
- **Doctor** check `oauth_vault`; the store form refuses OAuth drivers. No provider ships yet: Dropbox comes with #526, which also adds the Storage page buttons.

### Security — dependency audit in `jt ci` — 2026-12-17

- **`jt ci`** (`scripts/jt.sh` and `scripts/jt.ps1`) now runs `composer audit` and `npm audit --omit=dev` after `composer install`. Any advisory in a package that ships fails the run. The summary labels those steps `composer install`, `composer audit` and `npm audit`.
- **Composer updates** for 50 advisories published in December 2026, all patch or minor versions: `laravel/framework` 12.75.0 → 12.77.0, the `symfony/*` 7.4 components → 7.4.27, `guzzlehttp/guzzle` 7.17.2 → 7.19.1, `phpseclib/phpseclib` 3.0.58 → 3.0.59, `league/commonmark` 2.10.7 → 2.10.14, `masterminds/html5` 2.11.0 → 2.13.0, `laravel/pint` 1.29.3 → 1.30.7, plus their dependencies. `composer audit` is clean.

### Fixed — sign-up terms text — 2026-12-17

- **Sign-up form:** the terms and privacy links keep their spaces ("termos de uso e a política de privacidade" instead of "termos de usoe apolítica").
- **Link report:** the empty "no broken wikilinks" message no longer puts HTML in a translation, which removes the vue-i18n console warning.

### Fixed — review drawer — 2026-12-17

- **Content review drawer** no longer shows the previous note's review state when you switch notes with the drawer open and the older answer arrives last.

### Fixed — conflict reload — 2026-12-17

- **"Reload" on a save conflict** now shows the version saved by the other person. It kept showing your own text, and the next autosave, now carrying the new version's hash, silently replaced the other person's version. The editor is remounted only after the server's note has loaded.

### Dialogs and confirmations — 2026-12-17

- **Confirmations** (delete a note, an attachment, a board or a user; revoke a link, a token or an app; archive a workspace; move or roll back storage; restore a version; unsubscribe; leave a page with unsaved work) are asked in the app's own dialog instead of the browser's (#484, epic #478). The dialog names the action on its button ("Delete", "Revoke"), styles destructive ones in red, and starts with the focus on Cancel, so Enter alone never confirms. Closing or reloading the tab still gets the browser's own warning.
- **New note** and **Cover image** open on a native dialog: Esc closes them, focus stays inside and returns to the button that opened them, and they sit above the sidebar on phones. Every field has a label. A failed cover upload now says so in the dialog instead of only in the console.
- **Command palette** is announced as a dialog, its field has a label, the highlighted result is announced while moving with the arrows, and it no longer overflows a 375 px screen.
- The duplicated modal styles are gone.

### Version history and import are pages — 2026-12-17

- **Version history** opens as a page instead of a modal (#483, epic #478): `/workspaces/{workspace}/notes/{note}/history`. From 1024 px the list of versions sits beside one area that switches between **Content** and **Compare**; below that, the list opens the version, with "Back to versions". Versions are buttons, so the whole flow works by keyboard, and added and removed lines are announced as such.
- **Current content is the real one.** Opening the history first saves what was typed in the last second, and the page waits for that save before loading.
- **After a restore** the note opens with the restored text right away; nothing pending is saved over it.
- **"Compare from"** is filled as soon as the list loads, so Compare works without picking a version first.
- **Import** is a page instead of a modal: `/workspaces/{workspace}/import`, from the sidebar's More menu. The file, source and overwrite fields have labels; ticking "overwrite" says plainly that existing notes at the same path will be replaced. Sending, failure and the result (imported, skipped, and each file that failed) stay on the page; the modal closed as soon as the upload started. Leaving while the upload runs asks first.

### Administration is a page — 2026-12-17

- **Administration** opens as a page instead of a modal (#482, epic #478): one route per section, `/admin/workspaces` (default for `/admin`), `/members`, `/users`, `/mcp-tokens`, `/connected-apps` and `/storage`. Reloading keeps the section. Each section loads only its own data when it opens, instead of everything at once.
- **People who are not administrators** who open `/admin` go back to their notes; the server still authorizes every call.
- **Workspace switcher** refreshes as soon as a workspace is created, edited, archived or adopted from GitHub, instead of when the panel closed.
- **Users, members, MCP tokens and connected apps** are tables from 769 px wide and one card per row below that. Every field has a visible label. The pending count stays on the Users section.
- **Reset password** is a password field in the user's row with a confirmation, instead of `window.prompt()`, which showed the new password in clear text.
- **MCP tokens**: a freshly issued token is shown above the list with "I copied the token"; leaving the page while it is on screen asks first. Leaving a half-filled form (workspace, user, storage) asks too.
- **Storage**: the list, "Add storage" and "Move a workspace" are separate blocks, with the forms collapsed until asked for. The GitHub install return (`/?storage=github…`, `/?storage=github-app…`) redirects to `/admin/storage` with the organization and installation selected and the Add form open. Leaving the page stops the move polling.
- The tab title follows the section even when the section list arrives after the page.

### Settings are pages — 2026-12-17

- **Settings** open as pages instead of modals (#481, epic #478): `/settings/profile` (name and "Your data"), `/settings/security` (change password and two-step verification), `/settings/connected-apps` and `/settings/notifications`. `/settings` opens Notifications. The user menu items and the two-step verification banner link there; the editor stays open behind the page, and Back returns to it. Profile and Security exist only for local accounts, as before.
- **No more auto-close**: saving the name or the password keeps the confirmation on the page instead of closing everything after 1.5 s, which used to interrupt a two-step setup in progress.
- **Leaving asks first** when recovery codes are on screen, or a typed name or password is not saved yet, for in-app navigation and for closing or reloading the tab.
- **Password fields** have visible labels and `autocomplete="current-password"` / `new-password`, so password managers fill them correctly. Notification categories have labels too.
- **Notification preferences** load when the page opens and are styled (the old panel had no styles and pushed the editor aside). The e-mail link `/?notification-preferences=1[&unsubscribe=<type>]` redirects to the page, also after signing in; the unsubscribe question is asked once and the parameter then leaves the URL. No horizontal scroll at 320 px.

### Administration panel buttons follow the design tokens — 2026-12-16

- **Administration**: the form submit buttons (Create workspace, Grant access, Create user, Issue token) use the primary action colors, "Add write path" the secondary look, and the close button is a token-styled icon button with an accessible name; disabled and keyboard-focus states are visible. They no longer render with the browser's default style, in the stock theme or with `JOTTER_BRAND_THEME=ttai` (#508).

### Theme "System" follows the OS live — 2026-12-16

- **Theme**: with "System" selected, the app now switches between light and dark when the OS does, without a reload (the resolved theme was computed once and never recomputed). An explicit Light or Dark choice still wins (#507).

### TTAI layout patterns — 2026-12-16

- **Active sidebar item**: new `--color-nav-active-bg` / `--color-nav-active-fg` tokens replace the hardcoded tint in the note list and note tree. The stock look is unchanged; the `ttai` preset uses its soft navy background (contrast checked at 4.5:1).
- **New `frontend/src/components/ds/`**: `StatusBadge` (success, warning, danger, info, neutral pill on the status tokens), `StatCard` (label, value, hint; a missing value shows `—`) and `PageBreadcrumbs` (last crumb marked `aria-current="page"`).
- **`PageLayout`** takes optional `breadcrumbs`, `description` and an `actions` slot; without them it renders as before.
- Adopted in Administration → Storage (store status) and the workspace analytics summary, which now has `role="group"` for its label. "Not tested" stores show a neutral grey pill.

### TTAI theme preset beyond the app — 2026-12-16

- **Published pages and shared notes** render `<html data-brand>` and the preset's `theme-color`; `publish.css` gains a `ttai` color block, the preset's radii and sans headings. They keep Inter: public pages do not use Open Sans (decision "Optional brand theme presets").
- **OAuth consent and error pages** take the preset's colors in light and dark (`Branding::OAUTH_PALETTES`); the primary button's text color is now a variable.
- **E-mails** inline the preset's colors, card radius and font stack (`Branding::EMAIL_PALETTES`); the stock look is unchanged.
- **Offline page**: the SPA stores a non-default preset under `localStorage['jotter-brand-theme']`, and `offline.html` reads it.
- **PWA manifest**: new static `manifest-ttai.webmanifest`, linked by the shell when the preset is on, synced by `npm run sync:pwa` and shipped by the release image.
- `tests/Feature/BrandThemeSurfacesTest.php` covers each surface and fails if a server-side palette drifts from `frontend/src/styles/themes/ttai.css`. PDF export stays black on white.

### Optional TTAI theme preset — 2026-12-16

- **`JOTTER_BRAND_THEME`** (default `jotter`) selects a visual preset; `ttai` re-skins the app with the TTAI dashboard identity: navy primary (`#3D5A80`, dark `#6B8FBE`), warm neutral surfaces, Open Sans, 4/6/10/14 px radii and tinted shadows, in light and dark. Unknown values fall back to `jotter`, so existing installations look exactly as before (decision "Optional brand theme presets" in `docs/decisions.md`).
- The value is part of `data.brand` on `GET /api/auth/config` (`theme`). The Laravel shell renders `<html data-brand>` and the preset's `theme-color` before first paint; the SPA keeps both in step.
- New `frontend/src/styles/themes/ttai.css`, self-hosted `@fontsource-variable/open-sans`, and `frontend/tests/styles/ttai-theme.spec.ts`, which checks that the preset overrides every canonical color token and meets WCAG AA contrast. `scripts/check-design-tokens.sh` checks light/dark parity per preset.
- **Fixes** found by the token guard: the GitHub adopt panel's failure text used an undefined `--color-danger` with a hardcoded fallback (now `--color-danger-fg`), and the page heading's programmatic-focus `outline: none` carries its `a11y-ok` note. The guard passes on this branch.

### MCP connections for ChatGPT, Gemini Enterprise and Meta Muse — 2026-12-16

- **Consent hand-back**: Allow and Deny on the OAuth consent screen now answer with a short page that returns to the assistant (meta refresh plus a link) instead of a redirect, and the consent pages send CSP `form-action 'self'`. Clients whose callback redirects again (Meta Muse) no longer stop silently after Allow (#496).
- **Default redirect allowlist** adds `https://claude.com/api/mcp/auth_callback` and ChatGPT's `https://chatgpt.com/connector_platform_oauth_redirect`. Setting `JOTTER_OAUTH_REDIRECT_ALLOWLIST` replaces the default list; Meta Muse stays opt-in because of its data-use terms (#497).
- **Refused registrations are logged** to `storage/logs/oauth-refused-<date>.log` (client name, redirect URIs, auth method, grant types; never IPs or tokens), so an assistant's undocumented callback can be found (#498).
- **Gemini Enterprise**: `php artisan oauth:client "<name>" <redirect_uri>...` creates a public client for platforms without dynamic registration (`--list`, `--delete`); `oauth:prune` keeps these clients. The token endpoint accepts HTTP Basic with the client id and an empty password, refuses a secret sent by a public client with a readable `invalid_client`, and refuses a body `client_id` that differs from the Basic user (#499).
- **No caching**: the OAuth discovery documents and every `/api/mcp` answer send `Cache-Control: no-store`. New tests check that `public/.htaccess` never denies `/.well-known/`, that the release ZIP ships it, and that every MCP tool has a strict schema and appears in `docs/mcp.md` (#500).
- **Consent defaults**: write access starts unticked even when the client asks for it, and a line names the company that receives the data, from the redirect host (Anthropic, OpenAI, Google, Meta, otherwise the host's owner) (#501).
- **Docs**: `docs/mcp-clients.md` gains Gemini Enterprise and Meta Muse sections and the current ChatGPT path; `docs/deployment.md` and `.env.example` explain that the allowlist replaces the default.

### Router and page layout for the modals-to-pages work — 2026-12-16

- **`vue-router`** is now installed with history-mode URLs (#480, decision "Routed pages…" in `docs/decisions.md`). `/` is the workspace; any other client path falls back to it and keeps its query. No page ships in this change, so nothing visible changes yet; Settings (#481), Administration (#482), and history and import (#483) add their routes.
- **Server**: `routes/web.php` serves the SPA shell under a closed prefix list (`/admin…`, `/settings…`, `/workspaces…`) through `SpaShellController`, so reloading a page URL works. Every other unknown path still answers 404.
- **`PageLayout.vue`**: back button, focusable `h1` that receives focus on navigation, `document.title`, section navigation (column from 1024 px, wrapped links below, native `<select>` up to 768 px), 44 px targets and one scroll area per page.
- **Editor kept under pages**: the workspace views stay mounted (hidden) while a page is open, as do the editor drawers, which are hidden; typed text survives going to a page and back. The split-screen shortcut is ignored on a page. Picking a note, searching, the daily note, a notification and the eight view toggles in the sidebar or palette return to the workspace first, and a view that was already open is shown rather than toggled off.
- The Storage and GitHub App return handlers and the note deep link clear their query through the router instead of `history.replaceState(null, …)`, which erased the router's state.

### Sidebar user menu and no lost edits — 2026-12-16

- **Sidebar footer**: the profile, password, connected apps, notification and sign-out icons are replaced by a user menu (name and e-mail, Profile, Change password, Connected apps, Notifications, Sign out) that opens from the name. Theme and language stay visible on a second row. One row overflowed the 280 px sidebar and left buttons unclickable with a mouse. The menu works with the keyboard (arrows, Home/End, Escape) and closes on an outside click.
- **Editor**: text or a title typed in the last second before switching note, opening another view (Attachments, Trash…) or toggling split view is now saved, with the id of the note it was typed in, instead of being dropped with the autosave timer. Reloading after a conflict, restoring a revision and deleting the note still discard it, so they never overwrite the server's version (#479, epic #478).

### Visible Administration entry for admins — 2026-12-16

- **Sidebar**: administrators get an "Admin Panel" row just above the user footer, so Administration opens without the three-dots menu. It sits on its own row so the sidebar header and footer keep their width; the menu item stays (#492, #475 item 5, epic #469).

### Guide: several brains with Claude Code, Codex and Hermes — 2026-12-15

- **`docs/mcp-clients.md` §4a** explains one instance serving several brain repositories: adopting them, one token per agent instance across several workspaces, write paths for a numbered-folder layout, how agents pick a brain (`list_workspaces.description`, `get_brain_context`), the secret check and commit attribution, with Claude Code, Codex and Hermes snippets. `STATUS.md` and `BACKLOG.md` track epic #469 (#476).

### Storage tab polish — 2026-12-15

- **Administration → Storage**: the save confirmation also shows next to the Save button; each store shows where it points (`owner/repo · branch`, `bucket/prefix`) under its name; picking another repository no longer leaves a stale prefilled name, and never replaces a typed one; the admin tabs wrap instead of scrolling sideways; "organização" replaces "tenant" in the organization picker; the LGPD controller checkbox gets a one-line explanation; the GitHub App help text names the button as it is (#475, epic #469).

### Adopt existing GitHub repositories as workspaces — 2026-12-15

- **Administration → Storage → Adopt repositories** turns repositories that already hold notes (existing brains) into workspaces, several at once: one GitHub vault store and one workspace per repository (slug defaults to the name without `-brain`), imported by the next `vault:pull --pending`. Nothing is written to the repository. `POST /api/admin/tenants/{tenant}/github/installations/{installation}/adopt` returns a result per repository (`created`, or `skipped`/`failed` with a reason such as `already_adopted` or `slug_taken`); a store registered earlier without a workspace is reused. *Move a workspace* still refuses a non-empty destination.
- **GitHub setup return without `state`** (repository access changed on github.com, `setup_action=update`) now lands on the Storage tab with a notice instead of a 403 "invalid link"; it still never binds an installation (#474, epic #469).

### Secret check on every note write — 2026-12-15

- **Markdown writes that carry a plaintext credential are refused**: MCP `create_note`, `append_to_note` and `update_note`, the editor API, WebDAV `PUT`, templates and ZIP/JSON imports (the note is skipped, the rest imported). The rules are the brains' pre-commit set (GitHub, AWS, OpenAI-style, Tailscale, Slack, private keys, Laravel `APP_KEY`, `*_SECRET=`/`*_PASSWORD=` values, credentials in URLs) plus Jotter's own token prefixes. The error and the audit event (`vault.secret_write_refused`) name the rule and line, never the value; placeholders such as `<…>`, `...` and `${VAR}` pass. Jotter commits to GitHub through the API, so a repository's pre-commit hook never ran on these writes. Pulls of external edits are not blocked. `JOTTER_SECRET_SCAN=false` turns it off; `jotter.secret_scan.patterns` adds rules (#473, epic #469).

### Brain instructions from `AGENTS.md`, and write paths up front — 2026-12-15

- **`get_brain_context` and `initialize`** fall back to `AGENTS.md` (instructions) and `README.md` when the workspace has no `_brain/` folder, as in brains adopted from existing repositories, and say which file they used (`instructions_path`, `readme_path`). `_brain/` still wins when present.
- **`get_brain_context.write_access`** lists what the calling credential may write (`can_write`, scopes, write paths with `{client}` resolved, protected folders), so agents stop discovering it from refused writes.
- **`list_workspaces`** adds a `description` per workspace (first README paragraph, at most 200 characters) to help an agent pick the right brain (#472, epic #469).

### GitHub commits name the agent that wrote — 2026-12-15

- **MCP writes to a GitHub-backed workspace** now record the acting user in the vault journal and name the credential in the commit message: `jotter: 1 nota por Alex via Hermes VPS (via Jotter)` (machine token name) or `… via Claude` (OAuth client name). Before, the MCP route never set the request's `authenticated_subject`, so every agent write was committed as `por Jotter` with a null actor. A token label that looks like an e-mail address falls back to the client slug, so G2 (display names only) still holds (#471, epic #469).

### MCP `read_note` returns the text in `structuredContent` — 2026-12-15

- **`read_note`** now puts the note's Markdown in `structuredContent.content` too, and its `outputSchema` requires it. Clients that honour `outputSchema` read only `structuredContent` (Claude Code 2.1.346 did, in the multi-brain run of 2026-12-15) and saw just `{path, sha256, updated_at}`, so agents re-read every note with `fetch`. `content[0].text` is unchanged (#470, epic #469).

### symfony/http-client 7.4.25 for the November advisories — 2026-12-07

- **`symfony/http-client` v7.4.23 -> v7.4.25** (pulled in by `async-aws/core`), no other package changed. Closes CVE-2026-133750, CVE-2026-133757, CVE-2026-133758 and CVE-2026-134792 (fixed in 7.4.24). `composer audit` now reports no advisories. No code changes.

### Laravel 12.75.0 for the December advisories — 2026-12-05

- **`laravel/framework` v12.72.0 -> v12.75.0**, with its own dependencies (Symfony 7.4.x, Guzzle, Monolog, Carbon and others) inside their current majors. Closes the Laravel advisories published on 2026-12-03 and 2026-12-04, two of them high (GHSA-8h64-cpq2-9h2g, GHSA-c25c-x5r7-2v5m, fixed in 12.74.0), and the Symfony http-kernel, mailer and routing advisories. `symfony/http-client` (pulled in by `async-aws/core`) still has four open advisories and is left for a separate change.

### Frontend XSS advisories: vue-i18n and DOMPurify — 2026-12-05

- **`vue-i18n` 11.4.18 → 11.4.25** (with `@intlify/core-base` and `@intlify/shared`) fixes GHSA-9qc3-h48f-7h96 (high, `sanitizeTranslatedHtml` bypass) and GHSA-786j-gfwp-vhm5 (medium, `escapeParameter` leaves elements open).
- **`dompurify` 3.4.17 → 3.5.1** fixes GHSA-hrxw-jjj6-2g2j (high) and GHSA-qm7q-q8h9-jg8q (medium), both `SAFE_FOR_TEMPLATES` bypasses. No code changes.

### S3 vault validated against real AWS S3 — 2026-11-28

- **The S3 contract suite passes against AWS S3**: 21 tests against a throwaway `us-east-1` bucket with versioning on, virtual-hosted addressing (`path_style=0`) and an IAM user limited to that bucket. Cloudflare R2 is still pending; GCS stays unsupported.
- **`jt test` forwards `JOTTER_TEST_S3_*`** to the test container by name, so the documented command in `docs/guia-conectar-s3.md` reaches a real bucket. Before, the variables stayed on the host and the suite skipped.

### Administration → Storage readable and answering — 2026-11-17

- **Test connection shows its result** on the store itself ("Connection OK (time)" or GitHub's or the bucket's reason), and the button reads "Testing…" while it runs. Before, a test on a store that was already working changed nothing on screen. Each store is now a card with a coloured status, the time of the last check and its error.
- **Saving a store says so** and highlights the new card. Every form field has a visible label, the GitHub form opens on the installed App instead of the personal-token mode, and the panel's inputs and buttons get the admin styles (the admin panel's scoped styles did not reach this component).

### Standard first run: `jotter:install` — 2026-11-16

- **`php artisan jotter:install --admin-email=…`** runs the migrations and, while the installation has no organization, creates the first organization, its workspace and the owner administrator. The defaults come from `JOTTER_TENANT_*` and `JOTTER_WORKSPACE_*`. The password goes to `--password-file` (mode 0600) or is printed once. The command also prints the cron line for the PHP binary that ran it, plus the doctor report. It is safe to repeat after an upgrade. Before this, the deploy steps only migrated: a new installation had no organization, and the admin panel was out of reach.
- **`jotter:doctor`** fails `First organization and administrator` while the installation has no organization, workspace or administrator. The scheduler message now includes the exact cron line.

### GitHub App registered from the admin panel — 2026-11-16

- **Administration → Storage → GitHub App of this installation.** An instance administrator registers the App in one step: the panel posts GitHub's manifest (permissions, `push` webhook, setup and callback URLs) and the callback stores the App in the new `github_app_registrations` table, with the private key and webhook secret encrypted with `APP_KEY`. Nothing is shown or written to disk, and no `.env` edit is needed. Before, the callback returned the four `JOTTER_GITHUB_*` values to copy into `.env` by hand. `.env` still wins when `JOTTER_GITHUB_APP_ID` is set. New endpoints: `GET`/`DELETE /api/admin/github/app`; the callback now redirects to `/?storage=github-app&result=…`.

### Nothing of the app before sign-in — 2026-11-15

- Signed out, the page now shows only the sign-in screen. The app shell (sidebar, notes list, version, command palette) is no longer rendered behind a grey overlay, and no workspace, notes or notification request is sent until a session exists. While `/auth/me` is pending the page stays blank, so the app never flashes on load. Logging out removes the shell from the page.
- The sign-in screen is opaque and full-page, and scrolls on short screens. When a session expires mid-use it covers the still-mounted app (made `inert`), so unsaved editor content survives the re-login.

### Vault in an S3-compatible bucket (epic #432) — 2026-11-13

Nothing changes unless `JOTTER_VAULT_DRIVERS` lists `s3`. A workspace lives under its own key prefix (`<store prefix>/<slug>-<id>/`) in an AWS S3, Cloudflare R2 or MinIO bucket, with the same Markdown layout. Code in `App\Domain\Vault\Store\S3`.

- **Driver (#446).** `S3VaultStore` on `async-aws/s3` (new dependencies: `async-aws/s3`, `async-aws/core`, `symfony/http-client`). Writes are synchronous and carry `x-amz-meta-sha256`. Versions are ETags. Saves use `If-Match`, or `If-None-Match: *` for a new note, so an edit made directly in the bucket is refused with `409`, never overwritten. GCS endpoints (and `settings.conditional_writes: false`) use a MySQL lock plus a `HEAD` instead. Reads are memoized per request. Folders are `folder/` markers. Moves are `CopyObject` + `DeleteObject`, with no batch `DeleteObjects`. Every connection passes the SSRF guard and is pinned to the checked addresses, with 3 s / 10 s timeouts. A provider outage answers `503` "external storage unavailable" and marks the workspace `degraded`. Refused credentials turn the store `failed`, and writes answer `423` until "Test connection" passes. Attachments over `JOTTER_S3_PRESIGN_OVER_BYTES` (8 MB) redirect to a 60-second pre-signed URL that forces the content type and disposition. `vault:reindex` downloads only objects whose listed ETag differs from `remote_version`. `compose.ci.yaml` starts MinIO for `S3VaultStoreMinioContractTest`.
- **Moves, backups and LGPD (#447).** `vault:move` works local ↔ S3. Copies are verified by the SHA-256 metadata and the MD5 ETag, or by downloading the object again when the ETag is not an MD5. The preflight warns (CLI and API `warnings`) when bucket versioning is off. `jotter:backup` copies S3 workspaces unless their bucket is versioned, and `--without-remote-vaults` is new. An unreachable bucket is reported, and it does not fail the backup. `jotter:restore` writes back objects the bucket lost (never over an existing one), reindexes S3 workspaces, and replays tombstones by deleting the tenant's objects. `tenant:delete` deletes every object under the tenant's workspace and move prefixes, and audits `vault.remote_erased`. `jotter:doctor` gains `s3_vault`: versioning, old-version expiry ≤ 30 days, refused stores and degraded workspaces. "Test connection" probes under the store prefix and records the bucket's versioning and lifecycle in `settings.bucket_state`.
- **Docs (#448).** Guide `docs/guia-conectar-s3.md`: IAM policy restricted to the prefix, an R2 token for one bucket, versioning, and a warning about direct bucket access. Deployment and operations sections. Tested against an in-memory S3 API and a local S3 server (moto). **Real AWS S3, R2 and GCS are not validated yet**, and GCS stays unsupported until it passes the contract suite.

### Vault in a private GitHub repository (epic #431) — 2026-11-13

Nothing changes unless `JOTTER_VAULT_DRIVERS` lists `github`. One private repository per workspace; the files stay the same Markdown layout. Code in `App\Domain\Vault\Store\GitHub`.

- **Connection (#439).** Hosted installs use a GitHub App (`JOTTER_GITHUB_APP_*`, manifest flow at `/api/admin/github/manifest`, Setup URL `/api/github/setup`). It asks for `Contents: write` and `Metadata: read`, and gets 1-hour tokens restricted to the store's repository, cached encrypted. Self-hosted stores may use a fine-grained PAT instead. "Test connection" only reads: it refuses public repositories and missing push permission, and records the token expiry and the repository size. The Storage tab has **Connect GitHub**, a repository picker, the controller (LGPD) confirmation and the warning that repository access shows the whole workspace. Tenants can be let in gradually with `JOTTER_GITHUB_BETA_TENANTS`.
- **Reading and external edits (#440).** Files are read from the journal first, then a MySQL blob cache (`JOTTER_GITHUB_BLOB_CACHE_BYTES`, LRU), then the API. `POST /webhooks/github` checks the HMAC signature, drops repeated deliveries, answers `202`, and pulls after the response. `vault:pull --pending` (every minute) finishes what the webhook left, and `vault:pull` (every 5 minutes) polls with a conditional ref read. A pull diffs the recursive tree against the manifest and reprojects notes; the revision author is `github:<login>`. Uninstalling the App, suspending it or removing the repository turns the store `failed` at once.
- **Batched writes (#441).** A save goes to `vault_journal` and returns at once. `vault:flush` (every minute) commits each store's queue as one commit per batch of up to 100 files (Git Database API; inline tree content for text up to 1 MiB, blobs for the rest). The message names the editors and never their e-mails. A write budget per installation or PAT (400/h, 60/min) and GitHub's `Retry-After` delay flushes; they never lose them. A crash between commit and ref update is recovered without a duplicate commit. The workspace list has a `sync` badge (`synced`, `pending`, `delayed`, `read_only`), and the app shows a banner when sending is delayed or the workspace is read-only.
- **Conflicts (#442, D8).** When GitHub and Jotter changed the same file, the GitHub version keeps the name and Jotter's becomes `Name (conflito GitHub AAAA-MM-DD HHMM).md`, with an in-app `vault_sync` notification and the audit event `vault.conflict`. Edits and deletes, moves, NFD names, case twins and force pushes are covered, each by its own test. Symlinks, submodules, oversize files and `.git*` (except `.gitkeep`) are ignored and listed by the doctor.
- **Moving (#443).** `vault:move` works local ↔ GitHub. It refuses a non-empty repository or one already used by another workspace. A push during the move is kept and indexed; a failed move never deletes files pushed from outside.
- **Lifecycle and LGPD (#444).** `tenant:delete` commits the removal of every file and prints and audits (`vault.remote_erased`) the advice to archive or delete the repository, since Git history keeps the content. The erasure-log replay after a restore does the same. `jotter:backup` leaves GitHub workspaces out unless `--with-remote-vaults`, which restores them beside the folder as `.remote-copy`. After a restore, the sync state is rebuilt from the repository. `jotter:doctor` gains `github_vault`.
- **Docs (#438, #445).** Validation spike `docs/20261113-jotter-github-vault-spike.md` (V1–V8; live checks pending) with `scripts/github-vault-spike.sh`. Guide `docs/guia-conectar-github.md`. Deployment and operations sections. The privacy-policy draft covers GitHub as a recipient and Git history. Not built yet: the opt-in `Co-authored-by` trailer, and a commit estimate in the move preflight.

### Pluggable vault stores: common base (epic #430) — 2026-11-13

Nothing changes for an installation that does not set `JOTTER_VAULT_DRIVERS`: every workspace keeps its local folder.

- **Decision (#434).** `docs/decisions.md` records that a workspace vault is the same portable Markdown layout in the local folder (default), an S3-compatible bucket or a Git repository; it accepts D1–D10 and G1–G5. Spec §1/§2 and `docs/architecture.md` say the same.
- **`VaultStore` (#435).** Every vault read and write goes through `App\Domain\Vault\Store\VaultStore` (`read`, `readStream`, `stat`, `write` with an expected version, `writeStream`, `delete`, `move`, paginated `list`, `makeDirectory`, `deleteDirectory`, `capabilities`), resolved per workspace by `VaultStoreResolver`. `LocalVaultStore` keeps every realpath/symlink check of `VaultPathGuard`. `VaultPathNormalizer` holds the shared path rules (`..`, absolute, NUL, `\`, `.git`, 1024 bytes, NFC for remote drivers). Storage, attachments, trash, reindex, quotas, WebDAV, MCP, sharing, exports, publish, import and tenant export use it. `tests/Support/VaultStoreContractTest.php` is the suite every driver must pass.
- **Vault stores (#436).** Table `vault_stores` (credentials encrypted with `APP_KEY`, never returned), `workspaces.vault_store_id`/`vault_prefix`/`storage_state`, `notes`/`attachments.remote_version`. Admin API `/api/admin/tenants/{tenant}/vault-stores` (+ update, delete, "test connection") for instance admins and tenant owners/admins, and a **Storage** tab in the admin panel; both exist only when `JOTTER_VAULT_DRIVERS` lists `s3` or `github`. SSRF guard for S3 endpoints (HTTPS, public addresses only after DNS; `JOTTER_VAULT_ALLOWED_PRIVATE_HOSTS` for an internal MinIO). Audit `vault_store.created|tested|updated|deleted`. `jotter:doctor` gains `vault_stores` and warns that rotating `APP_KEY` requires reconnecting stores. Only the `local` driver (another server folder) is implemented; S3 and GitHub arrive with #432 and #431.
- **`vault:move` (#437).** `vault:move <workspace> --to=<store>|--local [--sync]` preflights (probe, empty destination, driver file limit), turns the workspace read-only (REST, WebDAV and MCP writes answer 423 / a tool error), and `vault:process-moves` (cron, every minute, `JOTTER_VAULT_MOVE_BATCH`) copies it in resumable batches, verifying each file by SHA-256, then swaps the store atomically and records `remote_version`. The source is kept `JOTTER_VAULT_MOVE_RETAIN_DAYS` (7) for `vault:move --rollback`; `vault:finalize-moves` (daily, 02:20) deletes it. Audit `vault.move_started|completed|failed|rolled_back|finalized`. The Storage tab starts moves and shows their progress.
- **Not yet:** instance backup/restore, `tenant:delete` and provisioning still handle only the local folder (#444).

### LGPD block 4c: a restore never brings deleted data back — 2026-11-12

- **Erasure log.** `tenant:delete` and `user:delete` append a tombstone (`type`, `id`, the row's `created_at`, the tenant `slug`, `deleted_at`, `actor`; no names or e-mails) to `storage/app/private/erasure-log.ndjson` (`JOTTER_ERASURE_LOG_PATH`). It is written last inside the deletion's transaction, so nothing is deleted without a tombstone.
- **Every backup carries it** (`erasure-log.ndjson` inside the archive; `manifest.json` → `erasure_log` count).
- **`jotter:restore` replays it** after writing the tables and files back. Its sources are this server's log, the archive's copy and any `--erasure-log=<file or newer backup>` (repeatable).
  - It deletes again, through the same code, every tenant and account named there.
  - It only deletes a row whose id **and** `created_at` match, so a new row that reused a deleted id is safe.
  - It rewrites the live log as the union of all the sources, prints how many it re-deleted, and audits `instance.erasures_replayed`.
- **New-host guard.** Without a log on the server and without `--erasure-log`, the restore warns and refuses unless `--force`.
- **Maintenance.** New `erasure-log:prune` runs nightly at 02:50 and keeps `JOTTER_ERASURE_LOG_DAYS`, 400 days. `jotter:doctor` gains `erasure_log`.
- **Docs.** The decision is recorded in `docs/decisions.md` ("Erasure from backups"). The restore runbook covers the new-host case. Operators should rotate off-server backup copies within 30 days, and the privacy-policy draft says so.

### LGPD block 4b: TOTP two-step verification — 2026-11-10

- **Your profile → Two-step verification.** Anyone who signs in with a password (local provider, or GrandpaSSOn's local fallback) can turn it on.
  - Turning it on asks for the current password (`POST /api/user/two-factor`), shows a QR code and the key, and takes effect only after a first code is confirmed (`POST /api/user/two-factor/confirm`).
  - Confirming shows ten one-time recovery codes once, with a `.txt` download.
  - Turning it off (`DELETE /api/user/two-factor`) and renewing the codes (`POST /api/user/two-factor/recovery-codes`) also ask for the password, limited to 5 tries per 15 minutes.
- **Sign-in in two steps.** After the right password, `POST /api/auth/login` answers `202 {two_factor_required: true}` and nobody is signed in yet. `POST /api/auth/two-factor` with `code` or `recovery_code` completes it.
  - The challenge lives 5 minutes in the session and is dropped after 5 wrong codes. A per-account limiter (15 per 15 minutes) spans challenges.
  - A code is accepted once (replay protection), and a recovery code is consumed when used.
  - Without a session the sign-in is refused, never let through.
  - The `auth.login_success` audit row records `two_factor: totp|recovery_code`.
- **Implementation.** TOTP is RFC 6238 in pure PHP (`App\Domain\Auth\TwoFactor\Totp`: SHA-1, 30 s, 6 digits, ±1 step). The secret is encrypted with `APP_KEY`, and only SHA-256 hashes of the recovery codes are kept, also encrypted. Migration `2026_11_10_000002`. The QR code is drawn in the browser with the `qrcode` npm package.
- **`JOTTER_2FA_REQUIRED_FOR_ADMINS`** (default `false`). Administrators of a local-provider installation get `403 two_factor_setup_required` on `/api/admin/*` and a banner pointing to their profile until they turn it on.
- **`php artisan user:two-factor-reset <e-mail>`** handles a lost authenticator. `jotter:doctor` gains `admin_two_factor`, which lists active administrators without it. `GET /api/auth/me` and the sign-in answer carry `two_factor` (`available`, `enabled`, `required`, `recovery_codes_left`).
- Audit events `user.two_factor_enabled`, `user.two_factor_disabled`, `user.two_factor_recovery_codes_regenerated`, `user.two_factor_recovery_code_used` and `user.two_factor_reset`.
### LGPD block 4a: encrypted instance backups — 2026-11-10

- With `JOTTER_BACKUP_KEY` set, `jotter:backup` encrypts the whole archive with libsodium's secretstream (XChaCha20-Poly1305, 1 MiB chunks, pure PHP) and writes `jotter-backup-<timestamp>.zip.enc`. File names inside are hidden, and the plain ZIP only ever exists in a private scratch folder. A truncated, altered or wrongly keyed archive is refused before anything is restored.
- `jotter:restore` (and the manifest check) recognises encrypted archives and decrypts them to a private temporary file that is always removed. `JOTTER_BACKUP_PREVIOUS_KEYS` (comma-separated) opens archives made before a key rotation; each archive records the key id it needs.
- New `php artisan jotter:backup-key` prints a fresh key. `jotter:backup --unencrypted` forces a plain ZIP. Pruning (`JOTTER_BACKUP_KEEP`) and the doctor's newest-archive check count both `.zip` and `.zip.enc`. The `instance.backed_up` audit row records `encrypted`.
- `jotter:doctor` gains `backup_encryption`: a warning when nightly backups are on without a key, or when a configured key is malformed.
- Without a key nothing changes. `docs/deployment.md` ("Encrypted backups") explains key custody: keep a copy off the server, because without it no backup can be restored.
### LGPD block 3: data subject self-service and `tenant:delete` — 2026-11-10

- **Your profile → Your data** (LGPD art. 18). **Download my data** (`GET /api/user/data-export`) returns one JSON document (`jotter.user-data/1`) with the account, sign-in identities, memberships, groups, note permissions, own comments (in full), watched notes, authored revisions and reviews (metadata only), public links created, notification settings and history, access tokens and connected apps (no secrets), PDF exports and the person's activity log. Note bodies stay out: they belong to the workspace. Limited to 5 per hour per person; audited as `user.data_exported`.
- **Ask for my account to be deleted** (`POST /api/user/deletion-request`, withdrawn with `DELETE`) records `users.deletion_requested_at` (migration `2026_11_10_000001`) and e-mails the other active administrators. Administration → Users lists the requests above the user list with a **Delete** button, `GET /api/auth/me` returns the date, and `jotter:doctor` warns (`deletion_requests`) once a request is older than 15 days, half of the 30 the privacy policy promises. The last active administrator cannot ask (409). Audit events `user.deletion_requested` and `user.deletion_request_cancelled`. Browser sessions only.
- **`php artisan tenant:delete {slug}`** replaces the manual `tinker` runbook. It supports `--dry-run`, `--export-to=` (a `tenant:export` ZIP first; nothing is deleted if it fails), confirmation or `--force`, and `--json`. It deletes the accounts that belong only to the tenant through `UserDeletion`; administrators and members of other tenants only lose their memberships. It keeps access records for the Marco Civil window, detached from the tenant, deletes the rest of the tenant's audit history and the tenant row (with cascades), and removes vault folders only when they are inside `VAULT_BASE_PATH`. It refuses the installation's only tenant. Audit event `tenant.deleted`.
- `docs/hosted-operations.md` ("Remove a tenant", new "Account deletion requests"), the privacy-policy draft (§7) and `docs/deployment.md` describe the new flows.
### Security: dependency updates — 2026-11-10

- **Composer** (`composer audit`: 10 packages with advisories → **0**), updated within the existing constraints, still PHP 8.2:
  - `laravel/framework` 12.64 → 12.72 (critical TokenGuard authentication bypass, relationship-inclusion data destruction, debug-page XSS);
  - `league/commonmark` 2.8.3 → 2.10.7 (XSS and denial-of-service fixes in the server-side Markdown renderer);
  - `symfony/yaml` 7.4.14 → 7.4.23 (front-matter parser: unbounded recursion and exponential parse time);
  - `symfony/http-foundation`, `http-kernel`, `routing` and `mime` → 7.4.22–7.4.23;
  - `guzzlehttp/guzzle` → 7.16.1, `phpseclib/phpseclib` → 3.0.58, `league/flysystem` → 3.36.0, plus their dependencies.
- **npm, production** (`npm audit --omit=dev`: 13 → **0**):
  - `npm audit fix` brought `dompurify` (critical XSS), `axios`, `vue`, `prosemirror-view`, `follow-redirects`, `vite`, `vitest`, `postcss`, `nanoid` and others to fixed versions;
  - **`vue-i18n` 9 → 11** (the app already used the Composition API, `legacy: false`; no code change);
  - **`@milkdown/kit` 7.22.0 → 7.23.0**: the patched `prosemirror-view` requires `prosemirror-model` ≥ 1.25.12, which validates node attributes, and Milkdown 7.22 created images with `title: null`, so images without a title vanished from the WYSIWYG editor. The round-trip fidelity test caught it; 7.23.0 fixes it.
- **Left, development only** (6 moderate): `eslint` 10 → `@eslint/config-array` → `minimatch`, and `@vue/test-utils` → `js-beautify` → `editorconfig`/`glob`/`minimatch`. None ships in the release ZIP, and npm's only remedy is downgrading `eslint` to 9. Revisit when upstream releases fixes.

### LGPD block 1: access records, versioned terms, secure defaults — 2026-11-09

- **Access records (Marco Civil da Internet art. 15).** `audit:prune` now has two windows: access records (`auth.login_success`, `auth.login_failure`, `auth.logout`, `oauth.token_issued`, `mcp.connected`, all with IP) are kept for `JOTTER_ACCESS_LOG_RETENTION_DAYS`, every other event for `JOTTER_AUDIT_RETENTION_DAYS` (default 90). The access window is never shorter than the audit window, and by default equals it, so self-hosting is unchanged. A hosted (commercial) operator sets `JOTTER_ACCESS_LOG_RETENTION_DAYS=184`. New option `audit:prune --access-days=`; the scheduler no longer hard-codes `--days=90`, so it reads the configuration.
- **Versioned acceptance of the terms.** `JOTTER_TERMS_VERSION` labels the published Terms/Privacy texts. Sign-up records the accepted version in `users.terms_version` (migration `2026_11_09_000001`). `GET /api/auth/me` and the login answer carry `terms` (`version`, `accepted_version`, `accepted_at`, `acceptance_required`). When the version changes, or for accounts that never accepted it, the SPA shows a banner with the links and an **I have read and accept** button (`POST /api/auth/terms/accept`, browser sessions only, audited as `user.terms_accepted`). Without a version label nothing changes.
- **Secure defaults checked by `jotter:doctor`** (warnings, never critical): `session_security` (`SESSION_SECURE_COOKIE`, `SESSION_ENCRYPT`, `SESSION_HTTP_ONLY`), `log_retention` (a `single` log channel never rotates; use `LOG_STACK=daily` with `LOG_DAILY_DAYS`), and `access_log_retention` (judged only when Terms/Privacy URLs are published). `.env.example` now sets `SESSION_ENCRYPT=true`; existing sessions are signed out once when an installation turns it on.
- The privacy-policy draft separates access records (6 months) from the rest of the audit log (90 days), and `docs/legal/README.md` explains the version label.

### Account deletion and name correction (LGPD, #390 follow-up) — 2026-11-09

- **Administration → Users → Delete** (`DELETE /api/admin/users/{user}`, or `php artisan user:delete <e-mail>`) deletes the account in one transaction. It removes memberships (by user id, e-mail and linked SSO identities), manual tokens, OAuth grants, note ACL entries, identities and sessions; notifications, preferences, watches and group memberships cascade. Comments stay with "Deleted user" as author, revision, audit and PDF-export actors become `deleted-user`, and the e-mail is removed from audit metadata. Notes are untouched. Deleting yourself or the last active administrator is refused. Audit event `user.deleted` carries no personal data.
- **Edit profile** in the sidebar (`PUT /api/user/profile`) lets people correct their name with local sign-in; with OIDC or GrandpaSSOn the answer is 409, because the provider owns the name. Audit event `user.profile_updated`.
- The privacy-policy draft now explains how to answer correction and deletion requests.

### Terms of use and privacy policy drafts (#390) — 2026-11-08

- `docs/legal/termos-de-uso.rascunho.md` and `docs/legal/politica-de-privacidade.rascunho.md` are pt-BR drafts (LGPD) for the operator to review. They describe the data Jotter actually keeps, the default retention periods and the possible processors. Nothing is published. Configuring `JOTTER_BRAND_TERMS_URL` / `JOTTER_BRAND_PRIVACY_URL` shows the links and makes sign-up require acceptance.

### Self sign-up with administrator approval (#390) — 2026-11-08

- With `JOTTER_SIGNUP_ENABLED=true` (local authentication only), the sign-in screen offers **Create an account**. `POST /api/auth/register` creates an inactive account (`signup_status=pending`) and e-mails every active administrator. The answer is identical for e-mails that already have an account, and requests are limited per IP (`JOTTER_SIGNUP_REQUESTS_PER_HOUR`, 5).
- Administration → Users lists pending requests with **Approve** (activates the account, adds `JOTTER_SIGNUP_DEFAULT_WORKSPACE` with `JOTTER_SIGNUP_DEFAULT_ROLE` when set, e-mails the person) and **Reject** (e-mails the person and deletes the request). New endpoints: `POST /api/admin/users/{user}/approve|reject`.
- A pending person who signs in with the right password gets "waiting for approval" (403). `JOTTER_SIGNUP_ALLOWED_DOMAINS` limits who may ask. When the operator publishes terms or privacy URLs, accepting them is required and recorded (`terms_accepted_at`). Migration `2026_11_08_000002`; audit events `signup.requested|approved|rejected`.

### Workspace storage quotas (#390) — 2026-11-08

- Each workspace has a storage quota: `JOTTER_WORKSPACE_QUOTA_MB` (default **1024**, 0 = unlimited). It can be overridden per workspace in Administration → Workspaces or with `php artisan workspace:storage <slug> --quota=<MB|0|default>`. Migration `2026_11_08_000001` adds `storage_quota_mb`, `storage_bytes` and `storage_measured_at` to `workspaces`.
- Only growth is refused: notes, attachments, imports (checked before anything is written) and WebDAV/MCP writes that would pass the quota answer **507 Insufficient Storage** (MCP: a readable tool error). Edits that do not grow the vault and deletes always work.
- Usage is measured from disk on first use and hourly (`workspace:storage --measure`), and kept current by each write's size delta in between. `/api/workspaces` returns a `storage` status, the SPA shows a banner from 80% (`JOTTER_WORKSPACE_QUOTA_WARN_PERCENT`) and when the workspace is full, and `jotter:doctor` lists workspaces near or over their quota.
- **Upgrade note:** a workspace already over 1 GiB stops accepting growth right after the upgrade. Run `php artisan workspace:storage --measure` and raise the quotas you need.

### Instance backup and restore (#390) — 2026-11-08

- **`php artisan jotter:backup`** writes one ZIP with every Jotter table (NDJSON, prefix-independent) and every vault file, in pure PHP (no `mysqldump`, no `exec`). It is written to `JOTTER_BACKUP_PATH` (default `storage/app/private/backups`), never under `public/`, and keeps the newest `JOTTER_BACKUP_KEEP` (7). `--no-vaults` / `--no-database` limit the archive. With `JOTTER_BACKUP_DAILY=true` it runs nightly at 01:30.
- **`php artisan jotter:restore <zip>`** replaces the archived tables in one transaction (a corrupt archive changes nothing), skips generated columns, writes the vault files back (`--vault-root` moves them), refuses archives from newer code, and never writes outside a vault.
- Sessions, cache, queues, reset tokens and the semantic index are left out; GrandpaSSOn's tables in a shared database are never read. `jotter:doctor` reports the newest backup and warns after 48 hours when nightly backups are on. Runbook: `docs/deployment.md`, "Backup and restore". Also recorded: Jotter stays MIT-licensed (`docs/decisions.md`).

### Playwright E2E of the OAuth consent screen — 2026-11-06

- `frontend/e2e/oauth-consent.spec.ts` drives the consent screen in a real browser. A signed-in administrator registers a client (DCR), gets nothing pre-selected, is refused without a workspace, grants one workspace, and the client exchanges the code (PKCE) for a token whose `list_workspaces` shows only that workspace. Revoking it under Administration → Connected apps then makes the token answer 401. Without a session, the request goes to the SPA login, comes back to the consent screen after sign-in, and a denial returns `access_denied` with the client's `state`.
- `jt e2e` (both `scripts/jt.sh` and `scripts/jt.ps1`) turns on `JOTTER_OAUTH_ENABLED` for its stack; elsewhere, `compose.yaml` leaves it to `.env` (off by default). The spec skips with a message when OAuth is off.

### Semantic search, opt-in (#412) — 2026-11-06

- New MCP read tool **`semantic_search`** searches by meaning in workspaces that opted in. It returns `{mode, reason, results}` with the best passage and a score per note, and falls back to full-text search (`mode: "fulltext"`) when semantic search is off, the workspace has not opted in, the index is empty, or the provider fails.
- Embeddings come from any OpenAI-compatible `/embeddings` endpoint (`JOTTER_EMBEDDINGS_*`: OpenAI, Ollama, LM Studio…) and are stored in the rebuildable `note_embeddings` table (migration `2026_11_06_000002`, which also adds `workspaces.semantic_search`).
- `semantic:index` runs from the scheduler every five minutes and embeds at most 100 changed notes per run, never in a web request. `--workspace=<slug> --enable|--disable` opts a workspace in or out (opting out deletes its index), and `--rebuild` recreates the index.
- Off by default (`JOTTER_SEMANTIC_ENABLED=false`); with it off, any existing index is deleted. Results respect note ACLs and the token's workspace list. `jotter:doctor` reports which workspaces send text to which provider and how much is indexed. Decision recorded in `docs/decisions.md`.

### OAuth Client ID Metadata Documents (#411) — 2026-11-06

- The OAuth server accepts an `https://` URL as `client_id` (CIMD, as recommended by MCP 2025-11-25) and announces `client_id_metadata_document_supported`. The document is fetched, checked (its `client_id` equals the URL, the redirect URIs pass the allowlist, it is a public client) and cached in `oauth_clients` (`kind=cimd`, TTL from `Cache-Control` between 5 min and 24 h).
- SSRF guards: https on port 443 only, no IP-literal hosts, every resolved address must be public (private, loopback, link-local, CGNAT and IPv4-mapped ranges refused), the connection is pinned to the checked address, no redirects, 5 s timeout, 5 KB cap.
- The consent screen shows the host that published the document. Errors are shown on the error page with the reason; nothing is cached on failure.
- `jotter:doctor` warns when outbound HTTPS fails. `JOTTER_OAUTH_CIMD_ENABLED=false` turns CIMD off; dynamic registration keeps working either way. Migration `2026_11_06_000001` widens `oauth_clients.client_id` to 512 characters and adds `kind` and `metadata_expires_at`.

### WebDAV `ETag` / `If-Match` (#410) — 2026-11-06

- WebDAV files carry a strong `ETag`, the SHA-256 of the bytes on disk (the same value as MCP `sha256` and REST `content_hash`), on `GET`/`HEAD`, `PROPFIND` (`getetag`) and every successful `PUT`.
- `PUT` and `DELETE` with `If-Match` succeed only when the tag still matches, otherwise **412** with the current `ETag`; `If-None-Match: *` creates only. The check runs under the per-note lock the MCP tools and the editor take (423 when it is busy). `GET` answers 304 to a matching `If-None-Match`. `HEAD` is now served.
- A `PUT` without conditional headers still overwrites and still answers 201.

### Fix: manual MCP tokens for GrandpaSSOn users (#414) — 2026-11-06

- A GrandpaSSOn sign-in now links the SSO user's UUID to the local account in `identities` (provider `grandpasson`), as OIDC already did. Manual tokens resolve the local user id, so memberships stored under the UUID now apply to them; before, `list_workspaces` came back empty for those people.
- `mcp:token` infers the tenant from every subject id of the account (local id, e-mail, linked identities), not only the local id.
- The link is written only when missing or pointing at another account, so a normal request adds one read. People who have not signed in since the upgrade get it on their next sign-in.

### OAuth follow-ups: admin Connected apps and GrandpaSSOn sign-in — 2026-11-04

- **Administration → Connected apps**: a new tab lists every person's OAuth connections (client, redirect host, user, workspaces, scopes, client slug, last use, expiry) and revokes any of them, using the existing `/api/admin/oauth-grants` API.
- **OAuth consent after a GrandpaSSOn sign-in**: GrandpaSSOn always returns to `APP_URL`, which dropped the `?return_to=` of the consent screen. The SPA shell route (`/`) now resumes a pending consent from the session once the browser session resolves. The remembered path is limited to `/oauth/authorize?…` and expires after ten minutes; the OIDC callback uses the same rule.
- **Fix: OAuth tokens for GrandpaSSOn users.** With GrandpaSSOn the subject id is the SSO user's UUID, so the token resolver could not load the account and every OAuth access token answered 401. Grants and tokens now also store the local `user_id` (new nullable column on `oauth_grants` and `machine_tokens`, migration `2026_11_04_000002`); access checks still use the subject id, so memberships keyed by the SSO UUID apply. The admin grant list shows the right e-mail for these users.
- Follow-ups filed as issues: WebDAV `ETag`/`If-Match` (#410), CIMD (#411), semantic search (#412).

### Five-client guide and OAuth doctor checks — 2026-11-04 (brain multi-agent epic, PR 6)

- **`docs/mcp-clients.md` rewritten** for the brain: preparing the vault (`brain:init`, OAuth on), scoped manual tokens, and setup for Claude Code, Codex CLI/IDE, Hermes Agent, Claude web/Desktop/mobile (OAuth), and ChatGPT Developer Mode (OAuth, callback allowlist), plus Cursor and Claude Desktop via `mcp-remote`; the same three-step smoke test for every client; common errors for scopes, write paths, hash conflicts, 429, and OAuth.
- **Token snippets** in Administration → MCP tokens gain Codex (`config.toml` with `bearer_token_env_var`) and Hermes (`config.yaml` with `tools.include`).
- **`jotter:doctor`**: when OAuth is enabled, checks the issuer is HTTPS, the metadata and OAuth routes are registered (in-process, no HTTP call to itself), the redirect allowlist is non-empty and only https or loopback, and `oauth:prune` is scheduled; reports "disabled" otherwise.
- README and `/llms.txt` describe the brain, scoped tokens, write tools, and OAuth.

### Embedded OAuth 2.1 server for MCP — 2026-11-04 (brain multi-agent epic, PR 5)

- **Claude web and ChatGPT connect by URL** once `JOTTER_OAUTH_ENABLED=true` (off by default): RFC 9728 protected-resource and RFC 8414 authorization-server metadata, RFC 7591 dynamic client registration (redirect URIs checked against `JOTTER_OAUTH_REDIRECT_ALLOWLIST`, 10/hour per IP), authorization code with mandatory PKCE `S256`, rotating refresh tokens with reuse revocation, RFC 7009 revocation. Opaque hashed tokens, no JWT or keys (`App\Domain\OAuth\OAuthServer`, `RedirectUriPolicy`).
- **Consent screen** (Blade, branded, en/pt-BR): client name and redirect host, loopback warning, workspaces (none pre-selected, one organisation), optional write with pre-filled write paths, client slug, validity. Without a session the request resumes after SPA or OIDC login (`return_to` limited to `/oauth/authorize?…`).
- **Access tokens** `jt_oat_` (1 h) are `machine_tokens` rows with `kind=oauth` and the grant's scopes, workspaces, and write paths, so MCP applies the same rules as manual tokens; OAuth never grants `api:*`. Refresh tokens `jt_ort_` (30 days) rotate; replaying a code or a rotated refresh token revokes the grant.
- **Connected apps**: `GET/DELETE /api/user/oauth-grants` with a sidebar modal; `GET/DELETE /api/admin/oauth-grants` for administrators. Revoking a grant revokes its access and refresh tokens.
- **`oauth:prune`** daily at 02:45. Migration `2026_11_04_000001` (idempotent) adds `oauth_clients`, `oauth_grants`, `oauth_auth_codes`, `oauth_refresh_tokens`, `machine_tokens.oauth_grant_id`, and the `machine_tokens.client_id` foreign key.
- **Audit**: `oauth.client_registered`, `oauth.grant_created`, `oauth.token_issued`, `oauth.grant_revoked`.
- **Tests**: `OAuthPkceFlowTest`, `OAuthRefreshRotationTest`, `OAuthMetadataTest`, `OAuthPruneCommandTest`, OIDC return tests; Vitest for `ConnectedAppsModal` and `oauthReturnTo`.

### Brain tools and the `brain` vault pack — 2026-11-04 (brain multi-agent epic, PR 4)

- **`get_brain_context`**: one call returns the vault router, the agent rules, every project's state (front matter of `projetos/*/estado.md`), and the 10 latest changes, trimmed to 24 KB with a `truncated` flag (`App\Domain\Mcp\BrainTools`).
- **`list_recent_changes`** (`since?`, `limit` ≤ 100): revisions with actor and, for agent writes, the MCP client (matched by the written SHA-256 in `mcp.note_written`).
- **`get_outgoing_links`** over MCP; the REST endpoint now shares the same `App\Domain\Links\OutgoingLinks` service.
- **`search` / `fetch` in the OpenAI connector shape** across every reachable workspace (`id` = `<workspace_id>:<path>`, `url` = SPA deep link), so ChatGPT Deep Research can use the brain.
- **SPA deep link** `/?workspace=<id>&note=<id>` opens the note and cleans the URL.
- **`brain:init <workspace>`** (`--locale`, `--dry-run`, `--json`) lays out `_brain/`, `projetos/`, `decisoes/`, `diario/`, `inbox/`, `pessoas/` from `resources/brain/{pt-BR,en}`; idempotent, never overwrites, audited as `brain.initialized`. **`templates:pack --pack=brain`** builds the same layout as an importable ZIP.
- **Tests**: `BrainContextToolTest`, `OpenAiSearchFetchTest`, `BrainInitCommandTest`, updated `McpProtocolTest`; Vitest for the deep link.

### MCP write tools and optimistic concurrency — 2026-11-03 (brain multi-agent epic, PR 3)

- **`create_note`, `append_to_note`, `update_note`** over MCP, listed only for tokens with `mcp:write` and confined to the token's write paths (`App\Domain\Mcp\McpNoteWriter`). `_brain/`, `.trash/`, `_resources/`, `_templates/`, `.obsidian/` are never writable; only `.md`; 256 KB per call; the tenant plan and the write budget (30/min, 500/day → 429) apply.
- **Glob matching** of write paths by `WritePathPolicy` (own translation: `**` crosses folders, `*`/`?` stay in one segment, `{client}` = client slug) instead of `fnmatch`, whose `FNM_PATHNAME` mode does not treat `**` as recursive.
- **Concurrency**: per-note `Cache::lock` keyed by `sha1(path)`; `update_note` compares `expected_sha256` with the hash of the file on disk inside the lock, so out-of-band edits not yet reindexed are never overwritten. `append_to_note` supports a `heading` section (`MarkdownSectionAppender`) and a 24 h `idempotency_key`.
- **`read_note`** returns `structuredContent {path, sha256, updated_at}` plus an `outputSchema`; write tools publish `outputSchema` and write annotations (`update_note` is `destructiveHint: true`).
- **Audit** `mcp.note_written` with tool, token, client, path, bytes, and SHA-256 before/after; every write still creates a revision.
- **REST**: `PUT /notes/{id}` accepts `base_sha256` and answers 409 `{current_sha256}` on a stale base (423 if the note is locked); `GET` and the save response include `content_hash` (the `GET` value is hashed from disk). The editor sends it on every autosave and shows a conflict banner with "reload" / "overwrite".
- **Fix**: MCP tool `content` (`params.arguments.content`) is no longer trimmed or turned into `null` by the request middleware, so written bytes and hashes match what the agent sent.
- **Tests**: `McpWriteToolsTest`, `NoteOptimisticConcurrencyTest`, `WritePathPolicyTest`, `MarkdownSectionAppenderTest`, updated `McpToolCatalogTest`; Vitest for the conflict flow.

### MCP protocol polish and rate limits — 2026-11-03 (brain multi-agent epic, PR 2)

- **Protocol `2025-11-25`** negotiated first; an unsupported `MCP-Protocol-Version` header answers 400; a foreign browser `Origin` answers 403 (`mcp.origin_rejected`, extra origins via `JOTTER_MCP_ALLOWED_ORIGINS`).
- **401 is discoverable**: `WWW-Authenticate: Bearer realm="jotter", scope="mcp:read"`, with `resource_metadata` once `JOTTER_OAUTH_ENABLED=true` (OAuth server lands later; off by default).
- **Tool annotations and titles** on every tool (`readOnlyHint: true`, `openWorldHint: false` for reads) via `App\Domain\Mcp\McpToolCatalog`; `tools/list` is filtered by scope and a tool needing a missing scope answers 403 `insufficient_scope`.
- **Dynamic `instructions`**: server text plus the default workspace's `_brain/instructions.md`, ACL-checked, cut at 4 KB on a UTF-8 boundary (`McpInstructions`).
- **Rate limits** (`McpRateLimiter`, cache-backed, no daemon): 120 calls/min per token; write budget 30/min and 500/day ready for the write tools. 429 with `Retry-After`, audited as `mcp.rate_limited`. Configurable in `jotter.mcp.rate_limits` / `.env`.
- **Audit**: `mcp.method_called` now records `tool`, `token_id`, `client_slug`, and the tenant.
- **Tests**: extended `McpProtocolTest`; new `McpRateLimitTest`, `McpToolCatalogTest`.

### Scoped machine tokens — 2026-11-03 (brain multi-agent epic, PR 1)

- **BREAKING — existing machine tokens are now MCP read-only (`mcp:read`).** A token used on the REST API or WebDAV gets 403 `insufficient_scope`. Reissue it with the scopes it needs, for example: `php artisan mcp:token you@example.com --workspace=<slug> --scope=api:read --scope=api:write --name="Obsidian sync"`. Tokens owned by administrators were given an explicit list of every workspace in their tenant, so their MCP reach is unchanged.
- **Scopes** `mcp:read`, `mcp:write`, `api:read`, `api:write`, enforced per route by `EnforceCredentialAudience`; `/api/admin/*`, `/api/auth/*`, `/api/user/*` never accept a token. Denials are audited (`auth.forbidden`, reason `insufficient_scope` / `credential_not_allowed`, with `token_id` and `client_slug`).
- **Workspace allowlist, write paths, client slug, expiry, last use** on `machine_tokens` (migration `2026_11_03_000001`, idempotent). Tokens never inherit the administrator bypass, so note ACLs apply to agents; administrator-owned tokens must list their workspaces.
- **Every identity provider**: `CredentialScopedIdentityProvider` + `MachineTokenResolver` resolve tokens under `local`, `oidc`, and `grandpasson`. Unknown or expired `jt_mkt_` tokens answer 401 without falling back to the session. GrandpaSSOn service tokens need `kb:read` on MCP.
- **Issuance**: `mcp:token --workspace --scope --write-path --client --expires`, and the same fields in Administration → MCP tokens (workspace checkboxes, scopes, write paths pre-filled with `inbox/{client}/**` and `diario/**` when `mcp:write` is chosen, expiry; the list shows scope, reach, last use, expiry).
- **Decision** recorded in `docs/decisions.md` (D1–D8), superseding the write-tools deferral in `docs/mcp.md`.
- **Tests**: `McpTokenScopeTest`, `TokenAudienceTest`, `TokenWorkspaceAllowlistTest`, `MachineTokenWritePathTest`, extended `AdminMachineTokenTest`, Vitest for the token form.

### CI runs locally, without GitHub Actions — 2026-11-03

- **Removed** `.github/workflows/ci.yml`. Nothing runs on GitHub anymore; the `test` required status check on `main` must be removed from branch protection by the owner.
- **`jt ci`** (`scripts/jt.sh` and `scripts/jt.ps1`) runs the former workflow's steps — `composer install`, `up`, `test`, `e2e`, `release`, `release:verify` — then `down --volumes`. It uses its own Compose project (`jotter-ci-<hash>`) so it never touches the development database, refuses a dirty tree unless `--allow-dirty`, supports `--dry-run`, and writes `dist/ci/last-run.txt` (summary), `dist/ci/last-run.log`, and `dist/ci/passed-<sha>` on a clean pass. `make ci` calls it.
- **Pre-push hook** `.githooks/pre-push`, enabled with `jt ci:install-hook`: every pushed commit needs `dist/ci/passed-<sha>`; pushing HEAD without one runs `jt ci` first. Skip once with `JOTTER_SKIP_CI=1`.
- **`compose.ci.yaml`** no longer publishes port 8080, so a CI run coexists with a running dev stack (Playwright already uses the internal `jotter-web` alias).
- **Brain multi-agent plan files** — `docs/superpowers/specs/2026-11-03-jotter-brain-multiagent-design.md` and `docs/superpowers/plans/2026-11-03-jotter-brain-multiagent.md` were referenced by #401 but not committed (`/docs/superpowers` is git-ignored); added with `git add -f`.

## v0.10.0 — 2026-08-31

Tagged release: [v0.10.0](https://github.com/suporterfid/jotter/releases/tag/v0.10.0), built with `jt release` as `jotter-release-v0.10.0.zip` (+ `.sha256`, attached to the GitHub Release; `VERSION` inside the artifact reads `v0.10.0`). Packages the four 2026-08-31 deliveries below — multi-instance release + installation doctor (#391), branding by environment + hosted-mode plan/trial (#392), CLI provisioning + transactional e-mail (#394), and the MCP client path with migration guides and the demo vault (#395) — plus the design-token guard fix (#393).

## v1 (post-v0) — 2026-08-31: MCP client guides, migration guides, demo vault, README

Connecting Claude Code, Cursor, and Claude Desktop to a vault is now a documented, tested five-minute path (`docs/mcp-clients`).

- **MCP server compatibility** — `initialize` negotiates the protocol version (`2025-06-18` / `2025-03-26` / `2024-11-05`), `notifications/*` answer 202, `ping`/`resources/list`/`prompts/list` implemented, every tool publishes an `inputSchema`, new `list_workspaces` tool, and `workspace_id` defaults when the token reaches exactly one workspace (otherwise a recoverable `isError` result lists the options). `serverInfo.version` reports the release version.
- **Machine tokens** — `App\Domain\Auth\MachineTokenIssuer`; admin API `GET/POST /api/admin/machine-tokens`, `DELETE …/{id}` (revoke); `php artisan mcp:token <email>`; audited as `machine_token.created` / `machine_token.revoked`. Administration gains an **MCP tokens** tab that issues a token and shows copy-ready snippets for Claude Code (`claude mcp add` + `.mcp.json`), Cursor (`.cursor/mcp.json`), and Claude Desktop (`claude_desktop_config.json` via `mcp-remote`) with the current host filled in (`McpClientSnippets.vue`).
- **Docs** — `docs/mcp-clients.md` (per-client setup validated against current official docs, smoke test, curl proof, common errors), `docs/migrate-from-obsidian.md`, `docs/migrate-from-notion.md`, `docs/mcp.md` refreshed; README gains "Use with AI agents (MCP)", "Hosted option" (cadernia.app), and "Self-hosting on shared PHP hosting"; `/llms.txt` lists the guides and the MCP endpoint.
- **Import sources** — `source=generic|obsidian|notion` on `POST /api/workspaces/{id}/import`, `vault:import --source=`, and a selector in the import dialog. Obsidian: strips the vault-folder wrapper, skips `.obsidian/` and `.trash/`. Notion: strips 32-hex page ids from paths, URL-decodes links, turns page links into `[[wikilinks]]`, keeps attachments; CSV databases are reported, not imported (`ImportPathNormalizer`).
- **`demo:seed {workspace-slug}`** — 25 interlinked pt-BR notes (wiki, ADRs, meeting notes, runbooks, projects) from `resources/demo/pt-BR` for public demos and screenshots; every wikilink resolves.
- **Tests** — `McpProtocolTest`, `AdminMachineTokenTest`, `ImportSourcesTest`, `DemoSeedCommandTest`, `LlmsTxtTest`; Vitest `McpClientSnippets.spec.ts`.

## v1 (post-v0) — 2026-08-31: CLI provisioning and transactional e-mail

A new hosted customer is ready with one SSH command, and e-mail leaves for real (`feat/provisioning-and-mail`). Runbook: `docs/hosted-operations.md`.

- **`tenant:provision`** — tenant, workspace with vault at `VAULT_BASE_PATH/<workspace-slug>`, owner admin with a random 20-character password (created through `platform:bootstrap-admin`), owner membership, trial plan (`--trial-days=14 --seats=5`), starter templates in `--locale`, welcome e-mail; prints URLs and the password once (`--json` too). Exit 2 when the tenant exists; existing users are reused without touching their password. The password is never logged or audited (`tenant.provisioned`).
- **Transactional e-mail** — shared `x-mail-layout` shell with operator branding; `WelcomeEmail` (login, WebDAV, MCP guide, trial length), `PasswordResetEmail` (sent by `AdminUserController::resetPassword`, no password inside), `TrialReminderEmail` (3 days before) and `TrialEndedEmail` (on expiry), both driven by the daily `tenant:expire-trials` task and sent at most once per tenant (`trial_reminder_sent_at`, `trial_ended_notified_at`). Notification e-mails reuse the layout. i18n in `lang/{en,pt-BR}/emails.php`. Sending is synchronous; if `QUEUE_CONNECTION=database` is used, the scheduler drains it with `queue:work --stop-when-empty`. `.env.example` documents SMTP (Resend / Postmark).
- **`tenant:export {slug} --to=`** — one ZIP with every vault file, the JSON backup (`WorkspaceJsonBackup`, now shared with the API export), and `tenant.json` (plan, workspaces, memberships, users) for LGPD portability; refuses the document root; audited as `tenant.exported`.
- **Starter templates** — `resources/templates/{en,pt-BR}/_templates/` (ADR, meeting notes, daily, runbook, PRD) using TemplateEngine placeholders; `templates:pack` builds a ZIP the import endpoint accepts.
- **Tests** — `TenantProvisionCommandTest`, `TenantExportCommandTest`, `TemplatePackTest`, `TransactionalEmailTest` (all with `Mail::fake()`).

## v1 (post-v0) — 2026-08-31: Branding by environment and hosted-mode plan/trial

Jotter (MIT) is also offered as the hosted service "Cadernia". Both are the same engine: branding and plan state are configuration with self-hosting-neutral defaults (`docs/decisions.md`, "Single engine; hosting is configuration"). Zero change with defaults; no payment code (`feat/brand-and-plan`).

- **Branding.** `JOTTER_BRAND_NAME` (default `APP_NAME`), `JOTTER_BRAND_LOGO_URL`, `JOTTER_BRAND_SUPPORT_URL`, `JOTTER_BRAND_TERMS_URL`, `JOTTER_BRAND_PRIVACY_URL`, `JOTTER_BRAND_POWERED_BY` (default `true`) in `config/jotter.php`/`.env.example`, exposed as `data.brand` on `GET /api/auth/config`. The SPA uses them for the tab title, sidebar header (`BrandMark`), login heading, footer links and "Powered by Jotter" (`BrandFooter`); `app.blade.php` for `<title>`/OG; published pages get a footer with the links and the powered-by credit.
- **Plan and trial.** `tenants.plan_status` (`self_hosted` default, `trial`, `active`, `past_due`, `read_only`), `trial_ends_at`, `plan_name`, `plan_seats`. `GET /api/tenants` returns a `plan` payload; the SPA shows "Trial ends in N days" (en/pt-BR) and a read-only notice. Expired trial, `past_due`, and `read_only` block writes behind `workspace.write`, WebDAV `PUT`/`MKCOL`/`DELETE`, and import with 402 + localized message while reading, search, ZIP/JSON/PDF export, and login keep working. `plan_seats` refuses a membership for a new subject beyond the limit (402). Audited as `plan.write_blocked` / `plan.seat_limit_reached`.
- **Operator commands.** `tenant:plan {slug} --status= --trial-days= --seats= --name= [--json]` (audited as `tenant.plan_changed`) and `tenant:show {slug} [--json]`. Scheduled `tenant:expire-trials` (daily 03:00 via `schedule:run`) moves overdue trials to `read_only` and records `tenant.trial_expired`.
- **Tests.** `BrandingTest`, `TenantPlanEnforcementTest`, `TenantPlanCommandsTest`, scheduler registration; Vitest `Brand.spec.ts`, `PlanBanner.spec.ts`.

## v1 (post-v0) — 2026-08-31: Multi-instance release and installation doctor

Shared-hosting production means one installation per client on its own subdomain, no daemon, and a single cron per installation. This entry makes the release ZIP install predictably N times on one host and lets each installation diagnose itself (`feat/multi-instance-release`).

- **Versioned artifact.** `jt release` resolves the version from the exact git tag or `0.0.0-<short sha>`, writes it to `VERSION` inside the ZIP, and names the artifact `dist/jotter-release-<version>.zip` with a matching `.sha256`. `GET /api/auth/config` exposes it as `data.version`; `jt release:verify` accepts the newest ZIP or an explicit path; CI uploads the glob.
- **`php artisan jotter:doctor`** (`--json` for machines, exit code 1 on any critical failure). Checks PHP version and required/recommended extensions, `APP_KEY`, `APP_ENV`, `APP_DEBUG`, `APP_URL` HTTPS, `storage/` and `bootstrap/cache` writability, `VAULT_BASE_PATH` existence/writability/location outside the document root, vault free disk space, database connectivity, pending migrations, `MAIL_MAILER`, `APP_INSTANCE_SLUG`, and the scheduler heartbeat (last `schedule:run` within 5 minutes). Logic lives in `App\Domain\Health\InstanceDoctor`.
- **`GET /api/health`** — unauthenticated `{status, version, scheduler_last_run_at}`, 503 when MySQL does not answer, registered outside the `api` middleware group so session/cache/throttle failures cannot turn a 503 into a 500. Exposes no slug, path, hostname, or configuration.
- **Scheduler is the only executor.** `routes/console.php` registers every periodic job (`notifications:send-digest`, new `notifications:process-deliveries`, `pdf:process-exports`, `analytics:rollup`, `vault:reindex --all`, `vault:purge-trash`, `vault:prune-revisions`, `audit:prune`, plus a heartbeat) for the one-line `schedule:run` cron, with cache-lock overlap protection and no `runInBackground()`. `notifications:process-deliveries` closes a real gap: `LocalJobDispatcher` only logged `SendNotificationEmail`, so pending deliveries were never sent without a queue worker. `vault:reindex` gained `--all`.
- **`APP_INSTANCE_SLUG`** identifies an installation; it is shared into every log line's context and printed by the doctor. `.env.example` now documents every production-required variable.
- **Rehearsal verb.** `jt release:doctor` extracts the newest ZIP into `dist/install-test/`, writes an isolated `.env`, runs `schedule:run` once, and runs the doctor inside the extracted copy (both `jt.sh` and `jt.ps1`).
- **Docs and tests.** `docs/deployment.md` gains "Multiple instances on one shared host", the health endpoint contract, and the scheduled-jobs table; feature tests cover the doctor (ok, failure, severities, JSON), `/api/health` (200/503/no leaks), scheduler registration and heartbeat, and the deliveries command.

## v1 (post-v0) — 2026-07-29: UI audit follow-through

`BACKLOG.md`'s Milestone checkmarks tracked backend/API delivery, not UI delivery — a 2026-07-29 audit of the SPA against the roadmap found 14 backend-complete features with no frontend surface. All 14 gaps (#156–#169) plus a follow-up (#197) are closed:

- **#156** search filters (title/tags/modified-date) exposed in `SearchResults.vue` (PR #170)
- **#169** nested folders rendered as a collapsible tree, not a flat list, via `NoteTreeNode.vue` (PR #172)
- **#168** attachment browser/management added (`AttachmentsPanel.vue`, PR #174)
- **#157** version history/restore added (`HistoryPanel.vue`, PR #176)
- **#160** typed properties UI added (`PropertiesPanel.vue`, PR #178); also fixed `NoteProperty::type` not casting to its enum, which silently nulled every non-string property value from the API
- **#162** templates/daily notes added: template picker in the New Note modal, daily-note header button (PR #180)
- **#158** comments added (`CommentsPanel.vue`, PR #182)
- **#166** audit log viewer added (`AuditLogViewer.vue`, PR #184); also fixed `AuditLogQueryController` requiring a `tenant_id` match most recorder call sites never populated
- **#164** workspace import added; also fixed sidebar 5-icon-button overflow (consolidated into a "More actions" menu) and `storage/app/imports` missing from `entrypoint.sh`'s ownership loop (PR #186)
- **#163** workspace export added to the sidebar's More-actions menu (PR #188)
- **#167** broken-link/orphan report added (`LinkReportViewer.vue`, PR #190)
- **#165** workspace publish added; also fixed `storage/app/public` permissions and a missing `index.html` on published sites (PR #192)
- **#159** notifications bell/dropdown added to the sidebar header (PR #194)
- **#161** collections table view added (`CollectionsTableView.vue`, sortable/filterable over `note_properties`); also fixed a property filter that only compared `value_string` and a frontend sort bug (PR #196)
- **#197** collections board/calendar views added (`CollectionsBoardView.vue`, `CollectionsCalendarView.vue`); extracted `services/collectionUtils.ts`; also fixed Symfony YAML resolving bare unquoted ISO dates to a Unix timestamp `int` instead of a string, which silently misclassified unquoted date properties as `NUMERIC` (PR #199)

## v1 (post-v0) — Milestones A–D, Spec Debt & Foundation Epics

Sequenced from `docs/20260727-jotter-roadmap-ai-agent.md` within `docs/jotter-initial-spec-and-build-plan.md` §14. All items below are delivered both backend and UI (see the 2026-07-29 UI audit above for the reconciliation of that distinction).

- **Milestone A** — version history with restore/dedup/pruning (#51); filtered search by title/tags/modified-date via `SearchCriteria` (#52); hardened Markdown/JSON import (zip-slip/symlink/allowlist guards, bounded job, round-trip backup, collision policy) (#53, #76, #77, #78)
- **Milestone B** — daily notes and templates (#56); broken-link report (#55); typed note properties with front-matter write-through (#54, #79, #80, #81); block registry, callouts, toggles, tables, dividers, slash-command menu (#57, #86, #87, #88); MCP server with machine-token auth and read-only tools (#58, #89, #90, #91)
- **Milestone C** — GrandpaSSOn identity adapter (#59); workspace administration UI (workspace/membership/user CRUD) (#60, #82, #83, #84); comments and `@mention` parsing (#61); notification/event bus feeding `audit_log` and `notifications` (#62)
- **Spec Debt & Foundation Epics** — audit log hardening (standardized vocabulary, redaction, append-only enforcement, retention) (#64, #70, #71, #72); note identity (rename/move endpoint, case-insensitive wikilink resolution) (#65, #73, #74, #75); visual identity design system adoption (#96, #97–#110 — see `docs/visual-identity.md`)
- **Milestone D** — metadata table view, board/calendar views, relations via wikilinks and typed front-matter (#63)
- **v2** — document parsing/web crawler/RAG delegated to TaskConnect via `JobDispatcher` contract (#67)

## v0 — spec-complete delivery

- Full-text search, nested vault folders, tags + front-matter projection, backlinks, attachments (spec §7)
- Command palette, note graph view, tag cloud, task lists, code-copy (post-v0 UI)
- WebDAV sync endpoint (hand-rolled `app/Http/Controllers/WebDavController.php` — `sabre/dav` is **not** a dependency, despite "SabreDAV" appearing in an earlier commit message and status note), workspace ZIP export, static-site publishing, `llms.txt` (AI-KB Layer 1), audit-log query, server-side CommonMark rendering + sanitization, `JobDispatcher` seam

## Unreleased

### Added

- Laravel 12 and Vue 3/Vite scaffold
- Workspace membership role enforcement (#347): `viewer` memberships are read-only across API mutation routes and WebDAV writes; GrandpaSSOn service tokens require the `kb:write` scope and workspace audience.
- Generic, opt-in OIDC SSO (#348): discovery-backed authorization-code + PKCE S256 login, state/nonce validation, stable `iss|sub` identities, and just-in-time non-admin users without implicit memberships. Local and GrandpaSSOn providers remain unchanged.

### Removed

- Unused `welcome.blade.php` default Laravel scaffold view and unused `tailwindcss` devDependencies (#105).

- Docker-only local, test, E2E, and release workflows
- MySQL 8 development service
- Local administrator bootstrap command
- Shared-hosting release artifact and secret inspection
- CI and project documentation
- Multi-workspace tenant, workspace, note-index, link, tag, attachment, identity, membership, and audit data model
- Idempotent default tenant/workspace seeding with a configured on-disk vault path
- Rebuildable note search projection while Markdown files remain canonical
- Path-safe workspace vault storage service for Markdown read/write
- YAML front-matter parsing into the notes projection with incremental tag updates
- Bounded `vault:reindex` Artisan reconcile command for out-of-band disk edits
- Production Composer dependency on `symfony/yaml` for front-matter handling
- Workspace-scoped notes CRUD API backed by path-safe vault reads/writes/deletes
- Fail-closed notes authorization seam pending the PR7 identity provider
- 404 handling for out-of-band deleted Markdown files without false traversal audit entries
