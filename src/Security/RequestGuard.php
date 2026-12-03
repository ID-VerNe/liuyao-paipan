<?php

namespace LiuYao\Security;

/**
 * 请求认证与令牌签发的门面。
 *
 * 令牌从 X-Liuyao-Token 头（优先）或 Authorization: Bearer 读取；
 * 验签通过后还要校验服务端会话的 IP / UA 绑定与过期时间。
 */
class RequestGuard
{
    private TokenService $tokens;
    private SessionStore $sessions;
    private Quota $quota;

    public function __construct(?TokenService $tokens = null, ?SessionStore $sessions = null, ?Quota $quota = null)
    {
        $this->tokens = $tokens ?: new TokenService();
        $this->sessions = $sessions ?: new SessionStore(null, $this->tokens->ttl());
        $this->quota = $quota ?: new Quota();
    }

    public function tokens(): TokenService
    {
        return $this->tokens;
    }

    public function sessions(): SessionStore
    {
        return $this->sessions;
    }

    public function quota(): Quota
    {
        return $this->quota;
    }

    public static function headerToken(array $server): string
    {
        $direct = $server['HTTP_X_LIUYAO_TOKEN'] ?? '';
        if (is_string($direct) && trim($direct) !== '') {
            return trim($direct);
        }
        $auth = $server['HTTP_AUTHORIZATION'] ?? '';
        if (is_string($auth) && preg_match('/^Bearer\s+(\S+)$/i', trim($auth), $m)) {
            return $m[1];
        }
        return '';
    }

    /**
     * @return array{ok: bool, sid?: int, session?: array, exp?: int, error?: string}
     */
    public function authenticate(array $server): array
    {
        $token = self::headerToken($server);
        if ($token === '') {
            return ['ok' => false, 'error' => 'UNAUTHORIZED'];
        }

        $verified = $this->tokens->verify($token);
        if (!$verified['ok']) {
            return ['ok' => false, 'error' => $verified['error'] ?? 'UNAUTHORIZED'];
        }

        // IP 绑定取真实客户端 IP：否则反代后面所有会话都是同一个"IP"，绑定等于没有
        $ip = ClientIp::ip($server);
        $ua = (string)($server['HTTP_USER_AGENT'] ?? '');
        $touch = $this->sessions->touch((int)$verified['sid'], $ip, $ua);
        if (!$touch['ok']) {
            return ['ok' => false, 'error' => $touch['error'] ?? 'UNAUTHORIZED'];
        }

        return [
            'ok' => true,
            'sid' => (int)$verified['sid'],
            'session' => $touch['session'],
            'exp' => (int)$verified['exp'],
        ];
    }

    /**
     * 签发令牌：已有合法令牌时沿用同一 session 续签（保留配额与引用记录），
     * 否则按 IP 限频新建 session。
     *
     * @return array{ok: bool, token?: string, expires_at?: int, ttl?: int, sid?: int, error?: string, status?: int}
     */
    public function issue(array $server): array
    {
        $ip = ClientIp::ip($server);
        $ua = (string)($server['HTTP_USER_AGENT'] ?? '');

        $existing = $this->authenticate($server);
        if ($existing['ok']) {
            $sid = (int)$existing['sid'];
            $extended = $this->sessions->extend($sid, $this->tokens->ttl());
            if ($extended === null) {
                return ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE', 'status' => 503];
            }
            $expiresAt = (int)($extended['expires_at'] ?? $existing['exp']);
            $ttl = max(1, $expiresAt - time());
            $issued = $this->tokens->issue($sid, $ttl);
            return [
                'ok' => true,
                'sid' => $sid,
                'token' => $issued['token'],
                'expires_at' => $issued['expires_at'],
                'ttl' => $issued['ttl'],
            ];
        }

        // 带了令牌但无效：明确报错，让客户端丢掉旧令牌后重新无令牌换取，
        // 免得一个过期/被篡改的令牌被静默当成“新会话”。
        if (self::headerToken($server) !== '') {
            return ['ok' => false, 'error' => $existing['error'] ?? 'UNAUTHORIZED', 'status' => 401];
        }

        $mint = $this->quota->consumeMint($ip);
        if (!$mint['ok']) {
            $status = ($mint['error'] ?? '') === 'STORAGE_UNAVAILABLE' ? 503 : 429;
            return ['ok' => false, 'error' => $mint['error'] ?? 'RATE_LIMITED', 'status' => $status];
        }

        $session = $this->sessions->create($ip, $ua);
        if ($session === null) {
            return ['ok' => false, 'error' => 'STORAGE_UNAVAILABLE', 'status' => 503];
        }
        $ttl = max(1, (int)$session['expires_at'] - time());
        $issued = $this->tokens->issue((int)$session['id'], $ttl);
        return [
            'ok' => true,
            'sid' => (int)$session['id'],
            'token' => $issued['token'],
            'expires_at' => $issued['expires_at'],
            'ttl' => $issued['ttl'],
        ];
    }
}
