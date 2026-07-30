<?php

namespace LiuYao\Utils\LunarCalendar;

class JulianDateUtils
{
    /**
     * 将儒略日（JD）转换为公历日期数组。
     * 注意：此函数为简化实现，不完全等同于ephem.Date，但用于日期差异计算是准确的。
     * @param float $jd 儒略日
     * @param float $ut_offset UTC 偏移量（小时）
     * @return array [year, month, day, hour, minute, second]
     */
    public static function jdToDate($jd, $ut_offset = 0)
    {
        $jd = $jd + $ut_offset / 24.0;
        $jd = $jd + 0.5;
        $z = floor($jd);
        $f = $jd - $z;

        if ($z < 2299161) {
            $a = $z;
        } else {
            $alpha = floor(($z - 1867216.25) / 36524.25);
            $a = $z + 1 + $alpha - floor($alpha / 4);
        }

        $b = $a + 1524;
        $c = floor(($b - 122.1) / 365.25);
        $d = floor(365.25 * $c);
        $e = floor(($b - $d) / 30.6001);

        $day_frac = $b - $d - floor(30.6001 * $e) + $f;
        $day = floor($day_frac);

        if ($e < 14) {
            $month = $e - 1;
        } else {
            $month = $e - 13;
        }

        if ($month > 2) {
            $year = $c - 4716;
        } else {
            $year = $c - 4715;
        }
        
        $frac_of_day = $day_frac - $day;
        $hour = floor($frac_of_day * 24);
        $minute = floor(($frac_of_day * 24 - $hour) * 60);
        $second = round((($frac_of_day * 24 - $hour) * 60 - $minute) * 60);

        return [$year, $month, $day, $hour, $minute, $second];
    }

    /**
     * 计算两个儒略日（考虑 UTC+8 时区）之间的天数差。
     * @param float $jd1 第一个儒略日。
     * @param float $jd2 第二个儒略日。
     * @return int 天数差。
     */
    public static function getDateDifference($jd1, $jd2)
    {
        return floor($jd1 + 8 / 24 + 0.5) - floor($jd2 + 8 / 24 + 0.5);
    }

    /**
     * 比较两个儒略日（考虑 UTC+8 时区），判断 jd1 是否大于或等于 jd2。
     * @param float $jd1 第一个儒略日。
     * @param float $jd2 第二个儒略日。
     * @return bool 如果 jd1 大于或等于 jd2，则返回 true；否则返回 false。
     */
    public static function isDateGreaterOrEqual($jd1, $jd2)
    {
        return self::getDateDifference($jd1, $jd2) >= 0;
    }
}
