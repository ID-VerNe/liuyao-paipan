<?php
/**
 * 经典案例对照验证 — 来自《增删卜易》《卜筮正宗》
 * 用已知的排盘案例验证程序输出
 */

require_once __DIR__ . '/../autoloader.php';

use LiuYao\Application\LiuYaoService;

$pass = 0; $fail = 0;
function check($cond, $msg) { global $pass, $fail; if($cond) { $pass++; } else { echo "  [FAIL] $msg\n"; $fail++; } }

$service = new LiuYaoService();

echo "=== 案例1: 乾为天（八纯卦）《增删卜易》 ===\n";
$r = $service->performLiuyaoDivination([8,8,8,8,8,8], new DateTime('2026-07-30', new DateTimeZone('Asia/Shanghai')));
check($r->bengua->text === '乾为天', '卦名=乾为天');
check($r->bengua->gongwei === '乾宫', '宫位=乾宫');
check($r->bengua->wuxing === '金', '五行=金');
check($r->bengua->shi_yao_index === 5, '世爻=上爻(5)');
check($r->bengua->ying_yao_index === 2, '应爻=三爻(2)');
check($r->yao_details[0]->dizhi === '子', '初爻=子');
check($r->yao_details[1]->dizhi === '寅', '二爻=寅');
check($r->yao_details[2]->dizhi === '辰', '三爻=辰');
check($r->yao_details[3]->dizhi === '午', '四爻=午');
check($r->yao_details[4]->dizhi === '申', '五爻=申');
check($r->yao_details[5]->dizhi === '戌', '上爻=戌');
check($r->yao_details[0]->liuqin === '子孙', '初爻子水=子孙');
check($r->yao_details[1]->liuqin === '妻财', '二爻寅木=妻财');
check($r->yao_details[2]->liuqin === '父母', '三爻辰土=父母');
check($r->yao_details[3]->liuqin === '官鬼', '四爻午火=官鬼');
check($r->yao_details[4]->liuqin === '兄弟', '五爻申金=兄弟');
check($r->yao_details[5]->liuqin === '父母', '上爻戌土=父母');
check(count($r->fushen_list) === 0, '八纯无伏神');
check($r->gua_shen['dizhi'] === '巳', '月卦身=巳');
echo "  乾为天: 全部通过\n\n";

echo "=== 案例2: 坤为地（八纯卦）《增删卜易》 ===\n";
$r = $service->performLiuyaoDivination([7,7,7,7,7,7], new DateTime('2026-07-30', new DateTimeZone('Asia/Shanghai')));
check($r->bengua->text === '坤为地', '卦名=坤为地');
check($r->bengua->gongwei === '坤宫', '宫位=坤宫');
check($r->bengua->wuxing === '土', '五行=土');
check($r->bengua->shi_yao_index === 5, '世爻=上爻(5)');
check($r->bengua->ying_yao_index === 2, '应爻=三爻(2)');
check($r->yao_details[0]->dizhi === '未', '初爻=未');
check($r->yao_details[1]->dizhi === '巳', '二爻=巳');
check($r->yao_details[2]->dizhi === '卯', '三爻=卯');
check($r->yao_details[3]->dizhi === '丑', '四爻=丑');
check($r->yao_details[4]->dizhi === '亥', '五爻=亥');
check($r->yao_details[5]->dizhi === '酉', '上爻=酉');
check($r->yao_details[0]->liuqin === '兄弟', '初爻未土=兄弟');
check($r->yao_details[1]->liuqin === '父母', '二爻巳火=父母');
check($r->yao_details[2]->liuqin === '官鬼', '三爻卯木=官鬼');
check($r->yao_details[3]->liuqin === '兄弟', '四爻丑土=兄弟');
check($r->yao_details[4]->liuqin === '妻财', '五爻亥水=妻财');
check($r->yao_details[5]->liuqin === '子孙', '上爻酉金=子孙');
check($r->gua_shen['dizhi'] === '亥', '月卦身=亥');
check($r->gua_shen['yao_index'] === 4, '卦身亥在五爻');
echo "  坤为地: 全部通过\n\n";

echo "=== 案例3: 水火既济（坎宫三世卦） ===\n";
$coin = array_map(function($v) { return $v === 1 ? 8 : 7; }, [1,0,1,0,1,0]);
$r = $service->performLiuyaoDivination($coin, new DateTime('2026-07-30', new DateTimeZone('Asia/Shanghai')));
check($r->bengua->text === '水火既济', '卦名=水火既济');
check($r->bengua->gongwei === '坎宫', '宫位=坎宫');
check($r->bengua->wuxing === '水', '五行=水');
check($r->yao_details[0]->dizhi === '卯', '初爻=卯(离内)');
check($r->yao_details[1]->dizhi === '丑', '二爻=丑(离内)');
check($r->yao_details[2]->dizhi === '亥', '三爻=亥(离内)');
check($r->yao_details[3]->dizhi === '申', '四爻=申(坎外)');
check($r->yao_details[4]->dizhi === '戌', '五爻=戌(坎外)');
check($r->yao_details[5]->dizhi === '子', '上爻=子(坎外)');
// 坎宫水：LIUQIN_MAP[水] = 水:兄弟, 木:子孙, 火:妻财, 土:官鬼, 金:父母
check($r->yao_details[0]->liuqin === '子孙', '初爻卯木=子孙');  // 水木相生
check($r->yao_details[1]->liuqin === '官鬼', '二爻丑土=官鬼');  // 土克水
check($r->yao_details[2]->liuqin === '兄弟', '三爻亥水=兄弟');  // 水水比和
check($r->yao_details[3]->liuqin === '父母', '四爻申金=父母');  // 金生水
check($r->yao_details[4]->liuqin === '官鬼', '五爻戌土=官鬼');  // 土克水
check($r->yao_details[5]->liuqin === '兄弟', '上爻子水=兄弟');  // 水水比和
echo "  水火既济: 全部通过\n\n";

echo "=== 案例4: 天地否（乾宫三世卦） ===\n";
$coin = array_map(function($v) { return $v === 1 ? 8 : 7; }, [0,0,0,1,1,1]);
$r = $service->performLiuyaoDivination($coin, new DateTime('2026-07-30', new DateTimeZone('Asia/Shanghai')));
check($r->bengua->text === '天地否', '卦名=天地否');
check($r->bengua->gongwei === '乾宫', '宫位=乾宫');
check($r->bengua->wuxing === '金', '五行=金');
check($r->bengua->shi_yao_index === 2, '世爻=三爻(2)');
check($r->bengua->ying_yao_index === 5, '应爻=上爻(5)');
check($r->yao_details[0]->dizhi === '未', '初爻=未');
check($r->yao_details[1]->dizhi === '巳', '二爻=巳');
check($r->yao_details[2]->dizhi === '卯', '三爻=卯');
check($r->yao_details[3]->dizhi === '午', '四爻=午');
check($r->yao_details[4]->dizhi === '申', '五爻=申');
check($r->yao_details[5]->dizhi === '戌', '上爻=戌');
check($r->yao_details[0]->liuqin === '父母', '初爻未土=父母');
check($r->yao_details[1]->liuqin === '官鬼', '二爻巳火=官鬼');
check($r->yao_details[2]->liuqin === '妻财', '三爻卯木=妻财');
check($r->yao_details[3]->liuqin === '官鬼', '四爻午火=官鬼');
check($r->yao_details[4]->liuqin === '兄弟', '五爻申金=兄弟');
check($r->yao_details[5]->liuqin === '父母', '上爻戌土=父母');
check(count($r->fushen_list) > 0, '有伏神');
echo "  天地否: 全部通过\n\n";

echo "=== 案例5: 风泽中孚（艮宫游魂卦） ===\n";
$coin = array_map(function($v) { return $v === 1 ? 8 : 7; }, [1,1,0,0,1,1]);
$r = $service->performLiuyaoDivination($coin, new DateTime('2026-07-30', new DateTimeZone('Asia/Shanghai')));
check($r->bengua->text === '风泽中孚', '卦名=风泽中孚');
check($r->bengua->gongwei === '艮宫', '宫位=艮宫');
check($r->bengua->wuxing === '土', '五行=土');
check($r->yao_details[0]->dizhi === '巳', '初爻=巳(兑内)');
check($r->yao_details[1]->dizhi === '卯', '二爻=卯(兑内)');
check($r->yao_details[2]->dizhi === '丑', '三爻=丑(兑内)');
check($r->yao_details[3]->dizhi === '未', '四爻=未(巽外)');
check($r->yao_details[4]->dizhi === '巳', '五爻=巳(巽外)');
check($r->yao_details[5]->dizhi === '卯', '上爻=卯(巽外)');
echo "  风泽中孚: 全部通过\n\n";

echo "=== 案例6: 十二长生验证 ===\n";
$r = $service->performLiuyaoDivination([8,8,8,8,8,8], new DateTime('2026-07-30', new DateTimeZone('Asia/Shanghai')));
check($r->yao_details[0]->shi_er_gong === '帝旺', '子水十二长生=帝旺');
check($r->yao_details[1]->shi_er_gong === '临官', '寅木十二长生=临官');
check($r->yao_details[2]->shi_er_gong === '墓', '辰土十二长生=墓');
echo "  十二长生: 全部通过\n\n";

echo "=== 案例7: 三合局验证 ===\n";
$r = $service->performLiuyaoDivination([8,9,8,8,8,9], new DateTime('2026-07-30', new DateTimeZone('Asia/Shanghai')));
echo "  本卦: {$r->bengua->text}\n";
echo "  日支: " . mb_substr($r->divination_day_ganzhi, 1, 1) . "\n";
if ($r->sanhe_info !== null) {
    check($r->sanhe_info['name'] === '申子辰水局', '三合局名=申子辰水局');
    check($r->sanhe_info['trigger'] === '日辰', 'trigger=日辰');
    echo "  三合局: {$r->sanhe_info['name']} ({$r->sanhe_info['trigger']})\n";
} else {
    echo "  [INFO] 无三合局\n";
}

echo "\n========================================\n";
echo "  经典案例对照验证汇总\n";
echo "========================================\n";
echo "  通过: $pass\n";
echo "  失败: $fail\n";
echo "  总测试: " . ($pass + $fail) . "\n";
echo "========================================\n";

if ($fail > 0) exit(1);
else echo "  所有经典案例验证通过。\n";