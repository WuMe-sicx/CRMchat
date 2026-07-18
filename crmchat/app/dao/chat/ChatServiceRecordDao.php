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

namespace app\dao\chat;


use app\models\chat\ChatServiceRecord;
use crmeb\basic\BaseDao;
use crmeb\basic\BaseModel;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;
use think\Model;

/**
 * 聊天记录
 * Class ChatServiceRecordDao
 * @package app\dao\chat
 */
class ChatServiceRecordDao extends BaseDao
{

    /**
     * ChatServiceRecordDao constructor.
     */
    public function __construct()
    {

    }

    /**
     * 获取当前模型
     * @return string
     */
    protected function setModel(): string
    {
        return ChatServiceRecord::class;
    }

    /**
     * 删除上周游客记录
     */
    protected function deleteWeekRecord()
    {
        $this->search(['time' => 'last week', 'timeKey' => 'update_time', 'is_tourist' => 1])->delete();
    }

    /**
     *
     * @param array $where
     * @param array $data
     * @return BaseModel
     */
    public function updateOnline(array $where, array $data)
    {
        return $this->getModel()->whereNotIn('to_user_id', $where['notUid'])->update($data);
    }

    /**
     * 获取客服聊天用户列表
     * @param array $where
     * @param int $page
     * @param int $limit
     * @param array $with
     * @return array
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getServiceList(array $where, int $page, int $limit, array $with = [])
    {
        $labelId = isset($where['label_id']) ? $where['label_id'] : [];
        unset($where['label_id']);
        return $this->search($where)->when($page && $limit, function ($query) use ($page, $limit) {
            $query->page($page, $limit);
        })->when(count($with), function ($query) use ($with) {
            $query->with($with);
        })->when($labelId, function ($query) use ($labelId) {
            $query->whereIn('user_id', function ($query) use ($labelId) {
                $query->name('chat_user_label_assist')->whereIn('label_id', $labelId)->field(['user_id']);
            });
        })->whereNull('delete_time')->order('update_time desc')->select()->toArray();
    }

    /**
     * 按条件取一条数据的当前读(FOR UPDATE,#82):撞唯一键后需要回读并发方刚提交的行,普通 SELECT
     * 在本事务已建立 REPEATABLE READ 快照的情况下可能仍看不到——当前读绕开快照,直接读最新
     * 已提交版本
     * @param array $where
     * @return array|Model|null
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getLocked(array $where)
    {
        return $this->getModel()::where($where)->lock(true)->find();
    }

    /**
     * 原子 upsert(#82 复审第五轮):撞唯一键(appid,user_id,to_user_id)后"catch 再 UPDATE/当前读"这条
     * 路径,本事务因失败 INSERT 已对冲突行持有共享锁,再申请排他锁属于锁升级——3 个以上并发方同时
     * 撞键时,多个持共享锁的事务互相等待对方释放才能升级,已实测复现死锁(SQLSTATE 40001)。单条
     * INSERT...ON DUPLICATE KEY UPDATE 从一开始就直接申请排他锁,不存在"先共享后升级"这一步,
     * 天然不会引发这类锁升级死锁。用查询构造器原生的 duplicate()(think-orm 已支持,不必手拼 SQL/
     * 表名/列名字符串)。$updateCols 只放需要覆盖的列(调用方按业务语义筛过,如"只有非空才覆盖"),
     * 不在其中的列撞键时保持原值不变;insert/update 走了哪条分支由 MySQL 内部原子决定,调用方
     * 不感知、也不需要感知
     * @param array $insertData 全部插入列(含唯一键三列)
     * @param array $updateCols 撞键时要覆盖的列(子集)
     * @return void
     */
    public function upsert(array $insertData, array $updateCols): void
    {
        $this->getModel()::duplicate($updateCols)->insert($insertData);
    }

    /**
     * 查询最近和用户聊天的uid用户
     * @param array $where
     * @param string $key
     * @return array|Model|null
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getLatelyMsgUid(array $where, string $key)
    {
        return $this->search($where)->order('update_time DESC')->value($key);
    }

    /**
     * @param array $where
     * @return array
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function kefuStatistics(array $where)
    {
        return $this->search()
            ->when(isset($where['user_id']) && $where['user_id'], function ($query) use ($where) {
                $query->where('user_id', $where['user_id']);
            })->whereBetweenTime('add_time', $where['startTime'], $where['endTime'])
            ->field(["FROM_UNIXTIME(add_time,'%Y-%m') as month", 'count(*) as number'])
            ->group('month')
            ->select()->toArray();
    }
}
