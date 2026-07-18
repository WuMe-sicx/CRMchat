#!/usr/bin/env php
<?php
/**
 * 事务归位回归(④-④ #83,出处 #46/#49/#51/#52/#58):单进程直接引导 think\App 调用目标 service
 * 方法(不经 HTTP/WS),验证跨表写在成功路径上的功能正确性 + appid 租户隔离。
 *
 * 用法: php tests/tx-integrity-smoke.php
 * 前置: .env 已配置(读写 DB);同其余冒烟——.env 数据库主机须本地回环。
 *
 * 覆盖范围与边界:
 *  - #51 markRead():统一"标记已读"入口(record.mssage_num 清零 + dialogue.type 置 1)是否
 *    两写一次性生效——原 to_chat/UserHandler::user/AutoBadge 三处各自手写,AutoBadge 长期漏了
 *    这两项。真正的"事务回滚"由 Db::transaction()(框架保证,非本仓库自研)提供,本脚本只验证
 *    "包对了正确的两条语句"这一易错点(闭包内变量捕获/漏写一条),不重复验证框架事务机制本身。
 *  - markRead appid 租户隔离(cc-review 复审 finding):两条 WHERE 补 appid 后,不同 appid 下
 *    撞到同一对 (user_id,to_user_id) 数值的行不应被跨租户改写——断言外来 appid 行原封不动。
 *  - AutoBadge::doJob() 的已读分支(cc-review 复审后可测):已读写(record.type + markRead)现
 *    挪到 client_id 早退判断之前,用空 client_id 的种子客服即可覆盖到已读写、同时确保早退发生
 *    在 PushMessage::userBadge() 之前,不触发真实 UniPush 网络调用。
 *  - #46(消息热路径)、#58 的 updateKefu/updateUser/setUserLabel/logout 已被
 *    golden-ws.mjs/kefu-api-smoke.php 端到端覆盖(收发消息、打标签、改资料、登出),
 *    事务包裹不改变外部行为,回归即验证——不在本脚本重复。
 *  - #49 幽灵离线守卫见 tests/presence-ghost-smoke.mjs(需要真实 WS 连接)。
 *  - #52 updateService 的 client_id 原子重分配:HTTP 端到端会经 AutoBadge::dispatch 走队列异步
 *    触发真实 UniPush 网络调用(与 kefu-api-smoke.php 对同一端点只用空 client_id 测试同一顾虑),
 *    不进自动化,由 code review 覆盖(两行 update 包一层 transaction,复杂度低)。
 *  - Room::delRepeatUidFd 的 Manager 侧 fd 注册表同步:cc-review 复审发现其触发条件依赖 Room
 *    `$type` 属性一个与本票无关的既有竞态(实测不稳定复现),已撤回改动,留待后续票单独处理。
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

$lockFh = fopen(sys_get_temp_dir() . '/crmchat-tx-integrity-smoke.lock', 'c');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "拒绝执行:已有另一个 tx-integrity-smoke 实例在运行\n");
    exit(2);
}

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8', $dbHost, $env['HOSTPORT'] ?? '3306', $env['DATABASE'] ?? 'crmchat'),
    $env['USERNAME'] ?? 'root', $env['PASSWORD'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pass = 0; $fail = 0;
function assert_true(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  $name\n"; }
    else { $fail++; echo "FAIL  $name" . ($detail !== '' ? " ($detail)" : '') . "\n"; }
}

require $ROOT . '/vendor/autoload.php';
$app = new \think\App($ROOT);
$app->initialize();

$appid = $pdo->query("select appid from {$PREFIX}application where is_delete=0 limit 1")->fetchColumn();
if (!$appid) { fwrite(STDERR, "库中无可用 application 行,中止\n"); exit(2); }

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

try {

// 合成 id:避开 concurrency-smoke.php 的 9.0~9.9 亿区间,两脚本按 README 约定不并发跑,
// 分区仅为避免手工同时调试时互相干扰
$base = 920000000 + random_int(1, 79999999);
$userId = $base + 1;   // 客服方(mssage_num 被清零的一方)
$toUserId = $base + 2; // 客户方
$foreignAppId = "txsmoke{$base}_foreign";

on_cleanup('清理 markRead 测试种子行(含外来 appid 隔离行)', function () use ($pdo, $PREFIX, $appid, $foreignAppId, $userId, $toUserId) {
    foreach ([$appid, $foreignAppId] as $a) {
        $pdo->prepare("delete from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?")
            ->execute([$a, $userId, $toUserId]);
        $pdo->prepare("delete from {$PREFIX}chat_service_dialogue_record where appid=? and user_id=? and to_user_id=?")
            ->execute([$a, $toUserId, $userId]);
    }
});

// 种一行"未读"record(客服自己那张会话摘要,mssage_num=7)+ 一行"未读"dialogue(客户发来的消息,type=0)
$pdo->prepare("insert into {$PREFIX}chat_service_record (appid,user_id,to_user_id,nickname,avatar,is_tourist,online,type,add_time,update_time,mssage_num,message,message_type) values (?,?,?,'','',0,0,0,?,?,7,'__unread__',0)")
    ->execute([$appid, $userId, $toUserId, time() - 60, time() - 60]);
$pdo->prepare("insert into {$PREFIX}chat_service_dialogue_record (appid,mer_id,msn,user_id,to_user_id,is_tourist,add_time,type,remind,msn_type,is_send,other,guid) values (?,0,'__unread_msg__',?,?,0,?,0,0,1,1,'','')")
    ->execute([$appid, $toUserId, $userId, time() - 60]);

// 同一对 (user_id,to_user_id) 数值在另一个 appid 下的"未读"行,预期不受下面的 markRead 调用影响
$pdo->prepare("insert into {$PREFIX}chat_service_record (appid,user_id,to_user_id,nickname,avatar,is_tourist,online,type,add_time,update_time,mssage_num,message,message_type) values (?,?,?,'','',0,0,0,?,?,9,'__foreign_untouched__',0)")
    ->execute([$foreignAppId, $userId, $toUserId, time() - 60, time() - 60]);
$pdo->prepare("insert into {$PREFIX}chat_service_dialogue_record (appid,mer_id,msn,user_id,to_user_id,is_tourist,add_time,type,remind,msn_type,is_send,other,guid) values (?,0,'__foreign_msg__',?,?,0,?,0,0,1,1,'','')")
    ->execute([$foreignAppId, $toUserId, $userId, time() - 60]);

/** @var \app\services\chat\ChatServiceRecordServices $recordServices */
$recordServices = $app->make(\app\services\chat\ChatServiceRecordServices::class);
$recordServices->markRead($appid, $userId, $toUserId);

$mssageNum = $pdo->prepare("select mssage_num from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$mssageNum->execute([$appid, $userId, $toUserId]);
assert_true('markRead() 清零 record.mssage_num(#51)', (int)$mssageNum->fetchColumn() === 0);

$dialogueType = $pdo->prepare("select type from {$PREFIX}chat_service_dialogue_record where appid=? and user_id=? and to_user_id=?");
$dialogueType->execute([$appid, $toUserId, $userId]);
assert_true('markRead() 置 dialogue.type=1(#51,AutoBadge 修复前长期遗漏此项)', (int)$dialogueType->fetchColumn() === 1);

$foreignNum = $pdo->prepare("select mssage_num from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$foreignNum->execute([$foreignAppId, $userId, $toUserId]);
assert_true('markRead() 未跨租户改写外来 appid 的同数值对 record 行(cc-review 复审)', (int)$foreignNum->fetchColumn() === 9);

$foreignType = $pdo->prepare("select type from {$PREFIX}chat_service_dialogue_record where appid=? and user_id=? and to_user_id=?");
$foreignType->execute([$foreignAppId, $toUserId, $userId]);
assert_true('markRead() 未跨租户改写外来 appid 的同数值对 dialogue 行(cc-review 复审)', (int)$foreignType->fetchColumn() === 0);

// ============================= AutoBadge::doJob 已读分支 =============================
// 空 client_id 使方法在 PushMessage::userBadge() 之前早退(与 kefu-api-smoke.php 对
// PUT user/client 的既有规避手法一致),此时已读写(record.type + markRead)应已生效
$badgeKefuId = $base + 3;
$badgeCustomerId = $base + 4;
$pdo->prepare("delete from {$PREFIX}chat_service where appid=? and user_id=?")->execute([$appid, $badgeKefuId]);
$pdo->prepare("insert into {$PREFIX}chat_service (appid,mer_id,user_id,online,account,password,avatar,nickname,phone,add_time,status,notify,customer,uniqid,is_app,is_backstage,auto_reply,welcome_words,update_time,ip,client_id) values (?,0,?,0,?,?,'',?,'',?,1,0,1,'',0,0,0,'',0,'','')")
    ->execute([$appid, $badgeKefuId, "txsmoke{$base}kf", password_hash('x', PASSWORD_BCRYPT), "txsmoke{$base}kf", time()]);
on_cleanup('清理 AutoBadge 测试种子客服/会话行(含外来 appid 反向行)', function () use ($pdo, $PREFIX, $appid, $foreignAppId, $badgeKefuId, $badgeCustomerId) {
    $pdo->prepare("delete from {$PREFIX}chat_service where appid=? and user_id=?")->execute([$appid, $badgeKefuId]);
    foreach ([$appid, $foreignAppId] as $a) {
        $pdo->prepare("delete from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?")->execute([$a, $badgeKefuId, $badgeCustomerId]);
        $pdo->prepare("delete from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?")->execute([$a, $badgeCustomerId, $badgeKefuId]);
        $pdo->prepare("delete from {$PREFIX}chat_service_dialogue_record where appid=? and user_id=? and to_user_id=?")->execute([$a, $badgeCustomerId, $badgeKefuId]);
    }
});
$pdo->prepare("insert into {$PREFIX}chat_service_record (appid,user_id,to_user_id,nickname,avatar,is_tourist,online,type,add_time,update_time,mssage_num,message,message_type) values (?,?,?,'','',0,0,0,?,?,3,'__unread__',0)")
    ->execute([$appid, $badgeKefuId, $badgeCustomerId, time() - 60, time() - 60]);
$pdo->prepare("insert into {$PREFIX}chat_service_dialogue_record (appid,mer_id,msn,user_id,to_user_id,is_tourist,add_time,type,remind,msn_type,is_send,other,guid) values (?,0,'__unread_msg__',?,?,0,?,0,0,1,1,'','')")
    ->execute([$appid, $badgeCustomerId, $badgeKefuId, time() - 60]);
// 反向行(customer 自己那张会话摘要):doJob 的 legacy record.type=1 写目标就是这一行,appid
// 缺失会跨租户改到外来 appid 下同数值对的这一行——目标 appid 与外来 appid 各种一行
$pdo->prepare("insert into {$PREFIX}chat_service_record (appid,user_id,to_user_id,nickname,avatar,is_tourist,online,type,add_time,update_time,mssage_num,message,message_type) values (?,?,?,'','',0,0,0,?,?,0,'__badge_reverse__',0)")
    ->execute([$appid, $badgeCustomerId, $badgeKefuId, time() - 60, time() - 60]);
$pdo->prepare("insert into {$PREFIX}chat_service_record (appid,user_id,to_user_id,nickname,avatar,is_tourist,online,type,add_time,update_time,mssage_num,message,message_type) values (?,?,?,'','',0,0,0,?,?,0,'__badge_reverse_foreign__',0)")
    ->execute([$foreignAppId, $badgeCustomerId, $badgeKefuId, time() - 60, time() - 60]);

/** @var \app\jobs\AutoBadge $autoBadge */
$autoBadge = $app->make(\app\jobs\AutoBadge::class);
$autoBadge->doJob($badgeKefuId, $badgeCustomerId, $appid);

$badgeNum = $pdo->prepare("select mssage_num from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$badgeNum->execute([$appid, $badgeKefuId, $badgeCustomerId]);
assert_true('AutoBadge::doJob 空 client_id 下仍清零 record.mssage_num(cc-review 复审)', (int)$badgeNum->fetchColumn() === 0);

$badgeType = $pdo->prepare("select type from {$PREFIX}chat_service_dialogue_record where appid=? and user_id=? and to_user_id=?");
$badgeType->execute([$appid, $badgeCustomerId, $badgeKefuId]);
assert_true('AutoBadge::doJob 空 client_id 下仍置 dialogue.type=1(cc-review 复审)', (int)$badgeType->fetchColumn() === 1);

$badgeReverseType = $pdo->prepare("select type from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$badgeReverseType->execute([$appid, $badgeCustomerId, $badgeKefuId]);
assert_true('AutoBadge::doJob 目标 appid 反向 record.type 置 1(cc-review 二次复审)', (int)$badgeReverseType->fetchColumn() === 1);
$badgeReverseForeignType = $pdo->prepare("select type from {$PREFIX}chat_service_record where appid=? and user_id=? and to_user_id=?");
$badgeReverseForeignType->execute([$foreignAppId, $badgeCustomerId, $badgeKefuId]);
assert_true('AutoBadge::doJob 未跨租户改写外来 appid 的反向 record.type(cc-review 二次复审)', (int)$badgeReverseForeignType->fetchColumn() === 0);

} finally {
    run_cleanup();
}

echo "----\n";
printf("tx-integrity-smoke: %d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
