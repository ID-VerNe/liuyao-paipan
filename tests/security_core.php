<?php
/**
 * 安全基础层单测：令牌、会话、配额、请求校验。
 *
 * 全部使用临时目录与显式测试密钥，不读取仓库里的 agent-config.local.php，
 * 也不发送任何网络请求。
 */

$secRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liuyao-sec-test-' . bin2hex(random_bytes(6));
@mkdir($secRoot, 0700, true);
putenv('LIUYAO_SEC_DIR=' . $secRoot);

require_once __DIR__ . '/../autoloader.php';

use LiuYao\Agent\ChartTool;
use LiuYao\Agent\LlmProxy;
use LiuYao\Agent\PublicToolException;
use LiuYao\Agent\ToolService;
use LiuYao\Security\ClientIp;
use LiuYao\Security\LlmRequestValidator;
use LiuYao\Security\Quota;
use LiuYao\Security\RequestGuard;
use LiuYao\Security\SessionStore;
use LiuYao\Security\Storage;
use LiuYao\Security\TokenService;

$pass = 0;
$fail = 0;

function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        return;
    }
    $fail++;
    echo "  [FAIL] {$label}\n";
}

function eq($expected, $actual, string $label): void
{
    global $pass, $fail;
    if ($expected === $actual) {
        $pass++;
        return;
    }
    $fail++;
    echo "  [FAIL] {$label}\n";
    echo '     期望: ' . var_export($expected, true) . "\n";
    echo '     实际: ' . var_export($actual, true) . "\n";
}

echo "=== 安全基础层 ===\n";

// ---------------------------------------------------------------- Storage
echo "[Storage]\n";
$file = $secRoot . '/demo.json';
ok(Storage::writeJson($file, ['a' => 1, 'b' => '两个']), 'writeJson 成功');
eq(['a' => 1, 'b' => '两个'], Storage::readJson($file), 'readJson 读回一致');
ok(Storage::readJson($secRoot . '/missing.json') === null, '缺失文件返回 null');

// 加锁读改写
$counter = $secRoot . '/counter.json';
Storage::updateJson($counter, fn(array $d) => ['n' => 1]);
Storage::updateJson($counter, fn(array $d) => ['n' => (int)$d['n'] + 1]);
eq(2, (int)(Storage::readJson($counter)['n'] ?? 0), 'updateJson 累加两次得 2');

// 密钥只生成一次
$k1 = Storage::secretKey();
$k2 = Storage::secretKey();
eq($k1, $k2, '密钥稳定');
eq(64, strlen($k1), '密钥长度 64 hex');

// ---------------------------------------------------------------- Token
echo "[TokenService]\n";
$tokens = new TokenService('unit-test-secret', 1800);
$before = time();
$issued = $tokens->issue(42);
$after = time();
ok(isset($issued['token']) && str_starts_with($issued['token'], 'v1.'), '令牌格式 v1.*');
ok($issued['expires_at'] >= $before + 1800 && $issued['expires_at'] <= $after + 1800, '过期时间约等于 now+ttl');

$verified = $tokens->verify($issued['token']);
ok($verified['ok'] === true, '令牌校验通过');
eq(42, $verified['sid'] ?? 0, 'sid 一致');

// 篡改 payload（把 sid 改掉），签名不变
$parts = explode('.', $issued['token']);
$payload = json_decode((string)TokenService::b64UrlDecode($parts[1]), true);
$payload['sid'] = 43;
$tamperedPayload = 'v1.' . TokenService::b64UrlEncode((string)json_encode($payload)) . '.' . $parts[2];
eq('BAD_SIGNATURE', $tokens->verify($tamperedPayload)['error'] ?? '', '篡改 payload 被拒');

// 篡改签名
$badSig = 'v1.' . $parts[1] . '.' . TokenService::b64UrlEncode('bogus-signature');
eq('BAD_SIGNATURE', $tokens->verify($badSig)['error'] ?? '', '篡改签名被拒');

// 换密钥
eq('BAD_SIGNATURE', (new TokenService('another-secret'))->verify($issued['token'])['error'] ?? '', '换密钥被拒');

// 过期
$expired = $tokens->issue(42, -10);
eq('TOKEN_EXPIRED', $tokens->verify($expired['token'])['error'] ?? '', '过期令牌被拒');

// 畸形
eq('BAD_TOKEN', $tokens->verify('not-a-token')['error'] ?? '', '畸形令牌被拒');
eq('BAD_TOKEN', $tokens->verify('v1..')['error'] ?? '', '空 payload 被拒');

// ---------------------------------------------------------------- Session
echo "[SessionStore]\n";
$sdir = $secRoot . '/sessions';
$store = new SessionStore($sdir, 1800);
$session = $store->create('1.2.3.4', 'UA-A');
ok($session['id'] > 0, 'session id 为正整数');
ok(strlen($session['ip_hash']) === 64, 'IP 以哈希形式保存');
ok(!isset($session['ip']), '不保存明文 IP');
eq($session['id'], ($store->read($session['id'])['id'] ?? 0), 'read 能取回会话');

$touch = $store->touch($session['id'], '1.2.3.4', 'UA-A');
ok($touch['ok'] === true, '同 IP/UA 绑定校验通过');
eq('TOKEN_IP_MISMATCH', $store->touch($session['id'], '5.6.7.8', 'UA-A')['error'] ?? '', '换 IP 被拒');
eq('TOKEN_UA_MISMATCH', $store->touch($session['id'], '1.2.3.4', 'UA-B')['error'] ?? '', '换 UA 被拒');
eq('SESSION_NOT_FOUND', $store->touch(99999999, '1.2.3.4', 'UA-A')['error'] ?? '', '未知会话被拒');

// 跨实例可见
$other = new SessionStore($sdir, 1800);
ok($other->read($session['id']) !== null, '新实例能读到同一会话');

// 过期
$expiredSession = (new SessionStore($sdir, -5))->create('9.9.9.9', 'UA-X');
ok((new SessionStore($sdir, 1800))->read($expiredSession['id']) === null, '过期会话 read 返回 null');
eq('TOKEN_EXPIRED', $store->touch($expiredSession['id'], '9.9.9.9', 'UA-X')['error'] ?? '', '过期会话 touch 被拒');

// 会话内请求上限
$quotaSession = $store->create('7.7.7.7', 'UA-Q');
ok($store->consumeRequest($quotaSession['id'], 2)['ok'] === true, '第 1 次请求通过');
ok($store->consumeRequest($quotaSession['id'], 2)['ok'] === true, '第 2 次请求通过');
eq('QUOTA_EXCEEDED', $store->consumeRequest($quotaSession['id'], 2)['error'] ?? '', '第 3 次被配额拒绝');
eq(2, (int)($store->read($quotaSession['id'])['requests'] ?? 0), '被拒的请求不计数');
// 0 = 不限：会话请求上限同理，不能把 0 当成“每次必超”
ok($store->consumeRequest($quotaSession['id'], 0)['ok'] === true, '会话请求上限 0 = 不限');
ok($store->consumeToolCall($quotaSession['id'], 0)['ok'] === true, '会话工具上限 0 = 不限');

// 引用记录
ok($store->hasRef($session['id'], 12) === false, '未授权引用为 false');
$store->addRef($session['id'], 12);
ok($store->hasRef($session['id'], 12) === true, '授权后可读 12');
ok($store->hasRef($session['id'], 13) === false, '未授权 13 仍不可读');

// token 用量
$store->addTokens($session['id'], 100);
$store->addTokens($session['id'], 50);
eq(150, (int)($store->read($session['id'])['tokens'] ?? 0), '会话 token 累加 150');

// touch 走文件锁，不能覆盖并发写入的计数
$snapshot = $store->read($session['id']);
$store->touch($session['id'], '1.2.3.4', 'UA-A');
$after = $store->read($session['id']);
eq((int)($snapshot['requests'] ?? 0), (int)($after['requests'] ?? 0), 'touch 不丢 requests');
eq(150, (int)($after['tokens'] ?? 0), 'touch 不丢 tokens');
eq(true, $store->hasRef($session['id'], 12), 'touch 不丢 refs');

// 续签不占签发额度：同一会话续签不应消耗 mint 配额
$mintGuard = new RequestGuard(
    new TokenService('mint-secret', 1800),
    new SessionStore($secRoot . '/mint-sessions', 1800),
    new Quota($secRoot . '/mint-quota', ['mint_hour_ip' => 1])
);
$mintServer = ['REMOTE_ADDR' => '12.12.12.12', 'HTTP_USER_AGENT' => 'UA-M'];
$mint1 = $mintGuard->issue($mintServer);
ok($mint1['ok'] === true, '首次签发占用 1 次额度');
$mint2 = $mintGuard->issue($mintServer + ['HTTP_X_LIUYAO_TOKEN' => $mint1['token']]);
ok($mint2['ok'] === true, '续签不占签发额度');
eq('RATE_LIMITED', $mintGuard->issue($mintServer)['error'] ?? '', '额度用尽后新签发被限');

// Web 根目录防护：安全目录指向 Web 根内必须报错
$oldDocRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
$_SERVER['DOCUMENT_ROOT'] = $secRoot;
putenv('LIUYAO_SEC_DIR=' . $secRoot . DIRECTORY_SEPARATOR . 'inside-web');
$webRootRejected = false;
try {
    Storage::dataDir();
} catch (\RuntimeException $e) {
    $webRootRejected = true;
}
ok($webRootRejected, '安全数据目录位于 Web 根内时拒绝启动');

// 尚不存在的多级嵌套目录也要拦住（不能靠 realpath）
putenv('LIUYAO_SEC_DIR=' . $secRoot . DIRECTORY_SEPARATOR . 'deep' . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b');
$nestedRejected = false;
try {
    Storage::dataDir();
} catch (\RuntimeException $e) {
    $nestedRejected = true;
}
ok($nestedRejected, 'Web 根内不存在的嵌套目录被拒绝');

// 同前缀的兄弟目录不能误伤
putenv('LIUYAO_SEC_DIR=' . $secRoot . '-sibling');
$siblingOk = true;
try {
    Storage::dataDir();
} catch (\RuntimeException $e) {
    $siblingOk = false;
}
ok($siblingOk, 'Web 根同前缀的兄弟目录允许');
@rmdir($secRoot . '-sibling');

putenv('LIUYAO_SEC_DIR=' . $secRoot);
if ($oldDocRoot === null) {
    unset($_SERVER['DOCUMENT_ROOT']);
} else {
    $_SERVER['DOCUMENT_ROOT'] = $oldDocRoot;
}

// 环境密钥强度校验
putenv('LIUYAO_SESSION_SECRET=too-short');
$shortKeyRejected = false;
try {
    Storage::secretKey();
} catch (\RuntimeException $e) {
    $shortKeyRejected = true;
}
ok($shortKeyRejected, '过短的 LIUYAO_SESSION_SECRET 被拒绝');
putenv('LIUYAO_SESSION_SECRET');

// ---------------------------------------------------------------- Quota
echo "[Quota]\n";
$qdir = $secRoot . '/quota';
$quota = new Quota($qdir, [
    'req_hour_ip' => 2,
    'mint_hour_ip' => 2,
    'tokens_ip_day' => 100,
    'tokens_global_day' => 200,
]);

ok($quota->consumeRequestIp('1.1.1.1')['ok'] === true, 'IP 请求计数 1');
ok($quota->consumeRequestIp('1.1.1.1')['ok'] === true, 'IP 请求计数 2');
eq('RATE_LIMITED', $quota->consumeRequestIp('1.1.1.1')['error'] ?? '', 'IP 请求第 3 次被限');
ok($quota->consumeRequestIp('2.2.2.2')['ok'] === true, '不同 IP 独立计数');

ok($quota->consumeMint('3.3.3.3')['ok'] === true, '签发计数 1');
ok($quota->consumeMint('3.3.3.3')['ok'] === true, '签发计数 2');
eq('RATE_LIMITED', $quota->consumeMint('3.3.3.3')['error'] ?? '', '签发第 3 次被限');

// /api.php 每分钟配额：与签发、工具调用分开计数，0 = 不限
echo "[Quota /api.php 分钟配额]\n";
$apiQuota = new Quota($secRoot . '/quota-api', ['api_req_min_ip' => 2]);
ok($apiQuota->consumeApiMinuteIp('5.5.5.5')['ok'] === true, 'api 计数 1');
ok($apiQuota->consumeApiMinuteIp('5.5.5.5')['ok'] === true, 'api 计数 2');
eq('RATE_LIMITED', $apiQuota->consumeApiMinuteIp('5.5.5.5')['error'] ?? '', 'api 第 3 次被限');
ok($apiQuota->consumeApiMinuteIp('6.6.6.6')['ok'] === true, 'api 不同 IP 独立计数');
// 与签发 / 工具调用互不干扰：把 api 额度打满不影响同一 IP 的签发额度
ok($apiQuota->consumeMint('5.5.5.5')['ok'] === true, 'api 额度耗尽不影响签发计数');
// 分钟配额不能顺手把 token 预算也记一笔
eq(0, $apiQuota->tokensTodayIp('5.5.5.5'), 'api 限流不写 token 预算');

$apiOff = new Quota($secRoot . '/quota-api-off', ['api_req_min_ip' => 0]);
$apiOffAll = true;
for ($i = 0; $i < 5; $i++) {
    $apiOffAll = $apiOffAll && $apiOff->consumeApiMinuteIp('7.7.7.7')['ok'] === true;
}
ok($apiOffAll, 'api 配额 0 表示不限');
eq(8192, (new Quota($secRoot . '/quota-api-default'))->limit('api_payload_bytes'), 'api 请求体默认上限 8KB');

// 签发用独立桶：排盘额度打满不影响令牌续签
$apiSplit = new Quota($secRoot . '/quota-api-split', ['api_req_min_ip' => 1]);
ok($apiSplit->consumeApiMinuteIp('11.11.11.11')['ok'] === true, '排盘额度 1/1');
eq('RATE_LIMITED', $apiSplit->consumeApiMinuteIp('11.11.11.11')['error'] ?? '', '排盘额度打满');
ok($apiSplit->consumeApiSessionMinuteIp('11.11.11.11')['ok'] === true, '签发独立计数，不受排盘额度影响');

eq(0, $quota->tokensTodayIp('8.8.8.8'), '初始 IP token 为 0');
$quota->recordTokens('8.8.8.8', 60);
eq(60, $quota->tokensTodayIp('8.8.8.8'), 'IP token 累计 60');
eq(60, $quota->tokensTodayGlobal(), '全局 token 累计 60');
ok($quota->checkBudget('8.8.8.8', 30)['ok'] === true, '90 <= 100 预算通过');
eq('IP_BUDGET_EXCEEDED', $quota->checkBudget('8.8.8.8', 50)['error'] ?? '', '110 > 100 被 IP 预算拒绝');

$quota->recordTokens('9.9.9.9', 150);
eq('BUDGET_EXHAUSTED', $quota->checkBudget('10.10.10.10', 0)['error'] ?? '', '全局 210 > 200 被熔断');

// 日 token 预算默认关闭：0 = 不限，不能因为累计超过旧上限而拦截
echo "[Quota 日预算关闭]\n";
$defaultQuota = new Quota($secRoot . '/quota-default');
eq(0, $defaultQuota->limit('tokens_ip_day'), '默认 IP token 预算为 0');
eq(0, $defaultQuota->limit('tokens_global_day'), '默认全局 token 预算为 0');
$defaultQuota->recordTokens('4.4.4.4', 1000000);
ok($defaultQuota->checkBudget('4.4.4.4', 1000000)['ok'] === true, '默认 0 时超过旧 150k 仍放行');

// 显式环境变量 0 也必须生效，不能被 PHP 的 ?: 吞掉
putenv('LIUYAO_MAX_TOKENS_PER_IP_DAY=0');
putenv('LIUYAO_MAX_TOKENS_GLOBAL_DAY=0');
$envZeroQuota = new Quota($secRoot . '/quota-env-zero');
eq(0, $envZeroQuota->limit('tokens_ip_day'), '环境变量显式 0 生效（IP）');
eq(0, $envZeroQuota->limit('tokens_global_day'), '环境变量显式 0 生效（全局）');
putenv('LIUYAO_MAX_TOKENS_PER_IP_DAY');
putenv('LIUYAO_MAX_TOKENS_GLOBAL_DAY');

// 跨日归零：直接写一个旧日期的计数文件
Storage::writeJson($qdir . '/ip-' . hash('sha256', '6.6.6.6') . '.json', ['day' => '20000101', 'tokens' => 999]);
eq(0, $quota->tokensTodayIp('6.6.6.6'), '跨日计数归零');

// 请求类限额同样支持 0 = 不限（不能因为 "0" 是假值就退回默认）
putenv('LIUYAO_MAX_REQ_PER_HOUR_IP=0');
putenv('LIUYAO_MAX_TOOL_REQ_PER_MIN_IP=0');
$envZeroReq = new Quota($secRoot . '/quota-env-zero-req');
eq(0, $envZeroReq->limit('req_hour_ip'), '环境变量显式 0 生效（IP 小时请求）');
eq(0, $envZeroReq->limit('tool_req_min_ip'), '环境变量显式 0 生效（工具分钟请求）');
$unlimitedOk = true;
for ($i = 0; $i < 10; $i++) {
    $unlimitedOk = $unlimitedOk && $envZeroReq->consumeRequestIp('7.7.7.7')['ok'] === true;
    $unlimitedOk = $unlimitedOk && $envZeroReq->consumeToolMinuteIp('7.7.7.7')['ok'] === true;
}
ok($unlimitedOk, '0 = 不限：请求维度不会被限流');
putenv('LIUYAO_MAX_REQ_PER_HOUR_IP');
putenv('LIUYAO_MAX_TOOL_REQ_PER_MIN_IP');

// 跨小时归零：旧 hour_start 的计数不参与限流
$hourQuota = new Quota($secRoot . '/quota-hour', ['req_hour_ip' => 2]);
Storage::writeJson($secRoot . '/quota-hour/ip-' . hash('sha256', '11.11.11.11') . '.json', ['hour_start' => time() - 7200, 'hour_count' => 99]);
ok($hourQuota->consumeRequestIp('11.11.11.11')['ok'] === true, '跨小时计数重置');

// ---------------------------------------------------------------- Validator
echo "[LlmRequestValidator]\n";
$validator = new LlmRequestValidator([
    'messages' => 5,
    'input_chars' => 2000,
    'tools' => 3,
    'message_chars' => 900,
]);

$tool = fn(string $name) => ['type' => 'function', 'function' => ['name' => $name]];
$base = [
    'messages' => [
        ['role' => 'system', 'content' => '你是六爻解卦 Agent'],
        ['role' => 'user', 'content' => '今晚几点跑步'],
    ],
    'tools' => [$tool('get_facts'), $tool('search_references')],
];
ok($validator->validate($base)['ok'] === true, '正常请求通过');
eq(['get_facts', 'search_references'], $validator->validate($base)['tools'] ?? [], '白名单工具被识别');

ok($validator->validate(['messages' => []])['ok'] === false, '空 messages 被拒');
ok($validator->validate(['messages' => [['role' => 'hacker', 'content' => 'x']]])['ok'] === false, '非法 role 被拒');
ok($validator->validate(['messages' => [['role' => 'user', 'content' => str_repeat('x', 1000)]]])['ok'] === false, '单条超长被拒');
ok($validator->validate(['messages' => array_fill(0, 3, ['role' => 'user', 'content' => str_repeat('x', 700)])])['ok'] === false, '总长度超限被拒');
ok($validator->validate(['messages' => $base['messages'], 'tools' => [$tool('shell_exec')]])['ok'] === false, '非白名单工具被拒');
ok($validator->validate(['messages' => $base['messages'], 'tools' => [$tool('get_facts'), $tool('get_facts')]])['ok'] === false, '重复工具被拒');
ok($validator->validate(['messages' => $base['messages'], 'tools' => [$tool('get_facts'), $tool('audit_draft'), $tool('submit_report'), $tool('ask_user')]])['ok'] === false, '工具超量被拒');
ok($validator->validate(['messages' => $base['messages'], 'stream' => true])['ok'] === false, 'stream 被拒');

// 白名单必须与前端 AGENT_TOOLS 一致：两侧各维护一份，这里防止漂移
$toolsTs = __DIR__ . '/../liuyao-frontend/src/agent/tools.ts';
$frontendTools = [];
if (is_file($toolsTs)) {
    preg_match_all("/name:\\s*'([a-z_]+)'/", (string)file_get_contents($toolsTs), $matches);
    $frontendTools = array_values(array_unique($matches[1]));
}
ok($frontendTools !== [], '能读取前端 AGENT_TOOLS');
$phpTools = LlmRequestValidator::ALLOWED_TOOLS;
sort($frontendTools);
sort($phpTools);
eq($frontendTools, $phpTools, 'PHP 工具白名单与前端 AGENT_TOOLS 一致');

// ---------------------------------------------------------------- Guard
echo "[RequestGuard]\n";
$guard = new RequestGuard(
    new TokenService('guard-secret', 1800),
    new SessionStore($secRoot . '/guard-sessions', 1800),
    new Quota($secRoot . '/guard-quota', ['mint_hour_ip' => 5])
);
$server = ['REMOTE_ADDR' => '4.4.4.4', 'HTTP_USER_AGENT' => 'UA-G'];

eq('UNAUTHORIZED', $guard->authenticate($server)['error'] ?? '', '无令牌被拒');
eq('BAD_SIGNATURE', $guard->authenticate($server + ['HTTP_X_LIUYAO_TOKEN' => 'v1.e30.bogus'])['error'] ?? '', '伪造令牌被拒');

$issued1 = $guard->issue($server);
ok($issued1['ok'] === true, '首次签发成功');
$issued2 = $guard->issue($server + ['HTTP_X_LIUYAO_TOKEN' => $issued1['token']]);
ok($issued2['ok'] === true, '持令牌续签成功');
eq($issued1['sid'], $issued2['sid'], '续签沿用同一 session');

$authed = $guard->authenticate($server + ['HTTP_X_LIUYAO_TOKEN' => $issued2['token']]);
ok($authed['ok'] === true, '合法令牌认证通过');
eq($issued1['sid'], $authed['sid'], '认证返回同一 sid');

// Bearer 形式
$bearer = $guard->authenticate($server + ['HTTP_AUTHORIZATION' => 'Bearer ' . $issued2['token']]);
ok($bearer['ok'] === true, 'Authorization: Bearer 也可用');
eq('UNAUTHORIZED', $guard->authenticate($server + ['HTTP_AUTHORIZATION' => 'Token ' . $issued2['token']])['error'] ?? '', '畸形 Bearer 被拒');
ok($guard->authenticate($server + ['HTTP_X_LIUYAO_TOKEN' => $issued2['token'], 'HTTP_AUTHORIZATION' => 'Bearer garbage'])['ok'] === true, 'X-Liuyao-Token 优先于 Authorization');

// 换 IP 重放
eq('TOKEN_IP_MISMATCH', $guard->authenticate(['REMOTE_ADDR' => '5.5.5.5', 'HTTP_USER_AGENT' => 'UA-G', 'HTTP_X_LIUYAO_TOKEN' => $issued2['token']])['error'] ?? '', '换 IP 重放被拒');

// 带无效令牌续签：明确 401，不静默新建会话
$badIssue = $guard->issue($server + ['HTTP_X_LIUYAO_TOKEN' => 'v1.e30.bogus']);
eq(false, $badIssue['ok'], '无效令牌续签失败');
eq(401, $badIssue['status'] ?? 0, '无效令牌续签返回 401');
eq('BAD_SIGNATURE', $badIssue['error'] ?? '', '无效令牌续签错误码明确');

// ---------------------------------------------------------------- SessionStore 工具计数
echo "[SessionStore 工具调用计数]\n";
$toolSession = $store->create('3.3.3.3', 'UA-T');
ok($store->consumeToolCall($toolSession['id'], 2)['ok'] === true, '工具调用计数 1');
ok($store->consumeToolCall($toolSession['id'], 2)['ok'] === true, '工具调用计数 2');
eq('QUOTA_EXCEEDED', $store->consumeToolCall($toolSession['id'], 2)['error'] ?? '', '第 3 次工具调用被限');
$toolRec = $store->read($toolSession['id']);
eq(2, (int)($toolRec['tool_calls'] ?? 0), '工具调用计数写入会话');
eq(0, (int)($toolRec['requests'] ?? 0), '工具调用不消耗 /llm.php 的请求额度');

// ---------------------------------------------------------------- SessionStore 引文额度
echo "[SessionStore 引文额度]\n";
$kbSession = $store->create('4.4.4.4', 'UA-K');
$kbSid = $kbSession['id'];
eq(0, $store->kbChars($kbSid), '新会话引文字符数为 0');

// 额度 200：120 + 30 = 150 放行
$kb1 = $store->consumeKbChars($kbSid, 120, 200);
eq(true, $kb1['ok'], '额度内第一次记账放行');
eq(120, $kb1['kb_chars'] ?? null, '记账返回累计值');
$kb2 = $store->consumeKbChars($kbSid, 30, 200);
eq(150, $kb2['kb_chars'] ?? null, '第二次累加');
eq(150, $store->kbChars($kbSid), '字符数落在会话记录里');

// 这一笔会超（150 + 60 > 200）：必须拒绝，且**不能累加**
$kb3 = $store->consumeKbChars($kbSid, 60, 200);
eq(false, $kb3['ok'], '超额的记账被拒');
eq('REFERENCE_BUDGET', $kb3['error'] ?? '', '超额错误码 REFERENCE_BUDGET');
eq(150, $store->kbChars($kbSid), '超额那笔不落账（判断与自增在同一临界区）');

// 正好用满不算超
$kb4 = $store->consumeKbChars($kbSid, 50, 200);
eq(200, $kb4['kb_chars'] ?? null, '正好用满额度放行');
eq(false, $store->consumeKbChars($kbSid, 1, 200)['ok'], '用满后 1 个字符也拒');

eq(true, $store->consumeKbChars($kbSid, 0, 200)['ok'], '0 字符不判断额度');
eq(200, $store->consumeKbChars($kbSid, 0, 200)['kb_chars'] ?? null, '0 字符只回当前值、不写盘');
eq(true, $store->consumeKbChars($kbSid, 99999, 0)['ok'], '额度 0 = 不限');
eq(100199, $store->kbChars($kbSid), '不限档仍然记账（便于排查用量）');

eq('SESSION_NOT_FOUND', $store->consumeKbChars(0, 10, 200)['error'] ?? '', '无效会话 id 回 SESSION_NOT_FOUND');
eq('SESSION_NOT_FOUND', $store->consumeKbChars(999999, 10, 200)['error'] ?? '', '会话不存在回 SESSION_NOT_FOUND（fail-closed）');
eq(0, $store->kbChars(999999), '缺失会话读字符数按 0');

ok($store->consumeKbRead($kbSid, 2)['ok'] === true, '展开次数 1');
ok($store->consumeKbRead($kbSid, 2)['ok'] === true, '展开次数 2');
eq('REFERENCE_BUDGET', $store->consumeKbRead($kbSid, 2)['error'] ?? '', '第 3 次展开被限');
eq(2, (int)($store->read($kbSid)['kb_reads'] ?? 0), '超限的请求不计数');
ok($store->consumeKbRead($kbSid, 0)['ok'] === true, '展开上限 0 = 不限');
eq(2, (int)($store->read($kbSid)['kb_reads'] ?? 0), '不限档不写 kb_reads');
eq('SESSION_NOT_FOUND', $store->consumeKbRead(999999, 2)['error'] ?? '', '会话不存在回 SESSION_NOT_FOUND');

// 坏会话文件不能当成"清零重来"：failOnCorrupt 让 updateJson 直接返回 null，
// 否则文件会被重写成 {}，顺手把 refs / tool_calls 一起清掉
$corruptSid = $store->create('5.5.5.5', 'UA-CORRUPT')['id'];
file_put_contents($sdir . '/sess-' . $corruptSid . '.json', '{broken json');
eq('STORAGE_UNAVAILABLE', $store->consumeKbChars($corruptSid, 10, 200)['error'] ?? '', '坏会话文件记账 fail-closed');
eq('{broken json', (string)@file_get_contents($sdir . '/sess-' . $corruptSid . '.json'), '坏文件不被重写覆盖');
@unlink($sdir . '/sess-' . $corruptSid . '.json');

// ---------------------------------------------------------------- Quota 工具分钟窗口
echo "[Quota 工具分钟窗口]\n";
$toolQuota = new Quota($secRoot . '/quota-tool', ['tool_req_min_ip' => 2]);
ok($toolQuota->consumeToolMinuteIp('1.1.1.1')['ok'] === true, '工具分钟计数 1');
ok($toolQuota->consumeToolMinuteIp('1.1.1.1')['ok'] === true, '工具分钟计数 2');
eq('RATE_LIMITED', $toolQuota->consumeToolMinuteIp('1.1.1.1')['error'] ?? '', '工具分钟第 3 次被限');
ok($toolQuota->consumeRequestIp('1.1.1.1')['ok'] === true, '工具分钟计数不占 LLM 小时配额');
Storage::writeJson($secRoot . '/quota-tool/tool-ip-' . hash('sha256', '2.2.2.2') . '.json', ['window_start' => time() - 120, 'window_count' => 99]);
ok($toolQuota->consumeToolMinuteIp('2.2.2.2')['ok'] === true, '跨分钟窗口计数重置');

// 计数文件被写坏时必须拒绝，而不是当成“清零重来”（否则删/截断文件就等于重置限流）
file_put_contents($secRoot . '/quota-tool/tool-ip-' . hash('sha256', '3.3.3.3') . '.json', '{broken json');
eq('STORAGE_UNAVAILABLE', $toolQuota->consumeToolMinuteIp('3.3.3.3')['error'] ?? '', '损坏的工具计数文件 fail-closed');
file_put_contents($secRoot . '/quota-hour/ip-' . hash('sha256', '12.12.12.12') . '.json', 'not-json');
eq('STORAGE_UNAVAILABLE', $hourQuota->consumeRequestIp('12.12.12.12')['error'] ?? '', '损坏的小时计数文件 fail-closed');

// ---------------------------------------------------------------- ToolService 引用门禁
echo "[ToolService 引用门禁]\n";
$kbRoot = __DIR__ . '/fixtures';
$openService = new ToolService([], $kbRoot);
$search = $openService->dispatch('search_references', ['query' => '用神', 'limit' => 3]);
ok($search['ok'] === true, 'search_references 正常返回');
$snippetIds = array_map(fn($s) => (int)($s['id'] ?? -1), $search['data']['snippets'] ?? []);
ok(in_array(1, $snippetIds, true), '检索命中片段 1');
$openRead = $openService->dispatch('read_reference', ['chunk_id' => 1]);
eq(true, $openRead['ok'] ?? null, '未启用门禁时 read_reference 行为不变（向后兼容）');

$gated = new ToolService([], $kbRoot, fn(int $id) => $id === 1);
$denied = $gated->dispatch('read_reference', ['chunk_id' => 2]);
eq('REFERENCE_FORBIDDEN', $denied['error'] ?? '', '未检索过的片段被拒');
ok(!isset($denied['data']['reference']['text']), '被拒时不返回正文');
eq(true, $gated->dispatch('read_reference', ['chunk_id' => 1])['ok'] ?? null, '检索过的片段可展开');
eq('REFERENCE_FORBIDDEN', $gated->dispatch('read_reference', ['chunk_id' => 999])['error'] ?? '', '不存在的 id 同样报禁止（不泄露存在性）');
eq('BAD_REFERENCE', $gated->dispatch('read_reference', [])['error'] ?? '', '缺 chunk_id 报 BAD_REFERENCE');

// ---------------------------------------------------------------- ToolService 检索词白名单
echo "[ToolService 检索词白名单]\n";
$termSvc = new ToolService([], $kbRoot);
$mixed = $termSvc->dispatch('search_references', ['terms' => ['用神', '生造词甲'], 'limit' => 3]);
eq(['用神'], $mixed['data']['terms'] ?? null, '非词表词被丢弃，只留词表内术语');
ok(($mixed['warnings'] ?? []) !== [], '丢弃时给 warnings');
ok(in_array(1, array_map(fn($s) => (int)($s['id'] ?? -1), $mixed['data']['snippets'] ?? []), true), '丢弃后仍命中片段');

$capped = $termSvc->dispatch('search_references', ['terms' => ['用神', '月建', '日辰', '应期', '旬空']]);
eq(3, count($capped['data']['terms'] ?? []), 'terms 一次最多 3 个');
eq(['用神', '月建', '日辰'], $capped['data']['terms'] ?? null, '按原顺序截断');

$allDropped = $termSvc->dispatch('search_references', ['terms' => ['甲甲乙乙', '丙丙丁丁']]);
eq(true, $allDropped['ok'] ?? null, '检索词全被丢弃仍是成功信封');
eq([], $allDropped['data']['terms'] ?? null, '检索词全被丢弃时 terms 为空');
eq([], $allDropped['data']['snippets'] ?? null, '检索词全被丢弃时不返回片段');
ok(in_array('lookup_rule', $allDropped['next'] ?? [], true), '检索词全被丢弃时建议改查规则');

// 不传 terms 时仍按 query 自动取词，不能因为白名单把默认路径也砍了
$auto = $termSvc->dispatch('search_references', ['query' => '用神']);
eq(['用神'], $auto['data']['terms'] ?? null, '不传 terms 时自动取词仍生效');

// id 解析只有一处：tools.php 的额度闸也用它，两边各写一份就会漂（`id` 别名漏在闸外，
// 次数闸就形同虚设——评审实测过 6 次 {"id":1} 全部拿到正文）
eq(1, ToolService::referenceId(['chunk_id' => 1]), 'referenceId 认 chunk_id');
eq(2, ToolService::referenceId(['id' => 2]), 'referenceId 认历史别名 id');
eq(-1, ToolService::referenceId([]), '缺 id 回 -1（不发请求给不存在的片段）');
eq(1, ToolService::referenceId(['chunk_id' => 1, 'id' => 9]), '两个都给时 chunk_id 优先');

// 知识库缺失属于“可公开异常”：给 KB_NOT_BUILT，但文案里不能出现命令 / 文件名 / 路径
$emptyRoot = sys_get_temp_dir() . '/liuyao-no-kb-' . bin2hex(random_bytes(4));
@mkdir($emptyRoot, 0777, true);
$brokenService = new ToolService([], $emptyRoot);
$broken = $brokenService->dispatch('read_reference', ['chunk_id' => 1]);
eq('KB_NOT_BUILT', $broken['error'] ?? '', '知识库缺失回可公开的 KB_NOT_BUILT');
ok(!isset($broken['data']['reference']['text']), '知识库缺失不返回正文');
eq(false, $broken['retryable'] ?? null, 'KB_NOT_BUILT 不可重试');
ok(in_array('lookup_rule', $broken['suggested'] ?? [], true), 'KB_NOT_BUILT 建议改查基础规则');
ok(!preg_match('/Exception|\.php|build-kb|\.mjs|\/kb|liuyao-no-kb/', json_encode($broken, JSON_UNESCAPED_UNICODE) ?: ''), '信封不含类名/命令/路径');
@rmdir($emptyRoot);

// ---------------------------------------------------------------- 可公开异常目录
echo "[可公开异常目录]\n";
$noChart = (new ToolService([]))->dispatch('inspect_chart', []);
eq('NO_CHART', $noChart['error'] ?? '', '没有排盘回 NO_CHART');
eq(false, $noChart['retryable'] ?? null, 'NO_CHART 不可重试（必须先起卦）');
ok(in_array('cast_chart', $noChart['suggested'] ?? [], true), 'NO_CHART 建议先 cast_chart');
ok(!preg_match('/Exception|\.php|RuntimeException/', json_encode($noChart, JSON_UNESCAPED_UNICODE) ?: ''), 'NO_CHART 信封不含类名/路径');

$badCoins = (new ToolService([]))->dispatch('cast_chart', ['coins' => [1, 2, 3, 4, 5, 6]]);
eq('INVALID_COINS', $badCoins['error'] ?? '', '非法爻值回 INVALID_COINS');
eq(false, $badCoins['retryable'] ?? null, 'INVALID_COINS 不可重试');
ok(in_array('cast_chart', $badCoins['suggested'] ?? [], true), 'INVALID_COINS 建议重新起卦');

$chart = ChartTool::cast([7, 8, 9, 6, 7, 8]);
$badSection = (new ToolService(['chart' => $chart], __DIR__ . '/fixtures'))->dispatch('get_facts', ['section' => 'nope']);
eq('BAD_SECTION', $badSection['error'] ?? '', '非法分区回 BAD_SECTION');
ok(in_array('get_facts', $badSection['suggested'] ?? [], true), 'BAD_SECTION 建议重取');

// 未知异常仍然只能拿到通用码，不能把原文/类名塞回信封
$unknown = new PublicToolException('SOMETHING_NEW', 'internal detail that must not leak: /var/www/secret', ['evil_tool']);
eq('TOOL_FAILED', $unknown->errorCode, '未登记的错误码降级成 TOOL_FAILED');
ok(!str_contains($unknown->safeMessage, 'internal detail'), '未登记错误的安全文案不回内部细节');
eq([], $unknown->suggested, '未登记错误不采用调用方给的 suggested');

// ---------------------------------------------------------------- 爻值类型
echo "[ChartTool 爻值类型]\n";
$coinResult = function (array $coins): string {
    try {
        ChartTool::cast($coins);
        return 'OK';
    } catch (PublicToolException $e) {
        return $e->errorCode;
    }
};
eq('OK', $coinResult([6, 7, 8, 9, 7, 8]), '整数直接通过');
eq('OK', $coinResult(['6', '7', '8', '9', '7', '8']), '整数字符串（模型常见输出）仍接受');
eq('INVALID_COINS', $coinResult([6, 7, 8, 9, 7, 8.9]), '浮点 8.9 不再被静默截断成 8');
eq('INVALID_COINS', $coinResult([6, 7, 8, 9, 7, 8.0]), '浮点 8.0 也拒绝（类型不对）');
eq('INVALID_COINS', $coinResult([6, 7, 8, 9, 7, true]), '布尔拒绝');
eq('INVALID_COINS', $coinResult([6, 7, 8, 9, 7, null]), 'null 拒绝');
eq('INVALID_COINS', $coinResult(['6', '7', '8', '9', '7', '8.9']), '带小数的字符串拒绝');
eq('INVALID_COINS', $coinResult([6, 7, 8, 9, 7, 'x']), '非数字字符串拒绝');
eq('INVALID_COINS', $coinResult([6, 7, 8, 9, 7]), '个数不足仍是 INVALID_COINS');

// ---------------------------------------------------------------- LLM 响应裁剪
echo "[LlmProxy 响应裁剪]\n";
$upstream = [
    'id' => 'chatcmpl-upstream-id',
    'object' => 'chat.completion',
    'created' => 1700000000,
    'model' => 'coarena/gpt-6-luna',
    'system_fingerprint' => 'fp_secret',
    'choices' => [[
        'index' => 0,
        'message' => ['role' => 'assistant', 'content' => 'ARR', 'reasoning' => '思维链不要出站', 'refusal' => null],
        'finish_reason' => 'stop',
    ]],
    'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 5, 'total_tokens' => 16],
];
$clean = LlmProxy::sanitizeResponse($upstream);
ok(!isset($clean['id']), '上游 request id 被裁掉');
ok(!isset($clean['model']), '上游模型标识被裁掉');
ok(!isset($clean['system_fingerprint']), 'system_fingerprint 被裁掉');
ok(!isset($clean['choices'][0]['message']['reasoning']), 'reasoning 全文不出站');
eq('ARR', $clean['choices'][0]['message']['content'], 'content 保留');
eq('stop', $clean['choices'][0]['finish_reason'], 'finish_reason 保留');
eq(16, $clean['usage']['total_tokens'], 'usage.total_tokens 保留（预算结算要用）');

$withTools = ['choices' => [[
    'index' => 0,
    'message' => [
        'role' => 'assistant',
        'content' => null,
        'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_facts', 'arguments' => '{}']]],
    ],
]]];
$cleanTools = LlmProxy::sanitizeResponse($withTools);
eq('get_facts', $cleanTools['choices'][0]['message']['tool_calls'][0]['function']['name'] ?? '', 'tool_calls 原样透传');
ok(array_key_exists('content', $cleanTools['choices'][0]['message']), 'content 为 null 时字段仍存在');
eq(null, $cleanTools['choices'][0]['message']['content'], '工具调用轮次的 content 保持 null，不被改写成空串');

// content 的四种形态：键缺失 / 显式 null / 字符串 / 非字符串（分段数组、数字）
$contentCase = static function ($message): array {
    $r = LlmProxy::sanitizeResponse(['choices' => [['index' => 0, 'message' => $message]]]);
    return $r['choices'][0]['message'];
};
eq('', $contentCase(['role' => 'assistant'])['content'], 'content 键缺失时补空串');
eq(null, $contentCase(['role' => 'assistant', 'content' => null])['content'], 'content 显式 null 时保留 null');
eq('ARR', $contentCase(['role' => 'assistant', 'content' => 'ARR'])['content'], 'content 字符串原样保留');
$warned = null;
set_error_handler(static function (int $no, string $str) use (&$warned): bool {
    $warned = $str;
    return true;
});
$arrayContent = $contentCase(['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'ARR']]]);
$numContent = $contentCase(['role' => 'assistant', 'content' => 123]);
restore_error_handler();
eq('', $arrayContent['content'], 'content 为分段数组时丢掉，不把 "Array" 当正文');
eq('', $numContent['content'], 'content 为数字时丢掉');
eq(null, $warned, 'content 非字符串时不产生 PHP notice（Array to string conversion）');

// ---------------------------------------------------------------- ClientIp 真实 IP 收口
echo "[ClientIp]\n";
$trustedLoopback = '127.0.0.1,::1';

// 默认只信回环：公网来源即便带了 X-Real-IP 也必须被无视，否则等于给每个人一个换 IP 按钮
$spoof = ClientIp::from(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_REAL_IP' => '198.51.100.7'], $trustedLoopback);
eq('203.0.113.9', $spoof['ip'], '非可信来源伪造 X-Real-IP 无效');
eq('remote', $spoof['source'], '非可信来源的 source 是 remote');

$spoof2 = ClientIp::from(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1'], $trustedLoopback);
eq('203.0.113.9', $spoof2['ip'], '非可信来源伪造 X-Forwarded-For 同样无效');

// 可信代理（回环）给的头才采用
$viaProxy = ClientIp::from(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '198.51.100.7'], $trustedLoopback);
eq('198.51.100.7', $viaProxy['ip'], '可信代理下采用 X-Real-IP');
eq('real_ip', $viaProxy['source'], 'source 标成 real_ip');
eq('2001:db8::1', ClientIp::from(['REMOTE_ADDR' => '::1', 'HTTP_X_REAL_IP' => '2001:db8::1'], $trustedLoopback)['ip'], 'IPv6 回环同样识别');

// XFF 是累积链：从右往左第一个不可信的才是客户端
$chain = ClientIp::from(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.7, 10.1.1.1'], $trustedLoopback);
eq('10.1.1.1', $chain['ip'], 'XFF 取最右侧不可信跳');
eq('x_forwarded_for', $chain['source'], 'source 标成 x_forwarded_for');
$chain2 = ClientIp::from(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.7, 10.1.1.1'], '127.0.0.1,10.0.0.0/8');
eq('198.51.100.7', $chain2['ip'], '把 10/8 也算可信后继续往左走');
$allTrusted = ClientIp::from(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '127.0.0.2'], $trustedLoopback . ',127.0.0.2');
eq('fallback', $allTrusted['source'], '整条链都可信时标成 fallback（说明代理没给出真实 IP）');

// 垃圾值不许进限额的键里
$junk = ClientIp::from(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => 'not-an-ip'], $trustedLoopback);
eq('127.0.0.1', $junk['ip'], '非法 X-Real-IP 退回 REMOTE_ADDR');
eq('', ClientIp::clean('1.2.3.4:65535 oops'), 'clean 拒绝带尾巴的垃圾');
eq('1.2.3.4', ClientIp::clean('1.2.3.4:8080'), 'clean 去掉 IPv4 端口');
eq('2001:db8::2', ClientIp::clean('[2001:db8::2]:443'), 'clean 去掉 IPv6 方括号与端口');
eq('unknown', ClientIp::from([], $trustedLoopback)['ip'], '没有 REMOTE_ADDR 时给 unknown 而不是空串');

// 配置为"谁都不信"
eq('127.0.0.1', ClientIp::from(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '198.51.100.7'], '')['ip'], '可信列表为空时连回环都不信');
ok(ClientIp::inCidr('192.168.1.7', '192.168.0.0/16'), 'CIDR 命中');
ok(!ClientIp::inCidr('192.169.1.7', '192.168.0.0/16'), 'CIDR 不命中');
ok(ClientIp::inCidr('10.1.2.3', '10.0.0.0/8'), '/8 命中');
ok(!ClientIp::inCidr('10.1.2.3', '10.0.0.0/33'), '非法前缀 fail-closed');
ok(!ClientIp::inCidr('10.1.2.3', 'nonsense/8'), '非法子网 fail-closed');
ok(ClientIp::inCidr('2001:db8::5', '2001:db8::/32'), 'IPv6 CIDR 命中');

// 非字节边界最容易写错（掩码要 `0xFF << (8 - rest)`），这里逐段钉住
ok(ClientIp::inCidr('10.15.255.255', '10.0.0.0/12'), '/12 命中（跨字节掩码）');
ok(!ClientIp::inCidr('10.16.0.0', '10.0.0.0/12'), '/12 不命中（10.15 之后越界）');
ok(ClientIp::inCidr('192.168.1.128', '192.168.1.128/25'), '/25 下界命中');
ok(ClientIp::inCidr('192.168.1.254', '192.168.1.128/25'), '/25 段内命中');
ok(!ClientIp::inCidr('192.168.1.127', '192.168.1.128/25'), '/25 上界外不命中');
ok(ClientIp::inCidr('1.2.3.4', '0.0.0.0/0'), '/0 全匹配');
ok(ClientIp::inCidr('1.2.3.4', '1.2.3.4/32'), '/32 精确命中');
ok(!ClientIp::inCidr('1.2.3.5', '1.2.3.4/32'), '/32 邻地址不命中');
ok(!ClientIp::inCidr('1.2.3.4', '1.2.3.0'), '缺前缀 fail-closed');
ok(!ClientIp::inCidr('1.2.3.4', '::/0'), 'IPv4 不会被 IPv6 /0 匹配（长度不等直接 false）');
ok(!ClientIp::inCidr('2001:db8::1', '0.0.0.0/0'), 'IPv6 不会被 IPv4 /0 匹配');

// IPv4-mapped IPv6 与 IPv4 是不同的键：默认列表匹配不上时只会退化成单桶
// （不会放行），但运维要能从 remote_trusted=false 看出来，所以这里把行为钉住。
ok(!ClientIp::isTrusted('::ffff:127.0.0.1', $trustedLoopback), 'IPv4-mapped 回环不匹配默认可信列表');

// 两个头互相校验：一致就采用，矛盾就谁都不信
$agree = ClientIp::from([
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_X_REAL_IP' => '198.51.100.7',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
], $trustedLoopback);
eq('198.51.100.7', $agree['ip'], '两个头一致时采用');
eq('real_ip', $agree['source'], '一致时 source 仍是 real_ip');

$conflict = ClientIp::from([
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_X_REAL_IP' => '203.0.113.9',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
], $trustedLoopback);
eq('127.0.0.1', $conflict['ip'], '两个头矛盾时退回 REMOTE_ADDR（宁可退成单桶，也不采信伪造值）');
eq('conflict', $conflict['source'], '矛盾时 source 标成 conflict，运维能看出来');

// 客户端在 XFF 左侧塞伪造前缀，真实值在最右
$spoofPrefix = ClientIp::from([
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7',
], $trustedLoopback);
eq('198.51.100.7', $spoofPrefix['ip'], 'XFF 左侧伪造前缀不影响结果');

// 下面三条钉的是 DEPLOY.md 7.1 那张失败模式表，防止文档与行为再次漂移。
// 只覆盖 X-Real-IP、客户端也没发 XFF：正常，不该判矛盾。
$onlyReal = ClientIp::from(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '198.51.100.7'], $trustedLoopback);
eq('real_ip', $onlyReal['source'], '只覆盖 X-Real-IP 且没有 XFF 时正常工作');

// 只覆盖 X-Real-IP、客户端发了矛盾但**可信**的 XFF：XFF 那跳被当可信跳过，不触发矛盾。
// 这条很容易写错成"发任何矛盾 XFF 都能打瘫全站"——实际要求那个值不可信。
$trustedXff = ClientIp::from([
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_X_REAL_IP' => '198.51.100.7',
    'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
], $trustedLoopback);
eq('real_ip', $trustedXff['source'], 'XFF 只含可信跳时不会触发矛盾（伪造值必须不可信才生效）');
eq('198.51.100.7', $trustedXff['ip'], '此时仍按 X-Real-IP 取到真实客户端');

// 多级代理：DEPLOY.md 7.1 第三条性质说的就是这个分工，两条都要钉住，
// 否则"每层都写就会 conflict"这种想当然的说法会再次混进文档。
// (a) 中间跳在可信列表里（同机两级）：两个头都是中间跳地址，但 XFF 最右跳被跳过，
//     取到真实客户端 ≠ X-Real-IP → conflict。
$multiSame = ClientIp::from([
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_X_REAL_IP' => '127.0.0.1',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.9, 127.0.0.1',
], $trustedLoopback);
eq('conflict', $multiSame['source'], '同机两级、每层都写 -> conflict（中间跳在可信列表里）');

// (b) 中间跳不在可信列表里（异机反代）：两个头都等于中间跳地址 → **不报错**，
//     只是所有人塌缩成中间跳这一个桶。这正是"文档不能承诺 conflict"的原因。
$multiRemote = ClientIp::from([
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_X_REAL_IP' => '10.0.0.2',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.9, 10.0.0.2',
], $trustedLoopback);
eq('real_ip', $multiRemote['source'], '异机中间跳、每层都写 -> 不报错（source 仍是 real_ip）');
eq('10.0.0.2', $multiRemote['ip'], '此时 ip 是中间跳地址（单桶），只能靠 ?action=ip 看出来');

// 会话 IP 绑定必须跟着真实 IP 走：反代后面若仍然绑 REMOTE_ADDR，
// 所有用户都是同一个"IP"，绑定等于没有
$ipGuard = new RequestGuard(
    new TokenService('clientip-secret', 1800),
    new SessionStore($secRoot . '/clientip-sessions', 1800),
    new Quota($secRoot . '/clientip-quota', ['mint_hour_ip' => 100])
);
$viaA = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '198.51.100.7', 'HTTP_USER_AGENT' => 'UA-IP'];
$issuedViaProxy = $ipGuard->issue($viaA);
ok(($issuedViaProxy['ok'] ?? false) === true, '通过可信代理签发成功');
$sameIp = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '198.51.100.7', 'HTTP_USER_AGENT' => 'UA-IP', 'HTTP_X_LIUYAO_TOKEN' => (string)$issuedViaProxy['token']];
ok(($ipGuard->authenticate($sameIp)['ok'] ?? false) === true, '同一真实 IP 重放可认证');
$otherIp = $sameIp;
$otherIp['HTTP_X_REAL_IP'] = '198.51.100.8';
eq('TOKEN_IP_MISMATCH', $ipGuard->authenticate($otherIp)['error'] ?? '', '换真实 IP 重放被拒（绑定的是真实 IP 而非代理地址）');

// ---------------------------------------------------------------- 并发槽位（#41）
echo "[Concurrency]\n";
$slotQuota = new Quota($secRoot . '/concurrency');

$a1 = $slotQuota->acquireSlot('t', 2, 300);
ok(($a1['ok'] ?? false) === true, '空池第 1 个槽位能抢到');
eq(1, (int)($a1['holders'] ?? -1), '抢到后占用数为 1');
ok((string)($a1['slot'] ?? '') !== '', '抢到时会返回一个非空 slot id');

$a2 = $slotQuota->acquireSlot('t', 2, 300);
$a3 = $slotQuota->acquireSlot('t', 2, 300);
ok(($a2['ok'] ?? false) === true, '上限内的第 2 个槽位能抢到');
ok(($a3['ok'] ?? true) === false, '超过上限的第 3 个必须被拒');
eq('CONCURRENCY_LIMITED', (string)($a3['error'] ?? ''), '拒绝时错误码是 CONCURRENCY_LIMITED');
eq(2, $slotQuota->slotHolders('t', 300), '被拒时不会把占用数弄成 3');

// 释放必须能精确释放自己那一个
$slotQuota->releaseSlot('t', (string)$a1['slot']);
eq(1, $slotQuota->slotHolders('t', 300), '释放一个后占用数回到 1');
$a4 = $slotQuota->acquireSlot('t', 2, 300);
ok(($a4['ok'] ?? false) === true, '释放后能重新抢到');

// 幂等：同一个 slot 释放两次不能把别人的也删掉
$slotQuota->releaseSlot('t', (string)$a1['slot']);
eq(2, $slotQuota->slotHolders('t', 300), '重复释放同一个 slot 不会误删其它占位');
$slotQuota->releaseSlot('t', 'not-exists');
eq(2, $slotQuota->slotHolders('t', 300), '释放不存在的 slot 是无操作');

// 进程被硬切时的兜底：过期占位必须被回收，否则崩溃几次这个维度就永久少槽
$slotQuota->releaseSlot('t', (string)$a2['slot']);
$slotQuota->releaseSlot('t', (string)$a4['slot']);
// ttl 参数传 30（下限），文件里写入的时间是"现在"，所以这里换一个 ttl 判断视角来验证：
// 直接构造一个 at 很早的占位，模拟崩溃留下的槽。
$staleFile = $secRoot . '/concurrency/slots-t.json';
$stale = json_decode((string)file_get_contents($staleFile), true);
$stale['holders'][] = ['id' => 'dead-process', 'at' => time() - 100000];
file_put_contents($staleFile, json_encode($stale));
eq(0, $slotQuota->slotHolders('t', 300), '过期占位不计入占用数');
$reclaim = $slotQuota->acquireSlot('t', 2, 300);
ok(($reclaim['ok'] ?? false) === true, '过期占位会被下一次 acquire 顺手回收');
eq(1, $slotQuota->slotHolders('t', 300), '回收后池子里只剩刚抢到的这个');
$raw = json_decode((string)file_get_contents($staleFile), true);
$ids = array_column((array)($raw['holders'] ?? []), 'id');
ok(!in_array('dead-process', $ids, true), '过期占位已从文件里删除（不是仅不计入）');
$slotQuota->releaseSlot('t', (string)$reclaim['slot']);
eq(0, $slotQuota->slotHolders('t', 300), '释放后池子空了');

// limit <= 0 = 不限，且不写文件
$offQuota = new Quota($secRoot . '/concurrency-off');
$off = $offQuota->acquireSlot('t', 0, 300);
ok(($off['ok'] ?? false) === true, 'limit=0 表示不限，永远抢得到');
eq('', (string)($off['slot'] ?? 'x'), '限制关闭时不产生占位 id（没有要释放的东西）');
ok(!is_file($secRoot . '/concurrency-off/slots-t.json'), '限制关闭时不写槽位文件');

// 不同名字的池互不影响（每 IP 与全局是两档独立的池）
$sharedQuota = new Quota($secRoot . '/concurrency-ns');
$p1 = $sharedQuota->acquireSlot('llm-ip', 1, 300);
$p2 = $sharedQuota->acquireSlot('llm-global', 1, 300);
ok(($p1['ok'] ?? false) === true && ($p2['ok'] ?? false) === true, 'llm-ip 与 llm-global 是两个独立的池');
ok(($sharedQuota->acquireSlot('llm-ip', 1, 300)['ok'] ?? true) === false, 'llm-ip 占满不影响另一个池，但自己会拒');
$sharedQuota->releaseSlot('llm-ip', (string)$p1['slot']);
$sharedQuota->releaseSlot('llm-global', (string)$p2['slot']);

// 并发下不超发：多进程同时抢 limit=1 的池，只能有一个成功
$concDir = $secRoot . '/concurrency-race';
$raceProcs = [];
$raceOk = 0;
$raceLimited = 0;
for ($i = 0; $i < 6; $i++) {
    $code = 'require ' . var_export(__DIR__ . '/../autoloader.php', true) . ';'
        . '$q = new LiuYao\\Security\\Quota(' . var_export($concDir, true) . ');'
        . '$r = $q->acquireSlot("race", 1, 60);'
        . 'echo ($r["ok"] ?? false) ? "OK" : "NO";';
    $script = tempnam(sys_get_temp_dir(), 'liuyao-race-') . '.php';
    file_put_contents($script, '<?php ' . $code);
    $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($proc)) {
        $raceProcs[] = [$proc, $pipes, $script];
    }
}
foreach ($raceProcs as [$proc, $pipes, $script]) {
    $out = trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    @unlink($script);
    if ($out === 'OK') {
        $raceOk++;
    } elseif ($out === 'NO') {
        $raceLimited++;
    }
}
eq(1, $raceOk, '6 个进程同时抢 limit=1 的池，只有一个成功');
eq(5, $raceLimited, '其余 5 个拿到 CONCURRENCY_LIMITED');

echo "========================================\n";
echo "  通过: {$pass}\n";
echo "  失败: {$fail}\n";
echo "  总测试: " . ($pass + $fail) . "\n";
echo "========================================\n";

// 清理临时目录
$cleanup = function (string $dir) use (&$cleanup): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach ((array)glob($dir . '/*') as $item) {
        if (is_dir($item) && !is_link($item)) {
            $cleanup($item);
        } else {
            @unlink($item);
        }
    }
    @rmdir($dir);
};
$cleanup($secRoot);

if ($fail > 0) {
    echo "  警告: 存在未通过的测试用例。\n";
    exit(1);
}
echo "  所有测试通过。\n";
exit(0);
