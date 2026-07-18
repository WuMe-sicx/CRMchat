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


use app\dao\chat\ChatServiceAuxiliaryDao;
use crmeb\basic\BaseServices;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;

/**
 * 辅助
 * Class ChatServiceAuxiliaryServices
 * @package app\services\chat
 */
class ChatServiceAuxiliaryServices extends BaseServices
{

    /**
     * ChatServiceAuxiliaryServices constructor.
     * @param ChatServiceAuxiliaryDao $dao
     */
    public function __construct(ChatServiceAuxiliaryDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * 保存转接信息
     * @param array $data
     * @return bool|mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function saveAuxliary(array $data)
    {
        //按唯一键 (appid,binding_id,type) 定位:二次转接(换目标客服)更新 relation_id,
        //而非插新行撞 UNIQUE(#81);原查找含 relation_id 导致换客服必走 INSERT 且读侧恒取最早行
        $where = ['type' => 0, 'appid' => $data['appid'], 'binding_id' => $data['binding_id']];
        $auxliaryInfo = $this->dao->get($where);
        if (!$auxliaryInfo) {
            try {
                return $this->dao->save([
                    'type' => 0,
                    'appid' => $data['appid'],
                    'binding_id' => $data['binding_id'],
                    'relation_id' => $data['relation_id'],
                    'update_time' => time(),
                    'add_time' => time(),
                ]);
            } catch (\Throwable $e) {
                //并发首次转接撞唯一键:直接按唯一键 UPDATE(当前读,可见已提交的获胜行;
                //REPEATABLE READ 下普通 SELECT 回读会用事务旧快照看不到),后写者胜。
                //同值更新 affected=0 属 MySQL 正常语义,撞键已证明行存在,不据 affected 判失败
                if (!str_contains($e->getMessage(), 'Duplicate entry') && !str_contains($e->getMessage(), '23000')) {
                    throw $e;
                }
                $this->dao->update($where, ['relation_id' => $data['relation_id'], 'update_time' => time()]);
                return true;
            }
        }
        $auxliaryInfo->relation_id = $data['relation_id'];
        $auxliaryInfo->update_time = time();
        return $auxliaryInfo->save();
    }

    /**
     * 首次随机分配落地(#45/#82):仅在无绑定时写入,已存在绑定一律不覆盖——与 saveAuxliary()
     * 的"后写覆盖"语义相反,人工/自动转接必须继续走 saveAuxliary();本方法只用于"落地一个尚不
     * 存在的默认分配"。返回实际生效的 relation_id:两个并发首次分配各自算出不同候选客服时,
     * 只有一个会真正写入,调用方必须改用返回值而非自己算出的候选,否则两个并发请求的响应会
     * 与实际持久化的绑定不一致
     * @param array $data appid/binding_id/relation_id
     * @return int
     */
    public function bindIfAbsent(array $data): int
    {
        $where = ['type' => 0, 'appid' => $data['appid'], 'binding_id' => $data['binding_id']];
        try {
            $this->dao->save([
                'type' => 0,
                'appid' => $data['appid'],
                'binding_id' => $data['binding_id'],
                'relation_id' => $data['relation_id'],
                'update_time' => time(),
                'add_time' => time(),
            ]);
            return (int)$data['relation_id'];
        } catch (\think\db\exception\DuplicateException $e) {
            //已存在绑定(另一并发首次分配的胜者,或既有转接):不覆盖,getLocked()(FOR UPDATE 当前读)
            //回真正生效的 relation_id——不依赖"UPDATE 是否真的产生了新版本"这一前提,普通 SELECT
            //在本事务已建立 REPEATABLE READ 快照时可能仍看不到并发方刚提交的行(同 saveRecord
            //撞键处理,#82)
            $row = $this->dao->getLocked($where);
            if (!$row) {
                throw $e;
            }
            return (int)$row->relation_id;
        }
    }

    /**
     * 故障转移改派(#45/#82):仅当当前 relation_id 仍等于调用方观察到的旧值(离线目标)时才覆盖——
     * CAS 语义。两个并发重连都读到同一个离线绑定、各自随机出不同在线候选时,只有先落地的一个能
     * 改写成功;也避免踩掉改派过程中恰好发生的人工转接(人工转接会把 relation_id 改成别的值,
     * CAS 条件不再满足,直接放弃改写、采纳当前真实值,而不是盲目覆盖)。返回实际生效的 relation_id
     * @param array $data appid/binding_id/relation_id(改派目标)/old_relation_id(观察到的旧绑定)
     * @return int
     */
    public function reassignIfUnchanged(array $data): int
    {
        $where = ['type' => 0, 'appid' => $data['appid'], 'binding_id' => $data['binding_id']];
        $affected = $this->dao->updateGetAffected(
            array_merge($where, ['relation_id' => $data['old_relation_id']]),
            ['relation_id' => $data['relation_id'], 'update_time' => time()]
        );
        if ($affected > 0) {
            return (int)$data['relation_id'];
        }
        //CAS 未命中:期间已被另一并发故障转移的胜者或人工转接改写。getLocked()(FOR UPDATE 当前读)
        //回真正生效的 relation_id,不覆盖——同 bindIfAbsent,不依赖"UPDATE 是否真的产生了新版本"
        $row = $this->dao->getLocked($where);
        return $row ? (int)$row->relation_id : (int)$data['relation_id'];
    }
}
