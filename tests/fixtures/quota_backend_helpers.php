<?php

/**
 * 配额测试的后端无关助手。
 *
 * 配额计数有 SQLite 与 JSON 文件两个后端。测试里有几处断言需要**绕过公开 API**
 * 直接构造"上一个时间窗口留下的旧计数 / 损坏的载荷"，还有几处要直接看"这个键到底
 * 有没有落盘"。只对 `*.json` 做这些事，会让 sqlite 后端下的同等断言变成"永远通过"
 * 或"永远失败"——两种都不算测到了东西。所以统一走这里，两个后端跑同一套断言。
 *
 * 注意：这里的 SQL 与 SqliteQuotaStore::TABLE_SQL 是同一张表，改表结构要一起改。
 */

use LiuYao\Security\Quota;

function quota_backend(Quota $quota): string
{
    return $quota->store()->backend();
}

/** 直接写一份原始 payload（可以是非法 JSON，用来构造"损坏"状态） */
function quota_write_raw(Quota $quota, string $dir, string $name, string $raw): void
{
    if (quota_backend($quota) === 'sqlite') {
        $stmt = quota_pdo($dir)->prepare(
            'INSERT INTO kv (k, v, updated) VALUES (?, ?, ?)
             ON CONFLICT(k) DO UPDATE SET v = excluded.v, updated = excluded.updated'
        );
        $stmt->execute([$name, $raw, time()]);
        return;
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    file_put_contents($dir . DIRECTORY_SEPARATOR . $name . '.json', $raw);
}

/** @param array<string,mixed> $payload */
function quota_write_payload(Quota $quota, string $dir, string $name, array $payload): void
{
    quota_write_raw($quota, $dir, $name, (string)json_encode($payload));
}

/** @return array<string,mixed>|null 键不存在返回 null */
function quota_read_payload(Quota $quota, string $dir, string $name): ?array
{
    if (quota_backend($quota) === 'sqlite') {
        $stmt = quota_pdo($dir)->prepare('SELECT v FROM kv WHERE k = ?');
        $stmt->execute([$name]);
        $raw = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($raw === false) {
            return null;
        }
        $data = json_decode((string)$raw, true);
        return is_array($data) ? $data : null;
    }
    $file = $dir . DIRECTORY_SEPARATOR . $name . '.json';
    if (!is_file($file)) {
        return null;
    }
    $data = json_decode((string)file_get_contents($file), true);
    return is_array($data) ? $data : null;
}

function quota_key_exists(Quota $quota, string $dir, string $name): bool
{
    if (quota_backend($quota) === 'sqlite') {
        $stmt = quota_pdo($dir)->prepare('SELECT 1 FROM kv WHERE k = ?');
        $stmt->execute([$name]);
        $exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $exists;
    }
    return is_file($dir . DIRECTORY_SEPARATOR . $name . '.json');
}

function quota_pdo(string $dir): PDO
{
    $pdo = new PDO('sqlite:' . $dir . DIRECTORY_SEPARATOR . 'quota.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 3,
    ]);
    $pdo->exec('PRAGMA busy_timeout=3000');
    $pdo->exec('CREATE TABLE IF NOT EXISTS kv (k TEXT PRIMARY KEY, v TEXT NOT NULL, updated INTEGER NOT NULL)');
    return $pdo;
}
