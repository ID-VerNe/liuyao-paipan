<?php

declare(strict_types=1);

/**
 * 访问口令的端到端测试（#71）。
 *
 * 单元测试能证明 `AccessGate` 自己是对的，证明不了「门真的装在了入口上」。
 * 这里起真 `php -S` 走完整 HTTP 链路，验证：
 *   1. 没解锁时 `/llm.php` 403 LOCKED，但 `/api.php` 排盘照常 200（基础功能不受影响）；
 *   2. `POST /api.php?action=unlock` 错口令 403、对的口令 200 且给出票据；
 *   3. 带上票据后 `/llm.php` 真的能打到上游（200 + 正文）；
 *   4. 同一 IP 连续错 5 次后返回 429 LOCKED + Retry-After，锁定期内正确口令也进不来；
 *   5. `action=unlock` 只接受 POST（GET 405 + Allow: POST）。
 *
 * 用法：php tests/security_unlock_e2e.php
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
        return;
    }
    $fail++;
    echo "  [FAIL] {$label}\n";
}

function eq($expected, $actual, string $label): void
{
    global $pass, $fail;
    if ($expected === $actual) {
        $pass++;
        echo "  [PASS] {$label}\n";
        return;
    }
    $fail++;
    echo "  [FAIL] {$label}  期望=" . var_export($expected, true) . ' 实际=' . var_export($actual, true) . "\n";
}

function freePort(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException('挑不到空闲端口');
    }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, (int)strrpos($name, ':') + 1);
}

/** @return array{proc: resource, base: string} */
function startServer(string $routerOrDir, string $logDir, bool $isRouter): array
{
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $port = freePort();
        $cmd = $isRouter
            ? [PHP_BINARY, '-S', '127.0.0.1:' . $port, $routerOrDir]
            : [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $routerOrDir];
        $desc = [
            1 => ['file', $logDir . DIRECTORY_SEPARATOR . "out-{$port}.log", 'a'],
            2 => ['file', $logDir . DIRECTORY_SEPARATOR . "err-{$port}.log", 'a'],
        ];
        $proc = proc_open($cmd, $desc, $pipes, null, null);
        if (!is_resource($proc)) {
            throw new RuntimeException('php -S 启动失败');
        }
        $base = 'http://127.0.0.1:' . $port;
        for ($i = 0; $i < 40; $i++) {
            $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($conn) {
                fclose($conn);
                usleep(120000);
                return ['proc' => $proc, 'base' => $base];
            }
            usleep(100000);
        }
        proc_terminate($proc);
        proc_close($proc);
    }
    throw new RuntimeException('php -S 没有就绪');
}

function stopServer(?array $site): void
{
    if ($site !== null && is_resource($site['proc'])) {
        proc_terminate($site['proc']);
        proc_close($site['proc']);
    }
}

function copyTree(string $from, string $to): void
{
    if (!is_dir($to)) {
        mkdir($to, 0777, true);
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $target = $to . DIRECTORY_SEPARATOR . $it->getSubPathname();
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0777, true);
            }
            continue;
        }
        copy($item->getPathname(), $target);
    }
}

function removeTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

function takeToken(string $base): string
{
    $ch = curl_init($base . '/api.php?action=session');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $body = (string)curl_exec($ch);
    curl_close($ch);
    $json = json_decode($body, true);
    $token = (string)($json['data']['token'] ?? '');
    if ($token === '') {
        throw new RuntimeException('签发令牌失败：' . substr($body, 0, 200));
    }
    return $token;
}

/**
 * @param array<string, mixed> $body
 * @param list<string> $headers
 * @return array{code: int, json: array<string,mixed>|null, raw: string, retry_after: string, allow: string}
 */
function postJson(string $url, array $body, array $headers = [], int $timeout = 30): array
{
    $ch = curl_init($url);
    $retryAfter = '';
    $allow = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter, &$allow): int {
            if (stripos($line, 'Retry-After:') === 0) {
                $retryAfter = trim(substr($line, strlen('Retry-After:')));
            }
            if (stripos($line, 'Allow:') === 0) {
                $allow = trim(substr($line, strlen('Allow:')));
            }
            return strlen($line);
        },
    ]);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['code' => $code, 'json' => json_decode($raw, true), 'raw' => $raw, 'retry_after' => $retryAfter, 'allow' => $allow];
}

function getUrl(string $url): array
{
    $ch = curl_init($url);
    $allow = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$allow): int {
            if (stripos($line, 'Allow:') === 0) {
                $allow = trim(substr($line, strlen('Allow:')));
            }
            return strlen($line);
        },
    ]);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['code' => $code, 'json' => json_decode($raw, true), 'raw' => $raw, 'allow' => $allow];
}

$tmp = sys_get_temp_dir() . '/liuyao-unlock-' . bin2hex(random_bytes(6));
mkdir($tmp, 0777, true);

$sites = [];
try {
    // mock 上游：立即返回，测试只关心"有没有打到上游"
    file_put_contents($tmp . '/mock.php', <<<'PHP'
<?php
header('Content-Type: application/json');
echo json_encode([
    'id' => 'mock-1',
    'object' => 'chat.completion',
    'choices' => [[
        'index' => 0,
        'message' => ['role' => 'assistant', 'content' => '卦象尚可'],
        'finish_reason' => 'stop',
    ]],
    'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 3, 'total_tokens' => 6],
], JSON_UNESCAPED_UNICODE);
PHP);
    $mock = startServer($tmp . '/mock.php', $tmp, true);
    $sites[] = $mock;

    $siteDir = $tmp . '/site';
    mkdir($siteDir, 0777, true);
    foreach (['llm.php', 'api.php', 'autoloader.php'] as $f) {
        copy($root . '/' . $f, $siteDir . '/' . $f);
    }
    copyTree($root . '/src', $siteDir . '/src');
    copyTree($root . '/data', $siteDir . '/data');

    putenv('LIUYAO_SEC_DIR=' . $tmp . '/sec');
    putenv('LIUYAO_SESSION_SECRET=e2e-unlock-secret-0123456789abcdef');
    putenv('LIUYAO_LLM_BASE=' . $mock['base'] . '/v1');
    putenv('LIUYAO_LLM_KEY=sk-e2e-dummy');
    putenv('LIUYAO_LLM_MODEL=mock-model');
    foreach ([
        'LIUYAO_MAX_REQ_PER_SESSION',
        'LIUYAO_MAX_REQ_PER_HOUR_IP',
        'LIUYAO_MAX_TOKENS_PER_IP_DAY',
        'LIUYAO_MAX_TOKENS_GLOBAL_DAY',
        'LIUYAO_MAX_LLM_CONCURRENCY_GLOBAL',
        'LIUYAO_MAX_LLM_CONCURRENCY_IP',
    ] as $key) {
        putenv($key);
    }
    // 口令哈希走环境变量：测试不该依赖 Web 根外有没有配置文件
    $password = 'alpha-secret-1';
    putenv('LIUYAO_ACCESS_PASSWORDS=' . json_encode([
        'me' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]),
    ]));

    $site = startServer($siteDir, $tmp, false);
    $sites[] = $site;
    $base = $site['base'];
    $token = takeToken($base);

    echo "=== 没解锁：解卦被挡，排盘照旧 ===\n";
    $denied = postJson($base . '/llm.php', ['messages' => [['role' => 'user', 'content' => '起一卦']]], ['X-Liuyao-Token: ' . $token]);
    eq(403, $denied['code'], '没带解锁票据 -> 403');
    eq('LOCKED', (string)($denied['json']['error'] ?? ''), '错误码是 LOCKED');

    $cast = getUrl($base . '/api.php');
    eq(200, $cast['code'], '同一时间 /api.php 排盘仍然 200');
    ok(is_array($cast['json']), '排盘返回可解析 JSON');

    $health = getUrl($base . '/llm.php?action=health');
    ok((bool)($health['json']['data']['gate'] ?? false), 'health 告诉前端「本站要口令」');
    ok(!isset($health['json']['data']['unlocked']), 'health 不为了一个布尔值去读密钥（不再回 unlocked）');

    echo "=== 口令校验 ===\n";
    $wrong = postJson($base . '/api.php?action=unlock', ['password' => 'nope-nope-nope']);
    eq(403, $wrong['code'], '错口令 -> 403');
    eq('BAD_PASSWORD', (string)($wrong['json']['error'] ?? ''), '错误码是 BAD_PASSWORD');
    ok(!str_contains($wrong['raw'], 'alpha'), '响应里不含任何口令材料');

    $missing = postJson($base . '/api.php?action=unlock', []);
    eq(400, $missing['code'], '缺 password -> 400');

    $getUnlock = getUrl($base . '/api.php?action=unlock');
    eq(405, $getUnlock['code'], 'GET action=unlock -> 405');
    eq('POST', (string)($getUnlock['allow'] ?? ''), 'Allow 只声明 POST（别让调用方以为可以 GET 重试）');

    $good = postJson($base . '/api.php?action=unlock', ['password' => $password]);
    eq(200, $good['code'], '正确口令 -> 200');
    $ticket = (string)($good['json']['data']['ticket'] ?? '');
    ok($ticket !== '', '响应里有票据');
    ok((int)($good['json']['data']['expires_at'] ?? 0) > time(), '票据过期时间在未来');

    echo "=== 带票据才能解卦 ===\n";
    $allowed = postJson(
        $base . '/llm.php',
        ['messages' => [['role' => 'user', 'content' => '起一卦']]],
        ['X-Liuyao-Token: ' . $token, 'X-Liuyao-Unlock: ' . $ticket]
    );
    eq(200, $allowed['code'], '带票据 -> 200');
    ok(str_contains($allowed['raw'], 'chat.completion'), '真的打到了上游');

    $forged = postJson(
        $base . '/llm.php',
        ['messages' => [['role' => 'user', 'content' => '起一卦']]],
        ['X-Liuyao-Token: ' . $token, 'X-Liuyao-Unlock: ' . $ticket . 'x']
    );
    eq(403, $forged['code'], '改过的票据 -> 403');

    echo "=== 连续错口令上锁 ===\n";
    // 前面的成功解锁已经把失败计数清零了，所以这里要从 1 重新数到 5。
    // 第 5 次仍然回 BAD_PASSWORD（上锁从下一次请求开始生效）。
    for ($i = 1; $i <= 5; $i++) {
        $r = postJson($base . '/api.php?action=unlock', ['password' => 'bogus-' . $i]);
        eq(403, $r['code'], "第 {$i} 次错口令 -> 403");
    }
    $locked = postJson($base . '/api.php?action=unlock', ['password' => $password]);
    eq(429, $locked['code'], '锁定期内即使口令正确也 429');
    eq('LOCKED', (string)($locked['json']['error'] ?? ''), '错误码是 LOCKED');
    ok((int)$locked['retry_after'] > 0, '给了 Retry-After');

    // --------------------------------------------------------------
    // 不配口令时必须是"和以前完全一样"：这条是升级安全性的底线，
    // 也是唯一能挡住"门装反了把整站锁死"的断言。
    // --------------------------------------------------------------
    echo "=== 没配口令：行为完全不变 ===\n";
    putenv('LIUYAO_SEC_DIR=' . $tmp . '/sec-off');
    putenv('LIUYAO_ACCESS_PASSWORDS');
    $off = startServer($siteDir, $tmp, false);
    $sites[] = $off;
    $offToken = takeToken($off['base']);

    $offHealth = getUrl($off['base'] . '/llm.php?action=health');
    ok(($offHealth['json']['data']['gate'] ?? true) === false, 'health 的 gate=false');

    $offLlm = postJson(
        $off['base'] . '/llm.php',
        ['messages' => [['role' => 'user', 'content' => '起一卦']]],
        ['X-Liuyao-Token: ' . $offToken]
    );
    eq(200, $offLlm['code'], '不带任何票据也能解卦（门是关的）');
    ok(str_contains($offLlm['raw'], 'chat.completion'), '确实打到了上游');

    $offUnlock = postJson($off['base'] . '/api.php?action=unlock', ['password' => 'whatever']);
    eq(503, $offUnlock['code'], '没配口令时 unlock 回 503 NOT_CONFIGURED（不当作通过）');
} finally {
    foreach ($sites as $site) {
        stopServer($site);
    }
    removeTree($tmp);
}

echo "========================================\n";
echo "  通过: {$pass}\n";
if ($fail > 0) {
    echo "  失败: {$fail}\n";
    exit(1);
}
echo "  所有端到端断言通过。\n";
exit(0);
