<?php

namespace LiuYao\Application;

use LiuYao\Domain\Constants as DomainConstants;
use LiuYao\Utils\LunarCalendar\Constants as CalendarConstants;
use LiuYao\Utils\LunarCalendar\Converters;

use LiuYao\Domain\Models\Gua;
use LiuYao\Domain\Models\Yao;
use LiuYao\Domain\Models\LiuyaoResult;
use LiuYao\GuaData;

use LiuYao\Application\Service\GuaConversionService;
use LiuYao\Application\Service\NajiaService;
use LiuYao\Application\Service\WuxingService;
use LiuYao\Application\Service\LiuqinService;
use LiuYao\Application\Service\ShiYingService;
use LiuYao\Application\Service\SixAnimalService;
use LiuYao\Application\Service\TimeInfoService;
use LiuYao\Application\Service\FushenService;
use LiuYao\Application\Service\GuaShenService;
use LiuYao\Application\Service\FanFuYinService;

class LiuYaoService
{
    private GuaConversionService $guaConversionService;
    private NajiaService $najiaService;
    private WuxingService $wuxingService;
    private LiuqinService $liuqinService;
    private ShiYingService $shiYingService;
    private SixAnimalService $sixAnimalService;
    private TimeInfoService $timeInfoService;
    private FushenService $fushenService;
    private GuaShenService $guaShenService;
    private FanFuYinService $fanFuYinService;

    public function __construct()
    {
        $this->guaConversionService = new GuaConversionService();
        $this->najiaService = new NajiaService();
        $this->wuxingService = new WuxingService();
        $this->liuqinService = new LiuqinService();
        $this->shiYingService = new ShiYingService();
        $this->sixAnimalService = new SixAnimalService();
        $this->timeInfoService = new TimeInfoService();
        $this->fushenService = new FushenService();
        $this->guaShenService = new GuaShenService();
        $this->fanFuYinService = new FanFuYinService();
    }

    private function determineYaoType($yao_values)
    {
        $counts = array_count_values($yao_values);
        $count_yang = isset($counts[1]) ? $counts[1] : 0;
        $count_yin = isset($counts[0]) ? $counts[0] : 0;

        if ($count_yang == 3) {
            return [1, 0, DomainConstants::LAO_YANG];
        } elseif ($count_yin == 3) {
            return [0, 1, DomainConstants::LAO_YIN];
        } elseif ($count_yang == 1 && $count_yin == 2) {
            // 1 背 2 字：少阳，本卦阳、不变。
            return [1, 1, DomainConstants::SHAO_YANG];
        } elseif ($count_yang == 2 && $count_yin == 1) {
            // 2 背 1 字：少阴，本卦阴、不变。
            return [0, 0, DomainConstants::SHAO_YIN];
        }
        throw new \ValueError("无法确定的爻类型");
    }

    public function performLiuyaoDivination(array $coin_values, \DateTime $divination_date = null)
    {
        if ($divination_date === null) {
            $divination_date = new \DateTime('now', new \DateTimeZone('Asia/Shanghai'));
        }

        // 时间信息
        list($year_ganzhi, $month_ganzhi, $day_ganzhi, $xunkong) = $this->timeInfoService->getDivinationTimeInfo($divination_date);

        // 爻变判定
        $bengua_values = [];
        $biangua_values = [];
        $yao_details = [];

        foreach ($coin_values as $coin) {
            $yao_input = [];
            if ($coin == 9) $yao_input = [1,1,1];
            elseif ($coin == 6) $yao_input = [0,0,0];
            elseif ($coin == 7) $yao_input = [1,0,0]; // 1 背 2 字，少阳
            elseif ($coin == 8) $yao_input = [1,1,0]; // 2 背 1 字，少阴

            list($bengua_val, $biangua_val, $yao_type_text) = $this->determineYaoType($yao_input);

            $bengua_values[] = $bengua_val;
            $biangua_values[] = $biangua_val;
            $yao_details[] = new Yao($bengua_val, $bengua_val == 1 ? '阳' : '阴', $yao_type_text);
        }

        // 卦象转换
        list($bengua_name, $bengua_xiang, $bengua_wuxing, $bengua_gongwei, $bengua_info, $bengua_upper, $bengua_lower)
            = $this->guaConversionService->convert($bengua_values);
        list($biangua_name, $biangua_xiang, $biangua_wuxing, $biangua_gongwei, , $biangua_upper, $biangua_lower)
            = $this->guaConversionService->convert($biangua_values);

        // 纳甲 + 五行 + 六亲
        foreach ($yao_details as $i => $yao) {
            $yao->dizhi = $this->najiaService->assignDizhi($bengua_upper, $bengua_lower, $i);
            list($yao->wuxing, $yao->fangwei) = $this->wuxingService->assignWuxingFangwei($yao->dizhi);
            $yao->liuqin = $this->liuqinService->assignLiuqin($bengua_wuxing, $yao->wuxing);
        }

        // 世应
        list($shi_yao_index, $ying_yao_index) = $this->shiYingService->assignShiYing($bengua_name, $bengua_gongwei);

        // 六神
        $day_gan = $this->timeInfoService->getDayGan($day_ganzhi);
        $six_animals = $this->sixAnimalService->assignSixAnimals($day_gan);
        foreach ($yao_details as $i => $yao) {
            $yao->six_animal = $six_animals[$i];
        }

        // 日支（用于十二长生参照与三合局检测）
        $day_zhi = $this->timeInfoService->getDayZhi($day_ganzhi);

        // 十二长生（以本爻五行对日支，仅作辅助，不参与旺衰评分）
        foreach ($yao_details as $i => $yao) {
            $yao->shi_er_gong = $this->wuxingService->assignShiErGong($yao->wuxing, $day_zhi);
        }

        // 构建本卦
        $bengua = new Gua($yao_details, $bengua_name, $bengua_xiang);
        $bengua->wuxing = $bengua_wuxing;
        $bengua->gongwei = $bengua_gongwei;
        $bengua->info = $bengua_info;
        $bengua->shi_yao_index = $shi_yao_index;
        $bengua->ying_yao_index = $ying_yao_index;

        // 构建变卦
        $biangua = new Gua([], $biangua_name, $biangua_xiang);
        $biangua->wuxing = $biangua_wuxing;
        $biangua->gongwei = $biangua_gongwei;

        // 构建结果
        $result = new LiuyaoResult($bengua, $biangua, $yao_details);
        $result->divination_year_ganzhi = $year_ganzhi;
        $result->divination_month_ganzhi = $month_ganzhi;
        $result->divination_day_ganzhi = $day_ganzhi;
        $result->xunkong = $xunkong;
        $result->divination_date = $divination_date;

        // 伏神
        $result->fushen_list = $this->fushenService->assignFushen($bengua_gongwei, $yao_details);

        // 月卦身
        $result->gua_shen = $this->guaShenService->assignGuaShen($shi_yao_index, $yao_details);

        // 反吟伏吟
        $result->fanfu_yin = $this->fanFuYinService->detectFanFuYin(
            $bengua_name, $biangua_name,
            $bengua_upper, $bengua_lower,
            $biangua_upper, $biangua_lower,
            $yao_details, $bengua_values, $biangua_values
        );

        // 三合局
        $month_zhi = $this->timeInfoService->getMonthZhi($month_ganzhi);
        $moving_branches = [];
        foreach ($yao_details as $yao) {
            if ($yao->type === '老阳' || $yao->type === '老阴') {
                if ($yao->dizhi) $moving_branches[] = $yao->dizhi;
            }
        }
        if (!empty($moving_branches)) {
            $result->sanhe_info = $this->wuxingService->detectSanhe($moving_branches, $month_zhi, $day_zhi);
        }

        return $result;
    }
}