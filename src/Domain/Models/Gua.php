<?php

namespace LiuYao\Domain\Models;

class Gua
{
    /** @var Yao[] */
    public $yao_list;

    /** @var string */
    public $text;

    /** @var string */
    public $xiang;

    /** @var string|null */
    public $wuxing;

    /** @var string|null */
    public $gongwei;

    /** @var array|null */
    public $info;

    /** @var int|null 世爻索引 (0-5) */
    public $shi_yao_index;

    /** @var int|null 应爻索引 (0-5) */
    public $ying_yao_index;

    public function __construct($yao_list, $text, $xiang)
    {
        $this->yao_list = $yao_list;
        $this->text = $text;
        $this->xiang = $xiang;
    }
}
