<?php

/**
 * 六爻排盘 JSON API
 *
 * GET /api.php — 随机生成并返回排盘结果
 * POST /api.php — 传入自定义爻值，返回排盘结果
 *   Body: { "coins": [6,7,8,9,7,8] } 或 { "coins": "random" }
 *
 * GET /api.php?action=session — 签发 / 续签会话令牌（供 /llm.php、/tools.php 认证）
 * POST /api.php?action=unlock — 校验访问口令，签发解锁票据（供 /llm.php 打开解卦）
 *
 * 这是全站唯一免令牌的写入口，所以限额也放在这里（限额定义见 src/Security/Quota.php）：
 *   - 每 IP 每分钟请求数 LIUYAO_MAX_API_REQ_PER_MIN_IP（默认 120）
 *   - 请求体上限      LIUYAO_MAX_API_PAYLOAD_BYTES（默认 8KB，排盘只需要几百字节）
 *   - POST 只接受 application/json
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Shanghai');

require_once __DIR__ . '/autoloader.php';

use LiuYao\Agent\ChartTool;
use LiuYao\Agent\PublicToolException;
use LiuYao\Security\AccessGate;
use LiuYao\Security\ClientIp;
use LiuYao\Security\Quota;
use LiuYao\Security\RequestGuard;

header_remove('X-Powered-By');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/**
 * @param array<string, mixed> $payload
 */
function api_reply(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_error(int $status, string $error, string $message = ''): void
{
    $payload = ['ok' => false, 'error' => $error];
    if ($message !== '') {
        $payload['message'] = $message;
    }
    api_reply($status, $payload);
}

/**
 * 按契约读 POST body：先是体积，再是类型，最后才是内容。
 *
 * 抽出来是因为 `action=unlock` 与排盘用的是同一套输入契约——两处各写一遍迟早会分叉
 * （一边允许空 body、一边又要求 400 之类）。
 *
 * @return array<string, mixed>
 */
function api_read_json_body(int $maxBytes): array
{
    $declared = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($declared > $maxBytes) {
        api_error(413, 'PAYLOAD_TOO_LARGE', '请求体过大');
    }
    $type = strtolower(trim((string)(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0])));
    if ($type !== 'application/json') {
        api_error(415, 'UNSUPPORTED_MEDIA_TYPE', '只接受 application/json');
    }
    // 按上限读：chunked（有 Transfer-Encoding、无 Content-Length）时
    // 也只有这一次读上限兜着；两者都没有的畸形请求 PHP 视为空 body。
    $raw = (string)file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if (strlen($raw) > $maxBytes) {
        api_error(413, 'PAYLOAD_TOO_LARGE', '请求体过大');
    }
    // 只有真正空的 body 才按"未提供"处理（等价于 {}）；
    // 纯空白 / NUL / 畸形 JSON / 数组 / 标量 / null 一律 400。
    // 以前用 `json_decode(...) ?: []` 会把解析失败吞成空数组，静默随机起卦。
    if ($raw === '') {
        return [];
    }
    $trimmed = ltrim($raw);
    $decoded = json_decode($raw, true);
    if ($trimmed === '' || $trimmed[0] !== '{'
        || json_last_error() !== JSON_ERROR_NONE
        || !is_array($decoded)) {
        api_error(400, 'BAD_JSON', '请求体必须是 JSON 对象');
    }
    return $decoded;
}

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// 只声明 GET（随机/签发）、POST（指定爻值 / 解锁）、OPTIONS（预检）。
// 其余方法以前会落到 GET 分支返回随机盘，调用方看不出自己用错了方法。
// session 这个 URL 只接受 GET，unlock 只接受 POST，Allow 不要写成整站的 GET, POST, OPTIONS。
$isSessionAction = (($_GET['action'] ?? '') === 'session');
$isUnlockAction = (($_GET['action'] ?? '') === 'unlock');
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: ' . ($isSessionAction ? 'GET' : ($isUnlockAction ? 'POST' : 'GET, POST, OPTIONS')));
    api_error(405, 'METHOD_NOT_ALLOWED');
}

try {
    $quota = new Quota();
    $limits = $quota->limits();
    $maxBytes = max(1, (int)($limits['api_payload_bytes'] ?? 8192));
    // 真实客户端 IP：只在 REMOTE_ADDR 是可信代理时才采用代理给的头（见 ClientIp）
    $ip = ClientIp::ip($_SERVER);

    // 1) 每 IP 每分钟配额：放在读取 body 与排盘之前，超限不消耗任何算力。
    //    签发走单独的桶，避免共享出口里排盘把令牌续签挤掉。
    $isSession = (($_GET['action'] ?? '') === 'session');
    $minute = $isSession ? $quota->consumeApiSessionMinuteIp($ip) : $quota->consumeApiMinuteIp($ip);
    if (!$minute['ok']) {
        $error = (string)($minute['error'] ?? 'RATE_LIMITED');
        if ($error === 'STORAGE_UNAVAILABLE') {
            api_error(503, $error, '限额服务暂不可用，请稍后再试');
        }
        header('Retry-After: 60');
        api_error(429, $error, '请求过于频繁，请稍后再试');
    }

    // 会话令牌签发 / 续签：/llm.php 与 /tools.php 认证用。
    // 令牌只放在响应体里，不进 Cookie、不进 URL，避免被日志或缓存带出去。
    if ($isSession) {
        if ($method !== 'GET') {
            header('Allow: GET');
            api_error(405, 'METHOD_NOT_ALLOWED');
        }
        header('Cache-Control: no-store');
        $issued = (new RequestGuard())->issue($_SERVER);
        if (!$issued['ok']) {
            api_error((int)($issued['status'] ?? 401), (string)($issued['error'] ?? 'UNAUTHORIZED'));
        }
        api_reply(200, [
            'ok' => true,
            'data' => [
                'token' => $issued['token'],
                'expires_at' => $issued['expires_at'],
                'ttl' => $issued['ttl'],
            ],
        ]);
    }

    // 访问口令（#71）：验过就签一张票据，客户端自己存在 localStorage 里，
    // 之后每次 /llm.php 带 X-Liuyao-Unlock。口令不对只影响解卦，排盘照旧。
    if ($isUnlockAction) {
        if ($method !== 'POST') {
            header('Allow: POST');
            api_error(405, 'METHOD_NOT_ALLOWED');
        }
        $input = api_read_json_body($maxBytes);
        $password = $input['password'] ?? '';
        if (!is_string($password) || $password === '' || strlen($password) > 256) {
            api_error(400, 'BAD_PASSWORD_FORMAT', 'password 必须是 1~256 字节的字符串');
        }
        header('Cache-Control: no-store');
        $attempt = (new AccessGate())->attempt($password, $ip);
        if (!$attempt['ok']) {
            $error = (string)($attempt['error'] ?? 'BAD_PASSWORD');
            if ($error === 'LOCKED') {
                header('Retry-After: ' . max(1, (int)($attempt['retry_after'] ?? 60)));
                api_error(429, 'LOCKED', '口令错误次数过多，请稍后再试');
            }
            if ($error === 'NOT_CONFIGURED') {
                api_error(503, 'NOT_CONFIGURED', '本站未启用访问口令');
            }
            api_error((int)($attempt['status'] ?? 403), $error, '口令不正确');
        }
        api_reply(200, [
            'ok' => true,
            'data' => [
                'ticket' => $attempt['ticket'],
                'expires_at' => $attempt['expires_at'],
                'ttl' => $attempt['ttl'],
                'label' => $attempt['label'],
            ],
        ]);
    }

    $input = [];
    if ($method === 'POST') {
        $input = api_read_json_body($maxBytes);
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
    http_response_code(200);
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
