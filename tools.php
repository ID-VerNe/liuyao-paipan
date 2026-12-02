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
 * 返回统一信封 { ok, summary, data, refs, next, warnings }。
 * 本接口不持有跨请求状态；case 由浏览器 AgentLoop 维护。
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Shanghai');
set_time_limit(60);

require_once __DIR__ . '/autoloader.php';

use LiuYao\Agent\KnowledgeBase;
use LiuYao\Agent\ToolService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    if (($_GET['action'] ?? '') === 'stats') {
        $stats = (new KnowledgeBase())->stats();
        $stats['php'] = PHP_VERSION;
        echo json_encode(['ok' => true, 'data' => $stats], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw ?: '{}', true);
    if (!is_array($body)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'BAD_JSON', 'message' => '请求体不是合法 JSON'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $tool = trim((string)($body['tool'] ?? $_GET['tool'] ?? ''));
    if ($tool === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'MISSING_TOOL', 'message' => '缺少 tool'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $args = is_array($body['args'] ?? null) ? $body['args'] : [];
    $case = is_array($body['case'] ?? null) ? $body['case'] : [];

    $service = new ToolService($case);
    $result = $service->dispatch($tool, $args);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'SERVER_ERROR',
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
