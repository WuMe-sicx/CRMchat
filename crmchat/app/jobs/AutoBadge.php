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

namespace app\jobs;


use app\services\chat\ChatServiceDialogueRecordServices;
use app\services\chat\ChatServiceRecordServices;
use app\services\chat\ChatServiceServices;
use crmeb\basic\BaseJobs;
use crmeb\services\uniPush\PushMessage;
use crmeb\traits\QueueTrait;

/**
 * Class AutoBadge
 * @package app\jobs
 */
class AutoBadge extends BaseJobs
{

    use QueueTrait;

    /**
     * @param $userId
     * @param $appId
     * @return bool
     * @throws \Exception
     */
    public function doJob($userId, $toUserId, $appId)
    {
        /** @var ChatServiceRecordServices $logServices */
        $logServices = app()->make(ChatServiceRecordServices::class);
        if ($toUserId) {
            //mobile getChatList 打开会话即视为已读(#51 复审):原先这两行写在 client_id 早退
            //之后,没配 client_id(未装 app / 未授权推送)的多数客服永远走不到这里,已读状态
            //跟着推送能力被误绑——已读是否生效不该取决于能不能推送,提前到早退判断之前。
            //where 补 appid(#51 二次复审):与 markRead 加固口径一致,防止跨租户改写同数值对行
            $logServices->update(['appid' => $appId, 'to_user_id' => $userId, 'user_id' => $toUserId], ['type' => 1]);
            $logServices->markRead($appId, $userId, $toUserId);
        }
        /** @var ChatServiceServices $userService */
        $userService = app()->make(ChatServiceServices::class);
        $clientId = $userService->value(['user_id' => $userId, 'appid' => $appId], 'client_id');
        if (!$clientId) {
            return true;
        }
        //未读汇总数在标记已读之后重新读取(#51 复审):标记已读前读会把本次刚清零的这条也算
        //进去,推给客户端的角标数偏大一条
        $allUnMessagesCount = $logServices->sum([
            'appid' => $appId,
            'user_id' => $userId,
        ], 'mssage_num');
        /** @var PushMessage $pushMessage */
        $pushMessage = app()->make(PushMessage::class);
        $pushMessage->userBadge([$clientId], $allUnMessagesCount == 0 ? '0' : '-' . $allUnMessagesCount);
        return true;
    }
}
