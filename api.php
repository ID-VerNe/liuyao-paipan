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
use LiuYao\Agent\PublicToolException;
use LiuYao\Security\RequestGuard;

header_remove('X-Powered-By');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    // 会话令牌签发 / 续签：/llm.php 与 /tools.php 认证用。
    // 令牌只放在响应体里，不进 Cookie、不进 URL，避免被日志或缓存带出去。
    if (($_GET['action'] ?? '') === 'session') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            http_response_code(405);
            header('Allow: GET');
            echo json_encode(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Cache-Control: no-store');
        $issued = (new RequestGuard())->issue($_SERVER);
        if (!$issued['ok']) {
            http_response_code((int)($issued['status'] ?? 401));
            echo json_encode(['ok' => false, 'error' => $issued['error'] ?? 'UNAUTHORIZED'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode([
            'ok' => true,
            'data' => [
                'token' => $issued['token'],
                'expires_at' => $issued['expires_at'],
                'ttl' => $issued['ttl'],
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $input = [];
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $raw = file_get_contents('php://input');
        $input = json_decode($raw ?: '{}', true) ?: [];
    }

    // coins 省略 / "random" / 空数组 => 随机起卦；给了但格式不对 => 输入校验失败（400），
    // 不再静默改成随机，否则调用方传错值会拿到一个看似正常的盘。
    $coinsInput = $input['coins'] ?? null;
    if ($coinsInput === null || $coinsInput === '' || $coinsInput === 'random'
        || (is_array($coinsInput) && $coinsInput === [])) {
        $coins = ChartTool::randomCoins();
    } else {
        if (!is_array($coinsInput)) {
            throw PublicToolException::invalidCoins('coins is not an array');
        }
        $coins = $coinsInput; // 个数/取值由 ChartTool::cast 校验，失败抛 INVALID_COINS
    }

    $response = ChartTool::cast($coins);
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} catch (PublicToolException $e) {
    // 输入校验失败：400 + 安全错误码，不回内部细节
    error_log('liuyao api public-err ' . $e->errorCode . ': ' . $e->getMessage());
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'error' => $e->errorCode,
        'message' => $e->safeMessage,
        'retryable' => $e->retryable,
        'suggested' => $e->suggested,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    // 细节只进服务端日志，响应不给内部路径 / 异常文案
    error_log('liuyao api: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'SERVER_ERROR',
        'message' => '排盘服务异常',
    ], JSON_UNESCAPED_UNICODE);
}
