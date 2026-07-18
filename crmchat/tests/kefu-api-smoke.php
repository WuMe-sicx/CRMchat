#!/usr/bin/env php
<?php
/**
 * kefu 组 API 冒烟(issue #5):全部 api/kefu 路由实测调用,断言无 PHP 级致命错误、
 * 响应为冻结的 {status,msg[,data]} 信封(ADR-0002)、路由面与冻结基线一致。
 *
 * 用法: php tests/kefu-api-smoke.php [BASE_URL]
 * 前置: 服务已启动、redis-cli 可达应用同一 Redis、.env 已配置(读 DB 做种子/清理)
 * 守卫: 同 admin-api-smoke——BASE_URL 与 .env 数据库主机都必须是本地回环(SMOKE_DB_OK=1
 *       可放行远程库),flock 单实例锁;仍会向该库写入并清理测试数据——只在一次性/开发库运行。
 *       锁不约束应用服务进程本身:若冒烟期间有真实用户同时操作,eb_cache 全表还原与
 *       测试期缓存写入存在覆盖窗口——本脚本假定单用户开发库,不为并发真实操作设防(同 admin 票取舍)。
 * 注意: 必须指向多进程服务(swoole/nginx)。php -S 单线程服务器会在附件上传处自死锁——
 *       存量 BaseUpload::getFileHeaders 用 get_headers() 回环请求自身域名取文件头。
 *
 * 种子与零残留策略:
 *  - SQL 种两个专属客服(A 登录操作、B 作转接目标)与一个专属客户 C:各配 chat_user 行
 *    (remarks=SEED_MARK 标记)+ chat_service 行(account 前缀 smokekf 标记),结束整行删除;
 *    历史强杀残留的种子按标记在预飞行清扫;
 *  - PUT user/userInfo 会把 chat_service_record 中 to_user_id=<客服id> 的存量行昵称/头像
 *    连带改写(存量语义,kefuId 是 chat_service.id 而非 user_id):预飞行对命中行做
 *    nickname/avatar/update_time 快照,清理时按 id 精确还原;
 *  - PUT user/client 用空 client_id 调用:路由可达即覆盖,不落 client_id、不触发 uniPush 推送;
 *  - AutoBadge 队列任务(user/count、service/list 触发)由常驻 swoole 队列进程即压即消,
 *    种子客服 client_id 为空使任务提前返回;清理阶段轮询 *queues:CRMEB_CHAT* 确认排空;
 *  - eb_cache 在任何 HTTP 请求前全表快照(GET agreement 走 getDbCache,有插默认行/删过期行
 *    副作用),清理时事务内整表还原;
 *  - 标签/分组 SQL 种行,话术/分类/自动回复/反馈/投诉/聊天记录 API 自建自删或按 $T 前缀清扫;
 *  - PUT user/status/:C(拉黑)天然删除客户 C 及其消息,置于业务断言末尾;
 *  - Redis:两枚 JWT 令牌桶(md5(token))、扫码 key、start_uploads 计数器在清理栈内
 *    精确删除并复核;
 *  - 外部状态收尾注册进统一清理栈,正常与 shutdown 路径均执行;每条清理校验结果,
 *    失败计入退出码;SIGKILL 级强杀无法兜底(令牌桶/扫码 key 有 TTL 自愈)。
 *
 * 致命错误判据与死路由冻结断言同 admin-api-smoke:已知存量死路由(KNOWN_DEAD,全仓无该
 * 方法且 git 历史核实初始导入即如此)按冻结错误特征断言,特征漂移同样判失败。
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
$lockFh = fopen(sys_get_temp_dir() . '/crmchat-kefu-smoke.lock', 'c');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "拒绝执行:已有另一个 kefu-api-smoke 实例在运行\n");
    exit(2);
}

// ---- .env 解析(仅取 DB/Redis 连接参数) ----
$env = [];
foreach (file($ROOT . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (preg_match('/^\s*([A-Z_]+)\s*=\s*"?([^"#]*)"?\s*$/', $line, $m)) $env[$m[1]] = trim($m[2]);
}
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
// 已知存量死路由(全仓 grep 无该方法,git 历史核实初始导入 5aec898 起即如此;行为冻结只记录不修)
$KNOWN_DEAD = [
    'GET api/kefu/ticket/:appid' => ['desc' => 'Login::ticket 方法从未存在', 'expect' => '/method not exists/'],
    'GET api/kefu/config' => ['desc' => 'Login::getAppid 方法从未存在', 'expect' => '/method not exists/'],
];

function req(string $method, string $path, ?array $body = null, array $opts = []): array
{
    global $BASE, $TOKEN, $covered;
    $covered[] = strtoupper($method) . ' ' . ltrim(parse_url($path, PHP_URL_PATH), '/');
    $ch = curl_init($BASE . '/' . ltrim($path, '/'));
    $headers = $opts['headers'] ?? [];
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
 * @param array $opts dead=KNOWN_DEAD 键名(按冻结特征断言);msg=冻结业务文案(精确比对,
 *                    预期失败路径必须给出——防 TypeError/DbException 等真实异常伪装成业务 400)
 */
function check(string $name, array $resp, $want = 200, array $opts = []): mixed
{
    global $pass, $fail, $fatal, $knownDead, $KNOWN_DEAD;
    [$json, $raw, $http] = $resp;
    $wants = (array)$want;
    if (($deadKey = $opts['dead'] ?? null) !== null) {
        $dead = $KNOWN_DEAD[$deadKey];
        $msg = (string)($json->msg ?? '');
        $ok = $http === 200 && preg_match($dead['expect'], $msg);
        if ($ok) {
            $knownDead[] = "$name → 特征符合冻结表现 (" . mb_substr($msg, 0, 50) . ")";
        } else {
            $fatal[] = "$name → 已知死路由表现漂移 (http=$http): " . mb_substr($msg ?: $raw, 0, 100);
            $fail++; echo "FATAL $name 死路由表现漂移\n";
        }
        return null;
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
    // 协议 HTTP 面冻结:信封响应恒为 HTTP 200(异常也走 Json 信封),非 200 即漂移
    if ($http !== 200) {
        $fatal[] = "$name → 信封响应 HTTP 漂移 (http=$http): " . mb_substr($raw, 0, 120);
        $fail++; echo "FATAL $name HTTP=$http\n";
        return null;
    }
    // PHP 级错误特征:debug 附加数据有 file 且 message 是英文错误签名
    $msg = (string)$json->msg;
    if (isset($json->data->file) && preg_match(PHP_ERROR_PATTERN, $msg)) {
        $fatal[] = "$name → PHP错误: $msg @ {$json->data->file}:{$json->data->line}";
        $fail++; echo "FATAL $name $msg\n";
        return null;
    }
    // 预期失败路径锁定冻结文案:DbException 统一文案/关 debug 的 TypeError 等无法伪装通过
    if (isset($opts['msg']) && $msg !== $opts['msg']) {
        $fail++;
        echo "FAIL  $name (msg=\"$msg\", want=\"{$opts['msg']}\")\n";
        return null;
    }
    if (in_array($json->status, $wants, true)) { $pass++; echo "PASS  $name (status={$json->status})\n"; } // 严格比较:字符串 "200" 视为协议漂移
    else {
        $fail++;
        echo "FAIL  $name (status={$json->status}, want=" . implode('|', $wants) . ", msg=$msg)\n";
    }
    return $json->data ?? null;
}

/** 协议面自定义断言(登录结构、扫码状态等) */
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
$TOKEN = null; $token2 = null; $CACHE_KEYS = [];

// 历史强杀残留的种子清扫:chat_service 按 account 前缀、chat_user 按 remarks 标记识别
const SEED_MARK = '__smoke_seed__';
foreach ($pdo->query("select id, user_id from {$PREFIX}chat_service where account like 'smokekf%'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $pdo->prepare("delete from {$PREFIX}chat_service where id=?")->execute([$row['id']]);
    $pdo->prepare("delete from {$PREFIX}chat_user where id=?")->execute([$row['user_id']]);
    echo "WARN  清理上次强杀残留的种子客服 #{$row['id']}\n";
}
$staleUsers = $pdo->prepare("select id from {$PREFIX}chat_user where remarks=?");
$staleUsers->execute([SEED_MARK]);
foreach ($staleUsers->fetchAll(PDO::FETCH_COLUMN) as $oid) {
    $pdo->prepare("delete from {$PREFIX}chat_user where id=?")->execute([$oid]);
    echo "WARN  清理上次强杀残留的种子用户 #$oid\n";
}

$appid = $pdo->query("select appid from {$PREFIX}application limit 1")->fetchColumn();
if (!$appid) { fwrite(STDERR, "库中无 application 行,中止\n"); exit(2); }

// 种子唯一名先行确定,清理器在任何 INSERT 之前注册(按唯一名删除,不依赖 id 登记):
// 种子写入中途异常时 shutdown 兜底即可全量收尾,不留残行
$ACC_A = 'smokekfa' . bin2hex(random_bytes(6));
$ACC_B = 'smokekfb' . bin2hex(random_bytes(6));
$ACC_D = 'smokekfd' . bin2hex(random_bytes(6));
$ACC_F = 'smokekff' . bin2hex(random_bytes(6));
$PWD = bin2hex(random_bytes(12));
on_cleanup('删除种子客服/用户/标签/分组(按唯一名)', function () use ($pdo, $PREFIX, $ACC_A, $ACC_B, $ACC_D, $ACC_F, $T) {
    $st = $pdo->prepare("delete from {$PREFIX}chat_service where account in (?,?,?,?)");
    $st->execute([$ACC_A, $ACC_B, $ACC_D, $ACC_F]);
    $st = $pdo->prepare("delete from {$PREFIX}chat_user where remarks=?");
    $st->execute([SEED_MARK]);
    $st = $pdo->prepare("delete from {$PREFIX}chat_user_label where label=?");
    $st->execute(["{$T}标签"]);
    $st = $pdo->prepare("delete from {$PREFIX}chat_user_group where group_name=?");
    $st->execute(["{$T}分组"]);
    return true;
});

// 种子:客服 A(登录操作)、客服 B(转接目标)、客户 C;账号密码随机防碰撞/防可预测
$seedUser = function (string $nickname, int $isKefu, string $phone) use ($pdo, $PREFIX, $appid): int {
    $stmt = $pdo->prepare("select coalesce(max(uid),0)+1 from {$PREFIX}chat_user where appid=?");
    $stmt->execute([$appid]);
    $newUid = (int)$stmt->fetchColumn();
    $pdo->prepare("insert into {$PREFIX}chat_user (uid,group_id,nickname,remark_nickname,openid,avatar,phone,last_ip,appid,remarks,is_delete,is_kefu,is_tourist,type,sex,online,version) values (?,0,?,'','','/statics/system/head_pic.png',?,'',?,?,0,?,0,0,0,0,'')")
        ->execute([$newUid, $nickname, $phone, $appid, SEED_MARK, $isKefu]);
    return (int)$pdo->lastInsertId();
};
$mkPhone = fn(string $salt, string $head) => $head . str_pad(substr((string)abs(crc32($T . $salt)), 0, 8), 8, '0');
$phoneA = $mkPhone('a', '198');
$phoneB = $mkPhone('b', '198');
$phoneC = $mkPhone('c', '138');
$phoneD = $mkPhone('d', '198');
$phoneE = $mkPhone('e', '138');
$phoneF = $mkPhone('f', '198');
$auId = $seedUser("{$T}客服A", 1, $phoneA);
$buId = $seedUser("{$T}客服B", 1, $phoneB);
$cId = $seedUser("{$T}客户", 0, $phoneC);
$duId = $seedUser("{$T}客服D", 1, $phoneD);
// 客户 E(同租户真实客户,is_kefu=0,但与客服 A 之间无 chat_service_record 归属行,#87 cc-review
// 复审):比用客服 D 自己的 chat_user 行更贴近 savelog 越权修复要防的真实边界——"同租户的
// 真实客户,只是没分配给我",而不是"目标压根不是客户"
$eId = $seedUser("{$T}客户E", 0, $phoneE);
// 客服 F(is_kefu=0,但确实有对应 chat_service 行,#87 cc-review 三轮复审):模拟后台
// admin/chat/Service::save "手机号无既有客户行可复用"分支的真实数据形态——is_kefu 字段
// 本身不可信。A/B/D 全部手工种成 is_kefu=1,不足以验证 getScopedUser/getLockedScopedUser
// 的判据真的看 chat_service 表而非巧合地被 is_kefu 挡住
$fuId = $seedUser("{$T}客服F", 0, $phoneF);
// 另一 appid 下的客户(供拉黑端点跨租户负向测试,#84 复审):appid 只是普通字符串列,不受
// eb_application 是否存在这个 appid 约束,复用 tx-integrity-smoke.php 已验证过的手法
$foreignAppId = "{$T}_foreign";
$stmtForeignUid = $pdo->prepare("select coalesce(max(uid),0)+1 from {$PREFIX}chat_user where appid=?");
$stmtForeignUid->execute([$foreignAppId]);
$foreignUid = (int)$stmtForeignUid->fetchColumn();
$pdo->prepare("insert into {$PREFIX}chat_user (uid,group_id,nickname,remark_nickname,openid,avatar,phone,last_ip,appid,remarks,is_delete,is_kefu,is_tourist,type,sex,online,version) values (?,0,?,'','','/statics/system/head_pic.png','','',?,?,0,0,0,0,0,0,'')")
    ->execute([$foreignUid, "{$T}外来客户", $foreignAppId, SEED_MARK]);
$foreignCId = (int)$pdo->lastInsertId();
// 另一 appid 下的在线客服(供 transfer_list 跨租户负向测试,#87 cc-review 四轮复审)
$ACC_FOREIGN = 'smokekfg' . bin2hex(random_bytes(6));
$stmtForeignKefuUid = $pdo->prepare("select coalesce(max(uid),0)+1 from {$PREFIX}chat_user where appid=?");
$stmtForeignKefuUid->execute([$foreignAppId]);
$foreignKefuUid = (int)$stmtForeignKefuUid->fetchColumn();
$pdo->prepare("insert into {$PREFIX}chat_user (uid,group_id,nickname,remark_nickname,openid,avatar,phone,last_ip,appid,remarks,is_delete,is_kefu,is_tourist,type,sex,online,version) values (?,0,?,'','','/statics/system/head_pic.png','','',?,?,0,1,0,0,0,0,'')")
    ->execute([$foreignKefuUid, "{$T}外来客服", $foreignAppId, SEED_MARK]);
$foreignKefuUserId = (int)$pdo->lastInsertId();
$pdo->prepare("insert into {$PREFIX}chat_service (appid,mer_id,user_id,online,account,password,avatar,nickname,phone,add_time,status,notify,customer,uniqid,is_app,is_backstage,auto_reply,welcome_words,update_time,ip,client_id) values (?,0,?,1,?,?,'/statics/system/head_pic.png',?,'',?,1,0,1,'',0,0,0,'',0,'','')")
    ->execute([$foreignAppId, $foreignKefuUserId, $ACC_FOREIGN, password_hash($PWD, PASSWORD_BCRYPT), "{$T}外来客服", time()]);
// 本租户已禁用客服(供转接目标状态校验负向测试,#87 cc-review 四轮复审):status=0,
// $seedKefu 闭包固定 status=1,这里直接写 SQL 而非复用它
$ACC_DISABLED = 'smokekfh' . bin2hex(random_bytes(6));
$disabledKefuUid = $seedUser("{$T}客服禁用", 1, $mkPhone('h', '198'));
$pdo->prepare("insert into {$PREFIX}chat_service (appid,mer_id,user_id,online,account,password,avatar,nickname,phone,add_time,status,notify,customer,uniqid,is_app,is_backstage,auto_reply,welcome_words,update_time,ip,client_id) values (?,0,?,0,?,?,'/statics/system/head_pic.png',?,?,?,0,0,1,'',0,0,0,'',0,'','')")
    ->execute([$appid, $disabledKefuUid, $ACC_DISABLED, password_hash($PWD, PASSWORD_BCRYPT), "{$T}客服禁用", $mkPhone('h', '198'), time()]);
// chat_user 侧已被 remarks=SEED_MARK 的通用清理覆盖;chat_service 侧不在"按唯一名"清理的
// 账号列表(A/B/D/F)里,也不在通用前缀清扫的表清单里(该清单不含 chat_service),单独注册
on_cleanup('删除跨租户/禁用测试客服(按账号)', function () use ($pdo, $PREFIX, $ACC_FOREIGN, $ACC_DISABLED) {
    $st = $pdo->prepare("delete from {$PREFIX}chat_service where account in (?,?)");
    $st->execute([$ACC_FOREIGN, $ACC_DISABLED]);
    return true;
});

$seedKefu = function (string $account, int $userId, string $nickname, string $phone) use ($pdo, $PREFIX, $appid, $PWD): int {
    $pdo->prepare("insert into {$PREFIX}chat_service (appid,mer_id,user_id,online,account,password,avatar,nickname,phone,add_time,status,notify,customer,uniqid,is_app,is_backstage,auto_reply,welcome_words,update_time,ip,client_id) values (?,0,?,0,?,?,'/statics/system/head_pic.png',?,?,?,1,0,1,'',0,0,0,'',0,'','')")
        ->execute([$appid, $userId, $account, password_hash($PWD, PASSWORD_BCRYPT), $nickname, $phone, time()]);
    return (int)$pdo->lastInsertId();
};
$aSid = $seedKefu($ACC_A, $auId, "{$T}客服A", $phoneA);
$bSid = $seedKefu($ACC_B, $buId, "{$T}客服B", $phoneB);
$dSid = $seedKefu($ACC_D, $duId, "{$T}客服D", $phoneD);
$fSid = $seedKefu($ACC_F, $fuId, "{$T}客服F", $phoneF);

// #33/#42/#87 前置种子:客服 A 与客户 C 之间的会话归属记录(chat_service_record)。
// getChatList/savelog 的越权修复按此表存在性判断"该客户是否分配给当前客服"——生产环境这行
// 由 saveRecord()(消息热路径)自然产生,种子客户从未真实收发过消息,须手工种入一行,否则
// 新加的归属校验会连下面本应通过的正向用例一起拒绝。已被通用前缀清扫(user_id/to_user_id
// in ($auId,...)）覆盖,无需单独注册清理
$pdo->prepare("insert into {$PREFIX}chat_service_record (appid,user_id,to_user_id,nickname,avatar,is_tourist,online,type,add_time,update_time,mssage_num,message,message_type) values (?,?,?,?,?,0,0,0,?,?,0,'',0)")
    ->execute([$appid, $auId, $cId, "{$T}客户", '/statics/system/head_pic.png', time(), time()]);

// 标签、分组 SQL 种行(kefu 组无对应创建接口)
$pdo->prepare("insert into {$PREFIX}chat_user_label (label,user_id,cate_id) values (?,0,0)")->execute(["{$T}标签"]);
$labelId = (int)$pdo->lastInsertId();
$pdo->prepare("insert into {$PREFIX}chat_user_group (group_name) values (?)")->execute(["{$T}分组"]);
$groupId = (int)$pdo->lastInsertId();

// Redis 收尾:令牌桶(md5(token))、扫码 key、上传计数器。目标键名均为「缓存前缀+完整键」,
// 模式只在头部留通配、尾部锚定完整键,避免 start_uploads_12 误匹配 start_uploads_120 一类误删
on_cleanup('Redis 令牌桶/扫码key/上传计数清理', function () use ($REDIS_CLI, $aSid) {
    global $TOKEN, $token2, $CACHE_KEYS;
    $patterns = ["*start_uploads_{$aSid}"];
    if ($TOKEN) $patterns[] = '*' . md5($TOKEN);
    if ($token2) $patterns[] = '*' . md5($token2);
    foreach ($CACHE_KEYS as $k) if ($k) $patterns[] = "*$k";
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
        if ($scan()) throw new RuntimeException("Redis 键未删净: $pat");
    }
    return true;
});

// AutoBadge 队列排空确认(常驻 swoole 队列进程即压即消;此处只验证不残留)
on_cleanup('队列排空确认(CRMEB_CHAT)', function () use ($REDIS_CLI) {
    for ($i = 0; $i < 10; $i++) {
        exec("$REDIS_CLI --scan --pattern '*queues:CRMEB_CHAT*' 2>/dev/null", $keys, $rc);
        if ($rc !== 0) throw new RuntimeException("redis scan 失败 rc=$rc");
        $pending = 0;
        foreach (array_filter($keys) as $k) {
            $type = trim((string)shell_exec("$REDIS_CLI type " . escapeshellarg($k)));
            $n = match ($type) {
                'list' => (int)shell_exec("$REDIS_CLI llen " . escapeshellarg($k)),
                'zset' => (int)shell_exec("$REDIS_CLI zcard " . escapeshellarg($k)),
                default => 0,
            };
            $pending += $n;
        }
        if ($pending === 0) return true;
        usleep(500000); $keys = [];
    }
    throw new RuntimeException("队列 5 秒未排空,剩余 $pending 个任务");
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

// updateKefu 联动改写快照:to_user_id=<chat_service.id>(存量语义如此)命中的既有行按 id 还原
$stmt = $pdo->prepare("select id,nickname,avatar,update_time from {$PREFIX}chat_service_record where to_user_id=?");
$stmt->execute([$aSid]);
$recordSnap = $stmt->fetchAll(PDO::FETCH_ASSOC);
on_cleanup('还原 updateKefu 联动改写的 chat_service_record 行', function () use ($pdo, $PREFIX, $recordSnap) {
    $upd = $pdo->prepare("update {$PREFIX}chat_service_record set nickname=?,avatar=?,update_time=? where id=?");
    foreach ($recordSnap as $row) $upd->execute([$row['nickname'], $row['avatar'], $row['update_time'], $row['id']]);
    return true;
});

// 通用兜底:按种子 id 与唯一前缀清扫本次运行可能落下的所有行(覆盖"写入成功但取 id 抛异常"的登记空窗)
on_cleanup("通用前缀清扫({$T}%)", function () use ($pdo, $PREFIX, $T, $ROOT, $auId, $buId, $cId, $duId, $labelId) {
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
        ['system_attachment', 'real_name like ?', $like],
        ['category', 'name like ?', $like],
        ['chat_service_speechcraft', 'title like ?', $like],
        ['chat_auto_reply', 'keyword like ?', $like],
        ['chat_service_feedback', 'rela_name like ?', $like],
        ['chat_complain', 'content like ?', $like],
        ['chat_service_dialogue_record', 'msn like ?', $like],
        ['chat_user_label_assist', 'label_id = ?', $labelId],
        ['auxiliary', 'binding_id = ? and type = 0', $cId],
    ] as [$table, $where, $bind]) {
        $pdo->prepare("delete from {$PREFIX}{$table} where $where")->execute([$bind]);
    }
    // 转接产生的会话行按种子 user_id 清扫(user_id/to_user_id 任一命中即为本次种子产物)
    $in = implode(',', array_map('intval', [$auId, $buId, $cId, $duId]));
    $pdo->exec("delete from {$PREFIX}chat_service_record where user_id in ($in) or to_user_id in ($in)");
    return true;
});

// ============================= 主流程 =============================
try {

// —— 未鉴权 ——
check('GET api/kefu/config (已知死路由)', req('GET', 'api/kefu/config'), 200, ['dead' => 'GET api/kefu/config']);
check('GET api/kefu/ticket/:appid (已知死路由)', req('GET', "api/kefu/ticket/$appid"), 200, ['dead' => 'GET api/kefu/ticket/:appid']);
check('GET api/kefu/agreement', req('GET', 'api/kefu/agreement'));
check('POST api/kefu/login 错误密码被拒', req('POST', 'api/kefu/login', ['account' => $ACC_A, 'password' => 'wrong' . bin2hex(random_bytes(4))]), 400, ['msg' => '账号或密码错误']);
check('POST api/kefu/login 缺参数被拒', req('POST', 'api/kefu/login', ['account' => '', 'password' => '']), 400, ['msg' => '请填写账号']);

// MISS 路由:未知路径 404;OPTIONS 预检 200 'ok'(CORS 协议面,SPA 跨域必经)
[, , $http404] = req('GET', 'api/kefu/definitely/not/exists');
assert_true('MISS 路由未知路径 404', $http404 === 404, "http=$http404");
[, $optRaw, $optHttp] = req('OPTIONS', 'api/kefu/user/list', null, ['headers' => ['Origin: http://127.0.0.1:8080']]);
assert_true("OPTIONS 预检 200+'ok'", $optHttp === 200 && trim($optRaw) === 'ok', "http=$optHttp body=" . mb_substr($optRaw, 0, 40));

// —— 登录(黄金链路4 API 面)——
$login = check('POST api/kefu/login 真实登录', req('POST', 'api/kefu/login', ['account' => $ACC_A, 'password' => $PWD, 'is_app' => 0, 'client_id' => '']));
$TOKEN = $login->token ?? '';
if (!$TOKEN) { fwrite(STDERR, "登录未返回 token,中止\n"); exit(1); }
assert_true('登录返回结构冻结(token/exp_time/kefuInfo)', isset($login->exp_time) && isset($login->kefuInfo));
assert_true('登录 kefuInfo 隐藏 password 等敏感键', !property_exists($login->kefuInfo, 'password') && !property_exists($login->kefuInfo, 'ip'));

// 客服 D 登录(#31/#33/#34/#87 跨客服越权负向测试用身份):$TOKEN 在下方各负向断言前后
// 临时切换到 $tokenD 再切回 $tokenA,不引入新的全局状态机制
$loginD = check('POST api/kefu/login 客服D登录(供跨客服负向测试)', req('POST', 'api/kefu/login', ['account' => $ACC_D, 'password' => $PWD, 'is_app' => 0, 'client_id' => '']));
$tokenD = $loginD->token ?? '';
if (!$tokenD) { fwrite(STDERR, "客服D登录未返回token,中止\n"); exit(1); }
$loginB = check('POST api/kefu/login 客服B登录(供二次转接测试,#87 cc-review 复审)', req('POST', 'api/kefu/login', ['account' => $ACC_B, 'password' => $PWD, 'is_app' => 0, 'client_id' => '']));
$tokenB = $loginB->token ?? '';
if (!$tokenB) { fwrite(STDERR, "客服B登录未返回token,中止\n"); exit(1); }
$tokenA = $TOKEN;

// —— 扫码 key 状态机(未确认路径)——
$keyData = check('GET api/kefu/key', req('GET', 'api/kefu/key'));
$key1 = $keyData->key ?? '';
$CACHE_KEYS[] = $key1;
assert_true('key 接口返回 key/time', $key1 !== '' && isset($keyData->time));
$scan1 = check('GET api/kefu/scan/:key 未扫描', req('GET', "api/kefu/scan/$key1"));
assert_true('scan 未扫描状态=2', ($scan1->status ?? null) === 2, 'status=' . var_export($scan1->status ?? null, true));
$scan0 = check('GET api/kefu/scan/:key 过期key', req('GET', 'api/kefu/scan/' . md5('nonexistent' . $T)));
assert_true('scan 过期key状态=0', ($scan0->status ?? null) === 0, 'status=' . var_export($scan0->status ?? null, true));

// —— 客服信息 ——
$info = check('GET user/userInfo', req('GET', 'api/kefu/user/userInfo'));
assert_true("getKefuInfo password 打码+site_title/user_ids 附加", ($info->password ?? '') === '******' && property_exists($info, 'site_title') && property_exists($info, 'user_ids'));
check('PUT user/userInfo 改客服资料', req('PUT', 'api/kefu/user/userInfo', ['nickname' => "{$T}客服A2", 'avatar' => '/statics/system/head_pic.png', 'password' => '', 'phone' => $phoneA]));

// —— 客户列表/标签/分组 ——
check('GET user/list', req('GET', 'api/kefu/user/list'));
check('GET user/list 按标签筛选', req('GET', "api/kefu/user/list?label_id=$labelId&nickname="));
check('GET user/record', req('GET', 'api/kefu/user/record'));
check('GET user/count', req('GET', 'api/kefu/user/count'));
check('GET user/info/:id', req('GET', "api/kefu/user/info/$cId"));
check('GET user/info 不存在用户被拒', req('GET', 'api/kefu/user/info/999999999'), 400, ['msg' => '用户不存在']);
// 越权负向(#31/#87):原按主键直查,is_kefu=1(客服B自己的 chat_user 行)与跨租户
// (foreignCId)均须被拒——is_kefu 分支覆盖客服身份混用,appid 分支覆盖跨租户
check('GET user/info/:id 拒绝客服自身账号(#31)', req('GET', "api/kefu/user/info/$buId"), 400, ['msg' => '用户不存在']);
// 权威判据回归(#87 cc-review 三轮复审):客服 F 的 chat_user.is_kefu 字段本身是 0(模拟后台
// "无可复用手机号"分支的真实数据形态),必须靠查 chat_service 权威表才能识别、拒绝——
// 光看 is_kefu 字段会误判为普通客户放行
check('GET user/info/:id 拒绝is_kefu字段不可信的客服账号(#87 cc-review)', req('GET', "api/kefu/user/info/$fuId"), 400, ['msg' => '用户不存在']);
check('GET user/info/:id 拒绝跨租户客户(#31)', req('GET', "api/kefu/user/info/$foreignCId"), 400, ['msg' => '用户不存在']);
check('GET user/label', req('GET', 'api/kefu/user/label'));
check('GET user/label/all', req('GET', 'api/kefu/user/label/all'));
check('PUT user/label/:id 打标', req('PUT', "api/kefu/user/label/$cId", ['label_ids' => [$labelId], 'un_label_ids' => []]));
check('DELETE user/label/:id/:labelId 删标', req('DELETE', "api/kefu/user/label/$cId/$labelId"));
// 越权负向(#31/#87):跨租户客户不得被打标/删标
check('PUT user/label/:id 拒绝跨租户客户(#31)', req('PUT', "api/kefu/user/label/$foreignCId", ['label_ids' => [$labelId], 'un_label_ids' => []]), 400, ['msg' => '用户不存在']);
check('DELETE user/label/:id/:labelId 拒绝跨租户客户(#31)', req('DELETE', "api/kefu/user/label/$foreignCId/$labelId"), 400, ['msg' => '用户不存在']);
check('GET user/group', req('GET', 'api/kefu/user/group'));
check('PUT user/group/:id/:gid 设分组', req('PUT', "api/kefu/user/group/$cId/$groupId"));
check('PUT user/group/:id/:gid 拒绝跨租户客户(#31)', req('PUT', "api/kefu/user/group/$foreignCId/$groupId"), 400, ['msg' => '用户不存在']);
check('PUT user/updateUser/:id 改客户资料', req('PUT', "api/kefu/user/updateUser/$cId", ['nickname' => "{$T}客户2", 'remark_nickname' => "{$T}备注", 'sex' => 1, 'phone' => $phoneC, 'remarks' => SEED_MARK]));
check('PUT user/updateUser/:id 拒绝跨租户客户(#31)', req('PUT', "api/kefu/user/updateUser/$foreignCId", ['nickname' => "{$T}hack"]), 400, ['msg' => '用户不存在']);
$foreignNickCheck = $pdo->query("select nickname from {$PREFIX}chat_user where id=$foreignCId")->fetchColumn();
assert_true('跨租户客户资料未被越权改写(#31)', $foreignNickCheck === "{$T}外来客户", "got=$foreignNickCheck");

// —— 反馈/投诉/聊天记录 ——
check('POST user/feedback', req('POST', 'api/kefu/user/feedback', ['rela_name' => $T, 'phone' => '13800000000', 'content' => "{$T}反馈内容"]));
check('GET user/complain', req('GET', 'api/kefu/user/complain'));
check('POST user/complain', req('POST', 'api/kefu/user/complain', ['content' => "{$T}投诉", 'user_id' => $cId, 'cate_id' => [1, 2]]));
// 归属校验负向(#42/#87):跨租户 user_id 被拒,不再落垃圾投诉记录
check('POST user/complain 拒绝跨租户user_id(#42)', req('POST', 'api/kefu/user/complain', ['content' => "{$T}投诉2", 'user_id' => $foreignCId, 'cate_id' => [1]]), 400, ['msg' => '用户不存在']);
$foreignComplainCheck = $pdo->prepare("select count(*) from {$PREFIX}chat_complain where content=?");
$foreignComplainCheck->execute(["{$T}投诉2"]);
assert_true('跨租户投诉未落库(#42)', (int)$foreignComplainCheck->fetchColumn() === 0);
$log = check('POST user/savelog', req('POST', 'api/kefu/user/savelog', ['to_user_id' => $cId, 'msn' => "{$T}你好", 'msn_type' => 1, 'type' => 0, 'is_send' => 1, 'other' => []]));
assert_true('savelog 返回补齐 nickname/_add_time', is_object($log) && property_exists($log, 'nickname') && property_exists($log, '_add_time'));
// PHP8 兼容修复的持久化验证:空数组 other 落库 ''(对齐 WS 口径),非空数组落库 JSON
$otherStmt = $pdo->prepare("select other from {$PREFIX}chat_service_dialogue_record where id=?");
$otherStmt->execute([(int)($log->id ?? 0)]);
assert_true("savelog 空数组 other 落库为 ''", $otherStmt->fetchColumn() === '');
$log2 = check('POST user/savelog 非空other', req('POST', 'api/kefu/user/savelog', ['to_user_id' => $cId, 'msn' => "{$T}你好2", 'msn_type' => 1, 'type' => 0, 'is_send' => 1, 'other' => ['from' => 'smoke']]));
$otherStmt->execute([(int)($log2->id ?? 0)]);
assert_true('savelog 非空 other 落库为 JSON', $otherStmt->fetchColumn() === '{"from":"smoke"}');
// 归属校验负向(#42/#87,cc-review 复审后改用真实同租户客户 E 而非客服账号):savelog 原按
// 客户端 to_user_id 直接落库,to_user_id 指向未分配给本客服的真实客户(E 与客服 A 之间无
// chat_service_record 归属行)必须被拒,不留伪造消息
check('POST user/savelog 拒绝未分配用户(#42)', req('POST', 'api/kefu/user/savelog', ['to_user_id' => $eId, 'msn' => "{$T}越权消息", 'msn_type' => 1, 'type' => 0, 'is_send' => 1, 'other' => []]), 400, ['msg' => '无权操作该用户']);
$fakeMsgCheck = $pdo->prepare("select count(*) from {$PREFIX}chat_service_dialogue_record where msn=?");
$fakeMsgCheck->execute(["{$T}越权消息"]);
assert_true('伪造消息未落库(#42)', (int)$fakeMsgCheck->fetchColumn() === 0);
check('PUT user/client 空client_id零副作用', req('PUT', 'api/kefu/user/client', ['client_id' => '']));

// —— 统计 ——
check('GET statistics/all', req('GET', 'api/kefu/statistics/all'));
check('GET statistics/index', req('GET', 'api/kefu/statistics/index'));
check('GET statistics/index?time=today', req('GET', 'api/kefu/statistics/index?time=today'));

// —— service 组 ——
check('GET service/info', req('GET', 'api/kefu/service/info'));
$transferList = check('GET service/transfer_list', req('GET', 'api/kefu/service/transfer_list'));
// 越权负向(#87 cc-review 四轮复审):transfer_list 原未限定 appid,跨租户在线客服(含
// account/phone 等敏感字段)不得出现在列表里
$transferListIds = array_map(fn($row) => (int)($row->user_id ?? 0), (array)($transferList->list ?? []));
assert_true('transfer_list 不含跨租户客服(#87 cc-review)', !in_array($foreignKefuUserId, $transferListIds, true), 'ids=' . implode(',', $transferListIds));
check('GET service/cate?type=0 公共分类', req('GET', 'api/kefu/service/cate?type=0'));
check('GET service/cate?type=1 个人分类', req('GET', 'api/kefu/service/cate?type=1'));
check('POST service/cate 建分类', req('POST', 'api/kefu/service/cate', ['name' => "{$T}分类", 'sort' => 0]));
$cateId = (int)$pdo->query("select id from {$PREFIX}category where name='{$T}分类'")->fetchColumn();
assert_true('分类已落库', $cateId > 0);
check('PUT service/cate/:id 改分类', req('PUT', "api/kefu/service/cate/$cateId", ['name' => "{$T}b", 'sort' => 1])); // editCate 限 10 字,$T 恰 9 字
// 越权负向(#34/#87):分类原按主键直查,无 owner_id 归属校验,任一客服可跨客服改删他人分类
$TOKEN = $tokenD;
check('PUT service/cate/:id 拒绝跨客服改分类(#34)', req('PUT', "api/kefu/service/cate/$cateId", ['name' => "{$T}h", 'sort' => 9]), 400, ['msg' => '分类没有查到无法删除']); // editCate 限 10 字,$T 恰 9 字
$TOKEN = $tokenA;
$cateNameCheck = $pdo->query("select name from {$PREFIX}category where id=$cateId")->fetchColumn();
assert_true('分类未被跨客服改写(#34)', $cateNameCheck === "{$T}b", "got=$cateNameCheck");
check('GET service/speechcraft?type=0 公共话术', req('GET', 'api/kefu/service/speechcraft?type=0'));
check('GET service/speechcraft?type=1 个人话术', req('GET', 'api/kefu/service/speechcraft?type=1'));
check('POST service/speechcraft 建话术', req('POST', 'api/kefu/service/speechcraft', ['title' => "{$T}话术", 'cate_id' => $cateId, 'message' => "{$T}话术内容", 'sort' => 0]));
$scId = (int)$pdo->query("select id from {$PREFIX}chat_service_speechcraft where title='{$T}话术'")->fetchColumn();
assert_true('话术已落库', $scId > 0);
check('PUT service/speechcraft/:id 改话术', req('PUT', "api/kefu/service/speechcraft/$scId", ['title' => "{$T}话术2", 'cate_id' => $cateId, 'message' => "{$T}话术内容2"]));
// 越权负向(#34/#87):原只挡"公共话术",未校验 kefu_id 是否为调用者本人,任一客服可跨客服
// 改删他人私有话术。editSpeechcraft 会先校验 cate_id 归属调用者本人,须先给 D 建一个自己的
// 分类供 cate_id 通过前置校验,才能真正走到并验证本次新加的 kefu_id 归属校验(否则会被
// "您选择的分类不存在"这条更早的校验挡住,验证不到目标断言)
$TOKEN = $tokenD;
check('POST service/cate 建D自己的分类(供#34测试)', req('POST', 'api/kefu/service/cate', ['name' => "{$T}d", 'sort' => 0]));
$dCateId = (int)$pdo->query("select id from {$PREFIX}category where name='{$T}d'")->fetchColumn();
assert_true('D的分类已落库', $dCateId > 0);
check('PUT service/speechcraft/:id 拒绝跨客服改话术(#34)', req('PUT', "api/kefu/service/speechcraft/$scId", ['title' => "{$T}h", 'cate_id' => $dCateId, 'message' => 'hack']), 400, ['msg' => '无权修改该话术']);
check('DELETE service/speechcraft/:id 拒绝跨客服删话术(#34)', req('DELETE', "api/kefu/service/speechcraft/$scId"), 400, ['msg' => '无权删除该话术']);
$TOKEN = $tokenA;
$scTitleCheck = $pdo->query("select title from {$PREFIX}chat_service_speechcraft where id=$scId")->fetchColumn();
assert_true('话术未被跨客服改写/删除(#34)', $scTitleCheck === "{$T}话术2", "got=$scTitleCheck");
check('DELETE service/speechcraft/:id', req('DELETE', "api/kefu/service/speechcraft/$scId"));
// 越权负向(#34/#87,cc-review 复审补充):deleteCate 此前只测过 editCate 的跨客服拒绝,
// deleteCate 自身的跨客服路径未覆盖
$TOKEN = $tokenD;
check('DELETE service/cate/:id 拒绝跨客服删分类(#34)', req('DELETE', "api/kefu/service/cate/$cateId"), 400, ['msg' => '分类不存在']);
$TOKEN = $tokenA;
$cateStillThere = $pdo->query("select count(*) from {$PREFIX}category where id=$cateId")->fetchColumn();
assert_true('分类未被跨客服删除(#34)', (int)$cateStillThere === 1);
check('DELETE service/cate/:id', req('DELETE', "api/kefu/service/cate/$cateId"));
check('GET service/auth_reply', req('GET', 'api/kefu/service/auth_reply'));
check('POST service/auth_reply/0 新建', req('POST', 'api/kefu/service/auth_reply/0', ['keyword' => "{$T}关键词", 'content' => "{$T}回复", 'sort' => 0]));
$replyId = (int)$pdo->query("select id from {$PREFIX}chat_auto_reply where keyword='{$T}关键词'")->fetchColumn();
assert_true('自动回复已落库', $replyId > 0);
check('POST service/auth_reply/:id 修改', req('POST', "api/kefu/service/auth_reply/$replyId", ['keyword' => "{$T}关键词2", 'content' => "{$T}回复2", 'sort' => 1]));
// 越权负向(#34/#87,cc-review 复审后 update 分支改为显式拒绝而非静默 no-op):原按主键直改
// 直删,无 appid+user_id 归属校验
$TOKEN = $tokenD;
check('POST service/auth_reply/:id 拒绝跨客服写入(#34)', req('POST', "api/kefu/service/auth_reply/$replyId", ['keyword' => "{$T}hack", 'content' => 'hack', 'sort' => 9]), 400, ['msg' => '自动回复不存在']);
check('DELETE service/auth_reply/:id 拒绝跨客服删除(#34)', req('DELETE', "api/kefu/service/auth_reply/$replyId"), 400, ['msg' => '删除失败']);
$TOKEN = $tokenA;
$replyKeywordCheck = $pdo->query("select keyword from {$PREFIX}chat_auto_reply where id=$replyId")->fetchColumn();
assert_true('自动回复未被跨客服改写(#34)', $replyKeywordCheck === "{$T}关键词2", "got=$replyKeywordCheck");
check('DELETE service/auth_reply/:id', req('DELETE', "api/kefu/service/auth_reply/$replyId"));
check('PUT service/auth_reply/:value 开自动回复', req('PUT', 'api/kefu/service/auth_reply/1'));
check('PUT service/backstage/:v 后台运行', req('PUT', 'api/kefu/service/backstage/1'));
// getChatList 走 postMore→param(),真实前端以 query 传参(GET 的 JSON body 不进 param 合并)
// 隔离补充断言(#33/#87,cc-review 复审):先种一条客服 B 与客户 C 的历史消息、一条客服 A
// 与客户 C 的历史消息,验证 A 的会话视图(chat=[A,C])只包含自己那条、不夹带 B 的历史——
// 只断言"不含 B 的消息"在查询意外返回空列表时也会通过,补一条"必须含 A 自己的消息"兜底
$foreignMsgMarker = "{$T}B专属消息";
$ownMsgMarker = "{$T}A专属消息";
$pdo->prepare("insert into {$PREFIX}chat_service_dialogue_record (appid,mer_id,msn,user_id,to_user_id,is_tourist,add_time,type,remind,msn_type,is_send,other,guid) values (?,0,?,?,?,0,?,0,0,1,1,'','')")
    ->execute([$appid, $foreignMsgMarker, $buId, $cId, time()]);
$pdo->prepare("insert into {$PREFIX}chat_service_dialogue_record (appid,mer_id,msn,user_id,to_user_id,is_tourist,add_time,type,remind,msn_type,is_send,other,guid) values (?,0,?,?,?,0,?,0,0,1,1,'','')")
    ->execute([$appid, $ownMsgMarker, $auId, $cId, time()]);
$chatList = check('GET service/list 聊天记录', req('GET', "api/kefu/service/list?user_id=$cId&upperId=0&is_tourist=0"));
$leaked = false;
$hasOwn = false;
foreach ((array)$chatList as $item) {
    if (($item->msn ?? '') === $foreignMsgMarker) { $leaked = true; }
    if (($item->msn ?? '') === $ownMsgMarker) { $hasOwn = true; }
}
assert_true('聊天记录不夹带其他客服的历史消息(#33)', !$leaked);
assert_true('聊天记录确实包含本客服自己的消息(#87 cc-review,防查询空结果假阳性)', $hasOwn);
// 越权负向(#33/#87):原按 to_user_id 单键查,返回该客户与全部客服的完整会话;客服 D 与
// 客户 C 之间无 chat_service_record 归属行,跨客服读取必须被拒
$TOKEN = $tokenD;
check('GET service/list 拒绝跨客服读取(#33)', req('GET', "api/kefu/service/list?user_id=$cId&upperId=0&is_tourist=0"), 400, ['msg' => '无权查看该会话']);
$TOKEN = $tokenA;
// 越权负向补充(#87 cc-review 四轮复审):自转接(kfuUserId===kefuToUserId)与转给已禁用
// 客服均须被拒,且不消耗/改写客户 C 现有的归属行(供下面正式转接使用)
check('POST service/transfer 拒绝自转接(#87 cc-review)', req('POST', 'api/kefu/service/transfer', ['kefuToUserId' => $auId, 'user_id' => $cId]), 400, ['msg' => '不能转接给自己']);
check('POST service/transfer 拒绝转给已禁用客服(#87 cc-review)', req('POST', 'api/kefu/service/transfer', ['kefuToUserId' => $disabledKefuUid, 'user_id' => $cId]), 400, ['msg' => '目标客服不存在']);
$cRecordStillA = $pdo->prepare("select count(*) from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$cRecordStillA->execute([$appid, $auId, $cId]);
assert_true('自转接/禁用目标拒绝后客户C归属未变(#87 cc-review)', (int)$cRecordStillA->fetchColumn() === 1);
check('POST service/transfer 转接', req('POST', 'api/kefu/service/transfer', ['kefuToUserId' => $buId, 'user_id' => $cId]));
// 越权负向(#87 cc-review 复审):转接后 A 已不持有客户 C 的分配关系,再次转接必须被拒
// (原逻辑不校验调用者当前是否持有该客户,任一客服都能"转走"任意客户,详见 setTransfer 修复)
check('POST service/transfer 拒绝非当前持有人转接(#87 cc-review)', req('POST', 'api/kefu/service/transfer', ['kefuToUserId' => $duId, 'user_id' => $cId]), 400, ['msg' => '您与该用户没有会话,无法转接']);
// #81 唯一键回归:二次转接换目标客服,saveAuxliary 应幂等更新既有行而非插新行撞 UNIQUE(appid,binding_id,type)
// 转接后客户 C 现由客服 B 持有,二次转接须由 B(当前持有人)发起,而非原客服 A
$TOKEN = $tokenB;
check('POST service/transfer 二次转接换客服(#81)', req('POST', 'api/kefu/service/transfer', ['kefuToUserId' => $duId, 'user_id' => $cId]));
$TOKEN = $tokenA;
$auxStmt = $pdo->prepare("select count(*), max(relation_id) from {$PREFIX}auxiliary where type=0 and appid=? and binding_id=?");
$auxStmt->execute([$appid, $cId]);
[$auxCnt, $auxRel] = $auxStmt->fetch(PDO::FETCH_NUM);
assert_true('auxiliary 单行且 relation_id 更新为客服D', (int)$auxCnt === 1 && (int)$auxRel === $duId, "cnt=$auxCnt rel=$auxRel");

// —— 扫码登录闭环(key → 确认 → scan 取 token)——
$keyData2 = check('GET api/kefu/key (扫码闭环)', req('GET', 'api/kefu/key'));
$key2 = $keyData2->key ?? '';
$CACHE_KEYS[] = $key2;
check('POST service/code 确认扫码', req('POST', 'api/kefu/service/code', ['code' => $key2]));
$scan3 = check('GET api/kefu/scan/:key 扫码登录成功', req('GET', "api/kefu/scan/$key2"));
$token2 = $scan3->token ?? null;
assert_true('扫码登录返回 status=3+token', ($scan3->status ?? null) === 3 && $token2, 'status=' . var_export($scan3->status ?? null, true));

// —— 上传(swoole-only:php -S 会自死锁)——
$png = sys_get_temp_dir() . "/{$T}.png";
$im = imagecreatetruecolor(2, 2); imagepng($im, $png); imagedestroy($im);
on_cleanup('删除临时 PNG', fn() => @unlink($png));
$upData = check('POST api/kefu/upload 本地上传', req('POST', 'api/kefu/upload', ['file' => new CURLFile($png, 'image/png', "{$T}.png")], ['multipart' => true]));
// kefu attachmentAdd 只写 name(服务端随机哈希名),real_name 为空——按响应回传的 name 定位与清理
$attName = $upData->name ?? '';
$attStmt = $pdo->prepare("select att_id, att_dir from {$PREFIX}system_attachment where name=? and module_type=2");
$attStmt->execute([$attName]);
$att = $attStmt->fetch(PDO::FETCH_ASSOC);
assert_true('上传附件已落库(按响应 name 定位)', (bool)$att, "name=$attName");
if ($att) {
    on_cleanup('删除上传附件行与物理文件', function () use ($pdo, $PREFIX, $att, $ROOT) {
        $pdo->prepare("delete from {$PREFIX}system_attachment where att_id=?")->execute([(int)$att['att_id']]);
        $uploadsRoot = realpath($ROOT . '/public/uploads');
        $real = realpath($ROOT . '/public' . $att['att_dir']);
        if ($real && $uploadsRoot && str_starts_with($real, $uploadsRoot . DIRECTORY_SEPARATOR)) {
            if (!@unlink($real) && file_exists($real)) throw new RuntimeException("附件物理文件删除失败: $real");
        }
        return true;
    });
}

// —— 拉黑(删除客户 C 及其消息)+ 登出 ——
// 级联删除范围补全(#48):C 已被投诉、有 auxiliary 转接绑定,拉黑前仍在;标签在 427/428 两行
// 打标又立即删标测过一轮 delete 端点,这里重新打一次专供本段断言(#48 断言不复用会被清空的状态)
check('PUT user/label/:id 打标(供#48拉黑级联断言重新打标)', req('PUT', "api/kefu/user/label/$cId", ['label_ids' => [$labelId], 'un_label_ids' => []]));
$labelBefore = $pdo->query("select count(*) from {$PREFIX}chat_user_label_assist where user_id=$cId and label_id=$labelId")->fetchColumn();
assert_true('拉黑前 label_assist 行存在(前置条件)', (int)$labelBefore > 0);
$complainBefore = $pdo->prepare("select count(*) from {$PREFIX}chat_complain where user_id=?");
$complainBefore->execute([$cId]);
assert_true('拉黑前 complain 行存在(前置条件)', (int)$complainBefore->fetchColumn() > 0);
$auxBefore = $pdo->prepare("select count(*) from {$PREFIX}auxiliary where binding_id=? and type=0");
$auxBefore->execute([$cId]);
assert_true('拉黑前 auxiliary 行存在(前置条件)', (int)$auxBefore->fetchColumn() > 0);

// dialogue 的 user_id 方向(#48 新增的删除方向):此前 savelog 种的两条消息都是客服发给客户
// (user_id=kefu,to_user_id=C),只命中旧有的 to_user_id 删除——直接种一条客户发给客服的消息,
// 真正让 delete(['user_id'=>$cId]) 这一行有东西可删,而不是断言一个从未被命中的空操作
$pdo->prepare("insert into {$PREFIX}chat_service_dialogue_record (appid,mer_id,msn,user_id,to_user_id,is_tourist,add_time,type,remind,msn_type,is_send,other,guid) values (?,0,?,?,?,0,?,0,0,1,1,'','')")
    ->execute([$appid, "{$T}客户发来的消息", $cId, $auId, time()]);
$dlgUserDirBefore = $pdo->prepare("select count(*) from {$PREFIX}chat_service_dialogue_record where user_id=?");
$dlgUserDirBefore->execute([$cId]);
assert_true('拉黑前 dialogue(user_id 方向)行存在(前置条件)', (int)$dlgUserDirBefore->fetchColumn() > 0);

// 授权校验(#84 复审):拉黑端点原先直接拿路径 id 硬删,未验证目标是本 appid 下的客户
// (而非客服自己的 chat_user 行)——用客服 B 的 chat_user.id($buId,is_kefu=1)试探,必须被拒
check('PUT user/status/:id 拒绝对客服自身 chat_user 行生效(#84 复审)', req('PUT', "api/kefu/user/status/$buId"), 400, ['msg' => '用户不存在']);
$buStillThere = $pdo->query("select count(*) from {$PREFIX}chat_user where id=$buId")->fetchColumn();
assert_true('客服 B 的 chat_user 行未被误删', (int)$buStillThere === 1);
// 权威判据回归(#87 cc-review 三轮复审):客服 F 的 is_kefu 字段本身是 0,原判据(is_kefu=0
// 即当客户处理)会误放行拉黑硬删——getLockedScopedUser 必须靠查 chat_service 权威表拒绝
check('PUT user/status/:id 拒绝is_kefu字段不可信的客服账号(#87 cc-review)', req('PUT', "api/kefu/user/status/$fuId"), 400, ['msg' => '用户不存在']);
$fuStillThere = $pdo->query("select count(*) from {$PREFIX}chat_user where id=$fuId")->fetchColumn();
assert_true('is_kefu不可信的客服账号未被误删(#87 cc-review)', (int)$fuStillThere === 1);
// 跨租户负向(#84 二次复审):$foreignCId 是另一个 appid 下的普通客户,当前登录客服的 appid
// 匹配不上,同样必须被拒——只测 is_kefu 分支覆盖不到这条 appid 分支
check('PUT user/status/:id 拒绝跨租户客户(#84 二次复审)', req('PUT', "api/kefu/user/status/$foreignCId"), 400, ['msg' => '用户不存在']);
$foreignStillThere = $pdo->query("select count(*) from {$PREFIX}chat_user where id=$foreignCId")->fetchColumn();
assert_true('外来租户客户行未被误删', (int)$foreignStillThere === 1);

// createUser 24h 身份缓存失效(#84 复审):先模拟 ApplicationServices::createUser 会写入的那个
// key,拉黑后断言它被清空——不清的话同一外部 uid 在缓存有效期内重连会直接拿到已删除的 id
$cUid = $pdo->query("select uid from {$PREFIX}chat_user where id=$cId")->fetchColumn();
$cacheKey = "{$appid}-{$cUid}";
exec($REDIS_CLI . ' set ' . escapeshellarg($cacheKey) . ' ' . escapeshellarg('__smoke_seed__') . ' EX 60', $o1, $rc1);
if ($rc1 !== 0) throw new RuntimeException('redis set 失败,无法验证 #84 缓存失效断言');
assert_true('拉黑前身份缓存已写入(前置条件)', trim(shell_exec($REDIS_CLI . ' exists ' . escapeshellarg($cacheKey))) === '1');

check('PUT user/status/:id 拉黑', req('PUT', "api/kefu/user/status/$cId"));
$gone = $pdo->query("select count(*) from {$PREFIX}chat_user where id=$cId")->fetchColumn();
assert_true('拉黑后客户行已删除', (int)$gone === 0);
$labelAfter = $pdo->query("select count(*) from {$PREFIX}chat_user_label_assist where user_id=$cId")->fetchColumn();
assert_true('拉黑后 label_assist 行已清(#48)', (int)$labelAfter === 0);
$complainAfter = $pdo->prepare("select count(*) from {$PREFIX}chat_complain where user_id=?");
$complainAfter->execute([$cId]);
assert_true('拉黑后 complain 行已清(#48)', (int)$complainAfter->fetchColumn() === 0);
$auxAfter = $pdo->prepare("select count(*) from {$PREFIX}auxiliary where binding_id=? and type=0");
$auxAfter->execute([$cId]);
assert_true('拉黑后 auxiliary 行已清(#48)', (int)$auxAfter->fetchColumn() === 0);
$dlgUserDirAfter = $pdo->prepare("select count(*) from {$PREFIX}chat_service_dialogue_record where user_id=?");
$dlgUserDirAfter->execute([$cId]);
assert_true('拉黑后 dialogue(user_id 方向)行已清(#48,此前从未删除)', (int)$dlgUserDirAfter->fetchColumn() === 0);
assert_true('拉黑后 createUser 身份缓存已失效(#84 复审)', trim(shell_exec($REDIS_CLI . ' exists ' . escapeshellarg($cacheKey))) === '0');

check('POST user/logout', req('POST', 'api/kefu/user/logout'));

} finally {
    run_cleanup();
}

// ============================= 路由面核对(冻结基线 + 覆盖率) =============================
echo "---- 路由面核对 ----\n";
exec('cd ' . escapeshellarg($ROOT) . ' && php think route:list 2>/dev/null', $routeOut, $routeRc);
@unlink($ROOT . '/runtime/route_list.php'); // route:list 顺带落的 runtime 文件,避免污染工作树
$actual = []; // "METHOD rule" => target
foreach ($routeOut as $line) {
    if (!preg_match('/^\|\s*(api\/kefu\S*)\s*\|\s*(\S+)\s*\|\s*(\S+)\s*\|/', $line, $m)) continue;
    if (str_contains($m[1], '<MISS>')) continue;
    $actual[strtoupper($m[3]) . "\t" . $m[1]] = $m[2];
}
$uncovered = []; $baselineDrift = [];
if ($routeRc !== 0 || count($actual) < 40) {
    $baselineDrift[] = "route:list 执行失败或解析数异常 (rc=$routeRc, parsed=" . count($actual) . ")";
} else {
    // 与冻结基线(tests/kefu-routes-baseline.tsv,= TP6 协议面)双向比对
    $baselineFile = __DIR__ . '/kefu-routes-baseline.tsv';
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
