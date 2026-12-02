<?php

namespace LiuYao\Security;

/**
 * /llm.php 请求体校验：消息结构、长度、工具数量与名称白名单。
 *
 * 目的不是替代前端校验，而是让服务端成为最后一道边界：
 * 即使调用方自己拼请求，也只能用固定的六爻 Agent 工具、有长度上限，
 * 不能把代理当成任意 prompt / 任意工具的通用大模型接口。
 */
class LlmRequestValidator
{
    /** 与 liuyao-frontend/src/agent/tools.ts 的 AGENT_TOOLS 保持一致（测试会断言两边一致） */
    public const ALLOWED_TOOLS = [
        'classify_question',
        'get_current_time',
        'resolve_date',
        'cast_chart',
        'inspect_chart',
        'resolve_yongshen',
        'get_facts',
        'lookup_rule',
        'search_references',
        'read_reference',
        'save_draft',
        'audit_draft',
        'submit_report',
        'ask_user',
    ];

    private array $limits;

    public function __construct(array $limits = [])
    {
        $this->limits = $limits;
    }

    /**
     * @return array{ok: bool, error?: string, message?: string, tools?: string[], chars?: int}
     */
    public function validate(array $body): array
    {
        $maxMessages = (int)($this->limits['messages'] ?? 50);
        $maxChars = (int)($this->limits['input_chars'] ?? 120000);
        $maxTools = (int)($this->limits['tools'] ?? 16);
        $maxMessageChars = (int)($this->limits['message_chars'] ?? 40000);

        if (!empty($body['stream'])) {
            return $this->fail('STREAM_DISABLED', '当前代理只支持一次性返回');
        }

        $messages = $body['messages'] ?? null;
        if (!is_array($messages) || !$messages || array_values($messages) !== $messages) {
            return $this->fail('BAD_MESSAGES', 'messages 必须是非空数组');
        }
        if (count($messages) > $maxMessages) {
            return $this->fail('TOO_MANY_MESSAGES', '消息条数超过上限');
        }

        $total = 0;
        $han = 0;
        foreach ($messages as $message) {
            if (!is_array($message)) {
                return $this->fail('BAD_MESSAGES', 'message 必须是对象');
            }
            $role = (string)($message['role'] ?? '');
            if (!in_array($role, ['system', 'user', 'assistant', 'tool'], true)) {
                return $this->fail('BAD_MESSAGE_ROLE', 'message role 不受支持');
            }
            $content = $message['content'] ?? '';
            if ($content !== null && !is_string($content)) {
                return $this->fail('BAD_MESSAGE_CONTENT', 'message content 必须是字符串');
            }
            $len = $content === null ? 0 : mb_strlen($content, 'UTF-8');
            if ($len > $maxMessageChars) {
                return $this->fail('MESSAGE_TOO_LONG', '单条消息过长');
            }
            $total += $len;
            $han += $content === null ? 0 : (int)preg_match_all('/\p{Han}/u', $content);
            if (isset($message['tool_calls'])) {
                $encoded = json_encode($message['tool_calls'], JSON_UNESCAPED_UNICODE);
                if (is_string($encoded)) {
                    $total += mb_strlen($encoded, 'UTF-8');
                    $han += (int)preg_match_all('/\p{Han}/u', $encoded);
                }
            }
        }
        if ($total > $maxChars) {
            return $this->fail('INPUT_TOO_LARGE', '请求体超过长度上限');
        }

        // 中文一字约 1 token，不能按 4 字符一 token 估；这里按 Han 字数单独计
        $estimatedTokens = (int)ceil(max(0, $total - $han) / 4) + $han + 512;

        $tools = $body['tools'] ?? null;
        if ($tools !== null && !is_array($tools)) {
            return $this->fail('BAD_TOOLS', 'tools 必须是数组');
        }
        $names = [];
        foreach ((array)$tools as $tool) {
            $name = is_array($tool) ? ($tool['function']['name'] ?? null) : null;
            if (!is_string($name) || !in_array($name, self::ALLOWED_TOOLS, true)) {
                return $this->fail('TOOL_NOT_ALLOWED', '工具不在白名单内');
            }
            $names[] = $name;
        }
        if (count($tools ?? []) > $maxTools) {
            return $this->fail('TOO_MANY_TOOLS', '工具数量超过上限');
        }
        if (count($names) !== count(array_unique($names))) {
            return $this->fail('DUPLICATE_TOOL', '工具重复声明');
        }

        // tool_choice 只允许 auto / none（不支持 required 或指定函数对象）
        if (isset($body['tool_choice'])) {
            $choice = $body['tool_choice'];
            if (!is_string($choice) || !in_array($choice, ['auto', 'none'], true)) {
                return $this->fail('BAD_TOOL_CHOICE', 'tool_choice 只支持 auto/none');
            }
        }

        return [
            'ok' => true,
            'tools' => $names,
            'chars' => $total,
            'estimated_tokens' => $estimatedTokens,
        ];
    }

    private function fail(string $error, string $message): array
    {
        return ['ok' => false, 'error' => $error, 'message' => $message];
    }
}
