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

namespace crmeb\services;

/**
 * 远程图片下载(补齐历史死引用,见 issue #28;调用方 Local::image 水印远程分支)
 * Class DownloadImageService
 * @package crmeb\services
 */
class DownloadImageService
{
    /**
     * public/uploads 下的存放子目录
     * @var string
     */
    protected $path = 'attach';

    /**
     * @param string $path
     * @return $this
     */
    public function path(string $path)
    {
        $this->path = $path;
        return $this;
    }

    /**
     * 下载远程图片到本地,返回可直接 is_file 的绝对路径
     * @param string $url
     * @param string $name
     * @return array ['path' => 绝对路径, 'name' => 文件名]
     */
    public function downloadImage(string $url, string $name = '')
    {
        if (!$name) {
            $ext = pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION) ?: 'jpg';
            $name = 'download_image_' . md5($url) . '.' . $ext;
        }
        $dir = public_path() . 'uploads/' . trim($this->path, '/');
        //并发 mkdir 竞态:失败后目录已被别人建好视为成功
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException('创建下载目录失败:' . $dir);
        }
        $content = HttpService::getRequest($url, [], false, 30);
        if ($content === false || $content === '') {
            throw new \RuntimeException('远程图片下载失败:' . $url);
        }
        //先写临时文件再 rename,避免并发/中断读到半个文件
        $file = $dir . '/' . $name;
        $tmp = $file . '.' . uniqid('dl', true) . '.tmp';
        if (file_put_contents($tmp, $content) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('远程图片保存失败:' . $file);
        }
        return ['path' => $file, 'name' => $name];
    }
}
