<?php
/**
 * #33 回归：7/8 阴阳语义、变爻/空破、飞伏与即时饮食应期。
 */
require_once __DIR__ . '/../autoloader.php';

use LiuYao\Application\LiuYaoService;
use LiuYao\Application\Service\WuxingService;
use LiuYao\Agent\ChartTool;
use LiuYao\Agent\ChartFacts;

$pass = 0;
$fail = 0;
function check($cond, $msg) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$msg}\n"; }
    else { $fail++; echo "  [FAIL] {$msg}\n"; }
}

$service = new LiuYaoService();
$date = new DateTime('2026-12-03 09:37:05', new DateTimeZone('Asia/Shanghai'));

$reviewed = $service->performLiuyaoDivination([7, 7, 6, 8, 7, 7], $date);
check($reviewed->bengua->text === '风泽中孚', 'coins 7,7,6,8,7,7 → 风泽中孚');
check($reviewed->biangua->text === '风天小畜', 'coins 7,7,6,8,7,7 → 风天小畜');
check(array_map(fn($y) => $y->type, $reviewed->yao_details) === [
    \LiuYao\Domain\Constants::SHAO_YANG,
    \LiuYao\Domain\Constants::SHAO_YANG,
    \LiuYao\Domain\Constants::LAO_YIN,
    \LiuYao\Domain\Constants::SHAO_YIN,
    \LiuYao\Domain\Constants::SHAO_YANG,
    \LiuYao\Domain\Constants::SHAO_YANG,
], '爻性为 少阳/少阳/老阴/少阴/少阳/少阳');

$reversed = $service->performLiuyaoDivination([8, 8, 6, 7, 8, 8], $date);
check($reversed->bengua->text === '雷地豫', 'coins 8,8,6,7,8,8 → 雷地豫（旧记录不再误判为中孚）');
check($reversed->biangua->text === '雷山小过', 'coins 8,8,6,7,8,8 → 雷山小过');

$serialize = new ReflectionMethod(ChartTool::class, 'serialize');
$serialize->setAccessible(true);
$chart = $serialize->invoke(null, $reviewed, [7, 7, 6, 8, 7, 7]);

check($chart['yaos'][0]['monthPo'] === true && $chart['yaos'][0]['dayChong'] === true, '初爻巳火月破日冲');
check($chart['yaos'][1]['kong'] === true && $chart['yaos'][5]['kong'] === true, '二爻/六爻卯木旬空');
check($chart['yaos'][2]['bianDizhi'] === '辰' && $chart['yaos'][2]['bianJin'] === '化进神', '三爻丑土动化辰土（化进神）');

$wuxing = new WuxingService();
check($wuxing->isLiuChong('午', '子') === true && $wuxing->isLiuChong('子', '午') === true, '六冲按 WuxingService 双向判断');

check(ChartTool::parseKong('寅 卯') === ['寅', '卯'], '旬空解析：空格格式');
check(ChartTool::parseKong('寅卯') === ['寅', '卯'], '旬空解析：无空格格式');
check(ChartTool::parseKong('(寅 卯)') === ['寅', '卯'], '旬空解析：括号格式');

$facts = (new ChartFacts($chart, '中午吃什么', '饮食'))->build();
$ws = implode('；', $facts['wangshuai']['items']);
check(str_contains($ws, '飞破伏出'), 'facts 输出飞神月破日冲→飞破伏出');
check($facts['yongshen']['mode'] === '伏藏', '用神妻财伏藏');
check($facts['dongbian']['entries'][0]['chong_shi'] === true, '三爻丑土动冲世未土');
$bian = $facts['dongbian']['entries'][0]['bian'] ?? [];
check(($bian['dizhi'] ?? '') === '辰' && ($bian['liuqin'] ?? '') === '兄弟' && ($bian['jin'] ?? '') === '化进神' && ($bian['kong'] ?? null) === false, 'facts 变爻直接读取 ChartTool 字段');

$legacy = $chart;
foreach ($legacy['yaos'] as &$legacyYao) {
    unset($legacyYao['bianDizhi'], $legacyYao['bianWuxing'], $legacyYao['bianLiuqin'], $legacyYao['bianJin'], $legacyYao['bianKong']);
}
unset($legacyYao);
$legacyBian = (new ChartFacts($legacy, '中午吃什么', '饮食'))->build()['dongbian']['entries'][0]['bian'] ?? [];
check(($legacyBian['dizhi'] ?? '') === '辰' && ($legacyBian['liuqin'] ?? '') === '兄弟' && ($legacyBian['jin'] ?? '') === '化进神', '旧盘缺 bian* 字段时兼容推算变爻');
$fushenShen = array_values(array_filter($facts['fushen_all'], fn($f) => $f['dizhi'] === '申'))[0] ?? [];
check(!empty($fushenShen['fushen_day_hai']), '伏神申金与日辰亥相害');
check(str_contains(implode('；', $facts['lines']['定应期']), '即时择选'), '即时饮食问题不取远期应期');

$factsToday = (new ChartFacts($chart, '今天中午吃什么', '饮食'))->build();
check($factsToday['yingqi'] === [], '“今天中午吃什么”也不返回远期应期候选');

$humanize = new ReflectionMethod(\LiuYao\Agent\ToolService::class, 'humanizeCitations');
$humanize->setAccessible(true);
$clean = $humanize->invoke(new \LiuYao\Agent\ToolService([]), "结论见依据[S1]，另一条[S3]，未知[S9]。", [
    ['citation' => 'S1', 'book' => '增删卜易'],
    ['citation' => 'S3', 'book' => '卜筮正宗'],
]);
check(!str_contains($clean, '[S') && str_contains($clean, '《增删卜易》') && str_contains($clean, '《卜筮正宗》'), '最终稿清洗 [S#] 为《书名》');
check(!str_contains($clean, '《》'), '找不到证据的引用标记直接移除');

echo "\n通过 {$pass}，失败 {$fail}\n";
exit($fail > 0 ? 1 : 0);
