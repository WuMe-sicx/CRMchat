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
     * 允许落盘的图片扩展名;URL/调用方给的其它扩展名一律替换为内容检测结果
     */
    const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'];

    /**
     * 响应大小上限(字节):水印图不应超过 10MB,防异常源耗尽内存/磁盘
     * @var int
     */
    protected $maxBytes = 10 * 1024 * 1024;

    /**
     * 覆盖大小上限(检查脚本用小上限验证中止路径)
     * @param int $maxBytes
     * @return $this
     */
    public function maxBytes(int $maxBytes)
    {
        $this->maxBytes = $maxBytes;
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
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \RuntimeException('远程图片仅支持 http/https:' . $scheme);
        }
        if (!$name) {
            $ext = pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION) ?: 'jpg';
            $name = 'download_image_' . md5($url) . '.' . $ext;
        }
        $dir = public_path() . 'uploads/' . trim($this->path, '/');
        //并发 mkdir 竞态:失败后目录已被别人建好视为成功
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException('创建下载目录失败:' . $dir);
        }
        //流式下载,按已收字节实时截断(不信 Content-Length,chunked 同样受限),
        //超限即中止传输,防超大/无限响应在检查前耗尽内存(HttpService 为全量缓冲,不可复用)
        $content = '';
        $overflow = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            //重定向也只允许 http/https,防跳转到 file:// 等本地协议
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => 30,
            //与 HttpService 既有语义一致(自签名对象存储)
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$content, &$overflow): int {
                if (strlen($content) + strlen($chunk) > $this->maxBytes) {
                    $overflow = true;
                    return 0; //返回值≠块长即中止传输
                }
                $content .= $chunk;
                return strlen($chunk);
            },
        ]);
        $curlOk = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($overflow) {
            throw new \RuntimeException('远程图片超出大小上限:' . $this->redactUrl($url));
        }
        if ($curlOk === false || $content === '') {
            throw new \RuntimeException('远程图片下载失败:' . $this->redactUrl($url));
        }
        //沿用 HttpService 的仅 200 语义:4xx/5xx 即便 body 是有效图片(CDN 错误占位图)也不落盘
        if ($httpCode !== 200) {
            throw new \RuntimeException('远程图片响应异常(HTTP ' . $httpCode . '):' . $this->redactUrl($url));
        }
        //必须是可解码图片:落盘目录 web 可达,拒绝任意内容(如脚本)借图片名落入 public
        $imgInfo = @getimagesizefromstring($content);
        if ($imgInfo === false) {
            throw new \RuntimeException('远程内容不是有效图片:' . $this->redactUrl($url));
        }
        //扩展名只信白名单,否则以内容检测结果重写(URL/配置给的扩展名不可信)
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, self::IMAGE_EXT, true)) {
            $name = (pathinfo($name, PATHINFO_FILENAME) ?: 'download_image_' . md5($url)) . image_type_to_extension($imgInfo[2]);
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

    /**
     * 异常消息脱敏:只留 host+path,防预签名 query 凭证经上层异常入日志/响应
     */
    protected function redactUrl(string $url): string
    {
        $u = parse_url($url);
        return ($u['host'] ?? '') . ($u['path'] ?? '');
    }
}
