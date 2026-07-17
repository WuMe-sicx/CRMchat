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

// 7. 非 200 状态即便 body 为有效 PNG 也拒绝(CDN 错误占位图不得永久落盘)。
// 自拉一个恒返 404+PNG 的 php -S 辅助实例(端口先探占用,清理兜底)
$router = sys_get_temp_dir() . '/dlcheck_router_' . getmypid() . '.php';
file_put_contents($router, '<?php http_response_code(404); header("Content-Type: image/png"); $im = imagecreatetruecolor(2, 2); imagepng($im); imagedestroy($im);');
$port = 0;
for ($i = 0; $i < 5 && !$port; $i++) {
    $cand = 19000 + random_int(100, 999);
    if ($fp = @fsockopen('127.0.0.1', $cand, $errno, $errstr, 0.2)) { fclose($fp); continue; }
    $port = $cand;
}
$proc = $port ? proc_open(['php', '-S', "127.0.0.1:$port", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes) : null;
$up = false;
for ($i = 0; $i < 50 && $proc && !$up; $i++) {
    if ($fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2)) { fclose($fp); $up = true; }
    else usleep(100000);
}
if ($up) {
    try {
        $svc()->downloadImage("http://127.0.0.1:$port/err.png");
        ok('非 200 状态被拒绝(404+有效 PNG body)', false, '未抛异常');
    } catch (\Throwable $e) {
        ok('非 200 状态被拒绝(404+有效 PNG body)', str_contains($e->getMessage(), 'HTTP'), $e->getMessage());
    }
} else {
    ok('非 200 状态被拒绝(404+有效 PNG body)', false, 'php -S 辅助实例未能启动');
}
if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
@unlink($router);

FileService::delDir($dir);
ok('检查目录已清理', !is_dir($dir));

echo "\npass=$pass fail=$fail\n";
exit($fail ? 1 : 0);
