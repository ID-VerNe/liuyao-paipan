<?php

namespace LiuYao\Application\Service;

use LiuYao\Domain\Constants\WuxingConst;

/**
 * 五行服务
 * 包含：五行方位、六亲、十二长生、入墓、三合局检测等
 */
class WuxingService
{
    /**
     * 根据地支获取五行和方位
     * @param string $dizhi
     * @return array [五行, 方位]
     */
    public function assignWuxingFangwei(string $dizhi): array
    {
        $info = WuxingConst::DIZHI_WUXING_FANGWEI_MAP[$dizhi] ?? [];
        return [$info['五行'] ?? '未知', $info['方位'] ?? '未知'];
    }

    /**
     * 根据宫位五行和爻五行确定六亲
     * @param string $bengua_wuxing 宫位五行
     * @param string $yao_wuxing 爻五行
     * @return string 六亲
     */
    public function assignLiuqin(string $bengua_wuxing, string $yao_wuxing): string
    {
        $map = WuxingConst::LIUQIN_MAP[$bengua_wuxing] ?? null;
        if (!$map) return '未知六亲';
        return $map[$yao_wuxing] ?? '未知六亲';
    }

    /**
     * 获取五行对应的地支列表
     * @param string $wuxing
     * @return array
     */
    public function getBranchesByWuxing(string $wuxing): array
    {
        return WuxingConst::WUXING_BRANCHES[$wuxing] ?? [];
    }

    /**
     * 根据地支获取五行
     * @param string $dizhi
     * @return string|null
     */
    public function getWuxingByBranch(string $dizhi): ?string
    {
        foreach (WuxingConst::WUXING_BRANCHES as $wx => $branches) {
            if (in_array($dizhi, $branches)) return $wx;
        }
        return null;
    }

    /**
     * 判断是否相冲
     * @param string $branch1
     * @param string $branch2
     * @return bool
     */
    public function isLiuChong(string $branch1, string $branch2): bool
    {
        return (WuxingConst::CLASH_PAIRS[$branch1] ?? null) === $branch2
            || (WuxingConst::CLASH_PAIRS[$branch2] ?? null) === $branch1;
    }

    /**
     * 判断是否相合
     * @param string $branch1
     * @param string $branch2
     * @return bool
     */
    public function isLiuHe(string $branch1, string $branch2): bool
    {
        return (WuxingConst::COMBINATION_PAIRS[$branch1] ?? null) === $branch2
            || (WuxingConst::COMBINATION_PAIRS[$branch2] ?? null) === $branch1;
    }

    /**
     * 计算十二长生状态
     * @param string $wuxing 五行
     * @param string $dizhi 地支
     * @return string 十二长生状态
     */
    public function assignShiErGong(string $wuxing, string $dizhi): string
    {
        $start_branch = WuxingConst::WUXING_CHANGSHENG_START[$wuxing] ?? null;
        if (!$start_branch) return '未知';

        $branch_order = WuxingConst::DIZHI_WUXING_FANGWEI_MAP;
        $all_branches = array_keys($branch_order);

        $start_index = array_search($start_branch, $all_branches);
        $branch_index = array_search($dizhi, $all_branches);

        if ($start_index === false || $branch_index === false) return '未知';

        $offset = (($branch_index - $start_index) % 12 + 12) % 12;
        return WuxingConst::CHANGSHENG_ORDER[$offset] ?? '未知';
    }

    /**
     * 判断是否入墓
     * @param string $wuxing 五行
     * @param string $branch 地支（月建或日辰）
     * @return bool
     */
    public function isRuMu(string $wuxing, string $branch): bool
    {
        $mu_branch = WuxingConst::WUXING_RUMU[$wuxing] ?? null;
        return $mu_branch === $branch;
    }

    /**
     * 检测三合局
     * @param array $yao_branches 动爻的地支列表
     * @param string $month_branch 月建地支
     * @param string $day_branch 日辰地支
     * @return array|null 三合局信息，如 ['name' => '申子辰水局', 'members' => [...], 'trigger' => '日辰']
     */
    public function detectSanhe(array $yao_branches, string $month_branch, string $day_branch): ?array
    {
        $all_branches = array_unique($yao_branches);

        for ($i = 0; $i < count(WuxingConst::SANHE_GROUPS); $i++) {
            $group = WuxingConst::SANHE_GROUPS[$i];
            $name = WuxingConst::SANHE_NAMES[$i];

            // 检查日辰是否为引动
            if (in_array($day_branch, $group)) {
                $need = array_values(array_filter($group, fn($b) => $b !== $day_branch));
                if (count($need) === 2 && in_array($need[0], $all_branches) && in_array($need[1], $all_branches)) {
                    return ['name' => $name, 'members' => $group, 'trigger' => '日辰', 'trigger_branch' => $day_branch];
                }
            }

            // 检查月建是否为引动
            if (in_array($month_branch, $group)) {
                $need = array_values(array_filter($group, fn($b) => $b !== $month_branch));
                if (count($need) === 2 && in_array($need[0], $all_branches) && in_array($need[1], $all_branches)) {
                    return ['name' => $name, 'members' => $group, 'trigger' => '月建', 'trigger_branch' => $month_branch];
                }
            }
        }

        return null;
    }
}