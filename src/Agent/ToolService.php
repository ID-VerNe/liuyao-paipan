<?php

namespace LiuYao\Agent;

/**
 * Agent ToolCore 的无状态实现
 *
 * 每个工具只做一件事：读当前 case 的 chart/question/category，返回一个紧凑 observation。
 * 不保存跨请求状态；状态由浏览器 CaseStore 持有。
 */
class ToolService
{
    private string $root;
    private ?array $chart;
    private string $question;
    private string $category;
    private string $gender;
    /** read_reference 的放行判定；null 表示不启用（供命令行/测试保持旧行为） */
    private $canReadRef;

    private const BRANCH_WUXING = [
        '子' => '水', '丑' => '土', '寅' => '木', '卯' => '木', '辰' => '土', '巳' => '火',
        '午' => '火', '未' => '土', '申' => '金', '酉' => '金', '戌' => '土', '亥' => '水',
    ];
    private const SHENG = ['木' => '火', '火' => '土', '土' => '金', '金' => '水', '水' => '木'];
    private const KE = ['木' => '土', '土' => '水', '水' => '火', '火' => '金', '金' => '木'];
    private const HOURS = [
        '子' => '23:00–01:00', '丑' => '01:00–03:00', '寅' => '03:00–05:00', '卯' => '05:00–07:00',
        '辰' => '07:00–09:00', '巳' => '09:00–11:00', '午' => '11:00–13:00', '未' => '13:00–15:00',
        '申' => '15:00–17:00', '酉' => '17:00–19:00', '戌' => '19:00–21:00', '亥' => '21:00–23:00',
    ];

    /**
     * @param callable|null $canReadRef (int $chunkId): bool —— 只允许展开本会话检索到过的片段
     */
    public function __construct(array $case = [], ?string $root = null, ?callable $canReadRef = null)
    {
        $this->root = $root ?: dirname(__DIR__, 2);
        $this->canReadRef = $canReadRef;
        $this->chart = is_array($case['chart'] ?? null) && !empty($case['chart']['yaos']) ? $case['chart'] : null;
        $this->question = trim((string)($case['question'] ?? ''));
        $this->category = trim((string)($case['category'] ?? '其他')) ?: '其他';
        $this->gender = trim((string)($case['gender'] ?? '未指定')) ?: '未指定';
    }

    public function dispatch(string $tool, array $args): array
    {
        try {
            return match ($tool) {
                'classify_question' => $this->classifyQuestion($args),
                'cast_chart' => $this->castChart($args),
                'inspect_chart' => $this->inspectChart($args),
                'get_current_time' => $this->getCurrentTime($args),
                'resolve_date' => $this->resolveDate($args),
                'resolve_yongshen' => $this->resolveYongshen($args),
                'get_facts' => $this->getFacts($args),
                'lookup_rule' => $this->lookupRule($args),
                'search_references' => $this->searchReferences($args),
                'read_reference' => $this->readReference($args),
                'audit_draft' => $this->auditDraft($args),
                'submit_report' => $this->submitReport($args),
                default => $this->error('UNKNOWN_TOOL', '未知工具：' . $tool),
            };
        } catch (PublicToolException $e) {
            // 已登记的错误：安全码 + 安全文案 + 是否可重试 + 下一步建议，模型据此自我纠正
            error_log('liuyao tool ' . $tool . ' public-err ' . $e->errorCode . ': ' . $e->getMessage());
            return $this->error($e->errorCode, $e->safeMessage, $e->suggested, $e->retryable);
        } catch (\Throwable $e) {
            // 未登记的异常文案可能带文件路径 / 内部实现，只进日志，信封给通用码
            error_log('liuyao tool ' . $tool . ': ' . $e->getMessage());
            return $this->error('TOOL_FAILED', '工具执行失败', [], true);
        }
    }

    private function envelope(string $summary, array $data = [], array $refs = [], array $next = [], array $warnings = []): array
    {
        return [
            'ok' => true,
            'summary' => $summary,
            'data' => $data,
            'refs' => $refs,
            'next' => $next,
            'warnings' => $warnings,
        ];
    }

    private function error(string $code, string $message, array $suggested = [], bool $retryable = false): array
    {
        return [
            'ok' => false,
            'error' => $code,
            'message' => $message,
            'retryable' => $retryable,
            'suggested' => $suggested,
        ];
    }

    private function requireChart(): array
    {
        if (!$this->chart) throw PublicToolException::noChart('no chart in case');
        return $this->chart;
    }

    private function facts(?string $question = null, ?string $category = null): array
    {
        $chart = $this->requireChart();
        $question = $question ?? $this->question;
        $category = $this->resolveCategory($question, $category);
        return (new ChartFacts(
            $chart,
            $question,
            $category,
            $this->gender
        ))->build();
    }

    private function resolveCategory(?string $question = null, ?string $category = null): string
    {
        $category = $category ?? $this->category;
        if ($category !== '' && $category !== 'auto' && $category !== '自动') {
            return $category;
        }
        $classified = $this->classifyQuestion(['question' => $question ?? $this->question]);
        return (string)($classified['data']['category'] ?? '其他');
    }

    private function classifyQuestion(array $args): array
    {
        $question = trim((string)($args['question'] ?? $this->question));
        $rules = [
            '财运' => ['钱', '财', '回款', '生意', '买卖', '投资', '工资', '收入', '利润', '货款', '股票', '基金'],
            '事业' => ['工作', '求职', '升迁', '面试', '事业', '项目', '跳槽', '领导', '同事', '创业', 'offer'],
            '感情' => ['感情', '恋爱', '复合', '喜欢', '关系', '对象', '暧昧', '分手', '桃花'],
            '婚姻' => ['结婚', '婚期', '婚姻', '领证', '婚礼', '嫁', '娶'],
            '疾病' => ['病', '健康', '医院', '手术', '恢复', '吃药', '体检', '症状'],
            '出行' => ['出行', '跑步', '出门', '旅行', '出差', '路线', '几点', '航班', '车', '堵'],
            '行人' => ['回来', '归期', '等人', '什么时候到', '回家'],
            '失物' => ['丢', '找', '失物', '不见了', '遗失', '钥匙', '手机'],
            '官讼' => ['官司', '诉讼', '法律', '纠纷', '律师', '起诉', '仲裁'],
            '考试' => ['考试', '成绩', '证书', '分数', '录取', '答辩', '资格证'],
            '谋事' => ['合作', '谋事', '谈判', '签约', '合伙', '能不能成', '推进'],
            '饮食' => ['吃', '喝', '餐', '自助', '美食', '饮食', '口味', '火锅', '烧烤', '猪杂'],
        ];
        $scores = [];
        $q = mb_strtolower($question, 'UTF-8');
        foreach ($rules as $cat => $words) {
            $score = 0;
            foreach ($words as $w) {
                if (mb_strpos($q, mb_strtolower($w, 'UTF-8')) !== false) $score += 1;
            }
            if ($score > 0) $scores[$cat] = $score;
        }
        arsort($scores);
        $best = array_key_first($scores) ?: '其他';
        $confidence = 0.0;
        if ($scores) {
            $top = (int)reset($scores);
            $confidence = min(0.95, 0.55 + 0.08 * $top);
        }
        $alternatives = [];
        foreach (array_slice(array_keys($scores), 1, 2) as $cat) {
            $alternatives[] = ['category' => $cat, 'score' => $scores[$cat]];
        }

        $timeScope = '未指定';
        if (preg_match('/大后天/u', $question)) $timeScope = '大后天';
        elseif (preg_match('/后天/u', $question)) $timeScope = '后天';
        elseif (preg_match('/明天|明日|明儿/u', $question)) $timeScope = '明天';
        elseif (preg_match('/今晚|今天晚上|今夜/u', $question)) $timeScope = '今晚';
        elseif (preg_match('/今天|今日/u', $question)) $timeScope = '今天';
        elseif (preg_match('/本周|这周/u', $question)) $timeScope = '本周';
        elseif (preg_match('/本月|这个月/u', $question)) $timeScope = '本月';
        elseif (preg_match('/近期|最近/u', $question)) $timeScope = '近期';
        elseif (preg_match('/\d{4}\s*[年\/\-]\s*\d{1,2}\s*[月\/\-]\s*\d{1,2}|\d{1,2}\s*月\s*\d{1,2}\s*[日号]?/u', $question)) $timeScope = '指定日期';

        $relation = '自占';
        // “其他”里也有“他”字，不能把页面初选的“其他”误判成代占。
        if (preg_match('/(?<!其)他|她|对方|朋友|家人|孩子|父母/u', $question)) $relation = '代占/测对方';

        return $this->envelope(
            "分类：{$best}" . ($alternatives ? '（备选：' . implode('、', array_column($alternatives, 'category')) . '）' : '') . "；时间范围：{$timeScope}",
            [
                'category' => $best,
                'confidence' => round($confidence, 2),
                'alternatives' => $alternatives,
                'time_scope' => $timeScope,
                'relation' => $relation,
                'question' => $question,
            ],
            [],
            ['resolve_yongshen', 'get_facts']
        );
    }

    private function castChart(array $args): array
    {
        $coins = $args['coins'] ?? null;
        if ($coins === null || $coins === '' || $coins === 'random'
            || (is_array($coins) && $coins === [])) {
            // 没给爻值：复用当前盘或随机
        } elseif (!is_array($coins)) {
            throw PublicToolException::invalidCoins('tool coins is not an array');
        } else {
            // 给了爻值就必须校验，不能静默改成随机（否则调用方传错值会拿到一个看似正常的盘）
            $chart = ChartTool::cast($coins);
            $this->chart = $chart;
            return $this->envelope('已按指定爻值起卦：' . ($chart['bengua']['name'] ?? ''), [
                'chart' => $chart,
                'summary' => ChartTool::summary($chart),
                'chart_id' => ChartTool::hash($chart),
            ], [], ['inspect_chart', 'resolve_yongshen']);
        }
        if ($this->chart) {
            return $this->envelope('复用当前排盘：' . ($this->chart['bengua']['name'] ?? ''), [
                'summary' => ChartTool::summary($this->chart),
                'chart_id' => ChartTool::hash($this->chart),
            ], [], ['inspect_chart', 'resolve_yongshen']);
        }
        $chart = ChartTool::castRandom();
        $this->chart = $chart;
        return $this->envelope('已随机起卦：' . ($chart['bengua']['name'] ?? ''), [
            'chart' => $chart,
            'summary' => ChartTool::summary($chart),
            'chart_id' => ChartTool::hash($chart),
        ], [], ['inspect_chart', 'resolve_yongshen']);
    }

    private function inspectChart(array $args): array
    {
        $chart = $this->requireChart();
        return $this->envelope(
            '排盘：' . ($chart['bengua']['name'] ?? '') . ' → ' . ($chart['biangua']['name'] ?? '') . '；' . ($chart['ganzhi'] ?? ''),
            ['chart_id' => ChartTool::hash($chart), 'chart' => ChartTool::summary($chart)],
            [],
            ['resolve_yongshen', 'get_facts']
        );
    }

    private function getCurrentTime(array $args): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai'));
        $nowResolved = DateResolver::resolve('现在', '', 'now');
        $chartTime = (string)($this->chart['time'] ?? '');
        $chartResolved = $chartTime !== ''
            ? DateResolver::resolve('今天', $chartTime, 'chart')
            : ['ok' => false];
        $chartGanzhi = '';
        if ($this->chart && preg_match('/([甲乙丙丁戊己庚辛壬癸][子丑寅卯辰巳午未申酉戌亥])日/u', (string)($this->chart['ganzhi'] ?? ''), $m)) {
            $chartGanzhi = $m[1];
        }

        return $this->envelope(
            '当前时间：' . $now->format('Y-m-d H:i:s') . '（' . ($nowResolved['weekday'] ?? '') . '）',
            [
                'now' => [
                    'iso' => $now->format('Y-m-d H:i:s'),
                    'weekday' => $nowResolved['weekday'] ?? '',
                    'day_ganzhi' => $nowResolved['day_ganzhi'] ?? '',
                    'day_zhi' => $nowResolved['day_zhi'] ?? '',
                ],
                'chart_time' => $chartTime,
                'chart_solar' => $chartResolved['solar'] ?? '',
                'chart_weekday' => $chartResolved['weekday'] ?? '',
                'chart_day_ganzhi' => $chartGanzhi,
                'timezone' => 'Asia/Shanghai',
            ],
            [],
            ['resolve_date']
        );
    }

    private function resolveDate(array $args): array
    {
        $expression = trim((string)($args['expression'] ?? ''));
        if ($expression === '') {
            return $this->error('DATE_EMPTY', '请提供要换算的日期表达，例如“明天”“12月3日”“2026-12-03”“下周三”', ['resolve_date']);
        }
        $basis = (string)($args['basis'] ?? 'chart');
        $resolved = DateResolver::resolve(
            $expression,
            (string)($this->chart['time'] ?? ''),
            $basis
        );
        if (empty($resolved['ok'])) {
            return $this->error(
                (string)($resolved['error'] ?? 'DATE_NOT_RESOLVED'),
                (string)($resolved['message'] ?? '无法识别日期表达式'),
                ['resolve_date']
            );
        }

        return $this->envelope(
            '日期：' . $resolved['label'] . ' → ' . $resolved['solar']
                . '（' . $resolved['day_ganzhi'] . '日，' . $resolved['weekday'] . '）',
            $resolved,
            [],
            ['get_facts']
        );
    }

    private function resolveYongshen(array $args): array
    {
        $facts = $this->facts($args['question'] ?? null, $args['category'] ?? null);
        $y = $facts['yongshen'];
        $fushenText = '';
        if (!empty($facts['fushen_all'])) {
            $parts = array_map(
                fn($f) => $f['position'] . '下伏' . $f['dizhi'] . $f['wuxing'] . $f['liuqin'],
                $facts['fushen_all']
            );
            $fushenText = '；卦有伏神：' . implode('、', $parts);
        }
        return $this->envelope(
            '用神：' . $y['liuqin'] . '（' . $y['mode'] . '）' . (!empty($y['note']) ? '；' . $y['note'] : '') . $fushenText,
            [
                'yongshen' => $y,
                'shi' => $facts['shi'],
                'ying' => $facts['ying'],
                'shiying' => $facts['shiying'],
                'fushen_all' => $facts['fushen_all'],
                'target_dates' => $facts['target_dates'],
                'chart_id' => ChartTool::hash($this->requireChart()),
            ],
            [],
            ['get_facts']
        );
    }

    private function getFacts(array $args): array
    {
        $facts = $this->facts($args['question'] ?? null, $args['category'] ?? null);
        $section = trim((string)($args['section'] ?? 'all'));
        $includeHours = !empty($args['include_hours']);

        $base = [
            'chart_id' => ChartTool::hash($this->requireChart()),
            'question' => $facts['question'],
            'category' => $facts['category'],
            'time' => $facts['time'],
            'ganzhi' => $facts['ganzhi'],
            'xunkong' => $facts['xunkong'],
            'bengua' => $facts['bengua'],
            'biangua' => $facts['biangua'],
            'shi' => $facts['shi'],
            'ying' => $facts['ying'],
            'shiying' => $facts['shiying'],
            'yongshen' => $facts['yongshen'],
            'fushen_all' => $facts['fushen_all'],
            'wangshuai' => $facts['wangshuai'],
            'assists' => $facts['assists'],
            'dongbian' => $facts['dongbian'],
            'special' => $facts['special'],
            'target_dates' => $facts['target_dates'],
            'yingqi' => $facts['yingqi'],
            'lines' => $facts['lines'],
        ];

        if ($includeHours || $section === 'hours') {
            $base['hours'] = $this->hourCandidates($facts);
        }

        if ($section !== 'all') {
            $allowed = ['yongshen', 'wangshuai', 'dongbian', 'special', 'target_dates', 'yingqi', 'lines', 'hours', 'assists'];
            if (!in_array($section, $allowed, true)) {
                return $this->error('BAD_SECTION', 'get_facts 只支持 all/' . implode('/', $allowed), ['get_facts']);
            }
            $data = [$section => $base[$section] ?? null, 'chart_id' => $base['chart_id']];
            if ($includeHours && $section === 'yingqi') {
                $data['hours'] = $base['hours'] ?? [];
            }
        } else {
            $data = $base;
        }

        return $this->envelope(
            '用神' . ($facts['yongshen']['liuqin'] ?? '') . '；旺衰' . ($facts['wangshuai']['level'] ?? '') . '（' . ($facts['wangshuai']['score'] ?? 0) . '）；动爻' . count($facts['dongbian']['entries'] ?? []) . '个',
            $data,
            [],
            ['lookup_rule:应期', 'search_references']
        );
    }

    /** 十二时辰与用神的生克，供“今晚几点”类问题使用 */
    private function hourCandidates(array $facts): array
    {
        $yongshen = $facts['yongshen']['primary'] ?? null;
        $yongWx = $yongshen['wuxing'] ?? '';
        $dayZhi = $this->requireChart()['richen'] ?? '';
        $out = [];
        foreach (self::HOURS as $zhi => $range) {
            $wx = self::BRANCH_WUXING[$zhi] ?? '';
            $rel = $this->relation($wx, $yongWx);
            $score = 0;
            if ($rel === '生') $score = 2;
            elseif ($rel === '比和') $score = 2;
            elseif ($rel === '克') $score = -2;
            elseif ($rel === '受生') $score = -1;
            $note = [
                '生' => '时支生用神，助',
                '比和' => '与用神同气，帮',
                '克' => '时支克用神，阻',
                '受生' => '用神生时支，耗',
                '受克' => '用神克时支，尚能制',
                '无涉' => '关系平',
            ][$rel] ?? '关系平';
            if ($dayZhi !== '' && $zhi === $dayZhi) $note .= '；临日辰';
            if ($dayZhi !== '' && (['子'=>'午','丑'=>'未','寅'=>'申','卯'=>'酉','辰'=>'戌','巳'=>'亥','午'=>'子','未'=>'丑','申'=>'寅','酉'=>'卯','戌'=>'辰','亥'=>'巳'][$zhi] ?? '') === $dayZhi) {
                $note .= '；与日辰相冲';
            }
            $out[] = ['zhi' => $zhi, 'range' => $range, 'wuxing' => $wx, 'relation' => $rel, 'score' => $score, 'note' => $note];
        }
        usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
        return $out;
    }

    private function lookupRule(array $args): array
    {
        $topic = trim((string)($args['topic'] ?? ''));
        $limit = max(1, min(3, (int)($args['limit'] ?? 2)));
        $book = new RuleBook($this->root);
        $res = $book->lookup($topic, $limit);
        if (!$res['sections']) {
            return $this->envelope('未找到对应规则小节，可参考这些主题：' . implode('、', array_slice($res['topics'], 0, 12)), $res, [], ['lookup_rule:取用神']);
        }
        return $this->envelope('规则：' . implode('、', array_map(fn($s) => $s['title'], $res['sections'])), $res, [], ['search_references']);
    }

    /**
     * 显式 terms 一次最多用几个。
     *
     * 词表只有两百来个，命中靠 limit 收口；这里限个数是防"一次塞几千个词白跑一遍打分"，
     * 也顺手让模型的检索意图更明确。
     */
    private const MAX_SEARCH_TERMS = 3;

    private function searchReferences(array $args): array
    {
        $query = trim((string)($args['query'] ?? ''));
        $limit = max(1, min(5, (int)($args['limit'] ?? 3)));
        $terms = $args['terms'] ?? [];
        if (!is_array($terms)) $terms = [];
        $explicit = (bool)$terms;
        if (!$terms) {
            $kb = new KnowledgeBase($this->root);
            foreach ($kb->vocabulary() as $t) {
                if (mb_strlen($t, 'UTF-8') >= 2 && $query !== '' && mb_strpos($query, $t) !== false) $terms[] = $t;
            }
            if (!$terms && $query !== '') {
                $terms = array_values(array_filter(preg_split('/[\s,，、；;]+/u', $query) ?: []));
            }
        }
        $terms = array_values(array_unique(array_map('strval', $terms)));
        $kb = new KnowledgeBase($this->root);
        $warnings = [];
        if ($explicit) {
            // 只认词表里的词：词表是有限的（两百来个），不在表里的词本来也打不出分，
            // 放行只会让调用方白跑一遍循环。
            $vocab = array_flip($kb->vocabulary());
            $kept = [];
            $dropped = [];
            foreach ($terms as $t) {
                if (isset($vocab[$t])) { $kept[] = $t; } else { $dropped[] = $t; }
            }
            if (count($kept) > self::MAX_SEARCH_TERMS) {
                $dropped = array_merge($dropped, array_slice($kept, self::MAX_SEARCH_TERMS));
                $kept = array_slice($kept, 0, self::MAX_SEARCH_TERMS);
            }
            if ($dropped) {
                $warnings[] = '以下检索词不在词表内或超出个数上限（' . self::MAX_SEARCH_TERMS . '），已忽略：'
                    . implode('、', array_slice($dropped, 0, 8));
            }
            $terms = $kept;
        }
        if (!$terms) {
            return $this->envelope(
                '没有可用的检索词，请改用词表内的术语，或直接给 query',
                ['query' => $query, 'terms' => [], 'snippets' => []],
                [],
                ['lookup_rule'],
                $warnings
            );
        }
        $snippets = $kb->search($terms, $limit, 2);
        return $this->envelope(
            $snippets ? '检索到 ' . count($snippets) . ' 条原典片段' : '未检索到直接相关的原文',
            ['query' => $query, 'terms' => $terms, 'snippets' => $snippets],
            [],
            $snippets ? ['read_reference'] : ['lookup_rule'],
            $warnings
        );
    }

    /**
     * 从参数里取片段 id：`chunk_id` 是主名，`id` 是历史别名。
     *
     * 这个解析必须只有一处。tools.php 的额度闸要按 id 判断"这次展开该不该扣次数"，
     * 如果它只认 `chunk_id` 而这里认两个名字，模型改用 `{"id":1}` 就能绕过次数闸
     * （评审实测：READS=2 时连发 6 次 `{"id":1}` 全部拿到正文）。
     */
    public static function referenceId(array $args): int
    {
        return (int)($args['chunk_id'] ?? $args['id'] ?? -1);
    }

    private function readReference(array $args): array
    {
        $id = self::referenceId($args);
        if ($id < 0) return $this->error('BAD_REFERENCE', '需要 chunk_id', ['search_references']);
        // 只放行本会话检索到过的片段：否则可以拿 id 遍历整本书（枚举存在性 + 抓正文）
        if ($this->canReadRef !== null && !($this->canReadRef)($id)) {
            return $this->error('REFERENCE_FORBIDDEN', '该片段不在本会话的检索结果内，请先 search_references', ['search_references']);
        }
        $c = (new KnowledgeBase($this->root))->getChunk($id);
        if (!$c) return $this->error('REFERENCE_NOT_FOUND', '没有这个片段，请先检索', ['search_references']);
        return $this->envelope(
            '《' . $c['book'] . '》' . ($c['section'] ? '·' . $c['section'] : ''),
            ['reference' => $c],
            [],
            ['search_references']
        );
    }

    private function auditDraft(array $args): array
    {
        $draft = trim((string)($args['draft'] ?? ''));
        if ($draft === '') return $this->error('EMPTY_DRAFT', '没有可复核的稿子', ['save_draft']);
        $evidence = $args['evidence'] ?? [];
        if (!is_array($evidence)) $evidence = [];
        $audit = (new DraftAudit($this->requireChart(), $this->question, $this->resolveCategory(), $this->gender))->audit($draft, $evidence);
        return [
            'ok' => (bool)$audit['ok'],
            'summary' => $audit['ok'] ? '复核通过' : '复核发现 ' . count(array_filter($audit['issues'], fn($i) => ($i['severity'] ?? 'error') === 'error')) . ' 个必须修正的问题',
            'data' => $audit,
            'refs' => [],
            'next' => $audit['ok'] ? ['submit_report'] : ['save_draft'],
            'warnings' => array_values(array_map(fn($i) => $i['message'], $audit['issues'])),
        ];
    }

    private function submitReport(array $args): array
    {
        $draft = trim((string)($args['draft'] ?? ''));
        if ($draft === '') return $this->error('EMPTY_DRAFT', '没有可提交的稿子', ['save_draft']);
        $evidence = $args['evidence'] ?? [];
        if (!is_array($evidence)) $evidence = [];
        $audit = (new DraftAudit($this->requireChart(), $this->question, $this->resolveCategory(), $this->gender))->audit($draft, $evidence);
        if (!$audit['ok']) {
            return [
                'ok' => false,
                'error' => 'AUDIT_FAILED',
                'message' => '提交被拒绝：还有必须修正的问题',
                'data' => $audit,
                'suggested' => ['save_draft', 'audit_draft'],
            ];
        }
        return $this->envelope('已提交解卦稿', [
            'final' => true,
            'markdown' => $this->humanizeCitations($draft, $evidence),
            'audit' => $audit,
            'chart_hash' => $audit['chart_hash'],
        ], [], []);
    }

    /**
     * 把面向内部审计的 [S1] 引用标记替换成人可读的《书名》。
     * 审计仍在原始稿上执行；这里只清洗最终展示，不能反过来削弱引用校验。
     */
    private function humanizeCitations(string $draft, array $evidence): string
    {
        $books = [];
        foreach ($evidence as $item) {
            if (!is_array($item)) continue;
            $citation = strtoupper(trim((string)($item['citation'] ?? '')));
            $book = trim((string)($item['book'] ?? ''));
            if ($citation !== '' && $book !== '') $books[$citation] = $book;
        }

        return preg_replace_callback('/\[(S\d+)\]/u', function (array $m) use ($books): string {
            $key = strtoupper($m[1]);
            return isset($books[$key]) ? '《' . $books[$key] . '》' : '';
        }, $draft) ?? $draft;
    }

    private function relation(string $subject, string $object): string
    {
        if ($subject === '' || $object === '') return '未知';
        if ($subject === $object) return '比和';
        if ((self::SHENG[$subject] ?? '') === $object) return '生';
        if ((self::SHENG[$object] ?? '') === $subject) return '受生';
        if ((self::KE[$subject] ?? '') === $object) return '克';
        if ((self::KE[$object] ?? '') === $subject) return '受克';
        return '无涉';
    }
}
