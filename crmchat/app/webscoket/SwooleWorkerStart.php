<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016~2020 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------


namespace app\webscoket;


use crmeb\interfaces\ListenerInterface;
use Swoole\Timer;
use think\App;

/**
 * think-swoole 4.x 下 swoole.workerStart 事件的参数为进程名字符串(如 "http server #0"),
 * 不再注入 Swoole\Server / think\swoole\App:
 * - Task_N 定时任务:只需一个进程执行,固定在首个 http worker(v3 为 worker 0,语义一致);
 * - 心跳踢人:v4 无法跨 worker 枚举连接,已移入 Manager 的每连接定时器;
 * - Ping 注册表清理:v3 在每 worker 首次构造 Ping 时执行,v4 改为每个 http worker 启动时执行。
 *
 * Class SwooleWorkerStart
 * @package app\webscoket
 */
class SwooleWorkerStart implements ListenerInterface
{

    /**
     * 定时器执行间隔(毫秒)
     * @var int
     */
    protected $interval = 2000;

    /**
     * @var App
     */
    protected $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /**
     * @param string $event 进程名
     */
    public function handle($event): void
    {
        if (!is_string($event) || !str_starts_with($event, 'http server')) {
            return;
        }
        // 供 worker 退出清理(SwooleShutdownListen)定位本 worker 的连接前缀
        $this->app->instance('swoole.process_name', $event);
        try {
            /** @var Ping $pingService */
            $pingService = $this->app->make(Ping::class);
            $pingService->destroy();
        } catch (\Throwable $e) {
            // Redis 不可用时保持 v3 的容错语义:记日志、不阻断 worker 启动
            $this->app->log->error('Ping 注册表启动清理失败:' . $e->getMessage());
        }
        if ($event === 'http server #0') {
            $this->timer();
        }
    }

    /**
     * 开启 Task_N 定时器(与 v3 的 worker 0 定时器语义一致)。
     * Timer 回调无 Sandbox 快照,首个请求后全局容器实例被 Sandbox 闭包接管,
     * 任何 app()/Facade(含 event() 助手)都会抛 "app object has not been initialized"
     * —— 必须经 Manager::runInSandbox 在沙箱内派发,任务监听器内部才能照常使用容器与门面
     */
    protected function timer()
    {
        $last = time();
        $task = [6 => $last, 10 => $last, 30 => $last, 60 => $last, 180 => $last, 300 => $last];
        /** @var \think\swoole\Manager $manager */
        $manager = $this->app->make(\think\swoole\Manager::class);
        Timer::tick($this->interval, function () use (&$task, $manager) {
            $manager->runInSandbox(function (\think\Event $event) use (&$task) {
                $now = time();
                $event->trigger('Task_2');
                foreach ($task as $sec => $time) {
                    if ($now - $time >= $sec) {
                        $event->trigger('Task_' . $sec);
                        $task[$sec] = $now;
                    }
                }
            });
        });
    }
}
