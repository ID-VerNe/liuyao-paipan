<?php

namespace LiuYao\Application\Service;

use LiuYao\Domain\Constants\LiuyaoConst;
use LiuYao\Domain\Models\Yao;

/**
 * 月卦身服务
 * 阳世从子月起，阴世从午月起，数至世爻位
 */
class GuaShenService
{
    /**
     * 计算月卦身
     * @param int $shi_yao_index 世爻索引(0-5)
     * @param Yao[] $yao_details 六爻详情
     * @return array|null 月卦身信息 {dizhi, liuqin, yao_index}，找不到返回null
     */
    public function assignGuaShen(int $shi_yao_index, array $yao_details): ?array
    {
        if ($shi_yao_index < 0 || $shi_yao_index > 5) return null;

        $shi_yao = $yao_details[$shi_yao_index] ?? null;
        if (!$shi_yao) return null;

        // 阳世从子月起，阴世从午月起
        if ($shi_yao->value === 1) {
            // 阳爻：子丑寅卯辰巳
            $gua_shen_zhi = LiuyaoConst::GUA_SHEN_YANG[$shi_yao_index] ?? null;
        } else {
            // 阴爻：午未申酉戌亥
            $gua_shen_zhi = LiuyaoConst::GUA_SHEN_YIN[$shi_yao_index] ?? null;
        }

        if (!$gua_shen_zhi) return null;

        // 查找该地支所在的爻位
        $yao_index = null;
        $yao_liuqin = null;
        foreach ($yao_details as $i => $yao) {
            if ($yao->dizhi === $gua_shen_zhi) {
                $yao_index = $i;
                $yao_liuqin = $yao->liuqin;
                break;
            }
        }

        return [
            'dizhi' => $gua_shen_zhi,
            'liuqin' => $yao_liuqin,
            'yao_index' => $yao_index,
        ];
    }
}