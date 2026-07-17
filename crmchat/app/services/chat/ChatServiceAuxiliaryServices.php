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
        $auxliaryInfo = $this->dao->get(['type' => 0, 'appid' => $data['appid'], 'binding_id' => $data['binding_id']]);
        if ($auxliaryInfo) {
            $auxliaryInfo->relation_id = $data['relation_id'];
            $auxliaryInfo->update_time = time();
            return $auxliaryInfo->save();
        } else {
            return $this->dao->save([
                'type' => 0,
                'appid' => $data['appid'],
                'binding_id' => $data['binding_id'],
                'relation_id' => $data['relation_id'],
                'update_time' => time(),
                'add_time' => time(),
            ]);
        }
    }
}
