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

namespace app\services\chat;


use app\dao\chat\ChatServiceRecordDao;
use Carbon\Carbon;
use crmeb\basic\BaseServices;
use crmeb\utils\Str;
use think\App;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;
use think\Model;

/**
 * Class ChatServiceRecordServices
 * @package app\services\chat
 * @method array|Model|null getLatelyMsgUid(array $where, string $key) 查询最近和用户聊天的uid用户
 */
class ChatServiceRecordServices extends BaseServices
{

    /**
     * ChatServiceRecordServices constructor.
     * @param ChatServiceRecordDao $dao
     */
    public function __construct(ChatServiceRecordDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * 获取某个客服的客户列表
     * @param string $appid
     * @param int $userId
     * @param string $nickname
     * @return array
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getUserList(string $appid, int $userId, string $nickname, string $labelId)
    {
        $labelId = explode(',', $labelId);
        $labelId = array_filter($labelId);
        $list    = $this->dao->getServiceList(['appid' => $appid, 'label_id' => $labelId, 'user_id' => $userId, 'title' => $nickname, 'is_tourist' => 0], 0, 0, ['user']);
        foreach ($list as &$item) {
            if (isset($item['user']['remark_nickname']) && $item['user']['remark_nickname']) {
                $item['nickname'] = $item['user']['remark_nickname'];
            }
        }
        return $list;
    }

    /**
     * 获取客服用户聊天列表
     * @param string $appid
     * @param int $userId
     * @param string $nickname
     * @param int $isTourist
     * @return array
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getServiceList(string $appid, int $userId, string $nickname, $isTourist = '')
    {
        [$page, $limit] = $this->getPageValue();
        $list = $this->dao->getServiceList(['appid' => $appid, 'user_id' => $userId, 'title' => $nickname, 'is_tourist' => $isTourist], $page, $limit, ['user']);
        foreach ($list as &$item) {
            if ($item['message_type'] == 1) {
                $item['message'] = $this->getMessage($item['message']);
            }
            $item['_update_time'] = date('Y-m-d H:i', $item['update_time']);
            if (isset($item['user']['remark_nickname']) && $item['user']['remark_nickname']) {
                $item['nickname'] = $item['user']['remark_nickname'];
            }
            if (isset($item['user']['version']) && $item['user']['version']) {
                $item['nickname'] = '[' . $item['user']['version'] . ']' . $item['nickname'];
            }
        }
        return $list;
    }

    /**
     * 聊天消息格式化
     * @param string $str
     * @return string
     */
    protected function getMessage(string $str)
    {
        $str = preg_replace('/\[em-[a-z_]+\]/', '[表情]', $str, -1);
        $str = Str::truncateUtf8String($str, 15, '');
        foreach (['[', '[表', '[表情'] as $item) {
            if (($num = mb_strrpos($str, $item)) !== false) {
                $str = mb_substr($str, 0, $num);
                break;
            }
        }
        return $str;
    }

    /**
     * 更新客服用户信息
     * @param int $uid
     * @param array $data
     * @return mixed
     */
    public function updateRecord(array $where, array $data)
    {
        return $this->dao->update($where, $data);
    }

    /**
     * 统一"标记已读"入口(#51):清本方向未读计数(mssage_num)+ 回执消息已读状态(dialogue.type),
     * 两写包同一事务——原先 to_chat/UserHandler::user/AutoBadge 三处各自手写、语义已漂移
     * (AutoBadge 长期漏了这两项,mobile 端未读因此卡住/多计)
     * @param string $appid 复审补:两条 WHERE 缺 appid,user_id/to_user_id 是 chat_user.id,
     *   不同 appid 下可能撞到同一对数值,与 saveRecord 镜像写的既有加固口径一致(#82)
     * @param int $userId 当前会话方(未读数被清零的一方)
     * @param int $toUserId 对话对象
     */
    public function markRead(string $appid, int $userId, int $toUserId)
    {
        $this->transaction(function () use ($appid, $userId, $toUserId) {
            //锁顺序对齐消息热路径(#51 复审):BaseHandler::chat 先写 dialogue(INSERT)再写
            //record(saveRecord);这里颠倒过来会与高并发消息写形成相反的加锁顺序,构成死锁——
            //先 dialogue 后 record,与主路径一致
            /** @var ChatServiceDialogueRecordServices $logServices */
            $logServices = app()->make(ChatServiceDialogueRecordServices::class);
            $logServices->update(['appid' => $appid, 'user_id' => $toUserId, 'to_user_id' => $userId], ['type' => 1]);
            $this->dao->update(['appid' => $appid, 'user_id' => $userId, 'to_user_id' => $toUserId], ['mssage_num' => 0]);
        });
    }

    /**
     * @param App $app
     * @return $this
     */
    public function setApp(App $app)
    {
        $this->dao->setApp($app);
        return $this;
    }

    /**
     * 写入聊天相关人数据
     * @param int $uid
     * @param int $toUid
     * @param string $message
     * @param int $type
     * @param int $messageType
     * @param int $num
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function saveRecord(string $appid, int $userId, int $toUserid, string $message, int $type, int $messageType, int $num, int $isTourist = 0, string $nickname = '', string $avatar = '', int $online = 0)
    {
        if ($message) {
            switch ((int)$messageType) {
                case ChatServiceDialogueRecordServices::MSN_TYPE_EMOT:
                    $message = '[表情]';
                    break;
                case ChatServiceDialogueRecordServices::MSN_TYPE_IME:
                    $message = '[图片]';
                    break;
                case ChatServiceDialogueRecordServices::MSN_TYPE_VOICE:
                    $message = '[音频]';
                    break;
                case ChatServiceDialogueRecordServices::MSN_TYPE_ORDER:
                case ChatServiceDialogueRecordServices::MSN_TYPE_GOODS:
                    $message = '[图文]' . ($message['other']['store_name'] ?? '');
                    break;
            }
        }
        $info = $this->dao->get(['appid' => $appid, 'user_id' => $toUserid, 'to_user_id' => $userId]);
        if ($info) {
            $info->type = $type;
            if ($message !== '') $info->message = $message;
            $info->message_type = $messageType;
            $info->update_time  = time();
            $info->mssage_num   = $num;
            $info->online       = $online;
            if ($avatar) $info->avatar = $avatar;
            if ($nickname) $info->nickname = $nickname;
            $info->save();
            //appid 必须入 WHERE(#82 复审第六轮):唯一键是 (appid,user_id,to_user_id) 三列,
            //user_id/to_user_id 是 chat_user.id,不同 appid 下的客户可能撞到同一对数值,
            //缺 appid 会跨租户改写到别的应用同数值对的那一行
            $this->dao->update(['appid' => $appid, 'user_id' => $userId, 'to_user_id' => $toUserid], ['update_time' => time(), 'message' => $message, 'message_type' => $messageType]);
        } else {
            //首条消息并发撞唯一键 UNIQUE(appid,user_id,to_user_id)(#45/#82):原先"INSERT 失败 catch
            //DuplicateException 再 UPDATE"的写法,在 setTransfer()/authTransfer() 这类外层已有事务的
            //调用方下,失败的 INSERT 会让本事务对冲突行持有共享锁,随后的 UPDATE/当前读需要把共享锁
            //升级为排他锁——3 个以上并发方同时撞键、都持共享锁等对方释放时会互相死锁(SQLSTATE
            //40001,已实测复现)。改用单条 INSERT...ON DUPLICATE KEY UPDATE(dao 层 upsert()):
            //从一开始就直接申请排他锁,不存在"先共享后升级"这一步,天然不会引发这类死锁
            $where = ['appid' => $appid, 'user_id' => $toUserid, 'to_user_id' => $userId];
            $insertData = array_merge($where, [
                'type'         => $type,
                'online'       => $online,
                'message'      => $message,
                'avatar'       => $avatar,
                'nickname'     => $nickname,
                'message_type' => $messageType,
                'mssage_num'   => $num,
                'add_time'     => time(),
                'update_time'  => time(),
                'is_tourist'   => $isTourist,
            ]);
            $updateCols = ['type' => $type, 'message_type' => $messageType, 'update_time' => time(), 'mssage_num' => $num, 'online' => $online];
            if ($message !== '') $updateCols['message'] = $message;
            if ($avatar) $updateCols['avatar'] = $avatar;
            if ($nickname) $updateCols['nickname'] = $nickname;
            $this->dao->upsert($insertData, $updateCols);
            //upsert 后本事务必然已对该行完成一次写入(insert 或 update 分支由 MySQL 内部原子决定,
            //不需要、也无法感知走了哪条),回读改用 getLocked()(FOR UPDATE 当前读)与其它撞键路径
            //保持一致的可见性保证,不依赖普通 SELECT 是否命中本事务早先建立的 REPEATABLE READ 快照
            $info = $this->dao->getLocked($where);
            if (!$info) {
                throw new \RuntimeException('saveRecord upsert 后回读失败: ' . json_encode($where));
            }
            //镜像更新反向记录:与上方"已存在"分支保持一致,消息应双向刷新最近状态(is_tourist
            //之类结构性字段仍以各自方向自身的写入为准,不跟随镜像);appid 必须入 WHERE,理由同上
            $this->dao->update(['appid' => $appid, 'user_id' => $userId, 'to_user_id' => $toUserid], ['update_time' => time(), 'message' => $message, 'message_type' => $messageType]);
        }

        $info->append(['user']);

        $data = $info->toArray();
        if (isset($data['user']['version']) && $data['user']['version']) {
            $data['nickname'] = '[' . $data['user']['version'] . ']' . $data['nickname'];
        }
        return $data;
    }

    /**
     * 统计客户人数
     * @param int $id
     * @return array
     */
    public function getKefuSum(int $id = 0)
    {
        $all          = $this->dao->count(['user_id' => $id]);
        $toDayKefu    = $this->dao->count(['time' => 'today', 'user_id' => $id, 'is_tourist' => 1]);
        $month        = $this->dao->count(['time' => 'month', 'user_id' => $id]);
        $toDayTourist = $this->dao->count(['time' => 'today', 'user_id' => $id, 'is_tourist' => 0]);
        return compact('all', 'toDayKefu', 'month', 'toDayTourist');
    }

    /**
     * 获取统计数据
     * @param int $id
     * @param int $year
     * @param int $month
     * @return array
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getKefuStatistics(int $id, int $year, int $month)
    {
        $date      = Carbon::create($year, $month);
        $startTime = strtotime($date->startOfMonth()->toDateTimeString());
        $endTime   = strtotime($date->lastOfMonth()->toDateTimeString()) + 86399;

        return [
            'list'    => $this->dao->kefuStatistics([
                'user_id'    => $id,
                'is_tourist' => 0,
                'startTime'  => $startTime,
                'endTime'    => $endTime,
            ]),
            'tourist' => $this->dao->kefuStatistics([
                'user_id'    => $id,
                'is_tourist' => 1,
                'startTime'  => $startTime,
                'endTime'    => $endTime,
            ])
        ];
    }
}
