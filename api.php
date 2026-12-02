<?php

/**
 * 六爻排盘 JSON API
 *
 * GET /api.php — 随机生成并返回排盘结果
 * POST /api.php — 传入自定义爻值，返回排盘结果
 *   Body: { "coins": [6,7,8,9,7,8] } 或 { "coins": "random" }
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Shanghai');

require_once __DIR__ . '/autoloader.php';

use LiuYao\Agent\ChartTool;

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    $input = [];
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $raw = file_get_contents('php://input');
        $input = json_decode($raw ?: '{}', true) ?: [];
    }

    if (isset($input['coins']) && is_array($input['coins']) && count($input['coins']) === 6) {
        $coins = array_map('intval', $input['coins']);
    } else {
        $coins = ChartTool::randomCoins();
    }

    $response = ChartTool::cast($coins);
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
