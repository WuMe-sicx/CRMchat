#!/usr/bin/env node
// 黄金链路实时面 E2E(issue #7):在 HTTP API 与 WebSocket 两条冻结协议接缝(ADR-0002)上,
// 用一条真实业务流覆盖 ws-smoke/api-smoke 未覆盖的链路缺口:
//   链路 2  管理后台登录 → 首页统计(GET admin/chart)
//   链路 3  管理后台创建/编辑客服 B(且 B 账号能真实登录,闭环到链路 4)
//   链路 4  客服账号密码登录(HTTP JWT + WS 握手,A/B 双客服)
//   链路 5  用户发起会话 → 客服 A 实时收到 reply(A 已 to_chat 绑定,比 ws-smoke 的
//           mssage_num 兜底断言更强)
//   链路 6  客服回复 → 用户实时收到:文本 + 图片(图片先经 POST kefu/upload 本地上传)
//   链路 7  会话转接:HTTP POST service/transfer → 客服 B 实时收 {type:transfer},
//           用户实时收 {type:to_transfer}(SwooleTaskService HTTP 上下文跨进程推送)
//   链路 8  话术库:创建分类+话术 → 列表可见 → 以话术内容快捷回复 → 用户实时收到
//   链路 10 断线重连:客服 A 断开后原 token 重连,登录推送与心跳恢复
// (链路 1/9 与三组 API 全路由由 golden-chains.sh 编排的既有冒烟覆盖;心跳踢人由 ws-kick-test)
//
// 用法: node tests/golden-ws.mjs [BASE] [ADMIN_ACCOUNT] [ADMIN_PWD] [KEFU_ACCOUNT] [KEFU_PWD]
// 前置: swoole 服务已启动(必须多进程服务,php -S 会在上传处自死锁)、种子库已导入、
//       redis-cli 与 php CLI 可达应用同一 Redis/MySQL(.env)
// 守卫: BASE 与 .env 数据库主机均须本地回环(SMOKE_DB_OK=1 放行远程库);
//       不做单实例锁,勿与其他冒烟并发运行(golden-chains.sh 串行编排)
//
// 种子与零残留策略(先例:kefu-api-smoke):
//  - 客服 B 经管理后台 API 创建(账号前缀 gckf + 随机,即链路 3 本体),清理时先走
//    DELETE admin/chat/kefu/:id(只删 chat_service 行,存量语义),chat_user 行经 php PDO 补删;
//  - 测试用户经 WS user 事件注册(固定 uid 990002,appid-uid 有 86400s Redis 缓存,
//    注册前后都清该键),清理时 PUT kefu/user/status/:id(拉黑,存量行为删 chat_user、
//    双向 service_record 与 to_user_id 侧消息),用户发出侧消息行经 php PDO 补删;
//  - 话术/分类自建自删;上传附件按响应 name 删行 + 删物理文件(realpath 限定 public/uploads);
//  - 转接写入的 auxiliary 行(binding_id=用户,relation_id=客服 B)拉黑不级联,php PDO 补删并复核;
//  - Redis:JWT 令牌桶(*md5(token) ×3)、appid-uid 用户缓存精确删除;start_uploads 计数
//    属种子客服 A 的既有状态,上传前快照(值+TTL)、清理时精确还原;
//    captcha_record 键 TTL 自愈不删(admin-api-smoke 先例);
//  - 真实 admin 的 system_log 行、种子客服 A 的运营态字段(ip/online/is_backstage/update_time
//    随真实登录改写)为运营自愈数据,不快照还原(smoke-boot/ws-smoke 先例);
//  - 每类写入在动手前先登记按标记清扫的兜底清理(kefu-api-smoke 先例),拿到 id 后再登记
//    精确的 API 清理;上传附件行按「响应 name ∪ att_id 水位」定位,磁盘按
//    store/comment + thumb_water 文件树差集清理(先例 mobile-api-smoke)——响应丢失、
//    落盘后 DB 写失败、缩略/水印派生文件均能兜底;SIGKILL 级强杀快照随进程丢失,
//    仍需按日志人工清理(README 已记);
//  - 历史强杀残留(gckf% 客服、goldchain% 标记行)在预飞行按标记清扫;测试 uid 被非本
//    harness 数据占用时失败关闭,绝不删除无标记行;
//  - 清理栈 LIFO,主流程异常仍执行,每条限时校验结果,失败计入退出码。

import { execFileSync, execSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { dirname } from 'node:path';

const BASE = process.argv[2] || 'http://127.0.0.1:20108';
const ADMIN_ACCOUNT = process.argv[3] || 'admin';
const ADMIN_PWD = process.argv[4] || 'admin123';
const KEFU_ACCOUNT = process.argv[5] || 'kefu';
const KEFU_PWD = process.argv[6] || 'admin123';
const WS_BASE = BASE.replace(/^http/, 'ws');
const ROOT = dirname(dirname(fileURLToPath(import.meta.url)));
// 管理后台建客服时 chat_user 的 uid 取 max(uid)+1(存量语义):种子库里 ws-smoke 的
// 990001 用户使新建客服 B 恰好拿到 uid 990002——固定测试 uid 必须远离紧邻区,
// 否则用户注册会 upsert 到 B 的同一行 chat_user(转接即"自己转自己")
const TEST_UID = 990102;

// ---- 本地回环白名单(同 ws-smoke) ----
{
  const u = new URL(BASE);
  const loopback = ['127.0.0.1', 'localhost', '[::1]'];
  if (u.protocol !== 'http:' || u.username || u.password || !loopback.includes(u.hostname === '::1' ? '[::1]' : u.hostname)) {
    console.error(`拒绝执行:BASE=${BASE} 未通过本地回环白名单(脚本发送真实凭据并写入种子库数据,仅限本地)`);
    process.exit(2);
  }
}

let pass = 0, fail = 0, cleanupFail = 0;
const check = (name, ok, extra = '') => {
  if (ok) { pass++; console.log(`PASS  ${name}`); }
  else { fail++; console.log(`FAIL  ${name}${extra ? ' (' + extra + ')' : ''}`); }
  return ok;
};
const md5 = (s) => createHash('md5').update(s).digest('hex');
const withTimeout = (p, ms, label) =>
  Promise.race([p, new Promise((_, rej) => setTimeout(() => rej(new Error(`timeout: ${label}`)), ms))]);

// ---- php PDO 通道(种子清扫/残留校验;.env 解析与回环守卫同 kefu-api-smoke) ----
const PHP_PRELUDE = `
error_reporting(E_ALL & ~E_DEPRECATED);
$ROOT = $argv[1];
$env = [];
foreach (file($ROOT . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (preg_match('/^\\s*([A-Z_]+)\\s*=\\s*"?([^"#]*)"?\\s*$/', $line, $m)) $env[$m[1]] = trim($m[2]);
}
$dbHost = $env['HOSTNAME'] ?? '127.0.0.1';
if (!in_array($dbHost, ['127.0.0.1', 'localhost', '::1'], true) && getenv('SMOKE_DB_OK') !== '1') {
    fwrite(STDERR, "拒绝执行:.env 数据库主机 $dbHost 非本地回环\\n"); exit(2);
}
$PREFIX = $env['PREFIX'] ?? 'eb_';
if (!preg_match('/^[A-Za-z0-9_]+$/', $PREFIX)) { fwrite(STDERR, "非法表前缀\\n"); exit(2); }
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8', $dbHost, $env['HOSTPORT'] ?? '3306', $env['DATABASE'] ?? 'crmchat'),
    $env['USERNAME'] ?? 'root', $env['PASSWORD'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
`;
const php = (code, ...args) =>
  execFileSync('php', ['-r', PHP_PRELUDE + code, '--', ROOT, ...args.map(String)], { encoding: 'utf8', timeout: 30000 }).trim();
// 大体量数据(如文件树快照)经 STDIN 传入,不走 argv
const phpIn = (code, input, ...args) =>
  execFileSync('php', ['-r', PHP_PRELUDE + code, '--', ROOT, ...args.map(String)], { encoding: 'utf8', timeout: 30000, input }).trim();
// 上传目录文件树(store/comment + thumb_water 派生图):PHP 侧共用的遍历代码段
const PHP_UPLOAD_TREE = `
$listUploadTree = function () use ($ROOT) {
    $files = []; $ds = [];
    foreach ([$ROOT . '/public/uploads/store/comment', $ROOT . '/public/uploads/thumb_water'] as $d) {
        if (!is_dir($d)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) { $p = $f->getPathname(); if ($f->isDir()) $ds[] = $p; else $files[] = $p; }
    }
    return [$files, $ds];
};
`;

// ---- redis-cli 通道(键名模式:头部留通配尾部锚定,同 kefu-api-smoke) ----
// 键名可能含 $(bcrypt 派生的 captcha key),必须单引号转义防 shell 变量展开(等价 escapeshellarg)
const REDIS_CLI = process.env.REDIS_CLI || 'redis-cli';
const shq = (s) => "'" + String(s).replace(/'/g, "'\\''") + "'";
const redisCmd = (cmd) => execSync(`${REDIS_CLI} ${cmd}`, { encoding: 'utf8', timeout: 10000 }).replace(/\n$/, '');
const redisScan = (pattern) => redisCmd(`--scan --pattern ${shq(pattern)}`).split('\n').filter(Boolean);
const redisScanDel = (pattern) => {
  for (const k of redisScan(pattern)) redisCmd(`del ${shq(k)}`);
  if (redisScan(pattern).length) throw new Error(`Redis 键未删净: ${pattern}`);
};
// 既有键快照/还原(原值 + 绝对到期点,先例 mobile-api-smoke):按剩余毫秒精确还原,
// 已到期删除、PTTL=-1 才还原为永久,不把临期计数器续命
const redisSnapshot = (pattern) => {
  const snap = {};
  for (const k of redisScan(pattern)) {
    const pttl = Number(redisCmd(`pttl ${shq(k)}`));
    if (pttl === -2) continue; // scan 与读取之间已过期:视同原不存在
    snap[k] = { v: redisCmd(`get ${shq(k)}`), pttl, at: Date.now() };
  }
  return snap;
};
const redisRestore = (pattern, snap) => {
  for (const k of redisScan(pattern)) if (!(k in snap)) redisCmd(`del ${shq(k)}`);
  for (const [k, s] of Object.entries(snap)) {
    if (s.pttl === -1) { redisCmd(`set ${shq(k)} ${shq(s.v)}`); continue; }
    const remain = s.pttl - (Date.now() - s.at);
    if (remain <= 0) redisCmd(`del ${shq(k)}`);
    else redisCmd(`set ${shq(k)} ${shq(s.v)} PX ${Math.floor(remain)}`);
  }
};
// CacheService::set 会把成员(<缓存前缀>+键)SADD 进全局 TagSet(<前缀>CRMEB:md5(_cached_...)),
// 新建键必须同步回收新增成员(先例 mobile-api-smoke);键与成员都按后缀匹配,前缀不可假设为空
const TAG_PAT = '*CRMEB:' + md5('_cached_1515146130');
const tagMembers = (tk) => redisCmd(`smembers ${shq(tk)}`).split('\n').filter(Boolean);
const tagSnapshot = (suffix) => {
  const snap = {};
  for (const tk of redisScan(TAG_PAT)) {
    for (const m of tagMembers(tk)) if (m.endsWith(suffix)) (snap[tk] ??= new Set()).add(m);
  }
  return snap;
};
const tagRestore = (suffix, snap) => {
  for (const tk of redisScan(TAG_PAT)) {
    for (const m of tagMembers(tk)) {
      if (m.endsWith(suffix) && !snap[tk]?.has(m)) redisCmd(`srem ${shq(tk)} ${shq(m)}`);
    }
  }
};

// ---- HTTP 助手 ----
async function api(method, path, { token, json, form } = {}) {
  const headers = {};
  if (token) headers['Authori-zation'] = 'Bearer ' + token;
  let body;
  if (json !== undefined) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(json); }
  if (form !== undefined) body = form;
  // 有界超时:请求挂住不得阻塞清理栈
  const res = await fetch(`${BASE}/${path}`, { method, headers, body, signal: AbortSignal.timeout(15000) });
  return res.json();
}

// ---- WS 助手(inbox/connect 同 ws-smoke) ----
function inbox(ws) {
  const queue = [];
  const waiters = [];
  ws.addEventListener('message', (ev) => {
    if (process.env.DEBUG_WS === '1') console.log('WS<-', String(ev.data).slice(0, 300));
    const msg = JSON.parse(ev.data);
    const i = waiters.findIndex(w => w.match(msg));
    if (i >= 0) waiters.splice(i, 1)[0].resolve(msg);
    else queue.push(msg);
  });
  return {
    next(match, ms, label) {
      const hit = queue.findIndex(match);
      if (hit >= 0) return Promise.resolve(queue.splice(hit, 1)[0]);
      const p = withTimeout(new Promise((resolve) => waiters.push({ match, resolve })), ms, label);
      // 预挂 no-op catch:并发登记的多个期待中一个超时抛出后,其余被放弃的 rejection
      // 不得以 unhandledRejection 撞死进程(否则清理栈不执行);await 侧仍正常收到异常
      p.catch(() => {});
      return p;
    },
  };
}
function connect(url, ms = 5000) {
  const ws = new WebSocket(url);
  const box = inbox(ws);
  return withTimeout(new Promise((res, rej) => {
    ws.addEventListener('open', () => res({ ws, box }));
    ws.addEventListener('error', () => rej(new Error('connect failed')));
  }), ms, 'connect').catch((e) => {
    try { ws.close(); } catch { /* 未建立 */ } // 握手中超时的 socket 主动关闭,不留泄漏
    throw e;
  });
}
const wsLogin = async (type, token, label) => {
  const { ws, box } = await connect(`${WS_BASE}/?type=${type}&token=${encodeURIComponent(token)}&form_type=${type === 'user' ? 2 : 1}`);
  openSockets.push(ws); // 连接一旦建立即登记,登录失败路径也统一收口关闭
  try {
    await box.next(m => m.type === 'ping', 5000, `${label} login ping`);
    const ok = await box.next(m => m.type === 'success', 5000, `${label} login success`);
    return { ws, box, hello: ok };
  } catch (e) {
    try { ws.close(); } catch { /* 已关闭 */ }
    throw e;
  }
};

// ---- 清理栈(LIFO,主流程异常仍执行) ----
const cleanups = [];
const onCleanup = (name, fn) => cleanups.push({ name, fn });
async function runCleanups() {
  for (const { name, fn } of cleanups.reverse()) {
    try {
      // 单条清理限时,挂住不得拖死后续清理(php/redis 为同步调用,超时主要约束 HTTP/WS 清理)
      await withTimeout(Promise.resolve().then(fn), 20000, `cleanup: ${name}`);
      console.log(`CLEAN ${name}`);
    } catch (e) {
      cleanupFail++;
      console.log(`CLEANFAIL ${name} (${e.message})`);
    }
  }
}

// ---- 管理端验证码登录(明文经 Redis 读取,同 smoke-boot) ----
async function adminLogin() {
  const cap = await api('GET', 'api/admin/captcha_pro');
  const key = cap.data?.key;
  if (!key) throw new Error('captcha_pro 未返回 key');
  const matches = redisScan('*captcha_record_*').filter(k => k.includes(`captcha_record_${key}`));
  if (matches.length !== 1) throw new Error(`captcha_record 键匹配数=${matches.length}(期望1)`);
  const raw = redisCmd(`get ${shq(matches[0])}`).trim();
  // PHP serialize 任意类型或裸值,经 php unserialize 还原(同 smoke-boot;正则只认 s:N:"" 会漏整型)
  const code = execFileSync('php', ['-r', '$u = @unserialize(trim($argv[1])); echo $u !== false ? $u : trim($argv[1]);', '--', raw], { encoding: 'utf8', timeout: 10000 });
  const login = await api('POST', 'api/admin/login', { json: { account: ADMIN_ACCOUNT, pwd: ADMIN_PWD, imgcode: code, key } });
  if (login.status !== 200 || !login.data?.token) throw new Error(`admin 登录失败: ${login.msg}`);
  return login.data.token;
}

const T = 'goldchain';
const ACC_B = 'gckf' + Math.random().toString(16).slice(2, 14);
const PWD_B = Math.random().toString(16).slice(2, 14); // [0-9a-f] 满足密码字符集
const PHONE_B = '198' + String(Math.floor(Math.random() * 1e8)).padStart(8, '0');
const openSockets = [];

async function main() {
  // ---- 预飞行:历史强杀残留按标记清扫;测试 uid 被无标记数据占用即失败关闭 ----
  const appRow = JSON.parse(php(`
    $r = $pdo->query("select appid, token_md5 from {$PREFIX}application where is_delete=0 order by id asc limit 1")->fetch(PDO::FETCH_ASSOC);
    echo json_encode($r ?: []);`));
  if (!appRow.appid || !appRow.token_md5) { console.error('库中无可用 application 行,中止'); process.exit(2); }
  const APPID = appRow.appid;
  php(`
    // 测试 uid 若被非本 harness 的行占用(无 goldchain 标记),失败关闭——绝不删无标记行,
    // 也不能继续跑:注册会 upsert 改写该真实用户(createUser 按 appid+uid 匹配更新)
    $st = $pdo->prepare("select id, nickname from {$PREFIX}chat_user where appid=? and uid=?");
    $st->execute([$argv[2], $argv[3]]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (!str_starts_with((string)$row['nickname'], 'goldchain')) {
            fwrite(STDERR, "测试 uid {$argv[3]} 已被无标记用户占用(id={$row['id']}),拒绝执行\\n"); exit(3);
        }
    }
    // gckf 客服残留:auxiliary(转接关系,共享表必须限定 type=0+appid)→ chat_service → 带标记的 chat_user
    foreach ($pdo->query("select id, user_id, appid from {$PREFIX}chat_service where account like 'gckf%'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $pdo->prepare("delete from {$PREFIX}auxiliary where type=0 and appid=? and relation_id=?")->execute([$row['appid'], $row['user_id']]);
        $pdo->prepare("delete from {$PREFIX}chat_service where id=?")->execute([$row['id']]);
        $pdo->prepare("delete from {$PREFIX}chat_user where id=? and nickname like 'goldchain%'")->execute([$row['user_id']]);
    }
    $st = $pdo->prepare("select id, appid from {$PREFIX}chat_user where nickname like 'goldchain%'");
    $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $uid = $row['id'];
        $pdo->prepare("delete from {$PREFIX}chat_service_dialogue_record where user_id=? or to_user_id=?")->execute([$uid, $uid]);
        $pdo->prepare("delete from {$PREFIX}chat_service_record where user_id=? or to_user_id=?")->execute([$uid, $uid]);
        $pdo->prepare("delete from {$PREFIX}auxiliary where type=0 and appid=? and (binding_id=? or relation_id=?)")->execute([$row['appid'], $uid, $uid]);
        $pdo->prepare("delete from {$PREFIX}chat_user where id=?")->execute([$uid]);
    }
    $pdo->exec("delete from {$PREFIX}chat_service_speechcraft where title like 'goldchain%'");
    $pdo->exec("delete from {$PREFIX}category where type=1 and name like 'goldchain%'");`, APPID, TEST_UID);
  redisScanDel(`*${APPID}-${TEST_UID}`); // createUser 的 86400s 用户缓存,避免陈旧 id

  // ================= 链路 2:管理后台登录 → 首页统计 =================
  const adminToken = await adminLogin();
  check('链路2 管理后台真实登录返回 token', !!adminToken);
  onCleanup('Redis admin 令牌桶', () => redisScanDel('*' + md5(adminToken)));
  const chart = await api('GET', 'api/admin/chart', { token: adminToken });
  check('链路2 首页统计 GET admin/chart {status:200,data}', chart.status === 200 && chart.data !== undefined, chart.msg);

  // ================= 链路 3:创建/编辑客服 B =================
  onCleanup('php 补删客服 B chat_user/chat_service/auxiliary 残行并复核', () => {
    // 删除一律带 goldchain 标记或经 gckf 账号定位:随机手机号理论碰撞时绝不误删无标记行
    const left = php(`
      foreach ($pdo->query("select id, user_id, appid from {$PREFIX}chat_service where account like 'gckf%'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
          $pdo->prepare("delete from {$PREFIX}auxiliary where type=0 and appid=? and relation_id=?")->execute([$row['appid'], $row['user_id']]);
          $pdo->prepare("delete from {$PREFIX}chat_service where id=?")->execute([$row['id']]);
          $pdo->prepare("delete from {$PREFIX}chat_user where id=? and nickname like 'goldchain%'")->execute([$row['user_id']]);
      }
      $pdo->prepare("delete from {$PREFIX}chat_user where phone=? and nickname like 'goldchain%'")->execute([$argv[2]]);
      $st = $pdo->prepare("select count(*) from {$PREFIX}chat_service where account=?");
      $st->execute([$argv[3]]);
      echo (int)$st->fetchColumn();`, PHONE_B, ACC_B);
    if (left !== '0') throw new Error(`chat_service 残留 ${left} 行`);
  });
  const kefuBody = {
    appid: APPID, avatar: '/statics/system/head_pic.png', customer: 1, notify: 1,
    phone: PHONE_B, account: ACC_B, password: PWD_B, true_password: PWD_B,
    nickname: `${T}客服B`, auto_reply: 0, welcome_words: '', status: 1,
  };
  const created = await api('POST', 'api/admin/chat/kefu', { token: adminToken, json: kefuBody });
  check('链路3 管理后台创建客服 B', created.status === 200, created.msg);
  const kfList = await api('GET', 'api/admin/chat/kefu', { token: adminToken });
  const rowB = (kfList.data?.list ?? kfList.data ?? []).find?.(r => r.account === ACC_B);
  check('链路3 客服列表可见 B', !!rowB?.id, JSON.stringify(kfList).slice(0, 120));
  onCleanup('DELETE admin/chat/kefu/:id 删除客服 B', async () => {
    const r = await api('DELETE', `api/admin/chat/kefu/${rowB.id}`, { token: adminToken });
    if (r.status !== 200) throw new Error(r.msg);
  });
  const edited = await api('PUT', `api/admin/chat/kefu/${rowB?.id}`, {
    token: adminToken,
    json: { ...kefuBody, password: '', true_password: '', nickname: `${T}客服B改` },
  });
  check('链路3 管理后台编辑客服 B(改昵称)', edited.status === 200, edited.msg);

  // ================= 链路 4:客服账号密码登录(HTTP + WS)=================
  const loginA = await api('POST', 'api/kefu/login', { json: { account: KEFU_ACCOUNT, password: KEFU_PWD } });
  check('链路4 客服 A HTTP 登录', loginA.status === 200 && !!loginA.data?.token, loginA.msg);
  const tokenA = loginA.data.token;
  onCleanup('Redis 客服 A 令牌桶', () => redisScanDel('*' + md5(tokenA)));

  const loginB = await api('POST', 'api/kefu/login', { json: { account: ACC_B, password: PWD_B } });
  check('链路3→4 管理后台新建的 B 账号可真实登录', loginB.status === 200 && !!loginB.data?.token, loginB.msg);
  const tokenB = loginB.data.token;
  onCleanup('Redis 客服 B 令牌桶', () => redisScanDel('*' + md5(tokenB)));

  const infoA = await api('GET', 'api/kefu/service/info', { token: tokenA });
  const kefuAId = infoA.data?.id ?? 0; // chat_service.id,上传计数键用
  check('链路4 客服 A service/info', infoA.status === 200 && kefuAId > 0, infoA.msg);

  // 多应用库守卫:种子客服 A 必须属于取到的 application 行,否则 A/B/用户会跨 app 串线
  if (infoA.data?.appid !== APPID) {
    throw new Error(`种子客服 A 的 appid(${infoA.data?.appid})与应用行(${APPID})不一致,多应用库请先对齐`);
  }

  const A = await wsLogin('kefu', tokenA, 'kefuA');
  const uidA = A.hello.data?.uid;
  check('链路4 客服 A WS 握手(ping→success,uid)', A.hello.status === 200 && typeof uidA === 'number');
  const B = await wsLogin('kefu', tokenB, 'kefuB');
  const uidB = B.hello.data?.uid;
  check('链路4 客服 B WS 握手(admin 创建账号全链闭环)', B.hello.status === 200 && typeof uidB === 'number' && uidB !== uidA);

  // ================= 链路 5:用户发起会话 → 客服 A 实时收到 =================
  const U = await wsLogin('user', appRow.token_md5, 'user');
  check('链路5 用户端(游客)WS 握手返回 appid', U.hello.status === 200 && U.hello.data?.appid === APPID);

  // 注册是写操作,动手前先登记按标记清扫的兜底(与预飞行同一套,幂等):
  // 覆盖"注册已落库但 user_online 广播缺失/断言失败"的窗口,此时下面按 id 的精确清理不会登记
  onCleanup('php 兜底清扫测试用户(goldchain 标记,幂等)', () => {
    php(`
      $st = $pdo->prepare("select id, appid from {$PREFIX}chat_user where nickname like 'goldchain%'");
      $st->execute();
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
          $uid = $row['id'];
          $pdo->prepare("delete from {$PREFIX}chat_service_dialogue_record where user_id=? or to_user_id=?")->execute([$uid, $uid]);
          $pdo->prepare("delete from {$PREFIX}chat_service_record where user_id=? or to_user_id=?")->execute([$uid, $uid]);
          $pdo->prepare("delete from {$PREFIX}auxiliary where type=0 and appid=? and (binding_id=? or relation_id=?)")->execute([$row['appid'], $uid, $uid]);
          $pdo->prepare("delete from {$PREFIX}chat_user where id=?")->execute([$uid]);
      }`);
    redisScanDel(`*${APPID}-${TEST_UID}`);
  });

  const onlineNotice = A.box.next(m => m.type === 'user_online' && m.data?.online === 1, 8000, 'user_online');
  const regAck = U.box.next(m => m.type === 'user', 5000, 'user register ack');
  U.ws.send(JSON.stringify({ type: 'user', data: { uid: TEST_UID, nickname: `${T}用户`, avatar: '', type: 0, to_user_id: uidA } }));
  check('链路5 用户注册回执 {type:user,status:200}', (await regAck)?.status === 200);
  const userId = (await onlineNotice)?.data?.user_id;
  check('链路5 客服 A 实时收到 user_online 广播', typeof userId === 'number', '未收到');
  onCleanup('php 复核测试用户零残留(消息/会话记录/auxiliary 按 id 补删)', () => {
    // 按捕获的 userId 直删:拉黑成功后 chat_user 行已不在,不能靠再查表定位
    const left = php(`
      $uid = (int)$argv[2];
      $pdo->prepare("delete from {$PREFIX}chat_service_dialogue_record where user_id=? or to_user_id=?")->execute([$uid, $uid]);
      $pdo->prepare("delete from {$PREFIX}chat_service_record where user_id=? or to_user_id=?")->execute([$uid, $uid]);
      $pdo->prepare("delete from {$PREFIX}auxiliary where type=0 and appid=? and (binding_id=? or relation_id=?)")->execute([$argv[3], $uid, $uid]);
      $st = $pdo->prepare("select count(*) from {$PREFIX}chat_user where id=?");
      $st->execute([$uid]);
      $n = (int)$st->fetchColumn();
      if ($n) { $pdo->prepare("delete from {$PREFIX}chat_user where id=? and nickname like 'goldchain%'")->execute([$uid]); }
      echo $n;`, userId, APPID);
    redisScanDel(`*${APPID}-${TEST_UID}`);
    // 拉黑应已删除主体(chat_user + 收件侧消息);发出侧消息行与 auxiliary 为存量语义残留,此处补删
    if (left !== '0') throw new Error(`chat_user 残留 ${left} 行(拉黑未生效,已按标记补删)`);
  });
  onCleanup('PUT kefu/user/status/:id 拉黑删除测试用户及消息(存量清场语义)', async () => {
    const r = await api('PUT', `api/kefu/user/status/${userId}`, { token: tokenA });
    if (r.status !== 200) throw new Error(r.msg);
    // 存量语义:拉黑不删用户发出侧(to_user_id=客服)消息与 auxiliary 行,由后续 php 复核补删
  });

  // A 绑定与该用户对话(工作台点开会话的存量行为),使用户消息以 reply 实时送达
  const toChatAck = A.box.next(m => m.type === 'mssage_num' && m.data?.user_id === userId, 5000, 'to_chat ack');
  A.ws.send(JSON.stringify({ type: 'to_chat', data: { id: userId } }));
  await toChatAck;

  const MSN5 = `${T} 链路5 用户消息 ${Date.now()}`;
  const chatAck = U.box.next(m => m.type === 'chat' && m.data?.msn === MSN5, 8000, 'user chat ack');
  const aRecv = A.box.next(m => m.type === 'reply' && m.data?.msn === MSN5, 8000, 'kefuA reply');
  U.ws.send(JSON.stringify({ type: 'chat', data: { to_user_id: uidA, type: 1, msn: MSN5 } }));
  check('链路5 用户端收到 chat 回执(消息落库)', !!(await chatAck));
  check('链路5 客服 A 实时收到用户消息 {type:reply}', !!(await aRecv), '未收到');

  // ================= 链路 6:客服回复 → 用户实时收到(文本 + 图片)=================
  const MSN6 = `${T} 链路6 客服文本回复 ${Date.now()}`;
  const uRecvText = U.box.next(m => m.type === 'reply' && m.data?.msn === MSN6, 8000, 'user recv text');
  A.ws.send(JSON.stringify({ type: 'chat', data: { to_user_id: userId, type: 1, msn: MSN6 } }));
  check('链路6 客服回复文本 → 用户实时收到 {type:reply}', !!(await uRecvText), '未收到');

  // 图片:先本地上传(冻结返回 {name,url}),再以 msn_type=3 发送。
  // 附件名由服务端随机生成:上传前取 att_id 水位(先例 mobile-api-smoke),清理按
  // 「响应 name ∪ 水位以上的 store/comment 行」定位——响应丢失(如 15s 超时)也能兜底;
  // start_uploads 是种子客服 A 的既有限流计数:快照原值+绝对到期点精确还原,
  // 新建键经 CacheService 会进全局 TagSet,新增成员同步回收
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
  const upRef = { name: '' };
  const attWatermark = Number(php(`echo (int)$pdo->query("select coalesce(max(att_id),0) from {$PREFIX}system_attachment")->fetchColumn();`));
  // 磁盘按文件树差集清理(先例 mobile-api-smoke):覆盖「文件落盘但附件行写失败」与
  // 缩略/水印派生文件(uploads/thumb_water),不依赖 DB 行定位
  const uploadTreeSnap = php(PHP_UPLOAD_TREE + `[$f, $d] = $listUploadTree(); echo json_encode(['files' => $f, 'dirs' => $d]);`);
  const uploadCounterSnap = redisSnapshot(`*start_uploads_${kefuAId}`);
  const uploadTagSnap = tagSnapshot(`start_uploads_${kefuAId}`);
  onCleanup('php 删除上传附件行(水位+name)与新增文件树差集 + start_uploads 快照还原', () => {
    phpIn(PHP_UPLOAD_TREE + `
      // 1. 附件行:响应 name ∪ att_id 水位以上的 store/comment 行
      $st = $pdo->prepare("select att_id from {$PREFIX}system_attachment where (? <> '' and name=?) or (att_id > ? and module_type=2 and att_dir like '%store/comment%')");
      $st->execute([$argv[2], $argv[2], (int)$argv[3]]);
      foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $attId) {
          $pdo->prepare("delete from {$PREFIX}system_attachment where att_id=?")->execute([(int)$attId]);
      }
      // 2. 磁盘:新增文件差集删除并确证删净;本轮新建且已空的目录按深度倒序移除
      $snap = json_decode(stream_get_contents(STDIN), true) ?: ['files' => [], 'dirs' => []];
      $snapF = array_flip($snap['files']); $snapD = array_flip($snap['dirs']);
      $uploadsRoot = realpath($ROOT . '/public/uploads');
      [$filesNow, $dirsNow] = $listUploadTree();
      foreach ($filesNow as $f) {
          if (isset($snapF[$f])) continue;
          if ($uploadsRoot && str_starts_with($f, $uploadsRoot . DIRECTORY_SEPARATOR)) {
              @unlink($f);
              if (file_exists($f)) { fwrite(STDERR, "附件物理文件删除失败: $f\\n"); exit(3); }
          }
      }
      $newDirs = array_values(array_filter($dirsNow, fn($d) => !isset($snapD[$d])));
      usort($newDirs, fn($a, $b) => strlen($b) <=> strlen($a));
      foreach ($newDirs as $nd) {
          if ($uploadsRoot && str_starts_with($nd, $uploadsRoot . DIRECTORY_SEPARATOR) && is_dir($nd)
              && !(new FilesystemIterator($nd, FilesystemIterator::SKIP_DOTS))->valid()) {
              if (!@rmdir($nd)) { fwrite(STDERR, "空目录移除失败: $nd\\n"); exit(3); }
          }
      }`, uploadTreeSnap, upRef.name, attWatermark);
    redisRestore(`*start_uploads_${kefuAId}`, uploadCounterSnap);
    tagRestore(`start_uploads_${kefuAId}`, uploadTagSnap);
  });
  const form = new FormData();
  form.append('file', new Blob([png], { type: 'image/png' }), `${T}.png`);
  const up = await api('POST', 'api/kefu/upload', { token: tokenA, form });
  upRef.name = up.data?.name ?? '';
  check('链路6 图片本地上传 {name,url}', up.status === 200 && !!up.data?.url && !!up.data?.name, up.msg);
  const uRecvImg = U.box.next(m => m.type === 'reply' && m.data?.msn_type === 3 && m.data?.msn === up.data.url, 8000, 'user recv image');
  A.ws.send(JSON.stringify({ type: 'chat', data: { to_user_id: userId, type: 3, msn: up.data.url } }));
  check('链路6 客服回复图片 → 用户实时收到(msn_type=3,含上传 url)', !!(await uRecvImg), '未收到');

  // ================= 链路 8:话术库快捷回复 =================
  // 创建前先登记标记兜底(覆盖"已落库但响应/列表断言失败"窗口,幂等;LIFO 使其晚于 API 删除执行)
  onCleanup('php 兜底清扫话术/分类(goldchain 标记,幂等)', () => {
    php(`
      $pdo->exec("delete from {$PREFIX}chat_service_speechcraft where title like 'goldchain%'");
      $pdo->exec("delete from {$PREFIX}category where type=1 and name like 'goldchain%'");`);
  });
  const cateSave = await api('POST', 'api/kefu/service/cate', { token: tokenA, json: { name: `${T}分类`, sort: 0 } });
  check('链路8 创建话术分类', cateSave.status === 200, cateSave.msg);
  const cates = await api('GET', 'api/kefu/service/cate?type=1', { token: tokenA });
  const cateId = (cates.data?.data ?? []).find?.(c => c.name === `${T}分类`)?.id;
  check('链路8 分类列表可见', !!cateId, JSON.stringify(cates).slice(0, 120));
  onCleanup('DELETE kefu/service/cate/:id', async () => {
    const r = await api('DELETE', `api/kefu/service/cate/${cateId}`, { token: tokenA });
    if (r.status !== 200) throw new Error(r.msg);
  });
  const SPEECH = `${T} 链路8 话术内容 ${Date.now()}`;
  const spSave = await api('POST', 'api/kefu/service/speechcraft', { token: tokenA, json: { title: `${T}话术`, cate_id: cateId, message: SPEECH, sort: 0 } });
  const speechId = spSave.data?.id;
  check('链路8 添加话术', spSave.status === 200 && !!speechId, spSave.msg);
  onCleanup('DELETE kefu/service/speechcraft/:id', async () => {
    const r = await api('DELETE', `api/kefu/service/speechcraft/${speechId}`, { token: tokenA });
    if (r.status !== 200) throw new Error(r.msg);
  });
  const spList = await api('GET', 'api/kefu/service/speechcraft?type=1', { token: tokenA });
  const hit = (spList.data ?? []).find?.(s => s.id === speechId);
  check('链路8 话术列表可见且内容一致', hit?.message === SPEECH, JSON.stringify(spList).slice(0, 120));
  const uRecvSpeech = U.box.next(m => m.type === 'reply' && m.data?.msn === SPEECH, 8000, 'user recv speech');
  A.ws.send(JSON.stringify({ type: 'chat', data: { to_user_id: userId, type: 1, msn: SPEECH } }));
  check('链路8 以话术内容快捷回复 → 用户实时收到', !!(await uRecvSpeech), '未收到');

  // ================= 链路 7:会话转接给客服 B =================
  // saveRecord 存量语义反向落库:recored.user_id=接收方(客服 B)、to_user_id=消息主人(用户)
  const bTransfer = B.box.next(m => m.type === 'transfer' && m.data?.recored?.to_user_id === userId, 8000, 'B transfer');
  const uTransfer = U.box.next(m => m.type === 'to_transfer' && m.data?.toUid === uidB, 8000, 'user to_transfer');
  const tr = await api('POST', 'api/kefu/service/transfer', { token: tokenA, json: { kefuToUserId: uidB, user_id: userId } });
  check('链路7 HTTP 转接接口返回成功', tr.status === 200, tr.msg);
  check('链路7 客服 B 实时收到 {type:transfer}(HTTP 上下文跨进程推送)', !!(await bTransfer), '未收到');
  check('链路7 用户实时收到 {type:to_transfer,toUid=B}', !!(await uTransfer), '未收到');

  // ================= 链路 10:断线重连 =================
  const closedA = new Promise((res) => A.ws.addEventListener('close', res));
  A.ws.close();
  await withTimeout(closedA, 5000, 'A close');
  const A2 = await wsLogin('kefu', tokenA, 'kefuA reconnect');
  check('链路10 客服 A 原 token 重连,登录推送恢复(ping→success,uid 一致)',
    A2.hello.status === 200 && A2.hello.data?.uid === uidA, JSON.stringify(A2.hello)?.slice(0, 120));
  const pong = A2.box.next(m => m.type === 'ping', 5000, 'reconnect pong');
  A2.ws.send(JSON.stringify({ type: 'ping' }));
  check('链路10 重连后心跳 ping/pong 正常', typeof (await pong)?.data?.now === 'number');
}

let mainErr = null;
try {
  await main();
} catch (e) {
  mainErr = e;
  console.log(`FAIL  主流程异常中止: ${e.message}`);
  fail++;
} finally {
  for (const ws of openSockets) { try { ws.close(); } catch { /* 已关闭 */ } }
  // 关闭事件(onClose 清房间/在线态)先于清理落地,避免拉黑与 close handler 竞态
  await new Promise(r => setTimeout(r, 500));
  await runCleanups();
}

console.log('----');
console.log(`golden-ws: ${pass} passed, ${fail} failed, cleanup ${cleanupFail} failed`);
process.exit(fail > 0 || cleanupFail > 0 ? 1 : 0);
