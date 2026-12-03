<?php

/**
 * 自增压测 worker：对同一个键做 N 次读改写，用于验证并发下不丢计数。
 *
 * 用法：php tests/fixtures/quota_counter_worker.php <dir> <key> <iterations> [backend]
 * 只在 tests/quota_store.php 里被 proc_open 拉起来。
 *
 * 输出一行 JSON：{"ok":成功次数,"err":失败次数,"msg":"最后一次错误"}。
 * 失败次数必须为 0 —— 后端把"拿不到锁"当 null 返回是合法的（fail-closed），
 * 但在这种短事务、低负载的压测里出现 null 就说明存储不可用，必须暴露出来。
 */

require_once __DIR__ . '/../../autoloader.php';

use LiuYao\Security\QuotaStoreFactory;

$dir = (string)($argv[1] ?? '');
$key = (string)($argv[2] ?? 'counter');
$iterations = (int)($argv[3] ?? 10);
$backend = (string)($argv[4] ?? 'sqlite');

if ($dir === '') {
    fwrite(STDERR, "usage: quota_counter_worker.php <dir> <key> <iterations> [backend]\n");
    exit(2);
}

putenv('LIUYAO_QUOTA_BACKEND=' . $backend);
$store = QuotaStoreFactory::create($dir);

$ok = 0;
$err = 0;
$message = '';
for ($i = 0; $i < $iterations; $i++) {
    $result = $store->update($key, static function (array $d): array {
        $d['n'] = (int)($d['n'] ?? 0) + 1;
        return $d;
    }, true);
    if ($result === null) {
        $err++;
        $message = 'update 返回 null';
        continue;
    }
    $ok++;
}

echo json_encode(['ok' => $ok, 'err' => $err, 'msg' => $message], JSON_UNESCAPED_UNICODE);
