<?php

namespace LiuYao\Security;

/**
 * 服务端会话存储（每会话一个 JSON 文件，放在 Web 根之外）。
 *
 * 记录：创建/过期时间、IP 哈希、UA 哈希、请求数、token 用量、
 * 本会话已授权读取的参考书 chunk 列表（供 /tools.php 的 read_reference 收口）。
 *
 * 令牌只携带 session id；真正的绑定在服务端记录里校验，客户端改不了。
 */
class SessionStore
{
    private string $dir;
    private int $ttl;
    private int $hardTtl;

    public function __construct(?string $dir = null, int $ttl = 1800, int $hardTtl = 14400)
    {
        $this->dir = $dir ?: Storage::ensureDir(Storage::dataDir() . DIRECTORY_SEPARATOR . 'sessions');
        $this->ttl = $ttl;
        $this->hardTtl = $hardTtl;
    }

    /**
     * @return array|null 新建的会话记录；id 撞号或落盘失败时返回 null
     */
    public function create(string $ip, string $ua): ?array
    {
        $this->prune();

        $id = 0;
        $found = false;
        for ($i = 0; $i < 10; $i++) {
            $id = random_int(1, 2147483647);
            if (!is_file($this->file($id))) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            return null;
        }

        $now = time();
        $record = [
            'id' => $id,
            'created_at' => $now,
            'expires_at' => $now + $this->ttl,
            'last_seen' => $now,
            'ip_hash' => self::hash($ip),
            'ua_hash' => self::hash($ua),
            'requests' => 0,
            'tokens' => 0,
            'refs' => [],
        ];
        return Storage::writeJson($this->file($id), $record) ? $record : null;
    }

    public function read(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $data = Storage::readJson($this->file($id));
        if (!$data) {
            return null;
        }
        if ((int)($data['expires_at'] ?? 0) <= time()) {
            return null;
        }
        return $data;
    }

    /**
     * 校验令牌对应的会话仍然有效，且 IP / UA 与签发时一致。
     *
     * 整个校验 + last_seen 更新在文件锁内完成，避免覆盖并发的计数写入。
     *
     * @return array{ok: bool, session?: array, error?: string}
     */
    public function touch(int $id, string $ip, string $ua): array
    {
        if ($id <= 0 || !is_file($this->file($id))) {
            return ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
        }

        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        $data = Storage::updateJson($this->file($id), function (array $d) use ($ip, $ua, &$result): array {
            if (!$d) {
                $result = ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
                return $d;
            }
            if ((int)($d['expires_at'] ?? 0) <= time()) {
                $result = ['ok' => false, 'error' => 'TOKEN_EXPIRED'];
                return $d;
            }
            if (!hash_equals((string)($d['ip_hash'] ?? ''), self::hash($ip))) {
                $result = ['ok' => false, 'error' => 'TOKEN_IP_MISMATCH'];
                return $d;
            }
            if (!hash_equals((string)($d['ua_hash'] ?? ''), self::hash($ua))) {
                $result = ['ok' => false, 'error' => 'TOKEN_UA_MISMATCH'];
                return $d;
            }
            $d['last_seen'] = time();
            $result = ['ok' => true, 'session' => $d];
            return $d;
        });

        return $data === null ? ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'] : $result;
    }

    /** 续签时延长会话有效期，但不超过创建后 hardTtl 的硬上限（超出则压回硬上限） */
    public function extend(int $id, int $ttl): ?array
    {
        if ($id <= 0 || !is_file($this->file($id))) {
            return null;
        }
        $data = Storage::updateJson($this->file($id), function (array $d) use ($ttl): array {
            if (!$d) {
                return $d;
            }
            $now = time();
            $hardCap = (int)($d['created_at'] ?? $now) + $this->hardTtl;
            $d['expires_at'] = min($now + $ttl, $hardCap);
            $d['last_seen'] = $now;
            return $d;
        });
        return $data ?: null;
    }

    /**
     * 会话内请求计数 +1；超过上限返回 QUOTA_EXCEEDED（不计数）。
     *
     * @return array{ok: bool, requests?: int, error?: string}
     */
    public function consumeRequest(int $id, int $maxRequests): array
    {
        if ($id <= 0 || !is_file($this->file($id))) {
            return ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
        }
        // maxRequests <= 0 表示该维度不限（与 Quota 的 0 = 不限 语义一致）
        if ($maxRequests <= 0) {
            return ['ok' => true, 'requests' => 0];
        }
        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        $data = Storage::updateJson($this->file($id), function (array $d) use ($maxRequests, &$result): array {
            if (!$d) {
                $result = ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
                return $d;
            }
            if ((int)($d['requests'] ?? 0) >= $maxRequests) {
                $result = ['ok' => false, 'error' => 'QUOTA_EXCEEDED'];
                return $d;
            }
            $d['requests'] = (int)($d['requests'] ?? 0) + 1;
            $result = ['ok' => true, 'requests' => $d['requests']];
            return $d;
        });
        return $data === null ? ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'] : $result;
    }

    /**
     * 会话内工具调用计数 +1；超过上限返回 QUOTA_EXCEEDED（不计数）。
     *
     * 与 requests 分开记：一次解卦会有十几次工具调用，不能共用 LLM 请求额度。
     *
     * @return array{ok: bool, tool_calls?: int, error?: string}
     */
    public function consumeToolCall(int $id, int $maxCalls): array
    {
        if ($id <= 0 || !is_file($this->file($id))) {
            return ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
        }
        // maxCalls <= 0 表示该维度不限
        if ($maxCalls <= 0) {
            return ['ok' => true, 'tool_calls' => 0];
        }
        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        $data = Storage::updateJson($this->file($id), function (array $d) use ($maxCalls, &$result): array {
            if (!$d) {
                $result = ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
                return $d;
            }
            if ((int)($d['tool_calls'] ?? 0) >= $maxCalls) {
                $result = ['ok' => false, 'error' => 'QUOTA_EXCEEDED'];
                return $d;
            }
            $d['tool_calls'] = (int)($d['tool_calls'] ?? 0) + 1;
            $result = ['ok' => true, 'tool_calls' => $d['tool_calls']];
            return $d;
        });
        return $data === null ? ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'] : $result;
    }

    /**
     * 本会话已消耗的引文字符数。
     *
     * search_references 的 snippet 与 read_reference 的正文都算在内——这两条是同一个出口，
     * 分开算等于给绕过留一条腿。
     */
    public function kbChars(int $id): int
    {
        $data = $this->read($id);
        return (int)($data['kb_chars'] ?? 0);
    }

    /**
     * 在同一把锁里判额度并累加引文字符数。
     *
     * 为什么不是"分派前读快照、分派后再累加"：两个并发请求会各自看到 used=0，
     * 各记一笔，超发量随并发度线性放大（评审用两个并发请求实测出 1.42×）。
     * 判断和自增必须在 `updateJson` 的同一临界区里，超限就**不累加**并回
     * REFERENCE_BUDGET——与 /llm.php 的 reserve → settle 同款。
     *
     * `$max <= 0` 表示不限，但仍然记账（排查用量时有用）。
     *
     * Corrupt 会话文件用 failOnCorrupt 挡掉：不能把坏文件重写成 `{}`，
     * 那等于顺手清掉 refs / tool_calls，下一次 touch 直接 401。
     *
     * @return array{ok: bool, kb_chars?: int, error?: string}
     */
    public function consumeKbChars(int $id, int $chars, int $max): array
    {
        if ($id <= 0 || !is_file($this->file($id))) {
            return ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
        }
        if ($chars <= 0) {
            return ['ok' => true, 'kb_chars' => $this->kbChars($id)];
        }
        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        $data = Storage::updateJson($this->file($id), function (array $d) use ($chars, $max, &$result): array {
            if (!$d) {
                $result = ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
                return $d;
            }
            $used = (int)($d['kb_chars'] ?? 0);
            if ($max > 0 && $used + $chars > $max) {
                $result = ['ok' => false, 'error' => 'REFERENCE_BUDGET', 'kb_chars' => $used];
                return $d;
            }
            $d['kb_chars'] = $used + $chars;
            $result = ['ok' => true, 'kb_chars' => $d['kb_chars']];
            return $d;
        }, true);
        return $data === null ? ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'] : $result;
    }

    /**
     * 会话内原文展开次数 +1；超过上限返回 REFERENCE_BUDGET（不计数）。
     *
     * 与 tool_calls 分开：240 次工具调用里可能有一大半是排盘/取数，不该拿来当展开额度；
     * 单块正文只有几百字，靠次数磨也能把书搬走，所以次数闸和字符闸都要有。
     *
     * @return array{ok: bool, kb_reads?: int, error?: string}
     */
    public function consumeKbRead(int $id, int $maxReads): array
    {
        if ($id <= 0 || !is_file($this->file($id))) {
            return ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
        }
        // maxReads <= 0 表示该维度不限
        if ($maxReads <= 0) {
            return ['ok' => true, 'kb_reads' => 0];
        }
        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        $data = Storage::updateJson($this->file($id), function (array $d) use ($maxReads, &$result): array {
            if (!$d) {
                $result = ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
                return $d;
            }
            if ((int)($d['kb_reads'] ?? 0) >= $maxReads) {
                $result = ['ok' => false, 'error' => 'REFERENCE_BUDGET'];
                return $d;
            }
            $d['kb_reads'] = (int)($d['kb_reads'] ?? 0) + 1;
            $result = ['ok' => true, 'kb_reads' => $d['kb_reads']];
            return $d;
        }, true);
        return $data === null ? ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'] : $result;
    }

    /** 记录本会话被允许展开的 chunk id（由 search_references 返回） */
    public function addRef(int $id, int $chunkId): void
    {
        if ($id <= 0 || $chunkId < 0 || !is_file($this->file($id))) {
            return;
        }
        $ok = Storage::updateJson($this->file($id), function (array $d) use ($chunkId): array {
            if (!$d) {
                return $d;
            }
            $refs = is_array($d['refs'] ?? null) ? $d['refs'] : [];
            if (!in_array($chunkId, $refs, true)) {
                $refs[] = $chunkId;
                if (count($refs) > 500) {
                    $refs = array_slice($refs, -500);
                }
                $d['refs'] = $refs;
            }
            return $d;
        });
        if ($ok === null) {
            error_log('liuyao: 会话引用记录写入失败');
        }
    }

    public function hasRef(int $id, int $chunkId): bool
    {
        $data = $this->read($id);
        if (!$data) {
            return false;
        }
        $refs = is_array($data['refs'] ?? null) ? $data['refs'] : [];
        return in_array($chunkId, $refs, true);
    }

    public function addTokens(int $id, int $tokens): void
    {
        if ($id <= 0 || $tokens <= 0 || !is_file($this->file($id))) {
            return;
        }
        $ok = Storage::updateJson($this->file($id), function (array $d) use ($tokens): array {
            if (!$d) {
                return $d;
            }
            $d['tokens'] = (int)($d['tokens'] ?? 0) + $tokens;
            return $d;
        });
        if ($ok === null) {
            error_log('liuyao: 会话 token 用量写入失败');
        }
    }

    /** 清理超过硬上限的旧会话文件；每分钟最多执行一次 */
    public function prune(): void
    {
        $marker = $this->dir . DIRECTORY_SEPARATOR . '.prune';
        if (is_file($marker) && time() - (int)@filemtime($marker) < 60) {
            return;
        }
        @touch($marker);
        $cutoff = time() - $this->hardTtl - 60;
        foreach ((array)glob($this->dir . DIRECTORY_SEPARATOR . 'sess-*.json') as $file) {
            $mtime = (int)@filemtime($file);
            if ($mtime > 0 && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }

    public function dir(): string
    {
        return $this->dir;
    }

    private function file(int $id): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . 'sess-' . $id . '.json';
    }

    private static function hash(string $value): string
    {
        return hash('sha256', $value);
    }
}
