<?php

namespace LiuYao\Application\Service;

use LiuYao\Domain\Constants\LiuyaoConst;

/**
 * 六神服务
 * 根据日干确定六神（青龙、朱雀、勾陈、螣蛇、白虎、玄武）顺序
 */
class SixAnimalService
{
    /**
     * 根据日干分配六神
     * @param string $day_gan 日干（甲、乙、丙等）
     * @return array 六神列表（从初爻到上爻）
     */
    public function assignSixAnimals(string $day_gan): array
    {
        $start_animal = LiuyaoConst::START_ANIMAL_MAP[$day_gan] ?? null;
        if ($start_animal === null) throw new \ValueError("输入的天干不正确。");

        $start_index = array_search($start_animal, LiuyaoConst::SIX_ANIMALS_ORDER);
        $result_animals = [];
        for ($i = 0; $i < 6; $i++) {
            $result_animals[] = LiuyaoConst::SIX_ANIMALS_ORDER[($start_index + $i) % 6];
        }
        return $result_animals;
    }
}