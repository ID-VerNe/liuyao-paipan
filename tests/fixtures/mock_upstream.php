<?php
/**
 * 本地 mock 上游（OpenAI 兼容），仅用于端到端测试。
 *
 * - 返回固定 chat.completion 与 usage；
 * - 把收到的 Authorization 是否等于预期 dummy key、以及 payload 写进 MOCK_LOG；
 * - usage 数值从 MOCK_USAGE_FILE 读取，便于测试预算熔断。
 */

header('Content-Type: application/json; charset=utf-8');

// MOCK_FAIL_FILE 里有 '1' 时返回 500，用来测“上游失败后预算要不要退回”
$failFile = getenv('MOCK_FAIL_FILE');
if (is_string($failFile) && $failFile !== '' && is_file($failFile)
    && trim((string)file_get_contents($failFile)) === '1') {
    http_response_code(500);
    echo json_encode(['error' => ['message' => 'mock upstream failure']], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw ?: '{}', true);

$usage = 16;
$usageFile = getenv('MOCK_USAGE_FILE');
if (is_string($usageFile) && $usageFile !== '' && is_file($usageFile)) {
    $usage = max(1, (int)trim((string)file_get_contents($usageFile)));
}

$log = getenv('MOCK_LOG');
if (is_string($log) && $log !== '') {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $expected = (string)getenv('MOCK_EXPECTED_AUTH');
    $entry = [
        // 只记录是否匹配与长度，不落任何 key 片段
        'auth_matches' => $expected !== '' && hash_equals($expected, $auth),
        'auth_length' => strlen($auth),
        'path' => (string)($_SERVER['REQUEST_URI'] ?? ''),
        'payload' => $body,
    ];
    @file_put_contents(
        $log,
        json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

echo json_encode([
    'id' => 'mock-chat',
    'object' => 'chat.completion',
    'model' => 'mock-model',
    'choices' => [[
        'index' => 0,
        'message' => ['role' => 'assistant', 'content' => 'MOCK_OK'],
        'finish_reason' => 'stop',
    ]],
    'usage' => [
        'prompt_tokens' => max(1, $usage - 5),
        'completion_tokens' => 5,
        'total_tokens' => $usage,
    ],
], JSON_UNESCAPED_UNICODE);
