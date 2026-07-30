<?php

namespace LiuYao\Application\Service;

use LiuYao\Domain\Constants\GuaConst;
use LiuYao\Domain\Constants\WuxingConst;
use LiuYao\Domain\Models\Yao;

/**
 * 反吟伏吟检测服务
 * 卦反吟：上下卦成对变换（乾⇄巽等）
 * 爻反吟：变爻纳甲地支相冲
 * 伏吟：变卦纳甲地支与原卦完全相同
 */
class FanFuYinService
{
    private WuxingService $wuxingService;
    private NajiaService $najiaService;

    public function __construct()
    {
        $this->wuxingService = new WuxingService();
        $this->najiaService = new NajiaService();
    }

    /**
     * 检测反吟伏吟
     * @param string $bengua_name
     * @param string $biangua_name
     * @param string $bengua_upper
     * @param string $bengua_lower
     * @param string $biangua_upper
     * @param string $biangua_lower
     * @param Yao[] $yao_details 本卦六爻详情
     * @param array $bengua_values 本卦爻值
     * @param array $biangua_values 变卦爻值
     * @return array|null 反吟伏吟信息
     */
    public function detectFanFuYin(
        string $bengua_name,
        string $biangua_name,
        string $bengua_upper,
        string $bengua_lower,
        string $biangua_upper,
        string $biangua_lower,
        array $yao_details,
        array $bengua_values,
        array $biangua_values
    ): ?array {
        $results = [];

        // 1. 检测卦反吟：上下卦是否成对变换
        $upper_fanyin = (GuaConst::FANYIN_TRIGRAM_PAIRS[$bengua_upper] ?? null) === $biangua_upper;
        $lower_fanyin = (GuaConst::FANYIN_TRIGRAM_PAIRS[$bengua_lower] ?? null) === $biangua_lower;

        if ($upper_fanyin && $lower_fanyin) {
            $results[] = [
                'type' => '卦反吟',
                'scope' => '内外',
                'description' => "本卦{$bengua_name}变{$biangua_name}，内外卦俱反吟",
            ];
        } elseif ($upper_fanyin) {
            $results[] = [
                'type' => '卦反吟',
                'scope' => '外卦',
                'description' => "外卦{$bengua_upper}反吟变{$biangua_upper}",
            ];
        } elseif ($lower_fanyin) {
            $results[] = [
                'type' => '卦反吟',
                'scope' => '内卦',
                'description' => "内卦{$bengua_lower}反吟变{$biangua_lower}",
            ];
        }

        // 2. 检测爻反吟：变爻对应的纳甲地支相冲
        $moving_yao_chong = [];
        foreach ($yao_details as $i => $yao) {
            // 只有动爻才检查（老阳、老阴）
            if ($yao->type !== '老阳' && $yao->type !== '老阴') continue;

            $bengua_dizhi = $yao->dizhi;
            // 计算变卦纳甲地支
            $biangua_dizhi = $this->najiaService->assignDizhi($biangua_upper, $biangua_lower, $i);

            if ($bengua_dizhi && $biangua_dizhi && $this->wuxingService->isLiuChong($bengua_dizhi, $biangua_dizhi)) {
                $moving_yao_chong[] = [
                    'yao_index' => $i,
                    'bengua_dizhi' => $bengua_dizhi,
                    'biangua_dizhi' => $biangua_dizhi,
                ];
            }
        }

        if (!empty($moving_yao_chong)) {
            $descriptions = [];
            foreach ($moving_yao_chong as $chong) {
                $yao_names = ['初', '二', '三', '四', '五', '上'];
                $descriptions[] = "{$yao_names[$chong['yao_index']]}爻: {$chong['bengua_dizhi']}冲{$chong['biangua_dizhi']}";
            }
            $results[] = [
                'type' => '爻反吟',
                'scope' => '动爻',
                'description' => implode('；', $descriptions),
                'details' => $moving_yao_chong,
            ];
        }

        // 3. 检测伏吟：变卦纳甲地支与原卦是否完全相同（仅当有动爻时）
        $has_moving_yao = false;
        foreach ($yao_details as $yao) {
            if ($yao->type === '老阳' || $yao->type === '老阴') {
                $has_moving_yao = true;
                break;
            }
        }

        if ($has_moving_yao) {
            $all_same = true;
            for ($i = 0; $i < 6; $i++) {
                $bengua_dizhi = $yao_details[$i]->dizhi ?? '';
                $biangua_dizhi = $this->najiaService->assignDizhi($biangua_upper, $biangua_lower, $i);
                if ($bengua_dizhi !== $biangua_dizhi) {
                    $all_same = false;
                    break;
                }
            }

            if ($all_same) {
                $results[] = [
                    'type' => '伏吟',
                    'scope' => '内外',
                    'description' => "变卦{$biangua_name}纳甲地支与本卦{$bengua_name}完全相同，为伏吟",
                ];
            }
        }

        return !empty($results) ? $results : null;
    }
}