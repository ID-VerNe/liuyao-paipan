<?php
/**
 * /api.php 限额端到端测试：每 IP 分钟配额、请求体上限、Content-Type。
 *
 * 起两个 php -S：一个放正常限额（功能回归），一个把限额调小（触发 429 / 413）。
 * 全程只打 127.0.0.1，不触网、不读 agent-config.local.php。
 *
 * 用法：php tests/security_api_e2e.php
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
    echo "  [FAIL] {$label}\n";
    echo '     期望: ' . var_export($expected, true) . "\n";
    echo '     实际: ' . var_export($actual, true) . "\n";
}

/** @return array{status:int, body:string, headers:string[]} */
function req(string $url, ?string $body = null, array $headers = [], string $method = 'POST'): array
{
    $http = [
        'method' => $method,
        'ignore_errors' => true,
        'timeout' => 15,
    ];
    if ($body !== null) {
        $http['content'] = $body;
        $http['header'] = implode("\r\n", $headers);
    }
    $raw = @file_get_contents($url, false, stream_context_create(['http' => $http]));
    $hdrs = $http_response_header ?? [];
    $status = 0;
    foreach ($hdrs as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int)$m[1];
        }
    }
    return ['status' => $status, 'body' => (string)$raw, 'headers' => $hdrs];
}

function freePort(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException('拿不到空闲端口：' . $errstr);
    }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
}

function portOf(string $base): int
{
    return (int)parse_url($base, PHP_URL_PORT);
}

/** 裸 socket 发请求：用来构造 file_get_contents 造不出来的 chunked 请求 */
function rawRequest(string $base, string $raw): string
{
    $port = portOf($base);
    $fp = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 5);
    if (!$fp) {
        return '';
    }
    fwrite($fp, $raw);
    stream_set_timeout($fp, 5);
    $out = '';
    while (!feof($fp)) {
        $chunk = fread($fp, 4096);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $out .= $chunk;
    }
    fclose($fp);
    return $out;
}

/**
 * @param array<string,string> $env
 * @return array{proc: resource, base: string, dir: string}
 */
function startSite(string $root, string $tag, array $env): array
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liuyao-api-e2e-' . $tag . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    foreach (['api.php', 'autoloader.php'] as $f) {
        copy($root . DIRECTORY_SEPARATOR . $f, $dir . DIRECTORY_SEPARATOR . $f);
    }
    foreach (['src', 'data'] as $d) {
        mkdir($dir . DIRECTORY_SEPARATOR . $d, 0777, true);
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . DIRECTORY_SEPARATOR . $d, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $target = $dir . DIRECTORY_SEPARATOR . $d . DIRECTORY_SEPARATOR . $it->getSubPathname();
            $item->isDir() ? @mkdir($target, 0777, true) : @copy($item->getPathname(), $target);
        }
    }

    // 用 putenv 改父进程环境，再让子进程继承：proc_open 传 env 数组时
    // Windows 上会丢掉 SystemRoot 之类的变量，导致子进程 bind 失败。
    // 安全数据目录必须放在站点根之外，否则 Storage::dataDir() 会主动拒绝。
    $secDir = $dir . '-sec';
    putenv('LIUYAO_SEC_DIR=' . $secDir);
    putenv('LIUYAO_SESSION_SECRET=e2e-api-secret-0123456789abcdef0123456789');
    // 每个站点先清掉上一个站点留下的限额，避免"继承"造成假绿/假红
    foreach (['LIUYAO_MAX_API_REQ_PER_MIN_IP', 'LIUYAO_MAX_API_PAYLOAD_BYTES'] as $key) {
        putenv($key);
    }
    foreach ($env as $k => $v) {
        putenv($k . '=' . $v);
    }

    $port = 0;
    $proc = null;
    $base = '';
    // 端口分配和 bind 之间有竞态：失败就换端口重试几次
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $port = freePort();
        $desc = [
            1 => ['file', $dir . DIRECTORY_SEPARATOR . 'out.log', 'a'],
            2 => ['file', $dir . DIRECTORY_SEPARATOR . 'err.log', 'a'],
        ];
        $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $dir], $desc, $pipes, null, null);
        if (!is_resource($proc)) {
            throw new RuntimeException('php -S 启动失败');
        }
        $base = 'http://127.0.0.1:' . $port;
        for ($i = 0; $i < 40; $i++) {
            $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($conn) {
                fclose($conn);
                usleep(120000);
                return ['proc' => $proc, 'base' => $base, 'dir' => $dir];
            }
            usleep(100000);
        }
        proc_terminate($proc);
        proc_close($proc);
        $proc = null;
    }

    throw new RuntimeException('php -S 没有就绪：' . $base);
}

function stopSite(array $site): void
{
    if (is_resource($site['proc'])) {
        proc_terminate($site['proc']);
        proc_close($site['proc']);
    }
    removeTree($site['dir']);
    removeTree($site['dir'] . '-sec');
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

$sites = [];
try {
    // ---------------------------------------------------------------- 功能面
    echo "=== /api.php 功能与输入契约 ===\n";
    $a = startSite($root, 'fn', [
        'LIUYAO_MAX_API_REQ_PER_MIN_IP' => '100',
        'LIUYAO_MAX_API_PAYLOAD_BYTES' => '512',
    ]);
    $sites[] = $a;

    $r = req($a['base'] . '/api.php', null, [], 'GET');
    eq(200, $r['status'], 'GET 随机起卦 200');
    $json = json_decode($r['body'], true);
    ok(is_array($json) && isset($json['bengua']['name']), 'GET 返回合法盘面 JSON');

    $r = req($a['base'] . '/api.php', json_encode(['coins' => [6, 7, 8, 9, 7, 8]]), ['Content-Type: application/json']);
    eq(200, $r['status'], 'POST 指定爻值 200');

    $r = req($a['base'] . '/api.php', 'coins=6', ['Content-Type: application/x-www-form-urlencoded']);
    eq(415, $r['status'], '非 JSON Content-Type 被拒（415）');
    eq('UNSUPPORTED_MEDIA_TYPE', json_decode($r['body'], true)['error'] ?? '', '415 带明确错误码');

    $big = json_encode(['coins' => [6, 7, 8, 9, 7, 8], 'pad' => str_repeat('A', 1024)]);
    $r = req($a['base'] . '/api.php', $big, ['Content-Type: application/json']);
    eq(413, $r['status'], '超上限 body 被拒（413）');
    eq('PAYLOAD_TOO_LARGE', json_decode($r['body'], true)['error'] ?? '', '413 带明确错误码');

    $r = req($a['base'] . '/api.php', json_encode(['coins' => [1, 2, 3]]), ['Content-Type: application/json; charset=utf-8']);
    eq(400, $r['status'], '非法爻值仍是 400（原有契约不变）');
    eq('INVALID_COINS', json_decode($r['body'], true)['error'] ?? '', '非法爻值错误码不变');

    // 畸形 / 非对象 JSON 不能再静默随机起卦：调用方传错格式必须收到 400。
    $r = req($a['base'] . '/api.php', '{bad json', ['Content-Type: application/json']);
    eq(400, $r['status'], '畸形 JSON 回 400');
    eq('BAD_JSON', json_decode($r['body'], true)['error'] ?? '', '畸形 JSON 错误码 BAD_JSON');
    ok(!isset(json_decode($r['body'], true)['bengua']), '畸形 JSON 不返回盘面');

    $r = req($a['base'] . '/api.php', '[1,2]', ['Content-Type: application/json']);
    eq(400, $r['status'], '顶层数组回 400');
    eq('BAD_JSON', json_decode($r['body'], true)['error'] ?? '', '顶层数组错误码 BAD_JSON');
    ok(!isset(json_decode($r['body'], true)['bengua']), '顶层数组不返回盘面');

    $r = req($a['base'] . '/api.php', 'null', ['Content-Type: application/json']);
    eq(400, $r['status'], 'JSON null 回 400');

    $r = req($a['base'] . '/api.php', '{}', ['Content-Type: application/json']);
    eq(200, $r['status'], '空对象仍按省略 coins 处理（兼容）');

    // 纯空白 body 不是"空 body"：以前 trim 后为空就按 {} 处理，等于把打错的请求当成功。
    $r = req($a['base'] . '/api.php', "   \n\t ", ['Content-Type: application/json']);
    eq(400, $r['status'], '纯空白 body 回 400');
    eq('BAD_JSON', json_decode($r['body'], true)['error'] ?? null, '纯空白 body 错误码 BAD_JSON');

    $r = req($a['base'] . '/api.php', null, [], 'PUT');
    eq(405, $r['status'], 'PUT 回 405');
    ok((bool)preg_grep('/^allow:\s*GET, POST, OPTIONS$/i', $r['headers']), '405 带完整 Allow');

    $r = req($a['base'] . '/api.php?action=session', null, [], 'GET');
    eq(200, $r['status'], 'session 签发仍可用');
    ok(str_starts_with((string)(json_decode($r['body'], true)['data']['token'] ?? ''), 'v1.'), 'session 返回 v1 令牌');

    $r = req($a['base'] . '/api.php?action=session', '{}', ['Content-Type: application/json']);
    eq(405, $r['status'], 'POST 打 session 回 405');
    ok((bool)preg_grep('/^allow:\s*GET$/i', $r['headers']), '405 带 Allow: GET');

    // 方法白名单这条分支也要按 session 收窄，否则 PUT 会被告知可以 POST，重试仍是 405。
    $r = req($a['base'] . '/api.php?action=session', null, [], 'PUT');
    eq(405, $r['status'], 'PUT 打 session 回 405');
    ok((bool)preg_grep('/^allow:\s*GET$/i', $r['headers']), 'session 的 405 不谎报 POST');

    $r = req($a['base'] . '/api.php', '', [], 'OPTIONS');
    eq(204, $r['status'], 'OPTIONS 预检仍是 204');

    // chunked：没有 Content-Length，只能靠 php://input 的读上限兜住
    $pad = str_repeat('A', 1024);
    $raw = "POST /api.php HTTP/1.1\r\n"
        . 'Host: 127.0.0.1' . "\r\n"
        . "Content-Type: application/json\r\n"
        . "Transfer-Encoding: chunked\r\n"
        . "Connection: close\r\n\r\n"
        . dechex(strlen($pad)) . "\r\n" . $pad . "\r\n0\r\n\r\n";
    $resp = rawRequest($a['base'], $raw);
    ok((bool)preg_match('#^HTTP/1\.[01] 413#', $resp), 'chunked 超体也 413（实际：' . strtok($resp, "\r\n") . '）');

    // ---------------------------------------------------------------- 限流面
    echo "=== /api.php 每 IP 分钟配额 ===\n";
    $b = startSite($root, 'rl', [
        'LIUYAO_MAX_API_REQ_PER_MIN_IP' => '2',
        'LIUYAO_MAX_API_PAYLOAD_BYTES' => '512',
    ]);
    $sites[] = $b;

    for ($i = 0; $i < 2; $i++) {
        eq(200, req($b['base'] . '/api.php', null, [], 'GET')['status'], '限流 ' . ($i + 1) . '/2 通过');
    }

    $r = req($b['base'] . '/api.php', null, [], 'GET');
    eq(429, $r['status'], '第 3 次 429');
    eq('RATE_LIMITED', json_decode($r['body'], true)['error'] ?? '', '429 错误码为 RATE_LIMITED');
    ok((bool)preg_grep('/^retry-after:\s*60$/i', $r['headers']), '429 带 Retry-After: 60');

    // 超限后必须"先限额、后解析"：即便带一个超上限的 body，也应当是 429 而不是 413。
    // 这比测耗时更稳（耗时断言在 CI 上会偶发抖动），且直接钉住代码顺序。
    $r = req(
        $b['base'] . '/api.php',
        json_encode(['coins' => [6, 7, 8, 9, 7, 8], 'pad' => str_repeat('A', 2048)]),
        ['Content-Type: application/json']
    );
    eq(429, $r['status'], '超限时先限额后解析 body（429 而非 413）');

    // 排盘额度打满不能连带把令牌续签按住
    eq(200, req($b['base'] . '/api.php?action=session', null, [], 'GET')['status'], '排盘额度耗尽后签发仍可用');

    // 0 = 不限（每分钟次数）；请求体上限没有"不限"档，0 按 1 字节处理
    $c = startSite($root, 'off', [
        'LIUYAO_MAX_API_REQ_PER_MIN_IP' => '0',
        'LIUYAO_MAX_API_PAYLOAD_BYTES' => '0',
    ]);
    $sites[] = $c;
    $okAll = true;
    for ($i = 0; $i < 3; $i++) {
        $okAll = $okAll && req($c['base'] . '/api.php', null, [], 'GET')['status'] === 200;
    }
    ok($okAll, '次数限额设为 0 时该维度不限');
    $r = req($c['base'] . '/api.php', json_encode(['coins' => 'random']), ['Content-Type: application/json']);
    eq(413, $r['status'], '请求体上限设为 0 时按 1 字节处理（POST 一律 413）');
} catch (Throwable $e) {
    $fail++;
    echo "  [FAIL] 异常：" . $e->getMessage() . "\n";
} finally {
    foreach ($sites as $site) {
        stopSite($site);
    }
}

echo "\n通过 {$pass} 项，失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
