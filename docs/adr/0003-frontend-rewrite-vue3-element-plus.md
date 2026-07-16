# ADR-0003: 前端全量重写为 Vue 3 + Vite + Element Plus + Pinia

## 状态

已接受(2026-07-16)

## 背景

现有前端(`template/admin`,142 个 .vue 组件)为 Vue 2.5 + iview 3 / view-design 4 混用,@vue/cli-service 3(webpack 4,需 Node ≤16 构建),无 lockfile。Vue 2 已于 2023 年底 EOL,view-design 基本停止维护。备选方案是留在 Vue 2 栈内做优化,但项目为永久自维护且不急于上线,栈内优化的成果将在未来不可避免的重写中全部作废。

## 决策

放弃 Vue 2 栈内优化,直接全量重写为 Vue 3 + Vite + Element Plus + Pinia。硬条件:

1. 重写为四期中的最后一期,迁移/重构期间旧前端保持可用(作为后端验证工具)。
2. 协议冻结(ADR-0002):只换实现,不换 API 与 WebSocket 协议。
3. form-builder 链路(后端 `xaboy/form-builder` 生成表单规则 → 前端 form-create 渲染)由后端配合从 iview 规则切换为 element 规则,单独立票,是唯一允许的后端配合改动。
4. 82 个页面组件建 parity 清单,逐页对照旧版功能验收。

## 后果

- 一次到位,避免"先优化 Vue 2 再重写"的双倍投入;摆脱 EOL 栈的安全风险与 Node 16 构建约束。
- 本期成为四期中最重的一期,工作量预计超过 TP8 迁移本身。
- 后台大量由后端吐配置渲染的 CRUD 表单依赖 form-builder 规则切换,是跨栈耦合风险点。
