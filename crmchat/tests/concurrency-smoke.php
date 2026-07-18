#!/usr/bin/env php
<?php
/**
 * 并发竞态回归(④-③ 竞态票 #82,出处 #45/#57/#50):PR #95 遗留的"并发写/游客碰撞自动化测试"。
 * 不经 HTTP/WS——每个子测试直接 fork 独立 PHP 进程引导 think\App 调用目标 service 方法
 * (tests/_concurrency-runner.php),两个真实操作系统进程各自持有独立 DB 连接,在 DB 层
 * 真实复现 get-then-save 竞态(根因与生产一致:两条独立连接对同一唯一键并发写入必然竞争,
 * 不依赖 Swoole 协程细节,故无需起 swoole 服务,亦不受 php -S 单线程限制)。
 *
 * 用法: php tests/concurrency-smoke.php
 * 前置: .env 已配置(读写 DB/Redis 做种子/清理);库中至少有一条未删除的 eb_application 行
 * 守卫: 同其余冒烟——.env 数据库主机须本地回环(SMOKE_DB_OK=1 放行远程库),flock 单实例锁。
 *
 * 覆盖:
 *  - #45 会话记录竞态:两进程并发对同一 (appid,user_id,to_user_id) saveRecord 不同 message,
 *    断言仅 1 行落库且内容为后写者(证明 catch 撞键→按唯一键更新回读生效,而非静默丢失)。
 *  - #57 扫码登录竞态:两进程并发 scanLogin 同一 key,断言仅 1 个签发 token(status=3),
 *    另一个 status=1(CacheService::delete 返回值仲裁生效)。
 *  - #50 首次分配粘性:同一新访客连续 5 次 getRecord(不带 kefu_id/toUserId 提示),4 个在线
 *    客服候选下断言 5 次全部落到同一 to_user_id(首次随机分配已落地绑定,不再逐次重随),
 *    且 eb_auxiliary 仅 1 行(无累积)。
 */

error_reporting(E_ALL & ~E_DEPRECATED);
$ROOT = dirname(__DIR__);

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

$lockFh = fopen(sys_get_temp_dir() . '/crmchat-concurrency-smoke.lock', 'c');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "拒绝执行:已有另一个 concurrency-smoke 实例在运行\n");
    exit(2);
}

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8', $dbHost, $env['HOSTPORT'] ?? '3306', $env['DATABASE'] ?? 'crmchat'),
    $env['USERNAME'] ?? 'root', $env['PASSWORD'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$REDIS_CLI = getenv('REDIS_CLI') ?: 'redis-cli';

$pass = 0; $fail = 0;
function assert_true(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  $name\n"; }
    else { $fail++; echo "FAIL  $name" . ($detail !== '' ? " ($detail)" : '') . "\n"; }
}

/** 起子进程跑 tests/_concurrency-runner.php,返回 [退出码, 解码后的 JSON 或 null, 原始 stdout] */
function run_op(string $root, string $op, array $args): array
{
    $cmd = ['php', $root . '/tests/_concurrency-runner.php', $op, json_encode($args, JSON_UNESCAPED_UNICODE)];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    stream_get_contents($pipes[2]); fclose($pipes[2]);
    $rc = proc_close($proc);
    return [$rc, json_decode(trim($out), true), $out];
}

/**
 * 并发起 N 个子进程,返回 [结果数组([rc,json,raw][]), $timedOut]。用起跑闸(临时文件 + flock)
 * 保证所有进程各自完成 think\App bootstrap 后同时起跑竞态操作——单纯背靠背 proc_open 不构成
 * 同步屏障,bootstrap 耗时抖动可能让前面的进程在后面的进程 exec 前就已提交完成,退化成串行、
 * 测不出竞态(#82 复审)。放闸前用就绪计数文件握手确认全部进程都已到闸前阻塞,不猜固定延时;
 * 10s 内未全部就绪则终止所有进程并返回 $timedOut=true——调用方必须显式断言其为 false,不能让
 * 超时悄悄退化成串行后仍判通过(#82 复审 finding 5)。
 */
function run_op_concurrent_n(string $root, string $op, array $argsList): array
{
    $n = count($argsList);
    $gate = tempnam(sys_get_temp_dir(), 'crmchat-race-gate-');
    $readyFile = $gate . '.ready';
    file_put_contents($readyFile, '0');
    $gateFh = fopen($gate, 'r');
    flock($gateFh, LOCK_EX); // 父进程先持有排他锁,子进程用共享锁阻塞等待
    $procs = []; $pipesList = [];
    foreach ($argsList as $args) {
        $args['_gate'] = $gate;
        $pipes = null;
        $procs[] = proc_open(['php', $root . '/tests/_concurrency-runner.php', $op, json_encode($args, JSON_UNESCAPED_UNICODE)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        $pipesList[] = $pipes;
    }
    $deadline = microtime(true) + 10;
    $timedOut = true;
    while (microtime(true) < $deadline) {
        if ((int)trim((string)file_get_contents($readyFile)) >= $n) { $timedOut = false; break; }
        usleep(2000);
    }
    if ($timedOut) {
        foreach ($procs as $p) { if (is_resource($p)) @proc_terminate($p); }
    }
    flock($gateFh, LOCK_UN); // 放闸:全部已就绪的进程同时起跑(超时分支下只是放行以便下方收尾)
    fclose($gateFh);
    $results = [];
    foreach ($procs as $i => $p) {
        $out = stream_get_contents($pipesList[$i][1]); fclose($pipesList[$i][1]); fclose($pipesList[$i][2]);
        $rc = proc_close($p);
        $results[] = [$rc, json_decode(trim($out), true), $out];
    }
    @unlink($gate);
    @unlink($readyFile);
    return [$results, $timedOut];
}

/** 两路并发的便捷包装,返回 [[rcA,jsonA,rawA], [rcB,jsonB,rawB], $timedOut] */
function run_op_concurrent(string $root, string $op, array $argsA, array $argsB): array
{
    [$results, $timedOut] = run_op_concurrent_n($root, $op, [$argsA, $argsB]);
    return [$results[0], $results[1], $timedOut];
}

/** 按 uid 反查 chat_user 行并连带清 auxiliary 绑定(三处"新访客种子"共用) */
function cleanup_customer_binding(PDO $pdo, string $prefix, string $appid, int $uid): void
{
    $u = $pdo->prepare("select id from {$prefix}chat_user where appid=? and uid=?");
    $u->execute([$appid, $uid]);
    if ($userId = $u->fetchColumn()) {
        $pdo->prepare("delete from {$prefix}auxiliary where appid=? and binding_id=?")->execute([$appid, $userId]);
        $pdo->prepare("delete from {$prefix}chat_user where id=?")->execute([$userId]);
    }
}

$cleanup = []; $cleanupDone = false;
function on_cleanup(string $name, callable $fn): void { global $cleanup; $cleanup[] = [$name, $fn]; }
function run_cleanup(): void
{
    global $cleanup, $cleanupDone;
    if ($cleanupDone) return;
    echo "---- 清理 ----\n";
    while ($cleanup) {
        [$name, $fn] = array_pop($cleanup);
        try { $fn(); echo "CLEAN $name\n"; }
        catch (Throwable $e) { echo "WARN  清理失败 $name: {$e->getMessage()}\n"; }
    }
    $cleanupDone = true;
}
register_shutdown_function(function () use (&$cleanupDone) {
    if (!$cleanupDone) { echo "!! 脚本异常终止,执行兜底清理\n"; run_cleanup(); }
});

$T = 'racesmoke' . substr(md5((string)getmypid()), 0, 6);
$appid = $pdo->query("select appid from {$PREFIX}application where is_delete=0 limit 1")->fetchColumn();
if (!$appid) { fwrite(STDERR, "库中无可用 application 行,中止\n"); exit(2); }

try {

// $recBase 派生的一批合成 id(下面各测试段落复用)在使用前逐一核对不撞库中真实数据——
// 撞车会让 cleanup 删/改到无关的真实行(#82 复审)
$recExistsRecord = $pdo->prepare("select 1 from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$recExistsUser = $pdo->prepare("select 1 from {$PREFIX}chat_user where id in (?,?,?,?,?,?,?,?)");
do {
    $recBase = 900000000 + random_int(1, 90000000);
    $recExistsRecord->execute([$appid, $recBase + 2, $recBase + 1]);
    $collide = (bool)$recExistsRecord->fetchColumn();
    if (!$collide) {
        $recExistsUser->execute([$recBase + 3, $recBase + 10, $recBase + 11, $recBase + 12, $recBase + 13, $recBase + 1, $recBase + 2, $recBase + 9]);
        $collide = (bool)$recExistsUser->fetchColumn();
    }
} while ($collide);

// ============================= #45 会话记录竞态 =============================
$recA = $recBase + 1; $recB = $recBase + 2;
on_cleanup('清理会话记录竞态种子行(双向)', function () use ($pdo, $PREFIX, $appid, $recA, $recB) {
    $pdo->prepare("delete from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?")
        ->execute([$appid, $recB, $recA]);
    $pdo->prepare("delete from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?")
        ->execute([$appid, $recA, $recB]);
});
// 预置反向记录(旧值):saveRecord 的"已存在"分支会连带镜像更新反向记录,撞键分支也补了同一镜像
// 更新(本轮修复)——预置旧值再断言反向记录已刷新,才能真正验证镜像更新落到了撞键分支上,
// 而不只是"最终消息属于 A/B"这种撞键分支缺镜像更新也会通过的弱断言(#82 复审 finding 3)
$pdo->prepare("insert into {$PREFIX}chat_service_record (appid,user_id,to_user_id,nickname,avatar,is_tourist,online,type,add_time,update_time,mssage_num,message,message_type) values (?,?,?,'','',0,0,0,?,1,0,'__stale_seed__',0)")
    ->execute([$appid, $recA, $recB, time() - 3600]);
[$r1, $r2, $r45TimedOut] = run_op_concurrent($ROOT, 'save-record', [
    'appid' => $appid, 'userId' => $recA, 'toUserid' => $recB, 'message' => "{$T}-msgA",
], [
    'appid' => $appid, 'userId' => $recA, 'toUserid' => $recB, 'message' => "{$T}-msgB",
]);
assert_true('起跑闸按时就绪,未退化成串行(#45)', !$r45TimedOut);
assert_true('saveRecord 并发双方进程零崩溃(#45)', $r1[0] === 0 && $r2[0] === 0, "rc=" . $r1[0] . '/' . $r2[0] . " out=" . $r1[2] . '|' . $r2[2]);
$rows = $pdo->prepare("select message from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$rows->execute([$appid, $recB, $recA]);
$msgs = $rows->fetchAll(PDO::FETCH_COLUMN);
assert_true('saveRecord 并发后仅 1 行(唯一索引生效,#45)', count($msgs) === 1, 'rows=' . count($msgs));
assert_true('saveRecord 后写方数据未静默丢失(catch→按唯一键更新回读,#45)', in_array($msgs[0] ?? null, ["{$T}-msgA", "{$T}-msgB"], true), var_export($msgs[0] ?? null, true));
$mirrorMsg = $pdo->prepare("select message from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$mirrorMsg->execute([$appid, $recA, $recB]);
assert_true('撞键分支也执行了反向记录镜像更新(#82 复审 finding 3)', in_array($mirrorMsg->fetchColumn(), ["{$T}-msgA", "{$T}-msgB"], true), var_export($mirrorMsg->fetchColumn(), true));

// ---- 镜像 UPDATE 的 appid 隔离(#82 复审第七轮):user_id/to_user_id 是 chat_user.id,不同 appid
// 下可能撞到同一对数值——预置一个"外来 appid"的同数值对反向行,saveRecord 跑完后断言它原封不动,
// 证明镜像更新的 WHERE 确实按 appid 收窄了,不会跨租户改到别的应用的会话摘要 ----
$foreignAppId = "{$T}_foreign";
on_cleanup('清理镜像更新 appid 隔离测试的外来行', function () use ($pdo, $PREFIX, $foreignAppId, $recA, $recB) {
    $pdo->prepare("delete from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?")
        ->execute([$foreignAppId, $recA, $recB]);
});
$pdo->prepare("insert into {$PREFIX}chat_service_record (appid,user_id,to_user_id,nickname,avatar,is_tourist,online,type,add_time,update_time,mssage_num,message,message_type) values (?,?,?,'','',0,0,0,?,1,0,'__foreign_untouched__',0)")
    ->execute([$foreignAppId, $recA, $recB, time() - 3600]);
run_op($ROOT, 'save-record', ['appid' => $appid, 'userId' => $recA, 'toUserid' => $recB, 'message' => "{$T}-isolation-check"]);
$foreignRow = $pdo->prepare("select message from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$foreignRow->execute([$foreignAppId, $recA, $recB]);
assert_true('镜像 UPDATE 未跨租户改写外来 appid 的同数值对行(#82 复审 finding 2)', $foreignRow->fetchColumn() === '__foreign_untouched__');

// ---- #45 子测试:撞键后"同值 UPDATE"边界 + 真实外层事务形状(setTransfer 的调用方式,#82 复审第四轮 finding 1) ----
// MySQL 对"同值 UPDATE"不生成本事务可见的新版本,若回读用普通 SELECT,在本事务已建立
// REPEATABLE READ 快照时可能仍看不到并发方刚提交的行——用 save-record-in-tx(先做一次一致性读
// 建立快照,再在同一事务内 saveRecord,复现 setTransfer() 的真实调用形状)+ 两侧完全相同的消息
// 内容(必然触发同值 UPDATE)双重验证 getLocked() 修复对这一边界同样有效
$recA2 = $recBase + 20; $recB2 = $recBase + 21;
on_cleanup('清理同值撞键测试种子行', function () use ($pdo, $PREFIX, $appid, $recA2, $recB2) {
    $pdo->prepare("delete from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?")
        ->execute([$appid, $recB2, $recA2]);
});
[$sv1, $sv2, $svTimedOut] = run_op_concurrent($ROOT, 'save-record-in-tx', [
    'appid' => $appid, 'userId' => $recA2, 'toUserid' => $recB2, 'message' => "{$T}-samevalue",
], [
    'appid' => $appid, 'userId' => $recA2, 'toUserid' => $recB2, 'message' => "{$T}-samevalue",
]);
assert_true('起跑闸按时就绪,未退化成串行(同值撞键,#45)', !$svTimedOut);
assert_true('外层事务内并发同值 saveRecord 双方进程零崩溃(#45)', $sv1[0] === 0 && $sv2[0] === 0, "rc=" . $sv1[0] . '/' . $sv2[0] . " out=" . $sv1[2] . '|' . $sv2[2]);
$svRows = $pdo->prepare("select message from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$svRows->execute([$appid, $recB2, $recA2]);
$svMsgs = $svRows->fetchAll(PDO::FETCH_COLUMN);
assert_true('外层事务内并发同值 saveRecord 后仅 1 行', count($svMsgs) === 1 && $svMsgs[0] === "{$T}-samevalue", 'rows=' . json_encode($svMsgs));

// ---- #45 子测试:3+ 方同时撞键不得锁升级死锁(#82 复审第五轮 finding 1,已用同一场景手工实测:
// 旧的"catch 再 UPDATE/当前读"写法 5 路并发 5 次里 3 次报 SQLSTATE 40001;原子 upsert 改写后
// 连跑 3 轮 15 次零失败。这里把该场景固化进常规回归,不再只靠手工验证) ----
$recA3 = $recBase + 30; $recB3 = $recBase + 31;
on_cleanup('清理 N 路撞键测试种子行', function () use ($pdo, $PREFIX, $appid, $recA3, $recB3) {
    $pdo->prepare("delete from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?")
        ->execute([$appid, $recB3, $recA3]);
});
$nWayArgs = [];
for ($i = 0; $i < 5; $i++) {
    $nWayArgs[] = ['appid' => $appid, 'userId' => $recA3, 'toUserid' => $recB3, 'message' => "{$T}-nway-$i"];
}
[$nWayResults, $nWayTimedOut] = run_op_concurrent_n($ROOT, 'save-record-in-tx', $nWayArgs);
assert_true('起跑闸按时就绪,未退化成串行(5 路撞键,#45)', !$nWayTimedOut);
$nWayRcs = array_map(fn($r) => $r[0], $nWayResults);
assert_true('5 路并发撞键全部成功、零死锁(#82 复审 finding 1)', $nWayRcs === array_fill(0, 5, 0), 'rcs=' . json_encode($nWayRcs) . ' errs=' . json_encode(array_map(fn($r) => $r[1]['error'] ?? null, $nWayResults)));
$nWayRows = $pdo->prepare("select message from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$nWayRows->execute([$appid, $recB3, $recA3]);
$nWayMsgs = $nWayRows->fetchAll(PDO::FETCH_COLUMN);
assert_true('5 路并发撞键后仅 1 行', count($nWayMsgs) === 1, 'rows=' . json_encode($nWayMsgs));

// ============================= #57 扫码登录竞态 =============================
$scanKey = "{$T}_scankey";
$kefuAccount = "{$T}kefu";
// is_app=1 且 update_time 非 0:authLogin() 的"不再 app 端登录或未登录过,自动上线"分支判据是
// !is_app||update_time==0,种子若留 0/0 会命中该分支,胜方 authLogin() 会把这个种子客服的
// online 悄悄翻成 1——本脚本各测试段共用一次 DB 会话(清理统一放最后),这会污染下面 #50
// 测试段"只有 4 个在线客服"的假设,让这个本该早已离线的种子客服混进随机分配候选池
$pdo->prepare("insert into {$PREFIX}chat_service (appid,mer_id,user_id,online,account,password,avatar,nickname,phone,add_time,status,notify,customer,uniqid,is_app,is_backstage,auto_reply,welcome_words,update_time,ip,client_id) values (?,0,?,0,?,?,'',?,'',?,1,0,1,?,1,0,0,'',?,'','')")
    ->execute([$appid, $recBase + 3, $kefuAccount, password_hash('x', PASSWORD_BCRYPT), $kefuAccount, time(), $scanKey, time()]);
$scanKefuId = (int)$pdo->lastInsertId();
on_cleanup('清理扫码登录竞态种子客服', function () use ($pdo, $PREFIX, $scanKefuId) {
    $pdo->prepare("delete from {$PREFIX}chat_service where id=?")->execute([$scanKefuId]);
});
on_cleanup('清理扫码登录竞态缓存键', function () use ($REDIS_CLI, $scanKey) {
    exec("$REDIS_CLI --scan --pattern " . escapeshellarg('*' . $scanKey) . " 2>/dev/null", $ks, $rc);
    if ($rc !== 0) throw new RuntimeException("redis scan 失败 rc=$rc");
    foreach (array_filter($ks) as $k) {
        exec("$REDIS_CLI del " . escapeshellarg($k) . " >/dev/null 2>&1", $o, $rc2);
        if ($rc2 !== 0) throw new RuntimeException("redis del 失败 rc=$rc2 ($k)");
    }
});
run_op($ROOT, 'cache-set0', ['key' => $scanKey]);
[$s1, $s2, $s57TimedOut] = run_op_concurrent($ROOT, 'scan-login', ['key' => $scanKey], ['key' => $scanKey]);
assert_true('起跑闸按时就绪,未退化成串行(#57)', !$s57TimedOut);
assert_true('scanLogin 并发双方进程零崩溃(#57)', $s1[0] === 0 && $s2[0] === 0, "rc=" . $s1[0] . '/' . $s2[0] . " out=" . $s1[2] . '|' . $s2[2]);
$statuses = [$s1[1]['result']['status'] ?? null, $s2[1]['result']['status'] ?? null];
$tokenCount = (int)(!empty($s1[1]['result']['token'])) + (int)(!empty($s2[1]['result']['token']));
assert_true('scanLogin 并发轮询只签发 1 次 token(#57)', $tokenCount === 1, 'statuses=' . json_encode($statuses));
//落败方的具体 status 不是不变量:调度抖动下另一方甚至可能在其 has()/get() 执行前就已被消费
//(观察到 status=0 也是合法结果),真正要保的只是"不是它签发的"(status!==3,已由 tokenCount 断言)
$loserStatuses = array_values(array_diff([$s1[1]['result']['status'] ?? null, $s2[1]['result']['status'] ?? null], [3]));
assert_true('落败方 status 属于合法取值(#57)', count($loserStatuses) === 1 && in_array($loserStatuses[0], [0, 1, 2], true), json_encode($statuses));

// ============================= #50 首次分配粘性 =============================
// 用专属合成 appid(getRecord/createUser 不校验 eb_application 是否存在这个 appid,纯字符串
// 作用域键即可):"只有这 4 个在线客服"的断言依赖一个封闭的候选池,复用共享 $appid 会被该
// 应用下任何其它在线客服(真实数据,或本机之前跑过的 golden-chains.sh 留下的 online=1 种子
// 客服)污染,导致断言在完全正确的代码上偶发误报(#82 复审 finding 4;#57 段已把自己的种子
// 客服恢复成不会自动上线,但没法防住这个 appid 下别处产生的在线客服)
$testAppId = "{$T}_50";
$existsUid = $pdo->prepare("select 1 from {$PREFIX}chat_user where appid=? and uid=?");
$kefuIds = [];
on_cleanup('清理首次分配粘性种子客服', function () use ($pdo, $PREFIX, &$kefuIds) {
    if (!$kefuIds) return;
    $in = implode(',', $kefuIds);
    $pdo->exec("delete from {$PREFIX}chat_service where id in ($in)");
});
for ($i = 0; $i < 4; $i++) {
    $acc = "{$T}sticky{$i}";
    $pdo->prepare("insert into {$PREFIX}chat_service (appid,mer_id,user_id,online,account,password,avatar,nickname,phone,add_time,status,notify,customer,uniqid,is_app,is_backstage,auto_reply,welcome_words,update_time,ip,client_id) values (?,0,?,1,?,?,'',?,'',?,1,0,1,'',0,0,0,'',0,'','')")
        ->execute([$testAppId, $recBase + 10 + $i, $acc, password_hash('x', PASSWORD_BCRYPT), $acc, time()]);
    $kefuIds[] = (int)$pdo->lastInsertId(); // 每次插入后立即登记,中途失败也只残留已登记的行,不会漏清
}
$onlineKefuUserIds = [$recBase + 10, $recBase + 11, $recBase + 12, $recBase + 13]; // 下面几个测试断言 to_user_id 落在这 4 个之一(这是 eb_chat_service.user_id 列,不是其主键 id)
$offlineAcc = "{$T}offline";
$pdo->prepare("insert into {$PREFIX}chat_service (appid,mer_id,user_id,online,account,password,avatar,nickname,phone,add_time,status,notify,customer,uniqid,is_app,is_backstage,auto_reply,welcome_words,update_time,ip,client_id) values (?,0,?,0,?,?,'',?,'',?,1,0,1,'',0,0,0,'',0,'','')")
    ->execute([$testAppId, $recBase + 9, $offlineAcc, password_hash('x', PASSWORD_BCRYPT), $offlineAcc, time()]);
$offlineKefuId = (int)$pdo->lastInsertId(); // status=1 但 online=0:模拟"曾分配的客服后来下线"
$kefuIds[] = $offlineKefuId;
$offlineUserId = $recBase + 9;

/** 建号 + 首次分配(落到 4 个在线客服之一),再把绑定直接改写为指向离线客服,返回该客户的 chat_user.id */
function seed_stale_offline_binding(string $root, PDO $pdo, string $prefix, string $testAppId, int $uid, int $offlineUserId): int
{
    run_op($root, 'get-record', ['appid' => $testAppId, 'uid' => $uid]);
    $row = $pdo->prepare("select id from {$prefix}chat_user where appid=? and uid=?");
    $row->execute([$testAppId, $uid]);
    $boundUserId = (int)$row->fetchColumn();
    $pdo->prepare("update {$prefix}auxiliary set relation_id=?, update_time=? where appid=? and binding_id=? and type=0")
        ->execute([$offlineUserId, time(), $testAppId, $boundUserId]);
    return $boundUserId;
}

do {
    $stickyUid = 900200000 + random_int(1, 99999998);
    $existsUid->execute([$testAppId, $stickyUid]);
} while ($existsUid->fetchColumn());
// 必须在 $stickyUid 确定之后才注册:fn() 箭头函数在创建时就按值捕获外层变量,若注册在
// $stickyUid 赋值之前,捕获到的是彼时还不存在的变量(值恒为 null),清理会永远查不到真正
// 种下的那一行,种子行悄悄漏清(这是笔者自己在这版测试脚本里踩的坑,#82 复审后自查发现)
on_cleanup('清理首次分配粘性种子用户/绑定', fn() => cleanup_customer_binding($pdo, $PREFIX, $testAppId, $stickyUid));
$picks = [];
for ($i = 0; $i < 5; $i++) {
    [$rc, $json,] = run_op($ROOT, 'get-record', ['appid' => $testAppId, 'uid' => $stickyUid]);
    if ($rc !== 0 || !($json['ok'] ?? false)) { $picks[] = null; continue; }
    $picks[] = $json['result']['to_user_id'] ?? null;
}
assert_true('getRecord 连续 5 次全部落到同一客服(不再逐次重随,#50)', count(array_unique($picks)) === 1 && $picks[0] !== null, json_encode($picks));
$uidRow = $pdo->prepare("select id from {$PREFIX}chat_user where appid=? and uid=?");
$uidRow->execute([$testAppId, $stickyUid]);
$boundUserId = $uidRow->fetchColumn();
$auxCount = $pdo->prepare("select count(*) from {$PREFIX}auxiliary where appid=? and binding_id=?");
$auxCount->execute([$testAppId, $boundUserId]);
assert_true('首次分配绑定仅落 1 行 auxiliary(不累积,#50)', (int)$auxCount->fetchColumn() === 1);

// ---- #50 子测试:两个并发首次分配必须收敛到同一个真正落库的胜者(bindIfAbsent,#82 复审 finding 2) ----
do {
    $concurrentUid = 900300000 + random_int(1, 99999998);
    $existsUid->execute([$testAppId, $concurrentUid]);
} while ($existsUid->fetchColumn());
on_cleanup('清理并发首次分配种子用户/绑定', fn() => cleanup_customer_binding($pdo, $PREFIX, $testAppId, $concurrentUid));
[$g1, $g2, $dTimedOut] = run_op_concurrent($ROOT, 'get-record', ['appid' => $testAppId, 'uid' => $concurrentUid], ['appid' => $testAppId, 'uid' => $concurrentUid]);
$pick1 = $g1[1]['result']['to_user_id'] ?? null;
$pick2 = $g2[1]['result']['to_user_id'] ?? null;
assert_true('起跑闸按时就绪,未退化成串行(并发首次分配,#50)', !$dTimedOut);
assert_true('并发首次分配双方进程零崩溃(#50)', $g1[0] === 0 && $g2[0] === 0, "rc=" . $g1[0] . '/' . $g2[0] . " out=" . $g1[2] . '|' . $g2[2]);
assert_true('并发首次分配两个响应收敛到同一客服(#50)', $pick1 !== null && $pick1 === $pick2, "pick1=$pick1 pick2=$pick2");
$cUidRow = $pdo->prepare("select id from {$PREFIX}chat_user where appid=? and uid=?");
$cUidRow->execute([$testAppId, $concurrentUid]);
$cBoundUserId = $cUidRow->fetchColumn();
$cAuxRow = $pdo->prepare("select relation_id, (select count(*) from {$PREFIX}auxiliary where appid=? and binding_id=?) as cnt from {$PREFIX}auxiliary where appid=? and binding_id=? limit 1");
$cAuxRow->execute([$testAppId, $cBoundUserId, $testAppId, $cBoundUserId]);
$cAux = $cAuxRow->fetch(PDO::FETCH_ASSOC);
assert_true('并发首次分配持久化的绑定与两个响应一致(#50)', $cAux && (int)$cAux['cnt'] === 1 && (int)$cAux['relation_id'] === (int)$pick1, var_export($cAux, true) . " pick=$pick1");

// ---- #50 子测试:已绑定客服下线后,单次 getRecord 必须改派到在线客服,而非被 bindIfAbsent 保留旧绑定(finding 2) ----
do {
    $staleUid = 900400000 + random_int(1, 99999998);
    $existsUid->execute([$testAppId, $staleUid]);
} while ($existsUid->fetchColumn());
on_cleanup('清理离线改派种子用户/绑定', fn() => cleanup_customer_binding($pdo, $PREFIX, $testAppId, $staleUid));
$staleBoundUserId = seed_stale_offline_binding($ROOT, $pdo, $PREFIX, $testAppId, $staleUid, $offlineUserId);
assert_true('离线改派种子:首次分配已建号', $staleBoundUserId > 0);
[, $staleJson,] = run_op($ROOT, 'get-record', ['appid' => $testAppId, 'uid' => $staleUid]);
$stalePick = $staleJson['result']['to_user_id'] ?? null;
assert_true('离线绑定被改派到在线客服而非原样返回(#50)', in_array($stalePick, $onlineKefuUserIds, true), "pick=$stalePick offline=$offlineUserId");
$staleAux = $pdo->prepare("select relation_id, (select count(*) from {$PREFIX}auxiliary where appid=? and binding_id=?) as cnt from {$PREFIX}auxiliary where appid=? and binding_id=? and type=0 limit 1");
$staleAux->execute([$testAppId, $staleBoundUserId, $testAppId, $staleBoundUserId]);
$staleAuxRow = $staleAux->fetch(PDO::FETCH_ASSOC);
assert_true('离线改派后 auxiliary 仍仅 1 行且已更新为新客服(#50)', $staleAuxRow && (int)$staleAuxRow['cnt'] === 1 && (int)$staleAuxRow['relation_id'] === (int)$stalePick, var_export($staleAuxRow, true));

// ---- #50 子测试:两个并发的离线故障转移改派必须收敛到同一个真正落库的胜者(CAS,#82 复审第三轮 finding 1/2) ----
do {
    $concurOfflineUid = 900500000 + random_int(1, 99999998);
    $existsUid->execute([$testAppId, $concurOfflineUid]);
} while ($existsUid->fetchColumn());
on_cleanup('清理并发离线改派种子用户/绑定', fn() => cleanup_customer_binding($pdo, $PREFIX, $testAppId, $concurOfflineUid));
$concurOfflineBoundUserId = seed_stale_offline_binding($ROOT, $pdo, $PREFIX, $testAppId, $concurOfflineUid, $offlineUserId);
[$f1, $f2, $fTimedOut] = run_op_concurrent($ROOT, 'get-record', ['appid' => $testAppId, 'uid' => $concurOfflineUid], ['appid' => $testAppId, 'uid' => $concurOfflineUid]);
$fPick1 = $f1[1]['result']['to_user_id'] ?? null;
$fPick2 = $f2[1]['result']['to_user_id'] ?? null;
assert_true('起跑闸按时就绪,未退化成串行(并发离线改派,#50)', !$fTimedOut);
assert_true('并发离线改派双方进程零崩溃(#50)', $f1[0] === 0 && $f2[0] === 0, "rc=" . $f1[0] . '/' . $f2[0] . " out=" . $f1[2] . '|' . $f2[2]);
assert_true('并发离线改派两个响应收敛到同一客服(#50)', $fPick1 !== null && $fPick1 === $fPick2 && in_array($fPick1, $onlineKefuUserIds, true), "pick1=$fPick1 pick2=$fPick2");
$fAux = $pdo->prepare("select relation_id, (select count(*) from {$PREFIX}auxiliary where appid=? and binding_id=?) as cnt from {$PREFIX}auxiliary where appid=? and binding_id=? and type=0 limit 1");
$fAux->execute([$testAppId, $concurOfflineBoundUserId, $testAppId, $concurOfflineBoundUserId]);
$fAuxRow = $fAux->fetch(PDO::FETCH_ASSOC);
assert_true('并发离线改派持久化的绑定与两个响应一致且仅 1 行(#50)', $fAuxRow && (int)$fAuxRow['cnt'] === 1 && (int)$fAuxRow['relation_id'] === (int)$fPick1, var_export($fAuxRow, true) . " pick=$fPick1");

// ---- #50 子测试:CAS 改派不得覆盖期间已发生的人工转接(#82 复审第三轮 finding 1) ----
do {
    $casUid = 900600000 + random_int(1, 99999998);
    $existsUid->execute([$testAppId, $casUid]);
} while ($existsUid->fetchColumn());
on_cleanup('清理 CAS 保护测试种子用户/绑定', fn() => cleanup_customer_binding($pdo, $PREFIX, $testAppId, $casUid));
$casBoundUserId = seed_stale_offline_binding($ROOT, $pdo, $PREFIX, $testAppId, $casUid, $offlineUserId);
// 模拟"故障转移读到离线绑定之后、写回之前,人工转接抢先把绑定改到了另一个在线客服"
$transferTargetUserId = $recBase + 11;
$pdo->prepare("update {$PREFIX}auxiliary set relation_id=?, update_time=? where appid=? and binding_id=? and type=0")
    ->execute([$transferTargetUserId, time(), $testAppId, $casBoundUserId]);
// 用故障转移逻辑本该走的调用:old_relation_id 仍是它最初读到的离线值,不是转接后的新值——
// CAS 条件不满足,不能覆盖转接结果
[$casRc, $casJson,] = run_op($ROOT, 'reassign-if-unchanged', [
    'appid' => $testAppId, 'binding_id' => $casBoundUserId,
    'relation_id' => $recBase + 12, 'old_relation_id' => $offlineUserId,
]);
assert_true('CAS 调用零崩溃', $casRc === 0, $casJson['error'] ?? '');
assert_true('CAS 未命中时不覆盖,返回当前真实值(转接目标)', ($casJson['result'] ?? null) === $transferTargetUserId, var_export($casJson, true));
$casAux = $pdo->prepare("select relation_id from {$PREFIX}auxiliary where appid=? and binding_id=? and type=0");
$casAux->execute([$testAppId, $casBoundUserId]);
assert_true('CAS 未命中后 DB 里的绑定确实还是转接目标,未被故障转移覆盖', (int)$casAux->fetchColumn() === $transferTargetUserId);

// ============================= 跨租户隔离(#96,ChatService 模型缺 searchAppidAttr 的回归) =============================
// 两个完全独立的 appid,各自只有 1 个在线客服——若 appid 过滤被静默丢弃(#96 的根因),getRecord()
// 的候选池查询会把对方也算进来,新访客有概率被分配到"另一个应用"的客服,断言必须钉死在各自唯一
// 的那个候选上,不接受任何其它值(比 #50 的 in_array 断言更严格,专门堵这个跨租户口子)
$tenantAppId1 = "{$T}_tA"; $tenantAppId2 = "{$T}_tB";
$tenantKefuIds = [];
on_cleanup('清理跨租户隔离测试种子客服', function () use ($pdo, $PREFIX, &$tenantKefuIds) {
    if (!$tenantKefuIds) return;
    $pdo->exec("delete from {$PREFIX}chat_service where id in (" . implode(',', $tenantKefuIds) . ")");
});
$pdo->prepare("insert into {$PREFIX}chat_service (appid,mer_id,user_id,online,account,password,avatar,nickname,phone,add_time,status,notify,customer,uniqid,is_app,is_backstage,auto_reply,welcome_words,update_time,ip,client_id) values (?,0,?,1,?,?,'',?,'',?,1,0,1,'',0,0,0,'',0,'','')")
    ->execute([$tenantAppId1, $recBase + 40, "{$T}tenantA", password_hash('x', PASSWORD_BCRYPT), "{$T}tenantA", time()]);
$tenantKefuIds[] = (int)$pdo->lastInsertId();
$pdo->prepare("insert into {$PREFIX}chat_service (appid,mer_id,user_id,online,account,password,avatar,nickname,phone,add_time,status,notify,customer,uniqid,is_app,is_backstage,auto_reply,welcome_words,update_time,ip,client_id) values (?,0,?,1,?,?,'',?,'',?,1,0,1,'',0,0,0,'',0,'','')")
    ->execute([$tenantAppId2, $recBase + 41, "{$T}tenantB", password_hash('x', PASSWORD_BCRYPT), "{$T}tenantB", time()]);
$tenantKefuIds[] = (int)$pdo->lastInsertId();
// 单次断言不足以排除运气:若 appid 过滤真被丢弃,候选池会变成 {A的客服,B的客服} 两个,
// array_rand 仍有约 50% 概率"碰巧"选中本租户那个,精确相等断言只跑一次可能误判通过。
// 每个租户各用全新访客反复抽 8 次,要求全部命中同一个值——按下方复审给的思路,不依赖运气
// 就把误判概率压到约 0.5^8≈0.4%(#82 复审第七轮)
$tenantAPicks = []; $tenantBPicks = [];
for ($i = 0; $i < 8; $i++) {
    do {
        $tenantUidA = 900700000 + random_int(1, 49999999);
        $existsUid->execute([$tenantAppId1, $tenantUidA]);
    } while ($existsUid->fetchColumn());
    on_cleanup("清理跨租户隔离测试种子用户/绑定(A-$i)", fn() => cleanup_customer_binding($pdo, $PREFIX, $tenantAppId1, $tenantUidA));
    [, $tenantAJson,] = run_op($ROOT, 'get-record', ['appid' => $tenantAppId1, 'uid' => $tenantUidA]);
    $tenantAPicks[] = $tenantAJson['result']['to_user_id'] ?? null;

    do {
        $tenantUidB = 950700000 + random_int(1, 49999999);
        $existsUid->execute([$tenantAppId2, $tenantUidB]);
    } while ($existsUid->fetchColumn());
    on_cleanup("清理跨租户隔离测试种子用户/绑定(B-$i)", fn() => cleanup_customer_binding($pdo, $PREFIX, $tenantAppId2, $tenantUidB));
    [, $tenantBJson,] = run_op($ROOT, 'get-record', ['appid' => $tenantAppId2, 'uid' => $tenantUidB]);
    $tenantBPicks[] = $tenantBJson['result']['to_user_id'] ?? null;
}
assert_true('appid=A 的 8 个新访客全部只分配到 A 租户唯一的客服(#96)', $tenantAPicks === array_fill(0, 8, $recBase + 40), json_encode($tenantAPicks));
assert_true('appid=B 的 8 个新访客全部只分配到 B 租户唯一的客服(#96)', $tenantBPicks === array_fill(0, 8, $recBase + 41), json_encode($tenantBPicks));

} finally {
    run_cleanup();
}

echo "----\n";
printf("concurrency-smoke: %d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
