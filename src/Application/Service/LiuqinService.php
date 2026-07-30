<?php

namespace LiuYao\Application\Service;

use LiuYao\Domain\Constants\WuxingConst;

/**
 * 六亲服务
 * 根据宫位五行和爻五行确定六亲关系
 */
class LiuqinService
{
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
}