<?php

namespace LiuYao\Security;

/**
 * 配额与预算计数。
 *
 * 四个维度（均可通过环境变量覆盖）：
 *   - 每 IP 每小时请求数      LIUYAO_MAX_REQ_PER_HOUR_IP   （默认 60）
 *   - 每 session 请求数       LIUYAO_MAX_REQ_PER_SESSION   （默认 40，由 SessionStore 记）
 *   - 每 IP 每日 token        LIUYAO_MAX_TOKENS_PER_IP_DAY （默认 150000）
 *   - 全局每日 token          LIUYAO_MAX_TOKENS_GLOBAL_DAY （默认 1500000）
 * 另有请求体上限、签发频率上限。
 *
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
            'req_hour_ip' => (int)(getenv('LIUYAO_MAX_REQ_PER_HOUR_IP') ?: 60),
            'req_session' => (int)(getenv('LIUYAO_MAX_REQ_PER_SESSION') ?: 40),
            'tokens_ip_day' => (int)(getenv('LIUYAO_MAX_TOKENS_PER_IP_DAY') ?: 150000),
            'tokens_global_day' => (int)(getenv('LIUYAO_MAX_TOKENS_GLOBAL_DAY') ?: 1500000),
            'input_chars' => (int)(getenv('LIUYAO_MAX_INPUT_CHARS') ?: 120000),
            'messages' => (int)(getenv('LIUYAO_MAX_MESSAGES') ?: 50),
            'tools' => (int)(getenv('LIUYAO_MAX_TOOLS') ?: 16),
            'output_tokens' => (int)(getenv('LIUYAO_MAX_OUTPUT_TOKENS') ?: 4096),
            'mint_hour_ip' => (int)(getenv('LIUYAO_MAX_MINT_PER_HOUR_IP') ?: 30),
            'tool_req_min_ip' => (int)(getenv('LIUYAO_MAX_TOOL_REQ_PER_MIN_IP') ?: 60),
            'tool_calls_session' => (int)(getenv('LIUYAO_MAX_TOOL_CALLS_PER_SESSION') ?: 240),
            'tool_payload_bytes' => (int)(getenv('LIUYAO_MAX_TOOL_PAYLOAD_BYTES') ?: 2000000),
        ];
        $this->limits = array_merge($defaults, $overrides);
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
     * @return array{ok: bool, error?: string}
     */
    public function checkBudget(string $ip, int $estimatedTokens = 0): array
    {
        $estimated = max(0, $estimatedTokens);
        if ($this->tokensTodayIp($ip) + $estimated > $this->limit('tokens_ip_day', 150000)) {
            return ['ok' => false, 'error' => 'IP_BUDGET_EXCEEDED'];
        }
        if ($this->tokensTodayGlobal() + $estimated > $this->limit('tokens_global_day', 1500000)) {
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
