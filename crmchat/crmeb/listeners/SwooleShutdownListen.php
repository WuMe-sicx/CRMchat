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

namespace crmeb\listeners;


use app\webscoket\Ping;
use app\webscoket\Room;
use crmeb\interfaces\ListenerInterface;
use Swoole\Timer;
use think\App;

/**
 * worker 退出前清理(think-swoole 4 挂 swoole.beforeWorkerStop,原 v3 挂 swoole.shutDown)。
 *
 * v4 下 worker 收到终止信号后不保证活跃连接逐一执行 Manager::onClose(),
 * 单 worker 重启(如 hot_update)会遗留本 worker 连接的 Redis fd 集合、
 * Swoole Table 行与 Ping 记录 —— 此处按 "{node_id}.{workerId}." 前缀幂等清理。
 * 服务级重启的全量清理仍由 SwooleStartListen(swoole.init)负责,
 * 数据库在线状态的语义与 v3 全量重启一致(由客户端重连时刷新)。
 *
 * 注意:worker 停止上下文中 Sandbox 无快照,任何 Facade / app() 助手都会抛
 * "The app object has not been initialized" —— 本类只允许经构造器注入的根 App 取服务。
 */
class SwooleShutdownListen implements ListenerInterface
{
    /**
     * @var App
     */
    protected $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    public function handle($event): void
    {
        Timer::clearAll();
        try {
            $this->cleanWorkerConnections();
        } catch (\Throwable $e) {
            try {
                $this->app->log->error('worker 退出清理失败:' . $e->getMessage());
            } catch (\Throwable $ignore) {
                // 退出路径,日志通道也可能不可用,保持静默退出
            }
        }
    }

    /**
     * 清理本 worker 名下的连接痕迹(幂等,仅动 "{node}.{worker}." 前缀的 fd)。
     * 退出路径三个硬约束决定了实现方式:
     * - Sandbox 无快照:任何 app()/Facade(含 Room::getTable 内部的 app())都会抛异常
     *   → 纯原生 Redis 操作,只引用 Room 的键名常量;
     * - 框架池化 Redis 连接不可用(read error)→ 独立原生连接;
     * - Swoole Table 随进程销毁、Ping 记录带 TTL(ping_timeout+5s)→ 两者无需清理。
     */
    protected function cleanWorkerConnections(): void
    {
        $processName = $this->app->has('swoole.process_name') ? $this->app->make('swoole.process_name') : '';
        if (!preg_match('/^http server #(\d+)$/', (string)$processName, $m)) {
            return;
        }
        $prefix = $this->app->config->get('swoole.node_id', 'node1') . '.' . $m[1] . '.';

        // Redis 清理与共享 Table 清理互不依赖:各自 try/catch,Redis 故障不得短路 Table 分支
        try {
            $cache = $this->connectRedis();

            foreach ($cache->smembers(Room::USER_INFO_FD_PRE) ?: [] as $item) {
                [$fd] = explode('=', $item);
                if (str_starts_with($fd, $prefix)) {
                    $cache->srem(Room::USER_INFO_FD_PRE, $item);
                }
            }
            foreach ($cache->smembers(Room::TYPE_NAME) ?: [] as $type) {
                if (!$type) {
                    continue;
                }
                foreach ($cache->smembers(Room::USER_INFO_FD_PRE . '_' . $type) ?: [] as $item) {
                    [$fd, $uid] = explode('=', $item);
                    if (!str_starts_with($fd, $prefix)) {
                        continue;
                    }
                    $cache->srem(Room::USER_INFO_FD_PRE . '_' . $type, $item);
                    $cache->srem('_ws_' . $type, $fd);
                    $cache->srem('_ws_' . $type . $uid, $fd);
                    // ws.s(Ping 注册集合)无 TTL:正常断开时 removePing 的多键 del 会整键删除,
                    // 但连续异常退出会积累 —— 按本 worker 前缀的原始 fd 一并移除
                    $cache->srem(Ping::CACHE_SET_KEY, $fd);
                }
            }
            $cache->close();
        } catch (\Throwable $e) {
            try {
                $this->app->log->error('worker 退出 Redis 清理失败:' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }

        // 自定义 tables.user 是 Pool 启动前创建的跨 worker 共享内存,单 worker 退出不会销毁,
        // 反复 reload 会累积残行直至撑满容量。注意容器归属:真实 Table 实例挂在 worker 的
        // SwooleApp,而本监听器从 console 根容器解析 —— 必须经 runInSandbox(沙箱克隆自
        // worker app)才能取到真实共享表,根容器 make(Table::class) 只会得到空包装器
        try {
            /** @var \think\swoole\Manager $manager */
            $manager = $this->app->make(\think\swoole\Manager::class);
            $rootLog = $this->app->log;
            $manager->runInSandbox(function (\think\swoole\Table $tables) use ($prefix, $rootLog) {
                $table = $tables->get('user');
                if (!$table) {
                    $rootLog->error('worker 退出 Table 清理失败:tables.user 不存在');
                    return;
                }
                $stale = [];
                foreach ($table as $key => $row) {
                    if (str_starts_with((string)($row['fd'] ?? ''), $prefix)) {
                        $stale[] = $key;
                    }
                }
                foreach ($stale as $key) {
                    $table->del($key);
                }
            });
        } catch (\Throwable $e) {
            $this->app->log->error('worker 退出 Table 清理失败:' . $e->getMessage());
        }
    }

    /**
     * 独立原生 Redis 连接(仅退出清理用,不经框架连接池)
     */
    protected function connectRedis(): \Redis
    {
        $conf = $this->app->config->get('cache.stores.redis', []);
        $redis = new \Redis();
        $redis->connect($conf['host'] ?? '127.0.0.1', (int)($conf['port'] ?? 6379), 2.0);
        if (!empty($conf['password'])) {
            $redis->auth($conf['password']);
        }
        if (!empty($conf['select'])) {
            $redis->select((int)$conf['select']);
        }
        return $redis;
    }
}
