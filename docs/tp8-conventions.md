# TP8 开发规约(核实版 · 复用优先 · 不造轮子)

> **适用范围**:crmchat 后端(`crmchat/app/` + `crmchat/crmeb/`)全部新增与重构代码(③④期强制执行,②期前端另有规约)。
> **核实基准**:`topthink/framework` **v8.1.4**(以本仓库 `crmchat/vendor/` 实际源码为准)+ 官方手册 v8.0(doc.thinkphp.cn/v8_0,章节名以〔〕标注)。凡标 **✅** 的 API 均已在 vendor 源码中逐一确认存在。
> **优先级**:与 ADR-0001~0003(协议冻结/表结构冻结)冲突时,**ADR 优先**;与仓库既有风格冲突时,存量代码维持现状、新代码按本规约。

---

## 0. 总纲:复用阶梯

写任何一段代码前,按序自问,停在第一个成立的台阶:

1. **框架自带?** —— 助手函数(§13)、门面(§8)、内置组件(验证/缓存/事件/队列)
2. **已装扩展?** —— think-queue、think-captcha、think-migration、form-builder、guzzle、php-jwt、Carbon…(以 `composer.json` 为准,**不新增依赖**,确需引入在 PR 说明理由)
3. **项目已有?** —— `crmeb/basic` 基类、`crmeb/services`、`crmeb/utils`、`crmeb/traits`(§12 清单)
4. 三层都没有,才写新代码——且写在正确的层(§2)。

**一票否决**:重新实现上述任何一层已提供的能力,review 直接打回(§11 不造轮子清单)。

## 1. 命名与目录 〔开发规范〕

- 遵循 PSR-2 / PSR-4。目录 = 小写+下划线;类文件 = 首字母大写驼峰 `.php`,类名与文件名一致。
- 方法/属性 = 小驼峰 `getUserName`;独立函数 = 小写下划线 `get_client_ip`;常量与 env 键 = 大写下划线 `APP_KEY`;配置键 = 小写下划线。
- 数据表与字段 = 小写下划线,表前缀 `eb_`(表结构冻结,本条仅约束文档与新索引命名)。
- 魔术方法以 `__` 开头,禁止业务方法占用该前缀;禁止 PHP 保留字作类名/方法名/命名空间。
- 仓库既有偏差(如 `webscoket` 目录、`keufLogin` 方法名)由 ④ 期拆票统一修正(#11 范围),**新代码不得新增偏差**。

## 2. 分层规约(CRMEB 四层,唯一架构基准)

| 层 | 基类(必须继承) | 职责 | 禁止 |
|---|---|---|---|
| controller | —(构造器注入 services) | 收参、验证、调 service、`app('json')` 输出 | 查库、写业务逻辑、`new` 服务 |
| services | `crmeb\basic\BaseServices` ✅ | 业务逻辑、**事务边界** | 拼 SQL、直接触碰 Request |
| dao | `crmeb\basic\BaseDao` ✅ | 唯一的查询构造层 | 业务判断、跨表事务控制 |
| models | `crmeb\basic\BaseModel` ✅ | 表映射、获取器/修改器、模型事件、关联 | 被 controller 直接调用 |

- **事务**:跨多个 dao 的写操作必须在 service 层用 `Db::transaction(function(){...})` 包裹(异常自动回滚)✅ 〔事务操作〕;手动 `startTrans/commit/rollback` 仅用于无法闭包化的边界。
- PHP 8.2 起**所有属性必须声明**(E_DEPRECATED 屏蔽是迁移期临时措施,见 #15),新类禁止动态属性。

## 3. 路由(`route/*.php`)〔路由定义/路由分组/路由中间件〕

- 一律**注册式路由** `Route::get/post/put/delete/rule` ✅,禁止依赖默认 URL 解析。
- 分组用 `Route::group()` 携带公共前缀与 `->middleware()` ✅;沿用既有 `admin` / `kefu` / `mobile` 三组结构(**协议冻结:现有 URL、参数、响应一律不动**)。
- 新路由必须 `->name('xxx')` 命名,并按仓库惯例带 `->option(['real_name' => '中文名'])`。
- 参数约束用 `->pattern(['id' => '\d+'])` ✅,不把校验正则内联进控制器。
- **资源路由陷阱(实测核实)**:TP8 的 `Route::resource()` 返回懒注册的 `ResourceRegister`,链式第一个转发调用返回后临时对象即析构并注册路由——`->except()/->only()` 必须是**链上第一个调用**,置后会被静默忽略、被排除的动作路由复活(①-3 曾因 `->option(...)->except(['read'])` 导致 6 组 read 路由指向不存在的方法)。

## 4. 控制器 〔控制器/请求/响应输出〕

- 依赖通过**构造器注入**,容器自动解析(`public function __construct(XxxServices $services)`)。
- 收参:`$request->postMore()` / `$request->getMore()`(项目 `app\Request` 扩展 ✅)或 `Request::param()`;**禁止** `$_GET/$_POST/$_REQUEST`。
- 输出:统一 `app('json')->success/fail/make`(`crmeb\utils\Json` ✅,`AppService::$bind` 已绑定 `json` 别名);**禁止**直接 `return json(...)` 自造响应结构——响应格式是冻结协议的一部分。

## 5. 验证器 〔验证器〕

- **核实要点**:TP8 的验证组件已拆为独立包 `topthink/think-validate` 3.x(framework 传递依赖,本仓库已装)✅,用法与手册一致。
- 独立验证器类放 `app/validate/`(既有 chat/kefu/system 子目录按模块归类),继承 `think\Validate`,用 `$rule` + `$message` + `$scene` 三件套 ✅。
- 控制器调用:`validate(XxxValidata::class)->scene('xx')->check($data)`;`ValidateException`(含 `getError/getKey` ✅)由 `app/ExceptionHandle` 统一转 JSON,**不要在控制器里 try-catch 它**。
- **禁止**在 service 里手写 if 链做输入格式校验——格式校验归验证器,业务规则校验归 service。

## 6. 数据库与模型 〔查询构造器/模型/模型事件〕

- 查询只出现在 dao 层;`Db::name('xxx')`(自动加 `eb_` 前缀)优先于 `Db::table('eb_xxx')`。
- 禁止循环内查询(N+1):列表关联数据用模型 `with()` 预载或 `whereIn` 批查(③期查询效率审查 #10 的重点靶)。
- 分页用 think-orm 自带 `paginate()` ✅,不手写 limit/count 组合。
- 模型事件用 `onBeforeXxx/onAfterXxx` 静态方法 ✅;软删除用 `think\model\concern\SoftDelete` trait ✅。
- **数组直存陷阱(实测核实)**:非 json 声明字段传数组给 `save()/update()` 会裸绑到 PDO 触发
  "Array to string conversion"——PHP 7 是 notice(写入 `'Array'` 垃圾串),PHP 8 升级为 warning
  经 TP 错误处理器转异常直接 400(①-4 的 kefu savelog 即此雷)。数组值入库必须显式
  `json_encode`(或模型声明 `$json`),读侧核对既有 getter 的解码假设。
- **表结构冻结、索引放行**:任何索引变更走 SQL 变更文件记录,禁止改表/改字段(spec 0001)。

## 7. 中间件 〔中间件〕

- 形态:`public function handle($request, \Closure $next)`,前置逻辑在 `$next($request)` 之前、后置在之后 ✅。
- 注册:全局 = `app/middleware.php`;按组 = 路由 `->middleware(Xxx::class, 参数)` ✅。
- 鉴权一律复用既有 `AdminAuthTokenMiddleware` / `KefuAuthTokenMiddleware` / `MobileAuthTokenMiddleware`,**禁止**在控制器内重复做 token 校验。

## 8. 容器 / 服务 / 门面 〔容器与依赖注入/服务/门面〕

- 取实例统一 `app()->make(Xxx::class)` 或构造器注入;**禁止** `new` 一个带依赖的服务类。
- 全局别名绑定进 `app\AppService::$bind`(现有 `json/sysConfig/sysGroupData` 即此模式);应用级服务注册走 `app/service.php`。
- 门面只用框架自带 14 个(App/Cache/Config/Console/Cookie/Env/Event/Lang/Log/Middleware/Request/Route/Session/View ✅)+ think-orm 的 `Db` ✅;**不自造门面**——需要全局访问就走容器绑定。

## 9. 事件与缓存 〔事件/缓存〕

- 跨模块通知用 `event()` + `app/event.php` 的 bind/listen ✅;`crmeb\utils\Hook` 属遗留机制,仅维持存量,**新代码禁用**。
- 缓存统一走 `crmeb\services\CacheService`(项目封装,内部为 think Cache 的 redis store);`think\facade\Cache` 直用仅限与框架组件交互处。
- 缓存键必须带业务前缀、**过期时间必填**;成组失效用 `Cache::tag()` ✅;"不存在则写入"用 `remember()` ✅,不手写 has+set。
- **禁止**绕过缓存层自建 Redis 连接(websocket 层既有专用通道除外)。

## 10. 异常 / 配置 / 队列 〔错误和异常处理/配置/命令行〕

- 业务失败抛 `crmeb\exceptions\*`(AdminException/ApiException/AuthException/UploadException),错误码用 `crmeb\utils\ApiErrorCode` 既有常量;`app/ExceptionHandle` 统一渲染,**禁止空 catch 吞异常**——catch 后必须记日志或转抛。
- `env()` / `Env::get()` **只允许出现在 `config/*.php`**(官方推荐);业务代码一律 `Config::get()` / `config()` 读配置 ✅。新配置进对应 config 文件,禁止硬编码魔法值(URL、开关、阈值)。
- 异步任务用 think-queue:沿用 `app/jobs/` + `crmeb\basic\BaseJobs` + `crmeb\traits\QueueTrait` 既有模式;脚本任务 `php think make:command` 注册进 `config/console.php` ✅,不写裸 PHP 脚本。

## 11. 不造轮子清单(禁止自写 → 用什么)

| 需求 | 禁止 | 用这个 |
|---|---|---|
| HTTP 客户端 | 自写 curl 封装 | guzzle 7(已装);存量 `crmeb\services\HttpService` 维持 |
| JWT | 自写 token 逻辑 | firebase/php-jwt 7 + `crmeb\utils\JwtAuth`(密钥守卫见 #18) |
| 输入校验 | if 链 | think-validate 3(§5) |
| 验证码 | 手撸 GD | think-captcha + `crmeb\utils\Captcha` |
| 后台表单 | 手拼 HTML/JSON | xaboy/form-builder 2.1 + `crmeb\services\FormBuilder` |
| 文件上传 | 直接 move_uploaded_file | `crmeb\services\UploadService`(local/OSS/COS/七牛四驱动) |
| 短信 | 对接新通道自写 | `crmeb\services\sms\` 既有驱动模式 |
| 数组/字符串工具 | 自写 helper | `think\helper\Arr` / `think\helper\Str` ✅(think-helper)→ 不够再看 `crmeb\utils\{Arr,Str}` |
| 分页 | limit+count 手拼 | think-orm `paginate()` ✅ |
| 日期时间 | 手算时间戳 | Carbon 3(已装,think-queue 传递依赖) |
| 二维码 | 新引依赖 | `crmeb\utils\QRcode`(dh2y/think-qrcode) |
| JSON 响应 | 自定义结构 | `crmeb\utils\Json`(协议冻结) |
| 重试/退避 | 自写循环 | think-swoole 传递依赖 stechstudio/backoff(已装) |

## 12. 项目既有工具速查(写新代码前先翻这里)

- **基类** `crmeb/basic/`:BaseController 之外的 BaseDao/BaseModel/BaseServices/BaseJobs/BaseUpload/BaseStorage/BaseSmss/BaseExpress/BaseManager
- **服务** `crmeb/services/`:CacheService、UploadService、FormBuilder、HttpService、SystemConfigService(`app('sysConfig')`)、GroupDataService、SwooleTaskService、AccessTokenServeService、MysqlBackupService、express/、sms/、uniPush/
- **工具** `crmeb/utils/`:Json、JwtAuth、Captcha、ApiErrorCode、Arr、Str、Collection、Encrypter、QRcode、Queue、Canvas、Character
- **Traits** `crmeb/traits/`:ServicesTrait、ModelTrait、TimeModelTrait、QueueTrait、ErrorTrait、JwtAuthModelTrait

## 13. 框架助手函数速查(36 个,vendor `helper.php` 核实 ✅)

`abort` `app` `bind` `cache` `config` `cookie` `download` `dump` `env` `event` `halt` `input` `invoke` `json` `jsonp` `lang` `parse_name` `redirect` `request` `response` `session` `token` `token_field` `token_meta` `trace` `url` `validate` `view` `display` `xml` `app_path` `base_path` `config_path` `public_path` `runtime_path` `root_path`

写工具函数前先查此表与 §11/§12——同名或同义即禁写。

## 14. 迁移期附加禁令(随 ④ 期解除或转正)

- **三冻结**:API/WebSocket 协议冻结(ADR-0002)、表结构冻结(索引放行)、②期前旧前端可用性不得破坏。
- E_DEPRECATED 全局屏蔽(#15)存续期间,新代码仍按无屏蔽标准写(声明属性、参数顺序正确)。
- 部署门禁:APP_KEY ≥32 字节(#18);`.env` 永不入库。
- 发现存量 bug:**只开 issue 不顺手修**(行为冻结,④期按清单统一处理)。
