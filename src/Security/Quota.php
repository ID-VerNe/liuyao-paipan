<?php

namespace LiuYao\Security;

/**
 * 配额与预算计数。
 *
 * 四个维度（均可通过环境变量覆盖，值 0 表示该维度不限）：
 *   - 每 IP 每小时请求数      LIUYAO_MAX_REQ_PER_HOUR_IP   （默认 60）
 *   - 每 session 请求数       LIUYAO_MAX_REQ_PER_SESSION   （默认 40，由 SessionStore 记）
 *   - 每 IP 每日 token        LIUYAO_MAX_TOKENS_PER_IP_DAY （默认 0 = 不限）
 *   - 全局每日 token          LIUYAO_MAX_TOKENS_GLOBAL_DAY （默认 0 = 不限）
 *
 * 知识库取证另有两个按 session 的额度（见 SessionStore）：
 *   - 每 session 引文字符数      LIUYAO_MAX_KB_CHARS_PER_SESSION （默认 40000）
 *   - 每 session 原文展开次数    LIUYAO_MAX_KB_READS_PER_SESSION （默认 40）
 * 这两项治的是"按词遍历整本参考书"，不是防单次滥用：全库正文约 180 万字，单会话 40000 字符
 * 约合 2%。注意它是 **per session**：会话可重新签发（默认 30 次/小时/IP），所以按人封顶还要
 * 靠 per-IP 维度，见 deploy/SECURITY-CHECKLIST.md 残余风险第 8 条。
 *
 * 另有请求体上限（LIUYAO_MAX_API_PAYLOAD_BYTES / LIUYAO_MAX_TOOL_PAYLOAD_BYTES）与签发频率上限。
 * 请求体上限是**硬上限**，没有"0 = 不限"档：0 会被压到 1 字节（"不限体积"本身就是 DoS 面）。
 *
 * token 预算默认关闭；显式设置正数时才会在同一自然日内熔断。
 *
 * 计数落在 Web 根之外的目录里（默认 `LIUYAO_SEC_DIR/quota`）：默认用 SQLite 单库
 * （`quota.sqlite`），`LIUYAO_QUOTA_BACKEND=file` 可回退到原来的 `*.json`；跨日自动归零。
 * 存储选择与"为什么"见 `QuotaStoreFactory` / `SqliteQuotaStore`。
 */
class Quota
{
    private string $dir;
    private array $limits;
    private QuotaStore $store;

    public function __construct(?string $dir = null, array $overrides = [])
    {
        $this->dir = $dir ?: Storage::ensureDir(Storage::dataDir() . DIRECTORY_SEPARATOR . 'quota');
        $defaults = [
            'req_hour_ip' => self::envInt('LIUYAO_MAX_REQ_PER_HOUR_IP', 60),
            'req_session' => self::envInt('LIUYAO_MAX_REQ_PER_SESSION', 40),
            'tokens_ip_day' => self::envInt('LIUYAO_MAX_TOKENS_PER_IP_DAY', 0),
            'tokens_global_day' => self::envInt('LIUYAO_MAX_TOKENS_GLOBAL_DAY', 0),
            'input_chars' => self::envInt('LIUYAO_MAX_INPUT_CHARS', 120000),
            'messages' => self::envInt('LIUYAO_MAX_MESSAGES', 50),
            'tools' => self::envInt('LIUYAO_MAX_TOOLS', 16),
            'output_tokens' => self::envInt('LIUYAO_MAX_OUTPUT_TOKENS', 4096),
            'mint_hour_ip' => self::envInt('LIUYAO_MAX_MINT_PER_HOUR_IP', 30),
            'tool_req_min_ip' => self::envInt('LIUYAO_MAX_TOOL_REQ_PER_MIN_IP', 60),
            'tool_calls_session' => self::envInt('LIUYAO_MAX_TOOL_CALLS_PER_SESSION', 240),
            'kb_chars_session' => self::envInt('LIUYAO_MAX_KB_CHARS_PER_SESSION', 40000),
            'kb_reads_session' => self::envInt('LIUYAO_MAX_KB_READS_PER_SESSION', 40),
            'tool_payload_bytes' => self::envInt('LIUYAO_MAX_TOOL_PAYLOAD_BYTES', 2000000),
            'api_req_min_ip' => self::envInt('LIUYAO_MAX_API_REQ_PER_MIN_IP', 120),
            'api_payload_bytes' => self::envInt('LIUYAO_MAX_API_PAYLOAD_BYTES', 8192),
            // 并发槽位：限的是"同时在跑几个上游请求"，不是"一分钟几次"。
            // 只限 QPS 挡不住长请求——set_time_limit(240) 下一个请求就能占住一个 worker。
            'llm_conc_ip' => self::envInt('LIUYAO_MAX_LLM_CONCURRENCY_IP', 1),
            'llm_conc_global' => self::envInt('LIUYAO_MAX_LLM_CONCURRENCY_GLOBAL', 3),
            'llm_slot_ttl' => self::envInt('LIUYAO_LLM_SLOT_TTL', 300),
            // 全站并发满了之后建议客户端多久再来问一次（秒）。服务端不排队，
            // 排队在客户端做轮询：让 PHP 进程干等会把 worker 占住，正是 #41 要治的问题。
            'llm_queue_retry' => self::envInt('LIUYAO_LLM_QUEUE_RETRY', 5),
        ];
        $this->limits = array_merge($defaults, $overrides);
        // 存储介质在这里定下来：auto 时优先 SQLite（见 QuotaStoreFactory），
        // 显式 LIUYAO_QUOTA_BACKEND=sqlite 打不开库会直接抛异常，不静默降级。
        $this->store = QuotaStoreFactory::create($this->dir);
    }

    /**
     * 当前存储后端，测试与自检用（`'sqlite'` | `'file'`）。
     *
     * 公开它是因为"两种后端都要跑一遍"这件事必须能被断言，
     * 否则测试会以为自己覆盖了 SQLite，实际一直在跑文件后端。
     */
    public function store(): QuotaStore
    {
        return $this->store;
    }

    /**
     * 读取整数环境变量。
     *
     * 这里不能写成 `getenv($name) ?: $default`：字符串 "0" 在 PHP 里是假值，
     * 会把“显式关闭”误当成未设置。空值才回退默认值。
     */
    private static function envInt(string $name, int $default): int
    {
        $raw = getenv($name);
        if ($raw === false || trim($raw) === '') {
            return $default;
        }
        return (int)$raw;
    }

    public function limits(): array
    {
        return $this->limits;
    }

    public function limit(string $key, int $fallback = 0): int
    {
        return (int)($this->limits[$key] ?? $fallback);
    }

    /** 每 IP 每小时请求配额；超限返回 RATE_LIMITED */
    public function consumeRequestIp(string $ip): array
    {
        return $this->consumeHourly('ip-' . hash('sha256', $ip), $this->limit('req_hour_ip', 60));
    }

    /**
     * 每 IP 每分钟的工具调用配额（/tools.php）。
     *
     * 与 /llm.php 的小时配额分开计数：一次解卦会打十几次工具调用，
     * 混在一起会把 LLM 配额提前耗尽。
     */
    public function consumeToolMinuteIp(string $ip): array
    {
        return $this->consumeWindow('tool-ip-' . hash('sha256', $ip), 60, $this->limit('tool_req_min_ip', 60));
    }

    /**
     * 每 IP 每分钟的 /api.php 配额。
     *
     * /api.php 是唯一不需要令牌的入口，单次排盘 0.5–0.9s 纯 CPU；没有这一层
     * 就是一个免认证的算力放大器。次数给小（默认 120/分钟），正常起卦远用不到。
     */
    public function consumeApiMinuteIp(string $ip): array
    {
        return $this->consumeWindow('api-ip-' . hash('sha256', $ip), 60, $this->limit('api_req_min_ip', 120));
    }

    /**
     * 令牌签发单独一个桶。
     *
     * 和排盘共用一个桶的话，共享出口（公司 NAT、校园网）里排盘打满 120 次/分钟
     * 会连带把令牌续签也按住，AI 面板会莫名其妙 429。签发本来就有
     * consumeMint() 按小时兜底，这里只是别让它被排盘挤掉。
     */
    public function consumeApiSessionMinuteIp(string $ip): array
    {
        return $this->consumeWindow('api-session-ip-' . hash('sha256', $ip), 60, $this->limit('api_req_min_ip', 120));
    }

    /** 令牌签发频率；只在新建 session 时计数（续签不占额度） */
    public function consumeMint(string $ip): array
    {
        return $this->consumeHourly('mint-' . hash('sha256', $ip), $this->limit('mint_hour_ip', 30));
    }

    public function tokensTodayIp(string $ip): int
    {
        return $this->todayTokens($this->ipKey($ip));
    }

    public function tokensTodayGlobal(): int
    {
        return $this->todayTokens('global');
    }

    /**
     * 调用上游前的**只读**预检（保留给测试与诊断用）。
     *
     * 注意：它不是原子操作——并发时多个请求可能同时通过。真正防止超发的是
     * `reserveBudget()`：在同一个存储事务里“检查 + 预留”。生产路径（`/llm.php`）已改用后者。
     *
     * limit <= 0 表示该维度不限；只有显式正数才会熔断。
     *
     * @return array{ok: bool, error?: string}
     */
    public function checkBudget(string $ip, int $estimatedTokens = 0): array
    {
        $estimated = max(0, $estimatedTokens);
        $ipLimit = $this->limit('tokens_ip_day', 0);
        if ($ipLimit > 0 && $this->tokensTodayIp($ip) + $estimated > $ipLimit) {
            return ['ok' => false, 'error' => 'IP_BUDGET_EXCEEDED'];
        }
        $globalLimit = $this->limit('tokens_global_day', 0);
        if ($globalLimit > 0 && $this->tokensTodayGlobal() + $estimated > $globalLimit) {
            return ['ok' => false, 'error' => 'BUDGET_EXHAUSTED'];
        }
        return ['ok' => true];
    }

    /**
     * 原子预留：在同一事务里读完 IP 与全局计数，判断是否超预算，通过则把
     * 预计消耗计入两个计数器。这样并发请求不会都看到“还没超”而一起放行。
     *
     * - 两个维度都是 0（不限）时不落盘、不进事务，返回 `active => false`；
     * - 拿不到锁 / 写不了存储 → fail-closed（`STORAGE_UNAVAILABLE`）；
     * - 计数载荷损坏 → 同样 fail-closed（`STORAGE_UNAVAILABLE`）。只读路径
     *   （`tokensToday*()`）遇到损坏仍按 `PHP_INT_MAX` = 已超预算处理。
     *
     * @return array{ok: bool, error?: string, reservation?: array{ip: string, reserved: int, active: bool}}
     */
    public function reserveBudget(string $ip, int $estimatedTokens = 0): array
    {
        $estimated = max(0, $estimatedTokens);
        $ipLimit = $this->limit('tokens_ip_day', 0);
        $globalLimit = $this->limit('tokens_global_day', 0);
        if ($ipLimit <= 0 && $globalLimit <= 0) {
            return ['ok' => true, 'reservation' => ['ip' => $ip, 'reserved' => 0, 'active' => false]];
        }

        $ipKey = $this->ipKey($ip);
        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        // 两个计数器必须落在同一个事务里"判超 + 累加"：拆成两次读改写的话，
        // 并发请求会同时看到"还没超"而一起放行，超发的额度谁也追不回来。
        // 判超时返回原样数据（不累加），避免被拒的请求也在账上留一笔。
        $data = $this->store->updateMany(
            [$ipKey, 'global'],
            function (array $all) use ($ipKey, $ipLimit, $globalLimit, $estimated, $ip, &$result): array {
                $ipData = self::rollDay($all[$ipKey] ?? []);
                $globalData = self::rollDay($all['global'] ?? []);

                if ($ipLimit > 0 && (int)$ipData['tokens'] + $estimated > $ipLimit) {
                    $result = ['ok' => false, 'error' => 'IP_BUDGET_EXCEEDED'];
                    return [$ipKey => $all[$ipKey] ?? [], 'global' => $all['global'] ?? []];
                }
                if ($globalLimit > 0 && (int)$globalData['tokens'] + $estimated > $globalLimit) {
                    $result = ['ok' => false, 'error' => 'BUDGET_EXHAUSTED'];
                    return [$ipKey => $all[$ipKey] ?? [], 'global' => $all['global'] ?? []];
                }
                if ($estimated <= 0) {
                    // 没估算出用量就没什么可预留的：不落盘，结算时也直接跳过
                    $result = ['ok' => true, 'reservation' => ['ip' => $ip, 'reserved' => 0, 'active' => true]];
                    return [$ipKey => $all[$ipKey] ?? [], 'global' => $all['global'] ?? []];
                }

                $ipData['tokens'] = (int)$ipData['tokens'] + $estimated;
                $globalData['tokens'] = (int)$globalData['tokens'] + $estimated;
                $result = ['ok' => true, 'reservation' => ['ip' => $ip, 'reserved' => $estimated, 'active' => true]];
                return [$ipKey => $ipData, 'global' => $globalData];
            },
            true
        );
        if ($data === null) {
            return ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        }
        return $result;
    }

    /**
     * 结算：把“预留”换成“实际”。多出来的补记，用不完的退回。
     * 请求失败时用 `settleReservation($reservation, 0)` 全退。
     *
     * @param array{ip?: string, reserved?: int, active?: bool} $reservation
     */
    public function settleReservation(array $reservation, int $actualTokens): void
    {
        $reserved = (int)($reservation['reserved'] ?? 0);
        if ($reserved <= 0 || empty($reservation['active'])) {
            return;
        }
        $ip = (string)($reservation['ip'] ?? '');
        if ($ip === '') {
            return;
        }
        $delta = max(0, $actualTokens) - $reserved;
        if ($delta === 0) {
            return;
        }
        $ipKey = $this->ipKey($ip);
        $data = $this->store->updateMany(
            [$ipKey, 'global'],
            function (array $all) use ($ipKey, $delta): array {
                $ipData = self::rollDay($all[$ipKey] ?? []);
                $globalData = self::rollDay($all['global'] ?? []);
                $ipData['tokens'] = max(0, (int)$ipData['tokens'] + $delta);
                $globalData['tokens'] = max(0, (int)$globalData['tokens'] + $delta);
                return [$ipKey => $ipData, 'global' => $globalData];
            },
            true
        );
        if ($data === null) {
            // 结算失败不回滚预留（已经放行过一次请求了），但必须留痕：差额会一直偏
            error_log('liuyao: 预算结算失败，本次差额（' . $delta . '）未入账');
        }
    }

    /** 记录上游返回的真实 usage（按 IP 与全局分别累加） */
    public function recordTokens(string $ip, int $tokens): void
    {
        if ($tokens <= 0) {
            return;
        }
        $this->bumpTokens($this->ipKey($ip), $tokens);
        $this->bumpTokens('global', $tokens);
    }

    /**
     * 单个 IP 的计数键。
     *
     * 注意 `ip-<hash>` 这一个键同时承载两套字段：`consumeRequestIp()` 写
     * `hour_start/hour_count`，预算路径写 `day/tokens`。两者本来就是同一份 payload，
     * 迁库后必须继续是同一个键，不能按维度拆开——拆开会把"同一 IP 的计数"变成两份真相。
     */
    private function ipKey(string $ip): string
    {
        return 'ip-' . hash('sha256', $ip);
    }

    /**
     * 跨自然日归零，返回规范化副本（不改入参：判超失败时要把原样数据还回去）。
     */
    private static function rollDay(array $data): array
    {
        $day = date('Ymd');
        if ((string)($data['day'] ?? '') !== $day) {
            $data['day'] = $day;
            $data['tokens'] = 0;
        }
        $data['tokens'] = max(0, (int)($data['tokens'] ?? 0));
        return $data;
    }

    private function consumeHourly(string $name, int $limit): array
    {
        // limit <= 0 表示该维度不限（与 token 预算的 0 = 不限 语义一致）
        if ($limit <= 0) {
            return ['ok' => true, 'remaining' => -1];
        }
        // 默认拒绝：拿不到锁/写不了存储时必须 fail-closed，不能放行
        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        $data = $this->store->update($name, function (array $d) use ($limit, &$result): array {
            $now = time();
            if ((int)($d['hour_start'] ?? 0) <= $now - 3600) {
                $d['hour_start'] = $now;
                $d['hour_count'] = 0;
            }
            if ((int)($d['hour_count'] ?? 0) >= $limit) {
                $result = ['ok' => false, 'error' => 'RATE_LIMITED'];
                return $d;
            }
            $d['hour_count'] = (int)($d['hour_count'] ?? 0) + 1;
            $result = ['ok' => true, 'remaining' => max(0, $limit - $d['hour_count'])];
            return $d;
        }, true);
        if ($data === null) {
            return ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        }
        if (!isset($result['remaining'])) {
            $result['remaining'] = max(0, $limit - (int)($data['hour_count'] ?? 0));
        }
        return $result;
    }

    /** 通用滑动窗口计数（窗口长度按秒），同一临界区内判断+累加，失败即拒绝 */
    private function consumeWindow(string $name, int $windowSeconds, int $limit): array
    {
        // limit <= 0 表示该维度不限
        if ($limit <= 0) {
            return ['ok' => true, 'remaining' => -1];
        }
        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        $data = $this->store->update($name, function (array $d) use ($windowSeconds, $limit, &$result): array {
            $now = time();
            if ((int)($d['window_start'] ?? 0) <= $now - $windowSeconds) {
                $d['window_start'] = $now;
                $d['window_count'] = 0;
            }
            if ((int)($d['window_count'] ?? 0) >= $limit) {
                $result = ['ok' => false, 'error' => 'RATE_LIMITED'];
                return $d;
            }
            $d['window_count'] = (int)($d['window_count'] ?? 0) + 1;
            $result = ['ok' => true, 'remaining' => max(0, $limit - $d['window_count'])];
            return $d;
        }, true);
        if ($data === null) {
            return ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        }
        return $result;
    }

    /**
     * 抢一个并发槽位。
     *
     * 与 `consumeHourly` 的"数次数"不同，这里数的是**同时在跑的个数**：`limit` 个槽位
     * 全被占住时直接拒绝，直到有人释放或者槽位过期。治的是"一个请求占一个 worker、
     * 十来个请求就把 php-fpm 池吃光"这种可用性问题（`/api.php` 排盘也会跟着无响应）。
     *
     * 槽位带 `ttlSeconds` 过期：进程被 `kill -9` 或面板超时硬切时 `finally` 不会执行，
     * 没有过期回收就会永久少一个槽位，几次崩溃之后这个维度就废了。
     *
     * `limit <= 0` 表示不限（与 token 预算的 `0 = 不限` 语义一致）。
     *
     * @return array{ok: bool, error?: string, slot?: string, holders?: int}
     */
    public function acquireSlot(string $name, int $limit, int $ttlSeconds): array
    {
        if ($limit <= 0) {
            return ['ok' => true, 'slot' => '', 'holders' => 0];
        }
        $ttl = max(30, $ttlSeconds);
        $slot = bin2hex(random_bytes(8));
        // 默认拒绝：拿不到锁/写不了存储时 fail-closed，与其它配额同向
        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        $data = $this->store->update('slots-' . $name, function (array $d) use ($limit, $ttl, $slot, &$result): array {
            $now = time();
            $holders = [];
            foreach ((array)($d['holders'] ?? []) as $entry) {
                $id = (string)($entry['id'] ?? '');
                $at = (int)($entry['at'] ?? 0);
                if ($id === '' || $at <= 0 || $at <= $now - $ttl) {
                    continue;
                }
                $holders[] = ['id' => $id, 'at' => $at];
            }
            if (count($holders) >= $limit) {
                $d['holders'] = $holders;
                $result = ['ok' => false, 'error' => 'CONCURRENCY_LIMITED', 'holders' => count($holders)];
                return $d;
            }
            $holders[] = ['id' => $slot, 'at' => $now];
            $d['holders'] = $holders;
            $result = ['ok' => true, 'slot' => $slot, 'holders' => count($holders)];
            return $d;
        }, true);
        if ($data === null) {
            return ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        }
        return $result;
    }

    /**
     * 释放槽位。**必须幂等**：正常路径走 `finally`，进程被 `exit` 打断时走 shutdown 钩子，
     * 两边可能各调一次；删不到不算错（可能已经过期被回收了）。
     */
    public function releaseSlot(string $name, string $slot): void
    {
        if ($slot === '') {
            return;
        }
        $ok = $this->store->update('slots-' . $name, function (array $d) use ($slot): array {
            $holders = [];
            foreach ((array)($d['holders'] ?? []) as $entry) {
                $id = (string)($entry['id'] ?? '');
                if ($id === '' || $id === $slot) {
                    continue;
                }
                $holders[] = ['id' => $id, 'at' => (int)($entry['at'] ?? 0)];
            }
            $d['holders'] = $holders;
            return $d;
        });
        if ($ok === null) {
            // 释放失败不阻断请求：槽位会在 TTL 后自动回收
            error_log('liuyao: 并发槽位释放失败（' . $name . '），将在 TTL 后回收');
        }
    }

    /** 当前占用数（不含已过期），只用于自检/测试，不参与判定。 */
    public function slotHolders(string $name, int $ttlSeconds): int
    {
        $data = $this->store->read('slots-' . $name);
        // 读不出来（损坏/库不可用）按 0 处理：这个值只用于自检，不参与放行判断
        if (!is_array($data)) {
            return 0;
        }
        $now = time();
        $ttl = max(30, $ttlSeconds);
        $count = 0;
        foreach ((array)($data['holders'] ?? []) as $entry) {
            $at = (int)($entry['at'] ?? 0);
            if ($at > 0 && $at > $now - $ttl) {
                $count++;
            }
        }
        return $count;
    }

    private function bumpTokens(string $name, int $tokens): void
    {
        $ok = $this->store->update($name, function (array $d) use ($tokens): array {
            $day = date('Ymd');
            if ((string)($d['day'] ?? '') !== $day) {
                $d['day'] = $day;
                $d['tokens'] = 0;
            }
            $d['tokens'] = (int)($d['tokens'] ?? 0) + $tokens;
            return $d;
        });
        if ($ok === null) {
            error_log('liuyao: 配额 token 计数写入失败');
        }
    }

    private function todayTokens(string $name): int
    {
        $data = $this->store->read($name);
        // null = 键在但解不出来：按“已超预算”处理，避免损坏载荷变成放行后门
        if ($data === null) {
            return PHP_INT_MAX;
        }
        if ((string)($data['day'] ?? '') !== date('Ymd')) {
            return 0;
        }
        return max(0, (int)($data['tokens'] ?? 0));
    }
}
