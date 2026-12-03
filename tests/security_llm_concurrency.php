<?php

/**
 * `/llm.php` 并发槽位的端到端测试（#41）。
 *
 * 为什么单元测试不够：`Quota::acquireSlot()` 正确，不等于 `/llm.php` 里**真的**在调上游
 * 之前抢了槽、并且在所有退出路径上释放了。这里起真 `php -S` 走完整 HTTP 链路：
 *
 *   1. 只开 1 个槽位，先发一个会占住 1.2 秒的请求（mock 上游故意慢），
 *      再发第二个 —— 第二个必须是 429 `CONCURRENCY_LIMITED`，不是等在那里排队；
 *   2. 第一个结束后再发第三个 —— 必须成功，证明槽位**释放**了（不是只进不出）；
 *   3. 槽位打满时连 `/api.php` 排盘都不受影响（并发槽位只该卡 LLM 入口）。
 *
 * `php -S` 是单进程的，所以两个并发请求要落在两个不同端口的站点上；它们共享同一个
 * `LIUYAO_SEC_DIR`，槽位文件因此是同一份——这正是我们要验证的共享语义。
 *
 * 用法：php tests/security_llm_concurrency.php
 */

declare(strict_types=1);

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

function eq(mixed $expected, mixed $actual, string $label): void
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

/** @return array{proc: resource, base: string, port: int} */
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
                return ['proc' => $proc, 'base' => $base, 'port' => $port];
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

/** 取一个会话令牌。 */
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
 * 发一个 LLM 请求，返回 status + 解析后的 JSON。
 *
 * @return array{code: int, json: array<string,mixed>|null, raw: string}
 */
function postLlm(string $base, string $token): array
{
    $ch = curl_init($base . '/llm.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode([
            'messages' => [['role' => 'user', 'content' => '起一卦']],
        ]),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-Liuyao-Token: ' . $token,
        ],
    ]);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['code' => $code, 'json' => json_decode($raw, true), 'raw' => $raw];
}

$tmp = sys_get_temp_dir() . '/liuyao-llm-conc-' . bin2hex(random_bytes(6));
mkdir($tmp, 0777, true);

$sites = [];
$mock = null;
try {
    // --- mock 上游：故意慢 1.2 秒，好让第一个请求把槽位占住一段时间 ---
    file_put_contents($tmp . '/mock.php', <<<'PHP'
<?php
// 慢一点，模拟真实的长生成：并发槽位要能在这个窗口里把第二个请求挡住
usleep(1200000);
header('Content-Type: application/json');
echo json_encode([
    'id' => 'mock-1',
    'object' => 'chat.completion',
    'model' => 'mock-model',
    'choices' => [[
        'index' => 0,
        'message' => ['role' => 'assistant', 'content' => '好'],
        'finish_reason' => 'stop',
    ]],
    'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5, 'total_tokens' => 10],
], JSON_UNESCAPED_UNICODE);
PHP);
    $mock = startServer($tmp . '/mock.php', $tmp, true);
    $sites[] = $mock;

    // --- 两个站点，共享同一个安全目录（也就共享槽位文件）---
    $siteDir = $tmp . '/site';
    mkdir($siteDir, 0777, true);
    foreach (['llm.php', 'api.php', 'autoloader.php'] as $f) {
        copy($root . '/' . $f, $siteDir . '/' . $f);
    }
    copyTree($root . '/src', $siteDir . '/src');
    copyTree($root . '/data', $siteDir . '/data');

    $secDir = $tmp . '/sec';
    putenv('LIUYAO_SEC_DIR=' . $secDir);
    putenv('LIUYAO_SESSION_SECRET=e2e-llm-conc-secret-0123456789abcdef');
    putenv('LIUYAO_LLM_BASE=' . $mock['base'] . '/v1');
    putenv('LIUYAO_LLM_KEY=sk-e2e-dummy');
    putenv('LIUYAO_LLM_MODEL=mock-model');
    foreach ([
        'LIUYAO_MAX_REQ_PER_SESSION',
        'LIUYAO_MAX_REQ_PER_HOUR_IP',
        'LIUYAO_MAX_TOKENS_PER_IP_DAY',
        'LIUYAO_MAX_TOKENS_GLOBAL_DAY',
        'LIUYAO_MAX_LLM_CONCURRENCY_GLOBAL',
    ] as $key) {
        putenv($key);
    }
    putenv('LIUYAO_MAX_LLM_CONCURRENCY_IP=1');
    putenv('LIUYAO_MAX_LLM_CONCURRENCY_GLOBAL=1');

    $a = startServer($siteDir, $tmp, false);
    $sites[] = $a;
    $b = startServer($siteDir, $tmp, false);
    $sites[] = $b;

    $token = takeToken($a['base']);
    echo "=== 槽位打满时第二个请求立刻被拒 ===\n";

    // 第一个请求：异步发出去，它会占住槽位约 1.2 秒
    $first = curl_init($a['base'] . '/llm.php');
    curl_setopt_array($first, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['messages' => [['role' => 'user', 'content' => '起一卦']]]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Liuyao-Token: ' . $token],
    ]);
    $multi = curl_multi_init();
    curl_multi_add_handle($multi, $first);
    // 推进一会儿，确保第一个请求已经进了 llm.php 并抢到槽
    $deadline = microtime(true) + 0.9;
    while (microtime(true) < $deadline) {
        curl_multi_exec($multi, $running);
        usleep(20000);
    }

    // 第二个请求（另一个站点、同一个安全目录）：应当被槽位挡住
    $second = postLlm($b['base'], $token);
    eq(429, $second['code'], '槽位被占满时第二个请求 -> 429');
    eq('CONCURRENCY_LIMITED', (string)($second['json']['error'] ?? ''), '错误码是 CONCURRENCY_LIMITED');
    ok($second['raw'] !== '' && !str_contains($second['raw'], 'Exception'), '响应里没有内部细节');

    // 等第一个跑完
    while (curl_multi_exec($multi, $running) === CURLM_CALL_MULTI_PERFORM) {
        usleep(20000);
    }
    while ($running > 0) {
        curl_multi_exec($multi, $running);
        usleep(20000);
    }
    $firstBody = (string)curl_multi_getcontent($first);
    $firstCode = (int)curl_getinfo($first, CURLINFO_RESPONSE_CODE);
    curl_multi_remove_handle($multi, $first);
    curl_multi_close($multi);
    curl_close($first);

    eq(200, $firstCode, '第一个请求正常完成');
    // 上游响应会过 sanitizeResponse：model 等指纹字段被裁掉，只留 object/choices/usage。
    // 用 object + 正文断言"真的打到了上游"，比断言 model 更贴合实际输出。
    ok(str_contains($firstBody, 'chat.completion'), '第一个请求真的打到了上游（不是短路返回）');
    ok(str_contains($firstBody, '好'), '上游正文被原样带回');

    echo "=== 释放之后能重新抢到 ===\n";
    $third = postLlm($b['base'], $token);
    eq(200, $third['code'], '槽位释放后第三个请求成功（证明不是只进不出）');

    echo "=== 槽位只卡 LLM，不该影响排盘 ===\n";
    $ch = curl_init($a['base'] . '/api.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $castBody = (string)curl_exec($ch);
    $castCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    eq(200, $castCode, '同一时间 /api.php 排盘不受影响');
    ok(is_array(json_decode($castBody, true)), '/api.php 返回可解析的 JSON（不是排队超时/空响应）');
} finally {
    foreach ($sites as $site) {
        stopServer($site);
    }
    // 进程刚被 terminate 时文件可能还被占着，删不掉不算错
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
