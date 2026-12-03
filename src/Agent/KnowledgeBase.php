<?php

namespace LiuYao\Agent;

/**
 * 参考书知识库（BM25 轻量检索）
 *
 * 索引由 tools/build-kb.mjs 生成：领域词 → chunk 倒排；正文由 tools/kb-shard.mjs
 * 拆出两份派生文件，让每次请求不必再把 5.7MB 的 chunks.json 整个解析一遍：
 *
 *   kb/index.json    倒排（约 380KB）——只有 search() 需要
 *   kb/meta.json     书目表 + 每 chunk 的 book 下标 + 术语表（约 34KB）
 *   kb/offsets.json  每 chunk 在 chunks.json 里的字节区间（约 75KB）
 *   kb/chunks.json   正文（约 5.7MB）——只在取单条正文时按偏移读出那一段
 *   kb/manifest.json 计数与构建信息（约 3KB）——stats() 只读它
 *
 * 派生文件缺失时整体回退到"整读 chunks.json"的老路径，结果不变，
 * 所以部署顺序不受约束（先传代码后传产物、或反过来都能跑）。
 */
class KnowledgeBase
{
    private string $root;

    /**
     * 进程内共享缓存，按 kb 根目录分槽。
     *
     * ToolService::searchReferences() 一次请求会 new 两个实例（先取 vocabulary 再 search），
     * 没有这层缓存就是白解析两遍 6MB。静态属性在 web 场景只在单请求内有效，
     * 正好覆盖"同请求复用"，不会像 APCu 那样带来陈旧数据的问题。
     *
     * @var array<string, array<string, array|null>>
     */
    private static array $shared = [];

    /** 真正读过多少次文件（测试用，用来断言缓存命中） */
    private static int $reads = 0;

    /** 真正读过多少字节（测试用，用来守住"一次请求别再把 6MB 读进来"） */
    private static int $bytes = 0;

    /** @var array<string, resource|null> 按 root 缓存的 chunks.json 只读句柄 */
    private static array $handles = [];

    /** 派生偏移被证实不可用（切片解不出 JSON）的 root，本次请求余下都走整读 */
    private static array $stale = [];

    public function __construct(?string $root = null)
    {
        // 去掉尾部分隔符再存：`site` 与 `site/` 指向同一个目录，缓存键必须合并，
        // 否则同一请求里两次 new 会各解析一遍。
        $root = $root ?: dirname(__DIR__, 2);
        $this->root = rtrim($root, '/\\');
    }

    /** 测试用：清空进程内缓存、句柄与计数 */
    public static function resetSharedCache(): void
    {
        foreach (self::$handles as $fh) {
            if (is_resource($fh)) {
                fclose($fh);
            }
        }
        self::$handles = [];
        self::$shared = [];
        self::$stale = [];
        self::$reads = 0;
        self::$bytes = 0;
    }

    /** 测试用：累计实际读取的文件次数 */
    public static function readCount(): int
    {
        return self::$reads;
    }

    /** 测试用：累计实际读入的字节数 */
    public static function bytesRead(): int
    {
        return self::$bytes;
    }

    private function dir(): string
    {
        return $this->root . '/kb';
    }

    /**
     * 只做存在性校验，不读内容。
     *
     * 保持原有的 fail-closed 语义：chunks.json 或 index.json 缺任何一个都算没建库。
     * 文案里的命令与路径只能进日志，信封用安全码 KB_NOT_BUILT。
     */
    private function assertBuilt(): void
    {
        if (!is_file($this->dir() . '/chunks.json') || !is_file($this->dir() . '/index.json')) {
            throw PublicToolException::kbNotBuilt('kb index missing under root');
        }
    }

    /** 读并解析一个 JSON 文件，结果放进程内缓存；文件不存在或解析失败返回 null */
    private function slot(string $name): ?array
    {
        if (array_key_exists($name, self::$shared[$this->root] ?? [])) {
            return self::$shared[$this->root][$name];
        }
        $file = $this->dir() . '/' . $name;
        $data = null;
        if (is_file($file)) {
            self::$reads++;
            self::$bytes += (int)@filesize($file);
            $raw = @file_get_contents($file);
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                $data = is_array($decoded) ? $decoded : null;
            }
        }
        self::$shared[$this->root][$name] = $data;
        return $data;
    }

    private function manifest(): array
    {
        return $this->slot('manifest.json') ?? [];
    }

    /** chunks.json 的当前字节数（clearstatcache：同请求内被重建时也要看得到） */
    private function chunksBytes(): int
    {
        $file = $this->dir() . '/chunks.json';
        clearstatcache(true, $file);
        return (int)@filesize($file);
    }

    /**
     * 派生文件是否与当前 chunks.json 匹配。
     *
     * 只看字节数：sha1 要对 5.7MB 算哈希，为了校验反而把文件读一遍，等于白优化。
     * 字节数足以挡住真实故障——"shard 中途失败留下新 chunks + 旧派生"，重建后大小
     * 一模一样的概率极低。对不上就当派生文件不存在，走整读回退（慢但对）。
     */
    private function fresh(?array $derived): bool
    {
        if (!is_array($derived)) {
            return false;
        }
        $fp = $derived['fingerprint'] ?? null;
        if (!is_array($fp) || !isset($fp['bytes'])) {
            // 老产物没有指纹，无从判断是否失步 —— 宁可慢，不要错
            return false;
        }
        return (int)$fp['bytes'] === $this->chunksBytes();
    }

    /**
     * 偏移已被证实不可用时，本次请求余下全部退回整读。
     *
     * 指纹只比字节数，理论上「重建后大小恰好相同」会漏过；漏过时切片解不出 JSON，
     * 若只是返回 null 就会变成"检索结果静默变空"，比慢危险得多。这里记一次日志
     * 并整读兜底：结果对、变慢、有痕迹。
     */
    private function markStale(string $why): void
    {
        if (!isset(self::$stale[$this->root])) {
            self::$stale[$this->root] = true;
            error_log('liuyao: kb 派生偏移不可用，本次请求回退整读（' . $why . '）');
        }
    }

    private function isStale(): bool
    {
        return isset(self::$stale[$this->root]);
    }

    private function meta(): ?array
    {
        if ($this->isStale()) {
            return null;
        }
        $meta = $this->slot('meta.json');
        return is_array($meta) && isset($meta['bookOf']) && $this->fresh($meta) ? $meta : null;
    }

    private function index(): array
    {
        return $this->slot('index.json') ?? [];
    }

    private function offsets(): ?array
    {
        if ($this->isStale()) {
            return null;
        }
        $offsets = $this->slot('offsets.json');
        if (!is_array($offsets) || !isset($offsets['chunks']) || !is_array($offsets['chunks'])) {
            return null;
        }
        return $this->fresh($offsets) ? $offsets['chunks'] : null;
    }

    /** 老路径：整读全部正文。只有派生文件缺失时才会走到。 */
    private function allChunks(): array
    {
        return $this->slot('chunks.json') ?? [];
    }

    /** @return resource|null */
    private function handle()
    {
        $current = self::$handles[$this->root] ?? null;
        if (is_resource($current)) {
            return $current;
        }
        $fh = @fopen($this->dir() . '/chunks.json', 'rb');
        if (!$fh) {
            return null;
        }
        self::$handles[$this->root] = $fh;
        return $fh;
    }

    /**
     * 取单条正文。
     *
     * 有 offsets.json 就 fseek 那一段；没有才整读。顺序不能反——先整读再按偏移
     * 等于没优化，而这里正是本类存在的意义。
     */
    private function chunkAt(int $id): ?array
    {
        $offsets = $this->offsets();
        if ($offsets === null) {
            $all = $this->allChunks();
            $c = $all[$id] ?? null;
            return is_array($c) ? $c : null;
        }
        $span = $offsets[$id] ?? null;
        if (!is_array($span) || count($span) !== 2) {
            // offsets 里压根没有这个 id —— 确实没有这条，不是偏移坏了
            return null;
        }
        [$start, $len] = [(int)$span[0], (int)$span[1]];
        $reason = '';
        if ($len <= 0) {
            $reason = 'len<=0';
        } else {
            $fh = $this->handle();
            if ($fh === null) {
                $reason = 'chunks.json 打不开';
            } elseif (fseek($fh, $start) !== 0) {
                $reason = 'fseek 失败';
            } else {
                $raw = fread($fh, $len);
                if (!is_string($raw) || strlen($raw) !== $len) {
                    $reason = '读到 ' . (is_string($raw) ? strlen($raw) : 'false') . ' 字节，期望 ' . $len;
                } else {
                    self::$reads++;
                    self::$bytes += $len;
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                    $reason = '切片不是合法 JSON';
                }
            }
        }
        // 走到这里说明 offsets 与文件对不上：标记陈旧并整读兜底，别让检索静默变空
        $this->markStale($reason . '，id=' . $id);
        $all = $this->allChunks();
        $c = $all[$id] ?? null;
        return is_array($c) ? $c : null;
    }

    /**
     * 检索时用的书名。
     *
     * meta 里有下标就查表（省一次读）；下标缺失时回退到正文，而不是返回 null。
     * 返回 null 会让 search() 直接跳过该条，与"整读回退"路径的行为不一致——
     * 同一份数据两条路径给出不同结果，是比慢更糟的问题。
     */
    private function bookName(int $id): ?string
    {
        $meta = $this->meta();
        if ($meta !== null) {
            $at = $meta['bookOf'][$id] ?? null;
            if ($at !== null) {
                $name = (string)($meta['books'][(int)$at] ?? '');
                // 空书名统一成「未知」：派生文件的 books 表会把缺失的 book 记成 ''，
                // 而整读回退路径给的是「未知」，不归一这里两条路径就会给出不同结果
                return $name === '' ? '未知' : $name;
            }
        }
        $c = $this->chunkAt($id);
        if (!is_array($c)) {
            return null;
        }
        $name = (string)($c['book'] ?? '');
        return $name === '' ? '未知' : $name;
    }

    public function stats(): array
    {
        $this->assertBuilt();
        $m = $this->manifest();
        $chunks = isset($m['chunks']) ? (int)$m['chunks'] : count($this->allChunks());
        $terms = isset($m['terms']) ? (int)$m['terms'] : count($this->index()['terms'] ?? []);
        return [
            'chunks' => $chunks,
            'terms' => $terms,
            'books' => $m['books'] ?? [],
            'builtAt' => $m['builtAt'] ?? '',
        ];
    }

    /** 术语表（用于从问题里捞词） */
    public function vocabulary(): array
    {
        $this->assertBuilt();
        $meta = $this->meta();
        if ($meta !== null && isset($meta['vocab']) && is_array($meta['vocab'])) {
            return array_values($meta['vocab']);
        }
        return array_keys($this->index()['terms'] ?? []);
    }

    /**
     * @param string[] $terms 检索词
     * @return array<int, array> 片段
     */
    public function search(array $terms, int $limit = 8, int $perBook = 3): array
    {
        $this->assertBuilt();
        $index = $this->index();
        $postings = $index['terms'] ?? [];
        $df = $index['df'] ?? [];
        $N = (int)($index['N'] ?? ($this->manifest()['chunks'] ?? 0));

        $scores = [];
        $coverage = [];
        $hitTerms = [];
        $core = ['用神', '妻财', '官鬼', '父母', '兄弟', '子孙', '旺相', '休囚', '月建', '日辰',
            '月破', '旬空', '伏神', '应期', '世爻', '应爻', '六亲', '动爻', '变爻', '回头生', '回头克',
            '原神', '忌神', '用神旺相', '用神休囚', '用神伏藏'];
        foreach ($terms as $t) {
            if ($t === '' || !isset($postings[$t])) continue;
            $dfv = max(1, (int)($df[$t] ?? 1));
            $idf = log(1 + ($N - $dfv + 0.5) / ($dfv + 0.5));
            if (in_array($t, $core, true)) $idf *= 1.35;
            foreach ($postings[$t] as $p) {
                [$id, $tf] = $p;
                $scores[$id] = ($scores[$id] ?? 0) + $idf * (1 + log((int)$tf));
                $coverage[$id] = ($coverage[$id] ?? 0) + 1;
                $hitTerms[$id][] = $t;
            }
        }
        if (!$scores || $limit <= 0) return [];

        foreach ($scores as $id => $s) {
            $scores[$id] = $s + 0.45 * (($coverage[$id] ?? 1) - 1);
        }
        arsort($scores);

        $out = [];
        $bookCount = [];
        foreach ($scores as $id => $score) {
            $book = $this->bookName($id);
            if ($book === null) continue;
            if (($bookCount[$book] ?? 0) >= $perBook) continue;
            // 正文只给最终入选的这几条取：命中 3593 条也只读 ≤ limit 段字节
            $c = $this->chunkAt($id);
            if (!$c) continue;
            $bookCount[$book] = ($bookCount[$book] ?? 0) + 1;
            $out[] = [
                'id' => (int)$id,
                // 用 bookName() 归一过的值：缺失时统一成「未知」，与回退路径一致
                'book' => $book,
                'author' => $c['author'] ?? '',
                'section' => $c['section'] ?? '',
                'text' => $this->trimSnippet($c['text'] ?? '', $hitTerms[$id] ?? []),
                'score' => round($score, 2),
                'terms' => array_values(array_unique($hitTerms[$id] ?? [])),
            ];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** 取完整片段，供 read_reference 展开 */
    public function getChunk(int $id): ?array
    {
        $this->assertBuilt();
        $c = $this->chunkAt($id);
        if (!$c) return null;
        return [
            'id' => $id,
            'book' => $c['book'] ?? '未知',
            'author' => $c['author'] ?? '',
            'section' => $c['section'] ?? '',
            'text' => $c['text'] ?? '',
        ];
    }

    private function trimSnippet(string $text, array $terms, int $before = 130, int $after = 200): string
    {
        $text = str_replace(["\r", "\n"], ' ', $text);
        $pos = false;
        $hit = '';
        foreach ($terms as $t) {
            $p = mb_strpos($text, $t);
            if ($p !== false && ($pos === false || $p < $pos)) { $pos = $p; $hit = $t; }
        }
        if ($pos === false || $pos <= $before) {
            $out = mb_substr($text, 0, $before + $after);
        } else {
            $start = max(0, $pos - $before);
            $out = '…' . mb_substr($text, $start, $before + $after) . '…';
        }
        return trim(preg_replace('/\s+/u', ' ', $out));
    }
}
