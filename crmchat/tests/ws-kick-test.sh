#!/bin/bash
# 心跳踢人自动化验证:在备用端口以 SWOOLE_PING_TIMEOUT=8000 启动**测试自有**的独立服务实例
# (避开 swoole 60s socket 读超时的遮蔽),断言"静默连接先收到 {\"type\":\"timeout\"} 帧、随后被关闭"。
# 零文件改动、不接管既有服务:环境变量覆盖配置,只终止自己启动的 PID。
# 用法: tests/ws-kick-test.sh [KEFU_ACCOUNT] [KEFU_PWD]
# 前置: 种子库已导入、Redis/MySQL 可达;端口 ${KICK_PORT:-20118} 空闲。仅限本地/CI 使用。
set -euo pipefail

ACCOUNT=${1:-kefu}
PWD_=${2:-admin123}
PORT=${KICK_PORT:-20118}
BASE="http://127.0.0.1:$PORT"
LOG=$(mktemp)
SERVER_PID=""

# 独占/清理保护依赖 lsof 做端口检测:缺失时必须失败关闭,不得静默继续
command -v lsof >/dev/null 2>&1 || { echo "FAIL  缺少依赖 lsof,端口独占检测无法工作"; exit 1; }

cleanup() {
  # 只在本脚本确实启动过实例时清理;端口兜底也只杀验证为本实例进程树的 PID,
  # 绝不按端口无条件杀进程(端口占用而提前退出的路径 SERVER_PID 为空,直接跳过)
  [ -z "$SERVER_PID" ] && return 0
  kill -0 "$SERVER_PID" 2>/dev/null && kill "$SERVER_PID" 2>/dev/null || true
  for i in 1 2 3 4 5; do
    PIDS=$(lsof -tiTCP:"$PORT" -sTCP:LISTEN 2>/dev/null || true)
    [ -z "$PIDS" ] && return 0
    for P in $PIDS; do
      PP=$(ps -o ppid= -p "$P" 2>/dev/null | tr -d ' ') || true
      if [ "$P" = "$SERVER_PID" ] || [ "$PP" = "$SERVER_PID" ]; then
        kill "$P" 2>/dev/null || true
      fi
    done
    sleep 1
  done
  for P in $(lsof -tiTCP:"$PORT" -sTCP:LISTEN 2>/dev/null || true); do
    PP=$(ps -o ppid= -p "$P" 2>/dev/null | tr -d ' ') || true
    if [ "$P" = "$SERVER_PID" ] || [ "$PP" = "$SERVER_PID" ]; then
      kill -9 "$P" 2>/dev/null || true
    fi
  done
}
trap cleanup EXIT

if [ -n "$(lsof -tiTCP:$PORT -sTCP:LISTEN 2>/dev/null)" ]; then
  echo "FAIL  端口 $PORT 已被占用,请换 KICK_PORT"; exit 1
fi

# 独占运行:本测试与主服务共享 Redis/MySQL 的可变状态(启动清房间集合、
# 关闭改客服在线状态),必须在主服务停止时运行,防止污染其连接状态
MAIN_PORT=${MAIN_PORT:-20108}
if [ -n "$(lsof -tiTCP:$MAIN_PORT -sTCP:LISTEN 2>/dev/null)" ]; then
  echo "FAIL  主服务(端口 $MAIN_PORT)正在运行 —— 本测试会清除其房间集合并改写在线状态,请先停止主服务"
  exit 1
fi

# think Env 读系统环境变量需 PHP_ 前缀(vendor think\Env::getEnv);
# PHP_REDIS_SELECT=15:即使独占检查被绕过,Redis 键(房间/fd/ping)也隔离在独立 DB
PHP_SWOOLE_PORT=$PORT PHP_SWOOLE_PING_TIMEOUT=8000 PHP_SWOOLE_NODE_ID=kicktest \
  PHP_SWOOLE_WORKER_NUM=2 PHP_REDIS_SELECT=${KICK_REDIS_DB:-15} \
  php think swoole > "$LOG" 2>&1 &
SERVER_PID=$!

READY=0
for i in $(seq 1 20); do
  kill -0 "$SERVER_PID" 2>/dev/null || { echo "FAIL  测试实例退出"; tail -5 "$LOG"; exit 1; }
  curl -s -m 1 -o /dev/null "$BASE/api/admin/login/info" && { READY=1; break; }
  sleep 1
done
if [ "$READY" != "1" ]; then
  echo "FAIL  测试实例 20s 未在端口 $PORT 就绪(注意 env 覆盖是否生效)"; tail -5 "$LOG"; exit 1
fi
# 身份验证:端口监听者必须属于本测试实例的进程树(pid 即 SERVER_PID 或其直接子进程),
# 防止端口竞态下把他人服务误认为测试实例
for LPID in $(lsof -tiTCP:"$PORT" -sTCP:LISTEN | sort -u); do
  LPPID=$(ps -o ppid= -p "$LPID" | tr -d ' ')
  if [ "$LPID" != "$SERVER_PID" ] && [ "$LPPID" != "$SERVER_PID" ]; then
    echo "FAIL  端口 $PORT 的监听进程 $LPID(父 $LPPID)不属于本测试实例($SERVER_PID)"; exit 1
  fi
done

node - "$BASE" "$ACCOUNT" "$PWD_" <<'EOF'
const [BASE, ACCOUNT, PWD] = process.argv.slice(2);
const login = await fetch(`${BASE}/api/kefu/login`, {
  method: 'POST', headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({ account: ACCOUNT, password: PWD }),
}).then(r => r.json());
if (login.status !== 200) { console.log('FAIL  kefu 登录失败'); process.exit(1); }
const ws = new WebSocket(`${BASE.replace(/^http/, 'ws')}/?type=kefu&token=${encodeURIComponent(login.data.token)}&form_type=1`);
let gotTimeout = false;
const t0 = Date.now();
ws.addEventListener('message', ev => {
  const m = JSON.parse(ev.data);
  if (m.type === 'timeout') gotTimeout = true;
});
ws.addEventListener('close', () => {
  const secs = ((Date.now() - t0) / 1000).toFixed(1);
  if (gotTimeout && secs > 7 && secs < 15) {
    console.log(`PASS  收到 {type:timeout} 帧且 ${secs}s 被断开(踢人定时器路径)`);
    process.exit(0);
  }
  console.log(`FAIL  gotTimeout=${gotTimeout} closedAt=${secs}s(期望 8~11.5s 收到 timeout 帧后断开)`);
  process.exit(1);
});
setTimeout(() => { console.log('FAIL  20s 内未断开'); process.exit(1); }, 20000);
EOF
RESULT=$?
echo "----"
[ $RESULT -eq 0 ] && echo "ws-kick-test: passed(独立实例已停止,主服务未受影响)" || echo "ws-kick-test: FAILED"
exit $RESULT
