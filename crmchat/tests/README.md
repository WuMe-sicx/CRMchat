# CRMchat 验证脚本(黄金链路 harness)

在 HTTP API 与 WebSocket 两条**冻结协议接缝**(ADR-0002)上验证 10 条黄金链路(Spec 0001)。
①期(TP8 迁移)的验收门禁,③④②三期复用同一套脚本做回归。

## 一键验收

```bash
cd crmchat
tests/golden-chains.sh                          # 默认 http://127.0.0.1:20108
tests/golden-chains.sh http://127.0.0.1:20108   # 显式指定入口
```

结束时输出 10 条链路的验收矩阵;任一链路失败退出码非 0。

### 前置条件(人工步骤,黄金链路 1 的前半)

1. **导入种子 SQL**:MySQL 建库 `crmchat` 并导入种子数据(表前缀 `eb_`),`.env` 配好
   DB/Redis 连接;库内需有 `eb_application` 应用行(用户端 WS 凭据取自 `token_md5`)。
2. **启动服务**:`php think swoole`(默认 20108)。**必须多进程服务**——`php -S` 单线程
   会在附件上传处自死锁(存量 `get_headers` 回环请求自身,issue #29)。
3. 本机 `redis-cli`、`php` CLI、`node`(≥22,内建 WebSocket/FormData)可用,且与应用
   连同一 Redis/MySQL。

生产形态为 nginx 前置服静态 + 反代 swoole(issue #25);对 swoole 直连验收时静态资源
断言按 `SWOOLE_DIRECT=1`(编排默认)如实降级为 SKIP。

## 脚本清单与链路映射

| 脚本 | 接缝 | 覆盖 |
|---|---|---|
| `smoke-boot.sh` | HTTP | 链路 1(系统可启动)+ 链路 2 核心(admin 登录、菜单、form-builder) |
| `admin-api-smoke.php` | HTTP | 链路 2/3 全量:admin 组全路由实测,冻结信封与路由面基线比对 |
| `kefu-api-smoke.php` | HTTP | 链路 4/7/8/9 HTTP 面:kefu 组全路由实测(含转接、话术、标签/分组/备注、上传) |
| `mobile-api-smoke.php` | HTTP | 用户端 HTTP 面:mobile 组全路由实测 |
| `ws-smoke.mjs` | WS | 链路 4/5/10:WS 握手协议冻结断言、心跳 ping/pong、跨连接推送、空闲超时(`FULL=1`) |
| `golden-ws.mjs` | HTTP+WS | 链路 2→8、10 实时面一条真实业务流:admin 建客服 B→A/B 登录→用户会话→文本/图片(含上传)回复→话术快捷回复→转接→断线重连 |
| `ws-kick-test.sh` | WS | 链路 10 踢人路径:独立实例短超时配置,断言 timeout 帧后断开 |
| `golden-chains.sh` | — | 总编排 + 10 链路验收矩阵 |

每条链路以矩阵行收口:已编排的贡献脚本全部通过才记 ✓;标 `–` 的为未编排项
(ws-kick-test 与主服务互斥,须停主服务单独运行),不冒充通过。

## 单跑某个脚本

```bash
tests/smoke-boot.sh [BASE] [ADMIN_ACCOUNT] [ADMIN_PWD]
php tests/admin-api-smoke.php [BASE]
php tests/kefu-api-smoke.php [BASE]
php tests/mobile-api-smoke.php [BASE]
APP_TOKEN=<eb_application.token_md5> node tests/ws-smoke.mjs [BASE] [KEFU_ACCOUNT] [KEFU_PWD]
node tests/golden-ws.mjs [BASE] [ADMIN_ACCOUNT] [ADMIN_PWD] [KEFU_ACCOUNT] [KEFU_PWD]
tests/ws-kick-test.sh [KEFU_ACCOUNT] [KEFU_PWD]
```

默认凭据:admin `admin/admin123`,客服 `kefu/admin123`(种子库)。

## 环境变量

| 变量 | 作用 |
|---|---|
| `FULL=1` | ws-smoke 追加空闲超时断开断言(约 +65s) |
| `SWOOLE_DIRECT` | swoole 直连形态(编排默认 1);nginx 入口置 0,静态回落 SPA 壳按失败关闭 |
| `REQUIRE_CROSS_WORKER=1` | ws-smoke 跨 worker ipc 门禁(Linux CI 用;macOS SO_REUSEPORT 为末位绑定独占,全部连接进同一 worker,如实 SKIP) |
| `REDIS_CLI` | 自定义 redis 连接,如 `REDIS_CLI="redis-cli -h x -p y -n 0"` |
| `SMOKE_DB_OK=1` | 放行非回环数据库主机(确认是一次性测试库时用) |
| `DEBUG_WS=1` | golden-ws 打印收到的原始 WS 帧(调试用) |
| `KICK_PORT` | ws-kick-test 独立实例端口(默认 20118) |

## 安全守卫与数据纪律

- 所有脚本强制 **BASE 本地回环白名单**(发送真实凭据、写入测试数据,仅限本地/CI);
  写库脚本同时校验 `.env` 数据库主机为回环。
- 种子数据自建自清、**零残留**:结束时(含失败路径)LIFO 清理栈逐条限时执行并复核,
  清理失败计入退出码;每类写入在动手前先登记按标记的兜底清扫,拿到 id 后再登记精确清理;
  历史强杀残留按标记(`smokekf%`/`gckf%`/`goldchain%` 等)预飞行清扫,测试专用 uid 被
  无标记数据占用时失败关闭、绝不删无标记行。SIGKILL 级强杀无法兜底(带 TTL 的 Redis 键
  自愈;上传附件行需按日志人工清理)。种子账号(admin、客服 A)的运营态字段与审计日志
  随真实登录改写,属运营自愈数据不做快照还原;客服 A 的 `start_uploads` 限流计数例外,
  快照后精确还原。
- 真实 admin 的 `system_log` 审计行与 captcha 键(TTL 自愈)不清理(运营数据,先例 smoke-boot)。
- 各脚本互踩共享数据,**勿并发运行**(api-smoke 自带 flock 单实例锁,编排为串行)。

## 未脚本化的人工步骤

| 项 | 原因与做法 |
|---|---|
| 种子 SQL 导入、服务拉起 | 环境操作,见上文前置条件;拉起后由 smoke-boot 断言 |
| 心跳踢人路径 | 全自动脚本(ws-kick-test)但与主服务互斥(其实例启动清理会清主服务房间集合,fail-closed 守卫),不进编排、矩阵标 `–`:停主服务后单独运行 `tests/ws-kick-test.sh`(断言 8s 配置下 timeout 帧送达后断开) |
| 客服扫码登录 | Spec 0001 定为次级路径不阻塞验收;HTTP 面(key/scan 路由)已被 kefu-api-smoke 覆盖,App 扫码闭环无客户端源码不可自动化 |
| 浏览器逐页 parity | ②期前端重写的人工验收项,不进本 harness |
| macOS 跨 worker ipc | 平台限制(SO_REUSEPORT 末位独占),Linux 上以 `REQUIRE_CROSS_WORKER=1` 作门禁 |
