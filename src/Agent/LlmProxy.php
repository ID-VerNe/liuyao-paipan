<?php

namespace LiuYao\Agent;

/**
 * 服务端 LLM 代理
 *
 * 浏览器只把 messages/tools 发到这里；base_url、model、api_key 一律由服务端配置决定。
 */
class LlmProxy
{
    /** 客户端不能指定输出上限：服务端默认 4096，最多 8192 */
    private const DEFAULT_MAX_TOKENS = 4096;
    private const HARD_MAX_TOKENS = 8192;
    private const TIMEOUT_SECONDS = 240;

    private string $root;
    private array $cfg;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?: dirname(__DIR__, 2);
        $local = [];
        $candidates = [
            getenv('LIUYAO_CONFIG_FILE') ?: null,
            dirname($this->root) . '/agent-config.local.php',
            $this->root . '/agent-config.local.php',
        ];
        foreach ($candidates as $localFile) {
            if ($localFile && is_file($localFile)) {
                $tmp = include $localFile;
                if (is_array($tmp)) $local = $tmp;
                break;
            }
        }
        $pick = function (array $values): string {
            foreach ($values as $v) {
                if ($v !== null && trim((string)$v) !== '') return (string)$v;
            }
            return '';
        };
        $this->cfg = [
            'base_url' => $pick([
                getenv('LIUYAO_LLM_BASE') ?: null,
                $local['base_url'] ?? null,
                'https://silicon.yuuverne.site/magpie/v1',
            ]),
            'model' => $pick([
                getenv('LIUYAO_LLM_MODEL') ?: null,
                $local['model'] ?? null,
                'coarena/gpt-6-luna',
            ]),
            'api_key' => $pick([
                getenv('LIUYAO_LLM_KEY') ?: null,
                $local['api_key'] ?? null,
            ]),
            'reasoning_effort' => $pick([
                getenv('LIUYAO_LLM_REASONING') ?: null,
                $local['reasoning_effort'] ?? null,
                'max',
            ]),
            'temperature' => (float)($local['temperature'] ?? 0.3),
            'max_tokens' => (int)($local['max_tokens'] ?? 0),
            'ca_bundle' => $pick([
                getenv('LIUYAO_CA_BUNDLE') ?: null,
                $local['ca_bundle'] ?? null,
                $this->root . '/certs/cacert.pem',
            ]),
        ];
    }

    public function hasKey(): bool
    {
        return trim((string)$this->cfg['api_key']) !== '';
    }

    public function meta(): array
    {
        return [
            'model' => $this->cfg['model'],
            'reasoning_effort' => $this->cfg['reasoning_effort'],
            'hasKey' => $this->hasKey(),
            'base_url' => $this->cfg['base_url'],
        ];
    }

    /** @return array 上游 OpenAI 兼容 JSON */
    public function chat(array $body): array
    {
        if (!$this->hasKey()) {
            throw new \RuntimeException('服务端未配置模型 API Key');
        }
        $url = $this->endpoint();
        $payload = $this->payload($body, false);

        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => $this->headers(false),
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_RETURNTRANSFER => true,
        ];
        $this->applyCa($opts);
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $err !== '') throw new \RuntimeException('模型请求失败：' . $err);
        $json = json_decode($raw, true);
        if (!is_array($json)) throw new \RuntimeException('模型返回非 JSON：' . mb_substr($raw, 0, 200));
        if ($code >= 400 || isset($json['error'])) {
            $msg = $json['error']['message'] ?? ('HTTP ' . $code);
            throw new \RuntimeException('模型接口错误：' . mb_substr((string)$msg, 0, 300));
        }
        return $json;
    }

    // 流式转发已移除：/llm.php 只支持非流式（流式是 issue 里点名的 DoS 面）。
    // 如需恢复，必须同时加并发信号量与按流计费。

    private function endpoint(): string
    {
        $url = rtrim((string)$this->cfg['base_url'], '/');
        if (!preg_match('#/chat/completions$#', $url)) $url .= '/chat/completions';
        return $url;
    }

    private function payload(array $body, bool $stream): array
    {
        $payload = [
            'model' => $this->cfg['model'],
            'messages' => $body['messages'] ?? [],
            'stream' => $stream,
            'temperature' => $this->cfg['temperature'],
        ];
        if (!empty($body['tools']) && is_array($body['tools'])) {
            $payload['tools'] = $body['tools'];
            $payload['tool_choice'] = $body['tool_choice'] ?? 'auto';
            $payload['parallel_tool_calls'] = false;
        }
        // 客户端传的 max_tokens/model/temperature 一律忽略，只用服务端配置
        $maxTokens = (int)$this->cfg['max_tokens'];
        if ($maxTokens <= 0) {
            $maxTokens = (int)(getenv('LIUYAO_MAX_OUTPUT_TOKENS') ?: self::DEFAULT_MAX_TOKENS);
        }
        $payload['max_tokens'] = min(max(1, $maxTokens), self::HARD_MAX_TOKENS);
        if ($this->cfg['reasoning_effort'] !== '') {
            $payload['reasoning'] = ['effort' => $this->cfg['reasoning_effort']];
        }
        return $payload;
    }

    private function headers(bool $stream): array
    {
        return [
            'Content-Type: application/json',
            'Accept: ' . ($stream ? 'text/event-stream' : 'application/json'),
            'Authorization: Bearer ' . $this->cfg['api_key'],
        ];
    }

    private function applyCa(array &$opts): void
    {
        $ca = $this->cfg['ca_bundle'] ?: ($this->root . '/certs/cacert.pem');
        if ($ca !== '' && is_file($ca)) $opts[CURLOPT_CAINFO] = $ca;
    }
}
