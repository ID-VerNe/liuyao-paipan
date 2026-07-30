<?php

namespace LiuYao\Application\Service;

use LiuYao\Domain\Constants\GuaConst;

/**
 * 纳甲服务
 * 按上下卦分别分配地支（纳支）
 */
class NajiaService
{
    /**
     * 为指定爻位分配地支
     * @param string $upper_gua_name 上卦名
     * @param string $lower_gua_name 下卦名
     * @param int $yao_index 爻索引(0-5)
     * @return string 地支
     */
    public function assignDizhi(string $upper_gua_name, string $lower_gua_name, int $yao_index): string
    {
        if ($yao_index < 3) {
            // 初爻~三爻按内卦(下卦)纳支
            $dizhi_list = GuaConst::NAJIA_INNER[$lower_gua_name] ?? null;
        } else {
            // 四爻~上爻按外卦(上卦)纳支
            $dizhi_list = GuaConst::NAJIA_OUTER[$upper_gua_name] ?? null;
        }
        $inner_index = $yao_index % 3;
        return ($dizhi_list && isset($dizhi_list[$inner_index])) ? $dizhi_list[$inner_index] : '未知地支';
    }
}