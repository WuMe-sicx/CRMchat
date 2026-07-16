#!/bin/bash
# 冒烟检查:TP8 迁移后系统可启动、可登录(黄金链路 1 的 HTTP 部分 + 链路 2 核心)
# 用法: tests/smoke-boot.sh [BASE_URL] [ADMIN_ACCOUNT] [ADMIN_PWD]
# 前置: 服务已启动(php -S 或 swoole)、redis-cli 可达应用同一 Redis、.env 已配置
# 仅限本地:严格解析 URL,host 必须是 127.0.0.1/localhost/::1 且无 userinfo(需读 Redis 验证码明文)
# 自定义 Redis 连接: REDIS_CLI="redis-cli -h x -p y -n 0" tests/smoke-boot.sh
set -euo pipefail

BASE=${1:-http://127.0.0.1:8093}
ACCOUNT=${2:-admin}
PWD_=${3:-admin123}
REDIS_CLI=${REDIS_CLI:-redis-cli}
pass=0; fail=0

# URL 白名单守卫:解析后精确比对,拒绝 userinfo/非 http/非回环 host
GUARD=$(php -r '
$u = parse_url($argv[1]);
$ok = ($u !== false)
    && (($u["scheme"] ?? "") === "http")
    && !isset($u["user"]) && !isset($u["pass"])
    && in_array($u["host"] ?? "", ["127.0.0.1", "localhost", "[::1]", "::1"], true);
echo $ok ? "ok" : "reject";
' "$BASE")
if [ "$GUARD" != "ok" ]; then
  echo "拒绝执行:BASE_URL=$BASE 未通过本地回环白名单(本脚本会读取 Redis 验证码明文并发送真实凭据,仅限本地冒烟)"
  exit 2
fi

check() { # check <名称> <实际> <期望>
  if [ "$2" = "$3" ]; then pass=$((pass+1)); echo "PASS  $1"; else fail=$((fail+1)); echo "FAIL  $1 (got: $2, want: $3)"; fi
}
jstatus() { php -r 'echo json_decode(stream_get_contents(STDIN))->status ?? "none";'; }

# 1. CLI 引导
check "CLI 引导 (think version)" "$(php think version >/dev/null 2>&1 && echo ok)" ok

# 2. 管理后台页面 + 静态资源(swoole 模式下由 think-swoole 直接服务)
check "管理后台页面 /admin/" "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/admin/")" 200
# 注:index.html 为单行压缩产物,grep -m1 按行计数会返回整行全部匹配,必须用 head -1 取首个
JS_ASSET=$(curl -s "$BASE/admin/index.html" | grep -oE '/admin/js/[a-zA-Z0-9._-]+\.js' | head -1 || true)
if [ -n "$JS_ASSET" ]; then
  # 断言状态码与 Content-Type;think-swoole 4 无内置静态服务(v3 enable_static_handler 无对应),
  # swoole 直连时未匹配路径由全局 miss 路由回落 SPA 壳(text/html)——生产由 nginx 服静态(#25),
  # 该形态如实标记 SKIP 而非误判通过/失败
  JS_HEAD=$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "$BASE$JS_ASSET")
  if printf '%s' "$JS_HEAD" | grep -qE '^200 .*(javascript|ecmascript)'; then
    check "静态资源 $JS_ASSET(200 + javascript 类型)" ok ok
  elif printf '%s' "$JS_HEAD" | grep -qE '^200 text/html' && [ "${SWOOLE_DIRECT:-0}" = "1" ]; then
    # 仅显式声明 swoole 直连形态(SWOOLE_DIRECT=1)时允许 SKIP;
    # 生产/代理入口默认失败关闭 —— 静态回落 SPA 壳意味着 nginx 静态配置缺失(#25)
    echo "SKIP  静态资源由前置代理负责(SWOOLE_DIRECT=1 直连形态,生产需 nginx 服静态,见 issue #25)"
  else
    check "静态资源 $JS_ASSET(200 + javascript 类型)" "$JS_HEAD" "200 <javascript mime>"
  fi
else
  echo "FAIL  未能从 /admin/index.html 提取 JS 资源路径"; fail=$((fail+1))
fi

# 3. 未鉴权 API(走 DB + Redis)
check "登录页信息 API" "$(curl -s "$BASE/api/admin/login/info" | jstatus)" 200

# 4. 负向鉴权:无 token / 伪造 token 必须以明确的 JSON 错误码被拒绝
check "无 token 访问受保护接口被拒(410000)" "$(curl -s "$BASE/api/admin/menusList" | jstatus)" 410000
check "伪造 token 被拒(JSON status 400)" "$(curl -s "$BASE/api/admin/menusList" -H 'Authori-zation: Bearer invalid.token.here' | jstatus)" 400

# 5. 真实登录(验证码 → 登录 → 拿 token)
#    只读:用 API 返回的 key 精确定位本次的 captcha_record_<key>,要求恰好 1 个匹配,不删除任何键
KEY=$(curl -s "$BASE/api/admin/captcha_pro" | php -r 'echo json_decode(stream_get_contents(STDIN))->data->key ?? "";')
if [ -z "$KEY" ]; then echo "FAIL  验证码接口未返回 key,中止"; exit 1; fi
MATCHES=$($REDIS_CLI --scan --pattern '*captcha_record_*' | { grep -F "captcha_record_$KEY" || true; })
MATCH_COUNT=$(printf '%s' "$MATCHES" | grep -c . || true)
if [ "$MATCH_COUNT" != "1" ]; then echo "FAIL  captcha_record 键匹配数=$MATCH_COUNT(期望 1),中止"; exit 1; fi
CODE=$($REDIS_CLI get "$MATCHES" | php -r '$v=stream_get_contents(STDIN); $u=@unserialize(trim($v)); echo $u !== false ? $u : trim($v);')
if [ -z "$CODE" ]; then echo "FAIL  未能读取验证码明文,中止"; exit 1; fi
BODY=$(php -r 'echo json_encode(["account"=>$argv[1],"pwd"=>$argv[2],"imgcode"=>$argv[3],"key"=>$argv[4]]);' "$ACCOUNT" "$PWD_" "$CODE" "$KEY")
TOKEN=$(curl -s -X POST "$BASE/api/admin/login" -H 'Content-Type: application/json' -d "$BODY" \
  | php -r 'echo json_decode(stream_get_contents(STDIN))->data->token ?? "";')
check "管理员真实登录返回 token" "$([ -n "$TOKEN" ] && echo ok)" ok

# 6. 带合法 token 访问受保护接口
if [ -n "$TOKEN" ]; then
  check "受保护接口 (menusList)" "$(curl -s "$BASE/api/admin/menusList" -H "Authori-zation: Bearer $TOKEN" | jstatus)" 200
  # form-builder 生成链路(后端吐 form-create 规则,升 2.1.1 后的行为回归)
  FORM=$(curl -s "$BASE/api/admin/chat/kefu/add" -H "Authori-zation: Bearer $TOKEN")
  check "form-builder 表单接口 (chat/kefu/add)" "$(printf '%s' "$FORM" | jstatus)" 200
  check "form-builder 规则结构(rules 非空且含 type/field)" "$(printf '%s' "$FORM" | php -r '$d=json_decode(stream_get_contents(STDIN)); $r=$d->data->rules ?? []; echo (is_array($r) && count($r)>0 && isset($r[0]->type, $r[0]->field)) ? "ok" : "bad";')" ok
fi

echo "----"
echo "smoke: $pass passed, $fail failed"
exit $fail
