# CONTEXT.md — 领域词汇表

本文件只是词汇表,不是规格、不是实现笔记。术语一旦在此定义,所有讨论、issue、代码命名均使用该词,不用同义词。

## 端(Terminal)

- **管理后台(Admin)** — 管理员使用的后台,路由前缀 `/admin`,对应 API 控制器组 `app/controller/admin`。
- **客服工作台(Kefu Workbench)** — 客服人员接待会话的工作界面,API 控制器组 `app/controller/kefu`。
- **用户聊天窗(User Chat Window)** — 终端用户发起咨询的聊天界面,API 控制器组 `app/controller/mobile`。
- 以上三端的前端源码同属一个 SPA(`template/admin`)。
- **客服 App / 小程序** — 仓库内**无源码**的客户端,只能通过冻结协议保持兼容(见 [ADR-0002](docs/adr/0002-api-websocket-protocol-frozen.md))。

## 核心概念

- **会话(Conversation)** — 用户与客服之间的一次聊天关系,消息经 WebSocket 实时传递。
- **话术库(Quick Reply Library)** — 客服预存的快捷回复内容。
- **黄金链路(Golden Path)** — 迁移与重构后必须通过人工/脚本验证的 10 条核心业务流程,清单见规格文档。验证不通过 = 该期不能交付。
- **协议冻结(Protocol Freeze)** — API 请求/响应结构与 WebSocket 消息格式视为对外合同,任何阶段不得变更。
- **行为冻结(Behavior Freeze)** — TP8 迁移期的纪律:只做兼容性改动,不修 bug、不重构、不优化,发现的问题记入问题清单。

## 工程阶段

四期顺序固定:**① TP8 迁移 → ③ 逻辑审查 → ④ 后端重构 → ② 前端重写**。期与期之间独立验证、独立提交,不回头混做。
