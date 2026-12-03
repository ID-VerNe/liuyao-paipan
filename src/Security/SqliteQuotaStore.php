<?php

namespace LiuYao\Security;

use PDO;
use PDOException;

/**
 * SQLite 后端的配额存储：所有计数键放在同一个库的 kv 表里（$dir/quota.sqlite）。
 *
 * 为什么是"一个库 + kv 表"而不是每个维度一张表：载荷结构（`day`/`tokens`、
 * `hour_start`/`hour_count`、`holders[]`）各不相同，而它们全都是**整体读写**的
 * 小对象，没有按列查询/聚合的需求。先把最小可用做对——库替掉文件锁，业务字段不动，
 * 将来真要按列统计再引版本化迁移。
 *
 * 一致性靠事务而不是锁文件：`BEGIN IMMEDIATE` 先把写锁拿下，两键的"判超 + 累加"
 * 因此天然在同一个临界区里；失败一律回 null，让调用方 fail-closed。
 */
final class SqliteQuotaStore implements QuotaStore
{
    /** 表结构必须与 tests/quota_store.php 里手写 PDO 的那份保持一致，改了要一起改 */
    private const TABLE_SQL = 'CREATE TABLE IF NOT EXISTS kv (
        k TEXT PRIMARY KEY,
        v TEXT NOT NULL,
        updated INTEGER NOT NULL
    )';

    /** BEGIN IMMEDIATE 撞上 BUSY / READONLY 时的总尝试次数（1 次 + 5 次重试） */
    private const ATTEMPTS = 6;

    private string $path;
    private ?PDO $pdo = null;

    public function __construct(string $path)
    {
        $this->path = $path;
        // 构造期就把库打开并建表：坏库、无权限要在"起站"时暴露，
        // 而不是等第一次计数才在请求路径上炸。
        try {
            $this->connect();
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                '配额库打开失败（' . $this->path . '）：' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    public function backend(): string
    {
        return 'sqlite';
    }

    public function read(string $name): ?array
    {
        try {
            $stmt = $this->connect()->prepare('SELECT v FROM kv WHERE k = ?');
            $stmt->execute([$name]);
            $raw = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            // 读失败按"损坏"处理：调用方会 fail-closed，比放行安全
            error_log('liuyao: 配额库读取失败（' . $name . '）：' . $e->getMessage());
            return null;
        }
        if ($raw === false) {
            return [];
        }
        $data = json_decode((string)$raw, true);
        return is_array($data) ? $data : null;
    }

    public function update(string $name, callable $mutator, bool $failOnCorrupt = false): ?array
    {
        // 单键接口对调用方暴露的是"载荷"，批量接口暴露的是"键 → 载荷"，这里做一次适配
        $result = $this->run(
            [$name],
            static fn(array $all): array => [$name => $mutator($all[$name] ?? [])],
            $failOnCorrupt
        );
        return $result === null ? null : ($result[$name] ?? null);
    }

    public function updateMany(array $names, callable $mutator, bool $failOnCorrupt = false): ?array
    {
        return $this->run($names, $mutator, $failOnCorrupt);
    }

    /**
     * @param string[] $names
     * @return array<string,array<string,mixed>>|null
     */
    private function run(array $names, callable $mutator, bool $failOnCorrupt): ?array
    {
        $names = array_values(array_unique($names));
        if ($names === []) {
            return null;
        }

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $pdo = null;
            $inTx = false;
            try {
                $pdo = $this->connect();
                $pdo->exec('BEGIN IMMEDIATE');
                $inTx = true;

                $current = $this->fetchMany($pdo, $names, $failOnCorrupt);
                if ($current === null) {
                    $this->rollback($pdo, $inTx);
                    return null;
                }

                $next = $mutator($current);
                if (!is_array($next) || !self::sameKeySet($names, array_keys($next))) {
                    // 键集合不一致意味着调用方写错了；此时写进去会悄悄丢键，必须回滚
                    error_log('liuyao: 配额批量更新返回的键集合不一致，已回滚');
                    $this->rollback($pdo, $inTx);
                    return null;
                }
                foreach ($names as $name) {
                    if (!is_array($next[$name])) {
                        error_log('liuyao: 配额批量更新的载荷不是数组（' . $name . '），已回滚');
                        $this->rollback($pdo, $inTx);
                        return null;
                    }
                }

                $stmt = $pdo->prepare(
                    'INSERT INTO kv (k, v, updated) VALUES (?, ?, ?)
                     ON CONFLICT(k) DO UPDATE SET v = excluded.v, updated = excluded.updated'
                );
                $now = time();
                foreach ($names as $name) {
                    $encoded = json_encode($next[$name], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if (!is_string($encoded)) {
                        error_log('liuyao: 配额载荷无法序列化（' . $name . '）');
                        $this->rollback($pdo, $inTx);
                        return null;
                    }
                    $stmt->execute([$name, $encoded, $now]);
                }
                $pdo->exec('COMMIT');
                return $next;
            } catch (\Throwable $e) {
                $this->rollback($pdo, $inTx);
                // 丢掉这条连接再重试：失败后它可能还握着写锁（ROLLBACK 自己也可能失败），
                // 复用它只会把同一个错误重演一遍；显式置空还能避免进程退出时
                // PDO 析构在"未结束的事务"上再抛一次（表现为莫名其妙的 exit=255）。
                $this->pdo = null;
                // 只有"锁竞争"值得重试：其它异常重试也不会变好，还会把 3s 的 busy_timeout 乘上去
                if (self::isBusy($e) && $attempt < self::ATTEMPTS - 1) {
                    usleep(5000 * (2 ** $attempt)); // 5/10/20/40/80ms
                    continue;
                }
                error_log('liuyao: 配额库写入失败：' . $e->getMessage());
                return null;
            }
        }

        // 重试耗尽仍是 BUSY：fail-closed（拿不到锁≠放行）
        error_log('liuyao: 配额库持续锁竞争，本次计数放弃');
        return null;
    }

    /**
     * 事务内一次读回所有键；损坏的载荷按 $failOnCorrupt 处理。
     *
     * @param string[] $names
     * @return array<string,array<string,mixed>>|null
     */
    private function fetchMany(PDO $pdo, array $names, bool $failOnCorrupt): ?array
    {
        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $stmt = $pdo->prepare('SELECT k, v FROM kv WHERE k IN (' . $placeholders . ')');
        $stmt->execute($names);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $found = [];
        foreach ($rows as $row) {
            $found[(string)$row['k']] = (string)$row['v'];
        }

        $current = [];
        foreach ($names as $name) {
            if (!array_key_exists($name, $found)) {
                $current[$name] = [];
                continue;
            }
            $decoded = json_decode($found[$name], true);
            if (!is_array($decoded)) {
                if ($failOnCorrupt) {
                    error_log('liuyao: 配额载荷损坏，按失败处理（' . $name . '）');
                    return null;
                }
                $decoded = [];
            }
            $current[$name] = $decoded;
        }
        return $current;
    }

    /** @param string[] $expected @param string[] $actual */
    private static function sameKeySet(array $expected, array $actual): bool
    {
        sort($expected);
        sort($actual);
        return $expected === $actual;
    }

    private static function isBusy(\Throwable $e): bool
    {
        if (!$e instanceof PDOException) {
            return false;
        }
        $driverCode = (int)($e->errorInfo[1] ?? 0);
        if ($driverCode === 5 || $driverCode === 6) { // SQLITE_BUSY / SQLITE_LOCKED
            return true;
        }
        // SQLITE_READONLY(8)：多进程同时开/关同一个库时，回滚日志的建立与拆除会
        // 撞出"attempt to write a readonly database"。实测 20 进程压测里约 1/20，
        // 重试一次基本必成——所以它属于"等一下就好"，不是配置错误。
        if ($driverCode === 8) {
            return true;
        }
        $message = $e->getMessage();
        return stripos($message, 'database is locked') !== false
            || stripos($message, 'database table is locked') !== false
            || stripos($message, 'database is busy') !== false
            || stripos($message, 'attempt to write a readonly database') !== false;
    }

    private function rollback(?PDO $pdo, bool &$inTx): void
    {
        if (!$pdo instanceof PDO || !$inTx) {
            return;
        }
        $inTx = false;
        try {
            $pdo->exec('ROLLBACK');
        } catch (\Throwable $ignored) {
            // 回滚失败没有补救手段，事务本来就已经断了（连接关闭时 SQLite 会丢弃未提交写入）。
            // 顺手把缓存连接丢掉：留着它下次还会在同一条坏事务上重试。
            $this->pdo = null;
        }
    }

    private function connect(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        Storage::ensureDir(dirname($this->path));

        $pdo = new PDO('sqlite:' . $this->path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // 与 busy_timeout 双保险：PDO 自带的连接超时
            PDO::ATTR_TIMEOUT => 3,
        ]);
        // 连接级 pragma：不落盘，可以每个连接都设。
        // busy_timeout 让并发写去排队等锁，而不是立刻回 SQLITE_BUSY（等于 fail-closed）。
        $pdo->exec('PRAGMA busy_timeout=3000');
        $this->initialize($pdo);

        $this->pdo = $pdo;
        return $pdo;
    }

    /**
     * 日志模式与建表。
     *
     * **为什么不用 WAL**（与设计稿的唯一偏差，实测数据在下面）：这张表是"每个请求
     * 开一次连接、写一行、关掉"的用法。WAL 模式下每个连接都要开 `-wal`/`-shm`，
     * 而最后一个连接关闭时 SQLite 会把它们删掉；20 个短命进程反复开/关同一库时，
     * 会在 `BEGIN IMMEDIATE` 上撞出 SQLITE_READONLY（"attempt to write a readonly
     * database"）。本机实测（Windows，20 进程 × 25 轮 = 500 次写入）：
     *   - WAL：32~37 次失败（约 6~7%），换成"重连 + 5…80ms 退避重试"仍剩 25 次；
     *   - 回滚日志（journal_mode=DELETE，SQLite 默认）：0 次失败。
     * 换句话说，WAL 会把 #55 那个"偶发 503"重新引回来——正是这次迁移要消除的东西。
     * 这里的写事务都是单行、亚毫秒级，WAL 的"读不挡写"优势用不上，所以选默认日志模式。
     *
     * synchronous 也保持默认 FULL：回滚日志下 NORMAL 在断电时有机会写坏库，
     * 而库一坏，所有计数都读不出来 → 全站按已超预算 fail-closed，代价远大于一次 fsync。
     *
     * 建表用独立锁文件串行化：CREATE TABLE 是写操作，20 个 worker 同时建表会把
     * busy_timeout 白白磨掉（虽然最终也能成，但请求延迟会抖）。
     */
    private function initialize(PDO $pdo): void
    {
        if ($this->tableExists($pdo)) {
            return;
        }

        $lock = @fopen($this->path . '.init.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            // 拿到锁后再看一次：并发时可能已经被别的进程建好了
            if (!$this->tableExists($pdo)) {
                // 显式写成 DELETE：老库如果曾被切成 WAL，这里顺手换回默认模式，
                // 免得同一个目录里既有 WAL 残留又有回滚日志，行为说不清。
                // 试过 PERSIST / TRUNCATE——它们让 -journal 常驻，同进程里第二条连接
                // （测试助手、运维脚本）再来写就报 "disk I/O error"（code 10），
                // 比 DELETE 的偶发 READONLY 更糟，所以保持默认。
                $pdo->query('PRAGMA journal_mode=DELETE')->closeCursor();
                $pdo->exec(self::TABLE_SQL);
            }
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function tableExists(PDO $pdo): bool
    {
        $stmt = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'kv'");
        $exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $exists;
    }
}
