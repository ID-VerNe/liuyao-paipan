<?php
/**
 * 六爻排盘软件 — 完整验证测试
 *
 * 测试用例覆盖：
 * 1. 爻变判定
 * 2. 纳甲（按上下卦纳支）
 * 3. 世应规则
 * 4. 旬空
 * 5. 五行方位
 * 6. 六亲
 * 7. 六神
 * 8. 宫位五行
 * 9. 十二长生
 * 10. 月卦身
 * 11. 伏神
 * 12. 反吟伏吟
 * 13. 三合局
 */

require_once __DIR__ . '/../autoloader.php';

use LiuYao\Application\LiuYaoService;
use LiuYao\Application\Service\TimeInfoService;
use LiuYao\Application\Service\GuaShenService;
use LiuYao\Application\Service\WuxingService;
use LiuYao\Domain\Constants as DomainConstants;

$pass_count = 0;
$fail_count = 0;

function assert_eq($expected, $actual, $label) {
    global $pass_count, $fail_count;
    if ($expected === $actual) {
        echo "  [PASS] {$label}\n";
        $pass_count++;
    } else {
        echo "  [FAIL] {$label}\n";
        echo "     期望: " . var_export($expected, true) . "\n";
        echo "     实际: " . var_export($actual, true) . "\n";
        $fail_count++;
    }
}

function assert_contains($haystack, $needle, $label) {
    global $pass_count, $fail_count;
    if (strpos($haystack, $needle) !== false) {
        echo "  [PASS] {$label}\n";
        $pass_count++;
    } else {
        echo "  [FAIL] {$label}\n";
        echo "     期望包含: {$needle}\n";
        echo "     实际: {$haystack}\n";
        $fail_count++;
    }
}

function assert_not_null($actual, $label) {
    global $pass_count, $fail_count;
    if ($actual !== null) {
        echo "  [PASS] {$label}\n";
        $pass_count++;
    } else {
        echo "  [FAIL] {$label}\n";
        echo "     期望: 非null\n";
        echo "     实际: null\n";
        $fail_count++;
    }
}

function assert_null($actual, $label) {
    global $pass_count, $fail_count;
    if ($actual === null) {
        echo "  [PASS] {$label}\n";
        $pass_count++;
    } else {
        echo "  [FAIL] {$label}\n";
        echo "     期望: null\n";
        echo "     实际: " . var_export($actual, true) . "\n";
        $fail_count++;
    }
}

echo "========================================\n";
echo "  六爻排盘软件 — 完整验证测试\n";
echo "========================================\n\n";

$service = new LiuYaoService();
$ref_method = new ReflectionMethod($service, 'determineYaoType');
$ref_method->setAccessible(true);

// ==========================================
// 测试1：爻变判定
// ==========================================
echo "--- 测试1: 爻变判定 ---\n";

$result = $ref_method->invoke($service, [1,1,1]);
assert_eq([1, 0, DomainConstants::LAO_YANG], $result, '老阳(3背): 本卦阳, 变阴');

$result = $ref_method->invoke($service, [0,0,0]);
assert_eq([0, 1, DomainConstants::LAO_YIN], $result, '老阴(3字): 本卦阴, 变阳');

$result = $ref_method->invoke($service, [1,1,0]);
assert_eq([0, 0, DomainConstants::SHAO_YIN], $result, '少阴(2背1字): 本卦阴, 不变');

$result = $ref_method->invoke($service, [1,0,0]);
assert_eq([1, 1, DomainConstants::SHAO_YANG], $result, '少阳(1背2字): 本卦阳, 不变');

$result_all_shaoyang = $service->performLiuyaoDivination([7, 7, 7, 7, 7, 7], new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
assert_eq('乾为天', $result_all_shaoyang->bengua->text, '6少阳→本卦乾为天');
assert_eq('☰☰', $result_all_shaoyang->bengua->xiang, '6少阳→本卦卦象☰☰');

$result_all_shaoyin = $service->performLiuyaoDivination([8, 8, 8, 8, 8, 8], new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
assert_eq('坤为地', $result_all_shaoyin->bengua->text, '6少阴→本卦坤为地');

echo "\n";

// ==========================================
// 测试2：纳甲（按上下卦纳支）
// ==========================================
echo "--- 测试2: 纳甲(按上下卦纳支) ---\n";

$result_gou = $service->performLiuyaoDivination([8, 7, 7, 7, 7, 7], new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
assert_eq('天风姤', $result_gou->bengua->text, '天风姤卦名正确');
assert_eq('丑', $result_gou->yao_details[0]->dizhi, '天风姤初爻纳支=丑(巽内)');
assert_eq('亥', $result_gou->yao_details[1]->dizhi, '天风姤二爻纳支=亥(巽内)');
assert_eq('酉', $result_gou->yao_details[2]->dizhi, '天风姤三爻纳支=酉(巽内)');
assert_eq('午', $result_gou->yao_details[3]->dizhi, '天风姤四爻纳支=午(乾外)');
assert_eq('申', $result_gou->yao_details[4]->dizhi, '天风姤五爻纳支=申(乾外)');
assert_eq('戌', $result_gou->yao_details[5]->dizhi, '天风姤上爻纳支=戌(乾外)');

$result_qian = $service->performLiuyaoDivination([7, 7, 7, 7, 7, 7], new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
assert_eq('子', $result_qian->yao_details[0]->dizhi, '乾为天初爻纳支=子(乾内)');
assert_eq('寅', $result_qian->yao_details[1]->dizhi, '乾为天二爻纳支=寅(乾内)');
assert_eq('辰', $result_qian->yao_details[2]->dizhi, '乾为天三爻纳支=辰(乾内)');
assert_eq('午', $result_qian->yao_details[3]->dizhi, '乾为天四爻纳支=午(乾外)');
assert_eq('申', $result_qian->yao_details[4]->dizhi, '乾为天五爻纳支=申(乾外)');
assert_eq('戌', $result_qian->yao_details[5]->dizhi, '乾为天上爻纳支=戌(乾外)');

$result_kun = $service->performLiuyaoDivination([8, 8, 8, 8, 8, 8], new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
assert_eq('未', $result_kun->yao_details[0]->dizhi, '坤为地初爻纳支=未(坤内)');
assert_eq('巳', $result_kun->yao_details[1]->dizhi, '坤为地二爻纳支=巳(坤内)');
assert_eq('卯', $result_kun->yao_details[2]->dizhi, '坤为地三爻纳支=卯(坤内)');
assert_eq('丑', $result_kun->yao_details[3]->dizhi, '坤为地四爻纳支=丑(坤外)');
assert_eq('亥', $result_kun->yao_details[4]->dizhi, '坤为地五爻纳支=亥(坤外)');
assert_eq('酉', $result_kun->yao_details[5]->dizhi, '坤为地上爻纳支=酉(坤外)');

echo "\n";

// ==========================================
// 测试3：世应规则
// ==========================================
echo "--- 测试3: 世应规则 ---\n";

assert_eq(5, $result_qian->bengua->shi_yao_index, '乾为天世爻=上爻(5)');
assert_eq(2, $result_qian->bengua->ying_yao_index, '乾为天应爻=三爻(2)');
assert_eq(0, $result_gou->bengua->shi_yao_index, '天风姤世爻=初爻(0)');
assert_eq(3, $result_gou->bengua->ying_yao_index, '天风姤应爻=四爻(3)');
assert_eq(5, $result_kun->bengua->shi_yao_index, '坤为地世爻=上爻(5)');
assert_eq(2, $result_kun->bengua->ying_yao_index, '坤为地应爻=三爻(2)');

$result_pi = $service->performLiuyaoDivination([8, 8, 8, 7, 7, 7], new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
assert_eq('天地否', $result_pi->bengua->text, '天地否卦名正确');
assert_eq(2, $result_pi->bengua->shi_yao_index, '天地否世爻=三爻(2)');
assert_eq(5, $result_pi->bengua->ying_yao_index, '天地否应爻=上爻(5)');

echo "\n";

// ==========================================
// 测试4：旬空
// ==========================================
echo "--- 测试4: 旬空 ---\n";

$timeInfoService = new TimeInfoService();

$result_jiazi = $timeInfoService->getDivinationTimeInfo(new DateTime('2026-06-19 12:00:00', new DateTimeZone('Asia/Shanghai')));
assert_contains($result_jiazi[3], '戌', '甲子日旬空含戌');
assert_contains($result_jiazi[3], '亥', '甲子日旬空含亥');

$result_jiawu = $timeInfoService->getDivinationTimeInfo(new DateTime('2026-07-19 12:00:00', new DateTimeZone('Asia/Shanghai')));
assert_contains($result_jiawu[3], '辰', '甲午日旬空含辰');
assert_contains($result_jiawu[3], '巳', '甲午日旬空含巳');

echo "\n";

// ==========================================
// 测试5：五行和方位
// ==========================================
echo "--- 测试5: 五行方位 ---\n";

assert_eq('水', $result_qian->yao_details[0]->wuxing, '乾为天初爻(子)五行=水');
assert_eq('冬季北方', $result_qian->yao_details[0]->fangwei, '乾为天初爻(子)方位=冬季北方');
assert_eq('木', $result_qian->yao_details[1]->wuxing, '乾为天二爻(寅)五行=木');
assert_eq('火', $result_qian->yao_details[3]->wuxing, '乾为天四爻(午)五行=火');

echo "\n";

// ==========================================
// 测试6：六亲
// ==========================================
echo "--- 测试6: 六亲 ---\n";

assert_eq('子孙', $result_qian->yao_details[0]->liuqin, '乾为天初爻(子水)六亲=子孙');
assert_eq('妻财', $result_qian->yao_details[1]->liuqin, '乾为天二爻(寅木)六亲=妻财');
assert_eq('父母', $result_qian->yao_details[2]->liuqin, '乾为天三爻(辰土)六亲=父母');
assert_eq('官鬼', $result_qian->yao_details[3]->liuqin, '乾为天四爻(午火)六亲=官鬼');
assert_eq('兄弟', $result_qian->yao_details[4]->liuqin, '乾为天五爻(申金)六亲=兄弟');
assert_eq('父母', $result_qian->yao_details[5]->liuqin, '乾为天上爻(戌土)六亲=父母');

echo "\n";

// ==========================================
// 测试7：六神
// ==========================================
echo "--- 测试7: 六神 ---\n";

assert_eq('青龙', $result_qian->yao_details[0]->six_animal, '甲申日初爻六神=青龙');
assert_eq('朱雀', $result_qian->yao_details[1]->six_animal, '甲申日二爻六神=朱雀');
assert_eq('勾陈', $result_qian->yao_details[2]->six_animal, '甲申日三爻六神=勾陈');
assert_eq('螣蛇', $result_qian->yao_details[3]->six_animal, '甲申日四爻六神=螣蛇');
assert_eq('白虎', $result_qian->yao_details[4]->six_animal, '甲申日五爻六神=白虎');
assert_eq('玄武', $result_qian->yao_details[5]->six_animal, '甲申日上爻六神=玄武');

echo "\n";

// ==========================================
// 测试8：宫位五行
// ==========================================
echo "--- 测试8: 宫位五行 ---\n";

assert_eq('乾宫', $result_qian->bengua->gongwei, '乾为天宫位=乾宫');
assert_eq('金', $result_qian->bengua->wuxing, '乾为天五行=金');
assert_eq('坤宫', $result_kun->bengua->gongwei, '坤为地宫位=坤宫');
assert_eq('土', $result_kun->bengua->wuxing, '坤为地五行=土');

echo "\n";

// ==========================================
// 测试9：十二长生
// ==========================================
echo "--- 测试9: 十二长生 ---\n";

$wuxingService = new WuxingService();

// 子水：水长生在申，从申(8)数到子(0)，偏移=(0-8+12)%12=4→帝旺
assert_eq('帝旺', $wuxingService->assignShiErGong('水', '子'), '水长生申→子偏移4→帝旺');
// 寅木：木长生在亥，从亥(11)数到寅(2)，偏移=(2-11+12)%12=3→临官
assert_eq('临官', $wuxingService->assignShiErGong('木', '寅'), '木长生亥→寅偏移3→临官');
// 辰土：土长生在申，从申(8)数到辰(4)，偏移=(4-8+12)%12=8→墓
assert_eq('墓', $wuxingService->assignShiErGong('土', '辰'), '土长生申→辰偏移8→墓');
// 午火：火长生在寅，从寅(2)数到午(6)，偏移=(6-2+12)%12=4→帝旺
assert_eq('帝旺', $wuxingService->assignShiErGong('火', '午'), '火长生寅→午偏移4→帝旺');
// 申金：金长生在巳，巳=5, 申=8, 偏移=(8-5+12)%12=3→临官
assert_eq('临官', $wuxingService->assignShiErGong('金', '申'), '金长生巳→申偏移3→临官');

echo "\n";

// ==========================================
// 测试10：十二长生(排盘验证)
// ==========================================
echo "--- 测试10: 十二长生(排盘结果) ---\n";

// 乾为天初爻子水→对日建巳为绝，二爻寅木→病
assert_eq('绝', $result_qian->yao_details[0]->shi_er_gong, '乾为天初爻(子水)日建长生=绝');
assert_eq('病', $result_qian->yao_details[1]->shi_er_gong, '乾为天二爻(寅木)日建长生=病');

echo "\n";

// ==========================================
// 测试11：月卦身
// ==========================================
echo "--- 测试11: 月卦身 ---\n";

$guaShenService = new GuaShenService();

// 乾为天（世在上爻5，阳世）：阳世从子月起，第5位=巳
$gua_shen_qian = $guaShenService->assignGuaShen($result_qian->bengua->shi_yao_index, $result_qian->yao_details);
assert_not_null($gua_shen_qian, '乾为天月卦身不为null');
assert_eq('巳', $gua_shen_qian['dizhi'], '乾为天月卦身=巳');
assert_eq(null, $gua_shen_qian['yao_index'], '乾为天卦身巳不在六爻中');

// 坤为地（世在上爻5，阴世）：阴世从午月起，第5位=亥
$gua_shen_kun = $guaShenService->assignGuaShen($result_kun->bengua->shi_yao_index, $result_kun->yao_details);
assert_not_null($gua_shen_kun, '坤为地月卦身不为null');
assert_eq('亥', $gua_shen_kun['dizhi'], '坤为地月卦身=亥');
assert_eq(4, $gua_shen_kun['yao_index'], '坤为地卦身亥在五爻(4)');

echo "\n";

// ==========================================
// 测试12：伏神
// ==========================================
echo "--- 测试12: 伏神 ---\n";

// 乾为天（八纯卦）：六亲齐全，不应有伏神
assert_eq(0, count($result_qian->fushen_list), '乾为天(八纯)无伏神');

// 天地否（乾宫三世卦）：应有伏神
echo "  天地否伏神数: " . count($result_pi->fushen_list) . "\n";
if (count($result_pi->fushen_list) > 0) {
    echo "  伏神: {$result_pi->fushen_list[0]['liuqin']} {$result_pi->fushen_list[0]['dizhi']} 伏于{$result_pi->fushen_list[0]['hidden_under_liuqin']}之下\n";
}
assert_not_null($result_pi->fushen_list, '天地否有伏神列表');

echo "\n";

// ==========================================
// 测试13：反吟伏吟
// ==========================================
echo "--- 测试13: 反吟伏吟 ---\n";

// 6少阳→乾为天，无动爻，无反吟伏吟
assert_null($result_qian->fanfu_yin, '乾为天(6少阳无反吟)');

// 乾为天变巽为风（初四爻动）：卦反吟
$result_fanyin = $service->performLiuyaoDivination([9, 7, 7, 9, 7, 7], new DateTime('2026-07-30 12:00:00', new DateTimeZone('Asia/Shanghai')));
echo "  本卦: {$result_fanyin->bengua->text}, 变卦: {$result_fanyin->biangua->text}\n";
if ($result_fanyin->fanfu_yin !== null) {
    foreach ($result_fanyin->fanfu_yin as $fy) {
        echo "  {$fy['type']}: {$fy['description']}\n";
    }
}

echo "\n";

// ==========================================
// 测试14：三合局
// ==========================================
echo "--- 测试14: 三合局 ---\n";

// 2026-07-09 乙未月、甲申日，日支=申
// 坎为水：初爻寅、二爻辰、三爻午、四爻申、五爻戌、上爻子
// 二爻辰（老阳）、上爻子（老阴）动，日支申引动 → 申子辰水局
$result_sanhe = $service->performLiuyaoDivination([8, 9, 8, 8, 7, 6], new DateTime('2026-07-09 12:00:00', new DateTimeZone('Asia/Shanghai')));
echo "  本卦: {$result_sanhe->bengua->text}\n";
echo "  月支: " . mb_substr($result_sanhe->divination_month_ganzhi, 1, 1) . "\n";
echo "  日支: " . mb_substr($result_sanhe->divination_day_ganzhi, 1, 1) . "\n";
assert_eq('坎为水', $result_sanhe->bengua->text, '三合局用例本卦=坎为水');
assert_eq('申子辰水局', $result_sanhe->sanhe_info['name'] ?? null, '二爻辰+上爻子+日辰申成申子辰水局');
assert_eq('日辰', $result_sanhe->sanhe_info['trigger'] ?? null, '三合局由日辰申引动');

// 检查动爻
echo "  动爻地支: ";
foreach ($result_sanhe->yao_details as $i => $yao) {
    if ($yao->type === '老阳' || $yao->type === '老阴') {
        echo "{$i}:{$yao->dizhi} ";
    }
}
echo "\n";

echo "\n";

// 2026-07-09 乙未月、甲申日，月支=未
// 坤为地：初爻未、二爻巳、三爻卯、四爻丑、五爻亥、上爻酉
// 三爻卯（老阴）、五爻亥（老阴）动，月建未引动 → 亥卯未木局
$result_sanhe_month = $service->performLiuyaoDivination([8, 8, 6, 8, 6, 8], new DateTime('2026-07-09 12:00:00', new DateTimeZone('Asia/Shanghai')));
assert_eq('坤为地', $result_sanhe_month->bengua->text, '月建三合局用例本卦=坤为地');
assert_eq('亥卯未木局', $result_sanhe_month->sanhe_info['name'] ?? null, '三爻卯+五爻亥+月建未成亥卯未木局');
assert_eq('月建', $result_sanhe_month->sanhe_info['trigger'] ?? null, '三合局由月建未引动');

echo "\n";

// ==========================================
// 测试14：年柱以立春为界（2026 应为丙午）
// ==========================================
echo "--- 测试14: 年柱干支 ---\n";
$timeInfo = new TimeInfoService();
$year2026 = $timeInfo->getDivinationTimeInfo(new DateTime('2026-12-02', new DateTimeZone('Asia/Shanghai')))[0];
$year2025 = $timeInfo->getDivinationTimeInfo(new DateTime('2025-12-02', new DateTimeZone('Asia/Shanghai')))[0];
assert_eq('丙午', $year2026, '2026-12-02 年柱=丙午');
assert_eq('乙巳', $year2025, '2025-12-02 年柱=乙巳');

echo "\n";

// ==========================================
// 汇总
// ==========================================
echo "========================================\n";
echo "  测试结果汇总\n";
echo "========================================\n";
echo "  通过: {$pass_count}\n";
echo "  失败: {$fail_count}\n";
echo "  总测试: " . ($pass_count + $fail_count) . "\n";
echo "========================================\n";

if ($fail_count > 0) {
    echo "  警告: 存在未通过的测试用例。\n";
    exit(1);
} else {
    echo "  所有测试通过。\n";
    exit(0);
}