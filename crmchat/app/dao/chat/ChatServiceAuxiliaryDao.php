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


use app\dao\other\AuxiliaryDao;

/**
 * 辅助
 * Class ChatServiceAuxiliaryDao
 * @package app\dao\chat
 */
class ChatServiceAuxiliaryDao extends AuxiliaryDao
{
    /**
     * 搜索
     * @param array $where
     * @return \crmeb\basic\BaseModel|mixed|\think\Model
     */
    protected function search(array $where = [])
    {
        return parent::search($where)->where('type', 0);
    }

    /**
     * 按条件更新并返回受影响行数(#82:CAS 场景需要区分"未命中"与"命中")。BaseDao::update()
     * 走 Model::update() 静态封装拿不到受影响行数,这里直接用查询构造器
     * @param array $where
     * @param array $data
     * @return int
     */
    public function updateGetAffected(array $where, array $data): int
    {
        return $this->getModel()->where($where)->update($data);
    }

    /**
     * 按条件取一条数据的当前读(FOR UPDATE,#82):撞唯一键/CAS 未命中后需要回读并发方刚提交的行,
     * 普通 SELECT 在本事务已建立 REPEATABLE READ 快照的情况下可能仍看不到——当前读绕开快照,
     * 直接读最新已提交版本
     * @param array $where
     * @return \crmeb\basic\BaseModel|mixed|\think\Model
     */
    public function getLocked(array $where)
    {
        return $this->getModel()::where($where)->lock(true)->find();
    }
}
