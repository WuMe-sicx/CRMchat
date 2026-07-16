# CLAUDE.md

## 编码规范

后端(PHP/TP8)一切新增与重构代码遵循 `docs/tp8-conventions.md`——核实版 TP8 开发规约,复用优先、不造轮子;与 ADR 冲突时 ADR 优先。

## Agent skills

### Issue tracker

Issues live in GitHub Issues (`WuMe-sicx/CRMchat`), operated via the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Triage labels

Default five-label vocabulary: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context layout — `CONTEXT.md` + `docs/adr/` at the repo root, created lazily by `/domain-modeling`. See `docs/agents/domain.md`.
