<?php

namespace LiuYao\Agent;

/**
 * 解卦稿确定性复核
 *
 * 只检查可机器验证的项：结构、引用编号、日期来源、用神/动爻是否与事实层冲突、
 * 绝对化措辞。不做文风评审，也不引入第二个 LLM judge。
 */
class DraftAudit
{
    private array $chart;
    private string $question;
    private string $category;
    private string $gender;
    private array $facts;

    private const REQUIRED_SECTIONS = ['一句话断语', '取用神', '旺衰与动变', '应期', '趋避建议', '依据'];

    private const ABSOLUTE_PATTERNS = [
        '必定', '必然', '百分之百', '100%', '注定', '必死', '无救', '一定会', '绝对会', '包准', '铁定',
    ];

    public function __construct(array $chart, string $question, string $category, string $gender = '未指定')
    {
        $this->chart = $chart;
        $this->question = $question;
        $this->category = $category !== '' ? $category : '其他';
        $this->gender = $gender;
        $this->facts = (new ChartFacts($chart, $question, $this->category, $this->gender))->build();
    }

    /** @param array<int, array{citation?:string,book?:string,section?:string,text?:string}> $evidence */
    public function audit(string $draft, array $evidence = []): array
    {
        $issues = [];
        $checks = [];
        $add = function (string $code, string $message, string $severity = 'error') use (&$issues) {
            $issues[] = ['code' => $code, 'message' => $message, 'severity' => $severity];
        };

        // 1. 必需小节
        preg_match_all('/^##\s+([^\n]+)/mu', $draft, $m);
        $headings = array_map(fn($s) => trim($s), $m[1] ?? []);
        $headingsText = implode('|', $headings);
        $missing = [];
        foreach (self::REQUIRED_SECTIONS as $section) {
            if (mb_strpos($headingsText, $section) === false) $missing[] = $section;
        }
        $checks[] = ['name' => 'sections', 'ok' => !$missing, 'detail' => $missing ? '缺少：' . implode('、', $missing) : '六节完整'];
        if ($missing) $add('MISSING_SECTION', '缺少必需小节：' . implode('、', $missing));

        // 2. 引用编号
        preg_match_all('/\[S(\d+)\]/u', $draft, $cm);
        $citations = array_values(array_unique(array_map('intval', $cm[1] ?? [])));
        $citationCount = count($evidence);
        $badCitations = array_values(array_filter($citations, fn($n) => $n < 1 || $n > $citationCount));
        $checks[] = [
            'name' => 'citations',
            'ok' => !$badCitations && (!$citationCount || $citations),
            'detail' => $badCitations ? '越界引用：S' . implode('、S', $badCitations) : ($citationCount ? '引用 ' . count($citations) . ' 条' : '未提供证据片段'),
        ];
        if ($badCitations) $add('BAD_CITATION', '引用了不存在的片段编号：S' . implode('、S', $badCitations));

        // 2b. 盘面有伏神时，不能写“无伏神”
        if (!empty($this->facts['fushen_all']) && preg_match('/无伏神|没有伏神/u', $draft)) {
            $add('FUSHEN_MISMATCH', '盘面有伏神，但稿中写“无伏神”');
        }

        // 3. 日期必须来自事实层应期
        $allowedDates = [];
        $hasTargetDates = !empty($this->facts['target_dates']);
        if (!$hasTargetDates) {
            foreach (($this->facts['yingqi'] ?? []) as $y) {
                foreach (($y['dates'] ?? []) as $dateText) {
                    if (preg_match('/(\d{1,2})月(\d{1,2})日/u', $dateText, $dm)) {
                        $allowedDates[] = (int)$dm[1] . '-' . (int)$dm[2];
                    }
                }
            }
        }
        foreach (($this->facts['target_dates'] ?? []) as $target) {
            if (preg_match('/(\d{4})-(\d{1,2})-(\d{1,2})/u', (string)($target['solar'] ?? ''), $dm)) {
                $allowedDates[] = (int)$dm[2] . '-' . (int)$dm[3];
            }
        }
        $allowedDates = array_values(array_unique($allowedDates));
        $draftDates = $this->extractDates($draft);
        $badDates = array_values(array_filter($draftDates, fn($d) => !in_array($d, $allowedDates, true)));
        $checks[] = [
            'name' => 'dates',
            'ok' => !$badDates,
            'detail' => $badDates ? '非事实层日期：' . implode('、', array_map(fn($d) => str_replace('-', '月', $d) . '日', $badDates)) : ($allowedDates ? '日期均可回溯' : '事实层无具体日期'),
        ];
        if ($badDates) $add('BAD_DATE', '稿中出现事实层没有的日期：' . implode('、', array_map(fn($d) => str_replace('-', '/', $d), $badDates)));

        // 4. 用神一致性
        $primary = $this->facts['yongshen']['primary']['liuqin'] ?? ($this->facts['yongshen']['liuqin'] ?? '');
        $mode = $this->facts['yongshen']['mode'] ?? '';
        preg_match_all('/用神(?:为|取|是|：|:)?\s*(父母|兄弟|子孙|妻财|官鬼)/u', $draft, $ym);
        $draftYongshen = array_values(array_unique($ym[1] ?? []));
        $wrongYongshen = array_values(array_filter($draftYongshen, fn($q) => $primary !== '' && $q !== $primary));
        $checks[] = [
            'name' => 'yongshen',
            'ok' => !$wrongYongshen,
            'detail' => $wrongYongshen ? '稿中说用神为' . implode('、', $wrongYongshen) . '，事实层为' . $primary : '用神一致：' . ($primary ?: '未取到'),
        ];
        if ($wrongYongshen) $add('YONGSHEN_MISMATCH', '用神与事实层不一致：稿中' . implode('、', $wrongYongshen) . '，事实层' . $primary);

        if (mb_strpos($draft, '用神伏藏') !== false && $mode !== '伏藏') {
            $add('YONGSHEN_MODE_MISMATCH', '稿中说用神伏藏，但事实层用神为' . $mode);
        }
        if (mb_strpos($draft, '用神旬空') !== false && empty($this->facts['wangshuai']['kong'])) {
            $add('KONG_MISMATCH', '稿中说用神旬空，但事实层未判旬空');
        }

        // 5. 动爻一致性
        $movingEntries = $this->facts['dongbian']['entries'] ?? [];
        $hasMoving = count($movingEntries) > 0;
        if ($hasMoving && preg_match('/无动爻|没有动爻|卦中无动/u', $draft)) {
            $add('MOVING_MISMATCH', '事实层有 ' . count($movingEntries) . ' 个动爻，稿中却说无动爻');
        }

        // 6. 绝对化措辞
        $hits = [];
        foreach (self::ABSOLUTE_PATTERNS as $p) {
            if (mb_strpos($draft, $p) !== false) $hits[] = $p;
        }
        $checks[] = ['name' => 'tone', 'ok' => !$hits, 'detail' => $hits ? '绝对化措辞：' . implode('、', $hits) : '无绝对化承诺'];
        if ($hits) $add('ABSOLUTE_CLAIM', '出现绝对化措辞：' . implode('、', $hits));

        // 7. 依据节是否真的带引用
        if ($citationCount > 0) {
            $basisSection = $this->sectionText($draft, '依据');
            if ($basisSection === '' || !preg_match('/\[S\d+\]/u', $basisSection)) {
                $add('BASIS_WITHOUT_CITATION', '已检索到参考书片段，但「依据」节没有标注 [S#]', 'error');
            }
        }

        // 8. chart hash
        $chartHash = ChartTool::hash($this->chart);

        return [
            'ok' => !array_filter($issues, fn($i) => ($i['severity'] ?? 'error') === 'error'),
            'issues' => $issues,
            'checks' => $checks,
            'chart_hash' => $chartHash,
            'facts_summary' => [
                'yongshen' => $primary,
                'mode' => $mode,
                'level' => $this->facts['wangshuai']['level'] ?? '',
                'score' => $this->facts['wangshuai']['score'] ?? 0,
                'moving_count' => count($movingEntries),
                'yingqi_dates' => $allowedDates,
            ],
        ];
    }

    /** @return string[] */
    private function extractDates(string $text): array
    {
        // 起卦时间/完整年月日不是“应期日期”，先剔除，避免把 2026-12-02 误读成 12-02。
        $text = preg_replace('/\b\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2}\b/u', '', $text);
        $text = preg_replace('/\d{4}\s*年\s*\d{1,2}\s*月\s*\d{1,2}\s*日/u', '', $text);

        $out = [];
        if (preg_match_all('/(\d{1,2})月(\d{1,2})日/u', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) $out[] = (int)$x[1] . '-' . (int)$x[2];
        }
        if (preg_match_all('/(?<![\d\-])(\d{1,2})[\/\-](\d{1,2})(?!\d)/u', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) $out[] = (int)$x[1] . '-' . (int)$x[2];
        }
        return array_values(array_unique($out));
    }

    private function sectionText(string $draft, string $title): string
    {
        $pattern = '/^##\s+[^\n]*' . preg_quote($title, '/') . '[^\n]*\n([\s\S]*?)(?=^##\s+|\z)/mu';
        if (preg_match($pattern, $draft, $m)) return trim($m[1]);
        return '';
    }
}
