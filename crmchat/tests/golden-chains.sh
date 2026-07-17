#!/bin/bash
# 黄金链路总验收(issue #7):串行编排全部冒烟/E2E 脚本,输出 10 条黄金链路验收矩阵。
# 这是①期验收门禁,也是 ③④② 三期复用的统一回归入口(Spec 0001)。
#
# 用法: tests/golden-chains.sh [BASE_URL]
# 前置: swoole 服务已启动(默认 http://127.0.0.1:20108,必须多进程服务——php -S 会在
#       附件上传处自死锁)、种子库已导入、redis-cli / php CLI / node(≥22,内建 WebSocket)
#       可达应用同一 Redis/MySQL(.env)
# 环境: FULL=1                  追加 ws-smoke 空闲超时断言(约 +65s)
#       SWOOLE_DIRECT           swoole 直连形态标记,默认 1(nginx 入口请置 0,见 issue #25)
#       REQUIRE_CROSS_WORKER=1  跨 worker 门禁(Linux CI;macOS SO_REUSEPORT 单 worker 接管)
#       REDIS_CLI / SMOKE_DB_OK 透传给各子脚本
# 守卫: 各子脚本自带回环白名单与写库守卫;本编排不重复造闸,勿并发运行(共享种子数据)。
set -uo pipefail

BASE=${1:-http://127.0.0.1:20108}
ROOT=$(cd "$(dirname "$0")/.." && pwd)
export SWOOLE_DIRECT=${SWOOLE_DIRECT:-1}
cd "$ROOT"

declare -a NAMES RCS
run_step() { # run_step <名称> <命令...>
  local name=$1; shift
  echo
  echo "===== [$name] $* ====="
  "$@"
  local rc=$?
  NAMES+=("$name"); RCS+=("$rc")
  echo "===== [$name] exit=$rc ====="
  return 0
}

rc_of() { # rc_of <名称> → 0/1(未运行按失败计)
  local i
  for i in "${!NAMES[@]}"; do
    [ "${NAMES[$i]}" = "$1" ] && { echo "${RCS[$i]}"; return; }
  done
  echo 1
}

# APP_TOKEN(eb_application.token_md5)自动获取,供 ws-smoke 用户端与跨连接检查
APP_TOKEN=$(php -r '
$env = [];
foreach (file($argv[1] . "/.env", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (preg_match("/^\s*([A-Z_]+)\s*=\s*\"?([^\"#]*)\"?\s*$/", $line, $m)) $env[$m[1]] = trim($m[2]);
}
$h = $env["HOSTNAME"] ?? "127.0.0.1";
if (!in_array($h, ["127.0.0.1", "localhost", "::1"], true) && getenv("SMOKE_DB_OK") !== "1") exit(2);
$p = $env["PREFIX"] ?? "eb_";
if (!preg_match("/^[A-Za-z0-9_]+$/", $p)) exit(2);
$pdo = new PDO(sprintf("mysql:host=%s;port=%s;dbname=%s;charset=utf8", $h, $env["HOSTPORT"] ?? "3306", $env["DATABASE"] ?? "crmchat"), $env["USERNAME"] ?? "root", $env["PASSWORD"] ?? "");
echo $pdo->query("select token_md5 from {$p}application where is_delete=0 order by id asc limit 1")->fetchColumn() ?: "";
' "$ROOT") || APP_TOKEN=""
[ -z "$APP_TOKEN" ] && echo "WARN  未取到应用 token(eb_application.token_md5),ws-smoke 用户端断言将 SKIP"

run_step smoke-boot   tests/smoke-boot.sh "$BASE"
run_step admin-api    php tests/admin-api-smoke.php "$BASE"
run_step kefu-api     php tests/kefu-api-smoke.php "$BASE"
run_step mobile-api   php tests/mobile-api-smoke.php "$BASE"
run_step ws-smoke     env APP_TOKEN="$APP_TOKEN" node tests/ws-smoke.mjs "$BASE"
run_step golden-ws    node tests/golden-ws.mjs "$BASE"
# ws-kick-test 与主服务互斥(其实例启动清理会清主服务房间集合,自带 fail-closed 守卫),
# 无法进本编排(前面各步都要求主服务在跑):停主服务后单独运行 tests/ws-kick-test.sh。
# 矩阵中如实标 SKIP(–),不冒充通过。
echo; echo "===== [ws-kick] SKIP(与主服务互斥,停主服务后单独运行,见 README) ====="
NAMES+=("ws-kick"); RCS+=("skip")

# ---- 10 条黄金链路验收矩阵 ----
# 链路 ← 贡献脚本:已编排的脚本全部通过才算 ✓;未编排的标 –(SKIP)且不计入通过判定
chain() { # chain <编号与名称> <脚本...>
  local label=$1; shift
  local ok=0 detail=""
  for s in "$@"; do
    local rc; rc=$(rc_of "$s")
    # ${s} 必须带大括号:macOS bash 3.2 会把紧随的多字节符号首字节并入变量名(set -u 下直接炸)
    if [ "$rc" = "skip" ]; then detail="$detail ${s}–"
    elif [ "$rc" = "0" ]; then detail="$detail ${s}✓"
    else detail="$detail ${s}✗"; ok=1
    fi
  done
  printf '%s  %-42s←%s\n' "$([ $ok = 0 ] && echo 'PASS' || echo 'FAIL')" "$label" "$detail"
  [ $ok != 0 ] && CHAIN_FAIL=$((CHAIN_FAIL + 1))
  return 0
}

echo
echo "========== 黄金链路验收矩阵(Spec 0001) =========="
echo "(链路 1 的种子导入与服务拉起为人工前置;– = 未编排,ws-kick 与主服务互斥须停机单独运行;见 tests/README.md)"
CHAIN_FAIL=0
chain "1  种子导入后系统可启动"            smoke-boot
chain "2  管理后台登录 → 首页统计"          smoke-boot admin-api golden-ws
chain "3  管理后台创建/编辑客服账号"        admin-api golden-ws
chain "4  客服端账号密码登录"              kefu-api ws-smoke golden-ws
chain "5  用户发起会话 → 客服实时收到"      ws-smoke golden-ws
chain "6  客服回复文本+图片 → 用户实时收到"  golden-ws
chain "7  会话转接给另一位客服"            kefu-api golden-ws
chain "8  客服使用话术库快捷回复"          kefu-api golden-ws
chain "9  客服给用户加标签/分组/备注"       kefu-api
chain "10 WebSocket 心跳保活与断线重连"     ws-smoke golden-ws ws-kick
echo "===================================================="
if [ "$CHAIN_FAIL" = "0" ]; then
  echo "golden-chains: 10 条黄金链路全绿(踢人路径另行停机单独验证)"
  exit 0
else
  echo "golden-chains: $CHAIN_FAIL 条链路未通过"
  exit 1
fi
