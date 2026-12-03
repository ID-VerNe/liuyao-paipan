<?php

/**
 * `tools/response-integrity.php` 的自检（#40）。
 *
 * 分两层：
 *  1. 纯函数层：把"干净 / 被追加脏字节 / 找不到 JSON / JSON 不完整"这些形态直接喂给判定函数；
 *  2. 端到端层：起两个 `php -S`，一个回干净响应、一个在响应尾部追加和线上一样的
 *     宿主机广告片段，确认脚本对前者报干净、对后者**真的报红**。
 *
 * 第 2 层是关键：只测判定函数的话，把"检查"接到 HTTP 上那一段（拿错端点、状态码分支
 * 写反、curl 拿到空串当干净）没有任何东西在管。
 */

declare(strict_types=1);

require_once __DIR__ . '/../tools/response-integrity.php';

$pass = 0;
$fail = 0;

function eq(string $name, mixed $expected, mixed $actual): void
{
    global $pass, $fail;
    if ($expected === $actual) {
        $pass++;
        echo "  [PASS] {$name}\n";
        return;
    }
    $fail++;
    echo "  [FAIL] {$name}  期望=" . var_export($expected, true) . ' 实际=' . var_export($actual, true) . "\n";
}

function ok(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$name}\n";
        return;
    }
    $fail++;
    echo "  [FAIL] {$name}\n";
}

/** 线上注入片段的形态（缩略版），含已知特征串。 */
const INJECT = "\n<div style=\"text-align:center\"><div style=\"position:relative\">"
    . "<a href=\"http://host.coms.su/\">Host Provided By ShanHuYun Free Hosting</a>"
    . "</div></div>\n";

// ---------------------------------------------------------------- 纯函数层

echo "=== JSON 判定 ===\n";
$clean = '{"ok":true,"data":{"token":"v1.abc.def"}}';
$r = integrity_check_json($clean);
ok('干净 JSON -> ok', $r['ok'] === true);
eq('干净 JSON 无 problem', null, $r['problem']);

$r = integrity_check_json($clean . INJECT);
ok('带注入的 JSON -> 不 ok', $r['ok'] === false);
ok('问题描述点名注入特征', str_contains((string)$r['problem'], 'host.coms.su'));
ok('尾部摘要带上了注入内容', str_contains($r['tail'], 'Host Provided By'));

$r = integrity_check_json($clean . "\n\n  \n");
ok('JSON 后只有空白 -> 仍算干净', $r['ok'] === true);

$r = integrity_check_json($clean . 'extra');
ok('JSON 后有非空白杂字节 -> 不 ok（即使没命中特征）', $r['ok'] === false);
ok('杂字节算"多余字节"而不是注入', str_contains((string)$r['problem'], '多余字节'));

$r = integrity_check_json('<html><body>502 Bad Gateway</body></html>');
ok('根本不是 JSON -> 不 ok', $r['ok'] === false);
ok('提示找不到完整 JSON', str_contains((string)$r['problem'], '找不到完整 JSON'));

$r = integrity_check_json('{"ok":true,');
ok('JSON 没闭合 -> 不 ok', $r['ok'] === false);

// 括号在字符串里的情况：parseJsonLoose 用同一套状态机，这里要和它结论一致
$tricky = '{"a":"} not the end","b":[1,2]}';
$r = integrity_check_json($tricky);
ok('字符串里的括号不参与配对', $r['ok'] === true);

$tricky2 = '{"a":"escaped \\" quote","b":1}';
$r = integrity_check_json($tricky2);
ok('转义引号不提前结束字符串', $r['ok'] === true);

// BOM / 前导空白：前端会先 trim + 去 BOM，检查器也要容忍
$r = integrity_check_json("\u{FEFF}" . $clean);
ok('前导 BOM 不影响判定', $r['ok'] === true);

echo "=== HTML 判定 ===\n";
$html = "<!doctype html><html><head></head><body>hi</body></html>";
$r = integrity_check_html($html);
ok('干净 HTML -> ok', $r['ok'] === true);

$r = integrity_check_html($html . INJECT);
ok('</html> 之后有注入 -> 不 ok', $r['ok'] === false);
ok('HTML 注入也点名特征', str_contains((string)$r['problem'], 'host.coms.su'));

$r = integrity_check_html($html . "\n<!-- built at 1 -->\n");
ok('</html> 后有 HTML 注释 -> 仍不 ok（任何字节都算改动）', $r['ok'] === false);

$r = integrity_check_html('<div>no closing tag</div>');
ok('没有 </html> -> 不 ok', $r['ok'] === false);

// 线上实际形态：广告塞在 </body> 与 </html> 之间（而不是 </html> 之后）。
$before = "<!doctype html><html><body>hi</body>\n<div><a href=\"http://host.coms.su/\">Host Provided By ShanHuYun Free Hosting</a></div>\n</html>";
$r = integrity_check_html($before);
ok('</body> 与 </html> 之间的注入 -> 不 ok', $r['ok'] === false);
eq('已知特征优先归因为 marker', 'marker', $r['reason']);

// 未命中已知特征、但 body 与 html 之间多了节点：仍必须报红。
$unknown = "<!doctype html><html><body>hi</body>\n<div>some ad</div>\n</html>";
$r = integrity_check_html($unknown);
ok('未知节点在 body 与 html 之间 -> 不 ok', $r['ok'] === false);
eq('归因为 between', 'between', $r['reason']);
ok('错误信息点明位置', str_contains((string)$r['problem'], '之间有第三方内容'));

// 特征在正文里但不在 </body> 之后（例如塞在 body 内部）也要命中。
$inside = '<!doctype html><html><body><a href="http://host.coms.su/">Host Provided By ShanHuYun Free Hosting</a></body></html>';
$r = integrity_check_html($inside);
ok('正文内部命中注入特征 -> 不 ok', $r['ok'] === false);
eq('归因为 marker', 'marker', $r['reason']);

// 干净页面不能因为新加的 between / marker 检查变成假红。
$r = integrity_check_html("<!doctype html><html><body>hi</body>\n</html>");
ok('body 与 html 之间只有空白 -> 仍 ok', $r['ok'] === true);

$r = integrity_check_html(strtoupper($html) . INJECT);
ok('大写 </HTML> 也能定位', $r['ok'] === false);

echo "=== WAF 挑战页识别 ===\n";
ok('引用 /aes.js 就是挑战页', integrity_is_waf_challenge('<script src="/aes.js"></script>'));
// 这条是线上实测踩出来的：这台主机把挑战页以 **200** 返回，如果判据里带
// "状态码非 200"，挑战页会被当成正常页面、被判定成"尾部干净"。
ok('200 返回的挑战页同样要认出来', integrity_is_waf_challenge('<!doctype html><html><head><script src="/aes.js"></script></head><body>checking</body></html>'));
ok('普通 502 不算挑战页', !integrity_is_waf_challenge('<h1>502 Bad Gateway</h1>'));
ok('本站页面不会引用 /aes.js', !integrity_is_waf_challenge('<!doctype html><html><body>六爻</body></html>'));

// ---------------------------------------------------------------- 端到端层

$tmp = sys_get_temp_dir() . '/liuyao-integrity-' . bin2hex(random_bytes(6));
mkdir($tmp, 0777, true);

// 两个 router：一个干净，一个把线上那套注入原样追加到每个响应后面。
$router = <<<'PHP'
<?php
$dirty = %DIRTY%;
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    $body = "<!doctype html><html><head><title>t</title></head><body>ok</body></html>";
} elseif ($path === '/404.php') {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    $body = '{"ok":false,"error":"NOT_FOUND"}';
} else {
    header('Content-Type: application/json; charset=utf-8');
    $body = '{"ok":true,"data":{"token":"v1.a.b"},"items":[1,2,3]}';
}
echo $body;
if ($dirty === 1) {
    echo "\n<div style=\"text-align:center\"><div style=\"position:relative\"><a href=\"http://host.coms.su/\">Host Provided By ShanHuYun Free Hosting</a></div></div>\n";
}
PHP;

$cleanRouter = str_replace('%DIRTY%', '0', $router);
$dirtyRouter = str_replace('%DIRTY%', '1', $router);
file_put_contents($tmp . '/clean.php', $cleanRouter);
file_put_contents($tmp . '/dirty.php', $dirtyRouter);

// 第三张：模拟线上那台主机——所有请求都回一张 **200** 的 WAF JS 挑战页。
// 这张牌专门用来防"把挑战页当成本站页面判成干净"这个错法（线上实测就踩过）。
file_put_contents($tmp . '/waf.php', <<<'PHP'
<?php
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html><head><script src="/aes.js"></script></head><body>checking your browser</body></html>';
PHP);

/** 挑一个空闲端口（避免固定端口撞上别的东西时整条测试假红）。 */
function freePort(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException('挑不到空闲端口');
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr((string)$name, (int)strrpos((string)$name, ':') + 1);
}

/**
 * @return array{proc: resource, base: string}
 */
function startServer(string $routerFile, string $logDir): array
{
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $port = freePort();
        $desc = [
            1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'out.log', 'a'],
            2 => ['file', $logDir . DIRECTORY_SEPARATOR . 'err.log', 'a'],
        ];
        $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $routerFile], $desc, $pipes, null, null);
        if (!is_resource($proc)) {
            throw new RuntimeException('起不了 php -S');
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

$procs = [];
try {
    $a = startServer($tmp . '/clean.php', $tmp);
    $procs[] = $a['proc'];
    $cleanBase = $a['base'];
    $b = startServer($tmp . '/dirty.php', $tmp);
    $procs[] = $b['proc'];
    $dirtyBase = $b['base'];
    $c = startServer($tmp . '/waf.php', $tmp);
    $procs[] = $c['proc'];
    $wafBase = $c['base'];

    echo "=== 端到端：干净站点 ===\n";
    $res = integrity_run($cleanBase);
    ok('干净站点无失败项', $res['failed'] === 0);
    eq('干净站点无跳过项', 0, $res['skipped']);
    eq('干净站点实际验了 4 个端点', 4, $res['checked']);
    ok('干净站点整体判定为 clean', $res['clean'] === true);
    ok('四个端点都验过', count($res['lines']) === 4);

    echo "=== 端到端：注入站点 ===\n";
    $res = integrity_run($dirtyBase);
    ok('注入站点有失败项', $res['failed'] > 0);
    ok('注入站点整体判定为 NOT clean', $res['clean'] === false);
    ok('报告里点名注入特征', str_contains(implode("\n", $res['lines']), 'host.coms.su'));

    // 关键回归：注入的 JSON 仍然是"能 parse 出东西"的，如果检查器只看 JSON.parse
    // 成不成功（或者用了 parseJsonLoose 那种宽松解析），这里会假绿。
    $r = integrity_fetch($dirtyBase . '/api.php');
    ok('注入响应的 Content-Type 仍是 application/json', str_contains($r['type'], 'application/json'));
    ok('注入响应用宽松解析"看起来"没问题（说明只看能否解出 JSON 会漏）', integrity_json_end($r['body']) > 0);
    ok('但严格 JSON.parse 会失败', json_decode($r['body']) === null && json_last_error() !== JSON_ERROR_NONE);

    echo "=== 端到端：WAF 挑战页站点（200 返回挑战页）===\n";
    $res = integrity_run($wafBase);
    eq('挑战页站点一个端点都没验到', 0, $res['checked']);
    eq('四个端点全被标成跳过', 4, $res['skipped']);
    ok('没验到不等于发现注入', $res['failed'] === 0);
    // 这条是关键：clean 必须是 false。否则"全是挑战页"会被报成"都干净"，
    // 那正是线上第一次跑时把 846 字节挑战页判成 [ OK ] 的那个错。
    ok('没验到时不算 clean', $res['clean'] === false);
    ok('报告里点明是挑战页', str_contains(implode("\n", $res['lines']), '挑战页'));

    echo "=== 端到端：注入内容里带 /aes.js，不能被挑战页判据吞掉 ===\n";
    // 线上实测注入的是宿主机 WAF 自己的 JS（含 /aes.js）。若把"正文里有 /aes.js"
    // 放在尾部判定之前当成挑战页，这里会从 FAIL 降级成 SKIP，退出码 1 → 2。
    $injectedChallenge = '{"ok":true}<script src="/aes.js"></script>';
    $chk = integrity_check_json($injectedChallenge);
    ok('带 /aes.js 的注入仍被判为 JSON 尾部注入', $chk['ok'] === false);
    ok('判定理由说的是多余字节而不是挑战页', str_contains((string)$chk['problem'], '多余字节'));
    ok('正文确实含 /aes.js（这个用例的前提）', integrity_is_waf_challenge($injectedChallenge));

    // 部分跳过：3 个 JSON 端点干净 + `/` 是挑战页 → checked=3/skipped=1，
    // clean 必须为 false，否则与 CLI 退出 2 的口径冲突（评审 P1-2）。
    // 这里起真站点而不是构造常量，避免写出恒真断言。
    file_put_contents($tmp . '/partial.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><script src="/aes.js"></script></head><body>checking</body></html>';
    return;
}
header('Content-Type: application/json; charset=utf-8');
echo '{"ok":true,"data":{"token":"v1.a.b"}}';
PHP);
    $d = startServer($tmp . '/partial.php', $tmp);
    $procs[] = $d['proc'];
    $res = integrity_run($d['base']);
    eq('部分跳过时 checked=3', 3, $res['checked']);
    eq('部分跳过时 skipped=1', 1, $res['skipped']);
    eq('部分跳过时 failed=0', 0, $res['failed']);
    ok('部分跳过时 clean=false（与 CLI 退出码一致）', $res['clean'] === false);

    // HTML 注入在 </body> 与 </html> 之间，且内容带 /aes.js 但没有已知特征。
    // 旧逻辑只对 reason=tail 快速 FAIL，这种 between 会继续走到挑战页判定、被降级成
    // SKIP（退出码 2），等于新检测白做。必须报 FAIL。
    file_put_contents($tmp . '/html-between-aes.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><body>ok</body><div><script src="/aes.js"></script>ad</div></html>';
    return;
}
header('Content-Type: application/json; charset=utf-8');
echo '{"ok":true,"data":{"token":"v1.a.b"}}';
PHP);
    $e = startServer($tmp . '/html-between-aes.php', $tmp);
    $procs[] = $e['proc'];
    $res = integrity_run($e['base']);
    eq('between + /aes.js 仍算失败', 1, $res['failed']);
    eq('between + /aes.js 不被降级成 SKIP', 0, $res['skipped']);
    ok('between + /aes.js 整体 NOT clean', $res['clean'] === false);
    ok('报告点明 body 与 html 之间', str_contains(implode("\n", $res['lines']), '之间有第三方内容'));

    // 主机 WAF：没有 __test cookie 时每个端点都回 200 挑战页，整个检查只能 SKIP。
    // 线上这台主机就是这样，于是 HTML 侧的 marker/between 判据永远验不到。
    // 这里用假站点复现两种情形：没凭据 → 全跳过；给了凭据 → 拿到真页面并判 FAIL。
    echo "=== 端到端：给了 WAF cookie 才能验到真页面 ===\n";
    file_put_contents($tmp . '/waf-gate.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (!str_contains((string)($_SERVER['HTTP_COOKIE'] ?? ''), '__test=')) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><script src="/aes.js"></script></head><body>checking</body></html>';
    return;
}
if ($path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><body>ok</body><div><a href="http://host.coms.su/">Host Provided By ShanHuYun</a></div></html>';
    return;
}
header('Content-Type: application/json; charset=utf-8');
echo '{"ok":true,"data":{"token":"v1.a.b"}}';
PHP);
    $g = startServer($tmp . '/waf-gate.php', $tmp);
    $procs[] = $g['proc'];

    putenv('LIUYAO_TEST_COOKIE');
    putenv('LIUYAO_COOKIE_BRIDGE_URL');
    putenv('LIUYAO_COOKIE_BRIDGE_KEY');
    integrity_cookie(true);
    $res = integrity_run($g['base']);
    eq('没配凭据时一个端点都没验到', 0, $res['checked']);
    eq('没配凭据时四个端点全跳过', 4, $res['skipped']);
    ok('没配凭据时不算 clean', $res['clean'] === false);
    ok('没配凭据时报告点明挑战页', str_contains(implode("\n", $res['lines']), '挑战页'));

    putenv('LIUYAO_TEST_COOKIE=abc123');
    $c = integrity_cookie(true);
    eq('裸值补上 __test= 前缀', '__test=abc123', (string)$c['header']);
    eq('来源标为环境变量', 'LIUYAO_TEST_COOKIE', $c['source']);

    $res = integrity_run($g['base']);
    eq('带凭据后跳到 0 个', 0, $res['skipped']);
    eq('带凭据后验到 4 个端点', 4, $res['checked'] + $res['failed']);
    eq('带凭据后 / 的注入被抓到', 1, $res['failed']);
    ok('带凭据后报告点明注入特征', str_contains(implode("\n", $res['lines']), '注入特征'));

    // 整串 cookie（带别的键）也要能用，否则运维得自己拆开拼。
    putenv('LIUYAO_TEST_COOKIE=__test=xyz; CONSENT=YES+');
    $c = integrity_cookie(true);
    eq('整串 cookie 原样透传', '__test=xyz; CONSENT=YES+', (string)$c['header']);

    // cookie 来自环境变量或远端 JSON，含 CR/LF 就能往请求里塞新头。
    putenv("LIUYAO_TEST_COOKIE=__test=abc\r\nX-Injected: 1");
    $c = integrity_cookie(true);
    ok('cookie 里的 CR/LF 被剥掉', !str_contains((string)$c['header'], "\n") && !str_contains((string)$c['header'], "\r"));
    ok('剥掉后仍是正常 cookie 头', str_starts_with((string)$c['header'], '__test=abc'));

    putenv('LIUYAO_TEST_COOKIE');
} finally {
    foreach ($procs as $p) {
        if (is_resource($p)) {
            proc_terminate($p);
            proc_close($p);
        }
    }
}

// 清理：Windows 上刚被 terminate 的进程可能还占着文件，失败不算错
foreach (glob($tmp . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tmp);

echo "========================================\n";
echo "  通过: {$pass}\n";
if ($fail > 0) {
    echo "  失败: {$fail}\n";
    exit(1);
}
echo "  所有断言通过。\n";
exit(0);
