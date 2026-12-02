<?php

namespace LiuYao\Security;

/**
 * 安全运行数据的落盘位置与原子读写。
 *
 * 会话、配额与令牌签名密钥一律放在 Web 根目录之外：
 *   LIUYAO_SEC_DIR 或 sys_get_temp_dir()/liuyao-sec
 * 这样即使虚拟主机的 .htaccess / WAF 规则失效，也读不到这些文件。
 */
class Storage
{
    /** 安全数据根目录（自动创建，权限 0700） */
    public static function dataDir(): string
    {
        $env = getenv('LIUYAO_SEC_DIR');
        if (is_string($env) && trim($env) !== '') {
            $dir = rtrim(trim($env), '/\\');
        } else {
            $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'liuyao-sec';
        }

        // 防止把会话/配额/密钥写进 Web 根目录（F3 的同类问题）。
        // 用词法路径比对，目录尚不存在时也能拦住。
        $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? (string)$_SERVER['DOCUMENT_ROOT'] : '';
        if ($docRoot !== '' && is_dir($docRoot)) {
            $full = self::normalizePath(self::absolutePath($dir));
            $root = rtrim(self::normalizePath(self::absolutePath($docRoot)), '/');
            if ($root !== '' && ($full === $root || str_starts_with($full, $root . '/'))) {
                throw new \RuntimeException('安全数据目录不能位于 Web 根目录内');
            }
        }

        self::ensureDir($dir);
        return $dir;
    }

    /** 相对路径按当前工作目录补全 */
    private static function absolutePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '') {
            return '';
        }
        $isAbsolute = str_starts_with($path, '/') || (bool)preg_match('#^[A-Za-z]:/#', $path);
        if ($isAbsolute) {
            return $path;
        }
        $cwd = str_replace('\\', '/', (string)getcwd());
        return rtrim($cwd, '/') . '/' . $path;
    }

    /** 词法归一：消掉 `.`、`..` 与重复分隔符，不依赖路径是否存在 */
    private static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }
        return '/' . implode('/', $parts);
    }

    public static function ensureDir(string $dir): string
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    public static function readJson(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** 原子写：临时文件 + rename，权限 0600 */
    public static function writeJson(string $file, array $data): bool
    {
        self::ensureDir(dirname($file));
        $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) {
            return false;
        }
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $payload, LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /**
     * 加锁读改写，返回修改后的数据；文件不存在时从空数组开始。
     * 打开或加锁失败返回 null（调用方必须按失败处理，不能当成“空数据放行”）。
     *
     * @param callable(array): array $mutator
     * @param bool $failOnCorrupt 文件存在但 JSON 坏了时返回 null（计数器必须这样，
     *                            否则坏文件会被当成“清零重来”，等于限流后门）
     */
    public static function updateJson(string $file, callable $mutator, bool $failOnCorrupt = false): ?array
    {
        self::ensureDir(dirname($file));
        $handle = @fopen($file, 'c+');
        if (!$handle) {
            return null;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return null;
            }
            $raw = stream_get_contents($handle);
            $data = null;
            if (is_string($raw) && trim($raw) !== '') {
                $data = json_decode($raw, true);
                if (!is_array($data) && $failOnCorrupt) {
                    return null;
                }
            }
            if (!is_array($data)) {
                $data = [];
            }
            $data = $mutator($data);
            $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, is_string($payload) ? $payload : '{}');
            fflush($handle);
            @chmod($file, 0600);
            return $data;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * 读取或生成令牌签名密钥（32 字节随机数的 hex 表示）。
     *
     * 优先使用环境变量 LIUYAO_SESSION_SECRET；否则写到数据目录。
     * 用独立锁文件保证并发下只生成一次，避免多进程各持一把密钥。
     */
    public static function secretKey(): string
    {
        $env = getenv('LIUYAO_SESSION_SECRET');
        if (is_string($env) && trim($env) !== '') {
            if (strlen(trim($env)) < 32) {
                throw new \RuntimeException('LIUYAO_SESSION_SECRET 至少需要 32 个字符');
            }
            return trim($env);
        }

        $file = self::dataDir() . DIRECTORY_SEPARATOR . 'session-secret.key';
        $raw = is_file($file) ? trim((string)@file_get_contents($file)) : '';
        if (strlen($raw) >= 64) {
            return $raw;
        }

        $lock = @fopen($file . '.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            $raw = is_file($file) ? trim((string)@file_get_contents($file)) : '';
            if (strlen($raw) < 64) {
                $raw = bin2hex(random_bytes(32));
                @file_put_contents($file, $raw, LOCK_EX);
                @chmod($file, 0600);
            }
            return $raw;
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }
}
