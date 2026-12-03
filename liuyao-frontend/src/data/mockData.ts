import type { DivinationResult } from '../types';

export const mockResult: DivinationResult = {
  time: '2024年10月24日 14:30',
  ganzhi: '甲辰年 甲戌月 丙寅日',
  xunkong: '戌亥 (日空)',
  yuejian: '戌',
  richen: '寅',
  bengua: {
    name: '地水师',
    upperSymbol: '☷',
    lowerSymbol: '☵',
    gongwei: '坎宫',
    wuxing: '水',
    type: '本卦',
    extra: '归魂卦',
  },
  biangua: {
    name: '雷水解',
    upperSymbol: '☳',
    lowerSymbol: '☵',
    gongwei: '震宫',
    wuxing: '木',
    type: '变卦',
    extra: '初爻变',
  },
  yaos: [
    { position: '六爻', shiYing: '应', isMoving: false, symbol: '⚋', animal: '青龙', dizhi: '酉', wuxing: '金', liuqin: '子孙', shiErGong: '绝', fushen: '--' },
    { position: '五爻', shiYing: '--', isMoving: false, symbol: '⚋', animal: '玄武', dizhi: '亥', wuxing: '水', liuqin: '兄弟', shiErGong: '病', fushen: '--' },
    { position: '四爻', shiYing: '--', isMoving: false, symbol: '⚋', animal: '白虎', dizhi: '丑', wuxing: '土', liuqin: '官鬼', shiErGong: '衰', fushen: '--' },
    { position: '三爻', shiYing: '世', isMoving: false, symbol: '⚋', animal: '螣蛇', dizhi: '午', wuxing: '火', liuqin: '父母', shiErGong: '帝旺', fushen: '--' },
    { position: '二爻', shiYing: '--', isMoving: false, symbol: '⚊', animal: '勾陈', dizhi: '辰', wuxing: '土', liuqin: '官鬼', shiErGong: '墓', fushen: '--' },
    { position: '初爻', shiYing: '--', isMoving: true, symbol: '⚋ ○', animal: '朱雀', dizhi: '寅', wuxing: '木', liuqin: '妻财', shiErGong: '临官', fushen: '寅木 妻财' },
  ],
  yueGuaShen: '巳火 (父母)',
  fushen: '寅木 (妻财)',
  fanfuYin: '坤震反吟',
  sanhe: '寅午戌火局',
};

export const NAV_ITEMS = [
  { label: '新排盘', href: '#', active: true },
  { label: '排盘历史', href: '#', active: false },
  { label: '易学课堂', href: '#', active: false },
] as const;

export const YAO_POSITIONS = ['初爻', '二爻', '三爻', '四爻', '五爻', '六爻'] as const;

export const TABLE_HEADERS = ['爻位', '世应', '动静', '爻象', '六神', '地支', '五行', '六亲', '日建长生', '变爻', '空破', '伏神'] as const;