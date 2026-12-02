<?php

namespace LiuYao\Security;

/**
 * 短时效会话令牌。
 *
 * 格式：v1.<base64url(payload)>.<base64url(hmac-sha256)>
 * payload：{"v":1,"sid":<session id>,"iat":<签发时间>,"exp":<过期时间>}
 *
 * 签名密钥只在服务端（环境变量或 Web 根之外的文件），客户端无法伪造；
 * 校验用 hash_equals，避免时序侧信道。
 */
class TokenService
{
    private string $secret;
    private int $ttl;

    public function __construct(?string $secret = null, int $ttl = 1800)
    {
        if ($secret === null || trim($secret) === '') {
            $secret = Storage::secretKey();
        }
        $this->secret = $secret;
        $this->ttl = max(60, $ttl);
    }

    public function ttl(): int
    {
        return $this->ttl;
    }

    /**
     * @return array{token: string, expires_at: int, ttl: int}
     */
    public function issue(int $sessionId, ?int $ttl = null): array
    {
        $ttl = $ttl ?? $this->ttl;
        $now = time();
        $payload = ['v' => 1, 'sid' => $sessionId, 'iat' => $now, 'exp' => $now + $ttl];
        $encoded = self::b64UrlEncode((string)json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = hash_hmac('sha256', 'v1.' . $encoded, $this->secret, true);

        return [
            'token' => 'v1.' . $encoded . '.' . self::b64UrlEncode($sig),
            'expires_at' => $payload['exp'],
            'ttl' => $ttl,
        ];
    }

    /**
     * @return array{ok: bool, sid?: int, iat?: int, exp?: int, error?: string}
     */
    public function verify(string $token): array
    {
        $token = trim($token);
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== 'v1' || $parts[1] === '' || $parts[2] === '') {
            return ['ok' => false, 'error' => 'BAD_TOKEN'];
        }

        $expected = hash_hmac('sha256', 'v1.' . $parts[1], $this->secret, true);
        $actual = self::b64UrlDecode($parts[2]);
        if ($actual === null || !hash_equals($expected, $actual)) {
            return ['ok' => false, 'error' => 'BAD_SIGNATURE'];
        }

        $decoded = self::b64UrlDecode($parts[1]);
        $payload = $decoded === null ? null : json_decode($decoded, true);
        if (!is_array($payload)) {
            return ['ok' => false, 'error' => 'BAD_TOKEN'];
        }

        $version = (int)($payload['v'] ?? 0);
        $sid = (int)($payload['sid'] ?? 0);
        $iat = (int)($payload['iat'] ?? 0);
        $exp = (int)($payload['exp'] ?? 0);
        if ($version !== 1 || $sid <= 0 || $exp <= 0) {
            return ['ok' => false, 'error' => 'BAD_TOKEN'];
        }
        if ($iat > time() + 60) {
            return ['ok' => false, 'error' => 'BAD_TOKEN'];
        }
        if ($exp <= time()) {
            return ['ok' => false, 'error' => 'TOKEN_EXPIRED'];
        }

        return ['ok' => true, 'sid' => $sid, 'iat' => $iat, 'exp' => $exp];
    }

    public static function b64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function b64UrlDecode(string $value): ?string
    {
        $value = strtr($value, '-_', '+/');
        $pad = strlen($value) % 4;
        if ($pad > 0) {
            $value .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode($value, true);
        return $raw === false ? null : $raw;
    }
}
