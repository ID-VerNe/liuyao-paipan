<?php

namespace LiuYao\Application\Service;

use LiuYao\Domain\Constants\GuaConst;
use LiuYao\Domain\Constants\WuxingConst;
use LiuYao\Domain\Models\Yao;
use LiuYao\GuaData;

/**
 * 伏神服务
 * 当卦中缺少某六亲时，从本宫首卦（八纯卦）对应爻位查找
 */
class FushenService
{
    private WuxingService $wuxingService;
    private NajiaService $najiaService;
    private LiuqinService $liuqinService;

    public function __construct()
    {
        $this->wuxingService = new WuxingService();
        $this->najiaService = new NajiaService();
        $this->liuqinService = new LiuqinService();
    }

    /**
     * 获取本宫首卦（八纯卦）的卦名
     * @param string $gongwei 如 "乾宫"
     * @return string|null 八纯卦名，如 "乾为天"
     */
    public function getPalaceFirstGua(string $gongwei): ?string
    {
        return GuaConst::BAGONG_GUA_SEQUENCE[$gongwei][0] ?? null;
    }

    /**
     * 获取本宫首卦的六爻详情
     * @param string $gongwei
     * @return array|null 六爻详情数组 [{dizhi, wuxing, liuqin}, ...]
     */
    public function getPalaceYaoDetails(string $gongwei): ?array
    {
        $first_gua_name = $this->getPalaceFirstGua($gongwei);
        if (!$first_gua_name) return null;

        // 从 gua.json 查找首卦的上下卦名
        $gua_details = GuaData::loadGuaDetails();
        $first_gua_info = null;
        $first_gua_key = null;
        foreach ($gua_details as $key => $info) {
            if (($info['full_name'] ?? '') === $first_gua_name) {
                $first_gua_info = $info;
                $first_gua_key = $key;
                break;
            }
        }
        if (!$first_gua_info) return null;

        // 解析上下卦名：key格式为 lowerGua+upperGua，如 "乾乾"
        // full_name 首卦一定等于 key 格式
        $lower_gua_name = mb_substr($first_gua_key, 0, 1);
        $upper_gua_name = mb_substr($first_gua_key, 1, 1);

        $palace_yaos = [];
        for ($i = 0; $i < 6; $i++) {
            $dizhi = $this->najiaService->assignDizhi($upper_gua_name, $lower_gua_name, $i);
            $wuxing = $this->wuxingService->getWuxingByBranch($dizhi);
            $liuqin = $this->liuqinService->assignLiuqin($first_gua_info['wuxing'] ?? '', $wuxing ?? '');
            $palace_yaos[] = [
                'dizhi' => $dizhi,
                'wuxing' => $wuxing,
                'liuqin' => $liuqin,
            ];
        }

        return $palace_yaos;
    }

    /**
     * 计算伏神
     * @param string $gongwei 宫位
     * @param Yao[] $yao_details 本卦六爻详情
     * @return array 伏神列表 [{liuqin, dizhi, wuxing, hidden_under_index, hidden_under_liuqin}]
     */
    public function assignFushen(string $gongwei, array $yao_details): array
    {
        $existing_liuqin = [];
        foreach ($yao_details as $yao) {
            if ($yao->liuqin) {
                $existing_liuqin[$yao->liuqin] = true;
            }
        }

        $palace_yaos = $this->getPalaceYaoDetails($gongwei);
        if (!$palace_yaos) return [];

        $fushen_list = [];
        foreach (WuxingConst::LIUQIN_LIST as $liuqin) {
            if (isset($existing_liuqin[$liuqin])) continue;

            // 在本宫首卦中查找该六亲
            for ($i = 0; $i < 6; $i++) {
                if (($palace_yaos[$i]['liuqin'] ?? '') === $liuqin) {
                    $fushen_list[] = [
                        'liuqin' => $liuqin,
                        'dizhi' => $palace_yaos[$i]['dizhi'],
                        'wuxing' => $palace_yaos[$i]['wuxing'],
                        'hidden_under_index' => $i,
                        'hidden_under_liuqin' => $yao_details[$i]->liuqin ?? '',
                    ];
                    break;
                }
            }
        }

        return $fushen_list;
    }
}