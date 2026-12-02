<?php

/**
 * Agent ToolCore HTTP 入口
 *
 * POST /tools.php
 * Body:
 * {
 *   "tool": "get_facts",
 *   "args": { "section": "yingqi" },
 *   "case": {
 *     "chart": {...},
 *     "question": "今晚几点出门跑步比较合适",
 *     "category": "出行",
 *     "gender": "未指定"
 *   }
 * }
 *
 * GET /tools.php?action=stats  只返回计数（片段数 / 词条数 / 书目数）
 *
 * 返回统一信封 { ok, summary, data, refs, next, warnings }。
 * 本接口不持有跨请求状态；case 由浏览器 AgentLoop 维护，
 * 但“哪些参考片段被检索过”记在服务端会话里，read_reference 只能展开这些片段。
 *
 * 认证：X-Liuyao-Token（/api.php?action=session 签发），未认证不发 KB、不进工具分发。
 * 限额：每 session 工具调用数、每 IP 每分钟工具调用数、请求体大小。
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Shanghai');
set_time_limit(60);

require_once __DIR__ . '/autoloader.php';

use LiuYao\Agent\KnowledgeBase;
use LiuYao\Agent\PublicToolException;
use LiuYao\Agent\ToolService;
use LiuYao\Security\RequestGuard;

/**
 * @param array<string, mixed> $payload
 */
function tools_reply(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function tools_error(int $status, string $error, string $message = ''): void
{
    $payload = ['ok' => false, 'error' => $error];
    if ($message !== '') {
        $payload['message'] = $message;
    }
    tools_reply($status, $payload);
}

header_remove('X-Powered-By');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Liuyao-Token, Authorization');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// 只有 GET（stats）与 POST（工具调用）两种方法
if (!in_array(($_SERVER['REQUEST_METHOD'] ?? 'GET'), ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    tools_error(405, 'METHOD_NOT_ALLOWED');
}

// Origin 只当 CSRF 防护，不是认证边界
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $originHost = parse_url($origin, PHP_URL_HOST) ?: '';
    $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    if (!in_array($originHost, [$host, 'localhost', '127.0.0.1'], true)) {
        tools_error(403, 'FORBIDDEN_ORIGIN');
    }
}

try {
    // 1) 认证：未认证不加载 5.7MB 知识库，也不进入任何工具分支
    $guard = new RequestGuard();
    $auth = $guard->authenticate($_SERVER);
    if (!$auth['ok']) {
        tools_error(401, (string)($auth['error'] ?? 'UNAUTHORIZED'), '需要有效的会话令牌');
    }
    $sid = (int)$auth['sid'];
    $sessions = $guard->sessions();
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $limits = $guard->quota()->limits();
    $maxBytes = max(1, (int)($limits['tool_payload_bytes'] ?? 2000000));

    // 2) 统计：只回计数，不暴露 PHP 版本、构建时间、书目清单
    if (($_GET['action'] ?? '') === 'stats') {
        $minute = $guard->quota()->consumeToolMinuteIp($ip);
        if (!$minute['ok']) {
            tools_error(($minute['error'] ?? '') === 'STORAGE_UNAVAILABLE' ? 503 : 429, (string)($minute['error'] ?? 'RATE_LIMITED'), '请求过于频繁，请稍后再试');
        }
        $stats = (new KnowledgeBase())->stats();
        tools_reply(200, [
            'ok' => true,
            'data' => [
                'chunks' => (int)($stats['chunks'] ?? 0),
                'terms' => (int)($stats['terms'] ?? 0),
                'books' => count((array)($stats['books'] ?? [])),
            ],
        ]);
    }

    // 3) 请求体大小：先看 Content-Length，避免把超大 case/draft 读进来打 CPU
    $declared = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($declared > $maxBytes) {
        tools_error(413, 'PAYLOAD_TOO_LARGE', '请求体过大');
    }

    // 4) 会话内工具调用配额 + 每 IP 每分钟配额
    $callQuota = $sessions->consumeToolCall($sid, (int)($limits['tool_calls_session'] ?? 240));
    if (!$callQuota['ok']) {
        $error = (string)($callQuota['error'] ?? 'QUOTA_EXCEEDED');
        tools_error($error === 'STORAGE_UNAVAILABLE' ? 503 : 429, $error, '当前会话工具调用次数已达上限');
    }
    $minute = $guard->quota()->consumeToolMinuteIp($ip);
    if (!$minute['ok']) {
        $error = (string)($minute['error'] ?? 'RATE_LIMITED');
        tools_error($error === 'STORAGE_UNAVAILABLE' ? 503 : 429, $error, '工具请求过于频繁，请稍后再试');
    }

    // 5) 解析请求
    $raw = file_get_contents('php://input');
    if (strlen($raw) > $maxBytes) {
        tools_error(413, 'PAYLOAD_TOO_LARGE', '请求体过大');
    }
    $body = json_decode($raw ?: '{}', true);
    if (!is_array($body)) {
        tools_error(400, 'BAD_JSON', '请求体不是合法 JSON');
    }

    $tool = trim((string)($body['tool'] ?? $_GET['tool'] ?? ''));
    if ($tool === '') {
        tools_error(400, 'MISSING_TOOL', '缺少 tool');
    }

    $args = is_array($body['args'] ?? null) ? $body['args'] : [];
    $case = is_array($body['case'] ?? null) ? $body['case'] : [];

    // 6) 分发。read_reference 只放行本会话检索到过的片段
    $service = new ToolService($case, null, function (int $chunkId) use ($sessions, $sid): bool {
        return $sessions->hasRef($sid, $chunkId);
    });
    $result = $service->dispatch($tool, $args);

    // 7) search_references 返回的片段记进会话，供 read_reference 展开
    if ($tool === 'search_references' && !empty($result['ok'])) {
        foreach ((array)($result['data']['snippets'] ?? []) as $snippet) {
            if (is_array($snippet) && isset($snippet['id'])) {
                $sessions->addRef($sid, (int)$snippet['id']);
            }
        }
    }

    // 8) 工具层的“参数非法”（如非法爻值）按 400 回，属于请求契约问题；
    //    其余工具失败（NO_CHART / REFERENCE_FORBIDDEN 等）仍是 200 信封，交给模型自我纠正
    $status = 200;
    if (empty($result['ok']) && (string)($result['error'] ?? '') === 'INVALID_COINS') {
        $status = 400;
    }
    tools_reply($status, $result);
} catch (PublicToolException $e) {
    // 已登记的可公开异常：状态码按语义，文案例外；细节只进日志
    error_log('liuyao tools public-err ' . $e->errorCode . ': ' . $e->getMessage());
    $status = match ($e->errorCode) {
        'KB_NOT_BUILT' => 503,
        default => 400,
    };
    tools_reply($status, [
        'ok' => false,
        'error' => $e->errorCode,
        'message' => $e->safeMessage,
        'retryable' => $e->retryable,
        'suggested' => $e->suggested,
    ]);
} catch (Throwable $e) {
    // 细节只进服务端日志，响应不回内部路径 / 实现细节
    error_log('liuyao tools: ' . $e->getMessage());
    tools_error(500, 'SERVER_ERROR', '工具服务异常');
}
