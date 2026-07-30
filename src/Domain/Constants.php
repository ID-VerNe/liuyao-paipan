<?php

namespace LiuYao\Domain;

/**
 * 常量兼容层
 * 所有常量已拆分到 Domain\Constants\ 子命名空间下。
 * 本文件提供向后兼容引用，新代码应直接使用 GuaConst / WuxingConst / LiuyaoConst。
 *
 * @deprecated 使用对应的 Domain\Constants\* 类
 */
class Constants
{
    // GuaConst 常量
    const GUA_DICT = \LiuYao\Domain\Constants\GuaConst::GUA_DICT;
    const NAJIA_INNER = \LiuYao\Domain\Constants\GuaConst::NAJIA_INNER;
    const NAJIA_OUTER = \LiuYao\Domain\Constants\GuaConst::NAJIA_OUTER;
    const BAGONG_GUA_SEQUENCE = \LiuYao\Domain\Constants\GuaConst::BAGONG_GUA_SEQUENCE;
    const SHI_YING_RULES = \LiuYao\Domain\Constants\GuaConst::SHI_YING_RULES;

    // LiuyaoConst 常量
    const LAO_YANG = \LiuYao\Domain\Constants\LiuyaoConst::LAO_YANG;
    const LAO_YIN = \LiuYao\Domain\Constants\LiuyaoConst::LAO_YIN;
    const SHAO_YIN = \LiuYao\Domain\Constants\LiuyaoConst::SHAO_YIN;
    const SHAO_YANG = \LiuYao\Domain\Constants\LiuyaoConst::SHAO_YANG;
    const XUNKONG_MAP = \LiuYao\Domain\Constants\LiuyaoConst::XUNKONG_MAP;
    const TIANGAN_LIST = \LiuYao\Domain\Constants\LiuyaoConst::TIANGAN_LIST;
    const DIZHI_LIST = \LiuYao\Domain\Constants\LiuyaoConst::DIZHI_LIST;
    const SIX_ANIMALS_ORDER = \LiuYao\Domain\Constants\LiuyaoConst::SIX_ANIMALS_ORDER;
    const START_ANIMAL_MAP = \LiuYao\Domain\Constants\LiuyaoConst::START_ANIMAL_MAP;

    // WuxingConst 常量
    const DIZHI_WUXING_FANGWEI_MAP = \LiuYao\Domain\Constants\WuxingConst::DIZHI_WUXING_FANGWEI_MAP;
    const WUXING_RELATIONS = \LiuYao\Domain\Constants\WuxingConst::WUXING_RELATIONS;
    const LIUQIN_PARENT = \LiuYao\Domain\Constants\WuxingConst::LIUQIN_PARENT;
    const LIUQIN_CHILD = \LiuYao\Domain\Constants\WuxingConst::LIUQIN_CHILD;
    const LIUQIN_OFFICIAL = \LiuYao\Domain\Constants\WuxingConst::LIUQIN_OFFICIAL;
    const LIUQIN_WEALTH = \LiuYao\Domain\Constants\WuxingConst::LIUQIN_WEALTH;
    const LIUQIN_BROTHER = \LiuYao\Domain\Constants\WuxingConst::LIUQIN_BROTHER;
    const CLASH_PAIRS = \LiuYao\Domain\Constants\WuxingConst::CLASH_PAIRS;
    const COMBINATION_PAIRS = \LiuYao\Domain\Constants\WuxingConst::COMBINATION_PAIRS;
    const PROGRESSION_MAP = \LiuYao\Domain\Constants\WuxingConst::PROGRESSION_MAP;
}