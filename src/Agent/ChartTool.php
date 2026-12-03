<?php

namespace LiuYao\Agent;

use LiuYao\Application\LiuYaoService;
use LiuYao\Application\Service\NajiaService;
use LiuYao\Application\Service\TimeInfoService;
use LiuYao\Application\Service\WuxingService;
use LiuYao\Application\Service\LiuqinService;
use LiuYao\Domain\Constants as DomainConstants;
use LiuYao\Domain\Constants\WuxingConst;

/**
 * 排盘工具层
 *
 * 把 api.php 原有的「LiuYaoService → 前端 JSON」序列化逻辑收敛到一个类，
 * 供 api.php 与 tools.php 共用，避免 Agent 工具另写一套排盘。
 */
class ChartTool
{
    private const TRIGRAM_NAMES = ['☰' => '乾', '☱' => '兑', '☲' => '离', '☳' => '震', '☴' => '巽', '☵' => '坎', '☶' => '艮', '☷' => '坤'];

    /** @return int[] */
    public static function randomCoins(): array
    {
        $map = [0 => 6, 1 => 7, 2 => 8, 3 => 9];
        $coins = [];
        for ($i = 0; $i < 6; $i++) {
            $sum = random_int(0, 1) + random_int(0, 1) + random_int(0, 1);
            $coins[] = $map[$sum];
        }
        return $coins;
    }

    /**
     * 爻值只接受整数 6/7/8/9。
     *
     * 以前用 array_map('intval')，`"6"`、`8.9`、`true` 都会被静默转换：
     * 8.9 变成 8 之后能起出一张"正常"的盘，调用方以为自己的非法输入被接受了。
     * 现在只容忍 JSON 里常见的整数字符串（模型有时把数字写成 "6"），
     * 浮点、布尔、null 一律按非法输入拒绝。
     *
     * @param array<int, mixed> $coins
     * @return int[]
     */
    private static function normalizeCoins(array $coins): array
    {
        $normalized = [];
        foreach ($coins as $c) {
            if (is_int($c)) {
                $value = $c;
            } elseif (is_string($c) && preg_match('/^[6-9]$/', $c) === 1) {
                $value = (int)$c;
            } else {
                throw PublicToolException::invalidCoins('coins item is not an integer: ' . gettype($c));
            }
            if (!in_array($value, [6, 7, 8, 9], true)) {
                throw PublicToolException::invalidCoins('coins value out of 6/7/8/9');
            }
            $normalized[] = $value;
        }
        return $normalized;
    }

    /** @param array<int, mixed> $coins */
    public static function cast(array $coins): array
    {
        if (count($coins) !== 6) {
            throw PublicToolException::invalidCoins('coins count=' . count($coins));
        }
        $coins = self::normalizeCoins($coins);

        $service = new LiuYaoService();
        $date = new \DateTime('now', new \DateTimeZone('Asia/Shanghai'));
        $result = $service->performLiuyaoDivination($coins, $date);

        return self::serialize($result, $coins);
    }

    public static function castRandom(): array
    {
        return self::cast(self::randomCoins());
    }

    /** 稳定标识：同一张盘在同一次会话里应得到同一个 hash */
    public static function hash(array $chart): string
    {
        $payload = [
            'time' => $chart['time'] ?? '',
            'ganzhi' => $chart['ganzhi'] ?? '',
            'xunkong' => $chart['xunkong'] ?? '',
            'bengua' => $chart['bengua'] ?? [],
            'biangua' => $chart['biangua'] ?? [],
            'yaos' => $chart['yaos'] ?? [],
        ];
        return sha1(json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    /** 紧凑摘要，给 Agent 首轮看，不 dump 全量 */
    public static function summary(array $chart): array
    {
        $moving = [];
        foreach (($chart['yaos'] ?? []) as $y) {
            if (!empty($y['isMoving'])) {
                $moving[] = ($y['position'] ?? '') . ($y['liuqin'] ?? '') . ($y['dizhi'] ?? '') . '动'
                    . (!empty($y['bianDizhi']) ? '化' . $y['bianDizhi'] . ($y['bianWuxing'] ?? '') . '(' . ($y['bianLiuqin'] ?? '') . ')' : '');
            }
        }
        return [
            'chart_id' => self::hash($chart),
            'time' => $chart['time'] ?? '',
            'ganzhi' => $chart['ganzhi'] ?? '',
            'xunkong' => $chart['xunkong'] ?? '',
            'bengua' => ($chart['bengua']['name'] ?? '') . '（' . ($chart['bengua']['gongwei'] ?? '') . '·' . ($chart['bengua']['wuxing'] ?? '') . '）',
            'biangua' => ($chart['biangua']['name'] ?? '') . '（' . ($chart['biangua']['gongwei'] ?? '') . '·' . ($chart['biangua']['wuxing'] ?? '') . '）',
            'moving' => $moving,
            'lines' => array_map(
                fn($y) => ($y['position'] ?? '') . ' ' . ($y['shiYing'] ?? '') . ' ' . ($y['liuqin'] ?? '') . ($y['dizhi'] ?? '') . ($y['wuxing'] ?? '') . (!empty($y['isMoving']) ? ' 动' : ' 静') . self::lineFlags($y),
                $chart['yaos'] ?? []
            ),
        ];
    }

    private static function lineFlags(array $y): string
    {
        $flags = [];
        if (!empty($y['kong'])) $flags[] = '空';
        if (!empty($y['monthPo'])) $flags[] = '月破';
        if (!empty($y['dayChong'])) $flags[] = '日冲';
        if (!empty($y['bianJin'])) $flags[] = $y['bianJin'];
        if (!empty($y['bianDizhi'])) $flags[] = '化' . $y['bianDizhi'] . ($y['bianWuxing'] ?? '') . '(' . ($y['bianLiuqin'] ?? '') . ')';
        if (!empty($y['bianKong'])) $flags[] = '变爻旬空';
        return $flags ? ' [' . implode(' ', $flags) . ']' : '';
    }

    /**
     * 从旬空串提取地支，兼容「寅 卯」「寅卯」「(寅 卯)」等格式。
     * @return string[]
     */
    public static function parseKong(string $raw): array
    {
        preg_match_all('/[子丑寅卯辰巳午未申酉戌亥]/u', $raw, $m);
        return $m[0] ?? [];
    }

    private static function serialize($result, array $coinValues): array
    {
        $yaoNames = ['初爻', '二爻', '三爻', '四爻', '五爻', '六爻'];

        $fushenTexts = [];
        if ($result->fushen_list) {
            foreach ($result->fushen_list as $f) {
                $idx = $f['hidden_under_index'];
                if (isset($result->yao_details[$idx])) {
                    $result->yao_details[$idx]->fuxin = $f['dizhi'] . $f['wuxing'] . ' ' . $f['liuqin'];
                }
                $fushenTexts[] = $f['dizhi'] . ' (' . $f['liuqin'] . ')';
            }
        }

        $timeStr = $result->divination_date
            ? $result->divination_date->format('Y年m月d日 H:i:s')
            : '';

        $ganzhiStr = '';
        if ($result->divination_year_ganzhi) $ganzhiStr = $result->divination_year_ganzhi . '年 ';
        if ($result->divination_month_ganzhi) $ganzhiStr .= $result->divination_month_ganzhi . '月 ';
        if ($result->divination_day_ganzhi) $ganzhiStr .= $result->divination_day_ganzhi . '日';

        $benUpper = mb_substr($result->bengua->xiang, 0, 1);
        $benLower = mb_substr($result->bengua->xiang, 1, 1);
        $bianUpper = mb_substr($result->biangua->xiang, 0, 1);
        $bianLower = mb_substr($result->biangua->xiang, 1, 1);
        $bianUpper = self::TRIGRAM_NAMES[$bianUpper] ?? $bianUpper;
        $bianLower = self::TRIGRAM_NAMES[$bianLower] ?? $bianLower;

        $movingCount = 0;
        $movingIndices = [];
        foreach ($result->yao_details as $i => $yao) {
            if ($yao->type === DomainConstants::LAO_YANG || $yao->type === DomainConstants::LAO_YIN) {
                $movingCount++;
                $movingIndices[] = $yaoNames[$i];
            }
        }
        $bianExtra = $movingCount > 0 ? implode('、', $movingIndices) . '变' : '';

        $timeInfoService = new TimeInfoService();
        $monthZhi = $result->divination_month_ganzhi
            ? $timeInfoService->getMonthZhi($result->divination_month_ganzhi)
            : '';
        $dayZhi = $result->divination_day_ganzhi
            ? $timeInfoService->getDayZhi($result->divination_day_ganzhi)
            : '';
        $kongZhi = self::parseKong((string)$result->xunkong);
        $najiaService = new NajiaService();
        $wuxingService = new WuxingService();
        $liuqinService = new LiuqinService();

        $yaos = [];
        foreach ($result->yao_details as $i => $yao) {
            $isMoving = ($yao->type === DomainConstants::LAO_YANG || $yao->type === DomainConstants::LAO_YIN);
            $symbol = $yao->value === 1 ? ($isMoving ? '⚊ ○' : '⚊') : ($isMoving ? '⚋ ×' : '⚋');

            $shiYing = '--';
            if ($result->bengua->shi_yao_index === $i) $shiYing = '世';
            elseif ($result->bengua->ying_yao_index === $i) $shiYing = '应';

            $dizhi = $yao->dizhi ?? '';
            $monthPo = $monthZhi !== '' && $wuxingService->isLiuChong($dizhi, $monthZhi);
            $dayChong = $dayZhi !== '' && $wuxingService->isLiuChong($dizhi, $dayZhi);

            $bianDizhi = '';
            $bianWuxing = '';
            $bianLiuqin = '';
            $bianJin = '';
            $bianKong = false;
            if ($isMoving) {
                $bianDizhi = $najiaService->assignDizhi($bianUpper, $bianLower, $i);
                if ($bianDizhi && $bianDizhi !== '未知地支') {
                    [$bianWuxing] = $wuxingService->assignWuxingFangwei($bianDizhi);
                    $bianLiuqin = $liuqinService->assignLiuqin($result->bengua->wuxing ?? '', $bianWuxing);
                    if ((WuxingConst::PROGRESSION_MAP[$dizhi] ?? '') === $bianDizhi) $bianJin = '化进神';
                    elseif ((WuxingConst::PROGRESSION_MAP[$bianDizhi] ?? '') === $dizhi) $bianJin = '化退神';
                    $bianKong = in_array($bianDizhi, $kongZhi, true);
                }
            }

            $yaos[] = [
                'position' => $yaoNames[$i],
                'shiYing' => $shiYing,
                'isMoving' => $isMoving,
                'symbol' => $symbol,
                'animal' => $yao->six_animal ?? '',
                'dizhi' => $dizhi,
                'wuxing' => $yao->wuxing ?? '',
                'liuqin' => $yao->liuqin ?? '',
                'shiErGong' => $yao->shi_er_gong ?? '',
                'fushen' => $yao->fuxin ?? '--',
                'kong' => in_array($dizhi, $kongZhi, true),
                'monthPo' => $monthPo,
                'dayChong' => $dayChong,
                'bianDizhi' => $bianDizhi,
                'bianWuxing' => $bianWuxing,
                'bianLiuqin' => $bianLiuqin,
                'bianJin' => $bianJin,
                'bianKong' => $bianKong,
            ];
        }

        $yueGuaShen = '';
        if ($result->gua_shen !== null) {
            $yueGuaShen = $result->gua_shen['dizhi'];
            if ($result->gua_shen['liuqin']) $yueGuaShen .= ' (' . $result->gua_shen['liuqin'] . ')';
        }

        $fanfuYin = '';
        if ($result->fanfu_yin !== null) {
            $parts = [];
            foreach ($result->fanfu_yin as $fy) $parts[] = $fy['type'] . ': ' . $fy['description'];
            $fanfuYin = implode('；', $parts);
        }

        $sanhe = $result->sanhe_info !== null ? $result->sanhe_info['name'] : '';

        return [
            'time' => $timeStr,
            'ganzhi' => $ganzhiStr,
            'xunkong' => $result->xunkong ? '(' . $result->xunkong . ')' : '',
            'yuejian' => $monthZhi,
            'richen' => $dayZhi,
            'bengua' => [
                'name' => $result->bengua->text,
                'upperSymbol' => $benUpper,
                'lowerSymbol' => $benLower,
                'gongwei' => $result->bengua->gongwei ?? '',
                'wuxing' => $result->bengua->wuxing ?? '',
                'type' => '本卦',
                'extra' => $result->bengua->info['full_name'] ?? '',
            ],
            'biangua' => [
                'name' => $result->biangua->text,
                'upperSymbol' => $bianUpper,
                'lowerSymbol' => $bianLower,
                'gongwei' => $result->biangua->gongwei ?? '',
                'wuxing' => $result->biangua->wuxing ?? '',
                'type' => '变卦',
                'extra' => $bianExtra,
            ],
            'yaos' => $yaos,
            'yueGuaShen' => $yueGuaShen,
            'fushen' => implode('、', $fushenTexts),
            'fanfuYin' => $fanfuYin,
            'sanhe' => $sanhe,
            'coins' => $coinValues,
        ];
    }
}
