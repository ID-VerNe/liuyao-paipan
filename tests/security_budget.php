<?php

/**
 * 预算“预留 → 结算”的单元 + 并发测试（issue #3 后续清理 · 主题 2）
 *
 * 1. 并发：预算是 N，同时开 2N 个进程各预留全额，必须正好 N 个成功（不多不少）；
 * 2. 结算：预留后全额退回要归零；实际用量高于预留要补记；
 * 3. 失败路径：计数文件损坏必须拒绝，不能当“空数据放行”。
 */

require_once __DIR__ . '/../autoloader.php';
// 配额有两个后端：直接写 .json 只能覆盖 file 后端，这里统一用后端无关助手
require_once __DIR__ . '/fixtures/quota_backend_helpers.php';

use LiuYao\Security\Quota;
use LiuYao\Security\Storage;

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liuyao-budget-' . bin2hex(random_bytes(6));
@mkdir($root, 0700, true);

$pass = 0;
$fail = 0;

function ok(bool $cond, string $label, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
        return;
    }
    $fail++;
    echo "  [FAIL] {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n";
}

function eq($expected, $actual, string $label): void
{
    ok($expected == $actual, $label, '期望 ' . var_export($expected, true) . '，实际 ' . var_export($actual, true));
}

/** 并发跑 N 个 worker，返回 ['OK'=>x, 'ERR:CODE'=>y] */
function runWorkers(string $worker, int $count, array $args): array
{
    $procs = [];
    $cmd = array_merge([PHP_BINARY, $worker], $args);
    for ($i = 0; $i < $count; $i++) {
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('proc_open 失败');
        }
        $procs[] = [$proc, $pipes];
    }
    $tally = [];
    foreach ($procs as [$proc, $pipes]) {
        $out = trim((string)stream_get_contents($pipes[1]));
        $err = trim((string)stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        // worker 成功/被拒都返回 0；非零退出码或 stderr 有内容都属于"结果不明确"，
        // 必须单独现身，不能被算进 OK 或预算拒绝里。
        if ($exit !== 0 || $err !== '') {
            $out = 'ERR:WORKER_DIAG(exit=' . $exit . ',stderr=' . substr($err, 0, 160) . ')';
        }
        $tally[$out] = ($tally[$out] ?? 0) + 1;
    }
    return $tally;
}

// ---------------------------------------------------------------- 并发：2N 抢 N
echo "[并发预留：2N 抢 N]\n";
$raceDir = $root . '/race';
$raceLimit = 1000;   // token 预算：10 × 100 刚好用满，第 11 个必须被拒
$raceCount = 20;
$estimate = 100;
$tally = runWorkers(
    __DIR__ . '/fixtures/budget_worker.php',
    $raceCount,
    [$raceDir, '10.0.0.1', (string)$raceLimit, '0', (string)$estimate]
);
$okCount = (int)($tally['OK'] ?? 0);
$rejected = (int)($tally['ERR:IP_BUDGET_EXCEEDED'] ?? 0);
// 守恒式断言：20 个 worker 每个都必须有明确结果。原来只断言"被拒 10 个"，
// 于是某个 worker 拿到 STORAGE_UNAVAILABLE（锁竞争失败）时，成功数仍是 10、
// 只有被拒数变成 9 —— 失败信息里看不到那个消失的 worker 到底怎么了。
ok($okCount + $rejected === $raceCount,
    '20 个 worker 都有明确结果（实际分布：' . json_encode($tally, JSON_UNESCAPED_SLASHES) . '）');
eq(10, $okCount, '正好 10 个预留成功（不多不少）');
eq(10, $rejected, '其余 10 个被预算拒绝');
$raceQuota = new Quota($raceDir, ['tokens_ip_day' => $raceLimit, 'tokens_global_day' => 0]);
eq($raceLimit, $raceQuota->tokensTodayIp('10.0.0.1'), '计数正好等于 N × 预留额（没有超发）');

// 全局维度同样不能超发
echo "[并发预留：全局维度]\n";
$globalDir = $root . '/race-global';
$tally = runWorkers(
    __DIR__ . '/fixtures/budget_worker.php',
    8,
    [$globalDir, '10.0.0.' . random_int(2, 99), '0', '200', '100']
);
// 8 个进程 IP 相同，但 IP 维度不限，所以只看全局 200 / 100 = 2
$gOk = (int)($tally['OK'] ?? 0);
$gRejected = (int)($tally['ERR:BUDGET_EXHAUSTED'] ?? 0);
ok($gOk + $gRejected === 8,
    '全局维度 8 个 worker 都有明确结果（实际分布：' . json_encode($tally, JSON_UNESCAPED_SLASHES) . '）');
eq(2, $gOk, '全局预算 200、单次 100 → 只有 2 个成功');
eq(6, $gRejected, '其余 6 个被全局预算拒绝（错误码 BUDGET_EXHAUSTED）');

// ---------------------------------------------------------------- 结算
echo "[结算：失败全额退回]\n";
$settleDir = $root . '/settle';
$q = new Quota($settleDir, ['tokens_ip_day' => 1000, 'tokens_global_day' => 1000]);
$r = $q->reserveBudget('9.9.9.9', 500);
ok(($r['ok'] ?? false) === true, '预留 500 成功');
eq(500, $q->tokensTodayIp('9.9.9.9'), '预留后立刻计入');
$q->settleReservation($r['reservation'] ?? [], 0);
eq(0, $q->tokensTodayIp('9.9.9.9'), '上游失败、结算 0 → 全额退回');
$r2 = $q->reserveBudget('9.9.9.9', 1000);
ok(($r2['ok'] ?? false) === true, '退回后能再次用满预算');

echo "[结算：实际高于预留]\n";
$settle2 = $root . '/settle2';
$q2 = new Quota($settle2, ['tokens_ip_day' => 5000, 'tokens_global_day' => 0]);
$r3 = $q2->reserveBudget('8.8.8.8', 100);
$q2->settleReservation($r3['reservation'] ?? [], 300);
eq(300, $q2->tokensTodayIp('8.8.8.8'), '实际 300、预留 100 → 计数补到 300');

echo "[结算：实际低于预留]\n";
$q3 = new Quota($root . '/settle3', ['tokens_ip_day' => 5000, 'tokens_global_day' => 0]);
$r4 = $q3->reserveBudget('7.7.7.7', 900);
$q3->settleReservation($r4['reservation'] ?? [], 200);
eq(200, $q3->tokensTodayIp('7.7.7.7'), '预留 900、实际 200 → 计数退到 200');

// ---------------------------------------------------------------- 不限 / 损坏
echo "[不限与损坏文件]\n";
$freeDir = $root . '/free';
$free = new Quota($freeDir, ['tokens_ip_day' => 0, 'tokens_global_day' => 0]);
$rFree = $free->reserveBudget('6.6.6.6', 100);
ok(($rFree['ok'] ?? false) === true, '两个维度都 0（不限）→ 放行');
ok(($rFree['reservation']['active'] ?? true) === false, '不限时不落盘、不做预留');
ok(!quota_key_exists($free, $freeDir, 'ip-' . hash('sha256', '6.6.6.6')), '不限时没有写计数记录');

$broken = new Quota($root . '/broken', ['tokens_ip_day' => 1000, 'tokens_global_day' => 0]);
Storage::ensureDir($root . '/broken');
quota_write_raw($broken, $root . '/broken', 'ip-' . hash('sha256', '5.5.5.5'), 'not-json');
$rBroken = $broken->reserveBudget('5.5.5.5', 10);
ok(($rBroken['ok'] ?? true) === false, '计数文件损坏 → 拒绝（fail-closed）');
ok(in_array(($rBroken['error'] ?? ''), ['IP_BUDGET_EXCEEDED', 'STORAGE_UNAVAILABLE'], true), '错误码是预算类而非放行');

// 已在使用的 recordTokens 仍然可用（会话侧结算路径没动）
$broken->recordTokens('5.5.6.6', 7);
eq(7, (new Quota($root . '/broken', ['tokens_ip_day' => 1000]))->tokensTodayIp('5.5.6.6'), 'recordTokens 仍然可用');

// ---------------------------------------------------------------- 汇总
echo "========================================\n";
echo "  通过: {$pass}\n";
echo "  失败: {$fail}\n";
echo "  总测试: " . ($pass + $fail) . "\n";
echo "========================================\n";

// 清理
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $item) {
    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
}
@rmdir($root);

if ($fail > 0) {
    echo "存在失败用例。\n";
    exit(1);
}
echo "所有测试通过。\n";
exit(0);
