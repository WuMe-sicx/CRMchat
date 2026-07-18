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


use app\jobs\AutoBadge;
use app\Request;
use app\services\chat\ChatComplainServices;
use app\services\chat\ChatServiceAuxiliaryServices;
use app\services\chat\ChatServiceDialogueRecordServices;
use app\services\chat\ChatServiceFeedbackServices;
use app\services\chat\ChatServiceRecordServices;
use app\services\chat\ChatServiceServices;
use app\services\chat\ChatUserServices;
use app\services\chat\user\ChatUserGroupServices;
use app\services\chat\user\ChatUserLabelAssistServices;
use app\services\chat\user\ChatUserLabelCateServices;
use app\services\chat\user\ChatUserLabelServices;
use app\services\other\CacheServices;
use app\services\other\CategoryServices;
use app\services\system\attachment\SystemAttachmentServices;
use app\validate\chat\ChatServiceFeedbackValidate;
use app\validate\chat\ChatServiceValidate;
use crmeb\exceptions\AdminException;
use crmeb\services\CacheService;
use crmeb\services\UploadService;
use crmeb\utils\Character;
use Psr\SimpleCache\InvalidArgumentException;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;
use think\facade\Config;

/**
 * Class User
 * @package app\controller\kefu
 */
class User extends AuthController
{

    /**
     * User constructor.
     * @param ChatServiceRecordServices $services
     */
    public function __construct(ChatServiceRecordServices $services)
    {
        parent::__construct();
        $this->services = $services;
    }

    /**
     * 获取当前登录客服
     * @param ChatServiceServices $services
     * @return mixed
     */
    public function getKefuInfo(ChatServiceServices $services)
    {
        $kefuInfo = $this->kefuInfo->toArray();
        $kefuInfo['password'] = '******';
        $kefuInfo['site_title'] = sys_config('site_name');
        $kefuInfo['user_ids'] = $services->getColumn(['appid' => $kefuInfo['appid']], 'user_id');
        return $this->success($kefuInfo);
    }

    /**
     * 个人中心修改客服信息
     * @param ChatServiceValidate $validate
     * @param ChatServiceServices $services
     * @param ChatUserServices $userServices
     * @return mixed
     */
    public function updateKefu(ChatServiceValidate $validate, ChatServiceServices $services, ChatUserServices $userServices)
    {
        $data = $this->request->postMore([
            ['nickname', ''],
            ['avatar', ''],
            ['password', ''],
            ['phone', ''],
        ]);

        $validate->check($data);

        if ($data['password'] === '******') {
            unset($data['password']);
        } else if ($data['password'] !== '******' && $data['password']) {
            $data['password'] = $services->passwordHash($data['password']);
        }
        if (!$data['password']) {
            unset($data['password']);
        }

        $update = [];
        if ($data['avatar']) {
            $update['avatar'] = $data['avatar'];
        }
        if ($data['nickname']) {
            $update['nickname'] = $data['nickname'];
        }
        //反规范化字段跨表写包事务(#58):chat_service + chat_service_record + chat_user 三处
        //冗余展示字段无事务时 partial failure 致显示漂移
        $services->transaction(function () use ($services, $userServices, $data, $update) {
            $services->update($this->kefuId, $data);
            if ($update) {
                $this->services->update(['to_user_id' => $this->kefuId], $update);
                $userServices->update(['id' => $this->kefuInfo['user_id']], $update);
            }
        });

        return $this->success('修改成功');
    }

    /**
     * 获取客户列表
     * @param Character $character
     * @param string $nickname
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getUserList(Character $character, string $nickname = '')
    {
        $labelId = $this->request->get('label_id', '');
        return $this->success(
            $character->groupByInitials(
                $this->services->getUserList(
                    $this->kefuInfo['appid'],
                    $this->kefuInfo['user_id'],
                    $nickname, $labelId),
                'nickname'
            )
        );
    }

    /**
     * 获取当前客服和用户的聊天记录
     * @param string $nickname
     * @param string $is_tourist
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function recordList(string $nickname = '', $is_tourist = '')
    {
        return $this->success($this->services->getServiceList($this->kefuInfo['appid'], (int)$this->kefuInfo['user_id'], $nickname, $is_tourist));
    }

    /**
     * 获取用户信息
     * @param ChatUserServices $services
     * @param $userId
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function userInfo(ChatUserServices $services, $userId)
    {
        //越权修复(#31/#87):原按主键直查,任一登录客服可跨租户读取任意用户 PII;改用
        //appid + is_kefu 归属校验
        $userInfo = $services->getScopedUser((int)$userId, $this->kefuInfo['appid'], ['*'], ['label']);
        if (!$userInfo) {
            return $this->fail('用户不存在');
        }
        $userInfo = $userInfo->toArray();
        //兼容前端取值错误
        $userInfo['to_user_id'] = $userInfo['id'];
        return $this->success($userInfo);
    }

    /**
     * 用户标签
     * @param ChatUserLabelCateServices $services
     * @return mixed
     */
    public function getUserLabel(ChatUserLabelCateServices $services)
    {
        $id = $this->request->get('id', 0);
        return $this->success($services->getLabelAll((int)$id));
    }

    /**
     * 获取所有用户标签下面的用户
     * @param ChatUserLabelServices $services
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getLabelAll(ChatUserLabelServices $services)
    {
        return $this->success($services->getUserLabel(0));
    }

    /**
     * 获取用户分组
     * @param ChatUserGroupServices $services
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getUserGroup(ChatUserGroupServices $services)
    {
        return $this->success($services->getGroupList());
    }

    /**
     * 设置分组
     * @param ChatUserGroupServices $services
     * @param ChatUserServices $userServices
     * @param $userId
     * @param $id
     * @return mixed
     */
    public function setUserGroup(ChatUserGroupServices $services, ChatUserServices $userServices, $userId, $id)
    {
        if (!$services->count(['id' => $id])) {
            return $this->fail('添加的会员标签不存在');
        }
        //越权修复(#31/#87):原按主键直查,任一登录客服可跨租户改写任意用户分组
        if (!($userInfo = $userServices->getScopedUser((int)$userId, $this->kefuInfo['appid']))) {
            return $this->fail('用户不存在');
        }
        if ($userInfo->group_id == $id) {
            return $this->fail('已拥有此分组');
        }
        $userInfo->group_id = $id;
        if ($userInfo->save()) {
            return $this->success('设置成功');
        } else {
            return $this->fail('设置失败');
        }
    }

    /**
     * 设置用户标签
     * @param ChatUserLabelAssistServices $services
     * @param $userId
     * @return mixed
     */
    public function setUserLabel(ChatUserLabelAssistServices $services, ChatUserServices $userServices, $userId)
    {
        //越权修复(#31/#87):原无归属校验,任一登录客服可跨租户改写任意用户标签
        if (!$userServices->getScopedUser((int)$userId, $this->kefuInfo['appid'], ['id'])) {
            return $this->fail('用户不存在');
        }
        [$labels, $unLabelIds] = $this->request->postMore([
            ['label_ids', []],
            ['un_label_ids', []]
        ], true);
        if (!count($labels) && !count($unLabelIds)) {
            return $this->fail('缺少标签id');
        }
        //两写包事务(#58):原 && 短路写法在 setUserLable 内部异常(而非返回 false)时,
        //unUserLabel 被整体跳过,且无事务时前面已提交的删除/写入不会回滚——标签加了没删
        $services->transaction(function () use ($services, $userId, $labels, $unLabelIds) {
            $services->setUserLable($userId, $labels);
            $services->unUserLabel($userId, $unLabelIds);
        });
        return $this->success('设置成功');
    }

    /**
     * 删除单个标签下的人
     * @param ChatUserLabelAssistServices $services
     * @param $userId
     * @param $labelId
     * @return mixed
     */
    public function delUserLabel(ChatUserLabelAssistServices $services, ChatUserServices $userServices, $userId, $labelId)
    {
        if (!$labelId || !$userId) {
            return $this->fail('缺少参数');
        }
        //越权修复(#31/#87):原无归属校验,任一登录客服可跨租户删除任意用户标签
        if (!$userServices->getScopedUser((int)$userId, $this->kefuInfo['appid'], ['id'])) {
            return $this->fail('用户不存在');
        }
        if ($services->delete(['user_id' => $userId, 'label_id' => $labelId])) {
            return $this->success('删除成功');
        } else {
            return $this->fail('删除失败');
        }
    }

    /**
     * 退出登陆
     * @param ChatServiceServices $services
     * @return mixed
     * @throws InvalidArgumentException
     */
    public function logout(ChatServiceServices $services)
    {
        $key = trim(ltrim($this->request->header(Config::get('cookie.token_name')), 'Bearer'));
        CacheService::redisHandler()->delete($key);
        //统一入口(#84):与 WS 侧 KefuHandler::logout 复用同一次完整重置
        $services->fullLogout($this->kefuInfo['user_id'], $this->kefuInfo['appid']);
        return $this->success();
    }

    /**
     * 图片上传
     * @param Request $request
     * @param SystemAttachmentServices $services
     * @return mixed
     * @throws InvalidArgumentException
     */
    public function upload(Request $request, SystemAttachmentServices $services)
    {
        $data = $request->postMore([
            ['filename', 'file'],
        ]);
        if (!$data['filename']) return $this->fail('参数有误');
        if (CacheService::has('start_uploads_' . $request->kefuId()) && CacheService::get('start_uploads_' . $request->kefuId()) >= 100) return $this->fail('非法操作');
        $upload = UploadService::init();
        $info = $upload->to('store/comment')->validate()->move($data['filename']);
        if ($info === false) {
            return $this->fail($upload->getError());
        }
        $res = $upload->getUploadInfo();
        $services->attachmentAdd($res['name'], $res['size'], $res['type'], $res['dir'], $res['thumb_path'], 1, (int)sys_config('upload_type', 1), $res['time'], 2);
        if (CacheService::has('start_uploads_' . $request->kefuId()))
            $start_uploads = (int)CacheService::get('start_uploads_' . $request->kefuId());
        else
            $start_uploads = 0;
        $start_uploads++;
        CacheService::set('start_uploads_' . $request->kefuId(), $start_uploads, 86400);
        $res['dir'] = path_to_url($res['dir']);
        if (strpos($res['dir'], 'http') === false) $res['dir'] = $request->domain() . $res['dir'];
        return $this->success('图片上传成功!', ['name' => $res['name'], 'url' => $res['dir']]);
    }

    /**
     * 获取当前客服所有没读条数
     * @param ChatServiceRecordServices $services
     * @return mixed
     */
    public function getMessageCount(ChatServiceRecordServices $services)
    {
        AutoBadge::dispatch([$this->kefuInfo['user_id'], 0, $this->kefuInfo['appid']]);
        return $this->success(['count' => $services->sum(['appid' => $this->kefuInfo['appid'], 'user_id' => $this->kefuInfo['user_id']], 'mssage_num')]);
    }

    /**
     * 保存client_id
     * @param ChatServiceServices $services
     * @return mixed
     */
    public function updateService(ChatServiceServices $services)
    {
        $clientId = $this->request->post('client_id', '');
        if ($clientId) {
            //剥离旧持有者 + 赋给当前客服包事务(#52):无事务时若第二步失败,令牌已从旧持有者
            //移除却没有任何人持有,该设备静默不再收 UniPush 推送
            $services->transaction(function () use ($services, $clientId) {
                $services->update(['client_id' => $clientId], ['client_id' => '']);
                $services->update($this->kefuId, ['client_id' => $clientId]);
            });
            AutoBadge::dispatch([$this->kefuInfo['user_id'], 0, $this->kefuInfo['appid']]);
        }
        return $this->success();
    }

    /**
     * 修改用户信息
     * @param ChatUserServices $services
     * @param ChatServiceRecordServices $recordServices
     * @param $userId
     * @return mixed
     */
    public function updateUser(ChatUserServices $services, ChatServiceRecordServices $recordServices, $userId)
    {
        //越权修复(#31/#87):原按主键直查直改,任一登录客服可跨租户改写任意用户资料
        $appid = $this->kefuInfo['appid'];
        if (!$services->getScopedUser((int)$userId, $appid, ['id'])) {
            return $this->fail('用户不存在');
        }
        $data = $this->request->postMore([
            ['nickname', ''],
            ['remark_nickname', ''],
            ['sex', ''],
            ['phone', ''],
            ['remarks', ''],
        ]);
        $update = [];
        if ($data['phone'] && !preg_match('/^(13[0-9]|14[01456879]|15[0-35-9]|16[2567]|17[0-8]|18[0-9]|19[0-35-9])\d{8}$/', $data['phone'])) {
            return $this->fail('请输入正确的手机号');
        }
        foreach ($data as $key => $val) {
            if ($val) {
                $update[$key] = $val;
            }
        }
        if ($update) {
            $clearTourist = isset($data['phone']) && $data['phone'];
            if ($clearTourist) {
                $update['is_tourist'] = 0;
            }
            //record.is_tourist + chat_user 更新包事务(#58);partial failure 致两处 is_tourist 漂移
            $services->transaction(function () use ($services, $recordServices, $userId, $update, $clearTourist, $appid) {
                if ($clearTourist) {
                    $recordServices->update(['to_user_id' => $userId, 'appid' => $appid], ['is_tourist' => 0]);
                }
                //is_kefu=0 补进最终 WHERE(#87 cc-review 复审):前面的 getScopedUser 校验与这里的
                //实际写入之间存在窗口,若目标客户恰好在此期间被 admin 提升为客服(既有 admin/chat/
                //Service::save 复用客户行分支本身不加锁,见 #84 已知限制同源),写入仍会命中并
                //改写这个刚变成客服账号的行——把校验条件原样带进写入的 WHERE,缩小这个窗口
                $services->update(['id' => $userId, 'appid' => $appid, 'is_kefu' => 0], $update);
            });
            if ($clearTourist) {
                //ApplicationServices::createUser 的 24h Redis 缓存不随此处置 0 失效(#58),
                //getRecord 等缓存读路径最多一天内仍见 is_tourist=1
                $userRow = $services->get(['id' => $userId, 'appid' => $appid], ['appid', 'uid']);
                if ($userRow) {
                    CacheService::redisHandler()->delete($userRow['appid'] . '-' . $userRow['uid']);
                }
            }
        }
        return $this->success('修改成功');
    }

    /**
     * 保存反馈信息
     * @param Request $request
     * @param ChatServiceFeedbackServices $services
     * @return mixed
     */
    public function saveFeedback(Request $request, ChatServiceFeedbackServices $services)
    {
        $data = $request->postMore([
            ['rela_name', ''],
            ['phone', ''],
            ['content', ''],
        ]);

        validate(ChatServiceFeedbackValidate::class)->check($data);

        $data['content'] = htmlspecialchars($data['content']);
        $data['add_time'] = time();
        $data['uid'] = $this->kefuInfo['user_id'];
        $services->save($data);
        return $this->success('保存成功');
    }

    /**
     *
     * @param ChatUserServices $services
     * @param ChatServiceDialogueRecordServices $dialogueRecordServices
     * @param ChatServiceAuxiliaryServices $auxiliaryServices
     * @param ChatUserLabelAssistServices $labelAssistServices
     * @param ChatComplainServices $complainServices
     * @param $userId
     * @return mixed
     */
    public function status(ChatUserServices $services, ChatServiceDialogueRecordServices $dialogueRecordServices, ChatServiceAuxiliaryServices $auxiliaryServices, ChatUserLabelAssistServices $labelAssistServices, ChatComplainServices $complainServices, $userId)
    {
        if (!$userId) {
            return $this->fail('缺少用户id');
        }

        //授权校验补全(#84 复审):原写法直接拿路径 id 硬删,未验证目标属于本客服所在 appid、
        //也未验证目标是客户而非客服本人的 chat_user 行——任意登录客服凭一个全局 chat_user.id
        //就能删掉别的租户的客户、甚至别的客服账号关联的用户行。本票扩大了级联删除范围,这个
        //既有口子必须先堵上再放行更大的删除半径。
        //校验挪进事务、改当前读(#84 二次复审):校验与删除之间若隔着一次独立查询,并发管理员
        //恰好在此窗口把该客户提升为客服时,删除仍会按 $userId 单独执行、无视这个刚发生的提升——
        //当前读(FOR UPDATE)锁住目标行,把校验与删除收进同一事务。这把锁只保证本事务自己的
        //校验与删除之间不会被一次成功的并发更新打断;不保证阻止并发的"提升"事务本身提交(见
        //下方 ponytail 备注的残余窗口)。
        // ponytail: 未消除的残余窗口(#84 三次复审,评估超出本票范围,留待后续票):
        // admin/chat/Service::save 的"复用客户行"分支本身不加锁,是先 INSERT chat_service、
        // 再对该 chat_user 行发一次不加锁的更新(ThinkORM Model::save() 不看底层实际影响行数,
        // 恒定返回成功)——若那次更新恰好在本事务持锁期间发起,会被锁阻塞,待本事务提交、行已
        // 删除后才继续执行,更新 0 行但仍"成功"返回,新建的 chat_service.user_id 留空悬引用。
        // 根治需要改 admin/chat/Service::save(锁定并复验复用行,而非只信 save() 的布尔返回值),
        // 那是另一个 controller 的另一条既有代码路径,不在本票(拉黑级联删除)范围内。
        $target = null;
        $this->services->transaction(function () use ($userId, $dialogueRecordServices, $services, $auxiliaryServices, $labelAssistServices, $complainServices, &$target) {
            //权威客服判据(#87 cc-review 三轮复审):原按 chat_user.is_kefu=0 判"是客户而非客服",
            //该字段并非始终可信(后台"无可复用手机号"分支新建客服时不会置位,见 getScopedUser
            //同款修复)——任一客服可把一个 is_kefu 恰好是 0 的真实客服账号连同其数据硬删。改用
            //getLockedScopedUser(),判据改为查 chat_service 权威表,同时保留原有当前读锁定
            $target = $services->getLockedScopedUser((int)$userId, $this->kefuInfo['appid']);
            if (!$target) {
                throw new AdminException('用户不存在');
            }
            //级联删除范围补全(#48):原先只删了 record 双向 + dialogue 单方向,auxiliary(转接
            //绑定)/chat_user_label_assist(标签)/chat_complain(投诉)均未清,拉黑硬删后留孤儿
            //引用;dialogue 补上 user_id 方向(被拉黑用户自己发出的消息此前从未删除)
            $this->services->delete(['to_user_id' => $userId]);
            $this->services->delete(['user_id' => $userId]);
            $dialogueRecordServices->delete(['to_user_id' => $userId]);
            $dialogueRecordServices->delete(['user_id' => $userId]);
            $auxiliaryServices->delete(['binding_id' => $userId, 'type' => 0]);
            $labelAssistServices->delete(['user_id' => $userId]);
            $complainServices->delete(['user_id' => $userId]);
            $services->delete($userId);
        });
        //失效 ApplicationServices::createUser 的 24h Redis 身份缓存(#84 复审):不清的话,同一
        //外部 uid 在缓存有效期内重连会直接命中缓存返回这个已删除的 chat_user.id,继续在其它表
        //写出新的孤儿引用,拉黑硬删等于白删。断开该用户已建立的 WS 连接、以及该连接在删除提交
        //后仍可能继续写出新孤儿引用,需要跨进程踢线或消息写路径校验发送者存在性,本仓库尚无
        //相应基建,评估超出本票范围,留待后续票
        CacheService::redisHandler()->delete($target['appid'] . '-' . $target['uid']);

        return $this->success('拉黑成功');
    }

    /**
     *
     * @param CategoryServices $services
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getComplainList(CategoryServices $services)
    {
        return $this->success($services->getComplainList());
    }

    /**
     * @param ChatComplainServices $services
     * @return mixed
     */
    public function complain(ChatComplainServices $services, ChatUserServices $userServices)
    {
        $data = $this->request->postMore([
            ['content', ''],
            ['user_id', ''],
            ['cate_id', []],
        ]);

        //归属校验补全(#42/#87):原 user_id 任意,可对不存在/其它租户的用户造垃圾投诉记录
        if ($data['user_id'] && !$userServices->getScopedUser((int)$data['user_id'], $this->kefuInfo['appid'], ['id'])) {
            return $this->fail('用户不存在');
        }
        $data['cate_id'] = implode('/', $data['cate_id']);
        $services->save($data);

        return $this->success('投诉成功');
    }

    /**
     * 获取用户协议内容
     * @return mixed
     */
    public function getUserAgreement()
    {
        /** @var CacheServices $cache */
        $cache = app()->make(CacheServices::class);
        $content = $cache->getDbCache('user_agreement', '');
        return $this->success(compact('content'));
    }

    /**
     * 记录聊天记录
     * @param ChatServiceDialogueRecordServices $recordServices
     * @return mixed
     */
    public function savelog(ChatServiceDialogueRecordServices $recordServices, ChatServiceRecordServices $chatRecordServices)
    {
        $data = $this->request->postMore([
            ['other', []],
            ['type', 0],
            ['is_send', 0],
            ['to_user_id', 0],
            ['msn_type', 0],
            ['msn', ''],
        ]);
        if (!$data['to_user_id'] || !$data['msn']) {
            return $this->fail('缺少参数');
        }
        //归属校验补全(#42/#87):原 to_user_id 任意,可伪造指向任意用户的消息行;按 chat_service_record
        //的会话归属(与 #33 getChatList 同一校验,已知限制见 #97)限定只能对已分配给自己的客户写入
        if (!$chatRecordServices->get(['appid' => $this->kefuInfo['appid'], 'user_id' => $this->kefuInfo['user_id'], 'to_user_id' => $data['to_user_id']])) {
            return $this->fail('无权操作该用户');
        }
        $data['appid'] = $this->kefuInfo['appid'];
        $data['user_id'] = $this->kefuInfo['user_id'];
        $data['add_time'] = time();
        // PHP 8.2 兼容:数组 other 直存触发 Array to string conversion 警告转异常(PHP 7 为 notice,
        // 原版写入 'Array' 垃圾串);对齐 WS 写入口径(BaseHandler 数组 json_encode、空置 '')
        if (is_array($data['other'])) {
            $data['other'] = $data['other'] ? json_encode($data['other']) : '';
        }
        $res = $recordServices->save($data);

        if (!$res) {
            return $this->fail('插入失败');
        }
        $res = $res->toArray();
        $res['nickname'] = $this->kefuInfo['nickname'];
        $res['avatar'] = $this->kefuInfo['avatar'];
        $res['_add_time'] = date('Y-m-d H:i:s', $data['add_time']);
        return $this->success($res);
    }
}
