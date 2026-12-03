import type { DivinationResult } from '../types';
import type { InterpretStatus } from '../types/agent';

const YAO_LABELS = ['初爻', '二爻', '三爻', '四爻', '五爻', '六爻'] as const;

export function valueLabel(value: number): string {
  if (value === 6) return '老阴·动';
  if (value === 7) return '少阳';
  if (value === 8) return '少阴';
  return '老阳·动';
}

export interface CopyMarkdownOptions {
  /** 调用方已合并锁定问题与当前问题（均已 trim）；为空时纯函数输出「（未填写）」。 */
  readonly question: string;
  readonly coins: readonly number[] | null | undefined;
  readonly interpretMarkdown: string;
  readonly interpretStatus: InterpretStatus;
  /** 示例盘不参与复制；纯函数内兜底返回空串。 */
  readonly useFallback?: boolean;
}

/**
 * 复制入口门禁：排盘成功且非示例盘即可复制，不依赖解卦状态。
 * busy（重新排盘 loading）由 ResultActions 的 disabled 统一处理。
 */
export function canCopyChart(result: DivinationResult | null | undefined, useFallback = false): boolean {
  return !useFallback && Boolean(result);
}

/**
 * 拼接「复制全部」的 Markdown 文本。
 *
 * 复制门禁：
 * - 排盘成功后即可复制：始终包含排盘主体与「# 问题」；
 * - 仅当 `interpretStatus === 'done'` 且解卦稿非空时才追加「# 解卦」，
 *   idle / running / aborted / paused / error 的半成品不得进入复制；
 * - 起卦记录仅在 6 枚 coin 齐全时输出；
 * - 示例盘（useFallback）直接返回空串。
 */
export function buildCopyMarkdown(result: DivinationResult, options: CopyMarkdownOptions): string {
  const { question, coins, interpretMarkdown, interpretStatus, useFallback = false } = options;
  if (useFallback) return '';

  const lines: string[] = [];
  lines.push('# 排盘');
  lines.push('');
  lines.push(`**起卦时间**: ${result.time}`);
  lines.push(`**干支**: ${result.ganzhi}`);
  lines.push(`**旬空**: ${result.xunkong}`);
  lines.push('');
  lines.push(`## 本卦: ${result.bengua.name} (${result.bengua.upperSymbol}${result.bengua.lowerSymbol})`);
  lines.push(`${result.bengua.gongwei} (${result.bengua.wuxing})`);
  lines.push(`## 变卦: ${result.biangua.name} (${result.biangua.upperSymbol}${result.biangua.lowerSymbol})`);
  lines.push(`${result.biangua.gongwei} (${result.biangua.wuxing})`);
  lines.push('');
  if (coins && coins.length === 6) {
    lines.push('## 起卦记录');
    lines.push('');
    lines.push(coins.map((value, index) => `${YAO_LABELS[index]} ${valueLabel(value)}`).join('；'));
    lines.push('');
  }
  lines.push('## 六爻详情');
  lines.push('| 爻位 | 世应 | 动静 | 爻象 | 六神 | 地支 | 五行 | 六亲 | 日建长生 | 变爻 | 空破 | 伏神 |');
  lines.push('|------|------|------|------|------|------|------|------|----------|------|------|------|');
  for (const yao of result.yaos) {
    const dong = yao.isMoving ? '动' : '静';
    const special = [yao.kong ? '旬空' : '', yao.monthPo ? '月破' : '', yao.dayChong ? '日冲' : ''].filter(Boolean).join('、') || '--';
    const bian = yao.bianDizhi ? `${yao.bianLiuqin ?? ''}${yao.bianDizhi}${yao.bianWuxing ?? ''}${yao.bianJin ? `（${yao.bianJin}）` : ''}${yao.bianKong ? '（变爻旬空）' : ''}` : '--';
    lines.push(`| ${yao.position} | ${yao.shiYing} | ${dong} | ${yao.symbol} | ${yao.animal} | ${yao.dizhi} | ${yao.wuxing} | ${yao.liuqin} | ${yao.shiErGong} | ${bian} | ${special} | ${yao.fushen} |`);
  }
  lines.push('');

  if (result.yueGuaShen) {
    lines.push(`**月卦身**: ${result.yueGuaShen}`);
  }
  if (result.fushen) {
    lines.push(`**伏神**: ${result.fushen}`);
  }
  if (result.fanfuYin) {
    lines.push(`**反吟伏吟**: ${result.fanfuYin}`);
  }
  if (result.sanhe) {
    lines.push(`**三合局**: ${result.sanhe}`);
  }

  // 排盘完成即可复制：问题始终跟随排盘，不依赖解卦状态。
  lines.push('');
  lines.push('# 问题');
  lines.push('');
  lines.push(question.trim() || '（未填写）');

  // Only append a completed reading; partial drafts stay out of the copy.
  if (interpretStatus === 'done' && interpretMarkdown.trim()) {
    lines.push('');
    lines.push('# 解卦');
    lines.push('');
    lines.push(interpretMarkdown.trim());
  }

  return lines.join('\n');
}
