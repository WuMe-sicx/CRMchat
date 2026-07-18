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

namespace app\controller\kefu;


use app\Request;
use app\services\chat\ChatAutoReplyServices;
use app\services\chat\ChatServiceSpeechcraftServices;
use app\services\kefu\KefuServices;
use app\services\message\service\StoreServiceServices;
use app\services\other\CategoryServices;
use app\validate\kefu\SpeechcraftValidate;
use crmeb\services\CacheService;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;

/**
 * Class Service
 * @package app\controller\kefu
 */
class Service extends AuthController
{

    /**
     * Service constructor.
     * @param KefuServices $services
     */
    public function __construct(KefuServices $services)
    {
        parent::__construct();
        $this->services = $services;
    }

    /**
     * 转接客服列表
     * @param Request $request
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getServiceList(Request $request, $userId = 0)
    {
        $where = $request->getMore([
            ['nickname', ''],
        ]);
        //越权修复(#87 cc-review 二轮复审):原 $where 从未带 appid,任一客服可枚举查看全平台
        //(跨租户)在线客服列表,含 account/phone 等敏感字段;ChatService 模型已有 searchAppidAttr
        //(#82),只是这条调用点从未把 appid 放进查询条件
        $where['appid'] = $this->kefuInfo['appid'];
        return $this->success($this->services->getServiceList($where, [$this->kefuInfo['user_id'], $userId]));
    }

    /**
     * 话术列表
     * @param Request $request
     * @param ChatServiceSpeechcraftServices $services
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getSpeechcraftList(Request $request, ChatServiceSpeechcraftServices $services)
    {
        $where = $request->getMore([
            ['title', ''],
            ['cate_id', ''],
            ['type', 0]
        ]);
        if ($where['type']) {
            $where['kefu_id'] = $this->kefuId;
        } else {
            $where['kefu_id'] = 0;
        }
        $data = $services->getSpeechcraftList($where);
        return $this->success($data['list']);
    }

    /**
     * 添加分类
     * @param Request $request
     * @param CategoryServices $services
     * @return mixed
     */
    public function saveCate(Request $request, CategoryServices $services)
    {
        $data = $request->postMore([
            ['name', ''],
            [['sort', 'd'], 0],
        ]);

        if (!$data['name']) {
            return $this->fail('分类名称不能为空');
        }
        $data['add_time'] = time();
        $data['owner_id'] = $this->kefuId;
        $data['type'] = 1;

        $services->save($data);
        return $this->success('添加成功');
    }

    /**
     * 修改分类
     * @param Request $request
     * @param CategoryServices $services
     * @param $id
     * @return mixed
     */
    public function editCate(Request $request, CategoryServices $services, $id)
    {
        $data = $request->postMore([
            ['name', ''],
            [['sort', 'd'], 0],
        ]);

        if (!$data['name']) {
            return $this->fail('分类不能为空');
        }
        if (mb_strlen($data['name']) > 10) {
            return $this->fail('分类字数长度不能超过10个字');
        }

        //越权修复(#34/#87):原按主键直查,任一登录客服可跨客服改写他人分类;对齐 getCateList/
        //saveCate 已有的 owner_id 作用域
        $cateInfo = $services->get(['id' => $id, 'owner_id' => $this->kefuId]);
        if (!$cateInfo) {
            return $this->fail('分类没有查到无法删除');
        }
        $cateInfo->name = $data['name'];
        $cateInfo->sort = $data['sort'];

        if ($cateInfo->save()) {
            return $this->success('分类修改成功');
        } else {
            return $this->fail('分类没有查到无法删除');
        }
    }

    /**
     * 删除分类
     * @param CategoryServices $services
     * @param $id
     * @return mixed
     */
    public function deleteCate(CategoryServices $services, ChatServiceSpeechcraftServices $speechcraftServices, $id)
    {
        //越权修复(#34/#87):同 editCate,补 owner_id 作用域
        $cateInfo = $services->get(['id' => $id, 'owner_id' => $this->kefuId]);
        if (!$cateInfo) {
            return $this->fail('分类不存在');
        }
        if ($speechcraftServices->count(['cate_id' => $id])) {
            return $this->fail('请先删除分类下的话术');
        }
        if ($cateInfo->delete()) {
            return $this->success('删除成功');
        } else {
            return $this->fail('删除失败');
        }
    }

    /**
     * 获取当前客服分类
     * @param CategoryServices $services
     * @param $type
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getCateList(CategoryServices $services, $type)
    {
        return $this->success($services->getCateList(['owner_id' => $type ? $this->kefuId : 0, 'type' => 1], ['id', 'name', 'sort']));
    }

    /**
     * 添加话术
     * @param Request $request
     * @param ChatServiceSpeechcraftServices $services
     * @param CategoryServices $categoryServices
     * @return mixed
     */
    public function saveSpeechcraft(Request $request, ChatServiceSpeechcraftServices $services, CategoryServices $categoryServices)
    {
        $data = $request->postMore([
            ['title', ''],
            ['cate_id', 0],
            ['message', ''],
            ['sort', 0]
        ]);

        validate(SpeechcraftValidate::class)->check($data);

        if (!$categoryServices->count(['owner_id' => $this->kefuId, 'type' => 1, 'id' => $data['cate_id']])) {
            return $this->fail('您选择的分类不存在');
        }
        if ($services->count(['message' => $data['message']])) {
            return $this->fail('添加的内容重复');
        }
        $data['add_time'] = time();
        $data['kefu_id'] = $this->kefuId;

        $res = $services->save($data);
        if ($res) {
            return $this->success('添加话术成功', $res->toArray());
        } else {
            return $this->fail('添加话术失败');
        }
    }

    /**
     * 修改话术
     * @param Request $request
     * @param ChatServiceSpeechcraftServices $services
     * @param CategoryServices $categoryServices
     * @param $id
     * @return mixed
     */
    public function editSpeechcraft(Request $request, ChatServiceSpeechcraftServices $services, CategoryServices $categoryServices, $id)
    {
        $data = $request->postMore([
            ['title', ''],
            ['cate_id', 0],
            ['message', ''],
        ]);

        if (!$data['message']) {
            return $this->fail('话术标题内容不能为空');
        }
        if (!$categoryServices->count(['owner_id' => $this->kefuId, 'type' => 1, 'id' => $data['cate_id']])) {
            return $this->fail('您选择的分类不存在');
        }
        $speechcraft = $services->get($id);
        if (!$speechcraft) {
            return $this->fail('话术没有被查到');
        }
        if (!$speechcraft->kefu_id) {
            return $this->fail('公共话术不能修改');
        }
        //越权修复(#34/#87):原只挡"公共话术",未校验 kefu_id 是否为调用者本人,任一客服可
        //跨客服改写他人私有话术
        if ($speechcraft->kefu_id != $this->kefuId) {
            return $this->fail('无权修改该话术');
        }
        $speechcraft->title = $data['title'];
        if ($data['cate_id']) {
            $speechcraft->cate_id = $data['cate_id'];
        }
        $speechcraft->message = $data['message'];

        if ($speechcraft->save()) {
            return $this->success('修改成功');
        } else {
            return $this->fail('修改失败');
        }
    }

    /**
     * 删除话术
     * @param ChatServiceSpeechcraftServices $services
     * @param $id
     * @return mixed
     */
    public function deleteSpeechcraft(ChatServiceSpeechcraftServices $services, $id)
    {
        $speechcraft = $services->get($id);
        if (!$speechcraft) {
            return $this->fail('话术没有被查到');
        }
        //越权修复(#34/#87):原完全无归属校验,任一客服可删除他人私有话术(甚至公共话术);
        //对齐 editSpeechcraft 的口径,非本人私有话术一律拒绝
        if ($speechcraft->kefu_id != $this->kefuId) {
            return $this->fail('无权删除该话术');
        }
        if ($speechcraft->delete()) {
            return $this->success('删除成功');
        } else {
            return $this->fail('删除失败');
        }
    }

    /**
     * 聊天记录
     * @param Request $request
     * @return mixed
     */
    public function getChatList(Request $request)
    {
        [$userId, $upperId, $is_tourist] = $request->postMore([
            ['user_id', 0],
            ['upperId', 0],
            ['is_tourist', 0],
        ], true);
        if (!$userId) {
            return $this->fail('缺少参数');
        }
        return $this->success($this->services->getChatList($this->kefuInfo['user_id'], $userId, (int)$upperId, $this->kefuInfo['appid']));
    }

    /**
     * 当前客服详细信息
     * @return mixed
     */
    public function getServiceInfo()
    {
        $this->kefuInfo['site_name'] = sys_config('site_name');
        $this->kefuInfo['config_export_open'] = sys_config('config_export_open');
        $this->kefuInfo['user_ids'] = $this->services->getColumn(['appid' => $this->kefuInfo['appid']], 'user_id');
        return $this->success($this->kefuInfo->toArray());
    }

    /**
     * 客服转接
     * @return mixed
     */
    public function transfer()
    {
        [$kefuToUserId, $userId] = $this->request->postMore([
            ['kefuToUserId', 0],
            ['user_id', 0]
        ], true);
        if (!$kefuToUserId || !$userId) {
            return $this->fail('缺少转接人id');
        }
        $this->services->setTransfer($this->kefuInfo['appid'], $this->kefuInfo['user_id'], (int)$userId, (int)$kefuToUserId);
        return $this->success('转接成功');
    }

    /**
     * 确认登录
     * @param Request $request
     * @param string $code
     * @return mixed
     */
    public function setLoginCode(Request $request)
    {
        $code = $request->post('code');
        if (!$code) {
            return app('json')->fail('登录CODE不存在');
        }
        $cacheCode = CacheService::get($code);
        if ($cacheCode === false || $cacheCode === null) {
            return app('json')->fail('二维码已过期请重新扫描');
        }
        $userInfo = $this->services->get(['id' => $request->kefuId()]);
        if (!$userInfo) {
            return app('json')->fail('您不是客服无法登录');
        }
        $userInfo->uniqid = $code;
        $userInfo->save();
        CacheService::set($code, '0', 600);
        return app('json')->success('登录成功');
    }

    /**
     * @param ChatAutoReplyServices $services
     * @return mixed
     */
    public function getAuthReply(ChatAutoReplyServices $services)
    {
        return $this->success($services->getAuthReply($this->kefuInfo['appid'], (int)$this->kefuInfo['user_id']));
    }

    /**
     * 修改和添加
     * @param Request $request
     * @param ChatAutoReplyServices $services
     * @param $id
     * @return mixed
     */
    public function saveAuthReply(Request $request, ChatAutoReplyServices $services, $id)
    {
        $data = $request->postMore([
            ['keyword', ''],
            ['content', ''],
            ['sort', 0]
        ]);
        if (!$data['keyword']) {
            return $this->fail('缺少关键字');
        }
        if (!$data['content']) {
            return $this->fail('缺少回复内容');
        }

        if ($id) {
            //越权修复(#34/#87,cc-review 复审后改为显式拒绝):原按主键直改,任一客服可跨客服/
            //跨租户改写他人自动回复。仅收紧 update 的 WHERE 时,跨客服请求会命中 0 行但控制器
            //仍无条件返回"保存成功"——响应对调用方撒谎(也掩盖了越权尝试),改为先按同一作用域
            //查存在性,不存在就明确拒绝
            if (!$services->get(['id' => $id, 'appid' => $this->kefuInfo['appid'], 'user_id' => $this->kefuInfo['user_id']])) {
                return $this->fail('自动回复不存在');
            }
            $services->update(['id' => $id, 'appid' => $this->kefuInfo['appid'], 'user_id' => $this->kefuInfo['user_id']], $data);
        } else {
            $data['user_id'] = $this->kefuInfo['user_id'];
            $data['appid'] = $this->kefuInfo['appid'];
            $services->save($data);
        }

        return $this->success('保存自动回复成功');
    }

    /**
     * 删除自动回复
     * @param ChatAutoReplyServices $services
     * @param $id
     * @return mixed
     */
    public function deleteAuthReply(ChatAutoReplyServices $services, $id)
    {
        if (!$id) {
            return $this->fail('缺少参数');
        }

        //越权修复(#34/#87):原按主键直删,任一客服可跨客服/跨租户删除他人自动回复
        if ($services->delete(['id' => $id, 'appid' => $this->kefuInfo['appid'], 'user_id' => $this->kefuInfo['user_id']])) {
            return $this->success('删除成功');
        } else {
            return $this->fail('删除失败');
        }

    }

    /**
     * 设置自动回复
     * @param $value
     * @return mixed
     */
    public function setAutoReply($value)
    {
        $this->services->update(['id' => $this->kefuId], ['auto_reply' => $value]);
        return $this->success('设置成功');
    }

    /**
     * 设置是否后台
     * @param $backstage
     * @return mixed
     */
    public function backstage($backstage)
    {
        $this->services->update(['id' => $this->kefuId], ['is_backstage' => $backstage]);
        return $this->success('设置成功');
    }


}
