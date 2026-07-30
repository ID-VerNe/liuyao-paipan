<?php

namespace LiuYao\Application\Service;

use LiuYao\Utils\LunarCalendar\Constants as CalendarConstants;
use LiuYao\Utils\LunarCalendar\Converters;

/**
 * 时间信息服务
 * 包括：干支转换、旬空计算
 */
class TimeInfoService
{
    /**
     * 获取占卜时间的干支信息
     * @param \DateTime $date
     * @return array [年干支, 月干支, 日干支, 旬空字符串]
     */
    public function getDivinationTimeInfo(\DateTime $date): array
    {
        list($year_ganzhi, $month_ganzhi, $day_ganzhi, ,) = Converters::solarToLunar($date->format("Y-m-d"));

        $day_gan = mb_substr($day_ganzhi, 0, 1);
        $day_zhi = mb_substr($day_ganzhi, 1, 1);

        $day_gan_index = array_search($day_gan, CalendarConstants::TIANGAN);
        $day_zhi_index = array_search($day_zhi, CalendarConstants::DIZHI);

        $start_branch_index = ($day_zhi_index - $day_gan_index + 12) % 12;
        $end_branch_index = ($start_branch_index + 9) % 12;

        $xunkong_zhi1 = CalendarConstants::DIZHI[($end_branch_index + 1) % 12];
        $xunkong_zhi2 = CalendarConstants::DIZHI[($end_branch_index + 2) % 12];
        $xunkong_result = "{$xunkong_zhi1} {$xunkong_zhi2}";

        return [$year_ganzhi, $month_ganzhi, $day_ganzhi, $xunkong_result];
    }

    /**
     * 从日干支中提取日干
     * @param string $day_ganzhi 如 "甲子"
     * @return string 日干，如 "甲"
     */
    public function getDayGan(string $day_ganzhi): string
    {
        return mb_substr($day_ganzhi, 0, 1);
    }

    /**
     * 从日干支中提取日支
     * @param string $day_ganzhi 如 "甲子"
     * @return string 日支，如 "子"
     */
    public function getDayZhi(string $day_ganzhi): string
    {
        return mb_substr($day_ganzhi, 1, 1);
    }

    /**
     * 从月干支中提取月支
     * @param string $month_ganzhi 如 "丙午"
     * @return string 月支，如 "午"
     */
    public function getMonthZhi(string $month_ganzhi): string
    {
        return mb_substr($month_ganzhi, 1, 1);
    }
}