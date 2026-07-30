<?php

namespace LiuYao\Utils\LunarCalendar;

class Converters
{
    /**
     * 公历转农历
     * @param string $gregorian_date_str 公历日期字符串 e.g., "2024-10-03"
     * @return array [干支年, 干支月, 干支日, 农历月名, 农历日名]
     */
    public static function solarToLunar($gregorian_date_str)
    {
        // 1. 将公历日期转换为儒略日 (UT)
        try {
            $dt = new \DateTime($gregorian_date_str . " 00:00:00", new \DateTimeZone('Asia/Shanghai'));
            $dt->setTimezone(new \DateTimeZone('UTC'));
            // JD for 00:00 UTC of that day
            $jd_ut = gregoriantojd($dt->format('m'), $dt->format('d'), $dt->format('Y'));
            $jd_ut += ($dt->format('H')/24) + ($dt->format('i')/1440) + ($dt->format('s')/86400);
        } catch (\Exception $e) {
            throw new \ValueError("无效的公历日期格式或日期值: {$gregorian_date_str}. 错误: " . $e->getMessage());
        }

        list($year, $month, $day) = JulianDateUtils::jdToDate($jd_ut, 8);

        if ($year == 0) {
            throw new \ValueError("不存在公元0年");
        }

        // 2. 确定农历年份
        $this_winter_solstice_new_moon_jd = LunarCalendarCore::findWinterSolsticeNewMoon($year);
        $next_winter_solstice_new_moon_jd = LunarCalendarCore::findWinterSolsticeNewMoon($year + 1);

        $lunar_year = $year;
        if (JulianDateUtils::isDateGreaterOrEqual($jd_ut, $next_winter_solstice_new_moon_jd)) {
            $lunar_year++;
        } elseif (!JulianDateUtils::isDateGreaterOrEqual($jd_ut, $this_winter_solstice_new_moon_jd)) {
            $lunar_year--;
        }

        // 3. 生成农历数据并找到月份
        list($lunar_month_names, $new_moon_jds) = LunarCalendarCore::generateLunarCalendarData($lunar_year);
        $lunar_month_index = LunarCalendarCore::findLunarMonthIndex($jd_ut, $new_moon_jds);

        // 4. 计算干支月
        $solar_year_for_ganzhi = ($year < 0) ? $year + 1 : $year;
        // 月支以节(节气)为界，非中气。节气角度(太阳黄经)：
        $month_term_angle_map = [
            1 => 285,  // 小寒(丑月)
            2 => 315,  // 立春(寅月)
            3 => 345,  // 惊蛰(卯月)
            4 => 15,   // 清明(辰月)
            5 => 45,   // 立夏(巳月)
            6 => 75,   // 芒种(午月)
            7 => 105,  // 小暑(未月)
            8 => 135,  // 立秋(申月)
            9 => 165,  // 白露(酉月)
            10 => 195, // 寒露(戌月)
            11 => 225, // 立冬(亥月)
            12 => 255, // 大雪(子月)
        ];
        $term_angle = $month_term_angle_map[$month] ?? 0;
        $jq_jd = SolarTerms::calculateSolarTermJd($year, $term_angle);
        list(,,$jqr) = JulianDateUtils::jdToDate($jq_jd, 8);

        $ganzhi_month_index = ($solar_year_for_ganzhi - 1900) * 12 + $month + 12;
        if ($day >= $jqr) {
            $lunar_month_ganzhi = Constants::getGanZhiCycle()[$ganzhi_month_index % 60];
        } else {
            $lunar_month_ganzhi = Constants::getGanZhiCycle()[($ganzhi_month_index - 1) % 60];
        }

        // 5. 计算干支年
        // 年干支以立春(太阳黄经315°)为界，非农历正月初一
        $lichun_jd = SolarTerms::calculateSolarTermJd($year, 315);
        $ganzhi_year = $year;
        if (!JulianDateUtils::isDateGreaterOrEqual($jd_ut, $lichun_jd)) {
            // 在立春之前，仍属上一年的年干支
            $ganzhi_year = $year - 1;
        }
        $ganzhi_year_for_cycle = ($ganzhi_year < 0) ? $ganzhi_year + 1 : $ganzhi_year;
        $lunar_year_ganzhi = Constants::getGanZhiCycle()[($ganzhi_year_for_cycle - 4 + 60) % 60];

        // 6. 计算干支日
        $lunar_day_ganzhi = Constants::getGanZhiCycle()[(floor($jd_ut + 8/24 + 0.5) + 49) % 60];

        // 7. 计算农历日名
        $lunar_day_index = JulianDateUtils::getDateDifference($jd_ut, $new_moon_jds[$lunar_month_index]);

        return [
            $lunar_year_ganzhi,
            $lunar_month_ganzhi,
            $lunar_day_ganzhi,
            $lunar_month_names[$lunar_month_index],
            Constants::NLRQ[$lunar_day_index]
        ];
    }
}
