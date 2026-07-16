<?php

use app\webscoket\Manager;
use Swoole\Table;

// think-swoole 4.x 配置(TP8 迁移适配):
// v3 的 server.host/port/options 对应 v4 的 http 段;websocket.handler 语义不变;
// tables.user.fd 由 INT 改为 STRING —— v4 的连接标识为 "{node}.{worker}.{fd}" 字符串
return is_win() ? [] : [
    // 节点标识:必须不含 "." —— think-swoole 4 的连接标识为 "{node}.{worker}.{fd}",
    // 默认取 gethostname(),带点的主机名(如 macOS 的 xxx.local)会让 Pusher 的
    // explode('.') 解析错乱导致推送静默丢失;多节点部署时各节点配不同值
    'node_id'    => env('SWOOLE_NODE_ID', 'node1'),
    'http'       => [
        'enable'     => true,
        'host'       => env('SWOOLE_HOST', '0.0.0.0'), // 监听地址
        'port'       => env('SWOOLE_PORT', 20108), // 监听端口
        // v3 同步阻塞模型用 CPU×4 超配;v4 协程模型单 worker 即可并发,默认 CPU 数,
        // 生产容量按压测结果经环境变量调整
        'worker_num' => (int)env('SWOOLE_WORKER_NUM', swoole_cpu_num()),
        'options'    => [
            'package_max_length' => 20 * 1024 * 1024,
            'buffer_output_size' => 10 * 1024 * 1024,
        ],
    ],
    'websocket'  => [
        'enable'        => true,
        'route'         => false, // 与 v3 一致:任意路径均可完成握手,不走路由调度
        'handler'       => Manager::class,
        'ping_interval' => 25000, // ping频率(语义保留,心跳踢人由 Manager 每连接定时器实现)
        'ping_timeout'  => (int)env('SWOOLE_PING_TIMEOUT', 60000), // 没有ping后退出毫秒数(env 化供测试实例覆盖)
        'room'          => [
            'type'  => 'table',
            'table' => [
                'room_rows'   => 4096,
                'room_size'   => 2048,
                'client_rows' => 8192,
                'client_size' => 2048,
            ],
            'redis' => [
                'host'          => '127.0.0.1',
                'port'          => 6379,
                'max_active'    => 10,
                'max_wait_time' => 5,
            ],
        ],
        'listen'        => [],
        'subscribe'     => [],
    ],
    'rpc'        => [
        'server' => [
            'enable'   => false,
            'port'     => 9000,
            'services' => [
            ],
        ],
        'client' => [
        ],
    ],
    'hot_update' => [
        'enable'  => env('APP_DEBUG', false),
        'name'    => ['*.php'],
        'include' => [app_path(), root_path('crmeb')],
        'exclude' => [],
    ],
    //连接池
    'pool'       => [
        'db'    => [
            'enable'        => true,
            'max_active'    => 3,
            'max_wait_time' => 5,
        ],
        'cache' => [
            'enable'        => true,
            'max_active'    => 3,
            'max_wait_time' => 5,
        ],
        //自定义连接池
    ],
    'tables'     => [//高性能内存数据库
        'user'   => [
            'size'    => 2048 * 50,
            'columns' => [
                ['name' => 'fd', 'size' => 64, 'type' => Table::TYPE_STRING],
                ['name' => 'type', 'size' => 1024, 'type' => Table::TYPE_STRING],
                ['name' => 'user_id', 'type' => Table::TYPE_INT],
                ['name' => 'to_user_id', 'type' => Table::TYPE_INT],
                ['name' => 'tourist', 'type' => Table::TYPE_INT],
                ['name' => 'is_open', 'type' => Table::TYPE_INT],
                ['name' => 'appid', 'size' => 1024, 'type' => Table::TYPE_STRING],
            ]
        ]
    ],
    //队列
    'queue'      => [
        'enable'  => true,
        'workers' => [
            'CRMEB_CHAT' => [],
        ],
    ],
];
