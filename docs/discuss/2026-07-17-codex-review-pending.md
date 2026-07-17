# 待补审:①-6 黄金链路 harness 第四轮 Codex 复审(2026-07-17)

按 cc-review 流程 F 记录:第四轮复审请求连续两次因 codex MCP 空闲超时(45/82 分钟无输出)
中断,重试额度用尽,待工具恢复后补审。SESSION_ID `019f6e16-e787-7cc3-96da-c0607c805e21`。

## 已完成的审查闭环(三轮)

- 第一轮 ❌ CHANGE(7 条):auxiliary 残留、种子客服状态、清理登记时序、无界超时、
  误删风险、unlink 未校验、KICK 编排矛盾 —— 全部修复;其中"种子客服运营态字段不还原"
  的分歧经先例论证(ws-smoke/smoke-boot)被第二轮接受。
- 第二轮 ❌ CHANGE(4 条):auxiliary 未限定 type/appid、start_uploads TTL 漂移与 TagSet、
  上传响应丢失窗口、connect 泄漏 —— 全部修复,附哨兵实测(type=1/2 行 id 精确碰撞下
  4/4 存活)与水位故障注入实测。
- 第三轮 ❌ CHANGE(1 条):附件磁盘清理需覆盖「落盘成功但 DB 写失败」与 thumb_water
  派生文件 —— 已按 Codex 指定的仓库先例(mobile-api-smoke 文件树差集)修复,
  双故障注入实测通过(孤儿主文件 + 派生文件 + 新目录全部回收)。
  同轮其余复核项(PTTL/TagSet/connect abort/排序/注入面)已明确通过。

## 待第四轮确认的内容

仅第三轮那一条的修复本身(`crmchat/tests/golden-ws.mjs` 上传清理段:PHP_UPLOAD_TREE
快照/差集 + phpIn STDIN 通道)。修复方式为照搬 Codex 自己援引的先例实现,且已附
故障注入证据,风险面收敛;据此先行合入,不作自我放行的例外扩大。

## 恢复后动作

携带上述 SESSION_ID 复用会话送审该段 diff;若有意见按常规闭环修复,另行提交。
