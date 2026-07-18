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

use app\jobs\ServiceTransfer;
use app\jobs\UniPush;
use app\services\chat\ChatServiceAuxiliaryServices;
use app\services\chat\ChatServiceDialogueRecordServices;
use app\services\chat\ChatServiceRecordServices;
use app\services\chat\ChatServiceServices;
use app\services\chat\ChatUserServices;
use crmeb\services\SwooleTaskService;
use crmeb\utils\Arr;
use Swoole\Timer;
use think\exception\ValidateException;
use think\facade\Log;

/**
 * socket 事件基础类
 * Class BaseHandler
 * @package app\webscoket
 */
abstract class BaseHandler
{

    /**
     * @var Manager
     */
    protected $manager;

    /**
     * @var Room
     */
    protected $room;

    /**
     * @var int
     */
    protected $fd;

    /**
     * 用户聊天端
     * @var int|null
     */
    protected $formType;

    /**
     * 登陆
     * @param array $data
     * @param Response $response
     * @return mixed
     */
    abstract public function login(array $data = [], Response $response);

    /**
     * 事件入口
     * @param $event
     * @return |null
     */
    public function handle($event)
    {
        [$method, $result, $manager, $room] = $event;
        $this->manager = $manager;
        $this->room = $room;
        $this->fd = array_shift($result);
        $this->formType = array_shift($result);
        if (method_exists($this, $method)) {
            return $this->{$method}(...$result);
        } else {
            Log::error('socket 回调事件' . $method . '不存在,消息内容为:' . json_encode($result));
            return null;
        }
    }

    /**
     * 聊天事件
     * @param array $data
     * @param Response $response
     * @return bool|\think\response\Json|null
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function chat(array $data = [], Response $response)
    {
        $user = $this->room->get($this->fd);
        if (!$user) {
            return $response->fail('聊天用户不存在');
        }
        $appId = $user['appid'];
        $to_user_id = $data['to_user_id'] ?? 0;
        $msn_type = $data['type'] ?? 0;
        $msn = $data['msn'] ?? '';
        $formType = $this->formType ?? null;
        $userId = $user['user_id'];
        $other = $data['other'] ?? [];
        $guid = $data['guid'] ?? 0;
        if (!$to_user_id) {
            return $response->message('err_tip', ['msg' => '用户不存在']);
        }
        if ($to_user_id == $userId) {
            return $response->message('err_tip', ['msg' => '不能和自己聊天']);
        }

        /** @var ChatServiceDialogueRecordServices $logServices */
        $logServices = app()->make(ChatServiceDialogueRecordServices::class);
        if (!in_array($msn_type, ChatServiceDialogueRecordServices::MSN_TYPE)) {
            return $response->message('err_tip', ['msg' => '格式错误']);
        }
        $msn = trim(strip_tags(str_replace(["\n", "\t", "\r", "&nbsp;"], '', htmlspecialchars_decode($msn))));
        $data = compact('to_user_id', 'msn_type', 'msn');
        $data['add_time'] = time();
        $data['appid'] = $appId;
        $data['user_id'] = $userId;
        $data['guid'] = $guid;
        $data['is_send'] = 1;

        $toUserFd = $this->manager->getUserIdByFds($to_user_id);

        $toUser = ['to_user_id' => -1];
        $fremaData = [];
        foreach ($toUserFd as $value) {
            if ($frem = $this->room->get($value)) {
                $fremaData[] = $frem;
                if ($frem['to_user_id'] == $userId) {
                    $toUser = $frem;
                }
            }
        }
        //是否在线
        $userOnline = count($fremaData) ? 1 : 0;
        //是否和当前用户对话
        $online = $toUserFd && $toUser && $toUser['to_user_id'] == $userId;
        $data['type'] = $online ? 1 : 0;
        if (in_array($msn_type, [5, 6])) {
            $data['other'] = json_encode($other);
        } else {
            $data['other'] = '';
        }
        /** @var ChatServiceRecordServices $serviceRecored */
        $serviceRecored = app()->make(ChatServiceRecordServices::class);
        /** @var ChatUserServices $userService */
        $userService = app()->make(ChatUserServices::class);
        //消息入库 + 会话汇总(未读数/预览/双向镜像)包同一事务(#46):中途失败不留孤儿消息——
        //不会再出现"消息已入库但客服会话列表/未读不更新,客服永远看不到"
        $unMessagesCount = 0;
        $_userInfo = null;
        $data = $logServices->transaction(function () use ($logServices, $serviceRecored, $userService, $data, $user, $userId, $to_user_id, $msn, $formType, $msn_type, $userOnline, &$unMessagesCount, &$_userInfo) {
            $data = $logServices->save($data);
            $data = $data->toArray();
            $data['_add_time'] = $data['add_time'];
            $data['add_time'] = strtotime($data['add_time']);

            $_userInfo = $userService->getUserInfo($data['user_id'], ['nickname', 'avatar', 'version', 'is_tourist', 'online']);
            $isTourist = $_userInfo['is_tourist'];
            $data['nickname'] = $_userInfo['nickname'] ?? '';
            $data['avatar'] = $_userInfo['avatar'] ?? '';

            //用户向客服发送消息，判断当前客服是否在登录中
            $unMessagesCount = $logServices->getMessageNum(['user_id' => $userId, 'to_user_id' => $to_user_id, 'type' => 0]);
            //记录当前用户和他人聊天记录
            $data['recored'] = $serviceRecored->saveRecord(
                $user['appid'],
                $userId,
                $to_user_id,
                $msn,
                $formType ?? 0,
                $msn_type,
                $unMessagesCount,
                (int)$isTourist,
                $data['nickname'],
                $data['avatar'],
                $userOnline
            );
            $data['recored']['nickname'] = isset($_userInfo['version']) && $_userInfo['version'] ? '[' . $_userInfo['version'] . ']' . $data['recored']['nickname'] : $data['recored']['nickname'];
            $data['recored']['_update_time'] = date('Y-m-d H:i', $data['recored']['update_time']);
            return $data;
        });
        /** @var ChatServiceServices $services */
        $services = app()->make(ChatServiceServices::class);
        $kefuInfo = $services->get(['user_id' => $to_user_id, 'appid' => $user['appid']], ['is_backstage', 'online', 'client_id', 'auto_reply']);
        if (!$kefuInfo) {
            $clientId = '';
            $auto_reply = false;
            $kefuOnline = false;
            $isBackstage = false;
        } else {
            $clientId = $kefuInfo->client_id;
            $auto_reply = !!$kefuInfo->auto_reply;
            $kefuOnline = !!$kefuInfo['online'];
            $isBackstage = !!$kefuInfo['is_backstage'];
        }

        //开启自动回复:真人客服正在与该用户实时对话时跳过,避免自动+人工双回复(#58)
        if ($auto_reply && !($online && $kefuOnline)) {
            $app = app();
            Timer::after(100, function () use ($app, $services, $appId, $to_user_id, $other, $msn_type, $userId, $msn, $response) {
                try {
                    $data = $services->autoReply($app, $appId, $to_user_id, $userId, $msn, $msn_type, $other);
                    if ($data) {
                        //给当前用户自动回复
                        $toUserFd = $this->manager->getUserIdByFds($userId);
                        $this->manager->pushing($toUserFd, $response->message('reply', $data)->getData());
                        //给对方回复消息
                        $toUserFd = $this->manager->getUserIdByFds($to_user_id);
                        $this->manager->pushing($toUserFd, $response->message('chat', $data)->getData());
                    }
                } catch (\Throwable $e) {
                    //Timer 回调运行在请求生命周期之外,异常不会有任何上层兜底(#46)
                    Log::error('自动回复失败:' . $e->getMessage());
                }
            });
        }
        $toUserOnline = !!$userService->value(['id' => $to_user_id], 'online');
        //是否在线
        if ($online && $toUserOnline) {
            $this->manager->pushing($toUserFd, $response->message('reply', $data)->getData());
        } else {
            //用户在线，可是没有和当前用户进行聊天，给当前用户发送未读条数
            if ($toUserFd && $toUser['to_user_id'] != $userId && $isBackstage && $kefuOnline) {
                $data['recored']['nickname'] = $_userInfo['nickname'];
                $data['recored']['avatar'] = $_userInfo['avatar'];

                $data['recored']['online'] = $userOnline;
                $allUnMessagesCount = $logServices->getMessageNum([
                    'appid' => $user['appid'],
                    'to_user_id' => $to_user_id,
                    'type' => 0
                ]);

                $this->manager->pushing($toUserFd, $response->message('mssage_num', [
                    'user_id' => $userId,
                    'num' => $unMessagesCount,//某个用户的未读条数
                    'allNum' => $allUnMessagesCount,//总未读条数
                    'recored' => $data['recored']
                ])->getData());
            } else if ($kefuOnline && $clientId && $kefuInfo) {
                //客服不在线,但是客服在app登录了,状态保持在线,发送app推送消息
                UniPush::dispatch([
                    ['nickname' => $data['nickname'], 'to_user_id' => $to_user_id, 'user_id' => $userId, 'appid' => $appId],
                    $clientId,
                    [
                        'content' => $msn,
                        'msn_type' => $data['msn_type'],
                        'other' => is_string($data['other']) ?
                            json_decode($data['other'], true) :
                            $data['other'],
                    ]
                ]);
            } else if (!($kefuOnline && $clientId) && $kefuInfo) {
                //客服不在线,或虽标记在线但没有可用的 app 推送令牌(#84):is_app 客服卸载/换绑
                //设备后 client_id 清空,online 由 close() 的幽灵在线守卫收窄但仍可能滞后一拍——
                //旧写法只判 !$kefuOnline,这种"标记在线却无处可推"的中间态会被两个分支都漏掉、
                //消息静默丢失,现在与上面的 UniPush 分支互补覆盖全部情形
                $this->authTransfer($response, $data['appid'], $userId, $to_user_id);
            }
        }

        $data['recored'] = $serviceRecored->get(['user_id' => $userId, 'to_user_id' => $to_user_id], ['*'], ['user']);
        if ($data['recored']) {
            $data['recored'] = $data['recored']->toArray();
            $data['recored']['_update_time'] = date('Y-m-d H:i', $data['recored']['update_time']);
            $data['recored']['nickname'] = isset($data['recored']['user']['version']) && $data['recored']['user']['version'] ? '[' . $data['recored']['user']['version'] . ']' . $data['recored']['nickname'] : $data['recored']['nickname'];
        }
        return $response->message('chat', $data);
    }

    /**
     * 聊天自动转接
     * @param Response $response
     * @param string $appid
     * @param $userId
     * @param $kfuUserId
     * @return bool
     */
    protected function authTransfer(Response $response, string $appid, $userId, $kfuUserId)
    {
        /** @var ChatServiceServices $services */
        $services = app()->make(ChatServiceServices::class);
        //客服不在线,app端也不在线,自动转接给在线的客服
        $kefuUserInfo = $services->getColumn(['online' => 1, 'appid' => $appid], 'user_id,id');
        //候选池排除本人(#84 复审):调用方之一是 BaseHandler::chat 的"online 卡 1 但无可用
        //client_id"兜底分支——此时触发转接的这位客服自己仍带着 online=1,若不排除,唯一在线
        //候选就是他自己,"转接"会把用户重新指回同一个联系不上的客服,等于没转
        $userIds = array_values(array_diff(array_column($kefuUserInfo ?: [], 'user_id'), [$kfuUserId]));
        if (!$userIds) {
            //pushing() 第一参要的是连接标识(fd),不是业务 userId(#84 复审):原写法直接把
            //$userId 当 fd 传,目标客户永远收不到这条"暂无客服在线"通知——先解析出其当前 fd
            $userFd = $this->manager->getUserIdByFds($userId);
            return $this->manager->pushing($userFd, $response->message('kefu_logout', [
                'user_id' => $kfuUserId,
                'online' => 0
            ])->getData());
        }
        mt_srand();
        $kefuToUserId = $userIds[array_rand($userIds)] ?? 0;

        /** @var ChatServiceDialogueRecordServices $service */
        $service = app()->make(ChatServiceDialogueRecordServices::class);
        $where = ['chat' => [$kfuUserId, $userId]];
        $messageData = $service->getMessageOne($where);
        $messageData = $messageData ? $messageData->toArray() : [];

        try {
            /** @var ChatServiceRecordServices $serviceRecord */
            $serviceRecord = app()->make(ChatServiceRecordServices::class);
            $info = $serviceRecord->get(['user_id' => $kfuUserId, 'to_user_id' => $userId, 'appid' => $appid], ['id', 'user_id', 'to_user_id', 'type', 'message_type', 'is_tourist', 'avatar', 'nickname']);
            /** @var ChatServiceAuxiliaryServices $transfeerService */
            $transfeerService = app()->make(ChatServiceAuxiliaryServices::class);
            $record = $service->transaction(function () use ($info, $serviceRecord, $messageData, $appid, $transfeerService, $service, $kfuUserId, $userId, $kefuToUserId) {
                $record = $serviceRecord->saveRecord(
                    $appid,
                    $userId,
                    $kefuToUserId,
                    $messageData['msn'] ?? '',
                    $info['type'] ?? 1,
                    $messageData['message_type'] ?? 1,
                    0,
                    (int)($info['is_tourist'] ?? 0),
                    $info['nickname'] ?? "",
                    $info['avatar'] ?? ''
                );
                $res = $serviceRecord->delete(['user_id' => $kfuUserId, 'to_user_id' => $userId, 'appid' => $appid]);
                $res = $res && $serviceRecord->delete(['user_id' => $userId, 'to_user_id' => $kfuUserId, 'appid' => $appid]);
                $transfeerService->saveAuxliary([
                    'binding_id' => $userId,
                    'relation_id' => $kefuToUserId,
                    'appid' => $appid
                ]);
                if (!$record && !$res) {
                    throw new ValidateException('转接客服失败');
                }
                return $record;
            });

            $keufInfo = $services->get(['user_id' => $kfuUserId], ['avatar', 'nickname']);
            if ($keufInfo) {
                $keufInfo = $keufInfo->toArray();
            } else {
                $keufInfo = (object)[];
            }
            /** @var ChatUserServices $userService */
            $userService = app()->make(ChatUserServices::class);
            $version = $userService->value(['id' => $userId], 'version');
            if ($version) {
                $record['nickname'] = '[' . $version . ']' . $record['nickname'];
            }
            //给转接的客服发送消息通知
            $kefuToUserIdFd = $this->manager->getUserIdByFds($kefuToUserId);
            $this->manager->pushing($kefuToUserIdFd, $response->message('transfer', [
                'recored' => $record,
                'kefuInfo' => $keufInfo
            ]));
            //给当前客服发送此用户已被转接走的消息通知
            $kefuUserFd = $this->manager->getUserIdByFds($kfuUserId);
            if ($kefuUserFd) {
                $this->manager->pushing($kefuUserFd, $response->message('rm_transfer', [
                    'recored' => $info->toArray()
                ]));
            }
            //告知用户对接此用户聊天
            $keufToInfo = $services->get(['user_id' => $kefuToUserId], ['avatar', 'nickname']);
            $userIdFd = $this->manager->getUserIdByFds($userId);
            $this->manager->pushing($userIdFd, $response->message('to_transfer', [
                'toUid' => $kefuToUserId,
                'avatar' => $keufToInfo['avatar'] ?? '',
                'nickname' => $keufToInfo['nickname'] ?? ''
            ])->getData());

        } catch (\Exception $e) {
            Log::error('自动转接客服失败:' . $e->getMessage());
        }

    }

    /**
     * 切换用户聊天
     * @param array $data
     * @param Response $response
     * @return \think\response\Json
     */
    public function to_chat(array $data = [], Response $response)
    {
        $toUserId = $data['id'] ?? 0;
        $res = $this->room->get($this->fd);
        if ($res) {
            $userId = $res['user_id'];
            $this->manager->updateTabelField($userId, $toUserId);

            //不是游客进入记录
            if (!$res['tourist'] && $toUserId) {
                /** @var ChatServiceRecordServices $service */
                $service = app()->make(ChatServiceRecordServices::class);
                $service->markRead($res['appid'], $userId, $toUserId);
            }
            return $response->message('mssage_num', ['user_id' => $toUserId, 'num' => 0, 'recored' => (object)[]]);
        }
    }

    /**
     * @param array $data
     * @param Response $response
     * @return \think\response\Json
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function open(array $data = [], Response $response)
    {
        $open = $data['open'] ?? 0;
        $res = $this->room->get($this->fd);
        if ($res) {
            $userId = $res['user_id'];
            $this->manager->updateTabelField($userId, $open, 'is_open');
        }
        return $response->message('open', ['message' => 'ok']);
    }

    /**
     * 测试原样返回
     * @param array $data
     * @param Response $response
     * @return bool|\think\response\Json|null
     */
    public function test(array $data = [], Response $response)
    {
        return $response->success($data);
    }

    /**
     * 关闭连接触发
     * @param array $data
     * @param Response $response
     */
    public function close(array $data = [], Response $response)
    {
        $usreId = $data['data']['user_id'] ?? 0;
        $appId = $data['data']['appid'] ?? '';
        $type = $data['data']['type'] ?? '';
        if ($usreId) {
            /** @var ChatServiceServices $service */
            $service = app()->make(ChatServiceServices::class);
            //幽灵离线守卫(#49):Manager::onClose 先把本 fd 从 _ws_<type><uid> 集合移除、再派发
            //close 事件,此时该 uid 若在此类型下仍有其它存活 fd(多设备/刷新重连未完成),说明
            //还有一条真实在线连接,不应把它误置离线("实连却显示离线"进而被 authTransfer 转走)。
            // ponytail: 新连接的 DB online=1 写入先于其 fd 注册进 _ws_<type><uid>(见
            // Manager::onOpen),若与本次 close 判定的窄窗口重叠,仍可能误判"无存活 fd"——
            // 短暂让出协程给并发中的新连接一点落地时间,收窄(而非彻底消除)该竞态;彻底消除
            // 需要连接代际号/CAS,超出本票(#49)范围,升级路径见后续票。
            \Swoole\Coroutine::sleep(0.15);
            if (!Manager::userFd($type, $usreId)) {
                //is_app 幽灵在线守卫(#84):原写法只要 is_app=1 就永久跳过整段重置。改为要求
                //is_app 与 client_id 同时非空才当作"仍可经 app 触达"——client_id 从未提交/已被
                //清空(如显式登出)时不再让孤零零的 is_app=1 挡住 online 复位。
                // ponytail: 不在此处仅凭 WS 层信号(断线/心跳超时)反向清 client_id/is_app——
                //心跳静默不等于推送令牌失效(app 退后台/网络切换都会静默,推送通常仍有效),
                //且默认 60s ping_timeout 下心跳超时定时器本身大概率被 swoole 协程 socket 自身的
                //60s recv() 超时抢先触发(见 Manager::startPingTimer 注释),这条信号在默认配置
                //下并不可靠。client_id 因此只在显式登出(fullLogout,HTTP/WS 两处统一入口)时被
                //清空;"客服卸载 app 却从未登出"这类静默失联,真正可靠的判据是推送回执/失败反馈,
                //超出本票范围,升级路径见后续票。
                $kefuInfo = $service->get(['appid' => $appId, 'user_id' => $usreId], ['is_app', 'client_id']);
                $appReachable = $kefuInfo && $kefuInfo['is_app'] && $kefuInfo['client_id'];
                if (!$appReachable) {
                    $service->transaction(function () use ($service, $appId, $usreId) {
                        //where 补 appid(#49):跨表原子写,防止只按 user_id 定位到非本次连接归属的行
                        $service->update(['appid' => $appId, 'user_id' => $usreId], ['online' => 0]);
                        /** @var ChatUserServices $userService */
                        $userService = app()->make(ChatUserServices::class);
                        $userService->update(['id' => $usreId], ['online' => 0]);
                        //record 表写回归同一事务(#84 复审):此前被误拆到事务外,后一步失败会
                        //留下"主体已离线、会话列表仍在线"的半写状态
                        /** @var ChatServiceRecordServices $recordSService */
                        $recordSService = app()->make(ChatServiceRecordServices::class);
                        $recordSService->updateRecord(['to_user_id' => $usreId], ['online' => 0]);
                    });
                    //广播挪进守卫内(#49 复审):原写法广播无条件跟在守卫外,守卫刚判定"还有其它
                    //存活连接、不应下线",紧接着仍向全体客服广播这个用户已离线——直接抵消守卫
                    //本身的效果
                    $this->manager->pushing($this->room->getKefuRoomAll(), $response->message('user_online', [
                        'online' => 0,
                        'user_id' => $usreId
                    ]), $this->fd);
                }
            }

        }
    }
}
