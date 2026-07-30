<?php
/**
 * 六爻排盘 — 64卦全面验证
 *
 * 枚举所有64卦，验证：
 * 1. 卦名正确
 * 2. 纳甲（地支）正确
 * 3. 世应位置正确
 * 4. 宫位五行正确
 * 5. 六亲正确
 *
 * 预期值来自固定规则（纳甲表、八宫卦序、世应规则），不依赖外部参考数据。
 */

require_once __DIR__ . '/../autoloader.php';

use LiuYao\Application\LiuYaoService;
use LiuYao\Domain\Constants\GuaConst;
use LiuYao\Domain\Constants\WuxingConst;
use LiuYao\Domain\Constants\LiuyaoConst;
use LiuYao\Domain\Constants as DomainConstants;
use LiuYao\GuaData;

$pass_count = 0;
$fail_count = 0;
$total = 0;

function assert_eq($expected, $actual, $label) {
    global $pass_count, $fail_count, $total;
    $total++;
    if ($expected === $actual) {
        $pass_count++;
    } else {
        echo "  [FAIL] {$label}\n";
        echo "     期望: " . var_export($expected, true) . "\n";
        echo "     实际: " . var_export($actual, true) . "\n";
        $fail_count++;
    }
}

function assert_eq_array($expected, $actual, $label) {
    global $pass_count, $fail_count, $total;
    $total++;
    if ($expected === $actual) {
        $pass_count++;
    } else {
        echo "  [FAIL] {$label}\n";
        echo "     期望: " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n";
        echo "     实际: " . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
        $fail_count++;
    }
}

// 八卦的爻值（从下到上）
$TRIGRAM_VALUES = [
    '乾' => [1, 1, 1],
    '坤' => [0, 0, 0],
    '震' => [1, 0, 0],
    '巽' => [0, 1, 1],
    '坎' => [0, 1, 0],
    '离' => [1, 0, 1],
    '艮' => [0, 0, 1],
    '兑' => [1, 1, 0],
];

// 爻值到coin值（静爻）
function valueToCoin($val) {
    return $val === 1 ? 8 : 7; // 阳=少阳, 阴=少阴
}

// 构建预期纳甲
function expectedNajia($upper_gua, $lower_gua) {
    $inner = GuaConst::NAJIA_INNER[$lower_gua] ?? ['?', '?', '?'];
    $outer = GuaConst::NAJIA_OUTER[$upper_gua] ?? ['?', '?', '?'];
    return [$inner[0], $inner[1], $inner[2], $outer[0], $outer[1], $outer[2]];
}

// 加载gua.json
$gua_details = GuaData::loadGuaDetails();

echo "========================================\n";
echo "  64卦全面验证\n";
echo "========================================\n\n";

$service = new LiuYaoService();

$gua_index = 0;
foreach ($gua_details as $key => $info) {
    $gua_index++;
    $lower_name = mb_substr($key, 0, 1);
    $upper_name = mb_substr($key, 1, 1);

    $full_name = $info['full_name'] ?? '未知';
    $expected_wuxing = $info['wuxing'] ?? '?';
    $expected_gongwei = $info['gongwei'] ?? '?';

    // 构造爻值
    $lower_vals = $TRIGRAM_VALUES[$lower_name] ?? [0, 0, 0];
    $upper_vals = $TRIGRAM_VALUES[$upper_name] ?? [0, 0, 0];
    $gua_values = array_merge($lower_vals, $upper_vals);
    $coin_values = array_map('valueToCoin', $gua_values);

    // 执行排盘
    $result = $service->performLiuyaoDivination($coin_values, new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));

    // 验证卦名
    assert_eq($full_name, $result->bengua->text, "{$gua_index}.{$full_name}: 卦名");

    // 验证宫位五行
    assert_eq($expected_gongwei, $result->bengua->gongwei, "{$gua_index}.{$full_name}: 宫位={$expected_gongwei}");
    assert_eq($expected_wuxing, $result->bengua->wuxing, "{$gua_index}.{$full_name}: 五行={$expected_wuxing}");

    // 验证纳甲
    $expected_najia = expectedNajia($upper_name, $lower_name);
    $yao_names = ['初', '二', '三', '四', '五', '上'];
    for ($i = 0; $i < 6; $i++) {
        $actual_dizhi = $result->yao_details[$i]->dizhi ?? '?';
        assert_eq($expected_najia[$i], $actual_dizhi, "{$gua_index}.{$full_name}: {$yao_names[$i]}爻纳支={$expected_najia[$i]}");
    }

    // 验证世应
    $gua_sequence = GuaConst::BAGONG_GUA_SEQUENCE[$expected_gongwei] ?? [];
    $gua_index_in_gong = array_search($full_name, $gua_sequence);
    if ($gua_index_in_gong !== false) {
        $expected_shi_ying = GuaConst::SHI_YING_RULES[$gua_index_in_gong] ?? [-1, -1];
        assert_eq($expected_shi_ying[0], $result->bengua->shi_yao_index, "{$gua_index}.{$full_name}: 世爻={$expected_shi_ying[0]}");
        assert_eq($expected_shi_ying[1], $result->bengua->ying_yao_index, "{$gua_index}.{$full_name}: 应爻={$expected_shi_ying[1]}");
    }

    if ($gua_index % 8 == 0) {
        echo "  已验证 {$gua_index}/64 卦...\n";
    }
}

echo "\n";

// 验证六亲（乾为天作为基准）
echo "--- 六亲验证（乾为天） ---\n";
$qian_coins = array_map('valueToCoin', array_merge($TRIGRAM_VALUES['乾'], $TRIGRAM_VALUES['乾']));
$result_qian = $service->performLiuyaoDivination($qian_coins, new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
// 乾为天（乾宫金）：子水→子孙，寅木→妻财，辰土→父母，午火→官鬼，申金→兄弟，戌土→父母
$expected_liuqin_qian = ['子孙', '妻财', '父母', '官鬼', '兄弟', '父母'];
for ($i = 0; $i < 6; $i++) {
    assert_eq($expected_liuqin_qian[$i], $result_qian->yao_details[$i]->liuqin, "乾为天{$yao_names[$i]}爻六亲={$expected_liuqin_qian[$i]}");
}

// 验证六亲（坤为地作为基准）
echo "--- 六亲验证（坤为地） ---\n";
$kun_coins = array_map('valueToCoin', array_merge($TRIGRAM_VALUES['坤'], $TRIGRAM_VALUES['坤']));
$result_kun = $service->performLiuyaoDivination($kun_coins, new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
// 坤为地（坤宫土）：未土→兄弟，巳火→父母，卯木→官鬼，丑土→兄弟，亥水→妻财，酉金→子孙
$expected_liuqin_kun = ['兄弟', '父母', '官鬼', '兄弟', '妻财', '子孙'];
for ($i = 0; $i < 6; $i++) {
    assert_eq($expected_liuqin_kun[$i], $result_kun->yao_details[$i]->liuqin, "坤为地{$yao_names[$i]}爻六亲={$expected_liuqin_kun[$i]}");
}

// 验证六亲（坎为水）
echo "--- 六亲验证（坎为水） ---\n";
$kan_coins = array_map('valueToCoin', array_merge($TRIGRAM_VALUES['坎'], $TRIGRAM_VALUES['坎']));
$result_kan = $service->performLiuyaoDivination($kan_coins, new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
// 坎为水（坎宫水）：寅木→子孙，辰土→官鬼，午火→妻财，申金→父母，戌土→官鬼，子水→兄弟
$expected_liuqin_kan = ['子孙', '官鬼', '妻财', '父母', '官鬼', '兄弟'];
for ($i = 0; $i < 6; $i++) {
    assert_eq($expected_liuqin_kan[$i], $result_kan->yao_details[$i]->liuqin, "坎为水{$yao_names[$i]}爻六亲={$expected_liuqin_kan[$i]}");
}

// 验证六亲（离为火）
echo "--- 六亲验证（离为火） ---\n";
$li_coins = array_map('valueToCoin', array_merge($TRIGRAM_VALUES['离'], $TRIGRAM_VALUES['离']));
$result_li = $service->performLiuyaoDivination($li_coins, new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
// 离为火（离宫火）：卯木→父母，丑土→子孙，亥水→官鬼，酉金→妻财，未土→子孙，巳火→兄弟
$expected_liuqin_li = ['父母', '子孙', '官鬼', '妻财', '子孙', '兄弟'];
for ($i = 0; $i < 6; $i++) {
    assert_eq($expected_liuqin_li[$i], $result_li->yao_details[$i]->liuqin, "离为火{$yao_names[$i]}爻六亲={$expected_liuqin_li[$i]}");
}

echo "\n========================================\n";
echo "  验证结果汇总\n";
echo "========================================\n";
echo "  通过: {$pass_count}\n";
echo "  失败: {$fail_count}\n";
echo "  总测试: {$total}\n";
echo "========================================\n";

if ($fail_count > 0) {
    echo "  警告: 存在未通过的验证。\n";
    exit(1);
} else {
    echo "  所有64卦验证通过。\n";
    exit(0);
}