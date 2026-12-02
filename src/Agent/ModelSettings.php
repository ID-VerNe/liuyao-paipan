<?php

namespace LiuYao\Agent;

/**
 * 模型配置解析（LlmProxy 与 LiuyaoAgent 共用同一套查找链）。
 *
 * 查找顺序，第一个存在的文件生效（不合并多个文件的内容）：
 *   1. 环境变量 `LIUYAO_CONFIG_FILE` 指向的文件（推荐：主机面板里设绝对路径）
 *   2. Web 根目录的上一级 `agent-config.local.php`
 *   3. Web 根目录内的 `agent-config.local.php`（兜底，不推荐）
 *
 * 单个键的取值顺序：环境变量 → 配置文件 → 内置默认值。
 * 运行期由请求传入的配置一律不参与——旧 `agent.php` 就是靠这个把网关换掉的。
 *
 * 配置文件约定：纯 `return [...];`，不要有顶层副作用（`echo`、写文件、改环境变量）。
 * 同一请求里 `LlmProxy` 与 `LiuyaoAgent` 各会 `include` 一次，副作用会被执行两遍。
 */
final class ModelSettings
{
    public const DEFAULT_BASE_URL = 'https://silicon.yuuverne.site/magpie/v1';
    public const DEFAULT_MODEL = 'coarena/gpt-6-luna';
    public const DEFAULT_REASONING = 'max';
    public const DEFAULT_TEMPERATURE = 0.3;

    /** 实际生效的配置文件路径；没有则返回空串 */
    public static function configFile(string $root): string
    {
        foreach (self::candidates($root) as $file) {
            if ($file !== '' && is_file($file)) {
                return $file;
            }
        }
        return '';
    }

    /** @return array<string, mixed> */
    public static function load(string $root): array
    {
        $local = [];
        $file = self::configFile($root);
        if ($file !== '') {
            $tmp = include $file;
            if (is_array($tmp)) {
                $local = $tmp;
            }
        }

        $pick = static function (array $values): string {
            foreach ($values as $v) {
                if ($v !== null && trim((string)$v) !== '') {
                    return (string)$v;
                }
            }
            return '';
        };

        return [
            'base_url' => $pick([
                getenv('LIUYAO_LLM_BASE') ?: null,
                $local['base_url'] ?? null,
                self::DEFAULT_BASE_URL,
            ]),
            'model' => $pick([
                getenv('LIUYAO_LLM_MODEL') ?: null,
                $local['model'] ?? null,
                self::DEFAULT_MODEL,
            ]),
            'api_key' => $pick([
                getenv('LIUYAO_LLM_KEY') ?: null,
                $local['api_key'] ?? null,
            ]),
            'reasoning_effort' => $pick([
                getenv('LIUYAO_LLM_REASONING') ?: null,
                $local['reasoning_effort'] ?? null,
                self::DEFAULT_REASONING,
            ]),
            'temperature' => isset($local['temperature']) && is_numeric($local['temperature'])
                ? (float)$local['temperature']
                : self::DEFAULT_TEMPERATURE,
            // 0 = 交给服务端默认上限（LlmProxy: 4096，硬顶 8192）
            'max_tokens' => isset($local['max_tokens']) && is_numeric($local['max_tokens'])
                ? (int)$local['max_tokens']
                : 0,
            'ca_bundle' => $pick([
                getenv('LIUYAO_CA_BUNDLE') ?: null,
                $local['ca_bundle'] ?? null,
                $root . '/certs/cacert.pem',
            ]),
            'config_file' => $file,
        ];
    }

    /** @return string[] */
    private static function candidates(string $root): array
    {
        $env = getenv('LIUYAO_CONFIG_FILE');
        return [
            ($env === false || trim($env) === '') ? '' : trim($env),
            dirname($root) . DIRECTORY_SEPARATOR . 'agent-config.local.php',
            $root . DIRECTORY_SEPARATOR . 'agent-config.local.php',
        ];
    }
}
