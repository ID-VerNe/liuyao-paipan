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
        $this->cfg = ModelSettings::load($this->root);
    }

    public function hasKey(): bool
    {
        return trim((string)$this->cfg['api_key']) !== '';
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
        return self::sanitizeResponse($json);
    }

    /**
     * 只回放前端真正用到的字段。
     *
     * 上游响应里有 `id`（request id，可用于对账）、`model`（上游模型名）、
     * `choices[].message.reasoning`（思维链全文）——这些都不该出站：
     * `/llm.php?action=health` 特意只回 hasKey 就是为了藏模型标识。
     */
    public static function sanitizeResponse(array $json): array
    {
        $choices = [];
        foreach ((array)($json['choices'] ?? []) as $choice) {
            if (!is_array($choice)) {
                continue;
            }
            $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
            // 注意用 array_key_exists 而不是 `?? ''`：`??` 会把上游显式的 null 当成"缺失"，
            // 工具调用轮次就又被改写成空串了。
            $content = array_key_exists('content', $message) ? $message['content'] : '';
            $clean = [
                'role' => (string)($message['role'] ?? 'assistant'),
                // 工具调用轮次上游给的是 null，原样保留：改写成 '' 会让这一轮变成
                // "带空文本的 assistant 消息"，个别严格端会因此挑剔。
                // 只放行 string 与 null；分段数组等其它形态一律丢掉——`(string)` 一个数组
                // 既会抛 "Array to string conversion" notice，又会把 "Array" 当正文发出去。
                'content' => is_string($content) || $content === null ? $content : '',
            ];
            if (isset($message['tool_calls']) && is_array($message['tool_calls'])) {
                $clean['tool_calls'] = $message['tool_calls'];
            }
            $choices[] = [
                'index' => (int)($choice['index'] ?? count($choices)),
                'message' => $clean,
                'finish_reason' => $choice['finish_reason'] ?? null,
            ];
        }

        $out = [
            'object' => 'chat.completion',
            'created' => (int)($json['created'] ?? 0),
            'choices' => $choices,
        ];

        $usage = $json['usage'] ?? null;
        if (is_array($usage)) {
            $out['usage'] = [
                'prompt_tokens' => (int)($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int)($usage['completion_tokens'] ?? 0),
                'total_tokens' => (int)($usage['total_tokens'] ?? 0),
            ];
        }

        return $out;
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
