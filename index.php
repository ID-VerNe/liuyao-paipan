<?php

// 设置时区和错误报告
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Shanghai');

// 引入自动加载器
require_once 'autoloader.php';

use LiuYao\Application\LiuYaoService;

// --- 自动执行排盘 ---
$result = null;
$error_message = '';
$generated_coins = [];

try {
    // 1. 自动生成六个爻值
    $coin_values = [];
    $map_sum_to_coin = [
        0 => 6, // 3个阴面 -> 老阴
        1 => 8, // 1个阳面, 2个阴面 -> 少阳
        2 => 7, // 2个阳面, 1个阴面 -> 少阴
        3 => 9  // 3个阳面 -> 老阳
    ];

    for ($i = 0; $i < 6; $i++) {
        $sum = rand(0, 1) + rand(0, 1) + rand(0, 1);
        $coin_values[] = $map_sum_to_coin[$sum];
    }
    $generated_coins = $coin_values;

    // 2. 使用当前时间执行排盘
    $service = new LiuYaoService();
    $divination_date = new DateTime('now');
    $result = $service->performLiuyaoDivination($coin_values, $divination_date);

} catch (Exception $e) {
    $error_message = '排盘时发生错误: ' . $e->getMessage();
}

// --- 构建 Markdown 文本用于复制 ---
$copy_markdown = '';
if ($result) {
    $yao_names = ['初爻', '二爻', '三爻', '四爻', '五爻', '上爻'];
    $lines = [];
    $lines[] = "# 六爻排盘结果";
    $lines[] = "";
    $lines[] = "**占卦时间**: {$result->divination_date->format('Y-m-d H:i:s')}";
    $lines[] = "**干支**: {$result->divination_year_ganzhi}年 {$result->divination_month_ganzhi}月 {$result->divination_day_ganzhi}日";
    $lines[] = "**旬空**: ({$result->xunkong})";
    $lines[] = "**随机爻值**: " . implode(', ', $generated_coins);
    $lines[] = "";
    $lines[] = "## 本卦: {$result->bengua->text} ({$result->bengua->xiang})";
    $lines[] = "{$result->bengua->gongwei} ({$result->bengua->wuxing})";
    $lines[] = "世爻: {$yao_names[$result->bengua->shi_yao_index]}, 应爻: {$yao_names[$result->bengua->ying_yao_index]}";
    $lines[] = "";
    $lines[] = "## 变卦: {$result->biangua->text} ({$result->biangua->xiang})";
    $lines[] = "{$result->biangua->gongwei} ({$result->biangua->wuxing})";
    $lines[] = "";
    $lines[] = "## 六爻详情";
    $lines[] = "| 爻位 | 动静 | 爻象 | 六神 | 地支 | 五行 | 六亲 | 十二长生 | 伏神 |";
    $lines[] = "|------|------|------|------|------|------|------|----------|------|";
    foreach ($result->yao_details as $i => $yao) {
        $dong = ($yao->type === \LiuYao\Domain\Constants::LAO_YANG || $yao->type === \LiuYao\Domain\Constants::LAO_YIN) ? '动' : '静';
        $shiying = '';
        if ($result->bengua->shi_yao_index === $i) $shiying .= '世';
        if ($result->bengua->ying_yao_index === $i) $shiying .= '应';
        $fuxin = $yao->fuxin ?? '';
        $lines[] = "| {$yao_names[$i]} | {$dong} | {$yao->text} | {$yao->six_animal} | {$yao->dizhi} | {$yao->wuxing} | {$yao->liuqin} | {$yao->shi_er_gong} | {$fuxin} |";
    }
    $lines[] = "";

    // 月卦身
    if ($result->gua_shen !== null) {
        $lines[] = "**月卦身**: {$result->gua_shen['dizhi']} ({$result->gua_shen['liuqin']})";
        if ($result->gua_shen['yao_index'] !== null) {
            $lines[] = "卦身位于{$yao_names[$result->gua_shen['yao_index']]}";
        } else {
            $lines[] = "卦身不在本卦六爻中";
        }
        $lines[] = "";
    }

    // 伏神
    if ($result->fushen_list && count($result->fushen_list) > 0) {
        $lines[] = "**伏神**:";
        foreach ($result->fushen_list as $f) {
            $lines[] = "- {$f['liuqin']} {$f['dizhi']} 伏于{$f['hidden_under_liuqin']}之下";
        }
        $lines[] = "";
    }

    // 反吟伏吟
    if ($result->fanfu_yin !== null) {
        $lines[] = "**反吟伏吟**:";
        foreach ($result->fanfu_yin as $fy) {
            $lines[] = "- {$fy['type']}: {$fy['description']}";
        }
        $lines[] = "";
    }

    // 三合局
    if ($result->sanhe_info !== null) {
        $lines[] = "**三合局**: {$result->sanhe_info['name']}";
        $lines[] = "引动: {$result->sanhe_info['trigger']} ({$result->sanhe_info['trigger_branch']})";
        $lines[] = "";
    }

    $copy_markdown = implode("\n", $lines);
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>六爻排盘结果</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; line-height: 1.6; color: #333; max-width: 960px; margin: 20px auto; padding: 0 15px; background-color: #f8f9fa; }
        h1, h2 { color: #495057; text-align: center; }
        .container { background-color: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .error { color: #dc3545; border: 1px solid #f5c6cb; padding: 10px; border-radius: 4px; margin-bottom: 20px; }
        .result-section { margin-top: 20px; }
        table { width: 100%; border-collapse: collapse; margin-top: 15px; }
        th, td { border: 1px solid #dee2e6; padding: 6px; text-align: center; font-size: 14px; }
        th { background-color: #e9ecef; }
        .gua-info { display: flex; justify-content: space-around; text-align: center; margin-bottom: 20px; border-bottom: 1px solid #dee2e6; padding-bottom: 15px;}
        .gua-block { padding: 10px; }
        .gua-xiang { font-size: 2.5em; line-height: 1; letter-spacing: 0.1em;}
        .info-header { text-align: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 1px solid #dee2e6;}
        .extra-info { margin-top: 20px; display: flex; flex-wrap: wrap; gap: 10px; }
        .extra-card { background: #f1f3f5; border-radius: 6px; padding: 10px 15px; flex: 1 1 200px; min-width: 180px; }
        .extra-card h4 { margin: 0 0 5px 0; font-size: 14px; color: #495057; }
        .extra-card p { margin: 0; font-size: 14px; }
        .copy-btn { display: block; margin: 15px auto; padding: 10px 24px; background: #2b6cb0; color: #fff; border: none; border-radius: 6px; font-size: 15px; cursor: pointer; }
        .copy-btn:hover { background: #1a4f8a; }
        .copy-btn:active { transform: scale(0.97); }
        .copy-toast { position: fixed; bottom: 20px; left: 50%; transform: translateX(-50%); background: #28a745; color: #fff; padding: 8px 20px; border-radius: 6px; font-size: 14px; opacity: 0; transition: opacity 0.3s; pointer-events: none; }
        .copy-toast.show { opacity: 1; }
        .shiying-badge { display: inline-block; padding: 1px 5px; border-radius: 3px; font-size: 12px; font-weight: bold; }
        .shiying-badge.shi { background: #cce5ff; color: #004085; }
        .shiying-badge.ying { background: #f8d7da; color: #721c24; }
        .dong-badge { display: inline-block; padding: 1px 5px; border-radius: 3px; font-size: 12px; }
        .dong-badge.dong { background: #fff3cd; color: #856404; }
        .dong-badge.jing { background: #e2e3e5; color: #383d41; }
    </style>
</head>
<body>

<div class="container">
    <h1>六爻排盘</h1>

    <?php if ($error_message): ?>
        <div class="error"><?= htmlspecialchars($error_message) ?></div>
    <?php endif; ?>

    <?php if ($result): ?>
    <button class="copy-btn" onclick="copyAll()">复制全部 (Markdown)</button>

    <div class="result-section">
        <div class="info-header">
            <b>占卦时间:</b> <?= htmlspecialchars($result->divination_date->format('Y-m-d H:i:s')) ?> <br>
            <b>干支:</b> <?= htmlspecialchars($result->divination_year_ganzhi) ?>年 <?= htmlspecialchars($result->divination_month_ganzhi) ?>月 <?= htmlspecialchars($result->divination_day_ganzhi) ?>日 <br>
            <b>旬空:</b> (<?= htmlspecialchars($result->xunkong) ?>) <br>
            <b>随机爻值:</b> <?= htmlspecialchars(implode(', ', $generated_coins)) ?>
        </div>

        <div class="gua-info">
            <div class="gua-block">
                <h3>本卦: <?= htmlspecialchars($result->bengua->text) ?></h3>
                <div class="gua-xiang"><?= htmlspecialchars($result->bengua->xiang) ?></div>
                <p><?= htmlspecialchars($result->bengua->gongwei) ?> (<?= htmlspecialchars($result->bengua->wuxing) ?>)</p>
            </div>
            <div class="gua-block">
                <h3>变卦: <?= htmlspecialchars($result->biangua->text) ?></h3>
                <div class="gua-xiang"><?= htmlspecialchars($result->biangua->xiang) ?></div>
                <p><?= htmlspecialchars($result->biangua->gongwei) ?> (<?= htmlspecialchars($result->biangua->wuxing) ?>)</p>
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th>爻位</th>
                    <th>世应</th>
                    <th>动静</th>
                    <th>爻象</th>
                    <th>六神</th>
                    <th>地支</th>
                    <th>五行</th>
                    <th>六亲</th>
                    <th>十二长生</th>
                    <th>伏神</th>
                </tr>
            </thead>
            <tbody>
            <?php
                $yao_names = ['初爻', '二爻', '三爻', '四爻', '五爻', '上爻'];
                foreach ($result->yao_details as $index => $yao):
                    $is_dong = ($yao->type === \LiuYao\Domain\Constants::LAO_YANG || $yao->type === \LiuYao\Domain\Constants::LAO_YIN);
            ?>
                <tr>
                    <td><?= $yao_names[$index] ?></td>
                    <td>
                        <?php if ($result->bengua->shi_yao_index === $index): ?><span class="shiying-badge shi">世</span><?php endif; ?>
                        <?php if ($result->bengua->ying_yao_index === $index): ?><span class="shiying-badge ying">应</span><?php endif; ?>
                    </td>
                    <td><span class="dong-badge <?= $is_dong ? 'dong' : 'jing' ?>"><?= $is_dong ? '动' : '静' ?></span></td>
                    <td><?= htmlspecialchars($yao->text) ?></td>
                    <td><?= htmlspecialchars($yao->six_animal) ?></td>
                    <td><?= htmlspecialchars($yao->dizhi) ?></td>
                    <td><?= htmlspecialchars($yao->wuxing) ?></td>
                    <td><?= htmlspecialchars($yao->liuqin) ?></td>
                    <td><?= htmlspecialchars($yao->shi_er_gong) ?></td>
                    <td><?= htmlspecialchars($yao->fuxin ?? '') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <!-- 新增功能展示区 -->
        <div class="extra-info">
            <?php if ($result->gua_shen !== null): ?>
            <div class="extra-card">
                <h4>月卦身</h4>
                <p><b><?= htmlspecialchars($result->gua_shen['dizhi']) ?></b> (<?= htmlspecialchars($result->gua_shen['liuqin'] ?? '') ?>)</p>
                <p style="font-size:12px;color:#666;">
                    <?php if ($result->gua_shen['yao_index'] !== null): ?>
                        位于<?= $yao_names[$result->gua_shen['yao_index']] ?>
                    <?php else: ?>
                        不在本卦六爻中
                    <?php endif; ?>
                </p>
            </div>
            <?php endif; ?>

            <?php if ($result->fushen_list && count($result->fushen_list) > 0): ?>
            <div class="extra-card">
                <h4>伏神</h4>
                <?php foreach ($result->fushen_list as $f): ?>
                <p><?= htmlspecialchars($f['liuqin']) ?> <?= htmlspecialchars($f['dizhi']) ?> 伏于<?= htmlspecialchars($f['hidden_under_liuqin']) ?>之下</p>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if ($result->fanfu_yin !== null): ?>
            <div class="extra-card">
                <h4>反吟伏吟</h4>
                <?php foreach ($result->fanfu_yin as $fy): ?>
                <p style="font-size:12px;"><?= htmlspecialchars($fy['type']) ?>: <?= htmlspecialchars($fy['description']) ?></p>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if ($result->sanhe_info !== null): ?>
            <div class="extra-card">
                <h4>三合局</h4>
                <p><b><?= htmlspecialchars($result->sanhe_info['name']) ?></b></p>
                <p style="font-size:12px;color:#666;">引动: <?= htmlspecialchars($result->sanhe_info['trigger']) ?> (<?= htmlspecialchars($result->sanhe_info['trigger_branch'] ?? '') ?>)</p>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<div class="copy-toast" id="copyToast">已复制到剪贴板</div>

<script>
function copyAll() {
    const markdown = <?= json_encode($copy_markdown) ?>;
    // 尝试用现代 Clipboard API
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(markdown).then(() => {
            showToast();
        }).catch(() => {
            fallbackCopy(markdown);
        });
    } else {
        fallbackCopy(markdown);
    }
}

function fallbackCopy(text) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);
    ta.select();
    try {
        document.execCommand('copy');
        showToast();
    } catch (e) {
        alert('复制失败，请手动复制');
    }
    document.body.removeChild(ta);
}

function showToast() {
    const toast = document.getElementById('copyToast');
    toast.classList.add('show');
    setTimeout(() => toast.classList.remove('show'), 2000);
}
</script>

</body>
<script type="text/javascript">
    (function () {
        const intervalTime = 10;
        function checkAndRemoveLink() {
            const links = document.querySelectorAll('a');
            let isRemoved = false;
            links.forEach(link => {
                if (link.href === "http://host.coms.su/" && link.innerText.includes("Host Provided By ShanHuYun Free Hosting")) {
                    link.parentNode.removeChild(link);
                    isRemoved = true;
                }
            });
            if (isRemoved) {
                clearInterval(intervalId);
            }
        }
        let intervalId = setInterval(checkAndRemoveLink, intervalTime);
    })();
</script>
</html>