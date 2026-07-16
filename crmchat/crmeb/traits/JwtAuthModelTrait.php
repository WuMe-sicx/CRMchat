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

namespace crmeb\traits;


use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use think\facade\Env;
use UnexpectedValueException;

trait JwtAuthModelTrait
{
    /**
     * @param string $type
     * @param array $params
     * @return array
     */
    /**
     * 读取 JWT 签名密钥;php-jwt 7 起 HS256 密钥必须 ≥32 字节(部署要求见 issue #18)。
     * 安装模板只生成根级 APP_KEY,故 [APP] 段缺失时回退根级,保证全新安装可用;
     * 显式配置了 [APP] APP_KEY 的环境保持原优先级不变。
     * @return string
     */
    private static function jwtSignKey(): string
    {
        $key = Env::get('app.app_key') ?: Env::get('app_key', 'default');
        if (strlen((string)$key) < 32) {
            throw new UnexpectedValueException('APP_KEY 未配置或长度不足 32 字节,无法进行 JWT 签名/校验;请在 .env 配置 APP_KEY(建议 openssl rand -hex 16 生成 32 字节,可同时满足 Encrypter 的精确长度要求)');
        }
        return $key;
    }

    public function getToken(string $type, array $params = []): array
    {
        $id = $this->{$this->getPk()};
        $host = app()->request->host();
        $time = time();

        $params += [
            'iss' => $host,
            'aud' => $host,
            'iat' => $time,
            'nbf' => $time,
            'exp' => strtotime('+ 3hour'),
        ];
        $params['jti'] = compact('id', 'type');
        $token = JWT::encode($params, self::jwtSignKey(), 'HS256');

        return compact('token', 'params');
    }

    /**
     * @param string $jwt
     * @return array
     *
     * @throws UnexpectedValueException     Provided JWT was invalid
     * @throws SignatureInvalidException    Provided JWT was invalid because the signature verification failed
     * @throws BeforeValidException         Provided JWT is trying to be used before it's eligible as defined by 'nbf'
     * @throws BeforeValidException         Provided JWT is trying to be used before it's been created as defined by 'iat'
     * @throws ExpiredException             Provided JWT has since expired, as defined by the 'exp' claim
     *
     */
    public static function parseToken(string $jwt): array
    {
        JWT::$leeway = 60;

        $data = JWT::decode($jwt, new Key(self::jwtSignKey(), 'HS256'));

        $model = new self();
        return [$model->where($model->getPk(), $data->jti->id)->find(), $data->jti->type];
    }
}
