#!/usr/bin/env php
<?php
/**
 * 并发冒烟(#82)的子进程执行体:独立 PHP 进程直接引导 think\App 并调用目标 service 方法——
 * 不经 HTTP/WS,两个真实操作系统进程各自持有独立 DB 连接,在 DB 层复现 get-then-save 竞态
 * (根因与生产一致:任何两条独立连接对同一唯一键的并发 INSERT 都会竞争,不依赖 Swoole 协程细节)。
 * 未捕获异常会让本进程以非零退出码结束(stderr 带跟踪),供父进程区分"正常闭环"与"仍会崩溃"。
 *
 * 用法: php tests/_concurrency-runner.php <op> <json-args>
 * 输出: 单行 JSON {ok:true,result:...} 到 stdout;失败 {ok:false,error:...} 且 exit(1)
 */

error_reporting(E_ALL & ~E_DEPRECATED);
$ROOT = dirname(__DIR__);
require $ROOT . '/vendor/autoload.php';

$app = new \think\App($ROOT);
$app->initialize();

$op = $argv[1] ?? '';
$args = json_decode($argv[2] ?? '{}', true) ?: [];

if (!empty($args['_gate'])) {
    //起跑闸(#82 复审):bootstrap 各进程耗时不等,若无此闸,先起的进程可能在另一进程 exec 前就已
    //完成整条 get-then-save,退化成串行执行、测不出竞态。先在就绪计数文件里登记"我已到闸前"
    //(父进程据此确认双方都就绪才放闸,而非猜一个固定延时),再阻塞等父进程 flock(LOCK_UN)统一
    //放行,让两个已完成 bootstrap 的进程从同一时刻起跑,真正在 DB 层争抢同一行
    $readyFh = fopen($args['_gate'] . '.ready', 'c+');
    flock($readyFh, LOCK_EX);
    $n = (int)fread($readyFh, 16) + 1;
    ftruncate($readyFh, 0);
    rewind($readyFh);
    fwrite($readyFh, (string)$n);
    fflush($readyFh);
    flock($readyFh, LOCK_UN);
    fclose($readyFh);

    $gateFh = fopen($args['_gate'], 'r');
    flock($gateFh, LOCK_SH);
    flock($gateFh, LOCK_UN);
    fclose($gateFh);
}

try {
    switch ($op) {
        case 'save-record':
            /** @var \app\services\chat\ChatServiceRecordServices $svc */
            $svc = $app->make(\app\services\chat\ChatServiceRecordServices::class);
            $data = $svc->saveRecord(
                $args['appid'], (int)$args['userId'], (int)$args['toUserid'],
                $args['message'], 0, 0, 1
            );
            $result = ['id' => $data['id'] ?? null, 'message' => $data['message'] ?? null];
            break;

        case 'cache-set0':
            \crmeb\services\CacheService::set($args['key'], '0', 600);
            $result = true;
            break;

        case 'scan-login':
            /** @var \app\services\kefu\LoginServices $svc */
            $svc = $app->make(\app\services\kefu\LoginServices::class);
            $result = $svc->scanLogin($args['key']);
            break;

        case 'get-record':
            /** @var \app\services\chat\ChatServiceServices $svc */
            $svc = $app->make(\app\services\chat\ChatServiceServices::class);
            $result = $svc->getRecord($args['appid'], ['uid' => $args['uid']], 0, 10);
            break;

        case 'save-record-in-tx':
            //复现 KefuServices::setTransfer() 的真实调用形状(saveRecord 包在外层事务里,#82 复审
            //第四轮 finding 1):不能只测裸调用,事务内先执行过一次一致性读会建立 REPEATABLE READ
            //快照,才是"撞键后普通 SELECT 回读可能看不到并发提交行"这条 bug 真正需要的前置条件
            /** @var \app\services\chat\ChatServiceRecordServices $svc */
            $svc = $app->make(\app\services\chat\ChatServiceRecordServices::class);
            $data = \think\facade\Db::transaction(function () use ($svc, $args) {
                $svc->get(['appid' => $args['appid'], 'user_id' => -1, 'to_user_id' => -1]); // 建立本事务的一致性读快照(不存在的行,查询本身即生效)
                return $svc->saveRecord($args['appid'], (int)$args['userId'], (int)$args['toUserid'], $args['message'], 0, 0, 1);
            });
            $result = ['id' => $data['id'] ?? null, 'message' => $data['message'] ?? null];
            break;

        case 'reassign-if-unchanged':
            /** @var \app\services\chat\ChatServiceAuxiliaryServices $svc */
            $svc = $app->make(\app\services\chat\ChatServiceAuxiliaryServices::class);
            $result = $svc->reassignIfUnchanged($args);
            break;

        default:
            throw new \InvalidArgumentException("unknown op: $op");
    }
    echo json_encode(['ok' => true, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . "\n";
    exit(1);
}
