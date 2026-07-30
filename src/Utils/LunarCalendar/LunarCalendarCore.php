<?php

namespace LiuYao\Utils\LunarCalendar;

class LunarCalendarCore
{
    /**
     * 查找给定儒略日所在的农历月份索引。
     * @param float $julian_date 需要查找的儒略日（UT 时间）。
     * @param array $new_moon_jds 合朔儒略日列表，从冬至月合朔开始。
     * @return int 儒略日所在的农历月序（从0开始计数，0代表冬至月）。
     */
    public static function findLunarMonthIndex($julian_date, $new_moon_jds)
    {
        $lunar_month_index = -1;
        foreach ($new_moon_jds as $jd_new_moon) {
            if (JulianDateUtils::isDateGreaterOrEqual($julian_date, $jd_new_moon)) {
                $lunar_month_index++;
            } else {
                break;
            }
        }
        return $lunar_month_index;
    }

    /**
     * 寻找指定年份前冬至月合朔日。
     * @param int $year 公历年份。
     * @return float 冬至月合朔的儒略日。
     */
    public static function findWinterSolsticeNewMoon($year)
    {
        if ($year == 1) {
            $year -= 1;
        }

        // 冬至的太阳黄经是270度
        $winter_solstice_jd = SolarTerms::calculateSolarTermJd($year - 1, 270);

        // 寻找最接近冬至的那个合朔日
        $new_moon_candidate1 = SolarTerms::getNextNewMoon($winter_solstice_jd - 1); // 确保找到冬至之后的第一个朔日
        $new_moon_candidate2 = SolarTerms::getNextNewMoon($winter_solstice_jd - 30);

        if (abs($new_moon_candidate1 - $winter_solstice_jd) < abs($new_moon_candidate2 - $winter_solstice_jd)) {
             // 如果朔日在冬至之后，则冬至所在的农历月是上一个朔日开始的月
            if ($new_moon_candidate1 > $winter_solstice_jd) {
                return $new_moon_candidate2;
            }
            return $new_moon_candidate1;
        } else {
            return $new_moon_candidate2;
        }
    }

    /**
     * 生成指定年份的农历月序表和合朔儒略日列表。
     * @param int $year 公历年份。
     * @param bool $include_next_year_winter_solstice_month
     * @return array [农历月名表, 合朔儒略日列表]
     */
    public static function generateLunarCalendarData($year, $include_next_year_winter_solstice_month = true)
    {
        $winter_solstice_new_moon_jd = self::findWinterSolsticeNewMoon($year);
        $current_new_moon_jd = $winter_solstice_new_moon_jd;
        $new_moon_jds = [$current_new_moon_jd];

        $next_winter_solstice_new_moon_jd = self::findWinterSolsticeNewMoon($year + 1);

        $middle_qi_index = -1;
        $new_moon_count = -1;
        $leap_month_index = 0;
        $has_found_leap_month = false;

        $limit_jd = $next_winter_solstice_new_moon_jd;
        if (!$include_next_year_winter_solstice_month) {
             $limit_jd = SolarTerms::getNextNewMoon($next_winter_solstice_new_moon_jd + 1);
        }

        while (end($new_moon_jds) < $limit_jd) {
            $middle_qi_index++;
            $new_moon_count++;
            $current_new_moon_jd = SolarTerms::getNextNewMoon($current_new_moon_jd + 1);
            $new_moon_jds[] = $current_new_moon_jd;

            if ($new_moon_count == 0) {
                continue;
            }

            // 本月应含的中气角度（冬至为270度，即-90度，每月中气增加30度）
            $expected_middle_qi_angle = self::normalizeAngle(270 + 30 * $middle_qi_index);
            $middle_qi_jd = SolarTerms::calculateSolarTermJd($year, $expected_middle_qi_angle);

            if (JulianDateUtils::isDateGreaterOrEqual($middle_qi_jd, end($new_moon_jds)) && !$has_found_leap_month) {
                $leap_month_index = $new_moon_count + 1;
                $middle_qi_index--;
                $has_found_leap_month = true;
            }
        }
        
        // 修正总月数
        $total_months = count($new_moon_jds) - 1;

        $lunar_month_names = [];
        for ($k = 0; $k < count($new_moon_jds); $k++) {
            $month_name_index = ($k + 11 - 1) % 12; // 冬至月是十一月
            $lunar_month_names[] = Constants::YUEFEN[$month_name_index];

            if ($total_months == 13) { // 有闰月
                if ($k + 1 == $leap_month_index) {
                    $prev_month_name_index = ($k + 11 - 2) % 12;
                    $lunar_month_names[$k] = '闰' . Constants::YUEFEN[$prev_month_name_index];
                } elseif ($k + 1 > $leap_month_index) {
                    $month_name_index = ($k + 11 - 2) % 12;
                    $lunar_month_names[$k] = Constants::YUEFEN[$month_name_index];
                }
            }
        }

        return [$lunar_month_names, $new_moon_jds];
    }

    private static function normalizeAngle($angle)
    {
        $angle = fmod($angle, 360.0);
        if ($angle < 0) {
            $angle += 360.0;
        }
        return $angle;
    }
}
