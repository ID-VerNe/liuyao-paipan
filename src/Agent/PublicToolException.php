<?php

namespace LiuYao\Agent;

/**
 * 可以安全回给模型（和前端）的工具异常。
 *
 * 工具层抛异常时，只有“模型能据此自我纠正”的信息才允许进信封：错误码、安全文案、
 * 是否可重试、下一步建议。文件路径、SQL/堆栈、上游原文一律只进 error_log。
 *
 * 未知异常仍然走 TOOL_FAILED，不在这里登记。
 */
final class PublicToolException extends \RuntimeException
{
    /**
     * 错误目录：code => [安全文案, retryable, suggested]
     * 文案里不允许出现命令、绝对路径、类名、上游返回原文。
     */
    private const CATALOG = [
        'NO_CHART'          => ['当前还没有排盘结果，请先起卦', false, ['cast_chart']],
        'INVALID_COINS'     => ['爻值不合法：需要 6 个 6/7/8/9 的整数', false, ['cast_chart']],
        'KB_NOT_BUILT'      => ['知识库尚未就绪，暂时不能检索原文，可先查基础规则', false, ['lookup_rule']],
        'BAD_SECTION'       => ['不支持的取数分区，请用 all 或单个允许的分区名', false, ['get_facts']],
        'BAD_REFERENCE'     => ['需要 chunk_id 才能展开原文', false, ['search_references']],
        'REFERENCE_FORBIDDEN' => ['该片段不在本会话的检索结果内，请先检索', false, ['search_references']],
        'REFERENCE_NOT_FOUND' => ['没有这个片段，请先检索', false, ['search_references']],
        'REFERENCE_BUDGET'  => ['本会话的原文引用额度已用尽，请基于已取到的原文作答', false, ['lookup_rule']],
    ];

    public readonly string $errorCode;
    public readonly string $safeMessage;
    public readonly bool $retryable;
    /** @var string[] */
    public readonly array $suggested;

    /**
     * @param string[] $suggested 覆盖目录里的建议（一般不用）
     */
    public function __construct(string $errorCode, string $internalDetail = '', array $suggested = [])
    {
        $known = isset(self::CATALOG[$errorCode]);
        $entry = $known ? self::CATALOG[$errorCode] : ['工具执行失败', true, []];
        $this->errorCode = $known ? $errorCode : 'TOOL_FAILED';
        $this->safeMessage = $entry[0];
        $this->retryable = (bool)$entry[1];
        // 未登记的 code 不允许携带调用方给的 suggested：目录是白名单，未知就不给建议
        $this->suggested = $known ? ($suggested ?: $entry[2]) : [];
        // 父类 message 只用于日志，绝不进信封
        parent::__construct($internalDetail !== '' ? $internalDetail : $this->safeMessage);
    }

    public static function noChart(string $detail = ''): self
    {
        return new self('NO_CHART', $detail);
    }

    public static function invalidCoins(string $detail = ''): self
    {
        return new self('INVALID_COINS', $detail);
    }

    public static function referenceBudget(string $detail = ''): self
    {
        return new self('REFERENCE_BUDGET', $detail);
    }

    public static function kbNotBuilt(string $detail = ''): self
    {
        return new self('KB_NOT_BUILT', $detail);
    }

    public function isKnown(): bool
    {
        return isset(self::CATALOG[$this->errorCode]);
    }
}
