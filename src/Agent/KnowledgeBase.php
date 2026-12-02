<?php

namespace LiuYao\Agent;

/**
 * 参考书知识库（BM25 轻量检索）
 *
 * 索引由 tools/build-kb.mjs 生成：领域词 → chunk 倒排。
 * 检索只用于"取证"：给解卦的每一步找原典依据，不做开放式问答。
 */
class KnowledgeBase
{
    private array $chunks = [];
    private array $index = [];
    private array $manifest = [];
    private bool $loaded = false;
    private string $root;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?: dirname(__DIR__, 2);
    }

    private function load(): void
    {
        if ($this->loaded) return;
        $dir = $this->root . '/kb';
        $chunksFile = $dir . '/chunks.json';
        $indexFile = $dir . '/index.json';
        if (!is_file($chunksFile) || !is_file($indexFile)) {
            // 原本文案带命令与文件名，只能进日志；信封用安全码 KB_NOT_BUILT
            throw PublicToolException::kbNotBuilt('kb index missing under root');
        }
        $this->chunks = json_decode(file_get_contents($chunksFile), true) ?: [];
        $this->index = json_decode(file_get_contents($indexFile), true) ?: [];
        $this->manifest = is_file($dir . '/manifest.json')
            ? (json_decode(file_get_contents($dir . '/manifest.json'), true) ?: [])
            : [];
        $this->loaded = true;
    }

    public function stats(): array
    {
        $this->load();
        return [
            'chunks' => count($this->chunks),
            'terms' => count($this->index['terms'] ?? []),
            'books' => $this->manifest['books'] ?? [],
            'builtAt' => $this->manifest['builtAt'] ?? '',
        ];
    }

    /** 术语表（用于从问题里捞词） */
    public function vocabulary(): array
    {
        $this->load();
        return array_keys($this->index['terms'] ?? []);
    }

    /**
     * @param string[] $terms 检索词
     * @return array<int, array> 片段
     */
    public function search(array $terms, int $limit = 8, int $perBook = 3): array
    {
        $this->load();
        $postings = $this->index['terms'] ?? [];
        $df = $this->index['df'] ?? [];
        $N = (int)($this->index['N'] ?? count($this->chunks));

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
        if (!$scores) return [];

        foreach ($scores as $id => $s) {
            $scores[$id] = $s + 0.45 * (($coverage[$id] ?? 1) - 1);
        }
        arsort($scores);

        $out = [];
        $bookCount = [];
        foreach ($scores as $id => $score) {
            $c = $this->chunks[$id] ?? null;
            if (!$c) continue;
            $book = $c['book'] ?? '未知';
            if (($bookCount[$book] ?? 0) >= $perBook) continue;
            $bookCount[$book] = ($bookCount[$book] ?? 0) + 1;
            $out[] = [
                'id' => (int)$id,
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
        $this->load();
        $c = $this->chunks[$id] ?? null;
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
