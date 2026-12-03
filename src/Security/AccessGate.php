<?php

namespace LiuYao\Security;

/**
 * 访问口令（#71）：进站输一次，对了才解锁「解卦」，不对就只剩基础排盘。
 *
 * 为什么不是账号体系：站点没有用户、没有数据库里的账号表，也不该为此引入注册/找回流程。
 * 口令只是「自己人 / 路人」的分界，用一个可分发、可吊销、可换的共享秘密表达最省事。
 *
 * 分工：
 *   - 口令哈希放配置（`access_passwords`，标签 => password_hash），在 Web 根之外；
 *   - 校验通过后签发**不透明票据**（HMAC 签名，客户端存 localStorage，请求带 header）。
 *     票据不写 Cookie：Cookie 会随任意同源请求自动发送，等于给 CSRF 留了一个后门；
 *     header 只有在我们的代码里显式添加，跨站表单带不出来。
 *   - 票据里只有 label 与过期时间，没有口令本身，也没有口令哈希。
 *
 * 票据格式：`v1.<base64url(payload)>.<base64url(hmac-sha256)>`
 * payload：{"v":1,"sub":<标签>,"iat":<签发时间>,"exp":<过期时间>}
 * 签名域与 `TokenService` 的会话令牌**显式分开**（`unlock.v1.` 前缀），
 * 否则两张不同类型的票会互相验证通过。
 *
 * 失败处理（站长选择「严格锁定」）：
 *   - 同一 IP 累计 5 次错误 → 锁 1 小时，锁定期内连正确的口令也拒绝；
 *   - 每次失败固定延时 250ms，抬高脚本爆破速率；
 *   - **不按全站计数锁定**：线上 `X-Forwarded-For` 可伪造（#62），全站计数器会被
 *     一个人刷满，把站长自己永久锁在门外——那是 DoS，不是防护。
 *     代价是对方换 IP 就能接着试，所以口令本身的长度比锁定策略更重要，
 *     写口令的工具（`tools/hash-password.php`）因此强制至少 12 位。
 */
final class AccessGate
{
    /** 默认 30 天：站长自己用不该天天重输 */
    public const DEFAULT_TTL = 2592000;
    /** 同一 IP 连续失败多少次上锁 */
    public const FAIL_LIMIT = 5;
    /** 计数窗口（秒）：超过这个时间的旧失败不再累计 */
    public const FAIL_WINDOW = 900;
    /** 锁定时长（秒） */
    public const LOCK_TTL = 3600;
    /** 每次失败固定延时，抬高爆破成本（微秒） */
    private const FAIL_DELAY_US = 250000;
    /** 票据签名域，和会话令牌分开 */
    private const DOMAIN = 'unlock.v1.';
    /** 请求头：客户端把票据放这里 */
    public const HEADER = 'HTTP_X_LIUYAO_UNLOCK';

    /** @var array<string, string> 标签 => 口令哈希 */
    private array $passwords;
    private string $secret;
    private int $ttl;
    private string $failFile;

    /**
     * @param array<string, string>|null $passwords 传 null 时从环境变量 / 配置文件读
     */
    public function __construct(
        ?array $passwords = null,
        ?string $secret = null,
        ?int $ttl = null,
        ?string $failFile = null
    ) {
        // 显式传入的映射也要过一遍 normalize：测试会这样注入，
        // 而「明文值当哈希」这种错不该因为入口不同就漏过去。
        $this->passwords = self::normalize($passwords ?? self::loadPasswords());
        $this->secret = $secret ?? Storage::secretKey();
        $this->ttl = max(60, $ttl ?? self::ttlFromEnv());
        $this->failFile = $failFile ?? (Storage::dataDir() . DIRECTORY_SEPARATOR . 'access-fail.json');
    }

    /**
     * 口令来源：环境变量 `LIUYAO_ACCESS_PASSWORDS`（JSON 对象）优先，其次配置文件
     * 的 `access_passwords` 键。两者都没有 → 门是关的（不做限制），保证升级不炸站。
     *
     * @return array<string, string>
     */
    public static function loadPasswords(?string $root = null): array
    {
        $raw = getenv('LIUYAO_ACCESS_PASSWORDS');
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return self::normalize(is_array($decoded) ? $decoded : []);
        }

        // 复用同一套配置文件查找链（LIUYAO_CONFIG_FILE → 上级目录 → Web 根），
        // 口令与模型 key 因此永远待在同一个「Web 根之外」的位置。
        $file = \LiuYao\Agent\ModelSettings::configFile($root ?? dirname(__DIR__, 2));
        if ($file !== '') {
            $cfg = include $file;
            if (is_array($cfg) && isset($cfg['access_passwords']) && is_array($cfg['access_passwords'])) {
                return self::normalize($cfg['access_passwords']);
            }
        }
        return [];
    }

    /**
     * 只收「看起来是哈希」的值：明文口令会被这里静默丢掉，
     * 免得有人把 `'me' => 'abc123'` 当成哈希写进配置还以为生效了。
     *
     * @param array<mixed> $map
     * @return array<string, string>
     */
    private static function normalize(array $map): array
    {
        $out = [];
        foreach ($map as $label => $hash) {
            if (!is_string($label) || !is_string($hash)) {
                continue;
            }
            $label = trim($label);
            $hash = trim($hash);
            if ($label === '' || strlen($hash) < 20) {
                self::warnDropped($label, 'too-short');
                continue;
            }
            if (!self::looksLikeHash($hash)) {
                self::warnDropped($label, 'not-a-hash');
                continue;
            }
            $out[$label] = $hash;
        }
        return $out;
    }

    /**
     * 是不是一个 `password_verify` 真能处理的哈希。
     *
     * **不能用 `password_get_info()['algo'] === 0` 判**：PHP 8 起 `algo` 变成字符串
     * （`'2y'` / `'argon2id'`），`(int)'argon2id'` 是 0——argon2 哈希会被判成"不是哈希"
     * 直接丢掉，`enabled()` 于是返回 false，**整个口令门静默变成不设防**。
     * 同一个坑还有 `$2b$`（Node/non-PHP 工具生成，`password_verify` 能验过，
     * 但 `password_get_info()` 报 `algoName=unknown`）。所以这里先看 `algoName`，
     * 不认识的再按前缀白名单兜一层。
     */
    private static function looksLikeHash(string $hash): bool
    {
        $info = password_get_info($hash);
        if ((string)($info['algoName'] ?? 'unknown') !== 'unknown') {
            return true;
        }
        return preg_match('/^\$(2[abxy]|argon2(i|id|d))\$\d{1,2}\$[A-Za-z0-9+\/=.,$]+$/', $hash) === 1;
    }

    /**
     * 配了口令却被丢掉时必须留下痕迹：静默过滤等于"以为上了锁，其实没有"。
     */
    private static function warnDropped(string $label, string $reason): void
    {
        error_log(sprintf('liuyao gate: access_passwords[%s] 被忽略（%s）', $label, $reason));
    }

    private static function ttlFromEnv(): int
    {
        $env = getenv('LIUYAO_UNLOCK_TTL');
        if (is_string($env) && trim($env) !== '' && ctype_digit(trim($env))) {
            return (int)trim($env);
        }
        return self::DEFAULT_TTL;
    }

    /**
     * 本站有没有配口令——只读配置，不碰密钥/数据目录。
     * `?action=health` 这种无名额、无令牌的端点用它回答，免得为了一个布尔值
     * 去 `Storage::secretKey()`（文件读 + 可能的 flock/创建）。
     */
    public static function configured(?string $root = null): bool
    {
        return self::normalize(self::loadPasswords($root)) !== [];
    }

    /** 有没有配口令：没配就不限制（老部署升级后行为不变） */
    public function enabled(): bool
    {
        return $this->passwords !== [];
    }

    public function ttl(): int
    {
        return $this->ttl;
    }

    /** @return list<string> 用于日志/诊断，不含任何口令材料 */
    public function labels(): array
    {
        return array_keys($this->passwords);
    }

    /**
     * 校验口令。**不提前 break**：命中后继续跑完，避免用响应时间区分
     * 「第一个标签就对」和「最后一个标签才对」。
     */
    public function checkPassword(string $password): ?string
    {
        $matched = null;
        foreach ($this->passwords as $label => $hash) {
            if (password_verify($password, $hash)) {
                $matched = $label;
            }
        }
        return $matched;
    }

    /**
     * 签发票据。
     *
     * @return array{ticket: string, expires_at: int, ttl: int, label: string}
     */
    public function issue(string $label): array
    {
        $now = time();
        // 带上 k = 当前哈希的指纹：这一条是「换口令 = 吊销旧票据」的唯一依据。
        // 只核标签存在性是不够的——站长换哈希时标签往往不变（还是 'me'），
        // 旧票据会继续有效 30 天，而那正是最需要吊销的时刻（口令泄露给过别人）。
        $payload = [
            'v' => 1,
            'sub' => $label,
            'k' => self::keyId($this->passwords[$label] ?? ''),
            'iat' => $now,
            'exp' => $now + $this->ttl,
        ];
        $encoded = TokenService::b64UrlEncode((string)json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = hash_hmac('sha256', self::DOMAIN . $encoded, $this->secret, true);

        return [
            'ticket' => 'v1.' . $encoded . '.' . TokenService::b64UrlEncode($sig),
            'expires_at' => $payload['exp'],
            'ttl' => $this->ttl,
            'label' => $label,
        ];
    }

    /**
     * 校验票据。票据里的标签必须**仍然存在**于当前配置：
     * 换掉/删掉某个口令后，用它签出的旧票据要立刻失效，否则「吊销」只是心理安慰。
     *
     * @return array{ok: bool, label?: string, exp?: int, error?: string}
     */
    public function verify(string $ticket): array
    {
        $ticket = trim($ticket);
        $parts = explode('.', $ticket);
        if (count($parts) !== 3 || $parts[0] !== 'v1' || $parts[1] === '' || $parts[2] === '') {
            return ['ok' => false, 'error' => 'BAD_TICKET'];
        }

        $expected = hash_hmac('sha256', self::DOMAIN . $parts[1], $this->secret, true);
        $actual = TokenService::b64UrlDecode($parts[2]);
        if ($actual === null || !hash_equals($expected, $actual)) {
            return ['ok' => false, 'error' => 'BAD_SIGNATURE'];
        }

        $decoded = TokenService::b64UrlDecode($parts[1]);
        $payload = $decoded === null ? null : json_decode($decoded, true);
        if (!is_array($payload)) {
            return ['ok' => false, 'error' => 'BAD_TICKET'];
        }

        $version = (int)($payload['v'] ?? 0);
        $label = (string)($payload['sub'] ?? '');
        $iat = (int)($payload['iat'] ?? 0);
        $exp = (int)($payload['exp'] ?? 0);
        if ($version !== 1 || $label === '' || $exp <= 0) {
            return ['ok' => false, 'error' => 'BAD_TICKET'];
        }
        if ($iat > time() + 60) {
            return ['ok' => false, 'error' => 'BAD_TICKET'];
        }
        if ($exp <= time()) {
            return ['ok' => false, 'error' => 'TICKET_EXPIRED'];
        }
        if (!isset($this->passwords[$label])) {
            return ['ok' => false, 'error' => 'TICKET_REVOKED'];
        }
        // 标签还在但哈希换了（= 换口令）：旧票据同样作废
        if (!hash_equals(self::keyId($this->passwords[$label]), (string)($payload['k'] ?? ''))) {
            return ['ok' => false, 'error' => 'TICKET_REVOKED'];
        }

        return ['ok' => true, 'label' => $label, 'exp' => $exp];
    }

    /**
     * 口令哈希的短指纹，写进票据的 `k` 字段。
     *
     * 不直接放哈希：票据在浏览器里可读，没必要把口令材料摊给拿到票据的人。
     * 16 位十六进制足够区分"同一标签下的不同口令"，也不是可逆线索。
     */
    private static function keyId(string $hash): string
    {
        return substr(hash('sha256', 'unlock.key.' . $hash), 0, 16);
    }

    /**
     * 从请求头取票据并校验。没配口令时直接放行。
     *
     * @return array{ok: bool, label?: string, error?: string}
     */
    public function read(array $server): array
    {
        if (!$this->enabled()) {
            // 注意这个分支不是"认证通过"，只是"本站没有门"。
            // 用 open 标记而不是塞一个假标签，免得下一个调用方把它当成已解锁的用户。
            return ['ok' => true, 'open' => true];
        }
        $header = $server[self::HEADER] ?? '';
        if (!is_string($header) || trim($header) === '') {
            return ['ok' => false, 'error' => 'LOCKED'];
        }
        return $this->verify($header);
    }

    /**
     * 一次完整的「尝试解锁」：先看锁，再验口令，最后记失败。
     *
     * @return array{ok: bool, ticket?: string, expires_at?: int, ttl?: int, label?: string, error?: string, status?: int, retry_after?: int}
     */
    public function attempt(string $password, string $ip): array
    {
        if (!$this->enabled()) {
            // 没配口令时不该还有入口；这里当配置错误处理，别把「谁都能解」当成通过
            return ['ok' => false, 'error' => 'NOT_CONFIGURED', 'status' => 503];
        }

        $locked = $this->lockedFor($ip);
        if ($locked > 0) {
            return ['ok' => false, 'error' => 'LOCKED', 'status' => 429, 'retry_after' => $locked];
        }

        $label = $this->checkPassword($password);
        if ($label === null) {
            // 先记再睡：被客户端 abort 也不能让这次失败不计数（否则延时成了免费的重试窗口）。
            // 延时只在前几次失败时加——继续试下去很快就撞锁定，没必要每次都占着 worker。
            $failures = $this->registerFailure($ip);
            if ($failures <= 3) {
                usleep(self::FAIL_DELAY_US);
            }
            return ['ok' => false, 'error' => 'BAD_PASSWORD', 'status' => 403];
        }

        $this->clearFailures($ip);
        $issued = $this->issue($label);
        return ['ok' => true] + $issued;
    }

    /** 剩余锁定秒数；0 表示没锁 */
    public function lockedFor(string $ip): int
    {
        $state = $this->failState($ip);
        $until = (int)($state['until'] ?? 0);
        return $until > time() ? $until - time() : 0;
    }

    /** @return array{n?: int, start?: int, until?: int} */
    private function failState(string $ip): array
    {
        $all = Storage::readJson($this->failFile);
        if ($all === null && is_file($this->failFile)) {
            // 文件在但读不出来（截断/坏 JSON）：留着它只会让每次失败都写不进去，
            // 锁定永久失效。删掉重建，并把这件事记下来。
            error_log('liuyao gate: access-fail.json 损坏，已删除重建');
            @unlink($this->failFile);
            return [];
        }
        $entry = is_array($all) ? ($all[self::key($ip)] ?? null) : null;
        return is_array($entry) ? $entry : [];
    }

    /**
     * 记一次失败，返回窗口内的累计次数。
     *
     * 写盘失败时日志里必须留痕：`Storage::updateJson` 返回 null 表示计数没落盘，
     * 如果没人管，反复失败也不会触发锁定——门看起来还在，其实已经形同虚设。
     */
    private function registerFailure(string $ip): int
    {
        $key = self::key($ip);
        $now = time();
        $result = Storage::updateJson($this->failFile, static function (array $data) use ($key, $now): array {
            $entry = is_array($data[$key] ?? null) ? $data[$key] : [];
            $start = (int)($entry['start'] ?? 0);
            // 窗口过期就重新计数，否则昨天的失败会一直累计到今天
            $count = ($start > 0 && $now - $start <= self::FAIL_WINDOW) ? (int)($entry['n'] ?? 0) : 0;
            if ($count === 0) {
                $start = $now;
            }
            $count++;
            $data[$key] = ['n' => $count, 'start' => $start];
            if ($count >= self::FAIL_LIMIT) {
                $data[$key]['until'] = $now + self::LOCK_TTL;
            }
            return $data;
        }, true);

        if ($result === null) {
            error_log('liuyao gate: 失败计数写盘失败，本次失败未计入锁定');
            // 不假装是第 1 次，避免调用方据此跳过延时
            return self::FAIL_LIMIT + 1;
        }
        $entry = $result[$key] ?? null;
        return is_array($entry) ? (int)($entry['n'] ?? 1) : 1;
    }

    private function clearFailures(string $ip): void
    {
        $key = self::key($ip);
        Storage::updateJson($this->failFile, static function (array $data) use ($key): array {
            unset($data[$key]);
            return $data;
        }, true);
    }

    /**
     * 计数键不存原始 IP：这个文件落在共享临时目录里，没必要把访客地址摊在磁盘上。
     */
    private static function key(string $ip): string
    {
        return 'ip-' . hash('sha256', $ip);
    }
}
