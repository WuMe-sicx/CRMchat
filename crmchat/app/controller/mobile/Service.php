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

namespace app\controller\mobile;


use app\Request;
use app\services\chat\ChatServiceServices;
use app\services\other\CacheServices;
use app\services\system\attachment\SystemAttachmentServices;
use crmeb\services\CacheService;
use crmeb\services\UploadService;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;

/**
 * Class Service
 * @package app\controller\mobile
 */
class Service extends AuthController
{
    /**
     * getCache 允许读取的公开缓存 key 白名单(#36/#87):setCache 越权写端点已在 ④-1 移除
     * (#80),getCache 仍把客户端传入的 key 原样透传给 getDbCache,可枚举读取 system_cache
     * 表内任意键(如 <adminId>_product_data 管理员表单数据)。只保留业务已知的公开只读键
     */
    private const PUBLIC_CACHE_KEYS = ['kf_adv', 'user_agreement'];

    /**
     * Service constructor.
     * @param ChatServiceServices $services
     */
    public function __construct(ChatServiceServices $services)
    {
        parent::__construct();
        $this->services = $services;
    }

    /**
     * 获取聊天记录
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getRecordList()
    {
        [$idTo, $limit, $toUserId, $cookieUid, $kefuUd] = $this->request->getMore([
            ['idTo', 0],
            ['limit', 10],
            ['toUserId', 0],
            ['cookieUid', 0],
            ['kefu_id', 0]
        ], true);

        $user = $this->request->getMore([
            ['uid', ''],
            ['nickname', ''],
            ['phone', ''],
            ['sex', ''],
            ['avatar', ''],
            ['openid', ''],
            ['type', ''],
        ]);

        //越权缓解(#32/#87 partial mitigation)——已尝试并放弃按 IP 限流(cc-review 二轮复审):
        //Request::ip() 无条件信任客户端可控的 X-Forwarded-For 等请求头,按它限流形同虚设,
        //随手换个头就能绕过;改用 REMOTE_ADDR(TCP 对端地址)则在生产 nginx 反代 swoole 的
        //拓扑下所有真实访客共享同一地址——攻击者发 61 次请求即可让全体真实访客被拒 60 秒,
        //反而制造出一个此前不存在的、可重复触发的整租户级 DoS,比"限流形同虚设"更差。两个
        //方案都不安全,不带可信代理清单(需要新增配置与识别逻辑,超出本票的"部分缓解"范围,
        //见 #32 已知限制)就没有两全的做法,故不在 mobile HTTP 面做按来源限流,只保留 WS 侧
        //按连接(fd)限流(UserHandler::user,不共享单一来源、无此 DoS 面)

        //优先使用指定客服
        if ($kefuUd && $toUserId) {
            $toUserId = 0;
        }
        return app('json')->successful($this->services->getRecord($this->appId, $user, $idTo, $limit, $toUserId, (int)$cookieUid, (int)$kefuUd));
    }

    /**
     * 获取客服页面广告内容
     * @return mixed
     */
    public function getKfAdv()
    {
        /** @var CacheServices $cache */
        $cache = app()->make(CacheServices::class);
        $content = $cache->getDbCache('kf_adv', '');
        return $this->success(compact('content'));
    }

    /**
     * @param $key
     * @return mixed
     */
    public function getCache($key)
    {
        if (!in_array($key, self::PUBLIC_CACHE_KEYS, true)) {
            return $this->fail('参数有误');
        }
        /** @var CacheServices $cache */
        $cache = app()->make(CacheServices::class);
        $value = $cache->getDbCache($key, []);
        return $this->success(compact('value'));
    }

    /**
     * 图片上传
     * @param Request $request
     * @return mixed
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function upload(Request $request, SystemAttachmentServices $services)
    {
        $data = $request->postMore([
            ['filename', 'file'],
        ]);
        if (!$data['filename']) return $this->fail('参数有误');
        if (CacheService::has('start_uploads_' . $request->appId()) && CacheService::get('start_uploads_' . $request->appId()) >= 500) return $this->fail('非法操作');
        $upload = UploadService::init();
        $info = $upload->to('store/comment')->validate()->move($data['filename']);
        if ($info === false) {
            return $this->fail($upload->getError());
        }
        $res = $upload->getUploadInfo();
        $services->attachmentAdd($res['name'], $res['size'], $res['type'], $res['dir'], $res['thumb_path'], 1, (int)sys_config('upload_type', 1), $res['time'], 2);
        if (CacheService::has('start_uploads_' . $request->appId()))
            $start_uploads = (int)CacheService::get('start_uploads_' . $request->appId());
        else
            $start_uploads = 0;
        $start_uploads++;
        CacheService::set('start_uploads_' . $request->appId(), $start_uploads, 86400);
        $res['dir'] = path_to_url($res['dir']);
        if (strpos($res['dir'], 'http') === false) $res['dir'] = $request->domain() . $res['dir'];
        return $this->success('图片上传成功!', ['name' => $res['name'], 'url' => $res['dir']]);
    }

}
