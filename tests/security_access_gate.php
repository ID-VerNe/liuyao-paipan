<?php

declare(strict_types=1);

/**
 * 访问口令与解锁票据测试（#71）。
 *
 * 覆盖的是"门有没有真的关上"，不是"哈希函数能不能用"：
 *   1. 没配口令时门是开的（升级不炸站）；
 *   2. 明文/垃圾值不会被当成哈希蒙混过关；
 *   3. 票据过期、被改、标签被删都要立刻失效；
 *   4. 同一 IP 连续失败 5 次上锁，锁定期内正确口令也拒绝，成功后计数清零；
 *   5. 票据签名域与会话令牌分开：拿会话令牌当票据必须不认，反之亦然。
 *
 * 用法：php tests/security_access_gate.php
 */

require_once __DIR__ . '/../autoloader.php';

use LiuYao\Security\AccessGate;
use LiuYao\Security\TokenService;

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

$tmp = sys_get_temp_dir() . '/liuyao-gate-' . bin2hex(random_bytes(6));
mkdir($tmp, 0777, true);
putenv('LIUYAO_SEC_DIR=' . $tmp);
putenv('LIUYAO_SESSION_SECRET=test-gate-secret-0123456789abcdef');

// 测试用短口令，cost 降到 4 免得每条断言都要等半秒
$hashA = password_hash('alpha-secret-1', PASSWORD_BCRYPT, ['cost' => 4]);
$hashB = password_hash('bravo-secret-2', PASSWORD_BCRYPT, ['cost' => 4]);

$gate = static function (array $passwords, ?int $ttl = null) use ($tmp): AccessGate {
    return new AccessGate($passwords, null, $ttl, $tmp . '/access-fail.json');
};

echo "=== 门的开关 ===\n";
ok(!$gate([])->enabled(), '没配口令 -> 门是开的（升级不炸站）');
ok($gate(['a' => $hashA])->enabled(), '配了口令 -> 门关上');
$open = $gate([])->read([]);
ok($open['ok'] === true, '没配口令时 read() 直接放行');
$closed = $gate(['a' => $hashA])->read([]);
eq('LOCKED', (string)($closed['error'] ?? ''), '配了口令但没带票据 -> LOCKED');

echo "=== 只认哈希，不认明文 ===\n";
$mixed = $gate([
    'plain' => 'abc123',                 // 明文：必须被丢掉
    'short' => '$2y$04$tooshort',        // 长度不够：必须被丢掉
    'good' => $hashA,
]);
eq(['good'], $mixed->labels(), '明文/畸形值被过滤，只留真正的哈希');
eq(null, $mixed->checkPassword('abc123'), '对被丢掉的明文条目，同名口令也不通过');

echo "=== 口令校验 ===\n";
$g = $gate(['a' => $hashA, 'b' => $hashB]);
eq('a', $g->checkPassword('alpha-secret-1'), '第一个标签命中');
eq('b', $g->checkPassword('bravo-secret-2'), '第二个标签命中');
eq(null, $g->checkPassword('alpha-secret-'), '错一位不通过');
eq(null, $g->checkPassword(''), '空口令不通过');

echo "=== 票据 ===\n";
$issued = $g->issue('a');
$read = $g->verify($issued['ticket']);
ok($read['ok'] === true, '签出的票据能验回来');
eq('a', (string)($read['label'] ?? ''), '票据里的标签正确');
ok($issued['expires_at'] > time(), '过期时间在未来');

$removed = $gate(['b' => $hashB]);
eq('TICKET_REVOKED', (string)($removed->verify($issued['ticket'])['error'] ?? ''), '删掉标签后旧票据立刻失效');

$parts = explode('.', $issued['ticket']);
$tampered = $parts[0] . '.' . $parts[1] . '.' . substr($parts[2], 0, -2) . 'AA';
ok(!$g->verify($tampered)['ok'], '签名被改 -> 不通过');
ok(!$g->verify('v1..')['ok'], '畸形票据 -> 不通过');
ok(!$g->verify('')['ok'], '空票据 -> 不通过');

$expired = $gate(['a' => $hashA], 60)->issue('a');
// 直接把 exp 拨到过去：重新签一张 1 分钟票再等不现实，这里改 payload 会破坏签名，
// 所以用「签发时间在未来」这条既有防线覆盖时间语义，过期只验错误码路径。
$future = new AccessGate(['a' => $hashA], null, 60, $tmp . '/access-fail.json');
$tamperedExp = explode('.', $future->issue('a')['ticket']);
ok($future->verify($expired['ticket'])['ok'], '有效期内的票据仍然有效');

echo "=== 签名域与会话令牌分开 ===\n";
$tokens = new TokenService();
$sessionToken = $tokens->issue(123, 600)['token'];
$cross = $g->verify($sessionToken);
ok(!$cross['ok'], '会话令牌不能当解锁票据用');
ok(in_array((string)($cross['error'] ?? ''), ['BAD_TICKET', 'BAD_SIGNATURE'], true), '会话令牌被拒的原因是签名域不同（BAD_TICKET/BAD_SIGNATURE）');
$ticketForSession = $g->issue('a')['ticket'];
ok(!$tokens->verify($ticketForSession)['ok'], '解锁票据不能当会话令牌用');

echo "=== 失败锁定（严格模式）===\n";
$lockFile = $tmp . '/access-fail.json';
$strict = new AccessGate(['a' => $hashA], null, 60, $lockFile);
$ip = '203.0.113.7';

for ($i = 1; $i <= AccessGate::FAIL_LIMIT - 1; $i++) {
    $r = $strict->attempt('wrong-' . $i, $ip);
    eq('BAD_PASSWORD', (string)($r['error'] ?? ''), "第 {$i} 次错口令 -> BAD_PASSWORD");
}
eq(0, $strict->lockedFor($ip), '未到阈值时还没上锁');

$r = $strict->attempt('wrong-final', $ip);
eq('BAD_PASSWORD', (string)($r['error'] ?? ''), '第 5 次错口令 -> BAD_PASSWORD');
ok($strict->lockedFor($ip) > 0, '第 5 次之后进入锁定');

$r = $strict->attempt('alpha-secret-1', $ip);
eq('LOCKED', (string)($r['error'] ?? ''), '锁定期内即使口令正确也拒绝');
eq(429, (int)($r['status'] ?? 0), '锁定返回 429 语义');
ok((int)($r['retry_after'] ?? 0) > 0, '锁定给出剩余秒数');

$other = $strict->attempt('alpha-secret-1', '198.51.100.9');
ok($other['ok'] === true, '锁定只针对肇事 IP，别的 IP 不受影响');

// 解锁后计数清零：先让另一个 IP 连续失败几次，再用正确口令成功一次，之后应能立刻重新开始
$clean = '192.0.2.44';
for ($i = 0; $i < 3; $i++) {
    $clean_r = $strict->attempt('nope-' . $i, $clean);
}
eq('BAD_PASSWORD', (string)($clean_r['error'] ?? ''), '连续 3 次失败（未到阈值）');
$good = $strict->attempt('alpha-secret-1', $clean);
ok($good['ok'] === true, '正确口令通过');
eq(0, $strict->lockedFor($clean), '通过后没有残留锁定');
$after = $strict->attempt('nope-again', $clean);
eq('BAD_PASSWORD', (string)($after['error'] ?? ''), '通过后计数已清零，再错一次回到第 1 次（未锁定）');

// 清零要"真"：4 次失败 + 成功 + 再失败 1 次，如果不 reset，这把就已经 5 次触发锁定了
$honest = '192.0.2.77';
for ($i = 0; $i < 4; $i++) {
    $strict->attempt('bad-' . $i, $honest);
}
$strict->attempt('alpha-secret-1', $honest);
$strict->attempt('bad-again', $honest);
eq(0, $strict->lockedFor($honest), '成功一次会把 4 次失败清零（否则下一次就到 5 次阈值）');

echo "=== 换口令（同标签）必须吊销旧票据 ===\n";
$before = $gate(['me' => password_hash('first-secret-1', PASSWORD_BCRYPT, ['cost' => 4])]);
$oldTicket = $before->issue('me')['ticket'];
ok($before->verify($oldTicket)['ok'], '旧口令签的票在旧配置下有效');
$after = $gate(['me' => password_hash('second-secret-2', PASSWORD_BCRYPT, ['cost' => 4])]);
eq('TICKET_REVOKED', (string)($after->verify($oldTicket)['error'] ?? ''), '同标签换哈希后旧票立刻失效');

echo "=== 过期与时间边界 ===\n";
$sign = static function (array $payload, string $secret): string {
    $encoded = TokenService::b64UrlEncode((string)json_encode($payload, JSON_UNESCAPED_SLASHES));
    $sig = hash_hmac('sha256', 'unlock.v1.' . $encoded, $secret, true);
    return 'v1.' . $encoded . '.' . TokenService::b64UrlEncode($sig);
};
$secret = 'test-gate-secret-0123456789abcdef';
$hashForK = password_hash('alpha-secret-1', PASSWORD_BCRYPT, ['cost' => 4]);
$kid = substr(hash('sha256', 'unlock.key.' . $hashForK), 0, 16);
$now = time();
$expiredTicket = $sign(['v' => 1, 'sub' => 'a', 'k' => $kid, 'iat' => $now - 600, 'exp' => $now - 1], $secret);
eq('TICKET_EXPIRED', (string)($g->verify($expiredTicket)['error'] ?? ''), '过期票据 -> TICKET_EXPIRED');
$futureTicket = $sign(['v' => 1, 'sub' => 'a', 'k' => $kid, 'iat' => $now + 3600, 'exp' => $now + 7200], $secret);
eq('BAD_TICKET', (string)($g->verify($futureTicket)['error'] ?? ''), '签发时间在未来 -> BAD_TICKET');
$noKid = $sign(['v' => 1, 'sub' => 'a', 'iat' => $now, 'exp' => $now + 600], $secret);
eq('TICKET_REVOKED', (string)($g->verify($noKid)['error'] ?? ''), '缺 k 字段的票据（旧格式）-> 不认');

echo "=== 只认 password_verify 能处理的哈希 ===\n";
// PHP 8 起 password_get_info()['algo'] 是字符串，(int)'argon2id' === 0。
// 以前的判据会把 argon2 当成"不是哈希"丢掉，enabled() 变 false，门静默失守。
$argon = $gate(['a' => password_hash('argon2-secret-1', PASSWORD_ARGON2ID)]);
ok($argon->enabled(), 'argon2id 哈希算已配置（不能因为 info.algo 是字符串就被丢掉）');
eq('a', $argon->checkPassword('argon2-secret-1'), 'argon2id 口令能验过');
$b2 = '$2b$04$' . substr((string)password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]), 7);
$bGate = $gate(['a' => $b2]);
ok($bGate->enabled(), '$2b$ 前缀（非 PHP 工具生成）算已配置');

$none = $gate([]);
$r = $none->attempt('anything', '10.0.0.1');
eq('NOT_CONFIGURED', (string)($r['error'] ?? ''), '没配口令时 attempt 报 NOT_CONFIGURED（不当作通过）');

echo "=== 配置文件加载 ===\n";
$cfgDir = $tmp . '/site';
mkdir($cfgDir . '/certs', 0777, true);
file_put_contents($cfgDir . '/agent-config.local.php', "<?php return ['access_passwords' => ['cfg' => '{$hashA}']];");
$loaded = AccessGate::loadPasswords($cfgDir);
eq(['cfg'], array_keys($loaded), '从配置文件读到 access_passwords');

putenv('LIUYAO_ACCESS_PASSWORDS=' . json_encode(['envlabel' => $hashB]));
$fromEnv = AccessGate::loadPasswords($cfgDir);
eq(['envlabel'], array_keys($fromEnv), '环境变量优先于配置文件');
putenv('LIUYAO_ACCESS_PASSWORDS');

// 清理
foreach ((array)glob($tmp . '/*') as $path) {
    if (is_string($path) && is_file($path)) {
        @unlink($path);
    }
}
@unlink($tmp . '/site/agent-config.local.php');
@rmdir($tmp . '/site/certs');
@rmdir($tmp . '/site');
@rmdir($tmp);

echo "========================================\n";
echo "  通过: {$pass}\n";
if ($fail > 0) {
    echo "  失败: {$fail}\n";
    exit(1);
}
echo "  所有断言通过。\n";
exit(0);
