export interface GlossaryTerm {
  readonly term: string;
  readonly description: string;
}

export const GLOSSARY_TERMS: readonly GlossaryTerm[] = [
  { term: '纳甲', description: '把天干、地支配入八卦六爻，形成可断的干支盘面。' },
  { term: '世应', description: '世爻代表问卦人，应爻代表对方、环境或所问之事的另一端。' },
  { term: '六亲', description: '父母、兄弟、子孙、妻财、官鬼五类关系，用来取用神与判断事体。' },
  { term: '六神', description: '青龙、朱雀、勾陈、螣蛇、白虎、玄武，辅助取象与判断语气。' },
  { term: '伏神', description: '本卦六亲不全时，藏在飞神之下的六亲，代表未显露的条件。' },
  { term: '月卦身', description: '以月建确定卦身，用来看事情的主体与落点。' },
  { term: '反吟伏吟', description: '动变后地支重复或相冲，常提示反复、停滞或旧事重提。' },
  { term: '日建长生', description: '以本爻五行对日支所得的十二长生状态，仅作辅助参考，不直接参与旺衰评分。' },
  { term: '三合局', description: '三个地支合成一局，代表力量聚合或事情形成合力。' },
];
