# ①期期末总结:TP8 迁移(2026-07-17)

第①期(Spec 0001:TP8 迁移与质量治理之迁移期)完成。后端自 ThinkPHP 6.0.8 / think-swoole 3.1
迁移至 **ThinkPHP 8.1.4 / think-swoole 4.2 / PHP 8.2**,行为冻结纪律全程执行:只做兼容性适配,
存量 bug 一律记录不修(见「遗留问题」);API 与 WebSocket 协议冻结(ADR-0002)、表结构冻结未破。
10 条黄金链路验收**全绿**,③期(逻辑审查)解锁。

## 一、修改记录(git 对照)

| 票 | 提交 | 内容 | 规模 |
|---|---|---|---|
| ①-1 (#2) | `42966d1` | 框架升 TP 8.1.4、PHP 8.2、最小可行依赖升级(guzzle 6→7、php-jwt 5→6 等),应用可启动可登录 | 3347 文件(含 vendor 重建) |
| — | `239483e` | TP8 开发规约入库(`docs/tp8-conventions.md`) | 2 文件 |
| ①-2 (#3) | `55e9561` | WebSocket 层迁移 think-swoole 3.1→4.2(①期最大破坏面):HandlerInterface 适配、每连接实例化、跨 worker ipc 推送、心跳踢人定时器重设计;WS 协议逐字段冻结断言 | 13 文件 |
| ①-3 (#4) | `ffaac42` | admin 组 API 兼容修复,全路由冒烟 + 路由面冻结基线(TSV)落库 | 98 文件 |
| ①-4 (#5) | `655e24b` | kefu 组 API 兼容修复,全路由冒烟 + 冻结基线落库 | 4 文件 |
| ①-5 (#6) | `8e2e002` | mobile 组 API 兼容修复,全路由冒烟 + 冻结基线落库 | 2 文件 |
| ①-6 (#7) | 本次 | 黄金链路 harness(golden-ws 实时面 E2E + golden-chains 总编排)、tests/README、期末总结 | 4 文件 |

## 二、验证结果(2026-07-17,macOS 本地,swoole 直连 20108)

`tests/golden-chains.sh` 一键验收,**10 条黄金链路全绿**(退出码 0):

| 脚本 | 结果 |
|---|---|
| smoke-boot | 9 passed, 0 failed |
| admin-api-smoke | 148 passed, 0 failed, 0 fatal, 10 known-dead(冻结基线), 0 drift, 0 cleanup-fail |
| kefu-api-smoke | 74 passed, 0 failed, 0 fatal, 2 known-dead, 0 drift, 0 cleanup-fail |
| mobile-api-smoke | 34 passed, 0 failed, 0 fatal, 1 known-dead, 0 drift, 0 cleanup-fail |
| ws-smoke | 15 passed, 0 failed, 2 skipped(macOS 跨 worker 独占、FULL 空闲超时未启用) |
| golden-ws | 28 passed, 0 failed, cleanup 0 failed(零残留复核通过) |
| ws-kick-test(停主服务单独运行) | passed:8s 配置下 `{type:timeout}` 帧 9.1s 送达后断开 |

矩阵(链路 ← 贡献脚本):1←smoke-boot;2←smoke-boot+admin+golden;3←admin+golden;
4←kefu+ws+golden;5←ws+golden;6←golden;7←kefu(HTTP)+golden(实时);8←kefu+golden;
9←kefu;10←ws(心跳)+golden(重连)+kick(踢人,与主服务互斥,编排中如实标 SKIP,
停主服务后单独运行取证)。全部 PASS。

关键实时面实测(golden-ws,单流程真实业务链):管理后台建客服 B(B 账号真实登录闭环)→
用户 WS 会话 → 客服 A 实时收 `reply` → A 回复文本与图片(经 `kefu/upload` 本地上传)用户实时收 →
话术库创建/列表/快捷回复 → HTTP 转接触发跨进程推送(B 收 `transfer`、用户收 `to_transfer`)→
A 断线原 token 重连心跳恢复。

已知平台限制:macOS SO_REUSEPORT 末位绑定独占,跨 worker ipc 在本机如实 SKIP
(ws-smoke 支持 Linux CI 以 `REQUIRE_CROSS_WORKER=1` 作硬门禁)。

## 三、遗留问题(只记不修,③期输入)

行为冻结期发现的存量问题均已建 issue,一张不修:

**risk:high**
- #18 JWT 7 强制 HS256 密钥 ≥32 字节——生产 `.env` 必须配置足长 `APP_KEY`(部署门禁)。

**risk:medium**
- #25 think-swoole 4 无守护模式:托管方式/容量模型/重启语义需上线前落实(部署形态:nginx 服静态 + 反代)。
- #19 qcloud/cos-sdk-v5 锁定化石级 guzzle/guzzle v3,COS 上传路径 PHP 8.2 下有不可用风险。
- #21/#14 kefu 组死路由(config→getAppid、ticket→Login::ticket 指向不存在方法,TP6 起即如此)。

**risk:low**
- #15 PHP 8.2 弃用警告治理(迁移期全局屏蔽 E_DEPRECATED);#16 php-snowflake 零使用点;
- #17 `.example.env` 损坏;#20 debug 异常渲染可能空 body;#22/#24 Room 启动清理 srem 日志噪音;
- #23 SwooleTaskListen 死代码与 `userFd(0)` 死分支。

**needs-triage(存量致命/缺陷,冒烟以冻结错误特征断言)**
- #30 `POST api/mobile/service/cache` 自初始导入即不可用(postMore 解构错位);
- #29 `BaseUpload::getFileHeaders` 用 `get_headers()` 回环请求自身(每次上传多一次 HTTP,php -S 下自死锁);
- #28 5 个从未存在的类被引用,命中即致命;#27 应用创建/编辑表单接口存量致命;#26 admin 组死路由与空方法清单。

## 四、测试建议

1. **回归入口统一**:③④②每期收口跑 `tests/golden-chains.sh`,任何路由/协议面变化以三份
   `*-routes-baseline.tsv` 与 WS 逐字段断言兜底(drift 即失败)。用法见 `tests/README.md`。
2. **Linux CI 补强**:本机无法覆盖的两项——跨 worker ipc(`REQUIRE_CROSS_WORKER=1`)与
   空闲超时(`FULL=1`)——建议进 CI 常态化;ws-kick-test 在 CI 中可独占运行(无主服务互斥)。
3. **③期修复联动**:修复 #30/#27/#28 等存量致命后,把对应 KNOWN_DEAD/冻结错误特征断言
   同步翻绿(冒烟脚本注释已标注 issue 号,特征漂移会失败提醒)。
4. **部署门禁**:上线前落实 #18(APP_KEY 长度)与 #25(托管与静态服务形态);
   `smoke-boot.sh` 在 nginx 入口以 `SWOOLE_DIRECT=0` 运行,静态回落即失败关闭。
5. **未覆盖面(Spec 明确出界)**:客服 App 扫码闭环、UniPush 真实推送、云存储/支付宝/短信
   真实外呼、②期逐页 parity(人工浏览器验收)。

## 五、结论

①期验收标准全部满足:swoole 服务稳定拉起、三组 API 全路由冒烟通过且协议面冻结、
10 条黄金链路脚本化全绿、验证脚本可重复执行且零残留。**第①期宣告完成,③期解锁。**
