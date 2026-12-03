<?php
require __DIR__ . '/../autoloader.php';
use LiuYao\Application\LiuYaoService;
$date = new DateTime('2026-12-03 09:37:05', new DateTimeZone('Asia/Shanghai'));
foreach ([[8,8,6,7,8,8], [7,7,6,8,7,7], [8,8,8,7,8,8]] as $coins) {
    $r = (new LiuYaoService())->performLiuyaoDivination($coins, $date);
    echo json_encode(['coins'=>$coins,'ben'=>$r->bengua->text,'bian'=>$r->biangua->text,'yaos'=>array_map(fn($y)=>[$y->type,$y->value,$y->dizhi,$y->liuqin],$r->yao_details)], JSON_UNESCAPED_UNICODE), PHP_EOL;
}
