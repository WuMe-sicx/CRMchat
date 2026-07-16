<?php
/**
 * TP8 迁移回归检查(php tests/tp8-compat.php)
 * 覆盖:JWT 5→7 语义等价(跨版本 token 兼容、算法严格绑定、篡改/过期/leeway 拒绝、短密钥显式报错)、
 *       JwtAuthModelTrait(SystemAdmin)往返、think-pullword 本地 fork 容器别名/Facade 分发。
 * 前置:.env 已配置(DB + Redis 可达,根级 APP_KEY ≥32 字节;[APP] 段 APP_KEY 可选且优先,
 *        缺省时 trait 回退根级密钥;eb_system_admin 有 id=1)。
 */

use app\models\system\admin\SystemAdmin;
use crmeb\utils\JwtAuth;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;
use PullWord\PullWord;
use PullWord\Service\Pull;

require __DIR__ . '/../vendor/autoload.php';

$app = new think\App();
$app->initialize();

$pass = 0;
$fail = 0;
function check(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "PASS  $name\n";
    } else {
        $fail++;
        echo "FAIL  $name\n";
    }
}

/** 手工构造 JWT(与库版本无关的字节级实现,等价于 php-jwt v5 产出) */
function forgeToken(array $payload, string $key, string $alg = 'HS256'): string
{
    $b64 = fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $segments = [
        $b64(json_encode(['typ' => 'JWT', 'alg' => $alg])),
        $b64(json_encode($payload)),
    ];
    $input = implode('.', $segments);
    $sig   = hash_hmac($alg === 'HS384' ? 'sha384' : 'sha256', $input, $key, true);
    return $input . '.' . $b64($sig);
}

$appKey = think\facade\Env::get('app_key', 'crmeb_app_key');
if (strlen($appKey) < 32) {
    fwrite(STDERR, "前置失败:根级 APP_KEY 长度不足 32 字节,请先配置 .env\n");
    exit(1);
}
$now    = time();
$claims = fn(int $exp): array => [
    'iss' => 'test', 'aud' => 'test', 'iat' => $now, 'nbf' => $now, 'exp' => $exp,
    'jti' => ['id' => 1, 'type' => 'admin'],
];

$jwtAuth = app()->make(JwtAuth::class);

// 1. 旧版(v5 字节等价)HS256 token 仍被接受 —— 升级不作废存量 token
try {
    [$id, $type] = $jwtAuth->parseToken(forgeToken($claims($now + 3600), $appKey));
    $jwtAuth->verifyToken();
    check('v5 字节等价 token 被接受且 jti 解析正确', $id === 1 && $type === 'admin');
} catch (Throwable $e) {
    check('v5 字节等价 token 被接受且 jti 解析正确 (' . $e->getMessage() . ')', false);
}

// 2. 篡改签名被拒绝(只认 SignatureInvalidException,排除其它失败原因)
try {
    $t = forgeToken($claims($now + 3600), $appKey);
    $jwtAuth->parseToken(substr($t, 0, -4) . 'AAAA');
    $jwtAuth->verifyToken();
    check('篡改签名被拒绝', false);
} catch (SignatureInvalidException $e) {
    check('篡改签名被拒绝', true);
}

// 3. 错误密钥签名被拒绝
try {
    $jwtAuth->parseToken(forgeToken($claims($now + 3600), str_repeat('wrong_key_', 4)));
    $jwtAuth->verifyToken();
    check('错误密钥被拒绝', false);
} catch (SignatureInvalidException $e) {
    check('错误密钥被拒绝', true);
}

// 4. 算法约束:HS384 token 被拒绝(new Key($k,'HS256') 严格绑定,防算法混淆)
//    php-jwt 7 对 alg 不匹配抛全局 UnexpectedValueException('Incorrect key for this algorithm')
try {
    $jwtAuth->parseToken(forgeToken($claims($now + 3600), $appKey, 'HS384'));
    $jwtAuth->verifyToken();
    check('HS384 token 被拒绝(算法严格绑定)', false);
} catch (UnexpectedValueException $e) {
    check('HS384 token 被拒绝(算法严格绑定)', true);
}

// 5. 超过 leeway 的过期 token 被拒绝
try {
    $jwtAuth->parseToken(forgeToken($claims($now - 120), $appKey));
    $jwtAuth->verifyToken();
    check('过期 120s(>leeway 60s)被拒绝', false);
} catch (ExpiredException $e) {
    check('过期 120s(>leeway 60s)被拒绝', true);
}

// 6. leeway 60s 内的"刚过期"token 被接受(行为与 v5 时一致)
try {
    $jwtAuth->parseToken(forgeToken($claims($now - 30), $appKey));
    $jwtAuth->verifyToken();
    check('过期 30s(<leeway 60s)被接受', true);
} catch (Throwable $e) {
    check('过期 30s(<leeway 60s)被接受 (' . $e->getMessage() . ')', false);
}

// 7. JwtAuthModelTrait(SystemAdmin)生成 → 解析往返(走 DB)
//    先独立断言生成成功,再做负向检查,避免前置失败被误记为"安全拒绝"
$traitToken = null;
try {
    $traitToken = SystemAdmin::find(1)->getToken('admin')['token'];
    check('SystemAdmin trait token 生成成功', is_string($traitToken) && $traitToken !== '');
} catch (Throwable $e) {
    check('SystemAdmin trait token 生成成功 (' . $e->getMessage() . ')', false);
}
if ($traitToken !== null) {
    try {
        [$admin, $type] = SystemAdmin::parseToken($traitToken);
        check('SystemAdmin trait 往返(解析→查库)', $admin !== null && (int)$admin->id === 1 && $type === 'admin');
    } catch (Throwable $e) {
        check('SystemAdmin trait 往返(解析→查库) (' . $e->getMessage() . ')', false);
    }

    // 8. trait 对篡改 token 同样拒绝(只认 SignatureInvalidException)
    try {
        SystemAdmin::parseToken(substr($traitToken, 0, -4) . 'AAAA');
        check('trait 篡改签名被拒绝', false);
    } catch (SignatureInvalidException $e) {
        check('trait 篡改签名被拒绝', true);
    }
}

// 9. 短密钥显式报错(部署门禁 #18 的运行时守卫)——两条路径都注入短密钥并断言异常
$signKey = new ReflectionMethod(JwtAuth::class, 'signKey');
$signKey->setAccessible(true);
$traitKey = new ReflectionMethod(SystemAdmin::class, 'jwtSignKey');
$traitKey->setAccessible(true);

try {
    think\facade\Env::set('app_key', 'short');
    try {
        $signKey->invoke($jwtAuth);
        check('JwtAuth 短密钥显式报错', false);
    } catch (\crmeb\exceptions\AdminException $e) {
        check('JwtAuth 短密钥显式报错', str_contains($e->getMessage(), 'APP_KEY'));
    }
} finally {
    think\facade\Env::set('app_key', $appKey);
}

$origScopedKey = think\facade\Env::get('app.app_key');
try {
    think\facade\Env::set('app.app_key', 'short');
    try {
        $traitKey->invoke(null);
        check('trait 短密钥显式报错', false);
    } catch (UnexpectedValueException $e) {
        check('trait 短密钥显式报错', str_contains($e->getMessage(), 'APP_KEY'));
    }
} finally {
    think\facade\Env::set('app.app_key', $origScopedKey ?? '');
}

// 9b. trait 密钥回退:[APP] 段缺失时回退根级 APP_KEY(全新安装形态,安装模板只生成根级)
try {
    check('trait 密钥回退到根级 APP_KEY', $traitKey->invoke(null) === $appKey);
} catch (Throwable $e) {
    check('trait 密钥回退到根级 APP_KEY (' . $e->getMessage() . ')', false);
}

// 10. think-pullword 本地 fork:容器别名解析 + Facade 静态分发(不发外部 HTTP)
try {
    $viaAlias = app()->make('pullword');
    check("容器别名 'pullword' 解析", $viaAlias instanceof PullWord);
    $svc = \PullWord\Facade\PullWord::pull('测试');
    check('Facade 静态分发 PullWord::pull()', $svc instanceof Pull);
} catch (Throwable $e) {
    check('pullword 容器/Facade (' . $e->getMessage() . ')', false);
}

echo "----\ntp8-compat: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
