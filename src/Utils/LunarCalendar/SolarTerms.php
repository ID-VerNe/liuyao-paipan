<?php

namespace LiuYao\Utils\LunarCalendar;

/**
 * Class SolarTerms
 * 包含计算二十四节气、合朔（新月）等核心天文数据的功能。
 * 算法基于《天文算法》(Astronomical Algorithms by Jean Meeus) 中的简化模型，
 * 以纯PHP实现，替代原Python代码中对 ephem 库的依赖。
 */
class SolarTerms
{
    // 儒略世纪 J2000.0 的儒略日数
    const J2000 = 2451545.0;

    /**
     * 计算从J2000.0起算的儒略世纪数
     * @param float $jd 儒略日
     * @return float
     */
    private static function getJulianCenturies($jd)
    {
        return ($jd - self::J2000) / 36525.0;
    }

    /**
     * 将角度从度转换为弧度
     * @param float $degrees
     * @return float
     */
    private static function toRadians($degrees)
    {
        return $degrees * M_PI / 180.0;
    }

    /**
     * 将角度从弧度转换为度
     * @param float $radians
     * @return float
     */
    private static function toDegrees($radians)
    {
        return $radians * 180.0 / M_PI;
    }

    /**
     * 将角度标准化到 0-360 度范围
     * @param float $degrees
     * @return float
     */
    private static function normalizeDegrees($degrees)
    {
        $degrees = fmod($degrees, 360.0);
        if ($degrees < 0) {
            $degrees += 360.0;
        }
        return $degrees;
    }

    /**
     * 计算太阳的平黄经 (Mean Longitude)
     * @param float $T 儒略世纪数
     * @return float 角度（度）
     */
    private static function getSunMeanLongitude($T)
    {
        // L0 = 280.46646 + 36000.76983 * T + 0.0003032 * T^2
        $L0 = 280.46646 + $T * (36000.76983 + $T * 0.0003032);
        return self::normalizeDegrees($L0);
    }

    /**
     * 计算太阳的平近点角 (Mean Anomaly)
     * @param float $T 儒略世纪数
     * @return float 角度（度）
     */
    private static function getSunMeanAnomaly($T)
    {
        // M = 357.52911 + 35999.05029 * T - 0.0001537 * T^2
        $M = 357.52911 + $T * (35999.05029 - $T * 0.0001537);
        return self::normalizeDegrees($M);
    }

    /**
     * 计算太阳的真实黄经 (True Ecliptic Longitude)
     * @param float $T 儒略世纪数
     * @return float 角度（度）
     */
    public static function getSolarLongitude($jd)
    {
        $T = self::getJulianCenturies($jd);
        $L0 = self::getSunMeanLongitude($T);
        $M = self::getSunMeanAnomaly($T);

        // C = (1.914602 - 0.004817 * T - 0.000014 * T^2) * sin(M) + ...
        $C = (1.914602 - $T * (0.004817 + $T * 0.000014)) * sin(self::toRadians($M))
           + (0.019993 - $T * 0.000101) * sin(self::toRadians(2 * $M))
           + 0.000289 * sin(self::toRadians(3 * $M));

        $true_longitude = $L0 + $C;
        return self::normalizeDegrees($true_longitude);
    }

    /**
     * 计算月亮的平黄经 (Mean Longitude)
     * @param float $T 儒略世纪数
     * @return float 角度（度）
     */
    private static function getMoonMeanLongitude($T)
    {
        // L' = 218.3164477 + 481267.88123421 * T - 0.0015786 * T^2
        $L_prime = 218.3164477 + $T * (481267.88123421 - $T * 0.0015786);
        return self::normalizeDegrees($L_prime);
    }

    /**
     * 计算月亮的平近点角 (Mean Anomaly)
     * @param float $T 儒略世纪数
     * @return float 角度（度）
     */
    private static function getMoonMeanAnomaly($T)
    {
        // M' = 134.9633964 + 477198.8675055 * T + 0.0087414 * T^2
        $M_prime = 134.9633964 + $T * (477198.8675055 + $T * 0.0087414);
        return self::normalizeDegrees($M_prime);
    }

    /**
     * 计算月亮和太阳的平均距角 (Mean Elongation)
     * @param float $T 儒略世纪数
     * @return float 角度（度）
     */
    private static function getMeanElongation($T)
    {
        // D = 297.8501921 + 445267.1114034 * T - 0.0018819 * T^2
        $D = 297.8501921 + $T * (445267.1114034 - $T * 0.0018819);
        return self::normalizeDegrees($D);
    }

    /**
     * 估算最接近给定儒略日的合朔（新月）时间
     * @param float $jd
     * @return float 儒略日
     */
    public static function getNextNewMoon($jd)
    {
        $T_approx = self::getJulianCenturies($jd);
        // k is an integer representing the number of new moons since J2000.0
        $k = ($T_approx * 36525) / 29.530588853;
        $k = floor($k) + 0.5; // Start with a guess for the k-th new moon

        while (true) {
            $T = $k / 1236.85;
            $D = self::getMeanElongation($T);
            $M_sun = self::getSunMeanAnomaly($T);
            $M_moon = self::getMoonMeanAnomaly($T);

            // Correction term
            $E = 1 - 0.002516 * $T - 0.0000074 * $T * $T;
            $jd_new_moon_approx = 2451550.09766 + 29.530588861 * $k + 0.00015437 * $T * $T;

            $correction = -0.40614 * sin(self::toRadians($M_moon))
                        + 0.17321 * sin(self::toRadians($M_sun)) * $E
                        + 0.01608 * sin(self::toRadians(2 * $D))
                        // ... other smaller terms omitted for simplicity but sufficient for this application
                        ;
            
            $jd_new_moon = $jd_new_moon_approx + $correction;

            if ($jd_new_moon > $jd) {
                return $jd_new_moon;
            }
            $k++;
        }
    }

    /**
     * 精确计算指定年份和角度的节气儒略日（UT 时间）。
     * @param int $year 公历年份。
     * @param float $angle 节气对应的太阳黄经角度（0-360度）。
     * @return float 节气对应的儒略日（UT 时间）。
     */
    public static function calculateSolarTermJd($year, $angle)
    {
        // 估算一个初始儒略日：从当年 1 月 1 日起，按太阳黄经对应的年内日数估算。
        // 不能直接用 angle/360 * 365.2422，否则立春等前半年节气会从年末起算，迭代到下一年的同一节气。
        $jd_approx = self::J2000 + ($year - 2000) * 365.2422 + (((int)$angle + 79) % 360);

        $jd1 = $jd_approx;
        for ($i = 0; $i < 10; $i++) { // 迭代10次以逼近
            $jd2 = $jd1;
            $solar_lon = self::getSolarLongitude($jd2);
            $diff = $angle - $solar_lon;
            // 修正角度差，处理跨越360度的情况
            if ($diff < -180) $diff += 360;
            if ($diff > 180) $diff -= 360;
            
            // 太阳每天大约移动1度，所以儒略日的调整量约等于黄经差值
            $jd1 += $diff;
            
            if (abs($jd1 - $jd2) < 0.00001) { // 精度达到约1秒
                break;
            }
        }
        return $jd1;
    }
}
