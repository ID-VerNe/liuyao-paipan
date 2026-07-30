<?php

namespace LiuYao\Application\Service;

use LiuYao\Domain\Constants\GuaConst;
use LiuYao\GuaData;

/**
 * 卦象转换服务
 * 将六爻值列表转换为卦名、卦象、宫位、五行等信息
 */
class GuaConversionService
{
    /**
     * 将六爻值列表转换为卦名、卦象等信息
     * @param array $gua_values [初爻, 二爻, 三爻, 四爻, 五爻, 上爻] 每爻为0(阴)或1(阳)
     * @return array [$full_gua_name, $full_gua_xiang, $wuxing, $gongwei, $gua_info, $upper_gua_name, $lower_gua_name]
     */
    public function convert(array $gua_values): array
    {
        if (count($gua_values) != 6) {
            throw new \ValueError("卦象列表必须包含6个爻的值。");
        }

        $gua_text_list = array_map(function ($val) {
            return $val == 1 ? '阳' : '阴';
        }, $gua_values);

        $lower_gua_str = implode('', array_slice($gua_text_list, 0, 3));
        list($lower_gua_name, $lower_gua_xiang) = GuaConst::GUA_DICT[$lower_gua_str] ?? ['未知', '?'];

        $upper_gua_str = implode('', array_slice($gua_text_list, 3, 3));
        list($upper_gua_name, $upper_gua_xiang) = GuaConst::GUA_DICT[$upper_gua_str] ?? ['未知', '?'];

        $original_gua_key = $lower_gua_name . $upper_gua_name;
        $gua_details = GuaData::loadGuaDetails();
        $gua_info = $gua_details[$original_gua_key] ?? [];

        if (empty($gua_info)) {
            $full_gua_name = $upper_gua_name . $lower_gua_name;
            $wuxing = '未知';
            $gongwei = '未知';
        } else {
            $full_gua_name = $gua_info['full_name'] ?? '未知卦';
            $wuxing = $gua_info['wuxing'] ?? '未知';
            $gongwei = $gua_info['gongwei'] ?? '未知';
        }
        $full_gua_xiang = $upper_gua_xiang . $lower_gua_xiang;

        return [$full_gua_name, $full_gua_xiang, $wuxing, $gongwei, $gua_info, $upper_gua_name, $lower_gua_name];
    }
}