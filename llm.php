<?php

/**
 * 服务端 LLM 代理入口
 *
 * GET  ?action=health  只返回 { hasKey, gate, unlocked }（不回模型名 / base_url / 推理档位）
 * POST { messages, tools?, tool_choice? }
 *
 * 认证：X-Liuyao-Token（由 /api.php?action=session 签发），服务端校验 HMAC 签名、
 *       会话过期与 IP/UA 绑定；不再存在“无 Origin 直接放行”的匿名通道。
 * 解锁：配置了访问口令时还要求 X-Liuyao-Unlock（由 /api.php?action=unlock 签发），
 *       没解锁只有排盘可用（#71）。
 * 配额：每 session 请求数、每 IP 小时请求数、每 IP 日 token、全局日 token，
 *       以及**并发槽位**（每 IP / 全局各一档）——最后这条限的是"同时在跑几个"，
 *       只限次数挡不住一个 240 秒的长请求占住 worker。
 * 上限：消息条数/长度、工具数量与白名单；输出 token 由服务端封顶，客户端传的无效。
 * 传输：只支持非流式，stream:true 直接拒绝（避免长连接占满 PHP worker）。
 *
 * 前端永远不接触 API Key；base_url / model / reasoning 由服务端
 * agent-config.local.php 或环境变量决定。
 */

ini_set('display_errors', 0);
ini_set('zlib.output_compression', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Shanghai');
set_time_limit(240);

require_once __DIR__ . '/autoloader.php';

use LiuYao\Agent\LlmProxy;
use LiuYao\Security\AccessGate;
use LiuYao\Security\ClientIp;
use LiuYao\Security\LlmRequestValidator;
use LiuYao\Security\RequestGuard;

header_remove('X-Powered-By');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');

function llm_reply_error(int $status, string $error, string $message = ''): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    $payload = ['ok' => false, 'error' => $error];
    if ($message !== '') {
        $payload['message'] = $message;
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// Origin 只当 CSRF 防护：无 Origin 的脚本请求同样必须带令牌，它不是认证边界。
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $originHost = parse_url($origin, PHP_URL_HOST) ?: '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $host = preg_replace('/:\d+$/', '', $host);
    $allowed = [$host, 'localhost', '127.0.0.1'];
    if (!in_array($originHost, $allowed, true)) {
        llm_reply_error(403, 'FORBIDDEN_ORIGIN');
    }
}

$proxy = new LlmProxy();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $action = $_GET['action'] ?? '';
    header('Content-Type: application/json; charset=utf-8');
    if ($action === 'health') {
        // 只暴露"服务端是否配了 key"与"要不要口令"，模型名 / 推理档位 / 网关地址一律不对外
        $healthGate = new AccessGate();
        echo json_encode([
            'ok' => true,
            'data' => [
                'hasKey' => $proxy->hasKey(),
                // 前端据此决定"没票据时要不要弹口令框"：没配口令的部署不该被拦
                'gate' => $healthGate->enabled(),
                'unlocked' => $healthGate->enabled() ? $healthGate->read($_SERVER)['ok'] : true,
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['ok' => false, 'error' => 'UNKNOWN_ACTION'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: GET, POST');
    llm_reply_error(405, 'METHOD_NOT_ALLOWED');
}

// 1) 认证：未认证请求不消耗配额，也打不到上游
$guard = new RequestGuard();
$auth = $guard->authenticate($_SERVER);
if (!$auth['ok']) {
    llm_reply_error(401, (string)($auth['error'] ?? 'UNAUTHORIZED'), '需要有效的会话令牌');
}

$sid = (int)$auth['sid'];
// 真实客户端 IP：反代场景下 REMOTE_ADDR 是代理地址，直接拿来当限额键会塌缩成单桶
$ip = ClientIp::ip($_SERVER);
$limits = $guard->quota()->limits();

// 1.5) 访问口令（#71）：只有解锁过的访客能用解卦，没解锁的还能排盘（那走 /api.php）。
//      放在槽位与配额之前——被挡住的请求不该占并发槽，也不该烧额度。
$gate = new AccessGate();
if ($gate->enabled()) {
    $unlock = $gate->read($_SERVER);
    if (!$unlock['ok']) {
        llm_reply_error(403, 'LOCKED', '解卦需要先输入访问口令');
    }
}

// 2) 并发槽位：限"同时在跑几个上游请求"。
//    只限次数挡不住长请求——set_time_limit(240) 下一个请求就能占住一个 worker，
//    十来个并发就把 php-fpm 池吃光，连 /api.php 排盘都会跟着无响应（issue #41）。
//    **必须放在请求次数配额之前**：满员时返回 SERVER_BUSY，客户端会按 Retry-After
//    轮询重试，每次重试都会走到这里；如果配额先扣，一次排队（默认 5s 一次、最多 300s）
//    就能把 session 配额（40）和 IP 小时配额（60）耗光，用户排到一半变成 QUOTA_EXCEEDED（#74 评审）。
$concIp = (int)($limits['llm_conc_ip'] ?? 1);
$concGlobal = (int)($limits['llm_conc_global'] ?? 3);
$slotTtl = max(30, (int)($limits['llm_slot_ttl'] ?? 300));

$heldSlots = [];
$releaseSlots = static function () use (&$heldSlots, $guard): void {
    foreach ($heldSlots as $slotName => $slotId) {
        $guard->quota()->releaseSlot((string)$slotName, (string)$slotId);
    }
    $heldSlots = [];
};
// llm_reply_error() 用的是 exit，而 exit **不会**执行 finally；进程被硬切时也一样。
// 所以释放除了 finally 之外还要挂一层 shutdown 钩子，releaseSlot 本身是幂等的。
// 钩子必须在这里就挂上：下面任何一处 llm_reply_error()（含配额不足）都会 exit，
// 靠它把已经拿到的槽位退掉，否则一次被拒的请求会白占槽位到 TTL。
register_shutdown_function($releaseSlots);

// 槽位名必须带 IP：原来写死成 'llm-ip'，所有访客共用同一个文件，
// "每 IP 并发 1"实际变成"全站并发 1"（issue #67）。
$ipSlotName = 'llm-ip-' . hash('sha256', $ip);
$ipSlot = $guard->quota()->acquireSlot($ipSlotName, $concIp, $slotTtl);
if (!$ipSlot['ok']) {
    if ((string)($ipSlot['error'] ?? '') === 'STORAGE_UNAVAILABLE') {
        llm_reply_error(503, 'STORAGE_UNAVAILABLE', '服务暂时不可用，请稍后再试');
    }
    header('Retry-After: ' . max(2, (int)($limits['llm_queue_retry'] ?? 5)));
    llm_reply_error(429, 'CONCURRENCY_LIMITED', '已有一次解卦正在进行，请等它结束再试');
}
if ((string)($ipSlot['slot'] ?? '') !== '') {
    $heldSlots[$ipSlotName] = (string)$ipSlot['slot'];
}

$globalSlot = $guard->quota()->acquireSlot('llm-global', $concGlobal, $slotTtl);
if (!$globalSlot['ok']) {
    $releaseSlots();
    if ((string)($globalSlot['error'] ?? '') === 'STORAGE_UNAVAILABLE') {
        llm_reply_error(503, 'STORAGE_UNAVAILABLE', '服务暂时不可用，请稍后再试');
    }
    // 全站并发满了不是"失败"，是"要排队"：给 Retry-After，前端据此轮询重试（issue #67）。
    // 这里不做服务端排队——PHP 进程在等待期间同样占着 worker，那正是 #41 要避免的。
    // 因此文案只说"稍候重试"，不承诺服务端已经替你排上了队。
    header('Retry-After: ' . max(2, (int)($limits['llm_queue_retry'] ?? 5)));
    llm_reply_error(429, 'SERVER_BUSY', '当前解卦请求较多，请稍候重试');
}
if ((string)($globalSlot['slot'] ?? '') !== '') {
    $heldSlots['llm-global'] = (string)$globalSlot['slot'];
}

// 3) 会话内请求配额
$sessionQuota = $guard->sessions()->consumeRequest($sid, (int)($limits['req_session'] ?? 40));
if (!$sessionQuota['ok']) {
    $error = (string)($sessionQuota['error'] ?? 'QUOTA_EXCEEDED');
    llm_reply_error($error === 'STORAGE_UNAVAILABLE' ? 503 : 429, $error, '当前会话请求次数已达上限');
}

// 4) 每 IP 小时请求配额（换令牌也绕不开）
$ipQuota = $guard->quota()->consumeRequestIp($ip);
if (!$ipQuota['ok']) {
    $error = (string)($ipQuota['error'] ?? 'RATE_LIMITED');
    llm_reply_error($error === 'STORAGE_UNAVAILABLE' ? 503 : 429, $error, '请求过于频繁，请稍后再试');
}

// 5) 请求体校验
$raw = file_get_contents('php://input');
$body = json_decode($raw ?: '{}', true);
if (!is_array($body)) {
    llm_reply_error(400, 'BAD_REQUEST', '请求体不是合法 JSON');
}

$validator = new LlmRequestValidator($limits);
$valid = $validator->validate($body);
if (!$valid['ok']) {
    llm_reply_error(400, (string)($valid['error'] ?? 'BAD_REQUEST'), (string)($valid['message'] ?? ''));
}

// 6) 预算：原子预留（检查 + 计入在同一把锁里），请求结束后按实际 usage 结算
//    拍脑袋的“先检查再用”在并发下会一起放行，这里换成 reserve → 请求 → settle。
$estimate = (int)($valid['estimated_tokens'] ?? ((int)ceil(((int)($valid['chars'] ?? 0)) / 4) + 512));
$budget = $guard->quota()->reserveBudget($ip, $estimate);
if (!$budget['ok']) {
    $releaseSlots();
    $error = (string)($budget['error'] ?? 'IP_BUDGET_EXCEEDED');
    if ($error === 'BUDGET_EXHAUSTED') {
        llm_reply_error(503, $error, '本地全局日 token 预算已用尽，请稍后再试（不是模型账户额度）');
    }
    if ($error === 'IP_BUDGET_EXCEEDED') {
        llm_reply_error(429, $error, '本地每 IP 日 token 预算已用尽，请稍后再试（不是模型账户额度）');
    }
    llm_reply_error(429, $error, '本地日 token 预算已用尽，请稍后再试（不是模型账户额度）');
}
$reservation = (array)($budget['reservation'] ?? []);

header('Content-Type: application/json; charset=utf-8');
try {
    $response = $proxy->chat($body);
} catch (Throwable $e) {
    // 细节只进服务端日志，响应不暴露上游模型标识 / request id / 内部路径
    error_log('liuyao llm: ' . $e->getMessage());
    // 上游没消费 token：把预留全退，否则一次失败请求会永久吃掉预算
    $guard->quota()->settleReservation($reservation, 0);
    llm_reply_error(502, 'LLM_ERROR', '模型服务暂不可用，请稍后再试');
}

$usage = (int)($response['usage']['total_tokens'] ?? 0);
if ($usage <= 0) {
    $usage = $estimate;
}
$guard->quota()->settleReservation($reservation, $usage);
$guard->sessions()->addTokens($sid, $usage);
// 成功路径也显式释放：别把回收完全指望 shutdown 钩子（那会让槽位的释放时机
// 拖到响应发送之后，并发场景下白白少一个可用槽位）
$releaseSlots();

echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
