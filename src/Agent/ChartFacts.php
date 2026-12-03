<?php

namespace LiuYao\Agent;

use LiuYao\Application\Service\NajiaService;
use LiuYao\Domain\Constants\WuxingConst;

/**
 * 六爻解卦「事实层」
 *
 * 只从排盘结果中提取可核验的事实，并按固定规则给出用神、旺衰、动变、应期候选。
 * 不生成结论文本，不做任何排盘改动。
 */
class ChartFacts
{
    private const SHENG = ['木' => '火', '火' => '土', '土' => '金', '金' => '水', '水' => '木'];
    private const KE    = ['木' => '土', '土' => '水', '水' => '火', '火' => '金', '金' => '木'];
    private const DIZHI_WUXING = [
        '子' => '水', '丑' => '土', '寅' => '木', '卯' => '木', '辰' => '土', '巳' => '火',
        '午' => '火', '未' => '土', '申' => '金', '酉' => '金', '戌' => '土', '亥' => '水',
    ];
    private const HE = ['子' => '丑', '丑' => '子', '寅' => '亥', '卯' => '戌', '辰' => '酉', '巳' => '申', '午' => '未', '未' => '午', '申' => '巳', '酉' => '辰', '戌' => '卯', '亥' => '寅'];
    private const CHONG = ['子' => '午', '丑' => '未', '寅' => '申', '卯' => '酉', '辰' => '戌', '巳' => '亥', '午' => '子', '未' => '丑', '申' => '寅', '酉' => '卯', '戌' => '辰', '亥' => '巳'];
    private const HAI = ['子' => '未', '丑' => '午', '寅' => '巳', '卯' => '辰', '辰' => '卯', '巳' => '寅', '午' => '丑', '未' => '子', '申' => '亥', '酉' => '戌', '戌' => '酉', '亥' => '申'];
    private const GAN = ['甲', '乙', '丙', '丁', '戊', '己', '庚', '辛', '壬', '癸'];
    private const ZHI = ['子', '丑', '寅', '卯', '辰', '巳', '午', '未', '申', '酉', '戌', '亥'];
    private const CHANGSHENG = ['长生', '沐浴', '冠带', '临官', '帝旺', '衰', '病', '死', '墓', '绝', '胎', '养'];
    private const CHANGSHENG_START = ['金' => '巳', '木' => '亥', '火' => '寅', '水' => '申', '土' => '申'];
    private const TRIGRAM_NAMES = ['☰' => '乾', '☱' => '兑', '☲' => '离', '☳' => '震', '☴' => '巽', '☵' => '坎', '☶' => '艮', '☷' => '坤'];

    private array $chart;
    private string $question;
    private string $category;
    private string $gender;
    private array $yaos = [];
    private int $shiIndex = -1;
    private int $yingIndex = -1;
    private string $gongWuxing = '';
    private string $monthZhi = '';
    private string $dayZhi = '';
    private array $kong = [];

    public function __construct(array $chart, string $question, string $category, string $gender = '未指定')
    {
        $this->chart = $chart;
        $this->question = trim($question);
        $this->category = $category !== '' ? $category : '其他';
        $this->gender = $gender;
        $this->yaos = array_values($chart['yaos'] ?? []);
        foreach ($this->yaos as $i => $y) {
            if (($y['shiYing'] ?? '') === '世') $this->shiIndex = $i;
            if (($y['shiYing'] ?? '') === '应') $this->yingIndex = $i;
        }
        $this->gongWuxing = $chart['bengua']['wuxing'] ?? '';
        $this->monthZhi = $chart['yuejian'] ?? '';
        $this->dayZhi = $chart['richen'] ?? '';
        $this->kong = ChartTool::parseKong((string)($chart['xunkong'] ?? ''));
    }

    public static function elementOfBranch(string $zhi): string
    {
        return self::DIZHI_WUXING[$zhi] ?? '';
    }

    /**
     * 主体对客体的五行作用。
     * @return string 生 / 克 / 比和 / 受生 / 受克
     */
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

    private function liuqinOf(string $element): string
    {
        return WuxingConst::LIUQIN_MAP[$this->gongWuxing][$element] ?? '未知';
    }

    /**
     * 问题里写了相对日期/绝对日期时，先换算成具体的流日干支。
     * 六爻问“明天适不适合”属于定日问题，不应拿远期应期表来替代。
     */
    private function targetDates(): array
    {
        $resolved = DateResolver::resolve($this->question, (string)($this->chart['time'] ?? ''), 'chart');
        if (empty($resolved['ok'])) {
            return [];
        }

        return [[
            'label' => $resolved['label'],
            'solar' => $resolved['solar'],
            'day_ganzhi' => $resolved['day_ganzhi'],
            'day_zhi' => $resolved['day_zhi'],
            'day_wuxing' => $resolved['day_wuxing'],
            'weekday' => $resolved['weekday'],
            'offset_days' => $resolved['offset_days'],
        ]];
    }

    private function yongshenRole(): string
    {
        // “其他”里的饮食消费类问题，妻财为食物/花费，子孙为口福/消化，
        // 不能一律用世爻代替用神。
        if (in_array($this->category, ['其他', '饮食'], true)
            && preg_match('/吃|喝|餐|自助|美食|饮食|口味|火锅|烧烤|猪杂/u', $this->question)) {
            return '妻财';
        }

        switch ($this->category) {
            case '财运': return '妻财';
            case '事业': return '官鬼';
            case '感情':
            case '婚姻':
                if ($this->gender === '男') return '妻财';
                if ($this->gender === '女') return '官鬼';
                return '应';
            case '疾病': return '官鬼';
            case '出行':
            case '谋事':
            case '其他': return '世';
            case '饮食': return '妻财';
            case '行人': return '应';
            case '失物': return '妻财';
            case '官讼': return '官鬼';
            case '考试': return '父母';
            default: return '世';
        }
    }

    private function isInstantChoice(): bool
    {
        return (bool)preg_match('/中午|午饭|早饭|晚饭|夜宵|现在.*(吃|去)|吃什么|去哪吃|点外卖|喝什么/u', $this->question);
    }

    private function yaoSummary(int $i): ?array
    {
        if ($i < 0 || !isset($this->yaos[$i])) return null;
        $y = $this->yaos[$i];
        return [
            'index' => $i,
            'position' => $y['position'] ?? '',
            'liuqin' => $y['liuqin'] ?? '',
            'dizhi' => $y['dizhi'] ?? '',
            'wuxing' => $y['wuxing'] ?? '',
            'animal' => $y['animal'] ?? '',
            'moving' => !empty($y['isMoving']),
            'shiying' => $y['shiYing'] ?? '',
            'fushen' => $y['fushen'] ?? '',
            'changsheng_day' => $y['shiErGong'] ?? '',
        ];
    }

    /** 伏神字符串形如 "子水 父母" */
    private function parseFushen(string $raw): ?array
    {
        if (!preg_match('/([子丑寅卯辰巳午未申酉戌亥])([金木水火土])\s*([父母兄弟子孙妻财官鬼]{2})/u', $raw, $m)) {
            return null;
        }
        return ['dizhi' => $m[1], 'wuxing' => $m[2], 'liuqin' => $m[3]];
    }

    private function findYongshen(string $target): array
    {
        if ($target === '世' || $target === '应') {
            $idx = $target === '世' ? $this->shiIndex : $this->yingIndex;
            $liuqin = $idx >= 0 ? ($this->yaos[$idx]['liuqin'] ?? $target) : $target;
            return ['mode' => $target === '世' ? '持世' : '应爻', 'liuqin' => $liuqin, 'indices' => $idx >= 0 ? [$idx] : []];
        }
        $indices = [];
        foreach ($this->yaos as $i => $y) {
            if (($y['liuqin'] ?? '') === $target) $indices[] = $i;
        }
        return ['mode' => $indices ? '明现' : '不上卦', 'liuqin' => $target, 'indices' => $indices];
    }

    private function findFushen(string $target): ?array
    {
        foreach ($this->yaos as $i => $y) {
            $f = $this->parseFushen($y['fushen'] ?? '');
            if ($f && $f['liuqin'] === $target) {
                $fei = $this->yaoSummary($i);
                $fei['kong'] = in_array($fei['dizhi'] ?? '', $this->kong, true);
                $fei['month_po'] = $this->monthZhi !== '' && (self::CHONG[$fei['dizhi'] ?? ''] ?? '') === $this->monthZhi;
                $fei['day_chong'] = $this->dayZhi !== '' && (self::CHONG[$fei['dizhi'] ?? ''] ?? '') === $this->dayZhi;
                $fei['day_relation'] = $this->relation(self::DIZHI_WUXING[$this->dayZhi] ?? '', $fei['wuxing'] ?? '');
                return ['index' => $i, 'fei' => $fei, 'fushen' => $f];
            }
        }
        return null;
    }

    /** 全卦伏神列表：即使采用神，也要让模型看到盘面还有哪些伏神 */
    private function allFushen(): array
    {
        $out = [];
        $monthWx = self::DIZHI_WUXING[$this->monthZhi] ?? '';
        $dayWx = self::DIZHI_WUXING[$this->dayZhi] ?? '';
        $relLabels = [
            '生' => '飞神生伏神',
            '克' => '飞神克伏神',
            '受生' => '伏神生飞神',
            '受克' => '伏神克飞神',
            '比和' => '飞神与伏神比和',
        ];
        foreach ($this->yaos as $y) {
            $f = $this->parseFushen($y['fushen'] ?? '');
            if ($f) {
                $feiDizhi = $y['dizhi'] ?? '';
                $feiWuxing = $y['wuxing'] ?? '';
                $feiRel = $this->relation($feiWuxing, $f['wuxing']);
                $out[] = [
                    'position' => $y['position'] ?? '',
                    'hidden_under' => $feiDizhi . $feiWuxing . ' ' . ($y['liuqin'] ?? ''),
                    'fei_dizhi' => $feiDizhi,
                    'fei_wuxing' => $feiWuxing,
                    'fei_liuqin' => $y['liuqin'] ?? '',
                    'fei_relation' => $feiRel,
                    'fei_relation_text' => $relLabels[$feiRel] ?? '',
                    'chong_fei' => (self::CHONG[$f['dizhi']] ?? '') === $feiDizhi,
                    'fei_kong' => in_array($feiDizhi, $this->kong, true),
                    'fei_month_po' => $this->monthZhi !== '' && (self::CHONG[$feiDizhi] ?? '') === $this->monthZhi,
                    'fei_day_chong' => $this->dayZhi !== '' && (self::CHONG[$feiDizhi] ?? '') === $this->dayZhi,
                    'fei_day_hai' => $this->dayZhi !== '' && (self::HAI[$feiDizhi] ?? '') === $this->dayZhi,
                    'fei_changsheng_day' => $this->changshengState($feiWuxing, $this->dayZhi),
                    'fei_month_relation' => $this->relation($monthWx, $feiWuxing),
                    'fei_day_relation' => $this->relation($dayWx, $feiWuxing),
                    'dizhi' => $f['dizhi'],
                    'wuxing' => $f['wuxing'],
                    'liuqin' => $f['liuqin'],
                    'fushen_kong' => in_array($f['dizhi'], $this->kong, true),
                    'fushen_month_po' => $this->monthZhi !== '' && (self::CHONG[$f['dizhi']] ?? '') === $this->monthZhi,
                    'fushen_day_chong' => $this->dayZhi !== '' && (self::CHONG[$f['dizhi']] ?? '') === $this->dayZhi,
                    'fushen_day_hai' => $this->dayZhi !== '' && (self::HAI[$f['dizhi']] ?? '') === $this->dayZhi,
                    'fushen_changsheng_day' => $this->changshengState($f['wuxing'], $this->dayZhi),
                    'month_relation' => $this->relation($monthWx, $f['wuxing']),
                    'day_relation' => $this->relation($dayWx, $f['wuxing']),
                ];
            }
        }
        return $out;
    }

    /**
     * 月令五行旺衰：旺、相、休、囚、死。
     * 断卦旺衰以月令为纲；十二长生只作日建/月建辅助，不能代替月令旺衰。
     */
    private function seasonState(string $wuxing, string $monthZhi): string
    {
        $season = match ($monthZhi) {
            '寅', '卯' => '春',
            '巳', '午' => '夏',
            '申', '酉' => '秋',
            '亥', '子' => '冬',
            '辰', '戌', '丑', '未' => '四季',
            default => '',
        };
        if ($season === '') return '';

        $table = [
            '春' => ['木' => '旺', '火' => '相', '水' => '休', '金' => '囚', '土' => '死'],
            '夏' => ['火' => '旺', '土' => '相', '木' => '休', '水' => '囚', '金' => '死'],
            '秋' => ['金' => '旺', '水' => '相', '土' => '休', '火' => '囚', '木' => '死'],
            '冬' => ['水' => '旺', '木' => '相', '金' => '休', '土' => '囚', '火' => '死'],
            '四季' => ['土' => '旺', '金' => '相', '火' => '休', '木' => '囚', '水' => '死'],
        ];

        return $table[$season][$wuxing] ?? '';
    }

    private function changshengState(string $wuxing, string $zhi): string
    {
        $start = self::CHANGSHENG_START[$wuxing] ?? null;
        if (!$start || $zhi === '') return '未知';
        $all = array_keys(self::DIZHI_WUXING);
        $si = array_search($start, $all, true);
        $zi = array_search($zhi, $all, true);
        if ($si === false || $zi === false) return '未知';
        $offset = (($zi - $si) % 12 + 12) % 12;
        return self::CHANGSHENG[$offset] ?? '未知';
    }

    /**
     * 用神旺衰：月建为纲、日辰为主。
     * 关系以此爻（用神）为主体，标注"月建生用 / 用神生月建"的区别。
     */
    private function judgeWangshuai(array $primary, bool $isFushen, ?array $fei): array
    {
        $score = 0;
        $items = [];
        $dizhi = $primary['dizhi'];
        $wuxing = $primary['wuxing'];
        $moving = $primary['moving'];
        $monthWx = self::DIZHI_WUXING[$this->monthZhi] ?? '';
        $dayWx = self::DIZHI_WUXING[$this->dayZhi] ?? '';

        // 月建
        $mRel = $this->relation($monthWx, $wuxing);
        if ($mRel === '生') { $score += 2; $items[] = "月建{$this->monthZhi}（{$monthWx}）生用神{$wuxing}，得令而旺"; }
        elseif ($mRel === '比和') { $score += 2; $items[] = "月建{$this->monthZhi}与用神同气（{$wuxing}），旺相"; }
        elseif ($mRel === '克') { $score -= 2; $items[] = "月建{$this->monthZhi}（{$monthWx}）克用神{$wuxing}，失令受制"; }
        elseif ($mRel === '受生') { $score -= 1; $items[] = "用神{$wuxing}生月建，力量外泄，偏耗"; }
        elseif ($mRel === '受克') { $score -= 2; $items[] = "用神{$wuxing}克月建{$this->monthZhi}（{$monthWx}），反耗失令"; }

        if ($this->monthZhi !== '' && (self::CHONG[$dizhi] ?? '') === $this->monthZhi) {
            $score -= 3;
            $items[] = "用神{$dizhi}被月建{$this->monthZhi}冲，为月破，力量大损";
        }

        // 日辰
        $dRel = $this->relation($dayWx, $wuxing);
        if ($dRel === '生') { $score += 2; $items[] = "日辰{$this->dayZhi}（{$dayWx}）生用神，得日助"; }
        elseif ($dRel === '比和') { $score += 2; $items[] = "日辰{$this->dayZhi}与用神同气，有气"; }
        elseif ($dRel === '克') { $score -= 2; $items[] = "日辰{$this->dayZhi}（{$dayWx}）克用神，受日制"; }
        elseif ($dRel === '受生') { $score -= 1; $items[] = "用神生日辰，力有耗散"; }

        if ($this->dayZhi !== '' && (self::CHONG[$dizhi] ?? '') === $this->dayZhi) {
            if ($moving) { $score -= 2; $items[] = "用神动而被日辰{$this->dayZhi}冲，动而受挫"; }
            elseif ($score >= 2) { $score += 1; $items[] = "用神静而被日辰冲，旺相为暗动，反有推动之力"; }
            elseif ($this->relation($dayWx, $wuxing) === '比和') {
                $score += 1;
                $items[] = "用神静而休囚，得日辰{$this->dayZhi}同气冲起，介于暗动与日破之间，力量有限";
            }
            else { $score -= 3; $items[] = "用神静而休囚，被日辰冲为日破"; }
        }

        if ($this->dayZhi !== '' && (self::HE[$dizhi] ?? '') === $this->dayZhi) {
            $score += 1;
            $items[] = "日辰{$this->dayZhi}合用神{$dizhi}，事有牵绊，进程偏缓";
        }

        $kong = in_array($dizhi, $this->kong, true);
        if ($kong) { $score -= 2; $items[] = "用神{$dizhi}落旬空（空亡），事多虚、易延迟，待出空或填实"; }

        $mu = WuxingConst::WUXING_RUMU[$wuxing] ?? '';
        if ($mu !== '' && ($mu === $this->dayZhi || $mu === $this->monthZhi)) {
            $score -= 2;
            $items[] = "用神{$wuxing}入墓于" . ($mu === $this->dayZhi ? '日辰' : '月建') . "{$mu}，受困待冲墓";
        }

        $season = $this->seasonState($wuxing, $this->monthZhi);
        if ($season !== '') {
            $items[] = "月令旺衰：用神{$wuxing}在{$this->monthZhi}月为「{$season}」";
        }

        $csMonth = $this->changshengState($wuxing, $this->monthZhi);
        $csDay = $this->changshengState($wuxing, $this->dayZhi);
        if ($csMonth !== '未知') {
            $items[] = "用神{$wuxing}十二长生：月建{$this->monthZhi}为「{$csMonth}」、日辰{$this->dayZhi}为「{$csDay}」，仅作辅助参考，不单独定旺衰";
        }

        if ($moving) { $score += 1; $items[] = '用神发动，事在动中求，力量有增'; }

        if ($isFushen && $fei) {
            $rel = $this->relation($fei['wuxing'], $wuxing);
            if ($rel === '生') { $score += 1; $items[] = "伏神得飞神{$fei['dizhi']}（{$fei['wuxing']}）生扶，伏而有气"; }
            elseif ($rel === '克') { $score -= 2; $items[] = "飞神{$fei['dizhi']}（{$fei['wuxing']}）克伏神，伏而受压，难以出头"; }
            elseif ($rel === '受克') { $score += 1; $items[] = "伏神克飞神，为「伏克飞神」，有出伏之象"; }
            elseif ($rel === '受生') { $score -= 1; $items[] = "伏神生飞神，为泄气，出伏乏力"; }

            $feiBroken = !empty($fei['month_po']) || !empty($fei['day_chong']);
            if ($feiBroken) {
                $score += 1;
                $reason = [];
                if (!empty($fei['month_po'])) $reason[] = '月破';
                if (!empty($fei['day_chong'])) $reason[] = '日冲';
                $items[] = "飞神{$fei['dizhi']}（{$fei['wuxing']}）" . implode('、', $reason) . "，飞神破散，伏神更易透出（飞破伏出）";
            }
            if (!empty($fei['kong'])) {
                $items[] = "飞神{$fei['dizhi']}旬空，伏神出头之象更明显";
            }
        }

        $level = $score >= 4 ? '旺' : ($score >= -1 ? '中' : '弱');
        return [
            'score' => $score,
            'level' => $level,
            'items' => $items,
            'kong' => $kong,
            'changsheng' => ['month' => $csMonth, 'day' => $csDay],
        ];
    }

    /** 原神、忌神、仇神（按六亲取） */
    private function judgeAssists(string $yongElement): array
    {
        $yuanElement = array_search($yongElement, self::SHENG, true) ?: null; // 生用神者
        $jiElement = array_search($yongElement, self::KE, true) ?: null;       // 克用神者
        $chouElement = $yuanElement ? (array_search($yuanElement, self::KE, true) ?: null) : null;

        $pack = function (?string $element, string $role) {
            if (!$element) return null;
            $liuqin = $this->liuqinOf($element);
            $yaos = [];
            foreach ($this->yaos as $i => $y) {
                if (($y['liuqin'] ?? '') === $liuqin) $yaos[] = $this->yaoSummary($i);
            }
            foreach ($this->allFushen() as $f) {
                if (($f['liuqin'] ?? '') !== $liuqin) continue;
                $yaos[] = [
                    'index' => -1,
                    'position' => $f['position'] . '伏神',
                    'liuqin' => $f['liuqin'],
                    'dizhi' => $f['dizhi'],
                    'wuxing' => $f['wuxing'],
                    'animal' => '',
                    'moving' => false,
                    'shiying' => '',
                    'fushen' => '伏于' . ($f['hidden_under'] ?? ''),
                    'changsheng_day' => $this->changshengState($f['wuxing'], $this->dayZhi),
                ];
            }
            return [
                'role' => $role,
                'liuqin' => $liuqin,
                'element' => $element,
                'yaos' => $yaos,
                'active' => (bool)array_filter($yaos, fn($y) => $y['moving']),
            ];
        };

        return [
            'yuan' => $pack($yuanElement, '原神'),
            'ji'   => $pack($jiElement, '忌神'),
            'chou' => $pack($chouElement, '仇神'),
        ];
    }

    /**
     * 变爻字段：新盘直接读 ChartTool 序列化结果；pre-#34 旧盘缺字段时做一次兼容推算。
     * fallback 只服务旧盘，正常新盘不会走这里。
     */
    private function bianFields(array $y, int $index, string $dizhi, string $wx): array
    {
        $bianZhi = (string)($y['bianDizhi'] ?? '');
        if ($bianZhi !== '' && $bianZhi !== '未知地支') {
            return [
                'dizhi' => $bianZhi,
                'wuxing' => $y['bianWuxing'] ?? self::DIZHI_WUXING[$bianZhi] ?? '',
                'liuqin' => $y['bianLiuqin'] ?? $this->liuqinOf($y['bianWuxing'] ?? self::DIZHI_WUXING[$bianZhi] ?? ''),
                'jin' => $y['bianJin'] ?? '',
                'kong' => (bool)($y['bianKong'] ?? false),
            ];
        }

        $upper = $this->chart['biangua']['upperSymbol'] ?? '';
        $lower = $this->chart['biangua']['lowerSymbol'] ?? '';
        $upper = self::TRIGRAM_NAMES[$upper] ?? $upper;
        $lower = self::TRIGRAM_NAMES[$lower] ?? $lower;
        $bianZhi = (new NajiaService())->assignDizhi($upper, $lower, $index);
        if ($bianZhi === '' || $bianZhi === '未知地支') {
            return [];
        }

        $bianWx = self::DIZHI_WUXING[$bianZhi] ?? '';
        $bianJin = '';
        if ((WuxingConst::PROGRESSION_MAP[$dizhi] ?? '') === $bianZhi) $bianJin = '化进神';
        elseif ((WuxingConst::PROGRESSION_MAP[$bianZhi] ?? '') === $dizhi) $bianJin = '化退神';

        return [
            'dizhi' => $bianZhi,
            'wuxing' => $bianWx,
            'liuqin' => $this->liuqinOf($bianWx),
            'jin' => $bianJin,
            'kong' => in_array($bianZhi, $this->kong, true),
        ];
    }

    /** 动爻与变爻 */
    private function judgeDongbian(string $yongElement, array $assists): array
    {
        $texts = [];
        $entries = [];
        $shiYao = $this->shiIndex >= 0 ? ($this->yaos[$this->shiIndex] ?? null) : null;

        foreach ($this->yaos as $i => $y) {
            if (empty($y['isMoving'])) continue;
            $dizhi = $y['dizhi'] ?? '';
            $wx = $y['wuxing'] ?? '';
            $rel = $this->relation($wx, $yongElement);
            $role = $y['liuqin'] ?? '';
            $monthPo = $this->monthZhi !== '' && (self::CHONG[$dizhi] ?? '') === $this->monthZhi;
            $dayMu = (WuxingConst::WUXING_RUMU[$wx] ?? '') === $this->dayZhi;
            $chongShi = $shiYao !== null && (self::CHONG[$dizhi] ?? '') === ($shiYao['dizhi'] ?? '');
            $heShi = $shiYao !== null && (self::HE[$dizhi] ?? '') === ($shiYao['dizhi'] ?? '');

            $entry = [
                'index' => $i,
                'position' => $y['position'] ?? '',
                'liuqin' => $role,
                'dizhi' => $dizhi,
                'wuxing' => $wx,
                'animal' => $y['animal'] ?? '',
                'relation_to_yongshen' => $rel,
                'month_po' => $monthPo,
                'day_mu' => $dayMu,
                'chong_shi' => $chongShi,
                'he_shi' => $heShi,
                'bian' => null,
            ];

            $text = "{$entry['position']}{$role}{$dizhi}{$wx}动";
            if (!empty($entry['animal'])) $text .= "（{$entry['animal']}）";
            if ($monthPo) $text .= "，临月破";
            if ($dayMu) $text .= "，入日墓";
            if ($chongShi) $text .= "，直冲世爻" . ($shiYao['dizhi'] ?? '') . ($shiYao['wuxing'] ?? '') . "，主自己摇摆或临事变动";
            if ($heShi) $text .= "，与世爻" . ($shiYao['dizhi'] ?? '') . ($shiYao['wuxing'] ?? '') . "相合，主牵连或被人带动";
            if ($rel === '生') $text .= "，生用神{$yongElement}，为助";
            elseif ($rel === '克') $text .= "，克用神{$yongElement}，为阻";
            elseif ($rel === '比和') $text .= "，与用神同气，为帮";
            elseif ($rel === '受生') $text .= "，用神生此爻，力量外泄";
            elseif ($rel === '受克') $text .= "，用神克此爻，尚能制之";

            $bian = $this->bianFields($y, $i, $dizhi, $wx);
            $bianZhi = $bian['dizhi'] ?? '';
            if ($bianZhi !== '') {
                $bianWx = $bian['wuxing'] ?? '';
                $bianLiuqin = $bian['liuqin'] ?? '';
                $bianJin = $bian['jin'] ?? '';
                $bianKong = (bool)($bian['kong'] ?? false);
                $backRel = $this->relation($bianWx, $wx);
                $toYong = $this->relation($bianWx, $yongElement);
                $bianXing = in_array($dizhi . $bianZhi, ['寅巳', '巳寅', '丑戌', '戌未', '未丑', '子卯', '卯子'], true) ? '相刑' : '';

                $entry['bian'] = [
                    'dizhi' => $bianZhi,
                    'wuxing' => $bianWx,
                    'liuqin' => $bianLiuqin,
                    'back_relation' => $backRel,
                    'to_yongshen' => $toYong,
                    'jin' => $bianJin,
                    'xing' => $bianXing,
                    'kong' => $bianKong,
                ];

                $text .= "；变{$bianZhi}{$bianWx}（{$bianLiuqin}）";
                if ($bianXing) $text .= "，{$bianZhi}{$dizhi}{$bianXing}";
                if ($backRel === '生') $text .= "，回头生本爻，力量增强";
                elseif ($backRel === '克') $text .= "，回头克本爻，动而受挫";
                elseif ($backRel === '受生') $text .= "，本爻生变爻，力量外泄";
                if ($bianJin) $text .= "，{$bianJin}，力量" . ($bianJin === '化进神' ? '递增' : '递减');
                if ($bianKong) $text .= "，变爻旬空，事虚待时";
                if ($toYong === '生') $text .= "，变爻生用神";
                elseif ($toYong === '克') $text .= "，变爻克用神";
            }
            $texts[] = $text;
            $entries[] = $entry;
        }

        foreach (['yuan', 'ji', 'chou'] as $k) {
            $info = $assists[$k] ?? null;
            if ($info && $info['active']) {
                $texts[] = "{$info['role']}{$info['liuqin']}（{$info['element']}）发动，" . ($k === 'ji' ? '克用神，主阻力' : ($k === 'yuan' ? '生用神，主助力' : '克原神，断助力'));
            }
        }

        return ['items' => $texts, 'entries' => $entries];
    }

    /** 六冲 / 六合 卦（内外卦对应爻位两两冲合） */
    private function guaChongHe(): array
    {
        $flags = [];
        if (count($this->yaos) === 6) {
            $chong = true;
            $he = true;
            for ($i = 0; $i < 3; $i++) {
                $a = $this->yaos[$i]['dizhi'] ?? '';
                $b = $this->yaos[$i + 3]['dizhi'] ?? '';
                if ((self::CHONG[$a] ?? '') !== $b) $chong = false;
                if ((self::HE[$a] ?? '') !== $b) $he = false;
            }
            if ($chong) $flags[] = '六冲卦：内外卦对应爻位相冲，主散、主快、主变动';
            if ($he) $flags[] = '六合卦：内外卦对应爻位相合，主成、主缓、主牵绊';
        }
        return $flags;
    }

    private function shiYingRelation(): array
    {
        $s = $this->yaoSummary($this->shiIndex);
        $y = $this->yaoSummary($this->yingIndex);
        if (!$s || !$y) return ['text' => '世应不全', 'relation' => '未知', 'chong' => false, 'he' => false];
        $rel = $this->relation($s['wuxing'], $y['wuxing']);
        $extra = '';
        $chong = ($s['dizhi'] !== '' && (self::CHONG[$s['dizhi']] ?? '') === $y['dizhi']);
        $he = ($s['dizhi'] !== '' && (self::HE[$s['dizhi']] ?? '') === $y['dizhi']);
        if ($chong) $extra = '，世应相冲';
        elseif ($he) $extra = '，世应相合';
        $relText = $rel === '受生' ? '应生世' : ($rel === '受克' ? '应克世' : ($rel === '生' ? '世生应' : $rel));
        return [
            'text' => "世爻{$s['liuqin']}{$s['dizhi']}{$s['wuxing']} 与 应爻{$y['liuqin']}{$y['dizhi']}{$y['wuxing']}：{$relText}{$extra}",
            'relation' => $rel,
            'chong' => $chong,
            'he' => $he,
        ];
    }

    private function gzList(): array
    {
        $out = [];
        for ($i = 0; $i < 60; $i++) $out[$i] = self::GAN[$i % 10] . self::ZHI[$i % 12];
        return $out;
    }

    private function dayGanzhi(): string
    {
        if (preg_match('/([甲乙丙丁戊己庚辛壬癸][子丑寅卯辰巳午未申酉戌亥])日/u', $this->chart['ganzhi'] ?? '', $m)) {
            return $m[1];
        }
        return '';
    }

    /** 未来 60 日内该地支对应的具体日期（最多 2 个） */
    private function futureDates(string $zhi, int $max = 2): array
    {
        if ($zhi === '') return [];
        $gz = $this->gzList();
        $cur = array_search($this->dayGanzhi(), $gz, true);
        if ($cur === false) return [];
        $timeStr = $this->chart['time'] ?? '';
        $base = \DateTime::createFromFormat('Y年m月d日 H:i:s', $timeStr)
            ?: \DateTime::createFromFormat('Y年m月d日', $timeStr)
            ?: new \DateTime('now', new \DateTimeZone('Asia/Shanghai'));
        $dates = [];
        for ($d = 1; $d <= 60 && count($dates) < $max; $d++) {
            if (self::ZHI[($cur + $d) % 12] === $zhi) {
                $dt = (clone $base)->modify("+{$d} days");
                $dates[] = $dt->format('m月d日') . '（' . $gz[($cur + $d) % 60] . '日，' . $d . '天后）';
            }
        }
        return $dates;
    }

    /** 应期候选 */
    private function judgeYingqi(array $primary, bool $isFushen, ?array $fei, array $wangshuai, array $assists): array
    {
        $out = [];
        $dizhi = $primary['dizhi'];
        $wuxing = $primary['wuxing'];

        $add = function (string $zhi, string $reason) use (&$out) {
            if ($zhi === '' || isset($out[$zhi])) return;
            $out[$zhi] = ['zhi' => $zhi, 'reason' => $reason, 'dates' => $this->futureDates($zhi)];
        };

        if ($wangshuai['kong']) {
            $add(self::CHONG[$dizhi] ?? '', '用神旬空，冲空之日');
            $add($dizhi, '用神旬空，填实（值日）之日');
        }

        if ($this->monthZhi !== '' && (self::CHONG[$dizhi] ?? '') === $this->monthZhi) {
            $add($dizhi, '用神月破，实破（值日）之日');
            $add(self::HE[$this->monthZhi] ?? '', '用神月破，合破（合月建）之日');
        }

        if ($isFushen && $fei) {
            $add($dizhi, '用神伏藏，伏神值日（出伏）之日');
            $add(self::CHONG[$fei['dizhi']] ?? '', '冲飞神之日，伏神易出');
            $add($fei['dizhi'], '飞神值日，伏神借势而出');
        }

        $mu = WuxingConst::WUXING_RUMU[$wuxing] ?? '';
        if ($mu !== '' && ($mu === $this->monthZhi || $mu === $this->dayZhi)) {
            $add(self::CHONG[$mu] ?? '', '用神入墓，冲墓之日');
        }

        if ($wangshuai['level'] === '旺') {
            $add($dizhi, '用神旺相，值日而成');
            $add(self::HE[$dizhi] ?? '', '用神旺相，合日而应');
            $add(self::CHONG[$dizhi] ?? '', '用神旺相，冲则动，冲日可应');
        } elseif ($wangshuai['level'] === '弱') {
            $add(self::HE[$dizhi] ?? '', '用神弱，待合日缓其势');
            $add($dizhi, '用神弱，值日或有转机（需结合他爻）');
        } else {
            $add($dizhi, '用神中和，值日应事');
            $add(self::HE[$dizhi] ?? '', '用神中和，合日应事');
        }

        $ji = $assists['ji'] ?? null;
        if ($ji && $ji['active'] && $ji['element']) {
            $keJi = array_search($ji['element'], self::KE, true) ?: '';
            foreach (WuxingConst::WUXING_BRANCHES[$keJi] ?? [] as $z) {
                $add($z, "忌神{$ji['liuqin']}发动，{$keJi}日制忌神，阻力可解");
            }
        }

        $rows = array_values($out);
        usort($rows, fn($a, $b) => count($b['dates']) <=> count($a['dates']));
        return array_slice($rows, 0, 4);
    }

    public function build(): array
    {
        $target = $this->yongshenRole();
        $found = $this->findYongshen($target);
        $fushenAll = $this->allFushen();

        $candidates = [];
        foreach ($found['indices'] as $i) {
            $c = $this->yaoSummary($i);
            if ($c) $candidates[] = $c;
        }

        $primary = null;
        $isFushen = false;
        $fei = null;
        $note = '';
        $fushenInfo = null;

        if (!empty($candidates)) {
            $best = null;
            $bestScore = -999;
            foreach ($candidates as $c) {
                $s = ($c['moving'] ? 3 : 0)
                    + (in_array($c['shiying'], ['世', '应'], true) ? 2 : 0)
                    + (in_array($c['dizhi'], $this->kong, true) ? -2 : 0);
                if ($s > $bestScore) { $bestScore = $s; $best = $c; }
            }
            $primary = $best;
            if (count($candidates) > 1) {
                $note = '用神两现（' . implode('、', array_map(fn($c) => $c['position'] . $c['dizhi'], $candidates)) . '），取' . $best['position'] . '为主，另一现作参考';
            }
        } else {
            $fushenInfo = $this->findFushen($found['liuqin']);
            if ($fushenInfo) {
                $isFushen = true;
                $fei = $fushenInfo['fei'];
                $primary = [
                    'index' => $fushenInfo['index'],
                    'position' => $fushenInfo['fei']['position'],
                    'liuqin' => $fushenInfo['fushen']['liuqin'],
                    'dizhi' => $fushenInfo['fushen']['dizhi'],
                    'wuxing' => $fushenInfo['fushen']['wuxing'],
                    'animal' => '',
                    'moving' => false,
                    'shiying' => $fushenInfo['fei']['shiying'],
                    'fushen' => '',
                    'changsheng_day' => $this->changshengState($fushenInfo['fushen']['wuxing'], $this->dayZhi),
                ];
                $note = "用神{$found['liuqin']}不上卦，伏于{$fushenInfo['fei']['position']}{$fushenInfo['fei']['liuqin']}{$fushenInfo['fei']['dizhi']}之下，取伏神";
            } else {
                $note = "用神{$found['liuqin']}不上卦且无伏神，事多难凭，需改问或另择用神";
            }
        }

        $wangshuai = ['score' => 0, 'level' => '未知', 'items' => [], 'kong' => false, 'changsheng' => []];
        $assists = ['yuan' => null, 'ji' => null, 'chou' => null];
        $dongbian = ['items' => [], 'entries' => []];
        $yingqi = [];
        if ($primary) {
            $wangshuai = $this->judgeWangshuai($primary, $isFushen, $fei);
            $assists = $this->judgeAssists($primary['wuxing']);
            $dongbian = $this->judgeDongbian($primary['wuxing'], $assists);
            $yingqi = $this->judgeYingqi($primary, $isFushen, $fei, $wangshuai, $assists);
        }

        $targetDates = $this->targetDates();
        if ($this->isInstantChoice()) {
            // 即时择选（如中午吃什么）不需要远期应期，避免模型把日辰候选当“择日”。
            // 指定日期仍由 target_dates 提供；这里只清空远期应期候选。
            $yingqi = [];
        }
        if ($primary) {
            $relLabels = [
                '生' => '日辰生用神',
                '克' => '日辰克用神',
                '受生' => '用神生日辰',
                '受克' => '用神克日辰',
                '比和' => '日辰与用神比和',
            ];
            foreach ($targetDates as &$td) {
                $rel = $this->relation($td['day_wuxing'], $primary['wuxing']);
                $td['relation_to_yongshen'] = $rel;
                $td['relation_text'] = $relLabels[$rel] ?? '';
                $td['chong_yongshen'] = (self::CHONG[$primary['dizhi']] ?? '') === $td['day_zhi'];
                $td['he_yongshen'] = (self::HE[$primary['dizhi']] ?? '') === $td['day_zhi'];
                $td['fushen_relations'] = [];
                $fRelLabels = [
                    '生' => '日辰生伏神',
                    '克' => '日辰克伏神',
                    '受生' => '伏神生日辰',
                    '受克' => '伏神克日辰',
                    '比和' => '日辰与伏神比和',
                ];
                foreach ($fushenAll as $f) {
                    $fRel = $this->relation($td['day_wuxing'], $f['wuxing']);
                    $td['fushen_relations'][] = [
                        'liuqin' => $f['liuqin'],
                        'dizhi' => $f['dizhi'],
                        'wuxing' => $f['wuxing'],
                        'relation' => $fRel,
                        'relation_text' => $fRelLabels[$fRel] ?? '',
                        'chong' => (self::CHONG[$f['dizhi']] ?? '') === $td['day_zhi'],
                        'hai' => (self::HAI[$f['dizhi']] ?? '') === $td['day_zhi'],
                        'changsheng_day' => $this->changshengState($f['wuxing'], $td['day_zhi']),
                        'kong_now' => !empty($f['fushen_kong']),
                    ];
                }
            }
            unset($td);
        }

        $special = array_merge($this->guaChongHe(), array_values(array_filter([
            !empty($this->chart['sanhe']) ? '三合局：' . $this->chart['sanhe'] : null,
            !empty($this->chart['fanfuYin']) ? '反吟伏吟：' . $this->chart['fanfuYin'] : null,
        ])));
        foreach ($this->yaos as $y) {
            $dizhi = $y['dizhi'] ?? '';
            $flags = [];
            if (in_array($dizhi, $this->kong, true)) $flags[] = '旬空';
            if ($this->monthZhi !== '' && (self::CHONG[$dizhi] ?? '') === $this->monthZhi) $flags[] = '月破';
            if ($this->dayZhi !== '' && (self::CHONG[$dizhi] ?? '') === $this->dayZhi) $flags[] = '日冲';
            if ($flags) {
                $special[] = ($y['position'] ?? '') . ($y['liuqin'] ?? '') . $dizhi . ($y['wuxing'] ?? '') . '：' . implode('、', $flags);
            }
        }
        $shiYao = $this->yaoSummary($this->shiIndex);
        if ($shiYao && $this->dayZhi !== '' && (self::HAI[$shiYao['dizhi']] ?? '') === $this->dayZhi) {
            $special[] = "日辰{$this->dayZhi}与世爻{$shiYao['dizhi']}相害（相穿），主身心不够舒展或临事纠结";
        }

        $shiYing = $this->shiYingRelation();
        $lines = $this->buildLines($found, $primary, $note, $wangshuai, $assists, $targetDates, $yingqi, $special, $shiYing, $dongbian, $isFushen);

        return [
            'question' => $this->question,
            'category' => $this->category,
            'gender' => $this->gender,
            'time' => $this->chart['time'] ?? '',
            'ganzhi' => $this->chart['ganzhi'] ?? '',
            'xunkong' => $this->chart['xunkong'] ?? '',
            'month' => ['zhi' => $this->monthZhi, 'wuxing' => self::DIZHI_WUXING[$this->monthZhi] ?? ''],
            'day' => ['zhi' => $this->dayZhi, 'wuxing' => self::DIZHI_WUXING[$this->dayZhi] ?? ''],
            'bengua' => $this->chart['bengua'] ?? [],
            'biangua' => $this->chart['biangua'] ?? [],
            'shi' => $this->yaoSummary($this->shiIndex),
            'ying' => $this->yaoSummary($this->yingIndex),
            'shiying' => $shiYing,
            'yongshen' => [
                'target' => $target,
                'liuqin' => $found['liuqin'],
                'mode' => $isFushen ? '伏藏' : ($primary ? '明现' : $found['mode']),
                'primary' => $primary,
                'candidates' => $candidates,
                'fushen' => $fushenInfo['fushen'] ?? null,
                'fei' => $fei,
                'note' => $note,
            ],
            'fushen_all' => $fushenAll,
            'wangshuai' => $wangshuai,
            'assists' => $assists,
            'dongbian' => $dongbian,
            'special' => $special,
            'target_dates' => $targetDates,
            'yingqi' => $yingqi,
            'lines' => $lines,
        ];
    }

    private function buildLines(array $found, ?array $primary, string $note, array $ws, array $assists, array $targetDates, array $yingqi, array $special, array $shiYing, array $dongbian, bool $isFushen): array
    {
        $lines = [];
        $lines['立题'] = [
            "所问：{$this->question}",
            "类别：{$this->category}；用神取「{$found['liuqin']}」" . ($this->gender !== '未指定' ? "；求测人性别：{$this->gender}" : ''),
        ];

        if ($primary && !$isFushen) {
            $lines['取用神'] = [
                "用神{$found['liuqin']}临{$primary['position']}" . (in_array($primary['shiying'], ['世', '应'], true) ? "（{$primary['shiying']}）" : '') . "，{$primary['dizhi']}{$primary['wuxing']}" . ($primary['moving'] ? '，发动' : '，安静'),
                $note ?: '用神明现，无需借伏',
                $shiYing['text'],
            ];
        } elseif ($primary && $isFushen) {
            $lines['取用神'] = [$note, $shiYing['text']];
        } else {
            $lines['取用神'] = [$note, $shiYing['text']];
        }

        $fushen = $this->allFushen();
        if ($fushen) {
            $lines['伏神'] = array_map(
                function ($f) {
                    $text = $f['position'] . '下伏' . $f['dizhi'] . $f['wuxing'] . $f['liuqin']
                        . (!empty($f['fei_relation_text']) ? '（' . $f['fei_relation_text'] . '）' : '');
                    $tags = [];
                    if (!empty($f['fei_month_po'])) $tags[] = '飞神月破';
                    if (!empty($f['fei_day_chong'])) $tags[] = '飞神日冲';
                    if (!empty($f['fei_kong'])) $tags[] = '飞神旬空';
                    if (!empty($f['fushen_kong'])) $tags[] = '伏神旬空';
                    if (!empty($f['fushen_day_hai'])) $tags[] = '伏神与日辰相害';
                    if (!empty($f['fushen_month_po'])) $tags[] = '伏神月破';
                    if (!empty($f['fushen_day_chong'])) $tags[] = '伏神日冲';
                    return $text . ($tags ? '；' . implode('、', $tags) : '');
                },
                $fushen
            );
        }

        $lines['辨旺衰'] = array_merge($ws['items'] ?: ['用神信息不足，旺衰待定'], ["综合评分：{$ws['score']}，判为「{$ws['level']}」"]);
        foreach (['yuan' => '原神', 'ji' => '忌神', 'chou' => '仇神'] as $key => $label) {
            $assist = $assists[$key] ?? null;
            if (!$assist || empty($assist['yaos'])) continue;
            $parts = array_map(
                fn($y) => $y['position'] . ' ' . $y['dizhi'] . $y['wuxing'] . ' ' . $y['liuqin'],
                $assist['yaos']
            );
            $lines['辨旺衰'][] = "{$label}（{$assist['liuqin']}）：" . implode('、', $parts);
        }
        $lines['察动变'] = $dongbian['items'] ?: ['卦中无动爻，静卦以旺衰与日辰为主'];
        if ($special) $lines['特殊结构'] = $special;
        $lines['定应期'] = [];
        foreach ($targetDates as $td) {
            $text = "指定日期：{$td['label']} {$td['solar']}（{$td['day_ganzhi']}日，日辰{$td['day_zhi']}{$td['day_wuxing']}）";
            if (!empty($td['relation_text'])) $text .= "，{$td['relation_text']}";
            if (!empty($td['chong_yongshen'])) $text .= "，与用神相冲";
            if (!empty($td['he_yongshen'])) $text .= "，与用神相合";
            if (!empty($td['fushen_relations'])) {
                $parts = array_map(
                    fn($f) => "伏神{$f['liuqin']}{$f['dizhi']}{$f['wuxing']}：{$f['relation_text']}" . (!empty($f['chong']) ? '、相冲' : ''),
                    $td['fushen_relations']
                );
                $text .= '；' . implode('；', $parts);
            }
            $lines['定应期'][] = $text;
        }
        if ($targetDates) {
            $lines['定应期'][] = $this->isInstantChoice()
                ? '即时择选：按指定日期当天的可用时段（如午时 11:00–13:00）与现实条件判断，不另列远期应期。'
                : '问题已指定日期，远期应期仅作参考，不替代指定流日。';
        } elseif ($this->isInstantChoice()) {
            $lines['定应期'][] = '即时择选：不取远期应期；按当天可用时段（午时 11:00–13:00）与现实条件决定即可。';
        } else {
            foreach ($yingqi as $y) {
                $dates = $y['dates'] ? implode('、', $y['dates']) : '无近期日辰可用';
                $lines['定应期'][] = "{$y['zhi']}日：{$y['reason']}（{$dates}）";
            }
        }
        if (!$lines['定应期']) $lines['定应期'] = ['应期信息不足，暂按月令观察'];

        return $lines;
    }
}
