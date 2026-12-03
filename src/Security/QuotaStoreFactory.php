<?php

namespace LiuYao\Security;

/**
 * 选择配额存储后端（LIUYAO_QUOTA_BACKEND）。
 *
 * 默认 auto：能用 SQLite 就用，用不了（缺扩展、目录不可写、建库失败）就退回 JSON 文件。
 * 退回时必须留日志——静默降级会让"已经换掉 fopen 抖动"这个前提悄悄失效，出问题时
 * 无从判断线上到底跑的哪一套。
 *
 * 显式 sqlite 不降级：运维既然写了 sqlite，打不开就是环境/配置问题，宁可启动失败
 * （RuntimeException），也不能让它以为在用库、其实还在写文件。
 */
final class QuotaStoreFactory
{
    public static function create(string $dir): QuotaStore
    {
        $mode = strtolower(trim((string)getenv('LIUYAO_QUOTA_BACKEND')));
        if ($mode === '') {
            $mode = 'auto';
        }

        if ($mode === 'file') {
            return new JsonQuotaStore($dir);
        }
        if ($mode === 'sqlite') {
            return new SqliteQuotaStore($dir . DIRECTORY_SEPARATOR . 'quota.sqlite');
        }
        if ($mode !== 'auto') {
            // 拼错的值不能变成"第三套后端"：按 auto 走，但要说出来
            error_log('liuyao: 无法识别的 LIUYAO_QUOTA_BACKEND=' . $mode . '，按 auto 处理');
        }

        if (!extension_loaded('pdo_sqlite')) {
            error_log('liuyao: 配额存储降级为 JSON 文件：未安装 pdo_sqlite 扩展');
            return new JsonQuotaStore($dir);
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            error_log('liuyao: 配额存储降级为 JSON 文件：目录不可写（' . $dir . '）');
            return new JsonQuotaStore($dir);
        }

        try {
            return new SqliteQuotaStore($dir . DIRECTORY_SEPARATOR . 'quota.sqlite');
        } catch (\Throwable $e) {
            error_log('liuyao: 配额存储降级为 JSON 文件：' . $e->getMessage());
            return new JsonQuotaStore($dir);
        }
    }
}
