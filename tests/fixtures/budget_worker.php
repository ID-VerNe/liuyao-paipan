<?php

/**
 * 预算并发测试用 worker：一个进程只做一次预留，打印 OK / ERR:<code>。
 *
 * 用法：php tests/fixtures/budget_worker.php <secDir> <ip> <ipLimit> <globalLimit> <estimate>
 * 只在 tests/security_budget.php 里被 proc_open 拉起来，不参与生产逻辑。
 */

require_once __DIR__ . '/../../autoloader.php';

use LiuYao\Security\Quota;

$dir = (string)($argv[1] ?? '');
$ip = (string)($argv[2] ?? '127.0.0.1');
$ipLimit = (int)($argv[3] ?? 0);
$globalLimit = (int)($argv[4] ?? 0);
$estimate = (int)($argv[5] ?? 0);

if ($dir === '') {
    fwrite(STDERR, "usage: budget_worker.php <secDir> <ip> <ipLimit> <globalLimit> <estimate>\n");
    exit(2);
}

$quota = new Quota($dir, ['tokens_ip_day' => $ipLimit, 'tokens_global_day' => $globalLimit]);
$result = $quota->reserveBudget($ip, $estimate);

if (($result['ok'] ?? false) === true) {
    echo 'OK';
    exit(0);
}
echo 'ERR:' . (string)($result['error'] ?? 'UNKNOWN');
exit(0);
