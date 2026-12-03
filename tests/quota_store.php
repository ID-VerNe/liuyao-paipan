<?php

declare(strict_types=1);

/**
 * 配额存储后端测试（issue #70：配额从"一个键一个 JSON"迁到 SQLite 单库）。
 *
 * 为什么单独测这一层：Quota 的对外行为已经被 security_core / security_budget 覆盖，
 * 但"换了存储介质之后语义没变"这件事，只有把两个后端放在同一组断言下逐条比对才看得出来。
 * 重点不是 SQL 能不能跑通，而是：
 *   1. 失败一律是 null（fail-closed），绝不能被当成"还没计过数"从零开始；
 *   2. 预算要用的两键（IP + 全局）要么一起写、要么一起不写；
 *   3. 并发自增不丢数（SQLite 靠事务 + busy_timeout，而不是进程锁）；
 *   4. 后端选择可预期：选了 file 就不该冒出 sqlite 文件，反之亦然。
 *
 * 用法：php tests/quota_store.php
 */

require_once __DIR__ . '/../autoloader.php';

use LiuYao\Security\JsonQuotaStore;
use LiuYao\Security\Quota;
use LiuYao\Security\QuotaStore;
use LiuYao\Security\SqliteQuotaStore;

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

/** 建一个用完就删的临时目录 */
function tmpDir(string $tag): string
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liuyao-quota-' . $tag . '-' . bin2hex(random_bytes(5));
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    return $dir;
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

function makeStore(string $backend, string $dir): QuotaStore
{
    // 直接实例化而不是走工厂：这一层的语义要单独固定下来，
    // 工厂的"选谁"另有断言（见最后一节）
    return $backend === 'sqlite'
        ? new SqliteQuotaStore($dir . DIRECTORY_SEPARATOR . 'quota.sqlite')
        : new JsonQuotaStore($dir);
}

$backends = ['file', 'sqlite'];
$cleanup = [];

// ---------------------------------------------------------------- 1. update 语义
echo "[1. update() 两个后端语义一致]\n";
foreach ($backends as $backend) {
    $dir = tmpDir('update-' . $backend);
    $cleanup[] = $dir;
    $store = makeStore($backend, $dir);

    eq([], $store->read('counter'), "[{$backend}] 没计过数时 read 返回 []");
    eq(1, $store->update('counter', static fn(array $d): array => ['n' => (int)($d['n'] ?? 0) + 1], true)['n'] ?? -1, "[{$backend}] 首次 update 从空数组开始，得到 1");
    eq(1, $store->read('counter')['n'] ?? -1, "[{$backend}] 写完立刻读回，值一致");
    eq(2, $store->update('counter', static fn(array $d): array => ['n' => (int)($d['n'] ?? 0) + 1], true)['n'] ?? -1, "[{$backend}] 第二次 update 累加得 2");

    // 损坏的载荷：failOnCorrupt=true 必须返回 null，且不能把坏数据洗成 []
    if ($backend === 'sqlite') {
        $pdo = new PDO('sqlite:' . $dir . DIRECTORY_SEPARATOR . 'quota.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->prepare('INSERT OR REPLACE INTO kv (k, v, updated) VALUES (?, ?, ?)')->execute(['broken', '{not json', time()]);
        $pdo = null;
    } else {
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'broken.json', '{not json');
    }
    eq(null, $store->read('broken'), "[{$backend}] 损坏载荷 read 返回 null");
    eq(null, $store->update('broken', static fn(array $d): array => ['n' => 1], true), "[{$backend}] failOnCorrupt=true 时损坏载荷 update 返回 null");
    eq(null, $store->read('broken'), "[{$backend}] 失败的 update 没有把坏数据洗掉");
}

// ---------------------------------------------------------------- 2. updateMany
echo "[2. updateMany() 两键一致/失败不留半份]\n";
foreach ($backends as $backend) {
    $dir = tmpDir('many-' . $backend);
    $cleanup[] = $dir;
    $store = makeStore($backend, $dir);

    $result = $store->updateMany(['ip-a', 'global'], static function (array $all): array {
        foreach ($all as $key => $data) {
            $all[$key]['n'] = (int)($data['n'] ?? 0) + 1;
        }
        return $all;
    }, true);
    eq(['ip-a' => ['n' => 1], 'global' => ['n' => 1]], $result, "[{$backend}] 两键同时加一");
    eq(1, $store->read('ip-a')['n'] ?? -1, "[{$backend}] 第一键已落盘");
    eq(1, $store->read('global')['n'] ?? -1, "[{$backend}] 第二键已落盘");

    // mutator 抛异常：不许出现"只写了一个键"
    $threw = false;
    try {
        $store->updateMany(['ip-a', 'global'], static function (array $all): array {
            $all['ip-a']['n'] = 99;
            throw new RuntimeException('mutator 中途失败');
        }, true);
    } catch (RuntimeException $e) {
        $threw = true;
    }
    ok(!$threw, "[{$backend}] mutator 抛异常被存储层吞掉并回 null（不向调用方抛）");
    eq(1, $store->read('ip-a')['n'] ?? -1, "[{$backend}] 抛异常后第一键没被写入");
    eq(1, $store->read('global')['n'] ?? -1, "[{$backend}] 抛异常后第二键没被写入");

    // 返回键集合不一致：属于调用方写错，必须整体放弃
    eq(null, $store->updateMany(['ip-a', 'global'], static fn(array $all): array => ['ip-a' => ['n' => 7]], true), "[{$backend}] 返回少了一个键 → null");
    eq(1, $store->read('ip-a')['n'] ?? -1, "[{$backend}] 键集合不一致时第一键没被写入");
}

// ---------------------------------------------------------------- 3. 并发原子性
echo "[3. 并发自增不丢数（sqlite）]\n";
$raceDir = tmpDir('race');
$cleanup[] = $raceDir;
$workers = 8;
$iterations = 25;
$procs = [];
for ($i = 0; $i < $workers; $i++) {
    $cmd = [PHP_BINARY, __DIR__ . '/fixtures/quota_counter_worker.php', $raceDir, 'race-key', (string)$iterations, 'sqlite'];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('proc_open 失败');
    }
    $procs[] = [$proc, $pipes];
}
$okTotal = 0;
$errTotal = 0;
foreach ($procs as [$proc, $pipes]) {
    $out = trim((string)stream_get_contents($pipes[1]));
    $err = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    $decoded = json_decode($out, true);
    if ($exit !== 0 || $err !== '' || !is_array($decoded)) {
        echo '     worker 异常：exit=' . $exit . ' stderr=' . substr($err, 0, 160) . ' out=' . substr($out, 0, 160) . "\n";
        $errTotal++;
        continue;
    }
    $okTotal += (int)($decoded['ok'] ?? 0);
    $errTotal += (int)($decoded['err'] ?? 0);
}
eq($workers * $iterations, $okTotal, '每个 worker 的每次自增都成功（没有被当成 null 丢掉）');
eq(0, $errTotal, '没有任何一次 update 返回 null（SQLITE_BUSY 没有泄漏出去）');
$final = (new SqliteQuotaStore($raceDir . DIRECTORY_SEPARATOR . 'quota.sqlite'))->read('race-key');
eq($workers * $iterations, (int)($final['n'] ?? -1), '最终值精确等于 8 × 25，没有丢更新');

// ---------------------------------------------------------------- 4. 后端选择
echo "[4. 后端选择与落盘文件]\n";
$fileDir = tmpDir('choose-file');
$cleanup[] = $fileDir;
putenv('LIUYAO_QUOTA_BACKEND=file');
$fileQuota = new Quota($fileDir, ['req_hour_ip' => 5]);
eq('file', $fileQuota->store()->backend(), 'LIUYAO_QUOTA_BACKEND=file 时后端是 file');
$fileQuota->consumeRequestIp('1.2.3.4');
ok(!is_file($fileDir . DIRECTORY_SEPARATOR . 'quota.sqlite'), 'file 后端不生成 quota.sqlite');
ok(count((array)glob($fileDir . DIRECTORY_SEPARATOR . 'ip-*.json')) === 1, 'file 后端仍然写 ip-<hash>.json');

$sqliteDir = tmpDir('choose-sqlite');
$cleanup[] = $sqliteDir;
putenv('LIUYAO_QUOTA_BACKEND=sqlite');
$sqliteQuota = new Quota($sqliteDir, ['req_hour_ip' => 5]);
eq('sqlite', $sqliteQuota->store()->backend(), 'LIUYAO_QUOTA_BACKEND=sqlite 时后端是 sqlite');
$sqliteQuota->consumeRequestIp('1.2.3.4');
ok(is_file($sqliteDir . DIRECTORY_SEPARATOR . 'quota.sqlite'), 'sqlite 后端生成了 quota.sqlite');
ok((array)glob($sqliteDir . DIRECTORY_SEPARATOR . '*.json') === [], 'sqlite 后端不生成任何 *.json');
eq(3, $sqliteQuota->consumeRequestIp('1.2.3.4')['remaining'] ?? -1, 'sqlite 后端的计数确实生效（上限 5，第 2 次后剩 3）');
putenv('LIUYAO_QUOTA_BACKEND');

// 显式 sqlite 打不开就必须抛错，不能静默降级成文件（否则运维以为在用库）
$blockedDir = tmpDir('blocked');
$cleanup[] = $blockedDir;
// 用一个"目录"占住 quota.sqlite 这个路径，任何实现都无法把它当库打开
mkdir($blockedDir . DIRECTORY_SEPARATOR . 'quota.sqlite', 0700, true);
putenv('LIUYAO_QUOTA_BACKEND=sqlite');
$threw = false;
try {
    new Quota($blockedDir);
} catch (RuntimeException $e) {
    $threw = true;
}
ok($threw, '显式 sqlite 打不开库时抛 RuntimeException（不静默降级）');
putenv('LIUYAO_QUOTA_BACKEND');

// ---------------------------------------------------------------- 汇总
echo "========================================\n";
echo "  通过: {$pass}\n";
echo "  失败: {$fail}\n";
echo "  总测试: " . ($pass + $fail) . "\n";
echo "========================================\n";

foreach ($cleanup as $dir) {
    removeTree($dir);
}

if ($fail > 0) {
    echo "存在失败用例。\n";
    exit(1);
}
echo "所有测试通过。\n";
exit(0);
