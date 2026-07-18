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

namespace app\services\kefu;


use app\dao\chat\ChatServiceDao;
use app\jobs\AutoBadge;
use app\jobs\ServiceTransfer;
use app\services\chat\ChatServiceAuxiliaryServices;
use app\services\chat\ChatServiceDialogueRecordServices;
use app\services\chat\ChatServiceRecordServices;
use app\services\chat\ChatServiceServices;
use app\services\chat\ChatUserServices;
use crmeb\basic\BaseServices;
use crmeb\services\SwooleTaskService;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;
use think\exception\ValidateException;

/**
 * Class KefuServices
 * @package app\services\kefu
 */
class KefuServices extends BaseServices
{

    /**
     * KefuServices constructor.
     * @param ChatServiceDao $dao
     */
    public function __construct(ChatServiceDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * 获取客服列表
     * @param array $where
     * @return array
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getServiceList(array $where, array $noId)
    {
        $where['status'] = 1;
        $where['noId'] = $noId;
        $where['online'] = 1;
        [$page, $limit] = $this->getPageValue();
        $list = $this->dao->getServiceList($where, $page, $limit);
        $count = $this->dao->count($where);
        return compact('list', 'count');
    }

    /**
     * 获取聊天记录
     * @param int $userId
     * @param int $toUserId
     * @param int $isUp
     * @return array
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getChatList(int $userId, int $toUserId, int $upperId, string $appId = '')
    {
        //越权修复(#33/#87):原按 to_user_id 单键查,返回该客户与全部客服的完整会话,任一客服
        //传任意 to_user_id 即可越权读取。按 chat_service_record 的会话归属(appid+user_id+
        //to_user_id 行是否存在,与该客服自己的客户列表 recordList() 同一张表同一语义)校验后,
        //再用 chat 键(仅这两方)约束只返回本客服与该客户之间的对话,不再夹带其他客服的历史。
        //已知限制(cc-review 复审发现,拆至 #97,不在本票修):chat_service_record 除 setTransfer
        //(#87 内已修复,见本文件 setTransfer)外,WS 消息热路径 BaseHandler::chat() 也能创建它
        //且不做归属校验——真正的权威指派来源是 chat_service_auxiliary,#97 留给后续票统一收口
        /** @var ChatServiceRecordServices $recordService */
        $recordService = app()->make(ChatServiceRecordServices::class);
        if (!$recordService->get(['appid' => $appId, 'user_id' => $userId, 'to_user_id' => $toUserId])) {
            throw new ValidateException('无权查看该会话');
        }
        /** @var ChatServiceDialogueRecordServices $service */
        $service = app()->make(ChatServiceDialogueRecordServices::class);
        [$page, $limit] = $this->getPageValue();
        AutoBadge::dispatch([$userId, $toUserId, $appId]);
        return array_reverse($service->tidyChat($service->getServiceChatList(['appid' => $appId, 'chat' => [$userId, $toUserId]], $limit, $upperId)));
    }

    /**
     * 转移客服
     * @param string $appid
     * @param int $kfuUserId
     * @param int $userId
     * @param int $kefuToUserId
     * @return bool
     */
    public function setTransfer(string $appid, int $kfuUserId, int $userId, int $kefuToUserId)
    {
        //自转接判断修复(#87 cc-review 二轮复审):原比较 $userId(客户)===$kefuToUserId(目标
        //客服),两者本就是不同的 id 空间,几乎恒为 false、形同虚设。真正的"转给自己"是当前
        //客服 $kfuUserId 与目标客服 $kefuToUserId 相同——原写法漏放行时,saveRecord 会重建当前
        //本就持有的那一行,随后紧接的 delete(['user_id'=>kfuUserId,...]) 又把它删掉,净效果是
        //转接"成功"但当前持有人自己的会话归属行被删除,#33/#42 的授权依据随之丢失
        if ($kfuUserId === $kefuToUserId) {
            throw new ValidateException('不能转接给自己');
        }
        //越权修复(#87 cc-review 复审):转接原不校验目标客户/目标客服是否属于本租户、也不要求
        //调用者当前确实持有该客户的分配关系——任一客服可把任意 chat_user.id(甚至跨租户)的
        //"客户"转接给任意 chat_user.id 的"客服",凭空捏造出 chat_service_record 归属行;而
        //#33(getChatList)/#42(savelog)的越权修复恰好把这张表的存在性当作授权依据,不在这里
        //堵住会被绕过。补齐:目标客户须是本租户真实客户(appid+非客服账号)
        /** @var ChatUserServices $userChatServices */
        $userChatServices = app()->make(ChatUserServices::class);
        if (!$userChatServices->getScopedUser($userId, $appid)) {
            throw new ValidateException('用户不存在');
        }
        //目标客服校验须查 chat_service(客服账号权威表),不能查 chat_user.is_kefu——admin 后台
        //新建客服(app/controller/admin/chat/Service.php::save)在"手机号无既有客户行可复用"
        //分支新插入 chat_user 行时未置 is_kefu=1(该列默认 0),这张表在本仓库并非始终可信。
        //status=1 对齐 transfer_list 展示口径(#87 cc-review 二轮复审),不允许转给已禁用账号
        if (!$this->dao->get(['user_id' => $kefuToUserId, 'appid' => $appid, 'status' => 1])) {
            throw new ValidateException('目标客服不存在');
        }
        // ponytail: 上面两条身份校验在事务外、锁定当前归属行之前(#87 cc-review 三轮复审指出的
        // 残余窗口)——校验通过后、事务内 getLocked() 之前的极窄窗口内,若目标客户恰好被并发
        // 提升为客服、或目标客服恰好被并发禁用,事务仍会基于校验时的旧状态继续。与 #84 status()
        // 已记录的 admin/chat/Service::save 残余窗口同源同量级,根治需要同一套跨 controller 的
        // 锁序设计,留待后续票一并处理,不在本次转接归属修复范围内重复解决
        /** @var ChatServiceDialogueRecordServices $service */
        $service = app()->make(ChatServiceDialogueRecordServices::class);
        /** @var ChatServiceAuxiliaryServices $transfeerService */
        $transfeerService = app()->make(ChatServiceAuxiliaryServices::class);
        $where = ['chat' => [$kfuUserId, $userId]];
        $messageData = $service->getMessageOne($where);
        $messageData = $messageData ? $messageData->toArray() : [];
        $record = $this->transaction(function () use ($transfeerService, $where, $messageData, $appid, $service, $kfuUserId, $userId, $kefuToUserId) {
            /** @var ChatServiceRecordServices $serviceRecord */
            $serviceRecord = app()->make(ChatServiceRecordServices::class);
            //归属前置校验(#87 cc-review 复审)+ 当前读锁定(二轮复审):调用者必须当前确实持有
            //该客户的分配关系(chat_service_record 行存在)才能转接,这是 #33/#42 越权修复所
            //依赖的授权来源,此处不守住就等于形同虚设;改用 getLocked()(FOR UPDATE)而非普通
            //get(),防止两个并发转接请求都读到同一行旧归属、各自转给不同目标客服,导致两名
            //客服同时通过 #33/#42 的授权检查(该表既有 getLocked() 方法,同 #82/#83 既有模式)
            $info = $serviceRecord->getLocked(['user_id' => $kfuUserId, 'to_user_id' => $userId, 'appid' => $appid]);
            if (!$info) {
                throw new ValidateException('您与该用户没有会话,无法转接');
            }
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
            //旧归属清除失败须整体失败(#87 cc-review 二轮复审):原 `!$record && !$res` 只在两者
            //都失败时才报错,$record 成功但主方向删除失败会被静默放过——旧归属残留意味着原
            //客服仍能通过 #33/#42 的检查。只要求 getLocked() 已锁定、确认存在的这一行(主方向,
            //kfuUserId→userId)删除必须成功;镜像方向((userId,kfuUserId))是否存在本就取决于
            //双方是否互相发过消息(saveRecord 对镜像方向只 update 不 insert),对方从未回过消息
            //时镜像行本就不存在,删除 0 行是正常情况,不能作为整体失败的判据
            $deletedPrimary = $serviceRecord->delete(['user_id' => $kfuUserId, 'to_user_id' => $userId, 'appid' => $appid]);
            $serviceRecord->delete(['user_id' => $userId, 'to_user_id' => $kfuUserId, 'appid' => $appid]);
            $transfeerService->saveAuxliary([
                'binding_id' => $userId,
                'relation_id' => $kefuToUserId,
                'appid' => $appid
            ]);
            if (!$record || !$deletedPrimary) {
                throw new ValidateException('转接客服失败');
            }
            return $record;
        });
        try {
            $keufInfo = $this->dao->get(['user_id' => $kfuUserId], ['avatar', 'nickname']);
            if ($keufInfo) {
                $keufInfo = $keufInfo->toArray();
            } else {
                $keufInfo = (object)[];
            }

            /** @var ChatUserServices $services */
            $services = app()->make(ChatUserServices::class);
            $version = $services->value(['id' => $userId], 'version');
            if ($version) {
                $record['nickname'] = '[' . $version . ']' . $record['nickname'];
            }

            //给转接的客服发送消息通知
            SwooleTaskService::kefu()->type('transfer')->to($kefuToUserId)->data(['recored' => $record, 'kefuInfo' => $keufInfo])->push();
            //告知用户对接此用户聊天
            $keufToInfo = $this->dao->get(['user_id' => $kefuToUserId], ['avatar', 'nickname']);
            SwooleTaskService::user()->type('to_transfer')->to($userId)->data(['toUid' => $kefuToUserId, 'avatar' => $keufToInfo['avatar'] ?? '', 'nickname' => $keufToInfo['nickname'] ?? ''])->push();
        } catch (\Exception $e) {
        }
        return true;
    }
}
