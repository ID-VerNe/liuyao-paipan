<?php

namespace LiuYao\Agent;

/**
 * 六爻解卦 Agent
 *
 * 固定管线：取事实层 → 取证（参考书检索） → 组织提示词 → 模型执笔 / 规则稿。
 * 模型只做表达与取象，不参与排盘，也不允许改动事实层。
 *
 * 安全：网关地址 / 模型名 / API Key / CA 证书**只**来自环境变量与
 * `agent-config.local.php`。构造函数第一个参数是为兼容旧调用保留的，
 * 里面的 base_url / model / api_key / ca_bundle 一律忽略——旧 `agent.php`
 * 会把请求体里的 `config` 原样传进来，等于让客户端换网关、换 key、换 CA。
 */
class LiuyaoAgent
{
    private string $root;
    private KnowledgeBase $kb;
    private array $cfg;
    private string $buf = '';
    private string $errorBody = '';

    public function __construct(array $config = [], ?string $root = null)
    {
        $this->root = $root ?: dirname(__DIR__, 2);
        $this->kb = new KnowledgeBase($this->root);
        // 运行期传入的配置整体忽略（见类注释）；这里只留一条日志便于排查旧调用
        if ($config !== []) {
            error_log('liuyao: 忽略运行期传入的 LiuyaoAgent 配置，模型配置只来自环境变量与 agent-config.local.php');
        }
        $local = [];
        $localFile = $this->root . '/agent-config.local.php';
        if (is_file($localFile)) {
            $tmp = include $localFile;
            if (is_array($tmp)) $local = $tmp;
        }
        $pick = function (array $values): string {
            foreach ($values as $v) {
                if ($v !== null && trim((string)$v) !== '') return (string)$v;
            }
            return '';
        };
        $this->cfg = [
            'base_url' => $pick([
                getenv('LIUYAO_LLM_BASE') ?: null,
                $local['base_url'] ?? null,
                'https://silicon.yuuverne.site/magpie/v1',
            ]),
            'model' => $pick([
                getenv('LIUYAO_LLM_MODEL') ?: null,
                $local['model'] ?? null,
                'coarena/gpt-6-luna',
            ]),
            'api_key' => $pick([
                getenv('LIUYAO_LLM_KEY') ?: null,
                $local['api_key'] ?? null,
            ]),
            'reasoning_effort' => $pick([
                getenv('LIUYAO_LLM_REASONING') ?: null,
                $local['reasoning_effort'] ?? null,
                'max',
            ]),
            'temperature' => (float)($local['temperature'] ?? 0.3),
            // 0 表示交给服务端默认上限（LlmProxy: 4096，硬顶 8192）
            'max_tokens' => (int)($local['max_tokens'] ?? 0),
            'ca_bundle' => $pick([
                getenv('LIUYAO_CA_BUNDLE') ?: null,
                $local['ca_bundle'] ?? null,
                $this->root . '/certs/cacert.pem',
            ]),
        ];
    }

    public function hasKey(): bool
    {
        return trim((string)$this->cfg['api_key']) !== '';
    }

    public function prepare(array $chart, string $question, string $category, string $gender): array
    {
        $facts = (new ChartFacts($chart, $question, $category, $gender))->build();
        $terms = $this->deriveTerms($facts, $question, $category);
        $snippets = $this->kb->search($terms, 6, 2);

        $steps = [];
        foreach ($facts['lines'] as $title => $lines) {
            $steps[] = ['title' => $title, 'lines' => array_values($lines)];
        }

        return [
            'facts' => $facts,
            'steps' => $steps,
            'snippets' => $snippets,
            'terms' => $terms,
        ];
    }

    private function deriveTerms(array $facts, string $question, string $category): array
    {
        $terms = [];
        $add = function (string $t) use (&$terms) {
            if ($t !== '' && !in_array($t, $terms, true)) $terms[] = $t;
        };

        $categoryMap = [
            '财运' => ['求财', '妻财', '财爻', '兄弟', '世爻', '用神', '应期'],
            '事业' => ['工作', '升迁', '官鬼', '父母', '世爻', '用神'],
            '感情' => ['婚姻', '感情', '妻财', '官鬼', '世应'],
            '婚姻' => ['婚姻', '妻财', '官鬼', '六合', '父母'],
            '疾病' => ['疾病', '官鬼', '子孙', '世爻', '用神'],
            '出行' => ['出行', '世爻', '父母', '子孙', '应爻'],
            '行人' => ['行人', '世应', '应爻', '用神'],
            '失物' => ['失物', '妻财', '官鬼', '应爻'],
            '官讼' => ['官讼', '官鬼', '子孙', '父母'],
            '考试' => ['考试', '求名', '父母', '官鬼'],
            '谋事' => ['谋事', '世爻', '应爻', '六合'],
            '其他' => ['用神', '世爻', '旺衰', '应期'],
        ];
        foreach ($categoryMap[$category] ?? $categoryMap['其他'] as $t) $add($t);

        $add($facts['yongshen']['liuqin'] ?? '');
        $add('用神');
        if (($facts['yongshen']['mode'] ?? '') === '伏藏') { $add('用神伏藏'); $add('伏神'); $add('飞伏'); }

        $hay = json_encode($facts, JSON_UNESCAPED_UNICODE);
        foreach (['月破', '日破', '旬空', '入墓', '暗动', '回头克', '化进神', '化退神', '忌神发动', '原神发动', '六冲', '六合', '反吟', '伏吟', '三合', '世应相冲', '用神两现', '入墓'] as $flag) {
            if (mb_strpos($hay, $flag) !== false) $add($flag);
        }

        // 问题里的领域词
        foreach ($this->kb->vocabulary() as $t) {
            if (mb_strlen($t, 'UTF-8') >= 2 && mb_strpos($question, $t) !== false) $add($t);
        }

        return array_slice($terms, 0, 20);
    }

    private function skillText(): string
    {
        $file = $this->root . '/skills/liuyao/SKILL.md';
        $raw = is_file($file) ? file_get_contents($file) : '';
        return preg_replace('/^---[\s\S]*?---\s*/u', '', $raw);
    }

    private function rulesetText(): string
    {
        $file = $this->root . '/skills/liuyao/references/ruleset.md';
        return is_file($file) ? file_get_contents($file) : '';
    }

    private function templateText(): string
    {
        $file = $this->root . '/skills/liuyao/references/prompt-template.md';
        return is_file($file) ? file_get_contents($file) : '';
    }

    private function systemPrompt(): string
    {
        return $this->skillText() . "\n\n---\n\n" . $this->rulesetText() . "\n\n---\n\n" . $this->templateText();
    }

    private function factsForPrompt(array $facts): array
    {
        return [
            'time' => $facts['time'],
            'ganzhi' => $facts['ganzhi'],
            'xunkong' => $facts['xunkong'],
            'month' => $facts['month'],
            'day' => $facts['day'],
            'bengua' => $facts['bengua'],
            'biangua' => $facts['biangua'],
            'shi' => $facts['shi'],
            'ying' => $facts['ying'],
            'shiying' => $facts['shiying'],
            'yongshen' => $facts['yongshen'],
            'wangshuai' => $facts['wangshuai'],
            'assists' => $facts['assists'],
            'dongbian' => $facts['dongbian'],
            'special' => $facts['special'],
            'yingqi' => $facts['yingqi'],
        ];
    }

    private function userPrompt(array $facts, array $snippets, string $question, string $category): string
    {
        $ev = '';
        foreach ($snippets as $i => $s) {
            $n = $i + 1;
            $ev .= "[S{$n}] 《{$s['book']}》" . ($s['section'] ? "·{$s['section']}" : '') . "\n{$s['text']}\n\n";
        }
        if ($ev === '') $ev = '（本次未检索到直接相关的参考书片段）';

        return "【所问何事】\n{$question}\n\n"
            . "【事项类别】\n{$category}\n\n"
            . "【排盘事实层】\n" . json_encode($this->factsForPrompt($facts), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n"
            . "【参考书片段】\n{$ev}\n"
            . "【输出要求】\n严格按以下小节输出 Markdown：\n"
            . "## 一句话断语\n## 取用神\n## 旺衰与动变\n## 应期\n## 趋避建议\n## 依据\n## 提示\n"
            . "要求：只用事实层已有的事实；关键依据分条；引用片段标注 [S#]；趋避 2–4 条且可执行；不承诺必然应验。";
    }

    /** 无 LLM 时的规则稿 */
    public function draft(array $facts, array $snippets): string
    {
        $level = $facts['wangshuai']['level'] ?? '未知';
        $jiActive = !empty($facts['assists']['ji']['active']);
        $yuanActive = !empty($facts['assists']['yuan']['active']);
        $mode = $facts['yongshen']['mode'] ?? '';
        $score = $facts['wangshuai']['score'] ?? 0;

        if ($level === '旺') $grade = $jiActive ? '偏吉' : '吉';
        elseif ($level === '中') $grade = $jiActive ? '中平偏阻' : '中平';
        else $grade = $jiActive ? '凶' : '偏凶';

        $cat = $facts['category'] ?? '其他';
        $gradeText = [
            '财运' => [
                '吉' => '财路有门，宜主动推进，见好就收。',
                '偏吉' => '财可得，但有小阻，先把条件谈清再落定。',
                '中平' => '财在进退之间，宜守成、少扩张。',
                '中平偏阻' => '财路有反复，先守住现有盘面，不宜加注。',
                '偏凶' => '财气不足，先保现金流，暂缓新投入。',
                '凶' => '求财多阻，宜止损、清旧账，不宜新开局面。',
            ],
            '事业' => [
                '吉' => '事业有势，宜主动争取，节点前把材料做足。',
                '偏吉' => '事可成，但需有人背书或补一道程序。',
                '中平' => '进退皆可，关键看上级/对方的态度。',
                '中平偏阻' => '阻力在后半程，先稳住当前位置再图进。',
                '偏凶' => '升迁/求职受阻，宜蓄力，不宜硬碰。',
                '凶' => '局面偏紧，先自保，等结构变化再动。',
            ],
            '感情' => [
                '吉' => '关系有回温之象，宜坦诚沟通，主动一步。',
                '偏吉' => '有回应但节奏偏慢，给对方留余地。',
                '中平' => '关系停在观望期，不宜逼问结论。',
                '中平偏阻' => '有牵绊与误会，先把话说清再谈未来。',
                '偏凶' => '沟通受阻，易冷战，宜降期待、慢处理。',
                '凶' => '关系承压，先止损情绪，别在气头上定去留。',
            ],
            '婚姻' => [
                '吉' => '婚约有成象，宜定流程、见长辈。',
                '偏吉' => '可推进，但文书/礼数上要补。',
                '中平' => '婚期在议，宜多沟通少催促。',
                '中平偏阻' => '有第三方因素牵制，先解决现实条件。',
                '偏凶' => '婚期易延，先把关键分歧谈拢。',
                '凶' => '此事阻力偏大，暂缓定日子，先修关系。',
            ],
            '疾病' => [
                '吉' => '卦象显示恢复势头尚可，但仍以医生判断为准。',
                '偏吉' => '病情有缓解之象，复诊与用药别中断。',
                '中平' => '恢复过程有反复，按医嘱稳步走。',
                '中平偏阻' => '恢复偏慢，需排查反复的原因。',
                '偏凶' => '卦象提示恢复受阻，务必尽快复诊，不要自行调整方案。',
                '凶' => '卦象提示病程偏长，请以主治医生意见为准，勿拖延。',
            ],
            '出行' => [
                '吉' => '行程可动，按计划走，路上有助。',
                '偏吉' => '可出行，但预留改签与备用方案。',
                '中平' => '行程在变与不变之间，出发前再确认一次。',
                '中平偏阻' => '途中易有延误，时间留宽。',
                '偏凶' => '出行多阻，能改期则改期。',
                '凶' => '此行不顺，非必要不动。',
            ],
            '失物' => [
                '吉' => '物可寻回，往原处与相熟处找。',
                '偏吉' => '有找回线索，主动问人比干等有效。',
                '中平' => '找得到但费时，先回忆最后动过的地方。',
                '中平偏阻' => '线索断续，需借助他人。',
                '偏凶' => '找回希望偏小，尽早挂失/补办。',
                '凶' => '物难回，先止损，别为找物再添损失。',
            ],
            '考试' => [
                '吉' => '文书有力，临场稳，按计划复习即可。',
                '偏吉' => '成绩可期，细节与流程别出错。',
                '中平' => '发挥取决于状态，考前收心。',
                '中平偏阻' => '有短板拖分，先补最弱的一项。',
                '偏凶' => '准备不足之象，降低预期、保底线。',
                '凶' => '此关难过，先保住资格与下一步。',
            ],
            '官讼' => [
                '吉' => '有理有据，按程序走可解。',
                '偏吉' => '可解但需让步，别把话说死。',
                '中平' => '胜负各半，优先和解。',
                '中平偏阻' => '程序上易吃亏，材料要齐。',
                '偏凶' => '硬顶不利，尽早谈和解。',
                '凶' => '此讼不宜硬碰，尽快找专业律师。',
            ],
            '谋事' => [
                '吉' => '谋事可成，宜定人定时。',
                '偏吉' => '可推进，但需一个人牵头。',
                '中平' => '事在议中，先小步试。',
                '中平偏阻' => '合作方态度未定，先试探再投入。',
                '偏凶' => '此谋难合，先放缓。',
                '凶' => '此事不宜强推，另寻路径。',
            ],
            '行人' => [
                '吉' => '行人有归意，近期可动。',
                '偏吉' => '有消息，但行程会延。',
                '中平' => '归期未定，保持联系。',
                '中平偏阻' => '被事牵住，需催一催。',
                '偏凶' => '短期难回，先安排替代方案。',
                '凶' => '归期渺茫，别把计划押在这上面。',
            ],
            '其他' => [
                '吉' => '事有可为，宜顺势推进。',
                '偏吉' => '可成，但需补一个条件。',
                '中平' => '吉凶参半，先观察再定。',
                '中平偏阻' => '阻力在后，留后手。',
                '偏凶' => '阻力偏大，宜缓不宜急。',
                '凶' => '此事不顺，先收缩、再图后计。',
            ],
        ];
        $base = $gradeText[$cat] ?? $gradeText['其他'];
        $sentence = $base[$grade] ?? '此事吉凶参半，宜先观察再定。';

        $reason = [];
        if ($jiActive) $reason[] = '忌神发动，中途易生变';
        if ($yuanActive) $reason[] = '原神发动，有助力可借';
        if (($facts['wangshuai']['kong'] ?? false)) $reason[] = '用神旬空，事情偏虚、易延';
        if ($mode === '伏藏') $reason[] = '用神伏藏，需借力才出';
        $sentence .= $reason ? '（' . implode('；', array_slice($reason, 0, 2)) . '）' : '';

        $ws = $facts['wangshuai'];
        $lines = $facts['lines'];

        $md = "## 一句话断语\n\n**{$grade}。** {$sentence}\n\n";
        $md .= "## 取用神\n\n";
        foreach ($lines['取用神'] ?? [] as $l) $md .= "- {$l}\n";
        $md .= "\n## 旺衰与动变\n\n";
        foreach ($ws['items'] as $l) $md .= "- {$l}\n";
        foreach ($lines['察动变'] ?? [] as $l) $md .= "- {$l}\n";
        if (!empty($lines['特殊结构'])) {
            foreach ($lines['特殊结构'] as $l) $md .= "- {$l}\n";
        }
        $md .= "\n## 应期\n\n";
        foreach ($lines['定应期'] ?? [] as $l) $md .= "- {$l}\n";

        $md .= "\n## 趋避建议\n\n";
        foreach ($this->advice($facts) as $a) $md .= "- {$a}\n";

        $md .= "\n## 依据\n\n";
        if ($snippets) {
            foreach ($snippets as $i => $s) {
                $n = $i + 1;
                $md .= "- [S{$n}] 《{$s['book']}》" . ($s['section'] ? "·{$s['section']}" : '') . "：{$s['text']}\n";
            }
        } else {
            $md .= "- 本次未检索到直接相关的参考书片段，以上以规则集口径为准。\n";
        }

        $md .= "\n## 提示\n\n> 本次由规则引擎生成（未配置大模型 Key），只作结构参考。六爻属于传统占断体系，本解卦不构成医疗、法律、投资或人身安全建议，重大决策请以现实条件与专业意见为准。\n";

        return $md;
    }

    private function advice(array $facts): array
    {
        $out = [];
        $level = $facts['wangshuai']['level'] ?? '中';
        $ji = $facts['assists']['ji'] ?? null;
        $direction = ['木' => '东方', '火' => '南方', '土' => '中央/西南', '金' => '西方', '水' => '北方'];

        if ($ji && $ji['element']) {
            $out[] = "忌神{$ji['liuqin']}属{$ji['element']}，谈事、签约尽量避开{$direction[$ji['element']]}与相应时辰，先在小范围试。";
        }
        $first = $facts['yingqi'][0]['dates'][0] ?? '';
        if ($first) {
            $out[] = "若要动，优先选 {$first} 前后；这是按日辰推的候选，不是保证，事前后再复核一次。";
        }
        if (($facts['yongshen']['mode'] ?? '') === '伏藏') {
            $out[] = "用神伏藏，此事不宜单打独斗，找对应六亲（{$facts['yongshen']['liuqin']}）的人或机构出面更容易推动。";
        }
        $hay = json_encode($facts['wangshuai']['items'] ?? [], JSON_UNESCAPED_UNICODE);
        if (mb_strpos($hay, '月破') !== false || ($facts['wangshuai']['kong'] ?? false)) {
            $out[] = '先补齐材料与流程，等出空或实破之后再拍板，避免在不利节点硬定。';
        }
        if (($facts['shiying']['chong'] ?? false)) {
            $out[] = '世应相冲，双方立场有差，先找中间人缓冲，别直接对撞。';
        }
        if ($ji && !empty($ji['active'])) {
            $out[] = '中途易生变，合同与承诺留后手，关键节点前留一次复核。';
        }
        if (!$out) {
            $out[] = $level === '旺' ? '顺势推进即可，别在细节上反复。' : '先小步试探，拿到反馈再加大投入。';
        }
        return array_slice($out, 0, 4);
    }

    public function buildMessages(array $facts, array $snippets, string $question, string $category): array
    {
        return [
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => $this->userPrompt($facts, $snippets, $question, $category)],
        ];
    }

    /** 流式调用 OpenAI 兼容接口，逐段回调 */
    public function stream(array $messages, callable $onDelta): void
    {
        if (!$this->hasKey()) {
            throw new \RuntimeException('未配置模型 API Key');
        }
        $url = rtrim((string)$this->cfg['base_url'], '/');
        if (!preg_match('#/chat/completions$#', $url)) $url .= '/chat/completions';

        $payload = [
            'model' => $this->cfg['model'],
            'messages' => $messages,
            'stream' => true,
            'temperature' => $this->cfg['temperature'],
        ];
        if ($this->cfg['max_tokens'] > 0) {
            $payload['max_tokens'] = $this->cfg['max_tokens'];
        }
        if ($this->cfg['reasoning_effort'] !== '') {
            $payload['reasoning'] = ['effort' => $this->cfg['reasoning_effort']];
        }

        $this->buf = '';
        $this->errorBody = '';
        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: text/event-stream',
                'Authorization: Bearer ' . $this->cfg['api_key'],
            ],
            CURLOPT_TIMEOUT => 600,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use ($onDelta) {
                $this->buf .= $chunk;
                while (($nl = strpos($this->buf, "\n")) !== false) {
                    $line = substr($this->buf, 0, $nl);
                    $this->buf = substr($this->buf, $nl + 1);
                    $this->handleLine(trim($line), $onDelta);
                }
                return strlen($chunk);
            },
        ];
        $ca = $this->cfg['ca_bundle'] ?: ($this->root . '/certs/cacert.pem');
        if ($ca !== '' && is_file($ca)) {
            $opts[CURLOPT_CAINFO] = $ca;
        }
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($ok === false || $err !== '') {
            throw new \RuntimeException('模型请求失败：' . $err);
        }
        if ($code >= 400) {
            $msg = $this->errorBody !== '' ? mb_substr($this->errorBody, 0, 300) : 'HTTP ' . $code;
            throw new \RuntimeException('模型接口返回错误：' . $msg);
        }
        if ($this->errorBody !== '' && $this->buf !== '' && mb_strpos($this->buf, '"content"') !== false) {
            $j = json_decode($this->buf, true);
            $text = $j['choices'][0]['message']['content'] ?? '';
            if ($text !== '') $onDelta($text);
        }
    }

    private function handleLine(string $line, callable $onDelta): void
    {
        if ($line === '' || str_starts_with($line, ':')) return;
        if (str_starts_with($line, 'data:')) {
            $data = trim(substr($line, 5));
            if ($data === '[DONE]') return;
            $j = json_decode($data, true);
            if (!is_array($j)) return;
            if (isset($j['error'])) {
                $this->errorBody = (string)($j['error']['message'] ?? 'unknown error');
                return;
            }
            $delta = $j['choices'][0]['delta']['content'] ?? '';
            if ($delta !== '') $onDelta($delta);
            return;
        }
        if (str_starts_with($line, '{')) {
            $this->errorBody .= $line;
        }
    }
}
