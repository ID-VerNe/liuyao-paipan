<?php

/**
 * 响应完整性检查（#40）。
 *
 * 线上宿主机（ShanHuYun 免费主机）会在每份响应返回前追加一段第三方 HTML/JS
 * （`http://host.coms.su/`，页脚署名 `Host Provided By ShanHuYun Free Hosting`），
 * 后果是 `/api.php` 的 `Content-Type` 仍是 `application/json`，正文却多了几十字节
 * HTML，标准 `JSON.parse` 直接抛错；前端靠 `parseJsonLoose` 吞掉，注入从此无声无息。
 *
 * 这个脚本只做一件事：**拿真实响应，判断它是不是服务端发出的那一份**。
 * 它不修任何东西——注入发生在我们的代码之外，只有换主机（或代理层重写响应）能根治。
 *
 * 用法：
 *   php tools/response-integrity.php https://liuyao.likesyou.org
 *   php tools/response-integrity.php http://127.0.0.1:8080          # 本地 php -S
 *   php tools/response-integrity.php <url> --token=<token>          # 带上会话令牌，验 /tools.php
 *
 * 退出码：
 *   0 = 干净
 *   1 = 发现注入 / 响应被改动（真问题）
 *   2 = 没验到（网络不可达、非预期状态码、被主机 WAF 挑战页拦住）——不是"干净"
 */

declare(strict_types=1);

/** 已知的注入特征。命中任意一个就直接点名，不必靠"多字节"猜。 */
const INTEGRITY_MARKERS = [
    'host.coms.su',
    'Host Provided By',
    'ShanHuYun',
];

/**
 * 找出正文里第一段完整 JSON 的结束位置（左闭右开偏移）。
 *
 * 与 `liuyao-frontend/src/lib/parseJson.ts` 的 `parseJsonLoose` 用同一套括号配对，
 * 否则会出现"前端能解析、检查器说坏了"这种互相矛盾的结论。返回 0 表示找不到。
 */
function integrity_json_end(string $text): int
{
    $len = strlen($text);
    $start = null;
    for ($i = 0; $i < $len; $i++) {
        if ($text[$i] === '{' || $text[$i] === '[') {
            $start = $i;
            break;
        }
    }
    if ($start === null) {
        return 0;
    }

    $depth = 0;
    $inString = false;
    $escaped = false;
    for ($i = $start; $i < $len; $i++) {
        $ch = $text[$i];
        if ($inString) {
            if ($escaped) {
                $escaped = false;
            } elseif ($ch === '\\') {
                $escaped = true;
            } elseif ($ch === '"') {
                $inString = false;
            }
            continue;
        }
        if ($ch === '"') {
            $inString = true;
            continue;
        }
        if ($ch === '{' || $ch === '[') {
            $depth++;
        } elseif ($ch === '}' || $ch === ']') {
            $depth--;
            if ($depth === 0) {
                return $i + 1;
            }
        }
    }
    return 0;
}

/** 把可能很长的尾部压成一行短摘要，避免把整段注入脚本打满终端。 */
function integrity_preview(string $text, int $limit = 200): string
{
    $flat = preg_replace('/\s+/', ' ', $text) ?? $text;
    $flat = trim($flat);
    if (function_exists('mb_substr')) {
        return mb_strlen($flat) > $limit ? mb_substr($flat, 0, $limit) . '…' : $flat;
    }
    return strlen($flat) > $limit ? substr($flat, 0, $limit) . '…' : $flat;
}

/** 尾部是否命中已知注入特征；命中则返回那个特征本身。 */
function integrity_marker(string $tail): ?string
{
    foreach (INTEGRITY_MARKERS as $marker) {
        if (stripos($tail, $marker) !== false) {
            return $marker;
        }
    }
    return null;
}

/**
 * reason 区分两种失败：tail = "找到了 JSON、后面还多了东西"（注入证据），
 * no_shape = "整份响应的形状就不对"（可能是挑战页，不算注入）。
 *
 * @return array{ok: bool, problem: ?string, tail: string, reason: string}
 */
function integrity_check_json(string $body): array
{
    $end = integrity_json_end($body);
    if ($end === 0) {
        return ['ok' => false, 'problem' => '正文里找不到完整 JSON', 'tail' => integrity_preview($body), 'reason' => 'no_shape'];
    }
    $tail = substr($body, $end);
    if (trim($tail) === '') {
        return ['ok' => true, 'reason' => '', 'problem' => null, 'tail' => ''];
    }
    $marker = integrity_marker($tail);
    return [
        'ok' => false,
        'reason' => 'tail',
        'problem' => $marker === null
            ? 'JSON 之后还有多余字节'
            : "JSON 之后被注入第三方内容（命中特征 {$marker}）",
        'tail' => integrity_preview($tail),
    ];
}

/**
 * @return array{ok: bool, problem: ?string, tail: string}
 */
function integrity_check_html(string $body): array
{
    $pos = strripos($body, '</html>');
    if ($pos === false) {
        return ['ok' => false, 'problem' => '正文里没有 </html>', 'tail' => integrity_preview($body), 'reason' => 'no_shape'];
    }

    // 已知注入特征可能在正文任意位置（这台主机就把广告塞在 </body> 与 </html> 之间，
    // 而不是 </html> 之后）。只查尾部会把它判成干净 —— 先全篇扫特征。
    $marker = integrity_marker($body);
    if ($marker !== null) {
        return [
            'ok' => false,
            'reason' => 'marker',
            'problem' => "正文里命中第三方注入特征（{$marker}）",
            'tail' => integrity_preview(substr($body, max(0, strripos($body, $marker) - 80))),
        ];
    }

    // </body> 与 </html> 之间只允许空白。合法页面不会在这里放节点；
    // 宿主注入的广告、脚本、</noscript> 都会在这里现形。
    $bodyPos = strripos($body, '</body>');
    if ($bodyPos !== false && $bodyPos < $pos) {
        $between = substr($body, $bodyPos + strlen('</body>'), $pos - $bodyPos - strlen('</body>'));
        if (trim($between) !== '') {
            return [
                'ok' => false,
                'reason' => 'between',
                'problem' => '</body> 与 </html> 之间有第三方内容',
                'tail' => integrity_preview($between),
            ];
        }
    }

    $tail = substr($body, $pos + strlen('</html>'));
    if (trim($tail) === '') {
        return ['ok' => true, 'reason' => '', 'problem' => null, 'tail' => ''];
    }
    return [
        'ok' => false,
        'reason' => 'tail',
        'problem' => '</html> 之后还有多余字节',
        'tail' => integrity_preview($tail),
    ];
}

/**
 * 主机 WAF 的 JS 挑战页：会引用 `/aes.js`。
 *
 * **判据不看状态码**。实测这台主机把挑战页以 **200** 返回（`/` 只回 846 字节，
 * 是一张挑战页而不是我们的 index），所以"非 200 才算挑战页"会让挑战页被当成
 * 本站页面、被判定为"尾部干净"——那是把"没验到"说成"干净"，比漏检更坏。
 * 本站自己的页面永远不会引用 `/aes.js`（CSP 是 `script-src 'self'`，
 * `csp.test.ts` 也钉死了不含跨源引用）。
 */
function integrity_is_waf_challenge(string $body): bool
{
    return stripos($body, '/aes.js') !== false;
}

/**
 * 取 WAF 的 `__test` cookie。
 *
 * 为什么需要：这台主机给每个端点都套了 JS 挑战，没有 cookie 时 `/` 回的是 200
 * 挑战页，`integrity_run()` 只能判 SKIP（退出码 2）。也就是说**不改这里，
 * HTML 侧的 marker/between 判据在线上永远验不到**，只能靠手工打开浏览器。
 *
 * 取值顺序（都不设就照旧不发 Cookie，结果是 SKIP，脚本会明说）：
 *   1) `LIUYAO_TEST_COOKIE`：直接给值。`abc123`、`__test=abc123`、
 *      `__test=abc123; CONSENT=YES+` 三种写法都接受。
 *   2) `LIUYAO_COOKIE_BRIDGE_URL` + `LIUYAO_COOKIE_BRIDGE_KEY`：向 cookie-bridge
 *      领一次，按 `expires` 缓存在临时目录，避免每跑一次就消耗一次 key 次数。
 *
 * 返回 `['header' => ?string, 'source' => string]`，source 只用于输出——
 * 看到一串 SKIP 时，得能一眼分清"没配凭据"和"网络/证书有问题"。
 *
 * @return array{header: ?string, source: string}
 */
function integrity_cookie(bool $refresh = false): array
{
    // 一次运行要打好几个端点，bridge 领取结果在进程内复用一次就够。
    // $refresh 只给测试用：同一进程内改 env 后要能重新解析，否则测不出两种情形。
    static $memo = null;
    if (is_array($memo) && !$refresh) {
        return $memo;
    }

    $raw = getenv('LIUYAO_TEST_COOKIE');
    if (is_string($raw) && trim($raw) !== '') {
        $value = integrity_header_safe(trim($raw));
        $header = str_contains($value, '=') ? $value : '__test=' . $value;
        return $memo = ['header' => $header, 'source' => 'LIUYAO_TEST_COOKIE'];
    }

    $url = getenv('LIUYAO_COOKIE_BRIDGE_URL');
    $key = getenv('LIUYAO_COOKIE_BRIDGE_KEY');
    if (!is_string($url) || $url === '' || !is_string($key) || $key === '') {
        return $memo = ['header' => null, 'source' => '无（未配置凭据，大概率只能拿到挑战页）'];
    }

    $cache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liuyao-cookie-bridge-' . md5($url) . '.json';
    if (is_file($cache)) {
        $cached = json_decode((string)file_get_contents($cache), true);
        // expires 是毫秒时间戳；留 5 分钟余量，避免刚好在过期边界上被拒。
        if (is_array($cached) && (int)($cached['expires'] ?? 0) > (time() + 300) * 1000
            && is_string($cached['cookie'] ?? null) && $cached['cookie'] !== '') {
            return $memo = ['header' => '__test=' . $cached['cookie'], 'source' => 'cookie-bridge（本地缓存）'];
        }
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['X-Api-Key: ' . $key],
        CURLOPT_USERAGENT => integrity_user_agent(),
    ]);
    integrity_apply_ca($ch);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    $data = is_string($body) ? json_decode($body, true) : null;
    $value = integrity_header_safe(is_array($data) ? (string)($data['cookie'] ?? '') : '');
    if ($status !== 200 || $value === '') {
        return $memo = ['header' => null, 'source' => "cookie-bridge 领取失败（HTTP {$status}）"];
    }
    @file_put_contents($cache, (string)json_encode($data));
    // 缓存里是能过 WAF 的门票，别留在别人可读的临时目录权限上。
    @chmod($cache, 0600);

    return $memo = ['header' => '__test=' . $value, 'source' => 'cookie-bridge（刚领取）'];
}

/**
 * 头值消毒：cookie 来自环境变量或远端 JSON，含 CR/LF 就能往请求里插新头。
 * curl 一般会拒绝这种串，但那是实现细节，不该当成防线。
 */
function integrity_header_safe(string $value): string
{
    return trim(str_replace(["\r", "\n", "\0"], '', $value));
}

/**
 * UA 默认用真浏览器串：这类主机的 CDN 层按 UA 拦，不带 UA 直接 520——
 * 那不是"站点挂了"，是"请求根本没进去"，用工具自己的 UA 只会把问题说错。
 * `LIUYAO_TEST_UA` 可覆盖（例如想复现非浏览器调用方的遭遇）。
 */
function integrity_user_agent(): string
{
    $ua = getenv('LIUYAO_TEST_UA');
    if (is_string($ua) && trim($ua) !== '') {
        return trim($ua);
    }
    return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'
        . ' (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
}

/**
 * 配 CA。本地 PHP 常常没有系统 CA（Windows 尤其），不配就直接连不上。
 * 复用部署里已有的 `LIUYAO_CA_BUNDLE`，**不**提供"关掉校验"的开关：
 * 那等于把"响应是否被改过"这件事交给一个连身份都不验的连接来回答。
 *
 * @param CurlHandle $ch
 */
function integrity_apply_ca($ch): void
{
    $ca = getenv('LIUYAO_CA_BUNDLE');
    if (is_string($ca) && $ca !== '' && is_file($ca)) {
        curl_setopt($ch, CURLOPT_CAINFO, $ca);
    }
}

/**
 * 拉一个 URL，返回正文 + 状态码 + Content-Type。
 *
 * @return array{status: int, body: string, type: string, error: ?string}
 */
function integrity_fetch(string $url, array $headers = []): array
{
    $cookie = integrity_cookie()['header'];
    if ($cookie !== null) {
        $headers[] = 'Cookie: ' . $cookie;
    }

    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => array_merge(['Cache-Control: no-cache'], $headers),
        CURLOPT_USERAGENT => integrity_user_agent(),
    ];
    // 本地 PHP 常常没有系统 CA（Windows 尤其），此时不配 CAINFO 会直接连不上。
    integrity_apply_ca($ch);
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $error = $body === false ? (curl_error($ch) ?: 'curl 失败') : null;
    curl_close($ch);

    return [
        'status' => $status,
        'body' => is_string($body) ? $body : '',
        'type' => $type,
        'error' => $error,
    ];
}

/**
 * 走一遍要检查的端点。
 *
 * @return array{clean: bool, checked: int, failed: int, skipped: int, lines: string[]}
 */
function integrity_run(string $base, ?string $token = null): array
{
    $base = rtrim($base, '/');
    $headers = $token === null ? [] : ['X-Liuyao-Token: ' . $token];

    $targets = [
        ['path' => '/api.php', 'kind' => 'json'],
        ['path' => '/api.php?action=session', 'kind' => 'json'],
        ['path' => '/tools.php?action=stats', 'kind' => 'json'],
        ['path' => '/', 'kind' => 'html'],
    ];

    $checked = 0;
    $failed = 0;
    $skipped = 0;
    $lines = [];

    foreach ($targets as $t) {
        $url = $base . $t['path'];
        $r = integrity_fetch($url, $headers);

        if ($r['error'] !== null) {
            $skipped++;
            $lines[] = "  [SKIP] {$t['path']}  连不上：{$r['error']}";
            continue;
        }
        // 顺序要紧：先看有没有注入证据，再认挑战页。
        // 宿主机注入的内容是可变的——线上实测它把 WAF 自己的 JS（含 /aes.js）
        // 追加到了 JSON 后面。若在这里先按 /aes.js 判挑战页，就会把"发现注入"
        // 降级成"没验到"，退出码从 1 变成 2，真故障被当成噪音。
        if ($t['path'] === '/tools.php?action=stats' && $r['status'] === 401) {
            // 没令牌时这里本来就该是 401 JSON；仍然是 JSON，照样能验完整性
            $lines[] = "  [INFO] {$t['path']}  401（未带令牌），仍按 JSON 校验";
        } elseif ($r['status'] >= 400) {
            $skipped++;
            $lines[] = "  [SKIP] {$t['path']}  HTTP {$r['status']}，不是可判定的正常响应";
            continue;
        }

        $check = $t['kind'] === 'json'
            ? integrity_check_json($r['body'])
            : integrity_check_html($r['body']);

        // 第一条：找到了正常 JSON/HTML、但尾部/正文特征/body 与 html 之间有注入证据
        // → 报 FAIL。三种 reason 都算证据，不能只认 tail，否则 HTML 里的 marker/between
        // 会继续走到下面的挑战页判定、被降级成 SKIP。
        // 这一条优先于挑战页判定——注入的内容可以长得像挑战页（线上实测就是
        // 宿主机把 WAF 自己的 JS 塞进 JSON 尾部），不能反过来让它隐身。
        if (!$check['ok'] && in_array($check['reason'] ?? '', ['tail', 'marker', 'between'], true)) {
            $failed++;
            $lines[] = "  [FAIL] {$t['path']}  {$check['problem']}";
            if ($check['tail'] !== '') {
                $lines[] = "         尾部：{$check['tail']}";
            }
            continue;
        }

        // 第二条：整份响应就是 WAF 挑战页（JSON 端点拿到的是一张 HTML 挑战页，
        // 或 HTML 端点虽然结构完整但引用 /aes.js）→ 这次根本没验到本站响应。
        if (integrity_is_waf_challenge($r['body'])) {
            $skipped++;
            $lines[] = "  [SKIP] {$t['path']}  HTTP {$r['status']} 主机 WAF 挑战页（引用 /aes.js），没拿到站点响应";
            continue;
        }

        // 第三条：其余失败才是真的响应损坏
        if (!$check['ok']) {
            $failed++;
            $lines[] = "  [FAIL] {$t['path']}  {$check['problem']}";
            if ($check['tail'] !== '') {
                $lines[] = "         尾部：{$check['tail']}";
            }
            continue;
        }

        $checked++;
        $lines[] = "  [ OK ] {$t['path']}  " . strlen($r['body']) . ' 字节，尾部干净';
    }

    // clean = "这次全部验过而且都干净"。跳过一个也不算干净——否则 3 个干净 +
    // 1 个挑战页时 clean=true、CLI 却退出 2，两个口径打架，调用方不知道信哪个。
    return [
        'clean' => $failed === 0 && $skipped === 0 && $checked > 0,
        'checked' => $checked,
        'failed' => $failed,
        'skipped' => $skipped,
        'lines' => $lines,
    ];
}

function integrity_main(array $argv): int
{
    $base = '';
    $token = null;
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--token=')) {
            $token = substr($arg, strlen('--token='));
            continue;
        }
        if ($base === '') {
            $base = $arg;
        }
    }

    if ($base === '') {
        fwrite(STDERR, "用法：php tools/response-integrity.php <baseUrl> [--token=<token>]\n");
        return 2;
    }

    echo "响应完整性检查：{$base}\n";
    $cookie = integrity_cookie();
    echo "  Cookie：{$cookie['source']}\n";
    $result = integrity_run($base, $token);
    foreach ($result['lines'] as $line) {
        echo $line . "\n";
    }
    echo "----------------------------------------\n";

    if ($result['failed'] > 0) {
        echo "  注入 / 响应被改动：{$result['failed']} 处\n";
        echo "  这不在我们的代码里——见 deploy/HOST-MIGRATION.md。\n";
        return 1;
    }
    if ($result['checked'] === 0) {
        echo "  一个端点都没验到（{$result['skipped']} 个跳过）——这不等于干净。\n";
        echo "  排查：网络是否可达、本地 CA 是否配（LIUYAO_CA_BUNDLE）、是否被主机 WAF 拦。\n";
        if ($cookie['header'] === null) {
            echo "  这台主机套了 JS 挑战：配 LIUYAO_TEST_COOKIE 或 LIUYAO_COOKIE_BRIDGE_URL/KEY 再来一次。\n";
        }
        return 2;
    }
    if ($result['skipped'] > 0) {
        echo "  {$result['checked']} 个端点尾部干净，另有 {$result['skipped']} 个没验到（不是\"干净\"）\n";
        return 2;
    }
    echo "  所有端点尾部干净。\n";
    return 0;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(integrity_main($argv));
}
