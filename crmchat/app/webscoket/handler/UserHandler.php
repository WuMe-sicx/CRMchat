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


namespace app\webscoket\handler;

use app\services\ApplicationServices;
use app\services\chat\ChatServiceRecordServices;
use app\services\chat\ChatUserServices;
use app\webscoket\BaseHandler;
use app\webscoket\Response;
use crmeb\services\CacheService;
use think\response\Json;

/**
 * Class UserHandler
 * @package app\webscoket\handler
 */
class UserHandler extends BaseHandler
{

    /**
     * 用户登陆
     * @param array $data
     * @param Response $response
     * @return bool|Json|null
     */
    public function login(array $data = [], Response $response)
    {

        if (!isset($data['token']) || !$token = $data['token']) {
            return $response->fail('缺少应用token!');
        }

        try {
            /** @var ApplicationServices $services */
            $services = app()->make(ApplicationServices::class);
            $application = $services->parseToken($token);
        } catch (\Throwable $e) {
            return $response->fail($e->getMessage());
        }

        $appId = $application['appInfo']['appid'] ?? null;

        if (!$appId) {
            return $response->fail('解析token失败');
        }

        if (!isset($application['user'])) {
            return $response->success('login', ['appid' => $appId]);
        }

        //携带用户信息的连接通知客服人员
        if (isset($application['user'])) {
            $user = $application['user'];
            /** @var ChatServiceRecordServices $service */
            $service = app()->make(ChatServiceRecordServices::class);
            //$res 未定义(#58):form_type 由 Manager::onOpen 作为独立位置参数传入,落在 $this->formType,
            //不在 $data 里——原写法恒因未定义变量退化为 1,丢失真实 form_type
            $service->updateRecord(['to_user_id' => $user['id']], ['online' => 1, 'type' => $this->formType ?? 1]);
            //给所有在线客服人员发送当前用户上线消息
            $this->manager->pushing($this->room->getKefuRoomAll(), $response->message('user_online', [
                'user_id' => $user['id'],
                'online' => 1
            ])->getData(), $this->fd);
        }

        return $response->success('login', ['appid' => $appId, 'uid' => $user['id'] ?? 0]);
    }

    /**
     * 注册或者更新用户
     * @param array $data
     * @param Response $response
     * @return bool|Json|null
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function user(array $data = [], Response $response)
    {
        $frame = $this->room->get($this->fd);
        if (!$frame) {
            return $response->fail('连接不存在');
        }
        $appId = $frame['appid'];
        $update = $data['update'] ?? 0;
        $user = [
            'uid' => $data['uid'] ?? 0,
            'nickname' => $data['nickname'] ?? '',
            'avatar' => $data['avatar'] ?? '',
            'phone' => $data['phone'] ?? '',
            'openid' => $data['openid'] ?? '',
            'type' => $data['type'] ?? 0,
        ];
        if (!$user['uid']) {
            return $response->fail('缺少UID');
        }

        //越权缓解(#32/#87 partial mitigation,cc-review 复审后改用原子 INCR):uid 完全由客户端
        //提供且可枚举,按连接(fd)限制尝试次数,阻断同一连接批量扫描猜测他人 uid(不解决单次
        //命中已知 uid 的定向读取/身份绑定,见 #32 已知限制;断开重连即可获得新额度,真正的
        //服务端可信身份凭据留待后续票)。fd 不共享单一来源(不同于 mobile 侧的 IP),不构成
        //#87 二轮复审指出的那种整租户级 DoS 面,保留
        $probeKey = 'uid_probe_ws_' . $this->fd;
        $probeCount = (int)CacheService::redisHandler()->incr($probeKey);
        //每次都补一次"缺失才设置"的过期时间(#87 cc-review 二轮复审),不只在 $probeCount===1
        //时设置一次:INCR 与 EXPIRE 非同一原子操作,若恰好在两者之间崩溃/网络抖动,该 key 会
        //永不过期——之后 fd 被复用给全新连接时,会被一个不相关的历史计数错误拒绝。每次自检
        //ttl 缺失(<0)就补挂,代价是多一次 Redis 调用,换来自愈而非"永久卡死"
        if (CacheService::redisHandler()->ttl($probeKey) < 0) {
            CacheService::redisHandler()->expire($probeKey, 60);
        }
        if ($probeCount > 10) {
            return $response->fail('操作过于频繁');
        }

        try {
            /** @var ApplicationServices $services */
            $services = app()->make(ApplicationServices::class);
            $userInfo = $services->createUser($appId, $user);
        } catch (\Throwable $e) {
            return $response->fail($e->getMessage());
        }

        $this->room->update($this->fd, 'user_id', $userInfo['id']);

        /** @var ChatServiceRecordServices $service */
        $service = app()->make(ChatServiceRecordServices::class);
        /** @var ChatUserServices $userService */
        $userService = app()->make(ChatUserServices::class);
        //在线状态跨表包事务(#49)
        $service->transaction(function () use ($service, $userService, $userInfo) {
            $service->update(['to_user_id' => $userInfo['id']], ['online' => 1]);
            $userService->update(['id' => $userInfo['id']], ['online' => 1]);
        });

        $toUserId = $data['to_user_id'] ?? 0;
        if ($toUserId) {
            $userId = $userInfo['id'];
            $this->room->update($this->fd, 'to_user_id', $toUserId);
            //不是游客进入记录
            if (!$frame['tourist']) {
                $service->markRead($appId, $userId, $toUserId);
            }


            $this->manager->pushing($this->fd, $response->message('mssage_num', ['user_id' => $toUserId, 'num' => 0, 'recored' => (object)[]])->getData());
        }
        $this->manager->login($frame['type'], $userInfo['id'], $this->fd);

        $this->manager->pushing($this->room->getKefuRoomAll(), $response->message('user_online', [
            'user_id' => $userInfo['id'],
            'online' => 1
        ])->getData(), $this->fd);

        return $response->success('user');
    }

}
