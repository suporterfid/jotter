# Jotter — Backlog

Deferred work only. Sequenced from `docs/20260727-jotter-roadmap-ai-agent.md` (product roadmap) within the constraints of `docs/jotter-initial-spec-and-build-plan.md` §14. Where the two disagree, the spec's §8 security constraints, §4 shared-hosting constraints, and §1 Markdown-on-disk invariant win, and the item sits in **Needs a decision** below until resolved.

Roadmap priorities 1–5 (search, nested folders, tags, backlinks, attachments) are **already delivered** — see spec §14.3. The roadmap's gap analysis lists them as missing because its baseline describes a different product; do not re-plan them.

This file previously also carried the shipped-item changelog, decision records, security-audit log, UI-audit log, and design-system tracker — six roles in one file, a structural cause of the reconciliation failures recorded in `docs/20260729-jotter-audit.md` (e.g. #141: this file simultaneously listing C1–C6 as resolved and as open blockers). Split per #208:

- **Shipped work** (all Milestones A–D, Spec Debt epics, v0/v1/v2 delivery, and the 2026-07-29 UI-audit follow-through) → `CHANGELOG.md`
- **Decision records** (C1–C6, the typed-property model decision, and future decisions) → `docs/decisions.md`
- **Security/correctness audit findings** → `docs/security-audit-2026.md`
- **Visual-identity design-system tracking** (#96–#110) → `docs/visual-identity.md`

As of 2026-08-20, every previously-tracked Milestone and Confluence-parity issue (#347–#360) is delivered or resolved. #51 (version history) and its comparison follow-up #388 are delivered and verified; #355 shipped in PR #375, #356 shipped in PR #377, #357 shipped in PR #380, #358 shipped in PR #382, and #359 shipped in PR #384; #360 was resolved as a documentation decision.

---

## Needs a decision (spec §14.5)

All roadmap/spec decisions are resolved — see `docs/decisions.md`. New decision work must add a dated decision record before implementation is planned.

- ~~**Cloud-drive vault stores over OAuth.**~~ **Decided 2026-12-17** (`docs/decisions.md`, "Cloud-drive vault stores over OAuth", #523). Moved to the implementation queue: see *Cloud-drive vaults over OAuth* below.
- ~~**Pluggable per-workspace vault stores.**~~ **Decided 2026-11-13** (`docs/decisions.md`, "Pluggable vault stores", #434). Moved to the implementation queue: see *Pluggable vault stores epic* below.

## Current implementation queue

The roadmap's historical Phase 1 gaps are already delivered in this repository: search filters (#52), Markdown/JSON import and round-trip backup (#77/#78), templates/daily notes (#56), and version history with restore (#51). Do not create duplicate issues from the roadmap's stale gap summary; select the next new feature from a refreshed issue or audit.

## Agent search and knowledge quality (audit 2026-12-28)

Comparison with the open-source `rahilp/second-brain-cloudflare`. Items 1 to 4 were chosen by the owner (2026-12-28 and 2026-12-29); the others are proposals, in order, not yet approved:

1. **Reliable MCP search.** Short terms, passage snippets, `updated_at`, `limit`, folder and paging. Implemented, see `CHANGELOG.md` and `docs/decisions.md`.
2. **Small protections.** Implemented, see `CHANGELOG.md` and `docs/decisions.md`. Limit failed MCP authentications per IP (each one writes an audit row today); keep root `AGENTS.md` and `README.md`, which act as instructions in adopted brains, out of token write paths.
3. **Search quality set.** Implemented (`tests/Fixtures/search-eval`): 21 of 30 questions find the note first, 26 in the first five; the 4 misses use other words than the note and are the target of item 4. A fixed set of about 30 Portuguese questions with the expected note, run in `jt ci`, to measure search changes.
4. **Hybrid search.** Implemented (`semantic_search`): 24 first and 29 in the first five of the 30 questions. Needs semantic search turned on (off by default). Possible next step: the same ranking in `search_notes` and `search`. Full text and meaning in one ranking, vectors read in batches (20,000 chunks hold about 86 MB; notes past the cap are left out silently).
5. Validity in front matter (`status`, `substituida_por`, `revisar_em`), shown and ranked down in search.
6. Read-only `note_history` over MCP.
7. Claude Code session-start hook calling `get_brain_context`.

## TTAI theme preset follow-ups (2026-12-16, closed 2026-12-17)

The `ttai` preset (decision "Optional brand theme presets") covers the SPA's tokens, type and shape. Not yet covered, in suggested order:

1. ~~**Other surfaces.**~~ **Delivered 2026-12-16** (see CHANGELOG): published pages and shared notes, OAuth pages, e-mails, the offline page and the PWA manifest follow the preset. PDF export stays black on white (print output). Published pages keep Inter; using Open Sans there would need a new decision.
2. ~~**TTAI layout patterns**~~ **Delivered 2026-12-16** (see CHANGELOG): `--color-nav-active-*` tokens for the active sidebar item, `components/ds/` `StatusBadge`, `StatCard` and `PageBreadcrumbs`, and `PageLayout` breadcrumbs, description and actions. Adopted in Storage and analytics; other badges and summary numbers can move to them when those screens are touched. `FilterToolbar`, `ActionMenu` and `ExpandableAlert` are not reproduced.
3. ~~**An accent token**~~ **Closed 2026-12-16, not needed.** No surface needs one: the TTAI dashboard defines the amber (`--color-accent: #c47a00`) and maps it into Tailwind, but no component applies it; its highlights (`<mark>`, warning chips, the warning rail status) use the warning palette, which Jotter already has (`--color-warning-*`). Jotter has no highlight surface either (search snippets carry no `<mark>`). Reopen only for a concrete surface; the amber reaches 3.43:1 on white, so it could be a fill or highlight, never text.
4. ~~**Live check** by the owner~~ **Done 2026-12-17**: the owner compared an instance with `JOTTER_BRAND_THEME=ttai` and the TTAI dashboard side by side and approved it. All four follow-ups are closed; new TTAI work starts a new item.

## Agentic guardrails (audit 2026-12-20)

Selective adoption of `agentic-dev-guardrails` v1.3.0 (`docs/decisions.md`, "Adopt agentic-dev-guardrails selectively"), in order:

1. ~~**PR A**~~ **Merged 2026-12-20 (#550)** — PR levels and `jt ci` evidence line in the PR template; `tokens` step in `jt ci`; palette-token check fixed.
2. ~~**PR B**~~ **Merged 2026-12-20 (#551)** — `.claude/settings.json` (deny `.env*` and keys, ask before push and installs) and `docs/security/ai-tooling.md`.
3. ~~**PR C**~~ **Delivered 2026-12-20** (`STATUS.md` §0; due dates still to be set by the owner) — a short index at the top of `STATUS.md`; a date or "dropped" on every open owner action.
4. **Needs a decision** — Pint in `jt ci` (213 of 654 PHP files fail today: reformat once, or check changed files only); gitleaks in `jt ci`; `@axe-core/playwright` in e2e.
5. **`jt ci:docker`** — delivered 2026-12-20 (Docker-in-Docker runner). Proxy support done the same day: `JOTTER_EXTRA_CA` / `compose.ca.yaml` for the app, node and release images, and `JT_CI_REGISTRY_MIRROR` for Docker Hub 429.
6. **Owner, GitHub settings** — ruleset "Protection" on `main` (PRs #546 and #548 merged with no review), Dependabot alerts and security updates, non-provider secret patterns.

## MCP integration guide alignment (audit 2026-12-16)

Audit of `/api/mcp` and the embedded OAuth server against the MCP field guide (Claude, ChatGPT, Gemini Enterprise, Meta Muse). Implemented in one PR: #496 hand-back page + CSP `form-action`; #497 default allowlist (claude.com, ChatGPT; Muse opt-in); #498 refused-registration log; #499 `oauth:client` manual clients and HTTP Basic for Gemini Enterprise; #500 `no-store` on discovery and MCP, `.htaccess`/release ZIP guards, tool-docs contract test; #501 write unticked by default and vendor notice. Not adopted from the guide: public-clients-only (confidential DCR clients stay), `/.well-known/openid-configuration` alias (it would collide with the OIDC SSO meaning). **Next (owner):** `jt ci`; live checks with ChatGPT, Gemini Enterprise (org policy may block custom MCP connectors) and Muse.

## Several brains epic (#469, opened 2026-12-15)

One instance serving several existing brain repositories (one workspace per GitHub repository), read and written over MCP by web AIs, CLI agents and Hermes instances. Owner decisions D-10 (`jotter-brain` stays out) and D-11 (adopt the others; agents write only through MCP). Slices: #470 `read_note` text in `structuredContent`; #471 commits name the writer; #472 instructions from `AGENTS.md` and `write_access`; #473 secret check on every write (class 2, `config/*`); #474 adopt repositories (UI + bulk) and the setup return without state; #475 Storage tab polish; #476 this guide (`docs/mcp-clients.md` §4a); #492 visible Administration entry for admins (#475 item 5). Deployed 2026-12-16 (`0.0.0-2c066d2`, #470–#476). **Next (owner):** adopt the remaining brains from the UI, issue one token per agent.

## Cloud-drive vaults over OAuth (#520, planned 2026-12-17)

Plan: `docs/20261217-jotter-oauth-cloud-drive-vaults-plan.md`. Extends the "Pluggable vault stores" decision with OAuth-connected drivers. One PR per phase, each merged before the next.

1. **#521 — common OAuth base + Dropbox** (≈ 12–17 days): #523 decision record (O1–O9) → #524 spike D-V1–D-V8 (parallel) → ~~#525 OAuth base~~ **implemented 2026-12-17** (provider app registrations, connect/callback with `state` + PKCE, token refresh with a lock, `reauth_required`, generic webhook; Storage page buttons move to #526) → ~~#526 connect~~ **implemented 2026-12-18** (Dropbox provider, Storage page buttons, provider app panel) → ~~#527 `DropboxVaultStore`~~ **implemented 2026-12-18** (synchronous writes with `rev`, listing from the index) → ~~#528 webhook + cursor + mass-deletion guard~~ **implemented 2026-12-18** → ~~#529 `vault:move` and lifecycle~~ **implemented 2026-12-18** (batched `finish_batch` uploads wait for D-V4) → ~~#530 launch~~ **prepared 2026-12-18** (guide with the production-status checklist, beta list `JOTTER_DROPBOX_BETA_TENANTS`, privacy text); owner: Dropbox app, beta with 1–2 organizations, production request.
2. **#522 — OneDrive / SharePoint** (on hold until Dropbox is in beta; #531–#533): App folder scope, `If-Match`, delta query, daily subscription renewal.
3. **#534 — Google Drive as a live vault with the `drive.file` scope** (on hold, after OneDrive; owner decision 2026-12-17): files created outside Jotter are invisible to that scope, so a **Bring files from Drive** button (Google Picker) imports them; the full `drive` scope stays refused (restricted-scope security assessment). Plan §7.

Decision #523 recorded 2026-12-17 (O1–O9); #525 implemented 2026-12-17; #526–#529 implemented 2026-12-18; #530 prepared 2026-12-18. **Code side done. Owner:** register the Dropbox app and run the spike #524 (D-V1–D-V8), beta for 1–2 organizations with `JOTTER_DROPBOX_BETA_TENANTS`, legal review of the Dropbox text, production request before 50 linked accounts. Then OneDrive #522 when the owner releases it.

## Pluggable vault stores epic (#429, planned 2026-11-13)

Plans: `docs/20261113-jotter-pluggable-vault-stores-plan.md` (D1–D10, PRs A–H), `docs/20261113-jotter-github-vault-implementation-plan.md` (GitHub phases 0–8, G1–G5, checks V1–V6) and `docs/20261113-jotter-tenant-vault-channels-research.md` (providers and costs). Order follows the owner's decision G4 (GitHub before S3). Each PR merged and green (`jt ci`) before the next. #434–#437 implemented 2026-11-13 in one PR (common base, epic #430); #438–#445 implemented 2026-11-13 in one PR (GitHub, epic #431); #446–#448 implemented 2026-11-13 in one PR (S3, epic #432). **Next:** the owner's live checks for GitHub and for S3 (below).

1. ~~**Common base — epic #430.**~~ **Implemented 2026-11-13** (see CHANGELOG).
   1. ~~#434 — PR A: dated decision in `docs/decisions.md` (D1–D10, G1–G5), amending spec §1/§2 and `docs/architecture.md`.~~
   2. ~~#435 — PR B: `VaultStore` interface + `LocalVaultStore`, refactor, contract test suite, no behaviour change.~~ Instance backup/restore, `tenant:delete` and provisioning still read the local folder directly: remote-store handling for them is #444.
   3. ~~#436 — PR C: `vault_stores` (admin API + Storage tab, encrypted credentials, SSRF guard, audit, doctor, `JOTTER_VAULT_DRIVERS`).~~ The `s3` and `github` drivers followed with #432 and #431.
   4. ~~#437 — PR E: `vault:move` engine (preflight, batched copy, SHA-256 verification, swap, HTTP 423, rollback, 7-day retention).~~
2. ~~**GitHub vault — epic #431.**~~ **Implemented 2026-11-13** (see CHANGELOG). Code namespace is `App\Domain\Vault\Store\GitHub` (the plan said `Stores/GitHub`; it follows the common base).
   - 2026-11-16: the GitHub App is registered from Administration → Storage (manifest flow, G1), kept encrypted in the database; `.env` remains an override. Before this, the callback only printed the four `.env` values.
   1. ~~#438 — Phase 2: validation spike.~~ Answered from docs and the test simulator in `docs/20261113-jotter-github-vault-spike.md`, with `scripts/github-vault-spike.sh`.
   2. ~~#439 — Phase 3 (PR F1): GitHub App + fine-grained PAT, install flow, read-only probe.~~
   3. ~~#440 — Phase 4 (PR F2): read driver, blob cache, `vault:pull`, `push` webhook.~~
   4. ~~#441 — Phase 5 (PR G1): write-behind journal, `vault:flush`, write budget, sync badge.~~
   5. ~~#442 — Phase 6 (PR G2): conflicts and external changes (D8).~~
   6. ~~#443 — Phase 7 (PR G3): `vault:move` local ↔ GitHub.~~
   7. ~~#444 — Lifecycle and LGPD with a remote vault.~~
   8. ~~#445 — Phase 8 (PR H, GitHub part): docs, privacy policy draft, gradual rollout.~~
   9. **Owner action (P1, before opening GitHub to everyone):**
      - run `jt ci` and `jt release` / `release:verify` on the PR (Docker was not available where it was built);
      - ~~with a real App and a test repository, run the live checks V1–V8 of the spike doc, including G5: an external push visible in ≤ 10 s with the webhook;~~ **Done 2026-11-17** (spike doc §4): V2–V7 confirmed, G5 met (external push visible in 3.5–4.5 s), V8 found a bug fixed in #456; V1 partial: repeat with a second installation before many tenants share one App;
      - then turn it on for one or two tenants with `JOTTER_GITHUB_BETA_TENANTS`.
   10. Follow-ups (P3): an opt-in `Co-authored-by` trailer from the user profile (G2; off is the safe default); a commit-count estimate in the move preflight (moves only get delayed by the budget, never fail).
3. ~~**S3-compatible vault — epic #432.**~~ **Implemented 2026-11-13** (see CHANGELOG). Code namespace is `App\Domain\Vault\Store\S3`.
   1. ~~#446 — PR D: S3 driver (`async-aws/s3`) + MinIO in `compose.ci.yaml`.~~ There is no "move folder" feature in the app, so the plan's "folder move over N objects becomes a cron job" has nothing to apply to: the store moves one object at a time.
   2. ~~#447 — S3 in `vault:move`, backup rule by bucket versioning, LGPD in the bucket.~~
   3. ~~#448 — PR H (S3 part): guides and operations docs.~~ Validated against an in-memory S3 API and a local S3 server (moto); real providers still pending (below).
   4. **Owner action (P1, before offering S3 to tenants):**
      - run `jt ci` (it now starts MinIO and runs `S3VaultStoreMinioContractTest` against it) and `jt release` / `release:verify`, and note the release ZIP size (≈ +6.6 MB measured with `zip -r`);
      - ~~run `jt ci` with MinIO~~ **Done 2026-11-28** (`main` 0f6d810, MinIO contract green);
      - ~~run `S3VaultStoreMinioContractTest` against real AWS S3~~ **Done 2026-11-28**: 21/21 against a throwaway `us-east-1` bucket (versioning on, IAM user scoped to the bucket; bucket, user and key deleted afterwards). `jt test` now forwards `JOTTER_TEST_S3_*` to the container, which it did not before;
      - run the same contract against Cloudflare R2, then update the *Provedores testados* table in `docs/guia-conectar-s3.md`;
      - GCS stays unsupported until the same run passes against it with HMAC keys.
   5. Follow-ups (P3): a storage-screen hint for the bucket's versioning and lifecycle (the API already returns `settings.bucket_state`); a shorter reindex interval for S3 workspaces if the hourly `vault:reindex --all` is too slow for edits made directly in the bucket (an S3 event notification is the push equivalent of the GitHub webhook).
4. **Later — #433 (on hold).** GitLab/Forgejo, monorepo, Git LFS, native GCS, mirror replica, 3-way merge, and the research ideas (backup destination, Drive export, SFTP, "Cofre BR", KMS crypto-shredding, Object Lock, attachment offload). Each needs its own decision record first.
5. ~~**Remove a GitHub-backed workspace without emptying its repository (P1, found 2026-12-28).**~~ **Delivered 2026-12-28** (see CHANGELOG, `docs/decisions.md`): `workspace:delete [--with-store]` keeps the store's files, and `vault:finalize-moves` no longer empties a GitHub source. Follow-ups: ~~an admin UI for it; **Archive**, which only wrote an audit row~~ **delivered 2026-12-29** (Administration › Workspaces › Delete replaces Archive). ~~Whether S3 and Dropbox move sources should also be kept~~ **decided 2026-12-29: no** (`docs/decisions.md`, addendum). The group is closed.

## Modals to pages (audit 2026-12-15)

Plan: `docs/20261215-jotter-modals-to-pages.md` (audit of the 10 modals, verified against `f851d60` in its §11). Seven modals become routed pages (Settings, Administration, note history, workspace import); three stay as dialogs on a shared `BaseDialog`. PR 0 fixes defects that exist today and needs no decision. PR 1 onwards adopts `vue-router` and widens the SPA routes in `routes/web.php`, which the owner approved on 2026-12-15 (M1–M3, `docs/decisions.md` "Routed pages…"). Epic #478. Each PR merged and green (`jt ci`) before the next.

0. **#479 — PR 0 — fix what is broken today.** *Merged 2026-12-16 (PR #493).* Sidebar footer controls overflow the 280 px sidebar and are not clickable with a mouse on desktop; replace them with a user menu. The editor drops edits made in the last second when it unmounts or switches note; flush them in `onBeforeUnmount` and in the note watch, except when the remount means "discard" (conflict reload, restore, delete — plan §11 R1–R4).
1. **#480 — PR 1 — router and page layout.** *Merged 2026-12-16 (PR #495).* `router/index.ts` (route `/` plus a fallback to it that keeps the query), `PageLayout.vue`, closed list of SPA prefixes in `web.php` with a PHPUnit test, workspace views kept mounted behind `v-show` with the pane drawers hidden, sidebar and palette actions return to `/` first, `router.replace` instead of `replaceState(null, …)`, a router in every Vitest mount (`testing/router.ts`). No page ships yet, so nothing changes for people. Moved to the PRs that ship the target page: the redirect from `?notification-preferences=1` (PR 2) and from `?storage=github…` (PR 3).
2. **#481 — PR 2 — Settings pages** (profile, security, connected apps, notifications), plus the client redirect from `/?notification-preferences=1[&unsubscribe=…]` to `/settings/notifications`. Also fixes the unstyled notification preferences panel. *Merged 2026-12-17 (PR #512).* Pages in `frontend/src/pages/settings/` with a shared scoped `settings.css`; App provides the signed-in person through `composables/session.ts`; `composables/useLeaveGuard.ts` (router guard + `beforeunload`) is ready for PR 3's freshly issued MCP token. The four modal components were converted, not kept. `TwoFactorPanel` and `MyDataPanel` keep their own compact styles; restyling them is not in this PR.
3. **#482 — PR 3 — Administration pages** (one page per tab; replaces `window.prompt()` for password reset), plus the client redirect from `/?storage=github…` and `/?storage=github-app…` to `/admin/storage`. *Merged 2026-12-17 (PR #513).* `AdminPanel.vue` split into `frontend/src/pages/admin/` (one component per section, `adminContext.ts` for the storage config and pending count), shared scoped CSS moved to `pages/page-forms.css` (also used by Settings), responsive `.data-table` (table ≥ 769 px, cards below), `PageSection.badge` in `PageLayout`. `VaultStoresPanel`, `GitHubAppPanel` and `McpClientSnippets` stay components; the remaining `confirm()` calls are PR 5's.
4. **#483 — PR 4 — note history and workspace import pages.** *Merged 2026-12-17 (PR #514).* `/workspaces/:id/notes/:id/history` (`pages/history/HistoryPage.vue`) and `/workspaces/:id/import` (`pages/import/ImportPage.vue`); `HistoryPanel.vue` and the sidebar import modal are gone. App provides `composables/workspaceBridge.ts`: the page waits for saves the editor flushed on its way there, and a restore reloads the editor through `editorReloadNonce` only after the restored note is loaded, with pending edits discarded (plan §11 R2). The restore confirmation is still `confirm()`, for PR 5.
5. **#484 — PR 5 — remaining dialogs and cleanup** (`BaseDialog`, `ConfirmDialog` for the 17 `confirm()` calls, remove duplicated `.modal-*` CSS). *Merged 2026-12-17 (PR #515). Epic #478 closed.* `components/BaseDialog.vue` (native `<dialog>` + `showModal()`), `composables/confirm.ts` (`confirmAction()`, answered by `ConfirmDialog.vue` mounted once in App; `testing/confirm.ts` `mockConfirm()` for specs). All 18 `confirm()` calls and the leave guard use it; only the browser's own `beforeunload` prompt stays native. New note is `NewNoteDialog.vue`, `CoverImageModal.vue` became `CoverImageDialog.vue` and shows upload errors, the palette is a labelled `role="dialog"` combobox/listbox without the 375 px overflow. `LoginModal` keeps its name.

## Brain multi-agent epic (spec 2026-11-03)

Spec: `docs/superpowers/specs/2026-11-03-jotter-brain-multiagent-design.md`. Plan: `docs/superpowers/plans/2026-11-03-jotter-brain-multiagent.md` (verifies the spec against `d53653a` and adds 13 corrections, G1–G13). Reopens the "write tools deferred" stance of `docs/mcp.md`; per this file's rule, PR 1 records the dated decision (D1–D8) in `docs/decisions.md` before any code. Sequence (each PR merged and green before the next):

1. ~~**Scoped credentials (R2, P1, security).**~~ **Delivered** (2026-11-03, see CHANGELOG). `CredentialContext`, `ResolveMachineToken` + `CredentialScopedIdentityProvider` decorator (MCP works under `oidc`/`grandpasson`), `EnforceCredentialAudience` (`mcp:*`/`api:*`, never `/api/admin|auth|user/*`), workspace allowlist (mandatory for admin-owned tokens), CLI + admin UI. **BREAKING:** existing tokens become `mcp:read` only.
2. ~~**MCP protocol polish (R4, P1).**~~ **Delivered** (2026-11-03, see CHANGELOG). `WWW-Authenticate`, `2025-11-25`, `MCP-Protocol-Version`/`Origin` checks, tool `annotations`, scope-filtered `tools/list`, dynamic `instructions`, per-token rate limits (429 + `Retry-After`).
3. ~~**Scoped write tools (R3, P1).**~~ **Delivered** (2026-11-03, see CHANGELOG). `create_note`, `append_to_note`, `update_note` confined by `write_paths` (own `**` glob matcher), per-note lock, disk-hash optimistic concurrency, `mcp.note_written` audit; REST `base_sha256` → 409 with SPA conflict dialog.
4. ~~**Brain tools + vault pack (R5 + R6, P2).**~~ **Delivered** (2026-11-04, see CHANGELOG). Not done: `tenant:provision --pack=brain` (optional in the plan); run `brain:init` after provisioning instead. `get_brain_context` (≤ 24 KB), `list_recent_changes`, `get_outgoing_links`, OpenAI-format `search`/`fetch`, idempotent `brain:init`, `templates:pack --pack=brain`.
5. ~~**Embedded OAuth 2.1 server (R1, P1, off by default).**~~ **Delivered** (2026-11-04, see CHANGELOG). The Administration → Connected apps tab and the consent return after a GrandpaSSOn sign-in are delivered too (2026-11-04), with a fix for OAuth tokens of GrandpaSSOn users. A Playwright E2E of the consent screen is delivered too (2026-11-06, `frontend/e2e/oauth-consent.spec.ts`). Remaining: a live check against Claude web and ChatGPT (PR 6 checklist). RFC 9728/8414 metadata, DCR, PKCE S256 authorize + consent, rotating refresh with reuse revocation, revoke, Connected apps, `oauth:prune`.
6. ~~**Client docs + doctor.**~~ **Delivered** (2026-11-04, see CHANGELOG); the live smoke test against the real deployment is the operator checklist in the PR 6 description. Five-client setup in `docs/mcp-clients.md`, snippets for Codex/Hermes, `jotter:doctor` OAuth checks, manual smoke test against the real deployment.

~~Follow-ups filed as issues~~ **Delivered 2026-11-06** (see CHANGELOG): WebDAV `ETag`/`If-Match`, so Obsidian writes get the same conflict protection ([#410](https://github.com/suporterfid/jotter/issues/410)); Client ID Metadata Documents in the OAuth server ([#411](https://github.com/suporterfid/jotter/issues/411)); opt-in semantic search over a rebuildable embeddings projection ([#412](https://github.com/suporterfid/jotter/issues/412), decision in `docs/decisions.md`); and manual MCP tokens for GrandpaSSOn users ([#414](https://github.com/suporterfid/jotter/issues/414)). Still open: check whether Remotely Save sends `If-Match`, and a live run of semantic search against a real provider.

## First deploy on shared hosting (2026-11-16)

- ~~**A new installation had no organization.**~~ **Delivered 2026-11-16:** `jotter:install` creates the first organization, workspace and administrator, prints the cron line for the right PHP binary, and the doctor fails until it has run. Found on the first Hostinger deploy, where the admin panel was unusable without an organization and a `cd … && php artisan …` cron entry never ran.
- ~~**Administration → Storage gave no feedback.**~~ **Delivered 2026-11-17:** Test connection shows its result on the store card, saving confirms and highlights the new store, every field has a label, and the panel's controls are styled. Found when "Test connection" on a working GitHub store appeared to do nothing.

## Triage #390 (2026-08-31) — delivered 2026-11-08

- ~~Self sign-up~~ **Delivered:** opt-in sign-up with administrator approval (`JOTTER_SIGNUP_ENABLED`).
- ~~Storage quota~~ **Delivered:** per-workspace quota, default 1 GiB, warning at 80%, 507 on growth.
- ~~Backup~~ **Delivered:** `jotter:backup` / `jotter:restore` and the runbook in `docs/deployment.md`.
- **Terms and privacy:** drafts in `docs/legal/` waiting for the owner's review; publishing them is configuration (`JOTTER_BRAND_TERMS_URL` / `JOTTER_BRAND_PRIVACY_URL`).
- ~~Licence strategy~~ **Decided:** stays MIT (`docs/decisions.md`).
- ~~Queue worker~~ **Documented:** concurrency and large imports in `docs/deployment.md`.
- ~~**Follow-up (LGPD, P2):** no way to correct one's name or delete an account.~~ **Delivered 2026-11-09:** Administration → Users → Delete (and `user:delete`) removes the account, memberships, tokens, grants, ACL entries and identities, and anonymises comments, revisions and audit entries; "Edit profile" lets people correct their name (local sign-in).

## LGPD compliance on shared hosting (2026-11-09)

Gaps found in a code review against the LGPD, the Marco Civil da Internet and the ANPD resolutions. Not legal advice: the texts in `docs/legal/` still need a lawyer. Four blocks, in this order:

1. ~~**Block 1 — low effort, high legal risk (P1).**~~ **Delivered 2026-11-09** (see CHANGELOG):
   - ~~Access records for 6 months (Marco Civil art. 15).~~ `audit:prune` keeps access records (sign-in, sign-out, OAuth tokens, MCP connections, with IP) for `JOTTER_ACCESS_LOG_RETENTION_DAYS` and everything else for `JOTTER_AUDIT_RETENTION_DAYS`. The default keeps self-hosting unchanged (both 90 days); a hosted operator sets 184. `jotter:doctor` warns when published Terms/Privacy texts meet a shorter window.
   - ~~Versioned acceptance of the Terms/Privacy texts.~~ `users.terms_version` + `JOTTER_TERMS_VERSION`; a banner asks again when the version changes (`POST /api/auth/terms/accept`, audited as `user.terms_accepted`).
   - ~~Secure production defaults.~~ `jotter:doctor` warns about `SESSION_SECURE_COOKIE`, `SESSION_ENCRYPT`, `SESSION_HTTP_ONLY` and a `single` log channel that never rotates; `.env.example` turns session encryption on and documents `LOG_STACK=daily`.
2. **Block 2 — documents and contracts (P1, operator work, no code).** Publish the reviewed Terms/Privacy drafts; sign a data processing agreement (contrato de operador, LGPD art. 39) with the hosting and SMTP providers; prefer a datacenter in Brazil or record the international-transfer safeguard (Resolução CD/ANPD nº 19/2024); keep a simplified record of processing (art. 37; small-agent regime, Resolução CD/ANPD nº 2/2022); write the incident response plan (notify ANPD and holders within 3 working days, keep the incident register for 5 years, Resolução CD/ANPD nº 15/2024); name the encarregado or a contact channel.
3. ~~**Block 3 — data subject self-service (P2).**~~ **Delivered 2026-11-10** (see CHANGELOG):
   - ~~"My data".~~ Your profile → Your data: `GET /api/user/data-export` (JSON download of everything kept about the person, no secrets and no note bodies; 5 per hour) and `POST`/`DELETE /api/user/deletion-request` (administrators e-mailed; Administration → Users lists the requests; `jotter:doctor` warns after 15 days). The deletion itself stays with an administrator (`user:delete`).
   - ~~`tenant:delete {slug}`.~~ Replaces the `tinker` runbook: `--dry-run`, `--export-to`, deletes accounts that belong only to the tenant, keeps access records detached for the Marco Civil window, removes vault folders only inside `VAULT_BASE_PATH`, audited as `tenant.deleted`.
4. **Block 4 — stronger security (P2).** Split into three PRs:
   - ~~**4a. Encrypted instance backups.**~~ **Delivered 2026-11-10** (see CHANGELOG): `JOTTER_BACKUP_KEY` (from `jotter:backup-key`) encrypts every `jotter:backup` archive as a whole (libsodium secretstream, `*.zip.enc`), `jotter:restore` decrypts it, rotation through `JOTTER_BACKUP_PREVIOUS_KEYS`, and the `backup_encryption` doctor check.
   - ~~**4b. TOTP two-step verification.**~~ **Delivered 2026-11-10** (see CHANGELOG): pure-PHP RFC 6238, encrypted secret and hashed recovery codes, a second sign-in step with replay protection and attempt limits, `JOTTER_2FA_REQUIRED_FOR_ADMINS`, `user:two-factor-reset`, and the `admin_two_factor` doctor check. Not covered: a Playwright end-to-end of the whole flow (component and API tests cover it).
   - ~~**4c. Erasure from backups.**~~ **Decided and delivered 2026-11-12** (see `docs/decisions.md` and CHANGELOG): an erasure log of deleted tenants and accounts, copied into every backup and replayed by `jotter:restore`, so a restore never brings deleted data back. Crypto-shredding, revision encryption and vault encryption stay out, with revisit conditions in the decision. **Operator duty:** rotate off-server backup copies within 30 days.
   - ~~Follow-up of 4a: `tenant:export` archives handed to customers are still plain ZIPs.~~ *Delivered 2026-12-18:* `tenant:export --encrypt` AES-256 encrypts every entry with a generated password printed once, or with `--password-env=NAME` (see `docs/hosted-operations.md`). Entry names stay readable (ZIP limitation). `tenant:delete --export-to` still writes a plain ZIP, because that copy stays with the operator.

~~Seen while doing block 3, not yet explained: one full `jt test` run failed `TenantProvisionCommandTest::test_provision_creates_everything_and_prints_the_password_once` with `JsonException: Syntax error`.~~ *Fixed 2026-12-28:* the likely cause is neither order nor timing. The random password sometimes holds `\<` or `\>`, which Symfony's console formatter rewrites, breaking the JSON with that same error and, in the text output, showing a wrong password. JSON and generated passwords are now written raw (`App\Console\Concerns\WritesRawLines`), with tests that fix the password.

Found while doing block 1, out of its scope: the sign-up form in `LoginModal.vue` joins the terms/privacy links with a `<template>` whose surrounding spaces Vue may collapse ("termos de usoe apolítica"); `TermsBanner.vue` uses explicit spaces instead. *Fixed 2026-12-17:* the `<template>` now renders its spaces explicitly (unit test).

## Dependency hygiene

- ~~**Production advisories (2026-11-10).**~~ **Fixed** (see CHANGELOG): `composer audit` and `npm audit --omit=dev` are clean.
- **Development-only advisories (P3).** Six moderate ones remain in `eslint` 10 (`@eslint/config-array` → `minimatch`) and in `@vue/test-utils` → `js-beautify` (`editorconfig`, `glob`, `minimatch`). None ships in the release ZIP. Re-run `./scripts/jt.sh npm audit` when `eslint` or `js-beautify` publish fixes.
- ~~**Routine (P3).** No automated dependency alerting since GitHub Actions was removed.~~ *Done 2026-12-17:* `jt ci` now runs `composer audit` and `npm audit --omit=dev` right after `composer install`, so a new advisory in a shipped package fails the run. Adding them found 50 Composer advisories published 2026-12 (Laravel 12.75, Symfony 7.4.2x, Guzzle, phpseclib, league/commonmark, masterminds/html5, Pint); all were fixed by patch/minor updates in the same PR (Laravel 12.77, Symfony 7.4.27, Guzzle 7.19.1, phpseclib 3.0.59). npm production deps were clean.
- ~~**`vue-i18n` 11 warns about HTML in a message** (`linkReportViewer.noBrokenLinks`).~~ *Fixed 2026-12-17:* the message has a `{wikilinks}` slot filled by `<i18n-t>` with a `<code>` element, so no HTML lives in the locale files.

- ~~**PHP security releases of 17 Dec 2026.**~~ *Done 2026-12-18:* Docker images pinned to PHP 8.2.37; doctor checks `php_security` and `database_charset`; `X-Powered-By` removed. Production already ran PHP 8.3.38. See CHANGELOG.
- ~~**PHP 8.2 end of life on 2026-12-31.**~~ *Decided 2026-12-18 (owner): PHP 8.5 on every environment.* Dev, `jt ci` and release images on `php:8.5.14-*`; production site and cron on PHP 8.5.
- ~~**Minimum PHP no longer tested.**~~ *Decided 2026-12-18 (owner): floor raised to `"php": "^8.5"`.* `composer.json`/`composer.lock` platform `^8.5`, doctor `php_version` fails below 8.5.0; hosts on 8.2–8.4 must move to 8.5 before upgrading.
- **Routine (P3).** Raise `InstanceDoctor::PATCHED_PHP_RELEASES` and the Docker pins on each PHP security release (php.net/ChangeLog-8.php); `composer audit` does not cover the PHP binary itself.

## End-to-end suite flakiness (seen 2026-11-10)

- ~~**`password-management.spec.ts:4` times out intermittently (P2).**~~ **Likely gone since PR 0 (#479, 2026-12-16):** the cause was the old sidebar footer overflowing under the main area, which the user menu replaced. On 2026-12-17 a production build at 1280×720 and 1024×600 with six open tabs (vertical tab strip shown) opened the user menu and Change password with Playwright's actionability checks. Close for good after a few full `jt e2e` runs pass.
- **`content-approval.spec.ts:4` is flaky** (the review state still reads "Draft" when first checked). *Fixed 2026-12-17:* the spec waited only for an editor title, so the review drawer could open on the previously open note, and `NoteReviewPanel` let an older request overwrite the newer note's review. The spec now waits for the new note's title, and the panel keeps only the latest request's answer (unit test).
- **`App.spec.ts` "opens Settings › Security for Change password (#481)" failed once on a loaded VPS (2026-12-17 `jt ci`, passed on the rerun).** *Fixed 2026-12-18:* every `vi.waitFor` on a lazily loaded page now uses `PAGE_LOAD_WAIT` (5 s, `src/testing/router.ts`) instead of the 1 s default, and Vitest's `testTimeout` is 15 s.
- **`oauth-consent.spec.ts` fails in the sandbox** (the redirect back to the loopback client is never captured). It also happens on `main`.

## Operations follow-ups (from the 2026-08-31 multi-instance release)

- ~~**Backups could miss a remote vault in silence (P2, audit of 2026-12-18).**~~ *Fixed 2026-12-28:* log and `jotter:doctor` warnings, `failed_vaults` in the manifest, and a correct `includes.remote_vaults`.
- **Doctor thresholds.** Disk-space (100 MiB critical / 1 GiB warning) and scheduler age (5 minutes) are constants on `InstanceDoctor`; make them configurable only if a host proves them wrong.

## Hosted-mode follow-ups (from `feat/brand-and-plan`, 2026-08-31)

- **Plan gate coverage.** The 402 gate covers `workspace.write` routes, WebDAV `PUT`/`MKCOL`/`DELETE`, and import, per the issue's scope. Group, ACL, review-workflow, watch, and notification-state writes are metadata and remain allowed for read-only tenants; extend the gate if operators need a stricter freeze.
- **Hosted-mode UX.** The SPA surfaces 402 responses through the existing error paths (message text from the API). A dedicated upgrade/contact call-to-action would need the operator's `JOTTER_BRAND_SUPPORT_URL` and is not built.
- ~~**Design-token guard debt.**~~ Fixed in `fix/design-token-guard`: `NoteReviewPanel.vue` and `NotificationPreferences.vue` now use `--color-status-danger` / `--color-border`; `scripts/check-design-tokens.sh` passes on `main`.

## Completed follow-up

- ~~**Revision comparison (#388).**~~ **Delivered.** Added the ACL-protected revision comparison endpoint for revision-to-revision and revision-to-current comparisons, a bounded in-memory line diff, workspace/note isolation and 401/403/404/422 coverage, plus HistoryPanel selectors and semantic diff rendering. The restore workflow remains independent.

## WYSIWYG editor epic (decision resolved 2026-08-05 — option (b))

`docs/20260805-jotter-wysiwyg-editor-epic-spec.md` resolves the #263 decision recorded above: Notion-feel is the goal, delivered as inline WYSIWYG over Markdown (Milkdown, preserving the on-disk invariant — see `docs/decisions.md` for full rationale). Sequenced as five issues, each gated on the previous one merged and green:

- ~~**WY.1 — Markdown ⇄ Milkdown round-trip fidelity harness, no UI change (#321, M, P2).**~~ **Shipped.** `frontend/src/services/__tests__/wysiwygRoundTrip.spec.ts`; 8 known gaps (front matter, wikilinks, embeds, callouts, list/table cosmetic normalization) documented as required WY.3 scope, not silently dropped.
- ~~**WY.2 — Additive "Live" WYSIWYG view mode alongside Edit/Split/Preview (#322, L, P2).**~~ **Shipped.** `NoteEditorWysiwyg.vue` + `frontMatterGuard.ts`; front matter now safely round-trips through this mode (WY.1's most severe known gap, closed).
- ~~**WY.3 — Native nodes for wikilinks/embeds/callouts/toggles/tables + slash menu on the WYSIWYG surface (#323, L, P2).**~~ **Shipped.** `wysiwygNodes/{wikilink,embed,callout,toggle}.ts`; all four moved from KNOWN_GAP_FIXTURES to LOSSLESS_FIXTURES. Known limit: multi-paragraph toggle bodies aren't parsed (single-line form only).
- ~~**WY.4 — Port comment-anchoring and history/restore off textarea coordinate hacks (#324, M, P3).**~~ **Shipped.** `getSelectionAnchorLine()` (exact ProseMirror position mapping); fixed a real restore-into-same-note-id bug affecting all view modes, not just Live.
- ~~**WY.5 — Make "Live" the default view mode; keep raw source as an opt-in fallback (#325, M, P3).**~~ **Shipped — epic complete, resolves #263.** `viewMode` defaults to `'live'`; decided to keep `Preview` (not retire it) rather than cross into the toggle-removal non-goal below.

- ~~**Opening a note in Live saved it reformatted.**~~ *Fixed 2026-12-26.* A note switch (`setMarkdown`) fired a change with Milkdown's serialization (`*` bullets, padded tables) and the autosave wrote it with no edit: on 2026-12-17 eight files of a GitHub-backed brain were rewritten this way. `NoteEditorWysiwyg` now compares with the serialization of the note as loaded and hands back the original text when they match; a GitHub store also skips a save whose bytes match the repository.
- ~~**A real edit in Live still rewrites the whole file's formatting (P3).**~~ *Fixed 2026-12-27.* Live re-serializes only the top-level blocks an edit touched and keeps the source of the others (`wysiwygSourceSplice.ts`), checked by parsing the result back; bullets are written as `-`. An edited block is still written in Milkdown's style (an edited table gets padded, a `*` list becomes `-`).

Fully removing the Edit/Split/Preview toggle (the audit's literal D.6b ask) is deliberately not committed scope in WY.1–WY.5 — see the spec doc §6.

## Obsidian UI-parity gaps

`docs/20260803-jotter-obsidian-ui-parity-audit.md` — findings from a UI
comparison against Obsidian, verified against `frontend/src/` post-#285.
Command palette, tag cloud/filter, collapsible sidebar, and the
right-hand drawer were already shipped and dropped from this list during
verification. All five remaining items shipped 2026-08-04 (G.4 scope A —
tab strip, single active pane — only; true split-screen, scope B, is
separate future work, blocked on pane-scoping G.1/G.5's DOM-id lookups):

- ~~No headings outline/TOC pane for the current note~~ (#286, shipped #292).
- ~~No hover preview for wikilinks~~ (#287, shipped #293).
- ~~No transclusion / `![[note]]` embeds~~ (#288, shipped #294).
- ~~No contextual/local graph per note~~ (#289, shipped #295).
- ~~No multi-pane / tabbed editing (scope A)~~ (#290, shipped #297).

## Trello board-parity gaps

`docs/20260804-jotter-trello-board-parity-audit.md` — findings from a
comparison of `CollectionsBoardView.vue` against Trello's board/card
feature set. All ten shipped:

- ~~**No drag-and-drop cards between board columns (#299, L, P1).**~~ **Shipped** (PR #310).
- ~~**No card creation from the board (#300, M, P2).**~~ **Shipped** (PR #311).
- ~~**Card face shows only title + path (#302, M–L, P2).**~~ **Shipped** — cover, due date, checklist, comments (PR #313).
- ~~**Tags/labels not surfaced or filterable on the board (#306, S–M, P2).**~~ **Shipped** (PR #312).
- ~~**No column configuration — reorder/rename/color/WIP limit/collapse (#301, L, P3).**~~ **Shipped** (PR #315).
- ~~**No multiple boards / saved views (#303, L, P3).**~~ **Shipped** (PR #314).
- ~~**No swimlanes / second grouping dimension (#304, L, P3).**~~ **Shipped** (PR #316).
- ~~**No card-level checklists distinct from note content (#305, M–L, P3).**~~ **Shipped** — checklists as a separate structure, not derived from task-list syntax (PR #317).
- ~~**No archive state / done-column automation (#307, M, P3).**~~ **Shipped** (PR #318).
- ~~**No per-card activity feed (#308, M, P3).**~~ **Shipped** (PR #319).

## Confluence-parity gaps

`docs/20260817-jotter-confluence-parity-audit.md` — findings from a
comparison against Confluence's feature set, verified against `app/`,
`frontend/src/`, `database/migrations/` and `routes/api.php` at
`dcda766`. Fourteen gaps, four of them never reported before. Filed as
#347–#360 are shipped or resolved; no Confluence-parity issue remains open.

Ordered by recommended priority, not by theme. The audit's §4 argues the
sequence; the short version is that role enforcement was the security
prerequisite and is now shipped, unblocking page-level ACLs.

- ~~**Membership roles are stored but never enforced (#347, M, P1).**~~ **Shipped.** `IdentityProvider::canWriteWorkspace()` now distinguishes `owner`/`admin`/`editor` from read-only `viewer` memberships; `workspace.write` protects every API mutation route, WebDAV write verbs enforce the same policy, and GrandpaSSOn service tokens require both the workspace audience and `kb:write`. Regression coverage covers local roles, service-token scopes, API writes, and WebDAV. Unblocks #349 and #359.
- ~~**No standard corporate SSO (#348, L, P1).**~~ **Shipped.** Opt-in `OidcIdentityProvider` behind `JOTTER_AUTH_PROVIDER=oidc` uses discovery, authorization-code + PKCE S256, `state`/`nonce` validation, stable `iss|sub` identity mapping, and JIT provisioning with `is_admin=false` and no membership. Local and GrandpaSSOn behavior remains unchanged; group/claim-to-membership mapping is out of scope.
- ~~**No per-page permissions (#349, L, P2).**~~ **Shipped in PR #365.** Added MySQL-only note ACLs with workspace groups, inherited access when no ACL rows exist, `view`/`edit` grants, centralized `NoteAccess`, 404 behavior for hidden notes, projection filtering across API/search/links/collections/tree/export/publish/sync/LLMs/MCP/WebDAV, and the frontend access panel. Markdown/front matter remains unchanged. **Unblocked by #347.**
- ~~**Note deletion is immediate and unrecoverable (#350, S–M, P2).**~~ **Shipped in PR #363.** Notes now use soft delete with a per-workspace `.trash/`, list/restore/permanent-delete API and UI, occupied-path protection, reindex exclusion, and bounded `vault:purge-trash` retention. **#351 (notifications + page watching) shipped in PR #366; #352 (email) shipped in PR #368.**
- ~~**Notifications only ever fire for `@mentions` (#351, M, P2).**~~ **Shipped in PR #366.** Added the event vocabulary (`note_commented`, `comment_reply`, `note_edited`, `note_moved`, `note_deleted`), explicit and auto page watching with persistent unwatch, ACL-aware recipient filtering, actor suppression, 60-second coalescing, reply participation, audit events, API/UI links, and regression coverage. Verification: 241 PHP feature tests and 564 Vitest tests pass; frontend build passes. **Unblocks #352.**
- ~~**No email delivery or digest (#352, M, P2).**~~ **Shipped in PR #368.** Added localized immediate/digest/off email delivery for mentions and all CF.5 events, recipient preferences with unsubscribe flow, bounded idempotent digest dispatch through `JobDispatcher`, deployment cron documentation, and regression coverage. **Unblocks #353.**
- ~~**No external content embeds (#353, M, P3).**~~ **Shipped in PR #371.** Added the registered external-embed block, empty-by-default HTTPS domain allowlist, mirrored PHP/TypeScript URL policy, sandboxed iframe rendering in server/SPA previews, link-only published/WYSIWYG output, fence/raw-iframe safety, and slash-menu insertion. Verification passed with 308 PHP tests (1 skipped), 577 Vitest tests, the frontend build, PHP lint, and `git diff --check`. **#354 follows.**
- ~~**No PDF export (#354, M, P3).**~~ **Shipped in PR #373.** Added Dompdf/pure-PHP note PDFs, ACL-filtered queued workspace PDFs through `JobDispatcher` and `pdf:process-exports`, private artifacts with status/download endpoints, safe local image handling, frontend controls, deployment/TaskConnect documentation, and regression coverage. **#355 follows.**
- ~~**Public sharing is whole-workspace only (#355, M, P3).**~~ **Shipped in PR #375.** Added opaque hash-only per-note tokens, optional expiry and revocation with 404 semantics, authenticated ACL/audit management, isolated published-page rendering, token-scoped registered attachments, audit events, and note-editor controls. Verification: 330 PHP tests passed (1 skipped), 586 Vitest tests passed, frontend build, PHP lint, and `git diff --check` passed.
- ~~**No installable PWA (#356, S, P3).**~~ **Shipped in PR #377.** Added manifest and standalone install metadata, canonical theme-color handling, production-only versioned service-worker registration, static-shell caching with a generic offline fallback, release synchronization, deployment guidance, and regression coverage. The worker never caches note content, authenticated HTML, APIs, WebDAV, search, or attachments.
- ~~**No usage analytics (#357, M, P3).**~~ **Shipped in PR #380.** Added durable daily audit rollups, a bounded idempotent `analytics:rollup` command, ACL-safe workspace analytics API/dashboard, and opt-in/off-by-default `NOTE_VIEWED`; dashboards never aggregate live over `audit_log`, whose source rows remain prunable after 90 days. Plan: `docs/superpowers/plans/2026-08-19-jotter-usage-analytics.md`.
- ~~**Split-screen blocked by document-global DOM lookups (#358, L, P3).**~~ **Shipped in PR #382.** Renderer heading IDs are pane-unique, outline navigation is local to `MarkdownPreview`, `NoteEditor` no longer performs editor-global DOM lookups, and the true split view now persists independent tabs/active notes with keyboard and drag-to-split controls, isolated drawers, responsive layout, and a Playwright regression. Verification: 608 Vitest tests, frontend build, existing notes E2E, and split-screen E2E passed.
- ~~**No content approval workflow (#359, L, P3).**~~ **Shipped in PR #384.** Added the advisory per-note review workflow (`draft`, `in_review`, `changes_requested`, `approved`), reviewer assignment, audit events, stale detection after direct/WebDAV/reindex edits, API endpoints, editor review drawer, and Playwright coverage. It intentionally does not lock files, write front matter state, or gate publication. **Unblocked by #347.**
- ~~**Roadmap baseline provenance (#360, XS, P3).**~~ **Resolved in `docs/decisions.md` on 2026-08-19.** The roadmap remains a useful sequencing signal, but its current-state gap summary describes a different homonymous product; spec §14.3 governs delivered-state planning.

## Not adopted

- **Visual canvas / whiteboard** — spec §3 N3; the roadmap itself lists whiteboard parity as a non-goal for the next cycle.
- **Chat-and-files parity, full database-view breadth** — named as non-goals by the roadmap.
- **Realtime multi-user editing** — spec §3 N1, permanently out on shared hosting. Re-examined by the 2026-08-17 Confluence-parity audit and left here deliberately: it is decision **C1, resolved** in `docs/decisions.md`, so no implementation issue was filed. Reopening it requires a superseding decision entry, not a PR. If it is ever reopened, only polling fits the constraint — §4 and `AGENTS.md` rule out websockets outright, so live presence is reachable but live cursors and OT/CRDT are not.
