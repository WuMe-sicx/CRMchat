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

namespace crmeb\services;

use app\webscoket\Manager;
use think\App;
use think\facade\Log;
use think\swoole\Websocket;

/**
 * 异步任务
 * Class SwooleTaskService
 * @package crmeb\services
 */
class SwooleTaskService
{

    /**
     * 任务类型
     * @var string
     */
    protected $taskType = 'message';

    /**
     * 送达人
     * @var array
     */
    protected $to;

    /**
     * 任务内容
     * @var array
     */
    protected $data = ['type' => null, 'data' => []];

    /**
     * 排除发送人
     * @var array
     */
    protected $except;

    /**
     * 任务区分类型
     * @var string
     */
    protected $type;

    /**
     * SwooleTaskService constructor.
     * @param string|null $taskType
     * @param App|null $app
     */
    public function __construct(string $taskType = null, App $app = null)
    {
        if ($taskType) {
            $this->taskType = $taskType;
        }
    }

    /**
     * 任务类型
     * @param string $taskType
     * @return $this
     */
    public function taskType(string $taskType)
    {
        $this->taskType = $taskType;
        return $this;
    }

    /**
     * 消息类型
     * @param string $type
     * @return $this
     */
    public function type(string $type)
    {
        $this->data['type'] = $type;
        return $this;
    }

    /**
     * 设置送达人
     * @param $to
     * @return $this
     */
    public function to($to)
    {
        $this->to = is_array($to) ? $to : func_get_args();
        return $this;
    }

    /**
     * 设置除那个用户不发送
     * @param $except
     * @return $this
     */
    public function except($except)
    {
        $this->except = is_array($except) ? $except : [$except];
        return $this;
    }

    /**
     * 设置参数
     * @param $data
     * @return $this
     */
    public function data($data)
    {
        $this->data['data'] = is_array($data) ? $data : func_get_args();
        return $this;
    }

    /**
     * 执行任务
     *
     * think-swoole 4.x 适配:v3 经 task worker + swoole.task 事件(SwooleTaskListen::message)
     * 中转推送;v4 无 task worker,改为直接按原 message 语义解析目标 fd 并经
     * Websocket/Pusher 推送(跨 worker 走进程间通道,目标不在线时静默丢弃,
     * 等价于 v3 的 isEstablished 判断)。载荷与判定逻辑与 SwooleTaskListen 逐行对应。
     */
    public function push()
    {
        // 先快照本次调用的全部参数:v4 直推路径包含 Redis/ipc 协程让出点,
        // 快照 + finally 复位保证同 worker 并发协程间不串状态
        $to = $this->to;
        $except = $this->except ?? [];
        $data = $this->data;
        $type = $this->type;
        try {
            $userId = is_array($to) ? $to : [$to];
            $payload = json_encode($data);
            $targets = [];
            if (!count($userId) && $type != 'user') {
                $fds = Manager::userFd(0);
                foreach ($fds as $fd) {
                    if (!in_array($fd, $except)) {
                        $targets[] = (string)$fd;
                    }
                }
            } else {
                foreach ($userId as $id) {
                    $fds = Manager::userFd($type, $id);
                    foreach ($fds as $fd) {
                        if (!in_array($fd, $except)) {
                            $targets[] = (string)$fd;
                        }
                    }
                }
            }
            if ($targets) {
                /** @var Websocket $websocket */
                $websocket = app()->make(Websocket::class);
                $websocket->to(array_unique($targets))->push($payload);
            }
        } catch (\Throwable $e) {
            Log::error('任务执行失败,失败原因:' . $e->getMessage());
        } finally {
            $this->reset();
        }
    }

    /**
     * 实例化
     * v4 适配:每次返回新实例。v3 的进程级单例在 task() 单次同步调用下安全,
     * 但 v4 直推路径含协程让出点,共享可变单例会在并发协程间串 type/to/data 状态
     * @return static
     */
    public static function instance(string $taskType = null, App $app = null)
    {
        return new static($taskType, $app);
    }

    /**
     * 客服任务
     * @return SwooleTaskService
     */
    public static function kefu(App $app = null)
    {
        $service = self::instance(null, $app);
        $service->type = __FUNCTION__;
        return $service;
    }

    /**
     * 后台任务
     * @return SwooleTaskService
     */
    public static function admin(App $app = null)
    {
        $service = self::instance(null, $app);
        $service->type = __FUNCTION__;
        return $service;
    }

    /**
     * 用户任务
     * @return SwooleTaskService
     */
    public static function user(App $app = null)
    {
        $service = self::instance(null, $app);
        $service->type = __FUNCTION__;
        return $service;
    }


    /**
     * 重置数据
     * @return $this
     */
    protected function reset()
    {
        $this->taskType = 'message';
        $this->except = null;
        $this->data = ['type' => null, 'data' => []];
        $this->to = null;
        $this->type = null;
        return $this;
    }
}
