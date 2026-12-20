## What and why

<!-- One or two sentences. Link the issue: Closes #nnn -->

Level: L1 / L2 / L3 <!-- keep one; pick the higher when unsure -->

<!--
L1 trivial: text, style, rename, docs.
L2 standard: feature, endpoint, bug fix, business rule.
L3 critical: auth, permissions, OAuth/MCP, personal data, DB schema, new dependency,
   vault stores, release/infra, design tokens, and guardrails (AGENTS.md, CLAUDE.md,
   .github/, .githooks/, scripts/jt.*, scripts/check-design-tokens.sh).
-->

## Verification

<!--
Paste dist/ci/last-run.txt from `./scripts/jt.sh ci`. It must read `result: passed`
for this PR's head commit. If it did not run, write "jt ci: not run" and why
(for example "Docker Hub 429 in the cloud sandbox"); the PR then stays draft
until a passing summary is pasted.
-->

```
```

## Checklist

All PRs
- [ ] The summary above reads `result: passed` for the head commit, or says "jt ci: not run" and why
- [ ] I read the whole diff; it holds only the requested change
- [ ] Docs updated if configuration, commands, or behavior changed
- [ ] No `.env`, credentials, private keys, `vendor/`, `node_modules/`, `public/build/`, or `dist/` committed

L2 and L3
- [ ] Each acceptance criterion has a test; each bug fix has a regression test
- [ ] No real customer data in code, tests, fixtures, or logs
- [ ] `STATUS.md` and `BACKLOG.md` updated when scope changed

L3 only
- [ ] Options and the choice recorded as a dated entry in `docs/decisions.md`
- [ ] Permission and tenant-isolation tests for any new route or tool
- [ ] Rollback plan:
- [ ] Reviewed by someone other than the author, or marked "L3 pending independent review"
