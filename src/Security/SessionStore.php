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
     * @return array 新建的会话记录
     */
    public function create(string $ip, string $ua): array
    {
        $this->prune();

        $id = 0;
        for ($i = 0; $i < 5; $i++) {
            $id = random_int(1, 2147483647);
            if (!is_file($this->file($id))) {
                break;
            }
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
        Storage::writeJson($this->file($id), $record);
        return $record;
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
     * @return array{ok: bool, session?: array, error?: string}
     */
    public function touch(int $id, string $ip, string $ua): array
    {
        if ($id <= 0 || !is_file($this->file($id))) {
            return ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
        }
        $data = Storage::readJson($this->file($id));
        if (!$data) {
            return ['ok' => false, 'error' => 'SESSION_NOT_FOUND'];
        }
        if ((int)($data['expires_at'] ?? 0) <= time()) {
            return ['ok' => false, 'error' => 'TOKEN_EXPIRED'];
        }
        if (!hash_equals((string)($data['ip_hash'] ?? ''), self::hash($ip))) {
            return ['ok' => false, 'error' => 'TOKEN_IP_MISMATCH'];
        }
        if (!hash_equals((string)($data['ua_hash'] ?? ''), self::hash($ua))) {
            return ['ok' => false, 'error' => 'TOKEN_UA_MISMATCH'];
        }

        $data['last_seen'] = time();
        Storage::writeJson($this->file($id), $data);
        return ['ok' => true, 'session' => $data];
    }

    /** 续签时延长会话有效期，但不超过创建后 hardTtl 的硬上限 */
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
            $next = min($now + $ttl, $hardCap);
            if ($next > (int)($d['expires_at'] ?? 0)) {
                $d['expires_at'] = $next;
            }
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
        $result = ['ok' => false, 'error' => 'QUOTA_EXCEEDED'];
        Storage::updateJson($this->file($id), function (array $d) use ($maxRequests, &$result): array {
            if (!$d) {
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
        return $result;
    }

    /** 记录本会话被允许展开的 chunk id（由 search_references 返回） */
    public function addRef(int $id, int $chunkId): void
    {
        if ($id <= 0 || $chunkId < 0 || !is_file($this->file($id))) {
            return;
        }
        Storage::updateJson($this->file($id), function (array $d) use ($chunkId): array {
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
        Storage::updateJson($this->file($id), function (array $d) use ($tokens): array {
            if (!$d) {
                return $d;
            }
            $d['tokens'] = (int)($d['tokens'] ?? 0) + $tokens;
            return $d;
        });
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
