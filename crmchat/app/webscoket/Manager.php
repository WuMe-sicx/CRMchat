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


use crmeb\services\CacheService;
use Swoole\Timer;
use Swoole\WebSocket\Frame;
use think\Event;
use think\Request;
use think\response\Json;
use think\swoole\contract\websocket\HandlerInterface;
use think\swoole\Websocket;
use app\webscoket\Room as NowRoom;

/**
 * think-swoole 4.x 连接处理器(TP8 迁移适配)
 *
 * 与 3.x 的差异:v3 中本类继承 think\swoole\Websocket、每 worker 一个实例,fd 为 int;
 * v4 中实现 HandlerInterface、每连接一个实例(沙箱内),连接标识为字符串 "{node}.{worker}.{fd}",
 * 推送经 Websocket/Pusher 走房间 + 进程间通道,可跨 worker、可从 HTTP 请求上下文调用。
 * 对 handler 层暴露的公有 API(pushing/getUserIdByFds/login/updateTabelField 等)与消息协议
 * 与 3.x 完全一致(协议冻结,ADR-0002)。
 *
 * Class Manager
 * @package app\webscoket
 */
class Manager implements HandlerInterface
{

    /**
     * @var Ping
     */
    protected $pingService;

    /**
     * @var int
     */
    protected $cache_timeout;

    /**
     * 心跳踢人阈值(秒),与 v3 SwooleWorkerStart::ping 的 ping_timeout 语义一致
     * @var int
     */
    protected $ping_timeout;

    /**
     * @var Response
     */
    protected $response;

    /**
     * @var \Redis
     */
    protected $cache;

    /**
     * @var NowRoom
     */
    protected $nowRoom;

    /**
     * 当前连接(v4 沙箱内单例,发送者标识已由框架设置)
     * @var Websocket
     */
    protected $websocket;

    /**
     * @var Event
     */
    protected $event;

    /**
     * 当前连接标识 "{node}.{worker}.{fd}"
     * @var string
     */
    protected $fd = '';

    /**
     * 心跳检查定时器 id
     * @var int
     */
    protected $pingTimer = 0;

    /**
     * 本连接最后一次收到 ping/发出消息的时间(秒)。
     * 踢人判定用实例属性而非 Redis:Timer 回调运行在请求生命周期之外,
     * 框架池化 Redis 连接在该上下文必然 read error(getLastTime 吞错返回 null → 静默失效);
     * Manager 每连接一实例,内存判定零 IO 且无竞态。Redis Ping 记录仍照常写入(观测用)
     * @var int
     */
    protected $lastPingAt = 0;

    const USER_TYPE = ['admin', 'user', 'kefu'];

    /**
     * Manager constructor.
     * @param \think\App $app
     * @param Websocket $websocket
     * @param Event $event
     * @param Response $response
     * @param Ping $ping
     * @param NowRoom $nowRoom
     */
    public function __construct(\think\App $app, Websocket $websocket, Event $event, Response $response, Ping $ping, NowRoom $nowRoom)
    {
        $this->websocket = $websocket;
        $this->event = $event;
        $this->response = $response;
        $this->pingService = $ping;
        $this->nowRoom = $nowRoom;
        $this->cache = CacheService::redisHandler();
        $this->nowRoom->setCache($this->cache);
        $this->ping_timeout = intval($app->config->get('swoole.websocket.ping_timeout', 60000) / 1000);
        // Redis 记录的 TTL 余量:v3 为 +2s,但检查周期 1.5s 时踢人窗口只剩一个 tick(0.5s 余量),
        // 碰上 Redis 惰性过期会静默错过踢人;放宽到 +5s 保证至少两个完整检查窗口
        $this->cache_timeout = $this->ping_timeout + 5;
    }

    /**
     * 连接建立(v4:无 fd 参数,连接标识取自 Websocket 实例)
     * @param Request $request
     * @return mixed
     */
    public function onOpen(Request $request)
    {
        $this->fd = $this->websocket->getSender();

        $type = $request->get('type');
        $token = $request->get('token');
        $app = $request->get('app', 0);
        if (!$token || !in_array($type, self::USER_TYPE)) {
            return $this->websocket->close();
        }

        $this->nowRoom->type($type);

        try {
            $data = $this->exec($type, 'login', [$this->fd, $request->get('form_type', null), ['token' => $token, 'app' => $app], $this->response])->getData();
        } catch (\Throwable $e) {
            return $this->websocket->close();
        }

        if ($data['status'] != 200) {
            return $this->websocket->close();
        }

        $uid = $data['data']['uid'] ?? 0;

        if ($uid) {
            $this->login($type, $uid, $this->fd);
        }

        $this->nowRoom->add($this->fd, $data['data']['appid'] ?? '', $uid);
        $this->lastPingAt = time();
        $this->pingService->createPing($this->fd, time(), $this->cache_timeout);
        $this->startPingTimer();
        $this->send($this->fd, $this->response->message('ping', ['now' => time()]));
        return $this->send($this->fd, $this->response->success($data['data']));
    }

    /**
     * 心跳踢人:v3 由独立 worker 的 Timer 遍历全部连接,v4 无法跨 worker 枚举连接,
     * 改为每连接一个定时器,检查间隔(1500ms)与超时语义与 v3 一致。
     * 注意:v4 连接循环的 recv() 受 swoole 协程 socket 默认 60s 读超时约束——
     * ping_timeout >= 60s 时完全静默的连接会先被 recv 超时断开(无 timeout 包,
     * 时机 60.0s vs 本定时器 61.5s);正常客户端按约定每 25s 发 ping,不受影响(见 issue)
     */
    protected function startPingTimer()
    {
        $this->pingTimer = Timer::tick(1500, function () {
            $last = $this->lastPingAt;
            if ($last && (time() - $last) > $this->ping_timeout) {
                $this->pushing($this->fd, json_encode(['type' => 'timeout']));
                // v4 推送经消息通道异步投递,让出协程等 timeout 包送达后再关闭
                \Swoole\Coroutine::sleep(0.1);
                $this->websocket->close();
            }
        });
    }

    public function login($type, $uid, $fd)
    {
        $key = '_ws_' . $type;
        $this->cache->sadd($key, $fd);
        $this->cache->sadd($key . $uid, $fd);
        $this->refresh($type, $uid);
    }

    /**
     * 用用户id获取fd
     * @param int $userId
     * @param string $type
     * @return bool|mixed|string
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function getUserIdByFd(int $userId, string $type = '')
    {
        $key = '_ws_' . $type;
        return $this->cache->sMembers($key . $userId);
    }

    /**
     * 刷新key
     * @param $type
     * @param $uid
     */
    public function refresh($type, $uid)
    {
        $key = '_ws_' . $type;
        $this->cache->expire($key, 1800);
        $this->cache->expire($key . $uid, 1800);
    }


    /**
     * @param int $userId
     * @return array
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function getUserIdByFds(int $userId)
    {
        $toUserFd = [];
        foreach (['user', 'kefu'] as $type) {
            $toUserFd = array_merge($toUserFd, $this->getUserIdByFd($userId, $type) ?: []);
        }
        return array_merge(array_unique($toUserFd));
    }

    /**
     * @param int $userId
     * @param int $toUserId
     * @param string $field
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function updateTabelField(int $userId, int $toUserId, string $field = 'to_user_id')
    {
        $fds = $this->getUserIdByFds($userId);
        foreach ($fds as $fd) {
            $this->nowRoom->update($fd, $field, $toUserId);
        }
    }

    public function logout($type, $uid, $fd)
    {
        $key = '_ws_' . $type;
        $this->cache->srem($key, $fd);
        $this->cache->srem($key . $uid, $fd);
    }

    /**
     * @param $type
     * @param string $uid
     * @return array
     */
    public static function userFd($type, $uid = '')
    {
        $key = '_ws_' . $type . $uid;
        return CacheService::redisHandler()->smembers($key) ?: [];
    }

    /**
     * 执行事件调度
     * @param $type
     * @param $method
     * @param $result
     * @return null|Json
     */
    protected function exec($type, $method, $result)
    {
        if (!in_array($type, self::USER_TYPE)) {
            return null;
        }
        if (!is_array($result)) {
            return null;
        }
        /** @var Json $response */
        return $this->event->until('swoole.websocket.' . $type, [$method, $result, $this, $this->nowRoom]);
    }

    /**
     * 收到消息(v4:frame->fd 为 worker 内局部 fd,连接标识一律使用 $this->fd)
     * @param Frame $frame
     * @return bool
     */
    public function onMessage(Frame $frame)
    {
        $info = $this->nowRoom->get($this->fd);
        $result = json_decode($frame->data, true) ?: [];

        if (!isset($result['type']) || !$result['type']) return true;
        $this->refresh($info['type'], $info['user_id']);
        if ($result['type'] == 'ping') {
            return $this->send($this->fd, $this->response->message('ping', ['now' => time()]));
        }

        $data = $result['data'] ?? [];

        /** @var Response $res */
        $res = $this->exec($info['type'], $result['type'], [$this->fd, $result['form_type'] ?? null, $data, $this->response]);
        if ($res) return $this->send($this->fd, $res);
        return true;
    }

    /**
     * 发送文本响应
     * @param $fd
     * @param Json $json
     * @return bool
     */
    public function send($fd, \think\response\Json $json)
    {
        $this->lastPingAt = time();
        $this->pingService->createPing($fd, time(), $this->cache_timeout);
        return $this->pushing($fd, $json->getData());
    }

    /**
     * 发送(经房间 + 进程间通道投递,可跨 worker;目标不在线时静默丢弃,
     * 等价于 v3 的 isEstablished 判断)
     * @param $data
     * @return bool
     */
    public function pushing($fds, $data, $exclude = null)
    {
        if ($data instanceof \think\response\Json) {
            $data = $data->getData();
        }
        $data = is_array($data) ? json_encode($data) : $data;
        $fds = is_array($fds) ? $fds : [$fds];
        $targets = [];
        foreach ($fds as $fd) {
            if (!$fd) {
                continue;
            }
            if ($exclude && is_array($exclude) && !in_array($fd, $exclude)) {
                continue;
            } elseif ($exclude && $exclude == $fd) {
                continue;
            }
            $targets[] = (string)$fd;
        }
        if ($targets) {
            $this->websocket->to($targets)->push($data);
        }
        return true;
    }

    /**
     * 连接关闭(v4:无参数,标识取实例状态)
     */
    public function onClose()
    {
        if ($this->pingTimer) {
            Timer::clear($this->pingTimer);
            $this->pingTimer = 0;
        }
        $fd = $this->fd;
        if ($fd === '') {
            return;
        }
        if ($this->nowRoom->exist($fd)) {
            $data = $this->nowRoom->get($fd);
            $this->nowRoom->deleteFd($data['type'], $data['user_id'], $fd);
            $this->logout($data['type'], $data['user_id'], $fd);
            $this->nowRoom->type($data['type'])->del($fd);
            $this->exec($data['type'], 'close', [$fd, null, ['data' => $data], $this->response]);
        }
        $this->pingService->removePing($fd);
    }

    /**
     * 出站消息编码(v4 Pusher 投递前回调);本项目协议为纯 JSON 文本
     * @param mixed $message
     * @return string
     */
    public function encodeMessage($message)
    {
        if ($message instanceof \think\response\Json) {
            return json_encode($message->getData());
        }
        if (is_array($message)) {
            return json_encode($message);
        }
        return $message;
    }
}
