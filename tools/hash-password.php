<?php

/**
 * 生成访问口令哈希（#71）。
 *
 * 用法：
 *   php tools/hash-password.php <口令> [标签]
 *
 * 输出直接贴进 `agent-config.local.php` 的 `access_passwords`：
 *
 *   'access_passwords' => [
 *       'me'     => '$2y$12$...',
 *       'laptop' => '$2y$12$...',
 *   ],
 *
 * 为什么要工具而不是手算：口令必须走 `password_hash`（bcrypt），顺便在这里卡长度——
 * 线上 `X-Forwarded-For` 可伪造（#62），按 IP 的失败锁定挡不住换 IP 的爆破，
 * 所以口令本身的强度就是最后一道门。少于 12 位直接拒绝生成。
 *
 * 换口令 = 换哈希。旧票据会因为标签消失而立刻失效（见 AccessGate::verify）。
 */

declare(strict_types=1);

$minLength = 12;

if ($argc < 2) {
    fwrite(STDERR, "用法：php tools/hash-password.php <口令> [标签]\n");
    exit(2);
}

$password = (string)$argv[1];
$label = $argc >= 3 ? trim((string)$argv[2]) : 'default';

if (strlen($password) < $minLength) {
    fwrite(STDERR, "口令至少 {$minLength} 位（当前 " . strlen($password) . " 位）。\n");
    exit(2);
}
// bcrypt 只看前 72 字节：更长的口令后半段会被静默忽略，用户以为更安全其实没变。
// 与其悄悄截断，不如直接拒绝，让他把多出来的长度换成随机性。
if (strlen($password) > 72) {
    fwrite(STDERR, "bcrypt 最多认 72 字节，当前 " . strlen($password) . " 字节；请缩短或改用更少的字符集。\n");
    exit(2);
}
if ($label === '' || !preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $label)) {
    fwrite(STDERR, "标签只能用字母/数字/._-，最长 32 字符。\n");
    exit(2);
}

// bcrypt 默认 cost=10；这里用 12：登录是低频操作，多花的 200ms 换更好的暴力破解成本。
$hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
if (!is_string($hash) || $hash === '') {
    fwrite(STDERR, "生成失败。\n");
    exit(1);
}

// 自检：确认这个哈希真的能验回来，别把打错字的哈希写进配置。
if (!password_verify($password, $hash)) {
    fwrite(STDERR, "自检失败：哈希无法验回原口令。\n");
    exit(1);
}

echo "把下面一行加进 agent-config.local.php 的 access_passwords：\n\n";
echo "    '{$label}' => '{$hash}',\n\n";
echo "提示：配置文件在 Web 根之外才安全；换口令后旧票据立刻失效。\n";
