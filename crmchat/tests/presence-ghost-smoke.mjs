#!/usr/bin/env node
// 幽灵离线守卫回归(④-④ #83,出处 #49/#58):客服多设备/刷新重连场景下,断开其中一条连接
// 不应把该客服误置离线——旧写法 close() 无条件把 online 置 0,不检查该 uid 是否还有其它
// 存活 fd,导致"实连却显示离线",新消息据此被 authTransfer 从在场客服转走。
//
// 用法: node tests/presence-ghost-smoke.mjs [BASE] [KEFU_ACCOUNT] [KEFU_PWD]
// 前置: swoole 服务已启动,种子库已导入;mysql/redis-cli 可用且与应用连同一库
//
// 覆盖:
//  - #49 close() 幽灵离线守卫:两条连接共享同一客服账号(同一 token 开两个 WS,服务端不限制
//    一 token 一连接——与 authLogin 每次登录覆盖 client_id、JWT 不可吊销的既有设计一致,
//    见 issue #37),关掉其中一条后 chat_service.online 应仍为 1;两条都关掉后才应归 0。
//  - #49 复审:守卫判定"还有其它存活连接、不下线"时,广播给其它客服的 user_online 也不应
//    再声称该用户已离线(原写法广播跟在守卫外无条件发,直接抵消守卫效果)——用连接 B 自己
//    作观察者断言收不到这条错误广播。
//  - #84(④-⑤,出处 #47)WS 显式登出补齐完整重置:客服以 is_app=1+client_id 登录后,通过
//    WS 'logout' 事件(而非 HTTP /kefu/user/logout)登出,断言 chat_service 的 online/client_id/
//    is_app/is_backstage 与 chat_user.online 均清零——原写法 WS 侧登出只清了
//    chat_service.online,其余字段永久残留,是幽灵在线根因之一。
//
// 未覆盖(留给 code review):
//  - Room::delRepeatUidFd 与 Manager 侧 _ws_<type><uid> 集合同步的改动已撤回——cc-review 复审
//    发现其触发条件依赖 Room `$type` 属性一个与本票无关的既有竞态(实测同一进程内连续两次同
//    账号连接,该属性状态不总是确定),留待后续票单独处理。
//  - 心跳超时不再被当作"client_id 已失效"的证据(cc-review 复审推翻了这个设计:心跳静默不等于
//    推送令牌失效,且默认 60s ping_timeout 下心跳超时定时器本身大概率被 swoole 协程 socket 自身
//    的 60s recv() 超时抢先触发,见 Manager::startPingTimer 注释——8s 短超时测试实例才能绕开这个
//    竞争,不代表默认配置下真的会触发)。client_id 现在只在显式登出时清空,见本文件的登出断言。
//  - BaseHandler::chat() 的兜底分支修正(#84,online 卡 1 但无 client_id 时改判 authTransfer 而非
//    静默丢消息,以及 authTransfer 候选池排除幽灵客服自己)未覆盖:需要"客服 online=1 但无存活
//    fd 也无 client_id 且不在当前会话、且另有一个真实在线客服可接收转接"这组合态,搭建成本高于
//    其单独价值,留给 code review。

const BASE = process.argv[2] || 'http://127.0.0.1:20108';
const ACCOUNT = process.argv[3] || 'kefu';
const PWD = process.argv[4] || 'admin123';
const WS_BASE = BASE.replace(/^http/, 'ws');

{
  const u = new URL(BASE);
  const loopback = ['127.0.0.1', 'localhost', '[::1]'];
  if (u.protocol !== 'http:' || u.username || u.password || !loopback.includes(u.hostname === '::1' ? '[::1]' : u.hostname)) {
    console.error(`拒绝执行:BASE=${BASE} 未通过本地回环白名单`);
    process.exit(2);
  }
}

const { execSync } = await import('node:child_process');
const { readFileSync } = await import('node:fs');

const envText = readFileSync(new URL('../.env', import.meta.url), 'utf8');
const env = {};
for (const line of envText.split('\n')) {
  const m = line.match(/^\s*([A-Z_]+)\s*=\s*"?([^"#]*)"?\s*$/);
  if (m) env[m[1]] = m[2].trim();
}
const dbHost = env.HOSTNAME || '127.0.0.1';
if (!['127.0.0.1', 'localhost', '::1'].includes(dbHost) && process.env.SMOKE_DB_OK !== '1') {
  console.error(`拒绝执行:.env 数据库主机 ${dbHost} 非本地回环`);
  process.exit(2);
}
const PREFIX = env.PREFIX || 'eb_';
if (!/^[A-Za-z0-9_]+$/.test(PREFIX)) { console.error(`非法表前缀:${PREFIX}`); process.exit(2); }

const mysql = (sql) => execSync(
  `mysql -h${dbHost} -P${env.HOSTPORT || 3306} -u${env.USERNAME || 'root'} ${env.PASSWORD ? `-p${env.PASSWORD}` : ''} -N -B ${env.DATABASE || 'crmchat'} -e ${JSON.stringify(sql)} 2>/dev/null`,
  { encoding: 'utf8' }
).trim();
const REDIS_CLI = process.env.REDIS_CLI || 'redis-cli';
const redis = (cmd) => execSync(`${REDIS_CLI} ${cmd}`, { encoding: 'utf8' }).trim();
const setMembers = (key) => new Set(redis(`smembers ${key}`).split('\n').filter(Boolean));

let pass = 0, fail = 0;
const check = (name, ok, extra = '') => {
  if (ok) { pass++; console.log(`PASS  ${name}`); }
  else { fail++; console.log(`FAIL  ${name}${extra ? ' (' + extra + ')' : ''}`); }
};

const withTimeout = (p, ms, label) =>
  Promise.race([p, new Promise((_, rej) => setTimeout(() => rej(new Error(`timeout: ${label}`)), ms))]);

function connect(url, ms = 5000) {
  const ws = new WebSocket(url);
  const queue = [];
  const waiters = [];
  ws.addEventListener('message', (ev) => {
    const msg = JSON.parse(ev.data);
    const i = waiters.findIndex(w => w.match(msg));
    if (i >= 0) waiters.splice(i, 1)[0].resolve(msg);
    else queue.push(msg);
  });
  const box = {
    next(match, waitMs, label) {
      const hit = queue.findIndex(match);
      if (hit >= 0) return Promise.resolve(queue.splice(hit, 1)[0]);
      return withTimeout(new Promise((resolve) => waiters.push({ match, resolve })), waitMs, label);
    },
  };
  return withTimeout(new Promise((res, rej) => {
    ws.addEventListener('open', () => res({ ws, box }));
    ws.addEventListener('error', () => rej(new Error('connect failed')));
  }), ms, 'connect').then(r => { r.box = box; return r; });
}

const loginRes = await fetch(`${BASE}/api/kefu/login`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({ account: ACCOUNT, password: PWD }),
}).then(r => r.json());
check('kefu HTTP 登录返回 token', loginRes.status === 200 && !!loginRes.data?.token, loginRes.msg);
const token = loginRes.data?.token ?? '';
const kefuUserId = mysql(`select user_id from ${PREFIX}chat_service where account='${ACCOUNT}'`);
check('查得种子客服 user_id', /^\d+$/.test(kefuUserId), kefuUserId);

// 连接 A、B:同一 token 开两条独立 WS(服务端不限制一 token 一连接,见文件头注释)
const { ws: wsA } = await connect(`${WS_BASE}/?type=kefu&token=${encodeURIComponent(token)}&form_type=1`);
const { ws: wsB, box: boxB } = await connect(`${WS_BASE}/?type=kefu&token=${encodeURIComponent(token)}&form_type=1`);
check('两条连接均建立成功', wsA.readyState === WebSocket.OPEN && wsB.readyState === WebSocket.OPEN);

await new Promise(r => setTimeout(r, 300)); // 等 onOpen 落库(login 写 online=1)完成
check('两条连接就绪后 online=1', mysql(`select online from ${PREFIX}chat_service where account='${ACCOUNT}'`) === '1');
const fdsAfterBothOpen = setMembers(`_ws_kefu${kefuUserId}`);
check('_ws_kefu<uid> 集合含 2 条 fd(多设备已注册)', fdsAfterBothOpen.size === 2, `size=${fdsAfterBothOpen.size}`);

// 关闭 A,B 仍在线 —— 幽灵离线守卫应阻止把该客服整体置离线;close() 内部有 150ms 让出协程窗口
// (收窄新连接注册竞态),等待时间需盖过它 + 落库耗时
wsA.close();
await new Promise(r => setTimeout(r, 900));

check(
  '关闭其中一条连接后 chat_service.online 仍为 1(#49 幽灵离线守卫)',
  mysql(`select online from ${PREFIX}chat_service where account='${ACCOUNT}'`) === '1'
);
check('_ws_kefu<uid> 集合剩 1 条 fd(A 已自然清出)', setMembers(`_ws_kefu${kefuUserId}`).size === 1);
const strayOffline = await boxB.next(
  m => m.type === 'user_online' && Number(m.data?.user_id) === Number(kefuUserId) && m.data?.online === 0,
  300, 'stray offline broadcast'
).then(() => true).catch(() => false);
check('守卫跳过下线时,B 未收到该客服的错误 user_online:offline 广播(#49 复审)', !strayOffline);

// 关闭 B,此时真的没有存活连接了 —— 应正常置离线,证明守卫不是"永不下线"
wsB.close();
await new Promise(r => setTimeout(r, 500));
check(
  '两条连接都关闭后 chat_service.online 归 0(守卫不阻止真实下线)',
  mysql(`select online from ${PREFIX}chat_service where account='${ACCOUNT}'`) === '0'
);

// ============================= #84(出处 #47):WS 显式登出完整重置 =============================
// 先种一行 online=1 的 record(KefuHandler::logout 按 to_user_id=<kefuUserId> 更新的那一行,
// 即客户视角下这位客服的会话摘要行),严格断言归 0——避免"表里本来就没这行,查询返回空
// 字符串"这种假阳性掩盖 record 更新真的没生效
const recordSeedCustomerId = 930000000 + Math.floor(Math.random() * 9999999);
const recordSeedAppId = 'presence-ghost-seed';
const deleteRecordSeed = () => mysql(`delete from ${PREFIX}chat_service_record where appid='${recordSeedAppId}' and user_id=${recordSeedCustomerId} and to_user_id=${kefuUserId}`);
deleteRecordSeed();
mysql(`insert into ${PREFIX}chat_service_record (appid,user_id,to_user_id,nickname,avatar,is_tourist,online,type,add_time,update_time,mssage_num,message,message_type) values ('${recordSeedAppId}',${recordSeedCustomerId},${kefuUserId},'','',0,1,0,${Math.floor(Date.now() / 1000)},${Math.floor(Date.now() / 1000)},0,'__seed__',0)`);

// try/finally(#84 三次复审):断言失败或连接异常都不应该漏清这行种子数据——原写法清理语句在
// 最后一行,前面任何一步抛出都会跳过它,重复失败会在库里越积越多
let wsC = null;
try {
  const isAppLoginRes = await fetch(`${BASE}/api/kefu/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ account: ACCOUNT, password: PWD, is_app: 1, client_id: 'presence-ghost-smoke-token' }),
  }).then(r => r.json());
  check('is_app 登录返回 token', isAppLoginRes.status === 200 && !!isAppLoginRes.data?.token, isAppLoginRes.msg);
  const isAppToken = isAppLoginRes.data?.token ?? '';
  await new Promise(r => setTimeout(r, 300));
  check(
    'is_app 登录后 client_id/is_app 已落库',
    mysql(`select is_app from ${PREFIX}chat_service where account='${ACCOUNT}'`) === '1'
    && mysql(`select client_id from ${PREFIX}chat_service where account='${ACCOUNT}'`) === 'presence-ghost-smoke-token'
  );
  ({ ws: wsC } = await connect(`${WS_BASE}/?type=kefu&token=${encodeURIComponent(isAppToken)}&form_type=1`));
  await new Promise(r => setTimeout(r, 300));
  check(
    'is_app 登录后 chat_user.online 也已置 1(前置条件)',
    mysql(`select online from ${PREFIX}chat_user where id=${kefuUserId}`) === '1'
  );
  // logout 事件的 'online' 广播 exclude 了发送者自身的 fd(KefuHandler::logout 的 pushing 第四参),
  // 不给等直接回执,固定等一段处理时间后直接查库更可靠
  wsC.send(JSON.stringify({ type: 'logout' }));
  await new Promise(r => setTimeout(r, 500));
  const chatService = {
    is_app: mysql(`select is_app from ${PREFIX}chat_service where account='${ACCOUNT}'`),
    client_id: mysql(`select client_id from ${PREFIX}chat_service where account='${ACCOUNT}'`),
    is_backstage: mysql(`select is_backstage from ${PREFIX}chat_service where account='${ACCOUNT}'`),
    online: mysql(`select online from ${PREFIX}chat_service where account='${ACCOUNT}'`),
  };
  const chatUserOnline = mysql(`select online from ${PREFIX}chat_user where id=${kefuUserId}`);
  const recordOnline = mysql(`select online from ${PREFIX}chat_service_record where appid='${recordSeedAppId}' and user_id=${recordSeedCustomerId} and to_user_id=${kefuUserId}`);
  check(
    'WS logout 事件后 chat_service 的 online/client_id/is_app/is_backstage 均清零(#84,fullLogout)',
    chatService.is_app === '0' && chatService.client_id === '' && chatService.is_backstage === '0' && chatService.online === '0',
    JSON.stringify(chatService)
  );
  check('WS logout 事件后 chat_user.online 归 0(#84 复审)', chatUserOnline === '0', chatUserOnline);
  check('WS logout 事件后 chat_service_record.online 归 0(#84 复审,种子行严格断言)', recordOnline === '0', recordOnline);
} finally {
  // 嵌套 try/finally:DB 清理本身抛错也不能吞掉 wsC.close()(#84 复审)
  try { deleteRecordSeed(); } finally { wsC?.close(); }
}

console.log('----');
console.log(`presence-ghost-smoke: ${pass} passed, ${fail} failed`);
process.exit(fail > 0 ? 1 : 0);
