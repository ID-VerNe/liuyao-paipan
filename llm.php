<?php

/**
 * 服务端 LLM 代理入口
 *
 * GET  ?action=health  只返回 { hasKey: bool }（不回模型名 / base_url / 推理档位）
 * POST { messages, tools?, tool_choice? }
 *
 * 认证：X-Liuyao-Token（由 /api.php?action=session 签发），服务端校验 HMAC 签名、
 *       会话过期与 IP/UA 绑定；不再存在“无 Origin 直接放行”的匿名通道。
 * 配额：每 session 请求数、每 IP 小时请求数、每 IP 日 token、全局日 token。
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
        // 只暴露“服务端是否配了 key”，模型名 / 推理档位 / 网关地址一律不对外
        echo json_encode(['ok' => true, 'data' => ['hasKey' => $proxy->hasKey()]], JSON_UNESCAPED_UNICODE);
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

// 2) 会话内请求配额
$sessionQuota = $guard->sessions()->consumeRequest($sid, (int)($limits['req_session'] ?? 40));
if (!$sessionQuota['ok']) {
    $error = (string)($sessionQuota['error'] ?? 'QUOTA_EXCEEDED');
    llm_reply_error($error === 'STORAGE_UNAVAILABLE' ? 503 : 429, $error, '当前会话请求次数已达上限');
}

// 3) 每 IP 小时请求配额（换令牌也绕不开）
$ipQuota = $guard->quota()->consumeRequestIp($ip);
if (!$ipQuota['ok']) {
    $error = (string)($ipQuota['error'] ?? 'RATE_LIMITED');
    llm_reply_error($error === 'STORAGE_UNAVAILABLE' ? 503 : 429, $error, '请求过于频繁，请稍后再试');
}

// 4) 请求体校验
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

// 5) 预算：原子预留（检查 + 计入在同一把锁里），请求结束后按实际 usage 结算
//    拍脑袋的“先检查再用”在并发下会一起放行，这里换成 reserve → 请求 → settle。
$estimate = (int)($valid['estimated_tokens'] ?? ((int)ceil(((int)($valid['chars'] ?? 0)) / 4) + 512));
$budget = $guard->quota()->reserveBudget($ip, $estimate);
if (!$budget['ok']) {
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

echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
