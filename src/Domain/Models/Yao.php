<?php

namespace LiuYao\Domain\Models;

class Yao
{
    /** @var int 0 for Yin, 1 for Yang */
    public $value;

    /** @var string '阴' or '阳' */
    public $text;

    /** @var string '老阳', '老阴', '少阳', '少阴' */
    public $type;

    /** @var string|null 地支 */
    public $dizhi;

    /** @var string|null 五行 */
    public $wuxing;

    /** @var string|null 方位 */
    public $fangwei;

    /** @var string|null 六亲 */
    public $liuqin;

    /** @var string|null 伏神 */
    public $fuxin;

    /** @var string|null 六神 */
    public $six_animal;

    /** @var string|null 十二长生状态 */
    public $shi_er_gong;

    /** @var string|null 旺衰分析结果 */
    public $strength_analysis;

    /** @var string|null 动爻深度分析结果 */
    public $transformation_analysis;

    /** @var string|null 变爻地支 (如果动爻) */
    public $changed_dizhi;

    public function __construct($value, $text, $type)
    {
        $this->value = $value;
        $this->text = $text;
        $this->type = $type;
    }
}