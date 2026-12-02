<?php

/**
 * 服务端 LLM 代理入口
 *
 * GET  ?action=health  返回模型配置状态（不返回 Key）
 * POST { messages, tools?, tool_choice?, stream? }
 *
 * 前端永远不接触 API Key；base_url / model / reasoning 由服务端
 * agent-config.local.php 或环境变量决定。
 */

ini_set('display_errors', 0);
ini_set('zlib.output_compression', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Shanghai');
set_time_limit(0);

require_once __DIR__ . '/autoloader.php';

use LiuYao\Agent\LlmProxy;

header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $originHost = parse_url($origin, PHP_URL_HOST) ?: '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $host = preg_replace('/:\d+$/', '', $host);
    $allowed = [$host, 'localhost', '127.0.0.1'];
    if (!in_array($originHost, $allowed, true)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'FORBIDDEN_ORIGIN'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$proxy = new LlmProxy();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $action = $_GET['action'] ?? '';
    header('Content-Type: application/json; charset=utf-8');
    if ($action === 'health') {
        $meta = $proxy->meta();
        unset($meta['base_url']);
        echo json_encode(['ok' => true, 'data' => $meta], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['ok' => false, 'error' => 'UNKNOWN_ACTION'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw ?: '{}', true);
if (!is_array($body) || empty($body['messages']) || !is_array($body['messages'])) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'BAD_REQUEST', 'message' => '缺少 messages'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 简单限流：每 IP 每小时 120 次，避免公开页被刷模型额度
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'liuyao-llm-rate';
@mkdir($dir, 0777, true);
$rateFile = $dir . DIRECTORY_SEPARATOR . sha1($ip) . '.json';
$now = time();
$hits = [];
if (is_file($rateFile)) {
    $tmp = json_decode(file_get_contents($rateFile), true);
    if (is_array($tmp)) $hits = $tmp;
}
$hits = array_values(array_filter($hits, fn($t) => is_int($t) && $t > $now - 3600));
if (count($hits) >= 120) {
    http_response_code(429);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'RATE_LIMITED', 'message' => '请求过于频繁，请稍后再试'], JSON_UNESCAPED_UNICODE);
    exit;
}
$hits[] = $now;
@file_put_contents($rateFile, json_encode($hits), LOCK_EX);

$stream = !empty($body['stream']);
if ($stream) {
    header('Content-Type: text/event-stream; charset=utf-8');
    header('X-Accel-Buffering: no');
    @ob_end_flush();
    try {
        $proxy->stream($body, function (string $chunk): void {
            echo $chunk;
            @flush();
        });
    } catch (Throwable $e) {
        echo "event: error\n";
        echo 'data: ' . json_encode(['message' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . "\n\n";
        @flush();
    }
    exit;
}

header('Content-Type: application/json; charset=utf-8');
try {
    $res = $proxy->chat($body);
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'LLM_ERROR', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
