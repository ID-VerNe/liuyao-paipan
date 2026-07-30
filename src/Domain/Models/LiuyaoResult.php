<?php

namespace LiuYao\Domain\Models;

class LiuyaoResult
{
    /** @var Gua */
    public $bengua;

    /** @var Gua */
    public $biangua;

    /** @var Yao[] */
    public $yao_details;

    /** @var string|null */
    public $divination_year_ganzhi;

    /** @var string|null */
    public $divination_month_ganzhi;

    /** @var string|null */
    public $divination_day_ganzhi;

    /** @var string|null */
    public $xunkong;

    /** @var \DateTime|null */
    public $divination_date;

    /** @var array|null 伏神列表 */
    public $fushen_list;

    /** @var array|null 月卦身信息 */
    public $gua_shen;

    /** @var array|null 反吟伏吟信息 */
    public $fanfu_yin;

    /** @var array|null 三合局信息 */
    public $sanhe_info;

    public function __construct(Gua $bengua, Gua $biangua, array $yao_details)
    {
        $this->bengua = $bengua;
        $this->biangua = $biangua;
        $this->yao_details = $yao_details;
    }
}