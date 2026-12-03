export interface YaoDetail {
  readonly position: string;
  readonly shiYing: '世' | '应' | '--';
  readonly isMoving: boolean;
  readonly symbol: string;
  readonly animal: string;
  readonly dizhi: string;
  readonly wuxing: string;
  readonly liuqin: string;
  readonly shiErGong: string;
  readonly fushen: string;
  readonly kong?: boolean;
  readonly monthPo?: boolean;
  readonly dayChong?: boolean;
  readonly bianDizhi?: string;
  readonly bianWuxing?: string;
  readonly bianLiuqin?: string;
  readonly bianJin?: string;
  readonly bianKong?: boolean;
}

export interface Hexagram {
  readonly name: string;
  readonly upperSymbol: string;
  readonly lowerSymbol: string;
  readonly gongwei: string;
  readonly wuxing: string;
  readonly type: '本卦' | '变卦';
  readonly extra?: string;
}

export interface DivinationResult {
  readonly time: string;
  readonly ganzhi: string;
  readonly xunkong: string;
  readonly yuejian: string;
  readonly richen: string;
  readonly bengua: Hexagram;
  readonly biangua: Hexagram;
  readonly yaos: readonly YaoDetail[];
  readonly yueGuaShen: string;
  readonly fushen: string;
  readonly fanfuYin: string;
  readonly sanhe: string;
}