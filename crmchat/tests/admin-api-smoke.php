#!/usr/bin/env php
<?php
/**
 * admin 组 API 冒烟(issue #4):全部 api/admin 路由实测调用,断言无 PHP 级致命错误、
 * 响应为冻结的 {status,msg[,data]} 信封(ADR-0002)、路由面与冻结基线一致。
 *
 * 用法: php tests/admin-api-smoke.php [BASE_URL]
 * 前置: 服务已启动、redis-cli 可达应用同一 Redis(读验证码明文)、.env 已配置(读 DB 做种子/清理)
 * 守卫: BASE_URL 与 .env 数据库主机都必须是本地回环(后者可用 SMOKE_DB_OK=1 显式放行),
 *       flock 单实例锁防并发互踩;仍会向该库写入并清理测试数据——只在一次性/开发库运行。
 *       锁不约束应用服务进程本身:若冒烟期间有真实用户同时操作后台,eb_cache 全表还原与
 *       测试期缓存写入存在覆盖窗口——本脚本假定单用户开发库,不为并发真实操作设防。
 * 注意: 必须指向多进程服务(swoole/nginx)。php -S 单线程服务器会在附件上传处自死锁——
 *       存量 BaseUpload::getFileHeaders 用 get_headers() 回环请求自身域名取文件头。
 *
 * 写接口策略(零残留):
 *  - 有完整 CRUD 的资源:自建 → 读/改 → 自删;一次性 API 删除均另登记 PDO 兜底清理;
 *  - 用户编辑/批量打标/分组:SQL 种一个专属测试用户操作(存量用户的头像/昵称会联动
 *    改写 chat_service_record,不可原值回写),结束后整行删除;
 *  - 无创建接口的 feedback:SQL 种一行 → API 改/删;
 *  - 全局 eb_cache 行(kf_adv/user_agreement):测试前整行快照,清理时精确还原或删除
 *    (getDbCache/setDbCache 有插默认值与刷新时间戳的副作用,内容回写≠还原);
 *  - save_basics 从 edit_basics 表单取当前值原样回写(同 key 同值,仅 update);
 *  - update_admin 走业务失败路径(空密码被拒),不触发真实修改;
 *  - eb_cache 在任何 HTTP 请求前做全表快照(getDbCache 会顺带删过期行/插默认行),
 *    清理时事务内整表还原(该表 key 列无唯一索引,不能 upsert);
 *  - 登录用 SQL 种子的专属 level=0 管理员(与真实超管同一鉴权分支):操作日志按其
 *    admin_id 精确删除、管理员行整行删除,不触碰真实管理员的统计字段与审计日志;
 *  - Redis:管理员/客服令牌桶(md5(token))与该种子管理员的 admin_chat_list 会话缓存
 *    在清理栈内精确删除并复核;captcha_record_* 键由 TTL 自然过期;
 *  - 外部状态收尾(令牌桶/日志/种子管理员)注册进统一清理栈,正常与 shutdown 路径均执行;
 *    每条清理校验结果,失败计入退出码;SIGKILL 级强杀无法兜底(令牌桶有 TTL 自愈)。
 *
 * 致命错误判据:响应非 JSON(HTML 白名单外)或 debug 附加数据带 file/line 且 message 命中
 * PHP 错误特征。已知存量死路由(KNOWN_DEAD,git 历史核实从未可用)按冻结的错误特征断言,
 * 特征漂移(如变成新的 5xx/空响应)同样判失败。
 */

error_reporting(E_ALL & ~E_DEPRECATED);
$BASE = $argv[1] ?? 'http://127.0.0.1:8093';
$ROOT = dirname(__DIR__);

// ---- 本地回环白名单(同 smoke-boot.sh) ----
$u = parse_url($BASE);
if (!$u || ($u['scheme'] ?? '') !== 'http' || isset($u['user'])
    || !in_array($u['host'] ?? '', ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "拒绝执行:BASE_URL=$BASE 未通过本地回环白名单\n");
    exit(2);
}

// ---- 单实例锁(防并发互踩共享数据) ----
$lockFh = fopen(sys_get_temp_dir() . '/crmchat-admin-smoke.lock', 'c');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "拒绝执行:已有另一个 admin-api-smoke 实例在运行\n");
    exit(2);
}

// ---- .env 解析(仅取 DB/Redis 连接参数) ----
$env = [];
foreach (file($ROOT . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (preg_match('/^\s*([A-Z_]+)\s*=\s*"?([^"#]*)"?\s*$/', $line, $m)) $env[$m[1]] = trim($m[2]);
}
// DB 主机回环守卫:本脚本会真实写库,防止 .env 指向远程/生产库时误跑
$dbHost = $env['HOSTNAME'] ?? '127.0.0.1';
if (!in_array($dbHost, ['127.0.0.1', 'localhost', '::1'], true) && getenv('SMOKE_DB_OK') !== '1') {
    fwrite(STDERR, "拒绝执行:.env 数据库主机 $dbHost 非本地回环(确认是一次性测试库可用 SMOKE_DB_OK=1 放行)\n");
    exit(2);
}
$PREFIX = $env['PREFIX'] ?? 'eb_';
if (!preg_match('/^[A-Za-z0-9_]+$/', $PREFIX)) { fwrite(STDERR, "非法表前缀:$PREFIX\n"); exit(2); }
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8', $dbHost, $env['HOSTPORT'] ?? '3306', $env['DATABASE'] ?? 'crmchat'),
    $env['USERNAME'] ?? 'root', $env['PASSWORD'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$REDIS_CLI = getenv('REDIS_CLI') ?: 'redis-cli'; // 信任模型同 smoke-boot.sh:本机环境变量

// ---- 结果记录 ----
$pass = 0; $fail = 0; $fatal = []; $knownDead = []; $covered = []; $cleanupFail = 0;
const PHP_ERROR_PATTERN = '/must be of type|Call to undefined|Too few arguments|Undefined array key|Undefined property|Undefined variable|Attempt to read property|Unsupported operand|Cannot use|Cannot access|not found|not exists|does not exist|A non-numeric value|Cannot redeclare|type error|TypeError/i';
// 已知存量死路由/存量致命(git 历史核实 TP6 起即如此;行为冻结只记录不修)。
// expect = 冻结的表现特征:正则匹配 msg,'@empty' 表示 HTTP 200 + 空 body;漂移即失败。
$KNOWN_DEAD = [
    'GET api/admin/download' => ['desc' => 'PublicController 类从未存在', 'expect' => '/controller not exists/'],
    'POST api/admin/setting/config/upload' => ['desc' => 'system.Config::file_upload 方法从未存在', 'expect' => '/method not exists/'],
    'GET api/admin/file/file/move' => ['desc' => 'Attachment::move 方法从未存在', 'expect' => '/method not exists/'],
    'GET api/admin/file/category/:id' => ['desc' => 'AttachmentCategory::read 方法从未存在', 'expect' => '/method not exists/'],
    'GET api/admin/setting/group/create' => ['desc' => 'system.Group::create 空方法体', 'expect' => '@empty'],
    'GET api/admin/setting/group/:id/edit' => ['desc' => 'system.Group::edit 空方法体', 'expect' => '@empty'],
    'GET api/admin/setting/config_class/:id' => ['desc' => 'system.ConfigTab::read 空方法体', 'expect' => '@empty'],
    'GET api/admin/setting/group_data/:id' => ['desc' => 'system.GroupData::read 空方法体', 'expect' => '@empty'],
];

function req(string $method, string $path, ?array $body = null, array $opts = []): array
{
    global $BASE, $TOKEN, $covered;
    $covered[] = strtoupper($method) . ' ' . ltrim(parse_url($path, PHP_URL_PATH), '/');
    $ch = curl_init($BASE . '/' . ltrim($path, '/'));
    $headers = [];
    if ($TOKEN ?? null) $headers[] = 'Authori-zation: Bearer ' . $TOKEN;
    if ($body !== null && empty($opts['multipart'])) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    } elseif (!empty($opts['multipart'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body); // 数组含 CURLFile 时 curl 自动 multipart
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
    ]);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [json_decode((string)$raw), $raw === false ? '' : $raw, $code];
}

/**
 * @param string $name 检查名
 * @param array $resp req() 返回值
 * @param int|array $want 期望的 JSON status(或候选集合)
 * @param array $opts html=true 允许非 JSON;dead=KNOWN_DEAD 键名(按冻结特征断言)
 */
function check(string $name, array $resp, $want = 200, array $opts = []): mixed
{
    global $pass, $fail, $fatal, $knownDead, $KNOWN_DEAD;
    [$json, $raw, $http] = $resp;
    $wants = (array)$want;
    if (($deadKey = $opts['dead'] ?? null) !== null) {
        $dead = $KNOWN_DEAD[$deadKey];
        $msg = (string)($json->msg ?? '');
        $ok = $dead['expect'] === '@empty'
            ? ($http === 200 && trim($raw) === '')
            : ($http === 200 && preg_match($dead['expect'], $msg));
        if ($ok) {
            $knownDead[] = "$name → 特征符合冻结表现 (" . ($dead['expect'] === '@empty' ? '空响应' : mb_substr($msg, 0, 50)) . ")";
        } else {
            $fatal[] = "$name → 已知死路由表现漂移 (http=$http): " . mb_substr($msg ?: $raw, 0, 100);
            $fail++; echo "FATAL $name 死路由表现漂移\n";
        }
        return null;
    }
    if (!empty($opts['html'])) { // 非 JSON 白名单端点(Test 调试页):HTTP 200 即通过
        if ($http === 200 && $raw !== '') { $pass++; echo "PASS  $name (html)\n"; }
        else { $fail++; echo "FAIL  $name (http=$http, 空响应或非200)\n"; }
        return $raw;
    }
    if (!is_object($json)) {
        $fatal[] = "$name → 非 JSON 响应 (http=$http): " . mb_substr($raw, 0, 120);
        $fail++; echo "FATAL $name 非 JSON 响应\n";
        return null;
    }
    // 协议冻结信封:status/msg 必有,data 可选(Json::make 的 data 为 null 时省略该键)
    if (!property_exists($json, 'status') || !property_exists($json, 'msg')) {
        $fatal[] = "$name → 信封结构缺键: " . mb_substr($raw, 0, 120);
        $fail++; echo "FATAL $name 信封缺键\n";
        return null;
    }
    // PHP 级错误特征:debug 附加数据有 file 且 message 是英文错误签名
    $msg = (string)$json->msg;
    if (isset($json->data->file) && preg_match(PHP_ERROR_PATTERN, $msg)) {
        $fatal[] = "$name → PHP错误: $msg @ {$json->data->file}:{$json->data->line}";
        $fail++; echo "FATAL $name $msg\n";
        return null;
    }
    if (in_array($json->status, $wants)) { $pass++; echo "PASS  $name (status={$json->status})\n"; }
    else {
        $fail++;
        echo "FAIL  $name (status={$json->status}, want=" . implode('|', $wants) . ", msg=$msg)\n";
    }
    return $json->data ?? null;
}

function assert_true(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  $name\n"; }
    else { $fail++; echo "FAIL  $name" . ($detail !== '' ? " ($detail)" : '') . "\n"; }
}

// ---- 清理:LIFO,shutdown 兜底,逐条校验结果 ----
$cleanup = []; $cleanupDone = false;
function on_cleanup(string $name, callable $fn): void { global $cleanup; $cleanup[] = [$name, $fn]; }
function run_cleanup(): void
{
    global $cleanup, $cleanupDone, $cleanupFail;
    if ($cleanupDone) return;
    echo "---- 清理 ----\n";
    while ($cleanup) {
        [$name, $fn] = array_pop($cleanup);
        try {
            $res = $fn();
            // API 清理返回 req() 三元组:必须 JSON status 200 才算成功;PDO/文件清理返回其它类型即视为已执行
            if (is_array($res) && array_key_exists(0, $res) && array_key_exists(2, $res)) {
                $status = $res[0]->status ?? null;
                if ($status !== 200) { $cleanupFail++; echo "WARN  清理未确认 $name (status=" . var_export($status, true) . ")\n"; continue; }
            }
            echo "CLEAN $name\n";
        } catch (Throwable $e) { $cleanupFail++; echo "WARN  清理失败 $name: {$e->getMessage()}\n"; }
    }
    $cleanupDone = true; // 置于栈排空之后:清理中途 fatal 时 shutdown 兜底可续跑剩余项
}
register_shutdown_function(function () use (&$cleanupDone) {
    if (!$cleanupDone) { echo "!! 脚本异常终止,执行兜底清理\n"; run_cleanup(); }
});

// ============================= 预飞行(任何 HTTP 请求之前) =============================
$T = 'smoke' . substr(md5((string)getmypid()), 0, 4); // 本次运行的唯一名前缀
$TOKEN = null; $kfToken = null;

// 专属 level=0 种子管理员:与真实超管同一鉴权分支;其操作日志/登录统计随行删除,不触碰真实账号。
// 账号密码均随机(防 PID 碰撞/防可预测凭据),real_name 固定标记用于识别强杀残留的历史种子
const SEED_MARK = '__smoke_seed__';
$oldSeeds = $pdo->prepare("select id from {$PREFIX}system_admin where real_name=?");
$oldSeeds->execute([SEED_MARK]);
foreach ($oldSeeds->fetchAll(PDO::FETCH_COLUMN) as $oid) {
    $pdo->prepare("delete from {$PREFIX}system_log where admin_id=?")->execute([$oid]);
    $pdo->prepare("delete from {$PREFIX}system_admin where id=?")->execute([$oid]);
    echo "WARN  清理上次强杀残留的种子管理员 #$oid\n";
}
$ACCOUNT = 'smokeseed' . bin2hex(random_bytes(6));
$PWD = bin2hex(random_bytes(12));
$pdo->prepare("insert into {$PREFIX}system_admin (account,head_pic,pwd,real_name,roles,last_ip,last_time,add_time,login_count,level,status,is_del) values (?,'',?,?,'','',0,?,0,0,1,0)")
    ->execute([$ACCOUNT, password_hash($PWD, PASSWORD_BCRYPT), SEED_MARK, time()]);
$seedAdminId = (int)$pdo->lastInsertId();

// 外部状态收尾拆三个独立清理项(最先注册 → 最后执行;彼此失败互不阻断)。
// 种子管理员删除注册在最前(最高保障:即使 Redis/日志清理抛异常也会执行)。
// 执行时其余 API 清理已完成;logout 不吊销 JWT(存量语义),故清理请求在 logout 后仍可用 token
on_cleanup('删除种子管理员', function () use ($pdo, $PREFIX, $seedAdminId) {
    $pdo->prepare("delete from {$PREFIX}system_admin where id=?")->execute([$seedAdminId]);
    return true;
});
on_cleanup('删除种子管理员操作日志', function () use ($pdo, $PREFIX, $seedAdminId) {
    $pdo->prepare("delete from {$PREFIX}system_log where admin_id=?")->execute([$seedAdminId]);
    return true;
});
on_cleanup('Redis 令牌桶/会话缓存清理', function () use ($REDIS_CLI, $seedAdminId) {
    global $TOKEN, $kfToken;
    $patterns = [];
    if ($TOKEN) $patterns[] = '*' . md5($TOKEN) . '*';
    if ($kfToken) $patterns[] = '*' . md5($kfToken) . '*';
    $patterns[] = "*admin_chat_list{$seedAdminId}*";
    foreach ($patterns as $pat) {
        $scan = function () use ($REDIS_CLI, $pat) {
            exec("$REDIS_CLI --scan --pattern " . escapeshellarg($pat) . " 2>/dev/null", $out, $rc);
            if ($rc !== 0) throw new RuntimeException("redis scan 失败 rc=$rc ($pat)");
            return array_filter($out);
        };
        foreach ($scan() as $rk) {
            exec("$REDIS_CLI del " . escapeshellarg($rk) . " >/dev/null 2>&1", $o, $rc);
            if ($rc !== 0) throw new RuntimeException("redis del 失败 rc=$rc ($rk)");
        }
        if ($scan()) throw new RuntimeException("Redis 键未删净: $pat"); // 抛出计入 cleanup-fail
    }
    return true;
});

// eb_cache 全表快照:getDbCache 在任意一次读取时都会删过期行/插默认行,只能整表精确还原
$cacheSnap = $pdo->query("select `key`,`result`,`expire_time`,`add_time` from {$PREFIX}cache")->fetchAll(PDO::FETCH_ASSOC);
on_cleanup('还原 eb_cache 全表', function () use ($pdo, $PREFIX, $cacheSnap) {
    // 该表无 key 唯一索引不能 upsert;事务内清空+插回,失败自动回滚不留半还原态
    $pdo->beginTransaction();
    try {
        $pdo->exec("delete from {$PREFIX}cache");
        $ins = $pdo->prepare("insert into {$PREFIX}cache (`key`,`result`,`expire_time`,`add_time`) values (?,?,?,?)");
        foreach ($cacheSnap as $row) $ins->execute([$row['key'], $row['result'], $row['expire_time'], $row['add_time']]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return true;
});

// 通用兜底:按唯一前缀清扫本次运行可能落下的所有行(覆盖"写入成功但取 id 抛异常"的登记空窗)
on_cleanup("通用前缀清扫({$T}%)", function () use ($pdo, $PREFIX, $T, $ROOT) {
    $like = $T . '%';
    // 附件先删物理文件再删行(realpath 限定 public/uploads 内),避免磁盘孤儿
    $sel = $pdo->prepare("select att_dir from {$PREFIX}system_attachment where real_name like ?");
    $sel->execute([$like]);
    $uploadsRoot = realpath($ROOT . '/public/uploads');
    foreach ($sel->fetchAll(PDO::FETCH_COLUMN) as $dir) {
        $real = realpath($ROOT . '/public' . $dir);
        if ($real && $uploadsRoot && str_starts_with($real, $uploadsRoot . DIRECTORY_SEPARATOR)) {
            if (!@unlink($real) && file_exists($real)) throw new RuntimeException("附件物理文件删除失败: $real");
        }
    }
    foreach ([
        ['chat_user_label_assist', "label_id in (select id from {$PREFIX}chat_user_label where label like ?)"],
        ['chat_user_label', 'label like ?'], ['chat_user_group', 'group_name like ?'],
        ['chat_user', 'nickname like ?'], ['category', 'name like ?'],
        ['chat_service_speechcraft', 'title like ?'], ['chat_auto_reply', 'keyword like ?'],
        ['chat_service', 'account like ?'], ['chat_service_feedback', 'rela_name like ?'],
        ['application', 'name like ?'], ['system_role', 'role_name like ?'],
        ['system_admin', 'account like ? and level > 0'], ['system_menus', 'menu_name like ?'],
        ['system_config', 'menu_name like ?'], ['system_config_tab', 'eng_title like ?'],
        ['system_group_data', "gid in (select id from {$PREFIX}system_group where config_name like ?)"],
        ['system_group', 'config_name like ?'],
        ['system_attachment', 'real_name like ?'], ['system_attachment_category', 'name like ?'],
    ] as [$table, $where]) {
        $pdo->prepare("delete from {$PREFIX}{$table} where $where")->execute([$like]);
    }
    return true;
});

try { // 主流程;清理在 finally 与 shutdown 双重兜底

// ============================= 未鉴权 =============================
check('GET api/admin/login/info', req('GET', 'api/admin/login/info'));
$captcha = check('GET api/admin/captcha_pro', req('GET', 'api/admin/captcha_pro'));
check('GET api/admin/index (Test调试页)', req('GET', 'api/admin/index'), 200, ['html' => true]);
$ruleHtml = check('GET api/admin/r (路由列表页)', req('GET', 'api/admin/r'), 200, ['html' => true]);
// real_name 保留断言:资源路由的 option(real_name) 置于 except 之后,须仍能落到规则上(协议配套元数据)
if (is_string($ruleHtml) && str_contains($ruleHtml, '获取应用列表接口')) { $pass++; echo "PASS  资源路由 real_name 保留(app index)\n"; }
else { $fail++; echo "FAIL  资源路由 real_name 丢失(except 链首修复的副作用回归)\n"; }
check('GET api/admin/download (已知死路由)', req('GET', 'api/admin/download'), 200, ['dead' => 'GET api/admin/download']);
check('POST api/admin/login 错误验证码被拒', req('POST', 'api/admin/login', ['account' => $ACCOUNT, 'pwd' => $PWD, 'imgcode' => '0000', 'key' => 'bad']), 400);

// MISS 路由:未知路径 404
[, , $http404] = req('GET', 'api/admin/definitely/not/exists');
if ($http404 === 404) { $pass++; echo "PASS  MISS 路由未知路径 404\n"; } else { $fail++; echo "FAIL  MISS 路由 (http=$http404, want 404)\n"; }

// ============================= 登录(复用上面的验证码,不留多余 captcha 键) =============================
$key = $captcha->key ?? '';
if (!$key) { fwrite(STDERR, "验证码接口未返回 key,中止\n"); exit(1); }
$matches = array_filter(explode("\n", shell_exec("$REDIS_CLI --scan --pattern '*captcha_record_*' 2>/dev/null") ?: ''), fn($k) => str_contains($k, "captcha_record_$key"));
if (count($matches) !== 1) { fwrite(STDERR, "captcha_record 键匹配数=" . count($matches) . "(期望1),中止\n"); exit(1); }
$code = trim((string)shell_exec("$REDIS_CLI get " . escapeshellarg(array_values($matches)[0])));
$unser = @unserialize($code);
if ($unser !== false) $code = $unser;
$login = check('POST api/admin/login 真实登录', req('POST', 'api/admin/login', ['account' => $ACCOUNT, 'pwd' => $PWD, 'imgcode' => $code, 'key' => $key]));
$TOKEN = $login->token ?? '';
if (!$TOKEN) { fwrite(STDERR, "登录未返回 token,中止\n"); exit(1); }

// ============================= 只读 GET 全覆盖 =============================
$gets = [
    'api/admin/logo', 'api/admin/jnotice', 'api/admin/menusList',
    'api/admin/chart', 'api/admin/chart/sum',
    'api/admin/app',
    'api/admin/chat/kefu', 'api/admin/chat/kefu/add',
    'api/admin/chat/reply',
    'api/admin/chat/speechcraft', 'api/admin/chat/speechcraft/create',
    'api/admin/chat/speechcraftcate', 'api/admin/chat/speechcraftcate/create',
    'api/admin/chat/feedback',
    'api/admin/user/index', 'api/admin/user/user_label', 'api/admin/user/label/all', 'api/admin/user/group/all',
    'api/admin/user/label/cate', 'api/admin/user/label/cate/create',
    'api/admin/user/label', 'api/admin/user/label/create',
    'api/admin/user/group', 'api/admin/user/group/create',
    'api/admin/file/file', 'api/admin/file/category', 'api/admin/file/category/create?id=0',
    'api/admin/system/log', 'api/admin/system/log/search_admin',
    'api/admin/setting/info', 'api/admin/setting/role', 'api/admin/setting/role/create',
    'api/admin/setting/group_all',
    'api/admin/setting/get_kf_adv', 'api/admin/setting/get_user_agreement', 'api/admin/setting/ruleList',
    'api/admin/setting/group',
    'api/admin/setting/config_class', 'api/admin/setting/config_class/create',
    'api/admin/setting/config/header_basics', 'api/admin/setting/config/edit_basics',
    'api/admin/setting/menus', 'api/admin/setting/menus/create',
    'api/admin/setting/admin', 'api/admin/setting/admin/create',
];
foreach ($gets as $g) check("GET $g", req('GET', $g));

// 存量死路由/存量致命(带 token 后如实调用一次,按冻结特征断言)
check('GET file/file/move (已知死路由)', req('GET', 'api/admin/file/file/move'), 200, ['dead' => 'GET api/admin/file/file/move']);
check('GET setting/group/create (存量空方法)', req('GET', 'api/admin/setting/group/create'), 200, ['dead' => 'GET api/admin/setting/group/create']);
check('GET app/create 表单(#27 修复后应 200)', req('GET', 'api/admin/app/create'));

// ============================= CRUD 闭环 =============================
$appid = $pdo->query("select appid from {$PREFIX}application limit 1")->fetchColumn();

// 专属测试用户(不动存量用户:头像/昵称修改会联动改写 chat_service_record,无法原值回写)
$stmt = $pdo->prepare("select coalesce(max(uid),0)+1 from {$PREFIX}chat_user where appid=?");
$stmt->execute([$appid]);
$newUid = (int)$stmt->fetchColumn();
$stmt = $pdo->prepare("insert into {$PREFIX}chat_user (uid,group_id,nickname,remark_nickname,openid,avatar,phone,last_ip,appid,remarks,is_delete,is_kefu,is_tourist,type,sex,online,version) values (?,0,?,'','','',?,'',?,'',0,0,0,0,0,0,'')");
$stmt->execute([$newUid, "{$T}用户", '198' . substr((string)crc32($T . 'u'), 0, 8), $appid]);
$uid = (int)$pdo->lastInsertId();
on_cleanup('删除专属测试用户', function () use ($pdo, $PREFIX, $uid) {
    $s = $pdo->prepare("delete from {$PREFIX}chat_user where id=?"); $s->execute([$uid]); return $s->rowCount();
});

// -- A. 附件分类 + 上传 --
check('POST file/category 建分类', req('POST', 'api/admin/file/category', ['pid' => 0, 'name' => "{$T}分类"]));
$cateId = (int)$pdo->query("select id from {$PREFIX}system_attachment_category where name='{$T}分类'")->fetchColumn();
on_cleanup('附件分类 PDO 兜底', function () use ($pdo, $PREFIX, $cateId) {
    $s = $pdo->prepare("delete from {$PREFIX}system_attachment_category where id=?"); $s->execute([$cateId]); return $s->rowCount();
});
on_cleanup('删除附件分类', fn() => req('DELETE', "api/admin/file/category/$cateId"));
check('GET file/category/:id read (存量缺方法)', req('GET', "api/admin/file/category/$cateId"), 200, ['dead' => 'GET api/admin/file/category/:id']);
check('GET file/category/:id/edit', req('GET', "api/admin/file/category/$cateId/edit"));
check('PUT file/category/:id update', req('PUT', "api/admin/file/category/$cateId", ['pid' => 0, 'name' => "{$T}分类2"]));

$png = sys_get_temp_dir() . "/{$T}.png";
$im = imagecreatetruecolor(2, 2); imagepng($im, $png); imagedestroy($im);
on_cleanup('删除临时 PNG', fn() => @unlink($png));
check('POST file/upload/1 本地上传', req('POST', 'api/admin/file/upload/1', ['pid' => $cateId, 'file' => new CURLFile($png, 'image/png', "{$T}.png")], ['multipart' => true]));
$att = $pdo->query("select att_id, att_dir from {$PREFIX}system_attachment where real_name='{$T}.png'")->fetch(PDO::FETCH_ASSOC);
if ($att) {
    $attId = (int)$att['att_id'];
    on_cleanup('附件 PDO+文件兜底', function () use ($pdo, $PREFIX, $attId, $ROOT, $att) {
        $s = $pdo->prepare("delete from {$PREFIX}system_attachment where att_id=?"); $s->execute([$attId]);
        $f = $ROOT . '/public' . $att['att_dir'];
        if (!@unlink($f) && file_exists($f)) throw new RuntimeException("附件物理文件删除失败: $f");
        return true;
    });
    check('PUT file/file/update/:id 改名', req('PUT', "api/admin/file/file/update/$attId", ['real_name' => "{$T}2.png"]));
    check('PUT file/file/do_move 移动分类', req('PUT', 'api/admin/file/file/do_move', ['pid' => 0, 'images' => (string)$attId]));
    check('POST file/file/delete 删除附件', req('POST', 'api/admin/file/file/delete', ['ids' => (string)$attId]));
    // 附件服务会吞物理删除异常,单独断言磁盘文件确已删除
    $physical = $ROOT . '/public' . $att['att_dir'];
    if (!file_exists($physical)) { $pass++; echo "PASS  附件物理文件已删除\n"; }
    else { $fail++; echo "FAIL  附件物理文件残留: $physical\n"; }
} else { $fail++; echo "FAIL  上传后未在附件表找到记录(上传未落库)\n"; }

// -- B. 用户标签分类 + 标签 + 批量打标 --
check('POST user/label/cate 建标签分类', req('POST', 'api/admin/user/label/cate', ['name' => "{$T}标签分类", 'sort' => 0]));
$labelCateId = (int)$pdo->query("select id from {$PREFIX}category where name='{$T}标签分类'")->fetchColumn();
on_cleanup('标签分类 PDO 兜底', function () use ($pdo, $PREFIX, $labelCateId) {
    $s = $pdo->prepare("delete from {$PREFIX}category where id=?"); $s->execute([$labelCateId]); return true;
});
on_cleanup('删除标签分类', fn() => req('DELETE', "api/admin/user/label/cate/$labelCateId"));
check('GET user/label/cate/:id/edit', req('GET', "api/admin/user/label/cate/$labelCateId/edit"));
check('PUT user/label/cate/:id', req('PUT', "api/admin/user/label/cate/$labelCateId", ['name' => "{$T}标签分类2", 'sort' => 1]));

check('POST user/label 建标签', req('POST', 'api/admin/user/label', ['cate_id' => $labelCateId, 'label' => "{$T}标签"]));
$labelId = (int)$pdo->query("select id from {$PREFIX}chat_user_label where label='{$T}标签'")->fetchColumn();
on_cleanup('标签与打标关联 PDO 兜底', function () use ($pdo, $PREFIX, $labelId) {
    $pdo->prepare("delete from {$PREFIX}chat_user_label_assist where label_id=?")->execute([$labelId]);
    $pdo->prepare("delete from {$PREFIX}chat_user_label where id=?")->execute([$labelId]);
    return true;
});
on_cleanup('删除标签', fn() => req('DELETE', "api/admin/user/label/$labelId"));
check('GET user/label/:id/edit', req('GET', "api/admin/user/label/$labelId/edit"));
check('PUT user/label/:id', req('PUT', "api/admin/user/label/$labelId", ['cate_id' => $labelCateId, 'label' => "{$T}标签2"]));
check('PUT user/batch/label 打标', req('PUT', 'api/admin/user/batch/label', ['ids' => [$uid], 'label_id' => [$labelId], 'un_label_id' => []]));
check('PUT user/batch/label 取消打标', req('PUT', 'api/admin/user/batch/label', ['ids' => [$uid], 'label_id' => [], 'un_label_id' => [$labelId]]));

// -- C. 用户分组 + 批量分组(专属测试用户,随用户一起删除) --
check('POST user/group 建分组', req('POST', 'api/admin/user/group', ['group_name' => "{$T}分组"]));
$groupId = (int)$pdo->query("select id from {$PREFIX}chat_user_group where group_name='{$T}分组'")->fetchColumn();
on_cleanup('用户分组 PDO 兜底', function () use ($pdo, $PREFIX, $groupId) {
    $s = $pdo->prepare("delete from {$PREFIX}chat_user_group where id=?"); $s->execute([$groupId]); return true;
});
// 存量怪癖:Group::delete 从查询参数取 id(getMore),不读路由段
on_cleanup('删除用户分组', fn() => req('DELETE', "api/admin/user/group/$groupId?id=$groupId"));
check('GET user/group/:id/edit', req('GET', "api/admin/user/group/$groupId/edit"));
check('PUT user/group/:id', req('PUT', "api/admin/user/group/$groupId", ['group_name' => "{$T}分组2"]));
check('PUT user/batch/group 批量分组', req('PUT', 'api/admin/user/batch/group', ['ids' => [$uid], 'group_id' => $groupId]));
// LIFO:先把测试用户摘出分组,再轮到上面的删除分组(分组下有用户时删除会被业务拒绝)
on_cleanup('重置测试用户分组', function () use ($pdo, $PREFIX, $uid) {
    $pdo->prepare("update {$PREFIX}chat_user set group_id=0 where id=?")->execute([$uid]); return true;
});

// -- D. 用户编辑(专属测试用户) --
check('GET user/edit/:id', req('GET', "api/admin/user/edit/$uid"));
check('PUT user/update/:id', req('PUT', "api/admin/user/update/$uid", [
    'avatar' => '/statics/system/head_pic.png', 'nickname' => "{$T}用户2",
    'group_id' => $groupId, 'remarks' => '冒烟', 'remark_nickname' => "{$T}备注", 'phone' => '',
]));

// -- E. 话术分类 + 话术 --
check('POST chat/speechcraftcate', req('POST', 'api/admin/chat/speechcraftcate', ['name' => "{$T}话术分类", 'sort' => 0]));
$scCateId = (int)$pdo->query("select id from {$PREFIX}category where name='{$T}话术分类'")->fetchColumn();
on_cleanup('话术分类 PDO 兜底', function () use ($pdo, $PREFIX, $scCateId) {
    $s = $pdo->prepare("delete from {$PREFIX}category where id=?"); $s->execute([$scCateId]); return true;
});
on_cleanup('删除话术分类', fn() => req('DELETE', "api/admin/chat/speechcraftcate/$scCateId"));
check('GET chat/speechcraftcate/:id read', req('GET', "api/admin/chat/speechcraftcate/$scCateId"));
check('GET chat/speechcraftcate/:id/edit', req('GET', "api/admin/chat/speechcraftcate/$scCateId/edit"));
check('PUT chat/speechcraftcate/:id', req('PUT', "api/admin/chat/speechcraftcate/$scCateId", ['name' => "{$T}话术分类2", 'sort' => 1]));

check('POST chat/speechcraft', req('POST', 'api/admin/chat/speechcraft', ['title' => "{$T}话术", 'message' => "{$T}话术内容", 'cate_id' => $scCateId, 'sort' => 0]));
$scId = (int)$pdo->query("select id from {$PREFIX}chat_service_speechcraft where title='{$T}话术'")->fetchColumn();
on_cleanup('话术 PDO 兜底', function () use ($pdo, $PREFIX, $scId) {
    $s = $pdo->prepare("delete from {$PREFIX}chat_service_speechcraft where id=?"); $s->execute([$scId]); return true;
});
on_cleanup('删除话术', fn() => req('DELETE', "api/admin/chat/speechcraft/$scId"));
check('GET chat/speechcraft/:id read', req('GET', "api/admin/chat/speechcraft/$scId"));
check('GET chat/speechcraft/:id/edit', req('GET', "api/admin/chat/speechcraft/$scId/edit"));
check('PUT chat/speechcraft/:id', req('PUT', "api/admin/chat/speechcraft/$scId", ['title' => "{$T}话术2", 'message' => "{$T}话术内容2", 'cate_id' => $scCateId, 'sort' => 1]));

// -- F. 自动回复 --
check('GET chat/reply/0 表单', req('GET', 'api/admin/chat/reply/0?appid=' . $appid));
check('POST chat/reply/0 新建', req('POST', 'api/admin/chat/reply/0', ['keyword' => "{$T}关键词", 'content' => "{$T}回复", 'user_id' => '', 'appid' => $appid, 'sort' => 0]));
$replyId = (int)$pdo->query("select id from {$PREFIX}chat_auto_reply where keyword='{$T}关键词'")->fetchColumn();
on_cleanup('自动回复 PDO 兜底', function () use ($pdo, $PREFIX, $replyId) {
    $s = $pdo->prepare("delete from {$PREFIX}chat_auto_reply where id=?"); $s->execute([$replyId]); return true;
});
check('POST chat/reply/:id 修改', req('POST', "api/admin/chat/reply/$replyId", ['keyword' => "{$T}关键词2", 'content' => "{$T}回复2", 'user_id' => '', 'appid' => $appid, 'sort' => 1]));
check('DELETE chat/reply/:id', req('DELETE', "api/admin/chat/reply/$replyId"));

// -- G. 应用 --
check('POST app 建应用', req('POST', 'api/admin/app', ['icon' => '/statics/system/logo.png', 'name' => "{$T}应用", 'introduce' => '冒烟测试']));
$testAppId = (int)$pdo->query("select id from {$PREFIX}application where name='{$T}应用'")->fetchColumn();
on_cleanup('硬删应用残留行(API 为软删)', function () use ($pdo, $PREFIX, $testAppId) {
    $s = $pdo->prepare("delete from {$PREFIX}application where id=?"); $s->execute([$testAppId]); return true;
});
on_cleanup('删除应用', fn() => req('DELETE', "api/admin/app/$testAppId"));
$editForm = check('GET app/:id/edit 表单(#27 修复后应 200)', req('GET', "api/admin/app/$testAppId/edit"));
// #27 回归收紧:编辑表单须预填该应用的真实 icon(修复前取不存在的 value 键必 400,退一步也可能预填空值)
assert_true('edit 表单预填 icon 值(#27)', str_contains(json_encode($editForm, JSON_UNESCAPED_SLASHES), '/statics/system/logo.png'), mb_substr(json_encode($editForm, JSON_UNESCAPED_SLASHES), 0, 120));

// except(['read']) 资源的 read 路由必须 404(TP8 ResourceRegister 提前注册曾使其复活,本票修复)
foreach ([
    "api/admin/app/$testAppId", "api/admin/user/label/$labelId", "api/admin/user/label/cate/$labelCateId",
    "api/admin/user/group/$groupId", "api/admin/setting/admin/1", "api/admin/setting/config/999999",
] as $p404) {
    [, , $h] = req('GET', $p404);
    if ($h === 404) { $pass++; echo "PASS  GET $p404 → 404(read 已排除)\n"; }
    else { $fail++; echo "FAIL  GET $p404 (http=$h, want 404 — except(read) 未生效)\n"; }
}
check('PUT app/:id', req('PUT', "api/admin/app/$testAppId", ['icon' => '/statics/system/logo.png', 'name' => "{$T}应用2", 'introduce' => '冒烟测试2']));
check('PUT app/reset/:id 重置token', req('PUT', "api/admin/app/reset/$testAppId"));

// -- H. 客服(黄金链路3 API 面) --
$kfPhone = '199' . substr((string)crc32($T), 0, 8);
on_cleanup('清理客服联动用户', function () use ($pdo, $PREFIX, $kfPhone) {
    $s = $pdo->prepare("delete from {$PREFIX}chat_user where phone=?"); $s->execute([$kfPhone]); return true;
});
check('POST chat/kefu 建客服', req('POST', 'api/admin/chat/kefu', [
    'appid' => $appid, 'avatar' => '/statics/system/head_pic.png', 'customer' => 1, 'notify' => 1,
    'phone' => $kfPhone, 'account' => "{$T}kf", 'password' => 'smoke123', 'true_password' => 'smoke123',
    'nickname' => "{$T}客服", 'auto_reply' => 0, 'welcome_words' => '您好', 'status' => 1,
]));
$kfId = (int)$pdo->query("select id from {$PREFIX}chat_service where account='{$T}kf'")->fetchColumn();
on_cleanup('客服 PDO 兜底', function () use ($pdo, $PREFIX, $kfId) {
    $s = $pdo->prepare("delete from {$PREFIX}chat_service where id=?"); $s->execute([$kfId]); return true;
});
on_cleanup('删除客服', fn() => req('DELETE', "api/admin/chat/kefu/$kfId"));
check('GET chat/kefu/:id/edit', req('GET', "api/admin/chat/kefu/$kfId/edit"));
check('PUT chat/kefu/:id 改客服', req('PUT', "api/admin/chat/kefu/$kfId", [
    'appid' => $appid, 'avatar' => '/statics/system/head_pic.png', 'nickname' => "{$T}客服2",
    'account' => "{$T}kf", 'phone' => $kfPhone, 'status' => 1, 'notify' => 1, 'customer' => 1,
    'password' => '', 'auto_reply' => 0, 'welcome_words' => '您好2', 'true_password' => '',
]));
check('PUT chat/kefu/set_status 停用', req('PUT', "api/admin/chat/kefu/set_status/$kfId/0"));
check('PUT chat/kefu/set_status 启用', req('PUT', "api/admin/chat/kefu/set_status/$kfId/1"));
check('GET chat/kefu/record/:id 聊天记录', req('GET', "api/admin/chat/kefu/record/$kfId"));
$kfLogin = check('GET chat/kefu/login/:id 客服登录', req('GET', "api/admin/chat/kefu/login/$kfId"));
$kfToken = is_object($kfLogin) ? ($kfLogin->token ?? ($kfLogin->tokenInfo->token ?? null)) : null; // 客服令牌桶收尾用
check('GET chat/kefu/chat_list 查看对话', req('GET', "api/admin/chat/kefu/chat_list?id=$uid&to_user_id=$uid"));

// -- I. 角色 + 管理员 --
$menuIds = $pdo->query("select id from {$PREFIX}system_menus limit 2")->fetchAll(PDO::FETCH_COLUMN);
check('POST setting/role/0 建角色', req('POST', 'api/admin/setting/role/0', ['role_name' => "{$T}角色", 'status' => 1, 'checked_menus' => array_map('intval', $menuIds)]));
$roleId = (int)$pdo->query("select id from {$PREFIX}system_role where role_name='{$T}角色'")->fetchColumn();
on_cleanup('角色 PDO 兜底', function () use ($pdo, $PREFIX, $roleId) {
    $s = $pdo->prepare("delete from {$PREFIX}system_role where id=?"); $s->execute([$roleId]); return true;
});
on_cleanup('删除角色', fn() => req('DELETE', "api/admin/setting/role/$roleId"));
check('GET setting/role/:id/edit', req('GET', "api/admin/setting/role/$roleId/edit"));
check('POST setting/role/:id 改角色', req('POST', "api/admin/setting/role/$roleId", ['role_name' => "{$T}角色2", 'status' => 1, 'checked_menus' => array_map('intval', $menuIds)]));
check('PUT setting/role/set_status', req('PUT', "api/admin/setting/role/set_status/$roleId/1"));

check('POST setting/admin 建管理员', req('POST', 'api/admin/setting/admin', ['account' => "{$T}admin", 'pwd' => 'smoke123456', 'conf_pwd' => 'smoke123456', 'real_name' => "{$T}管理员", 'roles' => [$roleId], 'status' => 1]));
$adminId = (int)$pdo->query("select id from {$PREFIX}system_admin where account='{$T}admin'")->fetchColumn();
on_cleanup('硬删管理员残留行(API 为软删)', function () use ($pdo, $PREFIX, $adminId) {
    $s = $pdo->prepare("delete from {$PREFIX}system_admin where id=?"); $s->execute([$adminId]); return true;
});
on_cleanup('删除管理员(软删)', fn() => req('DELETE', "api/admin/setting/admin/$adminId"));
check('GET setting/admin/:id/edit', req('GET', "api/admin/setting/admin/$adminId/edit"));
check('PUT setting/admin/:id', req('PUT', "api/admin/setting/admin/$adminId", ['account' => "{$T}admin", 'pwd' => '', 'conf_pwd' => '', 'real_name' => "{$T}管理员2", 'roles' => [$roleId], 'status' => 1]));
check('PUT setting/set_status 管理员停用', req('PUT', "api/admin/setting/set_status/$adminId/0"));
check('PUT setting/update_admin 空密码走业务拒绝', req('PUT', 'api/admin/setting/update_admin', ['real_name' => "{$T}x", 'head_pic' => '', 'pwd' => '', 'new_pwd' => '', 'conf_pwd' => '']), 400);

// -- J. 菜单 --
check('POST setting/menus 建菜单', req('POST', 'api/admin/setting/menus', [
    'menu_name' => "{$T}菜单", 'controller' => 'Test', 'module' => 'admin', 'action' => 'index', 'params' => '',
    'icon' => '', 'menu_path' => "/{$T}", 'api_url' => $T, 'methods' => 'GET', 'unique_auth' => $T,
    'path' => [], 'sort' => 0, 'pid' => 0, 'is_header' => 0, 'header' => '', 'auth_type' => 2, 'access' => 1, 'is_show' => 0, 'is_show_path' => 0,
]));
$menuId = (int)$pdo->query("select id from {$PREFIX}system_menus where menu_name='{$T}菜单'")->fetchColumn();
on_cleanup('菜单 PDO 兜底', function () use ($pdo, $PREFIX, $menuId) {
    $s = $pdo->prepare("delete from {$PREFIX}system_menus where id=?"); $s->execute([$menuId]); return true;
});
on_cleanup('删除菜单', fn() => req('DELETE', "api/admin/setting/menus/$menuId"));
check('GET setting/menus/:id read', req('GET', "api/admin/setting/menus/$menuId"));
check('GET setting/menus/:id/edit', req('GET', "api/admin/setting/menus/$menuId/edit"));
check('PUT setting/menus/:id', req('PUT', "api/admin/setting/menus/$menuId", [
    'menu_name' => "{$T}菜单2", 'controller' => 'Test', 'module' => 'admin', 'action' => 'index', 'params' => '',
    'icon' => '', 'menu_path' => "/{$T}", 'api_url' => $T, 'methods' => 'GET', 'unique_auth' => $T,
    'path' => [], 'sort' => 0, 'pid' => 0, 'is_header' => 0, 'header' => '', 'auth_type' => 2, 'access' => 1, 'is_show' => 0, 'is_show_path' => 0,
]));
check('PUT setting/menus/show/:id', req('PUT', "api/admin/setting/menus/show/$menuId", ['is_show' => 1]));

// -- K. 配置分类 + 配置 + 基础配置回写 --
check('POST setting/config_class', req('POST', 'api/admin/setting/config_class', ['eng_title' => "{$T}_tab", 'status' => 1, 'title' => "{$T}配置分类", 'icon' => 'ios-settings', 'type' => 0, 'sort' => 0, 'pid' => 0]));
$tabId = (int)$pdo->query("select id from {$PREFIX}system_config_tab where eng_title='{$T}_tab'")->fetchColumn();
on_cleanup('配置分类 PDO 兜底', function () use ($pdo, $PREFIX, $tabId) {
    $s = $pdo->prepare("delete from {$PREFIX}system_config_tab where id=?"); $s->execute([$tabId]); return true;
});
on_cleanup('删除配置分类', fn() => req('DELETE', "api/admin/setting/config_class/$tabId"));
check('GET setting/config_class/:id read (存量空方法)', req('GET', "api/admin/setting/config_class/$tabId"), 200, ['dead' => 'GET api/admin/setting/config_class/:id']);
check('GET setting/config_class/:id/edit', req('GET', "api/admin/setting/config_class/$tabId/edit"));
check('PUT setting/config_class/:id', req('PUT', "api/admin/setting/config_class/$tabId", ['title' => "{$T}配置分类2", 'status' => 1, 'eng_title' => "{$T}_tab", 'icon' => 'ios-settings', 'type' => 0, 'sort' => 0, 'pid' => 0]));
check('PUT config_class/set_status', req('PUT', "api/admin/setting/config_class/set_status/$tabId/1"));

check('GET setting/config?tab_id 配置列表', req('GET', "api/admin/setting/config?tab_id=$tabId"));
check('GET setting/config/create 表单', req('GET', "api/admin/setting/config/create?type=0&tab_id=$tabId"));
check('POST setting/config 建配置', req('POST', 'api/admin/setting/config', [
    'menu_name' => "{$T}_config", 'type' => 'text', 'input_type' => 'input', 'config_tab_id' => $tabId,
    'parameter' => '', 'upload_type' => '', 'required' => '', 'width' => 100, 'high' => 0,
    'value' => "{$T}值", 'info' => "{$T}配置", 'desc' => '冒烟', 'sort' => 0, 'status' => 1,
]));
$configId = (int)$pdo->query("select id from {$PREFIX}system_config where menu_name='{$T}_config'")->fetchColumn();
on_cleanup('配置 PDO 兜底', function () use ($pdo, $PREFIX, $configId) {
    $s = $pdo->prepare("delete from {$PREFIX}system_config where id=?"); $s->execute([$configId]); return true;
});
on_cleanup('删除配置', fn() => req('DELETE', "api/admin/setting/config/$configId"));
check('GET setting/config/:id/edit', req('GET', "api/admin/setting/config/$configId/edit"));
check('PUT setting/config/:id', req('PUT', "api/admin/setting/config/$configId", ['status' => 1, 'info' => "{$T}配置2", 'desc' => '冒烟2', 'sort' => 0, 'config_tab_id' => $tabId, 'required' => '', 'parameter' => '', 'value' => "{$T}值2", 'upload_type' => '', 'input_type' => 'input']));
check('PUT config/set_status', req('PUT', "api/admin/setting/config/set_status/$configId/1"));
check('POST config/upload (已知死路由)', req('POST', 'api/admin/setting/config/upload', ['file' => 'x']), 200, ['dead' => 'POST api/admin/setting/config/upload']);

// save_basics:从 edit_basics 取第一个字段现值原样回写(同 key 同值,仅触发 update 路径)
$basics = check('GET config/edit_basics(取现值)', req('GET', 'api/admin/setting/config/edit_basics'));
$rules = $basics->rules ?? ($basics ?? []);
$field = null; $value = null;
foreach ((array)$rules as $r) {
    if (isset($r->field) && property_exists($r, 'value') && is_scalar($r->value ?? null)) { $field = $r->field; $value = $r->value; break; }
}
if ($field !== null) {
    check("POST config/save_basics 原值回写($field)", req('POST', 'api/admin/setting/config/save_basics', [$field => $value]));
} else { echo "SKIP  save_basics(edit_basics 无标量字段可回写)\n"; }

// -- L. 组合数据 + 子数据 + 广告/协议(eb_cache 行快照精确还原) --
// typelist 为嵌套结构:每字段项的 name/type/title/description/param 均为 {value,placeholder} 对象
$typelist = [[
    'name' => ['value' => "{$T}字段", 'placeholder' => '字段名称'],
    'type' => ['value' => 'input', 'placeholder' => '字段类型'],
    'title' => ['value' => "{$T}_field", 'placeholder' => '字段标题'],
    'description' => ['value' => '冒烟描述', 'placeholder' => '字段描述'],
    'param' => ['value' => '', 'placeholder' => '参数'], // Group::read 依赖 param 键存在
]];
check('POST setting/group 建数据组', req('POST', 'api/admin/setting/group', ['name' => "{$T}数据组", 'config_name' => "{$T}_group", 'cate_id' => 0, 'info' => '冒烟', 'typelist' => $typelist]));
$gid = (int)$pdo->query("select id from {$PREFIX}system_group where config_name='{$T}_group'")->fetchColumn();
on_cleanup('数据组 PDO 兜底', function () use ($pdo, $PREFIX, $gid) {
    $s = $pdo->prepare("delete from {$PREFIX}system_group where id=?"); $s->execute([$gid]); return true;
});
on_cleanup('删除数据组', fn() => req('DELETE', "api/admin/setting/group/$gid"));
check('GET setting/group/:id read', req('GET', "api/admin/setting/group/$gid"));
check('GET setting/group/:id/edit (存量空方法)', req('GET', "api/admin/setting/group/$gid/edit"), 200, ['dead' => 'GET api/admin/setting/group/:id/edit']);
check('PUT setting/group/:id', req('PUT', "api/admin/setting/group/$gid", ['name' => "{$T}数据组2", 'config_name' => "{$T}_group", 'cate_id' => 0, 'info' => '冒烟2', 'typelist' => $typelist]));
check('GET setting/group_data/header?gid', req('GET', "api/admin/setting/group_data/header?gid=$gid"));
check('GET setting/group_data?gid', req('GET', "api/admin/setting/group_data?gid=$gid"));
check('GET setting/group_data/create?gid', req('GET', "api/admin/setting/group_data/create?gid=$gid"));
check('POST setting/group_data', req('POST', 'api/admin/setting/group_data', ['gid' => $gid, "{$T}_field" => '冒烟值', 'sort' => 0, 'status' => 1]));
$gdId = (int)$pdo->query("select id from {$PREFIX}system_group_data where gid=$gid")->fetchColumn();
on_cleanup('组合子数据 PDO 兜底', function () use ($pdo, $PREFIX, $gdId) {
    $s = $pdo->prepare("delete from {$PREFIX}system_group_data where id=?"); $s->execute([$gdId]); return true;
});
on_cleanup('删除组合子数据', fn() => req('DELETE', "api/admin/setting/group_data/$gdId"));
check('GET setting/group_data/:id read (存量空方法)', req('GET', "api/admin/setting/group_data/$gdId"), 200, ['dead' => 'GET api/admin/setting/group_data/:id']);
check('GET setting/group_data/:id/edit', req('GET', "api/admin/setting/group_data/$gdId/edit?gid=$gid"));
check('PUT setting/group_data/:id', req('PUT', "api/admin/setting/group_data/$gdId", ['gid' => $gid, "{$T}_field" => '冒烟值2', 'sort' => 0, 'status' => 1]));
check('PUT group_data/set_status', req('PUT', "api/admin/setting/group_data/set_status/$gdId/1"));

// 广告/协议:eb_cache 副作用已由预飞行全表快照覆盖,这里只做原值回写走 update 路径
$adv = check('GET get_kf_adv(现值)', req('GET', 'api/admin/setting/get_kf_adv'));
check('POST set_kf_adv 原值回写', req('POST', 'api/admin/setting/set_kf_adv', ['content' => $adv->content ?? '']));
$agree = check('GET get_user_agreement(现值)', req('GET', 'api/admin/setting/get_user_agreement'));
check('POST set_user_agreement 原值回写', req('POST', 'api/admin/setting/set_user_agreement', ['content' => $agree->content ?? '']));

// -- M. 反馈(SQL 种一行 → API 改/删) --
$stmt = $pdo->prepare("insert into {$PREFIX}chat_service_feedback (user_id,rela_name,phone,content,make,status,add_time,appid) values (0,?,?,?,'',0,?,?)");
$stmt->execute([$T, '13800000000', "{$T}反馈", time(), $appid]);
$fbId = (int)$pdo->lastInsertId();
on_cleanup('反馈 PDO 兜底', function () use ($pdo, $PREFIX, $fbId) {
    $s = $pdo->prepare("delete from {$PREFIX}chat_service_feedback where id=?"); $s->execute([$fbId]); return true;
});
check('GET chat/feedback/:id/edit', req('GET', "api/admin/chat/feedback/$fbId/edit"));
check('PUT chat/feedback/:id', req('PUT', "api/admin/chat/feedback/$fbId", ['make' => "{$T}备注", 'status' => 1]));
check('DELETE chat/feedback/:id', req('DELETE', "api/admin/chat/feedback/$fbId"));

// ============================= 登出(最后一个业务断言;外部状态由清理栈的收尾项处理) =============================
// 注:admin 侧 parseToken 只验 JWT 签名不查 Redis,登出不吊销令牌(存量语义),故不断言失效;
// 也因此 finally 中的 API 清理请求在 logout 之后仍可使用同一 token
check('GET setting/admin/logout', req('GET', 'api/admin/setting/admin/logout'));

} finally {
    run_cleanup();
}

// ============================= 路由面核对(冻结基线 + 覆盖率) =============================
echo "---- 路由面核对 ----\n";
exec('cd ' . escapeshellarg($ROOT) . ' && php think route:list 2>/dev/null', $routeOut, $routeRc);
@unlink($ROOT . '/runtime/route_list.php'); // route:list 顺带落的 runtime 文件,避免污染工作树
$actual = []; // "METHOD rule" => target
foreach ($routeOut as $line) {
    if (!preg_match('/^\|\s*(api\/admin\S*)\s*\|\s*(\S+)\s*\|\s*(\S+)\s*\|/', $line, $m)) continue;
    if (str_contains($m[1], '<MISS>')) continue;
    $actual[strtoupper($m[3]) . "\t" . $m[1]] = $m[2];
}
$uncovered = []; $baselineDrift = [];
if ($routeRc !== 0 || count($actual) < 100) {
    $baselineDrift[] = "route:list 执行失败或解析数异常 (rc=$routeRc, parsed=" . count($actual) . ")";
} else {
    // 与冻结基线(tests/admin-routes-baseline.tsv,= TP6 协议面)双向比对
    $baselineFile = __DIR__ . '/admin-routes-baseline.tsv';
    if (!is_file($baselineFile)) {
        $baselineDrift[] = "缺少冻结基线文件 $baselineFile";
    } else {
        $baseline = [];
        foreach (file($baselineFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            [$bm, $br, $bt] = explode("\t", $line);
            $baseline["$bm\t$br"] = $bt;
        }
        foreach ($baseline as $k => $t) {
            if (!isset($actual[$k])) $baselineDrift[] = "基线路由缺失: " . str_replace("\t", ' ', $k) . " → $t";
            elseif ($actual[$k] !== $t) $baselineDrift[] = "路由目标漂移: " . str_replace("\t", ' ', $k) . " $t → {$actual[$k]}";
        }
        foreach ($actual as $k => $t) {
            if (!isset($baseline[$k])) $baselineDrift[] = "基线外新增路由: " . str_replace("\t", ' ', $k) . " → $t";
        }
    }
    // 覆盖率:每条实际路由至少被调用一次
    foreach ($actual as $k => $t) {
        [$method, $rule] = explode("\t", $k);
        $rule2 = preg_replace(['/<[^>?]+\?>/', '/<[^>]+>/'], ['@@OPT@@', '@@REQ@@'], $rule);
        $regex = '#^' . str_replace(['@@OPT@@', '@@REQ@@'], ['(?:[^/]*)?', '[^/]+'], preg_quote($rule2, '#')) . '/?$#';
        foreach (explode('|', $method === '*' ? 'GET' : $method) as $mm) {
            $hit = false;
            foreach ($covered as $c) {
                [$cm, $cp] = explode(' ', $c, 2);
                if ($cm === $mm && preg_match($regex, rtrim($cp, '/'))) { $hit = true; break; }
            }
            if (!$hit) $uncovered[] = "$mm $rule";
        }
    }
}
foreach ($baselineDrift as $d) echo "DRIFT      $d\n";
foreach ($uncovered as $uc) echo "UNCOVERED  $uc\n";

// ============================= 汇总 =============================
echo "----\n";
foreach ($knownDead as $d) echo "KNOWN-DEAD  $d\n";
foreach ($fatal as $f) echo "FATAL  $f\n";
printf("smoke: %d passed, %d failed, %d fatal, %d known-dead, %d uncovered, %d drift, %d cleanup-fail\n",
    $pass, $fail, count($fatal), count($knownDead), count($uncovered), count($baselineDrift), $cleanupFail);
exit(($fail > 0 || $fatal || $uncovered || $baselineDrift || $cleanupFail > 0) ? 1 : 0);
