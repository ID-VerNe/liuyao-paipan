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
use LiuYao\Security\ClientIp;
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

/**
 * 额度用尽统一走 200 信封：这不是服务端故障，模型要据此换成"基于已有原文作答"。
 * 三个调用点（字符额度用尽 / 次数用尽 / 最后一笔超额）用同一份文案，避免口径分叉。
 */
function tools_budget_denied(string $detail): void
{
    $deny = PublicToolException::referenceBudget($detail);
    tools_reply(200, [
        'ok' => false,
        'error' => $deny->errorCode,
        'message' => $deny->safeMessage,
        'retryable' => $deny->retryable,
        'suggested' => $deny->suggested,
    ]);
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
    $ip = ClientIp::ip($_SERVER);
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

    // 2b) 客户端 IP 自检（运维用）：反代装没装好，一眼就能看出来。
    //     只回"服务端看到的你"，不含别人的信息；仍要令牌 + 分钟限流，免得变成免费探测口。
    //     source=remote 且 remote 是 127.0.0.1 → 代理没把真实 IP 传下来，所有按 IP 的
    //     限额都在全站共享一个桶（见 issue #46）。
    if (($_GET['action'] ?? '') === 'ip') {
        $minute = $guard->quota()->consumeToolMinuteIp($ip);
        if (!$minute['ok']) {
            tools_error(($minute['error'] ?? '') === 'STORAGE_UNAVAILABLE' ? 503 : 429, (string)($minute['error'] ?? 'RATE_LIMITED'), '请求过于频繁，请稍后再试');
        }
        $seen = ClientIp::from($_SERVER);
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        tools_reply(200, [
            'ok' => true,
            'data' => [
                'ip' => $seen['ip'],
                'source' => $seen['source'],
                'remote' => $remote,
                'remote_trusted' => ClientIp::isTrusted(ClientIp::clean($remote), ClientIp::config()),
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

    // 6) 知识库取证的两个 session 级额度。
    //    字符额度：这里读的快照只用于"已经用尽"的快速判断，真正的判断 + 记账在
    //    consumeKbChars 的锁里（先读快照、分派后再累加会超发，评审实测到 1.42×）。
    //    次数额度：必须在分派**之前**扣，超限就不读正文、也不占字符。
    $kbCharsMax = (int)($limits['kb_chars_session'] ?? 40000);
    $kbReadsMax = (int)($limits['kb_reads_session'] ?? 40);
    $kbCharsUsed = $sessions->kbChars($sid);
    $kbExhausted = $kbCharsMax > 0 && $kbCharsUsed >= $kbCharsMax;

    if ($tool === 'read_reference') {
        // 字符额度已经用尽就不再放行正文：否则 search 侧掐了、read 侧还开着，
        // 之前记下的 refs 照样能把书搬走。
        if ($kbExhausted) {
            tools_budget_denied('kb chars per session exhausted');
        }
        // 只有"本会话确实检索到过这个片段"才扣次数：模型传错 id 不该白烧一次额度，
        // 而这种请求本来也拿不到正文（dispatch 里回 REFERENCE_FORBIDDEN）。
        // id 的解析走 ToolService::referenceId()——两边各写一份就会漂（`id` 这个历史
        // 别名漏在闸外面，次数就直接失效了）。
        $chunkId = ToolService::referenceId($args);
        if ($chunkId > 0 && $sessions->hasRef($sid, $chunkId)) {
            $readQuota = $sessions->consumeKbRead($sid, $kbReadsMax);
            if (!$readQuota['ok']) {
                if ((string)($readQuota['error'] ?? '') !== 'REFERENCE_BUDGET') {
                    tools_error(503, 'STORAGE_UNAVAILABLE', '限额服务暂不可用，请稍后再试');
                }
                tools_budget_denied('kb reads per session exceeded');
            }
        }
    }

    // 7) 分发。read_reference 只放行本会话检索到过的片段
    $service = new ToolService($case, null, function (int $chunkId) use ($sessions, $sid): bool {
        return $sessions->hasRef($sid, $chunkId);
    });
    $result = $service->dispatch($tool, $args);

    // 8) 引文记账。这是"按词遍历整本书"的唯一出口，所以两根闸都设在这里：
    //    - 额度不够：只回命中清单（id/book/section/score），不回正文，并且**不记 refs**
    //      —— 没有 refs，后面的 read_reference 自然落到 REFERENCE_FORBIDDEN，
    //      不需要为"预算"单独开一条能读到正文的路径。
    //    - 额度够：先记账、再记 refs；记账失败必须 fail-closed，否则磁盘打嗝就等于额度失效。
    if ($tool === 'search_references' && !empty($result['ok'])) {
        $snippets = (array)($result['data']['snippets'] ?? []);
        $chars = 0;
        foreach ($snippets as $snippet) {
            if (is_array($snippet)) {
                $chars += mb_strlen((string)($snippet['text'] ?? ''), 'UTF-8');
            }
        }
        $budget = $kbExhausted
            ? ['ok' => false, 'error' => 'REFERENCE_BUDGET']
            : $sessions->consumeKbChars($sid, $chars, $kbCharsMax);
        if (!$budget['ok']) {
            if ((string)($budget['error'] ?? '') !== 'REFERENCE_BUDGET') {
                tools_error(503, 'STORAGE_UNAVAILABLE', '限额服务暂不可用，请稍后再试');
            }
            foreach ($snippets as $i => $snippet) {
                // 只摘掉正文，保留 id/book/section/score 让模型知道"命中了什么"；
                // 删的是子数组里的键，外层仍是 0..n-1，序列化后还是 JSON 数组。
                if (is_array($snippet)) {
                    unset($result['data']['snippets'][$i]['text']);
                }
            }
            $result['warnings'] = array_merge((array)($result['warnings'] ?? []), [
                '本会话的原文引用额度已用尽：以下只列命中清单，不再返回正文',
            ]);
            $result['next'] = ['lookup_rule'];
        } else {
            foreach ($snippets as $snippet) {
                if (is_array($snippet) && isset($snippet['id'])) {
                    $sessions->addRef($sid, (int)$snippet['id']);
                }
            }
        }
    }
    if ($tool === 'read_reference' && !empty($result['ok'])) {
        $chars = mb_strlen((string)($result['data']['reference']['text'] ?? ''), 'UTF-8');
        $budget = $sessions->consumeKbChars($sid, $chars, $kbCharsMax);
        if (!$budget['ok']) {
            if ((string)($budget['error'] ?? '') !== 'REFERENCE_BUDGET') {
                tools_error(503, 'STORAGE_UNAVAILABLE', '限额服务暂不可用，请稍后再试');
            }
            // 正文已经取出来了，但额度覆盖不了这一笔——不能回给模型，
            // 否则"最后一笔"永远超额，额度只是个大概。
            tools_budget_denied('kb chars per session exhausted');
        }
    }

    // 9) 工具层的“参数非法”（如非法爻值）按 400 回，属于请求契约问题；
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
