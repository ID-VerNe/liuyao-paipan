<?php

namespace LiuYao\Agent;

/**
 * 规则集按需加载
 *
 * 不把整份 SKILL.md / ruleset.md 塞进 system prompt，只按 topic 返回相关小节。
 */
class RuleBook
{
    private string $root;
    /** @var array<string, array<int, array{source:string,title:string,text:string}>> */
    private array $sections = [];
    private bool $loaded = false;

    private const FILES = [
        'ruleset' => 'skills/liuyao/references/ruleset.md',
        'yongshen' => 'skills/liuyao/references/yongshen.md',
        'skill' => 'skills/liuyao/SKILL.md',
    ];

    private const SYNONYMS = [
        '取用神' => ['用神', '六亲', '伏神', '两现', '持世', '应爻'],
        '旺衰' => ['月建', '日辰', '旬空', '入墓', '长生', '月破', '日破', '暗动'],
        '动变' => ['动爻', '变爻', '回头生', '回头克', '化进神', '化退神', '三合', '反吟', '伏吟', '六冲', '六合'],
        '应期' => ['应期', '值日', '冲空', '填实', '出空', '合破', '冲墓'],
        '趋避' => ['趋避', '建议', '方位', '时间', '人选'],
        '结论' => ['结论', '吉', '凶', '分级'],
        '禁止' => ['禁止', '不得', '边界', '风险'],
        '分类' => ['事项', '类别', '立题', '所问'],
    ];

    public function __construct(?string $root = null)
    {
        $this->root = $root ?: dirname(__DIR__, 2);
    }

    private function load(): void
    {
        if ($this->loaded) return;
        foreach (self::FILES as $source => $relative) {
            $file = $this->root . '/' . $relative;
            if (!is_file($file)) continue;
            $raw = file_get_contents($file);
            $raw = preg_replace('/^---[\s\S]*?---\s*/u', '', $raw);
            $parts = preg_split('/^##\s+/mu', $raw);
            if (!$parts) continue;
            array_shift($parts); // 第一段是文件标题/前言
            foreach ($parts as $part) {
                $lines = preg_split('/\R/u', trim($part));
                $title = trim(array_shift($lines) ?: '');
                if ($title === '') continue;
                $text = trim(implode("\n", $lines));
                if ($text === '') continue;
                $this->sections[$source][] = [
                    'source' => $source,
                    'title' => $title,
                    'text' => $text,
                ];
            }
        }
        $this->loaded = true;
    }

    /** @return array<int, array{source:string,title:string,text:string}> */
    public function topics(): array
    {
        $this->load();
        $out = [];
        foreach ($this->sections as $source => $items) {
            foreach ($items as $item) {
                $out[] = ['source' => $source, 'title' => $item['title'], 'text' => ''];
            }
        }
        return $out;
    }

    /** @return array{topic:string,sections:array<int,array{source:string,title:string,text:string}>,topics:array<int,string>} */
    public function lookup(string $topic, int $limit = 2): array
    {
        $this->load();
        $topic = trim($topic);
        $needles = [$topic];
        foreach (self::SYNONYMS as $key => $aliases) {
            if ($topic !== '' && (mb_strpos($topic, $key) !== false || mb_strpos($key, $topic) !== false)) {
                $needles = array_merge($needles, $aliases);
            }
        }
        $needles = array_values(array_unique(array_filter($needles)));

        $scored = [];
        foreach ($this->sections as $source => $items) {
            foreach ($items as $i => $item) {
                $score = 0;
                $title = $item['title'];
                $body = $item['text'];
                foreach ($needles as $n) {
                    if ($n === '') continue;
                    if (mb_strpos($title, $n) !== false) $score += 12;
                    if (mb_strpos($body, $n) !== false) $score += 3;
                }
                if ($topic !== '' && mb_strpos($title, $topic) !== false) $score += 8;
                if ($score > 0) $scored[] = ['score' => $score, 'source' => $source, 'title' => $title, 'text' => $body, 'i' => $i];
            }
        }
        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);

        $sections = [];
        foreach (array_slice($scored, 0, max(1, $limit)) as $s) {
            $sections[] = [
                'source' => $s['source'],
                'title' => $s['title'],
                'text' => mb_substr($s['text'], 0, 1600, 'UTF-8'),
            ];
        }

        if (!$sections) {
            $topics = [];
            foreach ($this->topics() as $t) $topics[] = $t['title'];
            return ['topic' => $topic, 'sections' => [], 'topics' => array_slice($topics, 0, 30)];
        }

        return ['topic' => $topic, 'sections' => $sections, 'topics' => []];
    }
}
