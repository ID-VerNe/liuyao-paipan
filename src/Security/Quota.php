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
 * 另有请求体上限、签发频率上限。
 *
 * token 预算默认关闭；显式设置正数时才会在同一自然日内熔断。
 * 计数文件放在 Web 根之外；跨日自动归零。
 */
class Quota
{
    private string $dir;
    private array $limits;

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
            'tool_payload_bytes' => self::envInt('LIUYAO_MAX_TOOL_PAYLOAD_BYTES', 2000000),
        ];
        $this->limits = array_merge($defaults, $overrides);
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

    /** 令牌签发频率；只在新建 session 时计数（续签不占额度） */
    public function consumeMint(string $ip): array
    {
        return $this->consumeHourly('mint-' . hash('sha256', $ip), $this->limit('mint_hour_ip', 30));
    }

    public function tokensTodayIp(string $ip): int
    {
        return $this->todayTokens($this->file('ip-' . hash('sha256', $ip)));
    }

    public function tokensTodayGlobal(): int
    {
        return $this->todayTokens($this->file('global'));
    }

    /**
     * 调用上游前检查预算：本次预计消耗 estimatedTokens。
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

    /** 记录上游返回的真实 usage（按 IP 与全局分别累加） */
    public function recordTokens(string $ip, int $tokens): void
    {
        if ($tokens <= 0) {
            return;
        }
        $this->bumpTokens($this->file('ip-' . hash('sha256', $ip)), $tokens);
        $this->bumpTokens($this->file('global'), $tokens);
    }

    private function consumeHourly(string $name, int $limit): array
    {
        // limit <= 0 表示该维度不限（与 token 预算的 0 = 不限 语义一致）
        if ($limit <= 0) {
            return ['ok' => true, 'remaining' => -1];
        }
        // 默认拒绝：拿不到锁/写不了文件时必须 fail-closed，不能放行
        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        $data = Storage::updateJson($this->file($name), function (array $d) use ($limit, &$result): array {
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

    /** 通用滑动窗口计数（窗口长度按秒），文件锁内判断+累加，失败即拒绝 */
    private function consumeWindow(string $name, int $windowSeconds, int $limit): array
    {
        // limit <= 0 表示该维度不限
        if ($limit <= 0) {
            return ['ok' => true, 'remaining' => -1];
        }
        $result = ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE'];
        $data = Storage::updateJson($this->file($name), function (array $d) use ($windowSeconds, $limit, &$result): array {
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

    private function bumpTokens(string $file, int $tokens): void
    {
        $ok = Storage::updateJson($file, function (array $d) use ($tokens): array {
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

    private function todayTokens(string $file): int
    {
        if (!is_file($file)) {
            return 0;
        }
        $data = Storage::readJson($file);
        // 文件存在但读不出来：按“已超预算”处理，避免损坏文件变成放行后门
        if (!is_array($data)) {
            return PHP_INT_MAX;
        }
        if ((string)($data['day'] ?? '') !== date('Ymd')) {
            return 0;
        }
        return max(0, (int)($data['tokens'] ?? 0));
    }

    private function file(string $name): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $name . '.json';
    }
}
