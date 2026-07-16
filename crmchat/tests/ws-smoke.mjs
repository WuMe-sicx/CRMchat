#!/usr/bin/env node
// WebSocket 冒烟检查:think-swoole 4 迁移后连接/登录/心跳/协议格式/跨连接推送
// 覆盖黄金链路 10(心跳)与 5 的核心(用户发起会话 → 客服实时收到,跨 worker ipc 投递)
//
// 用法: node tests/ws-smoke.mjs [BASE] [KEFU_ACCOUNT] [KEFU_PWD]
// 环境: APP_TOKEN=<eb_application.token_md5>  提供后启用用户端与跨连接检查
//       FULL=1                                 追加心跳踢人检查(约 65 秒)
// 前置: swoole 服务已启动(php think swoole),种子库已导入;
//       APP_TOKEN 对应的应用 token 必须是当前 APP_KEY 加密的(换过 APP_KEY 需重新生成)
//
// 协议冻结断言:服务端登录推送先 {type:'ping',data:{now}} 后 {type:'success',status:200,data};
// 客户端 {"type":"ping"} 得 ping 回包;超时踢人推 {"type":"timeout"} 后断开

const BASE = process.argv[2] || 'http://127.0.0.1:20108';
const ACCOUNT = process.argv[3] || 'kefu';
const PWD = process.argv[4] || 'admin123';
const APP_TOKEN = process.env.APP_TOKEN || '';
const FULL = process.env.FULL === '1';
const WS_BASE = BASE.replace(/^http/, 'ws');

// 仅限本地回环:本脚本发送真实凭据并写入聊天数据(uid=990001 的测试用户与消息),
// 严格解析 URL 并白名单校验,拒绝 userinfo 与非回环 host
{
  const u = new URL(BASE);
  const loopback = ['127.0.0.1', 'localhost', '[::1]'];
  if (u.protocol !== 'http:' || u.username || u.password || !loopback.includes(u.hostname === '::1' ? '[::1]' : u.hostname)) {
    console.error(`拒绝执行:BASE=${BASE} 未通过本地回环白名单(脚本会发送凭据并写入种子库数据,仅限本地冒烟)`);
    process.exit(2);
  }
}

let pass = 0, fail = 0, skip = 0;
const check = (name, ok, extra = '') => {
  if (ok) { pass++; console.log(`PASS  ${name}`); }
  else { fail++; console.log(`FAIL  ${name}${extra ? ' (' + extra + ')' : ''}`); }
};
const skipped = (name, why) => { skip++; console.log(`SKIP  ${name} (${why})`); };

const withTimeout = (p, ms, label) =>
  Promise.race([p, new Promise((_, rej) => setTimeout(() => rej(new Error(`timeout: ${label}`)), ms))]);

// 事件驱动收件箱:支持"等待满足条件的下一条消息";arrivals 保留原始到达序列(顺序断言用)
function inbox(ws) {
  const queue = [];
  const waiters = [];
  const arrivals = [];
  ws.addEventListener('message', (ev) => {
    const msg = JSON.parse(ev.data);
    arrivals.push(msg);
    const i = waiters.findIndex(w => w.match(msg));
    if (i >= 0) waiters.splice(i, 1)[0].resolve(msg);
    else queue.push(msg);
  });
  return {
    arrivals,
    next(match, ms, label) {
      const hit = queue.findIndex(match);
      if (hit >= 0) return Promise.resolve(queue.splice(hit, 1)[0]);
      return withTimeout(new Promise((resolve) => waiters.push({ match, resolve })), ms, label);
    },
  };
}

function connect(url, ms = 5000) {
  const ws = new WebSocket(url);
  const box = inbox(ws);
  return withTimeout(new Promise((res, rej) => {
    ws.addEventListener('open', () => res({ ws, box }));
    ws.addEventListener('error', () => rej(new Error('connect failed')));
  }), ms, 'connect');
}

// ---- 1. 客服端:HTTP 登录 → WS 握手 → 协议断言 ----
const loginRes = await fetch(`${BASE}/api/kefu/login`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({ account: ACCOUNT, password: PWD }),
}).then(r => r.json());
check('kefu HTTP 登录返回 token', loginRes.status === 200 && !!loginRes.data?.token, loginRes.msg);
const token = loginRes.data?.token ?? '';

// 连接前快照 _ws_kefu1 集合,连接后取差集 —— 精确绑定"本脚本这条 socket"的连接标识,
// 不受集合中历史残留成员或 SMEMBERS 顺序影响
const { execSync } = await import('node:child_process');
const redis = (cmd) => execSync(`redis-cli ${cmd}`, { encoding: 'utf8' }).trim();
const setMembers = (key) => new Set(redis(`smembers ${key}`).split('\n').filter(Boolean));
const diffNew = (before, after) => [...after].filter(x => !before.has(x));
const kefuSetBefore = setMembers('_ws_kefu1');

const { ws: kefuWs, box: kefuBox } = await connect(`${WS_BASE}/?type=kefu&token=${encodeURIComponent(token)}&form_type=1`);
check('WS 连接建立(type=kefu)', true);

const helloPing = await kefuBox.next(m => m.type === 'ping', 5000, 'login ping');
check('登录推送 ping 包 {type,data.now}', typeof helloPing?.data?.now === 'number', JSON.stringify(helloPing));
const helloOk = await kefuBox.next(m => m.type === 'success', 5000, 'login success');
// 逐字段断言(协议冻结基线:v3 时的 kefu 登录 success 包)——顶层与 data 键集精确匹配
check('success 包字段集 {type,status,data:{uid,online,appid}} 精确匹配',
  helloOk?.type === 'success' && helloOk?.status === 200
  && typeof helloOk?.data?.uid === 'number' && typeof helloOk?.data?.online === 'number'
  && typeof helloOk?.data?.appid === 'string'
  && Object.keys(helloOk).sort().join(',') === 'data,status,type'
  && Object.keys(helloOk.data).sort().join(',') === 'appid,online,uid',
  JSON.stringify(helloOk)?.slice(0, 160));
// 到达顺序断言:登录后前两条必须依次为 ping、success(v3 onOpen 的发送次序)
check('登录推送到达顺序 ping → success',
  kefuBox.arrivals[0]?.type === 'ping' && kefuBox.arrivals[1]?.type === 'success',
  kefuBox.arrivals.slice(0, 2).map(m => m.type).join(','));

const pong = kefuBox.next(m => m.type === 'ping', 5000, 'pong');
kefuWs.send(JSON.stringify({ type: 'ping' }));
check('客户端 ping 得到回包', typeof (await pong)?.data?.now === 'number');

const echo = kefuBox.next(m => m.type === 'success' && m.data?.hello === 'tp8', 5000, 'test echo');
kefuWs.send(JSON.stringify({ type: 'test', data: { hello: 'tp8' } }));
check('test 事件回显(事件分发链路)', (await echo)?.status === 200);

// ---- 2. 负向:无 token 握手被关闭 ----
{
  const badWs = new WebSocket(`${WS_BASE}/?type=kefu`);
  const closed = await withTimeout(new Promise((resolve) => {
    badWs.addEventListener('close', () => resolve(true));
    badWs.addEventListener('message', () => resolve(false));
  }), 5000, 'reject no-token').catch(() => false);
  check('无 token 连接被服务端关闭且无消息下发', closed === true);
}

// ---- 3. 用户端 + 跨 worker 推送(黄金链路 5 核心)----
// 确定性跨 worker:经本地 redis 读出双方连接标识 "{node}.{worker}.{fd}",
// 若同 worker 则重连用户端直至落到不同 worker,再做聊天推送断言(强制走 ipc 分支)
if (!APP_TOKEN && process.env.REQUIRE_CROSS_WORKER === '1') {
  // 发布门禁模式下必需依赖缺失 = 失败关闭,不允许静默 SKIP 绕过
  check('REQUIRE_CROSS_WORKER=1 需要 APP_TOKEN', false, '未提供 APP_TOKEN,门禁零覆盖');
} else if (!APP_TOKEN) {
  skipped('用户端登录/注册/聊天与跨连接推送', '未提供 APP_TOKEN 环境变量');
} else {
  const workerOf = (id) => id.split('.')[1];
  const kefuNew = diffNew(kefuSetBefore, setMembers('_ws_kefu1'));
  const kefuConnId = kefuNew.length === 1 ? kefuNew[0] : '';
  check('kefu 连接标识经差集精确绑定({node}.{worker}.{fd})', /^[^.]+\.\d+\.\d+$/.test(kefuConnId), `新增成员=${JSON.stringify(kefuNew)}`);

  let userWs, userBox, userConnId = '', chatUserId = 0;
  // 尝试让用户端落到与客服不同的 worker;macOS 的 SO_REUSEPORT 为末位绑定独占
  // (全部连接进同一 worker),此时如实 SKIP 而非假装通过 —— Linux 内核均衡下可确定性达成。
  // 用户连接标识同样经"连接前快照 → 差集唯一新增"精确绑定到本 socket
  for (let attempt = 1; attempt <= 8; attempt++) {
    const userSetBefore = chatUserId ? setMembers(`_ws_user${chatUserId}`) : null;
    ({ ws: userWs, box: userBox } = await connect(`${WS_BASE}/?type=user&token=${encodeURIComponent(APP_TOKEN)}&form_type=2`));
    const uHello = await userBox.next(m => m.type === 'success', 5000, 'user login success');
    if (attempt === 1) {
      check('用户端(游客)握手成功且返回 appid', uHello?.status === 200 && !!uHello?.data?.appid, JSON.stringify(uHello)?.slice(0, 120));
    }
    const onlineNotice = kefuBox.next(m => m.type === 'user_online' && m.data?.online === 1, 8000, 'user_online broadcast').catch(() => null);
    const uReg = userBox.next(m => m.type === 'user', 5000, 'user register ack').catch(() => null);
    userWs.send(JSON.stringify({ type: 'user', data: { uid: 990001, nickname: '冒烟用户', avatar: '', type: 0 } }));
    const regAck = await uReg;
    const notice = await onlineNotice;
    if (attempt === 1) {
      check('用户注册回执 {type:user,status:200}', regAck?.status === 200);
      check('客服端实时收到 user_online 广播(跨连接推送)', !!notice, '未收到');
    }
    chatUserId = notice?.data?.user_id ?? chatUserId;
    if (chatUserId) {
      const after = setMembers(`_ws_user${chatUserId}`);
      // 注册时 delRepeatUidFd 会移除同 uid 旧 fd,此刻集合应恰含本连接一个成员;
      // 若有快照则用差集,否则要求唯一成员
      const fresh = userSetBefore ? diffNew(userSetBefore, after) : [...after];
      userConnId = fresh.length === 1 ? fresh[0] : '';
    }
    if (userConnId && workerOf(userConnId) !== workerOf(kefuConnId)) break;
    if (attempt < 8) { userWs.close(); await new Promise(r => setTimeout(r, 300)); }
  }
  check('user 连接标识经差集/唯一成员精确绑定', /^[^.]+\.\d+\.\d+$/.test(userConnId), userConnId || '绑定失败');
  const crossWorker = !!userConnId && workerOf(userConnId) !== workerOf(kefuConnId);
  if (crossWorker) {
    check('用户/客服连接位于不同 worker(强制跨 worker ipc)', true, `kefu=${kefuConnId} user=${userConnId}`);
  } else if (process.env.REQUIRE_CROSS_WORKER === '1') {
    // 发布门禁模式(Linux CI):必须实际命中跨 worker,未达成即失败关闭
    check('用户/客服连接位于不同 worker(REQUIRE_CROSS_WORKER=1 门禁)', false, `kefu=${kefuConnId} user=${userConnId}`);
  } else {
    skipped('用户/客服连接位于不同 worker(强制跨 worker ipc)',
      `平台连接分配未产生跨 worker(kefu=${kefuConnId} user=${userConnId};macOS SO_REUSEPORT 单 worker 接管,Linux CI 请以 REQUIRE_CROSS_WORKER=1 运行)`);
  }

  // 用户发消息给客服(to_user_id=1 为种子客服的聊天用户 id)→ 客服收到未读数或消息推送
  const kefuRecv = kefuBox.next(m => ['mssage_num', 'reply', 'chat'].includes(m.type), 8000, 'kefu chat notice').catch(() => null);
  const uChat = userBox.next(m => m.type === 'chat', 8000, 'user chat ack').catch(() => null);
  userWs.send(JSON.stringify({ type: 'chat', data: { to_user_id: 1, type: 1, msn: 'hello tp8' } }));
  const chatAck = await uChat;
  check('用户端收到 chat 回执(消息落库)', !!chatAck && !!chatAck?.data?.msn, JSON.stringify(chatAck)?.slice(0, 140));
  const kefuMsg = await kefuRecv;
  check(`客服端实时收到用户消息通知(黄金链路 5${crossWorker ? ',跨 worker ipc' : ',同 worker'})`, !!kefuMsg, '未收到');
  userWs.close();
}

// ---- 4. 空闲连接超时断开(FULL=1 时执行,约 65 秒)----
// 60s 配置下空闲连接由 swoole 协程 socket 的 60s 读超时断开(60.0s,无 timeout 包);
// 应用层踢人定时器(61.5s 才轮到)只在 ping_timeout < 60s 时先触发,其路径已由
// 短超时配置单独验证。此处按真实行为断言:空闲约 60s 内被服务端断开。
if (!FULL) {
  skipped('空闲超时断开(约 60s)', '未设置 FULL=1');
} else {
  const { ws: idleWs, box: idleBox } = await connect(`${WS_BASE}/?type=kefu&token=${encodeURIComponent(token)}&form_type=1`);
  await idleBox.next(m => m.type === 'success', 5000, 'idle login');
  const t0 = Date.now();
  idleBox.next(m => m.type === 'timeout', 70000, 'timeout frame').then(
    () => console.log('INFO  收到应用层 timeout 包(ping_timeout < socket 读超时的配置)'),
    () => {},
  );
  const closedAt = await withTimeout(new Promise((resolve) => {
    idleWs.addEventListener('close', () => resolve((Date.now() - t0) / 1000));
  }), 75000, 'idle close').catch(() => null);
  check('空闲连接约 60s 被服务端断开', closedAt !== null && closedAt > 50 && closedAt < 70, `closedAt=${closedAt}s`);
}

kefuWs.close();
console.log('----');
console.log(`ws-smoke: ${pass} passed, ${fail} failed, ${skip} skipped`);
process.exit(fail > 0 ? 1 : 0);
