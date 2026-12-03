<?php
/**
 * /tools.php 知识库取证额度端到端测试（issue #43）。
 *
 * 为什么要有这个文件：额度逻辑写在 tools.php 的请求流程里，纯单测只能测到
 * SessionStore 的原语；而 PowerShell 版的 security_tools_e2e.ps1 不在 CI 里跑
 * （CI 只有 Linux + PHP）。这里用 proc_open 起 php -S，让 CI 也能覆盖"闸到底关不关得上"。
 *
 * 仓库里没有 kb/（要 node tools/build-kb.mjs 才能生成），所以把 tests/fixtures/kb
 * 的迷你知识库复制进临时站点根，全程离线。
 *
 * 用法：php tests/security_tools_e2e.php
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

/** @return array{status:int, json:?array, raw:string} */
function call(string $base, string $path, ?array $payload = null, string $token = '', string $method = 'POST', array $extraHeaders = []): array
{
    $http = ['method' => $payload === null ? 'GET' : $method, 'ignore_errors' => true, 'timeout' => 20];
    $headers = $extraHeaders;
    if ($token !== '') {
        $headers[] = 'X-Liuyao-Token: ' . $token;
    }
    if ($payload !== null) {
        $http['content'] = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
    }
    if ($headers) {
        $http['header'] = implode("\r\n", $headers);
    }
    $raw = @file_get_contents($base . $path, false, stream_context_create(['http' => $http]));
    $hdrs = $http_response_header ?? [];
    $status = 0;
    foreach ($hdrs as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int)$m[1];
        }
    }
    $raw = (string)$raw;
    return ['status' => $status, 'json' => json_decode($raw, true), 'raw' => $raw];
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

function copyTree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $target = $to . DIRECTORY_SEPARATOR . $it->getSubPathname();
        $item->isDir() ? @mkdir($target, 0777, true) : @copy($item->getPathname(), $target);
    }
}

/**
 * @param array<string,string> $env
 * @return array{proc: resource, base: string, dir: string}
 */
function startSite(string $root, string $tag, array $env): array
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liuyao-kb-' . $tag . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    foreach (['tools.php', 'api.php', 'autoloader.php'] as $f) {
        copy($root . DIRECTORY_SEPARATOR . $f, $dir . DIRECTORY_SEPARATOR . $f);
    }
    copyTree($root . DIRECTORY_SEPARATOR . 'src', $dir . DIRECTORY_SEPARATOR . 'src');
    copyTree($root . DIRECTORY_SEPARATOR . 'data', $dir . DIRECTORY_SEPARATOR . 'data');
    copyTree($root . DIRECTORY_SEPARATOR . 'tests/fixtures/kb', $dir . DIRECTORY_SEPARATOR . 'kb');

    // 用 putenv 改父进程环境再让子进程继承：proc_open 传 env 数组时 Windows 会丢
    // SystemRoot 之类的变量。安全数据目录必须在站点根之外，否则 Storage 会主动拒绝。
    putenv('LIUYAO_SEC_DIR=' . $dir . '-sec');
    putenv('LIUYAO_SESSION_SECRET=e2e-kb-secret-0123456789abcdef01234567');
    // putenv 是改进程级的环境，会跨站点残留：不在这里清掉，上一个站点的信任列表
    // 就会漏到下一个站点，IP 断言测着测着就串味了（ps1 那边是 Remove-Item）。
    foreach ([
        'LIUYAO_MAX_KB_CHARS_PER_SESSION',
        'LIUYAO_MAX_KB_READS_PER_SESSION',
        'LIUYAO_MAX_TOOL_CALLS_PER_SESSION',
        'LIUYAO_TRUSTED_PROXIES',
    ] as $key) {
        putenv($key);
    }
    foreach ($env as $k => $v) {
        putenv($k . '=' . $v);
    }

    $proc = null;
    $base = '';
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

function token(string $base, array $extraHeaders = []): string
{
    $r = call($base, '/api.php?action=session', null, '', 'GET', $extraHeaders);
    $t = $r['json']['data']['token'] ?? '';
    if (!is_string($t) || $t === '') {
        throw new RuntimeException('签发令牌失败：HTTP ' . $r['status']);
    }
    return $t;
}

/** @return array<int,array<string,mixed>> */
function snippets(array $json): array
{
    $list = $json['data']['snippets'] ?? [];
    return is_array($list) ? $list : [];
}

$sites = [];
try {
    // ---------------------------------------------------------------- 默认额度：不误伤
    echo "=== 默认额度（40000 字符 / 40 次）===\n";
    $d = startSite($root, 'default', []);
    $sites[] = $d;
    $tok = token($d['base']);

    $r = call($d['base'], '/tools.php', ['tool' => 'search_references', 'args' => ['query' => '用神']], $tok);
    ok($r['status'] === 200 && ($r['json']['ok'] ?? false) === true, '默认额度下检索成功');
    ok(str_contains((string)(snippets($r['json'])[0]['text'] ?? ''), '用神旺相'), '默认额度下带正文');

    // 量出"一次检索到底记了多少字"：后面几个 server 用它当额度，断言就不用把
    // fixture 的字数写死在测试里（改 fixture 不会让测试莫名其妙变红）。
    $oneSearchChars = 0;
    foreach (snippets($r['json']) as $snippet) {
        $oneSearchChars += mb_strlen((string)($snippet['text'] ?? ''), 'UTF-8');
    }
    ok($oneSearchChars > 0, '取得单次检索的字符数：' . $oneSearchChars);

    $r = call($d['base'], '/tools.php', ['tool' => 'read_reference', 'args' => ['chunk_id' => 1]], $tok);
    ok(($r['json']['ok'] ?? false) === true, '默认额度下可展开');
    ok(str_contains((string)($r['json']['data']['reference']['text'] ?? ''), '用神旺相'), '展开带正文');

    // ---------------------------------------------------------------- 字符额度：用尽后只回清单
    echo "=== 字符额度（server A：正好够一次检索）===\n";
    $a = startSite($root, 'chars', ['LIUYAO_MAX_KB_CHARS_PER_SESSION' => (string)$oneSearchChars]);
    $sites[] = $a;
    $tokA = token($a['base']);

    $r = call($a['base'], '/tools.php', ['tool' => 'search_references', 'args' => ['query' => '用神']], $tokA);
    ok(str_contains((string)(snippets($r['json'])[0]['text'] ?? ''), '用神旺相'), '额度内检索带正文');

    $r = call($a['base'], '/tools.php', ['tool' => 'search_references', 'args' => ['query' => '用神']], $tokA);
    ok(($r['json']['ok'] ?? false) === true, '额度用尽后仍返回成功信封');
    ok(count(snippets($r['json'])) >= 1, '额度用尽后仍返回命中清单');
    ok(!array_key_exists('text', snippets($r['json'])[0]), '额度用尽后片段不带正文');
    ok(preg_match('/"snippets":\s*\[/', $r['raw']) === 1, '额度用尽后 snippets 仍是 JSON 数组');
    ok(str_contains(implode('', (array)($r['json']['warnings'] ?? [])), '额度已用尽'), '额度用尽后给 warnings');
    ok(in_array('lookup_rule', (array)($r['json']['next'] ?? []), true), '额度用尽后建议 lookup_rule');

    // 第一次检索已经记过 chunk 1 的 ref，这里要证明字符额度能盖过 ref 的存在
    $r = call($a['base'], '/tools.php', ['tool' => 'read_reference', 'args' => ['chunk_id' => 1]], $tokA);
    eq('REFERENCE_BUDGET', (string)($r['json']['error'] ?? ''), '额度用尽后已 ref 过的片段也展开不了');
    ok(!array_key_exists('data', (array)$r['json']), '额度用尽后展开失败不带 data');
    ok(str_contains(implode('', (array)($r['json']['suggested'] ?? [])), 'lookup_rule'), '展开被拒时建议 lookup_rule');

    // ---------------------------------------------------------------- 超额那一笔不落账
    echo "=== 字符额度（server B：10 字符，单次检索就超）===\n";
    $b = startSite($root, 'overshoot', ['LIUYAO_MAX_KB_CHARS_PER_SESSION' => '10']);
    $sites[] = $b;
    $tokB = token($b['base']);

    $r = call($b['base'], '/tools.php', ['tool' => 'search_references', 'args' => ['query' => '用神']], $tokB);
    ok(count(snippets($r['json'])) >= 1, '超额时仍列命中清单');
    ok(!array_key_exists('text', snippets($r['json'])[0]), '超额那一笔连正文都不给（不是先给再截断）');
    $r = call($b['base'], '/tools.php', ['tool' => 'read_reference', 'args' => ['chunk_id' => 1]], $tokB);
    eq('REFERENCE_FORBIDDEN', (string)($r['json']['error'] ?? ''), '超额时没有登记 refs（落到既有禁止路径，不是新开的口子）');

    // ---------------------------------------------------------------- 展开次数
    echo "=== 展开次数（server C：2 次，字符不限）===\n";
    $c = startSite($root, 'reads', [
        'LIUYAO_MAX_KB_CHARS_PER_SESSION' => '0',
        'LIUYAO_MAX_KB_READS_PER_SESSION' => '2',
    ]);
    $sites[] = $c;
    $tokC = token($c['base']);

    $r = call($c['base'], '/tools.php', ['tool' => 'search_references', 'args' => ['query' => '用神']], $tokC);
    ok(($r['json']['ok'] ?? false) === true, '字符额度 0 = 不限');

    // 传错 id 不该白烧次数：这次会被 REFERENCE_FORBIDDEN 拒掉
    $r = call($c['base'], '/tools.php', ['tool' => 'read_reference', 'args' => ['chunk_id' => 2]], $tokC);
    eq('REFERENCE_FORBIDDEN', (string)($r['json']['error'] ?? ''), '未检索过的片段被拒');

    $r1 = call($c['base'], '/tools.php', ['tool' => 'read_reference', 'args' => ['chunk_id' => 1]], $tokC);
    $r2 = call($c['base'], '/tools.php', ['tool' => 'read_reference', 'args' => ['chunk_id' => 1]], $tokC);
    ok(($r1['json']['ok'] ?? false) === true, '被拒那次没有消耗次数（第 1 次展开成功）');
    ok(($r2['json']['ok'] ?? false) === true, '第 2 次展开成功');
    ok(str_contains((string)($r2['json']['data']['reference']['text'] ?? ''), '用神旺相'), '第 2 次展开带正文');

    $r3 = call($c['base'], '/tools.php', ['tool' => 'read_reference', 'args' => ['chunk_id' => 1]], $tokC);
    ok($r3['status'] === 200, '第 3 次展开仍是 200 信封');
    eq('REFERENCE_BUDGET', (string)($r3['json']['error'] ?? ''), '第 3 次展开错误码 REFERENCE_BUDGET');
    ok(!array_key_exists('data', (array)$r3['json']), '第 3 次展开不带 data');
    ok(preg_match('/Exception|src\\\\|kb reads per session/', $r3['raw']) === 0, '超出次数后不泄漏内部文案');

    // ---------------------------------------------------------------- 参数别名不能绕过闸
    // read_reference 同时认 chunk_id 和 id（历史别名）。闸那边如果只认 chunk_id，
    // 模型改用 {"id": N} 就能把次数闸绕空——这条用例就是钉这个的。
    echo "=== 参数别名（server C 新会话：id 别名同样扣次数）===\n";
    $tokC2 = token($c['base']);
    $r = call($c['base'], '/tools.php', ['tool' => 'search_references', 'args' => ['query' => '用神']], $tokC2);
    ok(($r['json']['ok'] ?? false) === true, '新会话检索成功');

    $b1 = call($c['base'], '/tools.php', ['tool' => 'read_reference', 'args' => ['id' => 1]], $tokC2);
    $b2 = call($c['base'], '/tools.php', ['tool' => 'read_reference', 'args' => ['id' => 1]], $tokC2);
    $b3 = call($c['base'], '/tools.php', ['tool' => 'read_reference', 'args' => ['id' => 1]], $tokC2);
    ok(($b1['json']['ok'] ?? false) === true, 'id 别名第 1 次展开成功');
    ok(($b2['json']['ok'] ?? false) === true, 'id 别名第 2 次展开成功');
    eq('REFERENCE_BUDGET', (string)($b3['json']['error'] ?? ''), 'id 别名第 3 次同样被次数闸拦住');
    ok(!array_key_exists('data', (array)$b3['json']), 'id 别名超限时也不带 data');

    // ---------------------------------------------------------------- 客户端 IP 自检
    // ?action=ip 是运维用来判断"反代到底有没有把真实 IP 传下来"的端点（issue #46）。
    // 默认只信回环：本机起 php -S，REMOTE_ADDR 恒为 127.0.0.1，正好是可信代理。
    echo "=== 客户端 IP（server H：默认只信回环）===\n";
    $h = startSite($root, 'ip', []);
    $sites[] = $h;
    $tokH = token($h['base']);

    $r = call($h['base'], '/tools.php?action=ip', null, $tokH);
    eq('remote', (string)($r['json']['data']['source'] ?? ''), '没有代理头时 source=remote');
    eq('127.0.0.1', (string)($r['json']['data']['ip'] ?? ''), '没有代理头时 ip=REMOTE_ADDR');
    ok(($r['json']['data']['remote_trusted'] ?? null) === true, '回环来源被认作可信代理');

    // 令牌是绑真实 IP 的，所以"通过代理访问"必须用同一个 X-Real-IP 签发，
    // 否则第一次替换 IP 就会被 TOKEN_IP_MISMATCH 拒掉（这一步本身也说明了绑定生效）
    $tokH2 = token($h['base'], ['X-Real-IP: 198.51.100.7']);
    $r = call($h['base'], '/tools.php?action=ip', null, $tokH2, 'GET', ['X-Real-IP: 198.51.100.7']);
    eq('real_ip', (string)($r['json']['data']['source'] ?? ''), '可信代理给的 X-Real-IP 被采用');
    eq('198.51.100.7', (string)($r['json']['data']['ip'] ?? ''), 'ip 取到真实客户端');

    $r = call($h['base'], '/tools.php?action=ip', null, $tokH2);
    eq('TOKEN_IP_MISMATCH', (string)($r['json']['error'] ?? ''), '同一令牌换个真实 IP 就被拒（绑定的是真实 IP，不是代理地址）');

    $r = call($h['base'], '/tools.php?action=ip', null, $tokH, 'GET', ['X-Real-IP: not-an-ip']);
    eq('fallback', (string)($r['json']['data']['source'] ?? ''), '非法 X-Real-IP 被无视（标 fallback：传了头但值不可信）');
    eq('127.0.0.1', (string)($r['json']['data']['ip'] ?? ''), '非法 X-Real-IP 时 ip 仍是 REMOTE_ADDR');

    // 两个头一致：按模板配好的正常形态
    $both = ['X-Real-IP: 198.51.100.9', 'X-Forwarded-For: 198.51.100.9'];
    $tokH3 = token($h['base'], $both);
    $r = call($h['base'], '/tools.php?action=ip', null, $tokH3, 'GET', $both);
    eq('real_ip', (string)($r['json']['data']['source'] ?? ''), '两个头一致时采用 / 来源标 real_ip');
    eq('198.51.100.9', (string)($r['json']['data']['ip'] ?? ''), '两个头一致时取到真实客户端');

    // 两个头矛盾：说明有一层没按模板覆盖，客户端伪造的那个漏到了后端。
    // 此时两个都不用，退回 REMOTE_ADDR —— 退化成单桶，而不是"每个访客自选 IP"。
    $r = call($h['base'], '/tools.php?action=ip', null, $tokH, 'GET', [
        'X-Real-IP: 203.0.113.9',
        'X-Forwarded-For: 198.51.100.10',
    ]);
    eq('conflict', (string)($r['json']['data']['source'] ?? ''), '两个头对不上时标 conflict');
    eq('127.0.0.1', (string)($r['json']['data']['ip'] ?? ''), 'conflict 时退回 REMOTE_ADDR，不采信任何一个头');

    echo "=== 客户端 IP（server I：显式不信任任何代理）===\n";
    $i = startSite($root, 'ip-notrust', ['LIUYAO_TRUSTED_PROXIES' => '']);
    $sites[] = $i;
    $tokI = token($i['base']);
    $r = call($i['base'], '/tools.php?action=ip', null, $tokI, 'GET', ['X-Real-IP: 198.51.100.7']);
    eq('remote', (string)($r['json']['data']['source'] ?? ''), '可信列表为空时连回环都不信');
    eq('127.0.0.1', (string)($r['json']['data']['ip'] ?? ''), '此时 ip 仍是 REMOTE_ADDR');
    ok(($r['json']['data']['remote_trusted'] ?? null) === false, 'remote_trusted=false 能让运维看出没配');
} finally {
    foreach ($sites as $site) {
        stopSite($site);
    }
}

echo "========================================\n";
if ($fail > 0) {
    echo "  通过: {$pass}\n  失败: {$fail}\n";
    exit(1);
}
echo "  通过: {$pass}\n";
echo "  所有端到端断言通过。\n";
exit(0);
