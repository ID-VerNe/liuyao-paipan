<?php

namespace LiuYao\Application\Service;

use LiuYao\Domain\Constants\GuaConst;

/**
 * 世应服务
 * 根据八宫卦序确定世爻和应爻位置
 */
class ShiYingService
{
    /**
     * 根据卦名和宫位确定世爻和应爻索引
     * @param string $gua_name 卦名
     * @param string $gongwei 宫位
     * @return array [世爻索引(0-5), 应爻索引(0-5)]
     */
    public function assignShiYing(string $gua_name, string $gongwei): array
    {
        if (!isset(GuaConst::BAGONG_GUA_SEQUENCE[$gongwei])) return [-1, -1];
        $gua_sequence = GuaConst::BAGONG_GUA_SEQUENCE[$gongwei];
        $gua_index_in_gong = array_search($gua_name, $gua_sequence);
        if ($gua_index_in_gong === false) return [-1, -1];
        return GuaConst::SHI_YING_RULES[$gua_index_in_gong] ?? [-1, -1];
    }
}