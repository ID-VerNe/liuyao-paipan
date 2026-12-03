<?php

declare(strict_types=1);

namespace LiuYao\Security;

/**
 * 取"真实客户端 IP"的唯一入口。
 *
 * 为什么不能直接读 REMOTE_ADDR：线上是 openresty → Apache 两层，到 PHP 时
 * REMOTE_ADDR 是前置代理的地址（通常是 127.0.0.1）。如果代理没把真实 IP 传下来，
 * 所有"按 IP"的限额会塌缩成一个全站共享桶——签发 30/小时、请求 60/小时、
 * 令牌的 IP 绑定也会失效（同一个"IP"下所有会话互通）。见 issue #46。
 *
 * 但反过来，**无条件相信 X-Real-IP / X-Forwarded-For 更糟**：这两个头客户端能自己写，
 * 等于给每个人发一个"换 IP"按钮。所以策略是：只有 `REMOTE_ADDR` 落在可信代理列表里，
 * 才采用它给的头；否则一律用 REMOTE_ADDR。
 *
 * 还有一层：**"可信代理"不等于"代理配对了"**。nginx 默认会把客户端自带的请求头原样
 * 转发给上游，如果那一层没写 `proxy_set_header X-Real-IP $remote_addr;`，客户端伪造的
 * X-Real-IP 就会原封不动到达 PHP。单看一个头是分不出"代理写的"和"客户端写的"的，
 * 所以这里让两个头**互相校验**：都在却指向不同 IP 时（说明必有一层漏覆盖），
 * 两个都不用、退回 REMOTE_ADDR，并把 source 标成 `conflict`。
 * 代价是退化成单桶，收益是不会变成"每个访客自选 IP"——后者不可观测，前者一眼能看出来。
 *
 * **但互校有前提，而且这个前提代码验证不了**：只有"另一个头确实被代理覆盖过"时，
 * 互不相等才能推出"有一层漏配"。如果代理**一行 `proxy_set_header` 都没写**，两个头都是
 * 客户端原样透传的，客户端只发其中一个就会被采信（`source=real_ip` / `x_forwarded_for`），
 * 互校根本不触发——那种形态下仍然等于给每个人一个"换 IP 按钮"。
 * 准确的说法是：互校把**半配置**（只覆盖了一个头）从"可绕过"降级成"退化为单桶"，
 * **不能**把"完全没配"也救回来。部署侧必须至少按模板把这两个头都覆盖掉，见
 * `deploy/DEPLOY.md` 7.1。
 *
 * 配置：环境变量 `LIUYAO_TRUSTED_PROXIES`，逗号分隔，支持 IP 与 CIDR。
 *   - 不设：默认只信回环（127.0.0.1 / ::1），对应"代理和 Apache 在同一台机器"这种形态；
 *   - 设成空串：谁都不信，等价于"只看 REMOTE_ADDR"（代理在别的机器且不想开信任时用）；
 *   - 设成 `127.0.0.1,10.0.0.0/8`：额外信任内网段。
 */
final class ClientIp
{
    /** 不配置时的默认值：只信本机回环，别的机器伪造不了回环源地址。 */
    public const DEFAULT_TRUSTED = '127.0.0.1,::1';

    /**
     * @param array<string,mixed> $server 通常就是 $_SERVER
     * @return array{ip: string, source: string} source: remote / real_ip / x_forwarded_for / fallback / conflict
     */
    public static function from(array $server, ?string $trustedSpec = null): array
    {
        $remote = self::clean((string)($server['REMOTE_ADDR'] ?? ''));
        if ($remote === '') {
            return ['ip' => 'unknown', 'source' => 'remote'];
        }

        $spec = $trustedSpec ?? self::config();
        if (!self::isTrusted($remote, $spec)) {
            return ['ip' => $remote, 'source' => 'remote'];
        }

        $rawReal = trim((string)($server['HTTP_X_REAL_IP'] ?? ''));
        $rawXff = trim((string)($server['HTTP_X_FORWARDED_FOR'] ?? ''));
        $real = self::clean($rawReal);
        $xff = self::xffClient($rawXff, $spec);

        // 两个头都在、却指向不同的 IP：说明有一层代理没按模板覆盖它该覆盖的那个头，
        // 客户端自己写的那个头漏到了后端（或者中间还有一跳可信代理没加进
        // LIUYAO_TRUSTED_PROXIES）。此时两个值都不可信——退回 REMOTE_ADDR。
        // 后果是"退化成单桶"（可观测：source=conflict），而不是"每个访客自选 IP"
        // （不可观测：攻击者拿到的是一个他自己挑的、看起来完全合法的 IP）。
        //
        // 注意这个分支只在**两头都存在**时才有机会触发：代理完全不覆盖时，客户端
        // 只发一个头就能走下面的 real_ip / x_forwarded_for 分支，这里帮不上忙。
        if ($real !== '' && $xff !== '' && $real !== $xff) {
            return ['ip' => $remote, 'source' => 'conflict'];
        }

        if ($real !== '') {
            return ['ip' => $real, 'source' => 'real_ip'];
        }
        if ($xff !== '') {
            return ['ip' => $xff, 'source' => 'x_forwarded_for'];
        }

        // 代理在场但没传可用的真实 IP：退回 REMOTE_ADDR，并把 source 标出来，
        // 这样 ?action=ip 能直接告诉运维"这一层没配好"。
        $hadHeader = $rawReal !== '' || $rawXff !== '';
        return ['ip' => $remote, 'source' => $hadHeader ? 'fallback' : 'remote'];
    }

    /**
     * 从 XFF 链里取"离我们最近的那一跳看到的客户端"。
     *
     * XFF 是累积链 `client, proxy1, proxy2`，从右往左找第一个不是可信代理的。
     * 左边那些是客户端自己能写进去的前缀——`$proxy_add_x_forwarded_for` 只是把真实
     * 客户端**追加**在右边，客户端伪造的部分全留在左边，所以必须从右往左读。
     *
     * 整条链都是可信代理（或没有可用值）时返回 ''。
     */
    private static function xffClient(string $xff, string $spec): string
    {
        if ($xff === '') {
            return '';
        }
        foreach (array_reverse(array_map('trim', explode(',', $xff))) as $hop) {
            $candidate = self::clean($hop);
            if ($candidate === '') {
                continue;
            }
            if (!self::isTrusted($candidate, $spec)) {
                return $candidate;
            }
        }
        return '';
    }

    /** 只取 IP，大多数调用点只需要这个。 */
    public static function ip(array $server): string
    {
        return self::from($server)['ip'];
    }

    public static function config(): string
    {
        $raw = getenv('LIUYAO_TRUSTED_PROXIES');
        return $raw === false ? self::DEFAULT_TRUSTED : (string)$raw;
    }

    /**
     * 清洗单个候选值：去掉端口（`1.2.3.4:5678`、`[::1]:80`）、方括号，并校验是合法 IP。
     * 校验不过直接当没有——宁可退回 REMOTE_ADDR，也不把一个垃圾串写进限额的键里。
     */
    public static function clean(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $value, $m)) {
            $value = $m[1];
        } elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $value, $m)) {
            $value = $m[1];
        }
        return filter_var($value, FILTER_VALIDATE_IP) === false ? '' : $value;
    }

    public static function isTrusted(string $ip, string $spec): bool
    {
        foreach (explode(',', $spec) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '/')) {
                if (self::inCidr($ip, $entry)) {
                    return true;
                }
                continue;
            }
            $clean = self::clean($entry);
            if ($clean !== '' && $clean === $ip) {
                return true;
            }
        }
        return false;
    }

    /** IPv4 / IPv6 的 CIDR 匹配；写错的前缀一律当不匹配（fail-closed）。 */
    public static function inCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bitsRaw] = array_pad(explode('/', $cidr, 2), 2, '');
        if (!is_numeric($bitsRaw)) {
            return false;
        }
        $bits = (int)$bitsRaw;
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton(trim($subnet));
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $max = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $max) {
            return false;
        }
        $wholeBytes = intdiv($bits, 8);
        $restBits = $bits % 8;
        if ($wholeBytes > 0 && strncmp($ipBin, $netBin, $wholeBytes) !== 0) {
            return false;
        }
        if ($restBits === 0) {
            return true;
        }
        $mask = 0xFF << (8 - $restBits) & 0xFF;
        return (ord($ipBin[$wholeBytes]) & $mask) === (ord($netBin[$wholeBytes]) & $mask);
    }
}
