<?php
/**
 * DownloadImageService 校验检查(#80 复审):协议白名单、内容必须为可解码图片、
 * 危险扩展名按内容检测重写、异常消息脱敏 query。
 * 独立引导 TP(不依赖 swoole/DB),默认以 8093 php -S 实例为远程源。
 * 用法: php tests/download-image-check.php [BASE_URL(默认 http://127.0.0.1:8093)]
 */

use crmeb\services\DownloadImageService;
use crmeb\services\FileService;

require __DIR__ . '/../vendor/autoload.php';
$app = new \think\App();
$app->initialize();

$BASE = rtrim($argv[1] ?? 'http://127.0.0.1:8093', '/');
$pngUrl = $BASE . '/statics/qrcode/follow.png';
$pass = 0;
$fail = 0;
function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $name\n"; }
    else { $fail++; echo "FAIL  $name" . ($detail !== '' ? " ($detail)" : '') . "\n"; }
}

$svc = fn(): DownloadImageService => (new DownloadImageService())->path('smoke_dlcheck');
$dir = public_path() . 'uploads/smoke_dlcheck';

// 1. 有效图片下载落盘
try {
    $r = $svc()->downloadImage($pngUrl);
    ok('有效 PNG 下载落盘', is_file($r['path']) && getimagesize($r['path']) !== false, json_encode($r));
} catch (\Throwable $e) {
    ok('有效 PNG 下载落盘', false, $e->getMessage());
}

// 2. 危险扩展名被内容检测重写(不落 .php 进 web 可达目录)
try {
    $r = $svc()->downloadImage($pngUrl, 'evil.php');
    ok('.php 扩展名被重写为图片扩展', !str_ends_with($r['name'], '.php') && is_file($r['path']), $r['name']);
} catch (\Throwable $e) {
    ok('.php 扩展名被重写为图片扩展', false, $e->getMessage());
}

// 3. 非图片内容拒绝(SPA 壳 HTML)
try {
    $svc()->downloadImage($BASE . '/', 'shell.jpg');
    ok('非图片内容被拒绝', false, '未抛异常');
} catch (\Throwable $e) {
    ok('非图片内容被拒绝', str_contains($e->getMessage(), '不是有效图片'), $e->getMessage());
}

// 4. 非 http/https 协议拒绝
try {
    $svc()->downloadImage('ftp://127.0.0.1/x.png');
    ok('非 http/https 协议被拒绝', false, '未抛异常');
} catch (\Throwable $e) {
    ok('非 http/https 协议被拒绝', str_contains($e->getMessage(), 'http'), $e->getMessage());
}

// 5. 异常消息脱敏(query 中的预签名凭证不得出现)
try {
    $svc()->downloadImage($BASE . '/definitely-404-not-image?sig=SECRETTOKEN', 'x.jpg');
    ok('异常消息脱敏 query', false, '未抛异常');
} catch (\Throwable $e) {
    ok('异常消息脱敏 query', !str_contains($e->getMessage(), 'SECRETTOKEN'), $e->getMessage());
}

// 6. 超出大小上限即中止传输(按已收字节计数,不依赖 Content-Length;follow.png≈31KB > 10B)
try {
    $svc()->maxBytes(10)->downloadImage($pngUrl);
    ok('超限响应被中止', false, '未抛异常');
} catch (\Throwable $e) {
    ok('超限响应被中止', str_contains($e->getMessage(), '大小上限'), $e->getMessage());
}

FileService::delDir($dir);
ok('检查目录已清理', !is_dir($dir));

echo "\npass=$pass fail=$fail\n";
exit($fail ? 1 : 0);
