<?php

namespace LiuYao\Agent;

use LiuYao\Utils\LunarCalendar\Converters;

/**
 * 日期表达式 -> 公历日期 / 流日干支
 *
 * 单一入口，避免 ChartFacts 和工具层各自解析一套。
 * 默认以起卦时间为基准；LLM 可显式要求以“现在”为基准。
 */
class DateResolver
{
    private const TZ = 'Asia/Shanghai';

    private const BRANCH_WUXING = [
        '子' => '水', '丑' => '土', '寅' => '木', '卯' => '木', '辰' => '土', '巳' => '火',
        '午' => '火', '未' => '土', '申' => '金', '酉' => '金', '戌' => '土', '亥' => '水',
    ];

    private const WEEKDAY = ['日', '一', '二', '三', '四', '五', '六'];

    public static function resolve(string $expression, string $chartTime = '', string $basis = 'chart'): array
    {
        $expression = trim($expression);
        if ($expression === '') {
            return ['ok' => false, 'error' => 'DATE_EMPTY', 'message' => '日期表达式为空'];
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
        $base = self::parseBase($chartTime);
        $basis = $basis === 'now' ? 'now' : 'chart';
        if ($basis === 'now' || $base === null) {
            $base = $now;
            $basis = 'now';
        }

        $target = null;
        $label = '';
        $offset = null;

        // 相对日：先匹配更长词，避免“大后天”被“后天”截断。
        $relative = [
            '大前天' => -3, '前天' => -2, '昨天' => -1, '昨日' => -1,
            '大后天' => 3, '后天' => 2, '明天' => 1, '明日' => 1, '明儿' => 1, '明晚' => 1,
            '今天' => 0, '今日' => 0, '今晚' => 0, '今夜' => 0,
            '现在' => 0, '当前' => 0, '此刻' => 0, 'now' => 0,
        ];
        foreach ($relative as $word => $days) {
            if (mb_stripos($expression, $word, 0, 'UTF-8') !== false) {
                $label = $word;
                $offset = $days;
                $target = $base->modify(($days >= 0 ? '+' : '') . $days . ' day');
                break;
            }
        }

        // 绝对日期：2026-12-03 / 2026年12月3日 / 2026/12/3
        if ($target === null && preg_match('/(\d{4})\s*[年\/\-]\s*(\d{1,2})\s*[月\/\-]\s*(\d{1,2})\s*日?/u', $expression, $m)) {
            $label = $m[0];
            $target = self::safeDate((int)$m[1], (int)$m[2], (int)$m[3]);
        }

        // 绝对日期：12月3日 / 12月3号 / 12/3（缺年份时取起卦年）
        if ($target === null && preg_match('/(?<!\d)(\d{1,2})\s*月\s*(\d{1,2})\s*[日号]?/u', $expression, $m)) {
            $label = $m[0];
            $year = (int)$base->format('Y');
            $target = self::safeDate($year, (int)$m[1], (int)$m[2]);
            // 起卦在年末、目标在年初时，按下一年的日期理解。
            if ($target !== null && $target < $base->setTime(0, 0) && (int)$base->format('n') >= 10 && (int)$m[1] <= 3) {
                $target = self::safeDate($year + 1, (int)$m[1], (int)$m[2]);
            }
        }

        if ($target === null && preg_match('/(?<![\d\/])(\d{1,2})\s*[\/\-]\s*(\d{1,2})(?!\d)/u', $expression, $m)) {
            $label = $m[0];
            $year = (int)$base->format('Y');
            $target = self::safeDate($year, (int)$m[1], (int)$m[2]);
        }

        // 周几：本周三 / 下周三 / 下下周一
        if ($target === null && preg_match('/(本|下|下下)\s*(?:周|星期)\s*([一二三四五六日天1-7])/u', $expression, $m)) {
            $label = $m[0];
            $map = ['一' => 1, '二' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '日' => 7, '天' => 7,
                '1' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 5, '6' => 6, '7' => 7];
            $targetWeekday = $map[$m[2]] ?? null;
            if ($targetWeekday !== null) {
                $current = (int)$base->format('N'); // 1=周一 ... 7=周日
                $weekOffset = $m[1] === '本' ? 0 : ($m[1] === '下' ? 1 : 2);
                $delta = $targetWeekday - $current + $weekOffset * 7;
                if ($m[1] === '本' && $delta < 0) $delta += 7;
                $target = $base->modify(($delta >= 0 ? '+' : '') . $delta . ' day');
            }
        }

        if ($target === null) {
            return ['ok' => false, 'error' => 'DATE_NOT_RESOLVED', 'message' => '无法识别日期表达式：' . $expression];
        }

        $target = $target->setTime(0, 0);
        $solar = $target->format('Y-m-d');
        $dayGanzhi = (string)(Converters::solarToLunar($solar)[2] ?? '');
        $dayZhi = mb_substr($dayGanzhi, 1, 1);
        $offsetDays = (int)$base->setTime(0, 0)->diff($target)->format('%r%a');

        return [
            'ok' => true,
            'label' => $label,
            'solar' => $solar,
            'day_ganzhi' => $dayGanzhi,
            'day_zhi' => $dayZhi,
            'day_wuxing' => self::BRANCH_WUXING[$dayZhi] ?? '',
            'weekday' => '星期' . self::WEEKDAY[(int)$target->format('w')],
            'offset_days' => $offsetDays,
            'basis' => $basis,
            'base_time' => $base->format('Y-m-d H:i:s'),
        ];
    }

    private static function parseBase(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') return null;
        foreach (['Y年m月d日 H:i:s', 'Y-m-d H:i:s', 'Y/m/d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone(self::TZ));
            if ($date) return $date;
        }
        $ts = strtotime($value);
        if ($ts === false) return null;
        return (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone(self::TZ));
    }

    private static function safeDate(int $year, int $month, int $day): ?\DateTimeImmutable
    {
        if (!checkdate($month, $day, $year)) return null;
        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day), new \DateTimeZone(self::TZ));
    }
}
