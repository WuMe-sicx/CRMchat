#!/usr/bin/env php
<?php
/**
 * mobile 组 API 冒烟(issue #6):全部 api/mobile 路由实测调用,断言无 PHP 级致命错误、
 * 响应为冻结的 {status,msg[,data]} 信封(ADR-0002)、路由面与冻结基线一致。
 *
 * 用法: php tests/mobile-api-smoke.php [BASE_URL]
 * 前置: 服务已启动、redis-cli 可达应用同一 Redis、.env 已配置(读 DB 做种子/清理)
 * 守卫: 同 admin/kefu 冒烟——BASE_URL 与 .env 数据库主机都必须是本地回环(SMOKE_DB_OK=1
 *       可放行远程库),flock 单实例锁;仍会向该库写入并清理测试数据——只在一次性/开发库运行。
 *       锁不约束应用服务进程本身:若冒烟期间有真实用户同时操作,eb_cache 全表还原与
 *       测试期缓存写入存在覆盖窗口——本脚本假定单用户开发库,不为并发真实操作设防(同 admin 票取舍)。
 * 注意: 必须指向多进程服务(swoole/nginx)。php -S 单线程服务器会在附件上传处自死锁,
 *       且 getRecord 的 Swoole\Timer 欢迎语路径无事件循环。
 *
 * 种子与零残留策略:
 *  - mobile 组鉴权是应用级 token(Encrypter 加密 JSON,存于 eb_application.token/token_md5),
 *    直接取真实应用行的 token 只读使用(不改该行);完整 token 与 32 位 md5 形式两条解析路径均覆盖;
 *  - SQL 种一个在线客服 K(welcome_words 置空:getRecord 的 Timer 欢迎语路径判空即返,零写入)
 *    与一个已知 uid 的用户 M(remarks=SEED_MARK 标记);getRecord 一律带 kefu_id=K 钉死派单,
 *    不受库内其它在线客服影响;
 *  - getRecord 游客路径会自建 chat_user 行 + Redis '<appid>-<uid>' 键(createUser):按响应
 *    返回的 uid/user_id 登记精确清理;record/dialogue 表按全部种子/游客 user_id 双向清扫;
 *  - start_uploads_<appid> 上传计数器键属真实应用:预飞行快照,清理时还原原值(不存在则删除);
 *  - eb_cache 在任何 HTTP 请求前全表快照(adv/getCache/setCache 走 getDbCache/setDbCache,
 *    有插默认行/删过期行副作用),清理时事务内整表还原;
 *  - 反馈行按 rela_name=$T 清扫;附件按响应 name 定位删除行与物理文件;
 *  - 外部状态收尾注册进统一清理栈(清理器先于任何 INSERT 注册,按唯一名/登记 id 删除),
 *    正常与 shutdown 路径均执行;每条清理校验结果,失败计入退出码。
 *
 * 致命错误判据与冻结断言同 admin/kefu 冒烟:信封 HTTP 恒 200、status 严格比较、
 * 预期失败路径锁冻结文案。存量致命(KNOWN_DEAD,git 初始导入即如此)按冻结特征断言,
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
$lockFh = fopen(sys_get_temp_dir() . '/crmchat-mobile-smoke.lock', 'c');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "拒绝执行:已有另一个 mobile-api-smoke 实例在运行\n");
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
// 已知存量致命(git 初始导入 5aec898 即如此;行为冻结只记录不修,追踪 issue 另开)。
// setCache(#30)终局为删除端点:零调用方且任意 mobile token 可覆写 kf_adv 等全局键(#80 复审)。
// KNOWN_DEAD 现为空,机制保留备后用。
$KNOWN_DEAD = [];

function req(string $method, string $path, ?array $body = null, array $opts = []): array
{
    global $BASE, $TOKEN, $covered;
    $covered[] = strtoupper($method) . ' ' . ltrim(parse_url($path, PHP_URL_PATH), '/');
    $ch = curl_init($BASE . '/' . ltrim($path, '/'));
    $headers = $opts['headers'] ?? [];
    if (($TOKEN ?? null) && empty($opts['noauth'])) $headers[] = 'Authori-zation: Bearer ' . $TOKEN;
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
 * @param array $opts msg=冻结业务文案(精确比对,预期失败路径必须给出——
 *                    防 TypeError/DbException 等真实异常伪装成业务 400);
 *                    dead=KNOWN_DEAD 键名(按冻结特征断言)
 */
function check(string $name, array $resp, $want = 200, array $opts = []): mixed
{
    global $pass, $fail, $fatal, $knownDead, $KNOWN_DEAD;
    [$json, $raw, $http] = $resp;
    $wants = (array)$want;
    if (($deadKey = $opts['dead'] ?? null) !== null) {
        // 存量致命同样受信封冻结约束:JSON 信封 + HTTP 200 + status===400(严格)+ 冻结错误特征
        $dead = $KNOWN_DEAD[$deadKey];
        $msg = (string)($json->msg ?? '');
        $envelopeOk = is_object($json) && property_exists($json, 'status') && property_exists($json, 'msg')
            && $http === 200 && $json->status === 400;
        if ($envelopeOk && preg_match($dead['expect'], $msg)) {
            $knownDead[] = "$name → 特征符合冻结表现 (" . mb_substr($msg, 0, 50) . ")";
        } else {
            $fatal[] = "$name → 已知存量致命表现漂移 (http=$http, status=" . var_export($json->status ?? null, true) . "): " . mb_substr($msg ?: $raw, 0, 100);
            $fail++; echo "FATAL $name 存量致命表现漂移\n";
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

/** 协议面自定义断言(结构键、持久化值等) */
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
            $fn();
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
const SEED_MARK = '__smoke_seed_mobile__'; // mobile 专属标记:与 kefu/admin 冒烟互不误删(各脚本锁互不相扣)

// 上传存储守卫:upload_type 非本地(1)时中止——云存储(七牛/OSS/COS)会产生本脚本
// 无法回收的远端对象。服务端实际取值链是 Redis 缓存(system_config:upload_type,最长缓存
// 30 天)优先于 DB,故两处都必须为本地:只读校验,不走 sys_config()(避免预检自身写缓存)
$utStmt = $pdo->prepare("select value from {$PREFIX}system_config where menu_name='upload_type' and status=1");
$utStmt->execute();
$uploadType = json_decode((string)$utStmt->fetchColumn(), true);
if ($uploadType !== null && (int)$uploadType !== 1) {
    fwrite(STDERR, "拒绝执行:DB upload_type=" . var_export($uploadType, true) . " 非本地存储,上传用例会产生不可回收的云端对象\n");
    exit(2);
}
exec("$REDIS_CLI --scan --pattern '*system_config:upload_type' 2>/dev/null", $utKeys, $utRc);
if ($utRc !== 0) { fwrite(STDERR, "拒绝执行:无法探测 upload_type 缓存键(redis rc=$utRc)\n"); exit(2); }
foreach (array_filter($utKeys) as $utk) {
    $raw = trim((string)shell_exec("$REDIS_CLI get " . escapeshellarg($utk)));
    $eff = is_numeric($raw) ? (int)$raw : (int)(@unserialize($raw) ?: 0);
    if ($eff !== 1) {
        fwrite(STDERR, "拒绝执行:缓存 $utk=" . var_export($raw, true) . " 非本地存储(服务端以缓存值为准)\n");
        exit(2);
    }
}

// 应用级 token(只读使用真实应用行,不改动)
$appRow = $pdo->query("select appid, token, token_md5 from {$PREFIX}application where is_delete=0 limit 1")->fetch(PDO::FETCH_ASSOC);
if (!$appRow || !$appRow['token']) { fwrite(STDERR, "库中无可用 application 行(token 为空),中止\n"); exit(2); }
$appid = $appRow['appid'];
$TOKEN = null; // 未鉴权用例之后才赋值

// 历史强杀残留的种子清扫(chat_service 按 account 前缀、chat_user 按 remarks 标记)
foreach ($pdo->query("select id, user_id from {$PREFIX}chat_service where account like 'smokemb%'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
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

// 种子/游客唯一名先行确定,全部清理器在任何 INSERT 与 HTTP 请求之前注册——
// 无论请求成功、超时还是响应损坏,shutdown 兜底都能按标记查出并收尾
$ACC_K = 'smokemb' . bin2hex(random_bytes(6));
$TOURIST_NICK = "{$T}游客标记"; // 游客请求携带该 nickname,createUser 原样落库,清理按它反查
$sweepUserIds = []; // record/dialogue 双向清扫的 user_id 集合,种子建立后登记
on_cleanup('删除种子客服/用户(按唯一名)', function () use ($pdo, $PREFIX, $ACC_K) {
    $st = $pdo->prepare("delete from {$PREFIX}chat_service where account=?");
    $st->execute([$ACC_K]);
    $st = $pdo->prepare("delete from {$PREFIX}chat_user where remarks=?");
    $st->execute([SEED_MARK]);
});
on_cleanup('游客行清理(按 nickname 标记反查,不依赖响应)', function () use ($pdo, $PREFIX, $appid, $TOURIST_NICK, $REDIS_CLI) {
    $st = $pdo->prepare("select id, uid from {$PREFIX}chat_user where appid=? and nickname=?");
    $st->execute([$appid, $TOURIST_NICK]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $in = (int)$row['id'];
        $pdo->exec("delete from {$PREFIX}chat_service_record where user_id=$in or to_user_id=$in");
        $pdo->exec("delete from {$PREFIX}chat_service_dialogue_record where user_id=$in or to_user_id=$in");
        $pdo->prepare("delete from {$PREFIX}chat_user where id=?")->execute([$in]);
        // createUser 的 '<appid>-<uid>' 缓存键(尾锚定精确删除并复核)
        exec("$REDIS_CLI --scan --pattern " . escapeshellarg('*' . $appid . '-' . $row['uid']) . " 2>/dev/null", $ks, $rc);
        if ($rc !== 0) throw new RuntimeException("redis scan 失败 rc=$rc");
        foreach (array_filter($ks) as $rk) {
            exec("$REDIS_CLI del " . escapeshellarg($rk) . " >/dev/null 2>&1", $o, $rc2);
            if ($rc2 !== 0) throw new RuntimeException("redis del 失败 rc=$rc2 ($rk)");
        }
        $ks = [];
    }
});
on_cleanup('清扫种子关联的 record/dialogue 行', function () use ($pdo, $PREFIX, &$sweepUserIds) {
    if (!$sweepUserIds) return;
    $in = implode(',', array_map('intval', $sweepUserIds));
    $pdo->exec("delete from {$PREFIX}chat_service_record where user_id in ($in) or to_user_id in ($in)");
    $pdo->exec("delete from {$PREFIX}chat_service_dialogue_record where user_id in ($in) or to_user_id in ($in)");
});
on_cleanup("反馈行清扫({$T}%)", function () use ($pdo, $PREFIX, $T) {
    $pdo->prepare("delete from {$PREFIX}chat_service_feedback where rela_name like ?")->execute([$T . '%']);
});
// 附件差集清理(双保险,均不依赖响应体):
// 1) DB 行:att_id 水位差集回收;2) 物理文件:上传目录(store/comment 及缩略/水印 thumb_water)
//    文件集合差集回收——覆盖"文件已落盘但附件行未写入"的失败窗口与派生图残留
$attWatermark = (int)$pdo->query("select coalesce(max(att_id),0) from {$PREFIX}system_attachment")->fetchColumn();
$listUploadTree = function () use ($ROOT): array {
    $files = []; $dirs = [];
    foreach (['store/comment', 'thumb_water'] as $sub) {
        $dir = $ROOT . '/public/uploads/' . $sub;
        if (!is_dir($dir)) continue;
        $dirs[realpath($dir)] = true; // 根目录本身也入集:测试前已存在则受快照保护,本轮新建且清空后可回收
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            if ($f->isFile()) $files[$f->getRealPath()] = true;
            elseif ($f->isDir()) $dirs[$f->getRealPath()] = true;
        }
    }
    return [$files, $dirs];
};
[$uploadFileSnap, $uploadDirSnap] = $listUploadTree();
on_cleanup('上传附件差集清理(att_id 水位 + 目录文件差集)', function () use ($pdo, $PREFIX, $attWatermark, $ROOT, $listUploadTree, $uploadFileSnap, $uploadDirSnap) {
    $rows = $pdo->query("select att_id from {$PREFIX}system_attachment where att_id > $attWatermark and module_type=2 and att_dir like '%store/comment%'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $attId) $pdo->prepare("delete from {$PREFIX}system_attachment where att_id=?")->execute([(int)$attId]);
    $uploadsRoot = realpath($ROOT . '/public/uploads');
    [$filesNow, $dirsNow] = $listUploadTree();
    foreach (array_keys(array_diff_key($filesNow, $uploadFileSnap)) as $newFile) {
        if ($uploadsRoot && str_starts_with($newFile, $uploadsRoot . DIRECTORY_SEPARATOR)) {
            if (!@unlink($newFile) && file_exists($newFile)) throw new RuntimeException("附件物理文件删除失败: $newFile");
        }
    }
    // 本轮新建且已空的目录按深度倒序移除(快照中原有目录一律保留)
    $newDirs = array_keys(array_diff_key($dirsNow, $uploadDirSnap));
    usort($newDirs, fn($a, $b) => strlen($b) <=> strlen($a));
    foreach ($newDirs as $nd) {
        if ($uploadsRoot && str_starts_with($nd, $uploadsRoot . DIRECTORY_SEPARATOR) && is_dir($nd)
            && !(new FilesystemIterator($nd, FilesystemIterator::SKIP_DOTS))->valid()) {
            if (!@rmdir($nd)) throw new RuntimeException("空目录移除失败: $nd");
        }
    }
});

// Redis:start_uploads_<appid> 属真实应用的滚动计数器——快照原值与「绝对到期点」(PTTL+快照时刻),
// 清理时按剩余毫秒精确还原:已到期删除、-1 才还原为永久,不把临期计数器续命
$redisScan = function (string $pat) use ($REDIS_CLI): array {
    exec("$REDIS_CLI --scan --pattern " . escapeshellarg($pat) . " 2>/dev/null", $out, $rc);
    if ($rc !== 0) throw new RuntimeException("redis scan 失败 rc=$rc ($pat)");
    return array_filter($out);
};
$uploadSnap = []; // 完整键名 => [原值, 原PTTL毫秒(-1=永久), 快照时刻毫秒]
foreach ($redisScan("*start_uploads_{$appid}") as $k) {
    $pttl = (int)trim((string)shell_exec("$REDIS_CLI pttl " . escapeshellarg($k)));
    if ($pttl === -2) continue; // scan 与读取之间已过期:视同原不存在
    $uploadSnap[$k] = [trim((string)shell_exec("$REDIS_CLI get " . escapeshellarg($k))), $pttl, (int)(microtime(true) * 1000)];
}
on_cleanup('Redis 还原上传计数器(原值+绝对到期点)', function () use ($REDIS_CLI, $redisScan, $appid, $uploadSnap) {
    foreach ($redisScan("*start_uploads_{$appid}") as $k) {
        if (isset($uploadSnap[$k])) {
            [$val, $pttl, $t0] = $uploadSnap[$k];
            if ($pttl === -1) {
                exec("$REDIS_CLI set " . escapeshellarg($k) . " " . escapeshellarg($val) . " >/dev/null", $o, $rc);
            } else {
                $remain = $pttl - ((int)(microtime(true) * 1000) - $t0);
                if ($remain <= 0) exec("$REDIS_CLI del " . escapeshellarg($k) . " >/dev/null", $o, $rc);
                else exec("$REDIS_CLI set " . escapeshellarg($k) . " " . escapeshellarg($val) . " PX $remain >/dev/null", $o, $rc);
            }
        } else {
            exec("$REDIS_CLI del " . escapeshellarg($k) . " >/dev/null", $o, $rc);
        }
        if ($rc !== 0) throw new RuntimeException("redis 还原失败 rc=$rc ($k)");
    }
});

// TagSet 元数据:CacheService::set 会把 getCacheKey 后的成员(<缓存前缀>start_uploads_<appid>)
// SADD 进全局标签集(<缓存前缀><自定义tag前缀>CRMEB:md5(_cached_...))——前缀均不可假设为空,
// 键与成员都按后缀匹配。快照全部匹配标签集内以该后缀结尾的成员;清理时对「新增成员」精确 SREM
$tagMemberSuffix = "start_uploads_{$appid}";
$tagScanPat = '*CRMEB:' . md5('_cached_1515146130');
$tagSmembers = function (string $tk) use ($REDIS_CLI): array {
    exec("$REDIS_CLI smembers " . escapeshellarg($tk), $out, $rc);
    if ($rc !== 0) throw new RuntimeException("redis smembers 失败 rc=$rc ($tk)");
    return array_filter($out);
};
$tagSnap = []; // 标签集键 => [成员 => true](仅计数器后缀成员)
foreach ($redisScan($tagScanPat) as $tk) {
    foreach ($tagSmembers($tk) as $m) {
        if (str_ends_with($m, $tagMemberSuffix)) $tagSnap[$tk][$m] = true;
    }
}
on_cleanup('TagSet 新增成员回收(全部匹配标签集)', function () use ($REDIS_CLI, $redisScan, $tagSmembers, $tagScanPat, $tagMemberSuffix, $tagSnap) {
    foreach ($redisScan($tagScanPat) as $tk) {
        foreach ($tagSmembers($tk) as $m) {
            if (!str_ends_with($m, $tagMemberSuffix) || isset($tagSnap[$tk][$m])) continue;
            exec("$REDIS_CLI srem " . escapeshellarg($tk) . " " . escapeshellarg($m) . " >/dev/null", $o, $rc);
            if ($rc !== 0) throw new RuntimeException("redis srem 失败 rc=$rc ($tk $m)");
        }
    }
});

// eb_cache 全表快照:getDbCache/setDbCache 在任意一次读写时都会删过期行/插默认行,只能整表精确还原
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
});

// 种子:在线客服 K(welcome_words 置空 → Timer 欢迎语路径零写入)+ 已知 uid 用户 M
$uidStmt = $pdo->prepare("select coalesce(max(uid),0)+1 from {$PREFIX}chat_user where appid=?");
$seedUser = function (string $nickname, int $isKefu) use ($pdo, $PREFIX, $appid, $uidStmt): array {
    $uidStmt->execute([$appid]);
    $newUid = (int)$uidStmt->fetchColumn();
    $pdo->prepare("insert into {$PREFIX}chat_user (uid,group_id,nickname,remark_nickname,openid,avatar,phone,last_ip,appid,remarks,is_delete,is_kefu,is_tourist,type,sex,online,version) values (?,0,?,'','','/statics/system/head_pic.png','','',?,?,0,?,0,0,0,0,'')")
        ->execute([$newUid, $nickname, $appid, SEED_MARK, $isKefu]);
    return [(int)$pdo->lastInsertId(), $newUid];
};
[$kUserId, $kUid] = $seedUser("{$T}客服K", 1);
[$mUserId, $mUid] = $seedUser("{$T}用户M", 0);
$sweepUserIds[] = $kUserId;
$sweepUserIds[] = $mUserId;
$pdo->prepare("insert into {$PREFIX}chat_service (appid,mer_id,user_id,online,account,password,avatar,nickname,phone,add_time,status,notify,customer,uniqid,is_app,is_backstage,auto_reply,welcome_words,update_time,ip,client_id) values (?,0,?,1,?,?,'/statics/system/head_pic.png',?,'19800000002',?,1,0,1,'',0,0,0,'',0,'','')")
    ->execute([$appid, $kUserId, $ACC_K, password_hash(bin2hex(random_bytes(12)), PASSWORD_BCRYPT), "{$T}客服K", time()]);
$kSid = (int)$pdo->lastInsertId();

// ============================= 主流程 =============================
try {

// —— 未鉴权(应用级 token 缺失/伪造,冻结文案)——
check('GET service/adv 无token被拒', req('GET', 'api/mobile/service/adv', null, ['noauth' => true]), 400, ['msg' => '无效TOKEN']);
$TOKEN = 'garbage-token-' . $T;
check('GET service/adv 伪token被拒', req('GET', 'api/mobile/service/adv'), 400, ['msg' => '无效TOKEN']);

// MISS 路由:未知路径 404;OPTIONS 预检 200 'ok'(CORS 协议面,H5 跨域必经)
[, , $http404] = req('GET', 'api/mobile/definitely/not/exists', null, ['noauth' => true]);
assert_true('MISS 路由未知路径 404', $http404 === 404, "http=$http404");
[, $optRaw, $optHttp] = req('OPTIONS', 'api/mobile/service/adv', null, ['noauth' => true, 'headers' => ['Origin: http://127.0.0.1:8080']]);
assert_true("OPTIONS 预检 200+'ok'", $optHttp === 200 && trim($optRaw) === 'ok', "http=$optHttp body=" . mb_substr($optRaw, 0, 40));

// —— 应用 token 两种形态(完整加密串 / 32 位 md5 桩)——
$TOKEN = $appRow['token'];
$adv = check('GET service/adv 完整token', req('GET', 'api/mobile/service/adv'));
assert_true('adv 返回 content 键', is_object($adv) && property_exists($adv, 'content'));
$TOKEN = $appRow['token_md5'];
check('GET service/adv md5桩token', req('GET', 'api/mobile/service/adv'));
$TOKEN = $appRow['token'];

// —— 反馈 ——
$fb = check('GET service/feedback 页面文案', req('GET', 'api/mobile/service/feedback'));
assert_true('feedback 返回 feedback 键', is_object($fb) && property_exists($fb, 'feedback'));
check('POST service/feedback 保存', req('POST', 'api/mobile/service/feedback', ['rela_name' => $T, 'phone' => '13800000000', 'content' => "{$T}反馈内容"]), 200, ['msg' => '保存成功']);
$fbRow = $pdo->prepare("select count(*) from {$PREFIX}chat_service_feedback where rela_name=?");
$fbRow->execute([$T]);
assert_true('feedback 已落库', (int)$fbRow->fetchColumn() === 1);
check('POST service/feedback 缺手机号被拒', req('POST', 'api/mobile/service/feedback', ['rela_name' => $T, 'phone' => '', 'content' => 'x']), 400, ['msg' => '请输入手机号']);

// —— 缓存读写(eb_cache,快照还原兜底)——
// 白名单收紧(#36/#87):getCache 原样透传客户端 key 给 getDbCache,可枚举读取 system_cache
// 任意行(如 <adminId>_product_data);改为只放行 user_agreement/kf_adv 两个已知公开只读键。
// 正向用例改用白名单键 user_agreement(不假设其既有内容,只断言结构与落库口径)
$cv = check('GET service/cache/:key 白名单键(user_agreement,#36)', req('GET', 'api/mobile/service/cache/user_agreement'));
assert_true('cache 白名单键返回 value 键', is_object($cv) && property_exists($cv, 'value'));
$rawCache = $pdo->prepare("select result from {$PREFIX}cache where `key`=?");
$rawCache->execute(['user_agreement']);
assert_true('cache 白名单键有落库值', $rawCache->fetchColumn() !== false);
// 负向用例:非白名单 key 一律拒绝,且不落库(fail-closed 在写入前拦截)
$cacheKey = "{$T}_mkey";
check('GET service/cache/:key 非白名单key被拒(#36)', req('GET', "api/mobile/service/cache/$cacheKey"), 400, ['msg' => '参数有误']);
$probeRow = $pdo->prepare("select count(*) from {$PREFIX}cache where `key`=?");
$probeRow->execute([$cacheKey]);
assert_true('非白名单key未落库(#36)', (int)$probeRow->fetchColumn() === 0);
// #30 终局(#80 复审):setCache 全仓库零调用方,却允许任意 mobile token 覆写 kf_adv/user_agreement
// 等管理员全局键——端点删除。授权负例:即便携带合法 token 写敏感键也必须 404(路由 miss)
[, , $scHttp] = req('POST', 'api/mobile/service/cache', ['key' => 'kf_adv', 'value' => 'pwned']);
assert_true('POST service/cache 端点已删除(越权写全局缓存面收口)', $scHttp === 404, "http=$scHttp");
$advRaw = $pdo->prepare("select result from {$PREFIX}cache where `key`='kf_adv'");
$advRaw->execute();
assert_true('kf_adv 未被越权写入', $advRaw->fetchColumn() !== json_encode('pwned'));

// —— 聊天记录(getRecord:钉死 kefu_id=K,规避库内其它在线客服的随机派单)——
$rec = check('GET user/record 已知uid', req('GET', "api/mobile/user/record?uid=$mUid&kefu_id=$kSid&limit=10&idTo=0"));
foreach (['to_user_id', 'is_tourist', 'uid', 'user_id', 'site_name', 'nickname', 'avatar', 'to_user_nickname', 'to_user_avatar', 'serviceList'] as $rk) {
    assert_true("record 结构键 $rk 存在", is_object($rec) && property_exists($rec, $rk));
}
assert_true('record 派单钉死到种子客服K', is_object($rec) && (int)$rec->to_user_id === $kUserId, 'to_user_id=' . var_export($rec->to_user_id ?? null, true));
assert_true('record 非游客', is_object($rec) && (int)$rec->is_tourist === 0);

// #55 回归:带新 avatar 重连(getRecord 头像变更分支修复前把 nickname 误赋为头像 URL)
$newAvatar = "/statics/system/{$T}_ava.png";
check('GET user/record 带新 avatar 重连(#55)', req('GET', "api/mobile/user/record?uid=$mUid&kefu_id=$kSid&limit=10&idTo=0&avatar=" . urlencode($newAvatar)));
$nrow = $pdo->prepare("select nickname, avatar from {$PREFIX}chat_user where appid=? and uid=?");
$nrow->execute([$appid, $mUid]);
$nv = $nrow->fetch(PDO::FETCH_ASSOC);
assert_true('avatar 已更新且 nickname 未被覆写为 URL(#55)', $nv && $nv['avatar'] === $newAvatar && $nv['nickname'] === "{$T}用户M", var_export($nv, true));

// 游客请求携带唯一 nickname 标记(createUser 原样落库):清理按标记反查,不依赖本响应成功
$rec2 = check('GET user/record 游客自动建号', req('GET', "api/mobile/user/record?kefu_id=$kSid&limit=10&idTo=0&nickname=" . urlencode($TOURIST_NICK)));
assert_true('游客路径 is_tourist=1', is_object($rec2) && (int)$rec2->is_tourist === 1);
$trow = $pdo->prepare("select is_tourist from {$PREFIX}chat_user where appid=? and nickname=?");
$trow->execute([$appid, $TOURIST_NICK]);
assert_true('游客 chat_user 行已建(按标记反查)且 is_tourist=1', (string)$trow->fetchColumn() === '1');

// —— 上传(#29 修复前 getFileHeaders 回环请求自身,php -S 单线程必自死锁)——
$png = sys_get_temp_dir() . "/{$T}.png";
$im = imagecreatetruecolor(2, 2); imagepng($im, $png); imagedestroy($im);
on_cleanup('删除临时 PNG', fn() => @unlink($png));
$upData = check('POST service/upload 本地上传', req('POST', 'api/mobile/service/upload', ['file' => new CURLFile($png, 'image/png', "{$T}.png")], ['multipart' => true]));
// 清理由预注册的 att_id 水位差集回收(不依赖响应);此处仅按响应 name 断言落库
$attName = $upData->name ?? '';
$attStmt = $pdo->prepare("select count(*) from {$PREFIX}system_attachment where name=? and module_type=2");
$attStmt->execute([$attName]);
assert_true('上传附件已落库(按响应 name 定位)', (int)$attStmt->fetchColumn() === 1, "name=$attName");

// #29 回归:php -S 单线程下上传不死锁(自拉临时实例,共享同一 DB/Redis,附件由水位差集回收)
// 端口先探占用再绑定,防撞上他人服务导致误测
$phpsPort = 0;
for ($i = 0; $i < 5 && !$phpsPort; $i++) {
    $cand = 18000 + random_int(100, 999);
    if ($fp = @fsockopen('127.0.0.1', $cand, $errno, $errstr, 0.2)) { fclose($fp); continue; }
    $phpsPort = $cand;
}
if (!$phpsPort) throw new RuntimeException('php -S 候选端口连续 5 次被占用');
$phpsProc = proc_open(
    ['php', '-S', "127.0.0.1:$phpsPort", '-t', 'public', 'public/router.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $phpsPipes, $ROOT
);
// 立即登记清理:断言路径外任何异常都不会遗留实例(末尾正常终止后 is_resource=false 自然跳过)
on_cleanup('终止临时 php -S 实例', function () use (&$phpsProc) {
    if (is_resource($phpsProc)) { @proc_terminate($phpsProc); @proc_close($phpsProc); }
    return true;
});
$phpsUp = false;
for ($i = 0; $i < 50 && !$phpsUp; $i++) {
    if ($fp = @fsockopen('127.0.0.1', $phpsPort, $errno, $errstr, 0.2)) { fclose($fp); $phpsUp = true; }
    else usleep(100000);
}
if (!$phpsUp) {
    assert_true('php -S 临时实例可启动', false, "port=$phpsPort");
} else {
    $ch = curl_init("http://127.0.0.1:$phpsPort/api/mobile/service/upload");
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authori-zation: Bearer ' . $TOKEN],
        CURLOPT_POSTFIELDS => ['file' => new CURLFile($png, 'image/png', "{$T}_phps.png")],
        CURLOPT_TIMEOUT => 20, // 修复前:回环自死锁,此处必超时
    ]);
    $phpsRaw = curl_exec($ch);
    curl_close($ch);
    $phpsJson = json_decode((string)$phpsRaw);
    assert_true('php -S 下上传不死锁(#29)', is_object($phpsJson) && (int)($phpsJson->status ?? 0) === 200, 'raw=' . mb_substr((string)$phpsRaw, 0, 80));
    //落库断言兼身份证明:端口被第三方抢占时不会有本库附件行,fail-loud
    $phpsName = $phpsJson->data->name ?? '';
    $attStmt->execute([$phpsName]);
    assert_true('php -S 上传附件已落库', $phpsName !== '' && (int)$attStmt->fetchColumn() === 1, "name=$phpsName");
}
proc_terminate($phpsProc);
proc_close($phpsProc);

// Timer 欢迎语路径在 1 秒后触发(种子客服 welcome_words 为空应零写入);等待其落定再进入清理,
// 使"零残留"断言覆盖异步路径
usleep(1500000);
$dlgStmt = $pdo->prepare("select count(*) from {$PREFIX}chat_service_dialogue_record where user_id=? or to_user_id=?");
$dlgStmt->execute([$kUserId, $kUserId]);
assert_true('欢迎语路径零写入(welcome_words 为空)', (int)$dlgStmt->fetchColumn() === 0);

} finally {
    run_cleanup();
}

// ============================= 路由面核对(冻结基线 + 覆盖率) =============================
echo "---- 路由面核对 ----\n";
// route:list 会覆盖 runtime/route_list.php:先快照既有内容,核对后原样还原(原不存在则删除)
$rlFile = $ROOT . '/runtime/route_list.php';
$rlOld = is_file($rlFile) ? file_get_contents($rlFile) : null;
exec('cd ' . escapeshellarg($ROOT) . ' && php think route:list 2>/dev/null', $routeOut, $routeRc);
if ($rlOld === null) @unlink($rlFile);
else file_put_contents($rlFile, $rlOld);
$actual = []; // "METHOD rule" => target
foreach ($routeOut as $line) {
    if (!preg_match('/^\|\s*(api\/mobile\S*)\s*\|\s*(\S+)\s*\|\s*(\S+)\s*\|/', $line, $m)) continue;
    if (str_contains($m[1], '<MISS>')) continue;
    $actual[strtoupper($m[3]) . "\t" . $m[1]] = $m[2];
}
$uncovered = []; $baselineDrift = [];
if ($routeRc !== 0 || count($actual) < 5) {
    $baselineDrift[] = "route:list 执行失败或解析数异常 (rc=$routeRc, parsed=" . count($actual) . ")";
} else {
    // 与冻结基线(tests/mobile-routes-baseline.tsv,= TP6 协议面)双向比对
    $baselineFile = __DIR__ . '/mobile-routes-baseline.tsv';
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
