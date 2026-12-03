import { describe, it, expect } from 'vitest';
import { mockResult } from '../data/mockData';
import { buildCopyMarkdown, canCopyChart, valueLabel } from './copy';
import type { InterpretStatus } from '../types/agent';

const COINS = [9, 7, 8, 6, 7, 8] as const;

function build(options: Partial<Parameters<typeof buildCopyMarkdown>[1]> = {}) {
  return buildCopyMarkdown(mockResult, {
    question: '这次合作能否成？',
    coins: COINS,
    interpretMarkdown: '',
    interpretStatus: 'idle',
    ...options,
  });
}

describe('valueLabel', () => {
  it('按硬币数值映射爻象标签', () => {
    expect(valueLabel(6)).toBe('老阴·动');
    expect(valueLabel(7)).toBe('少阳');
    expect(valueLabel(8)).toBe('少阴');
    expect(valueLabel(9)).toBe('老阳·动');
  });
});

describe('canCopyChart 复制入口门禁', () => {
  it('排盘成功且非示例盘：无需解卦即可复制', () => {
    expect(canCopyChart(mockResult, false)).toBe(true);
  });

  it('无排盘结果：不可复制', () => {
    expect(canCopyChart(undefined, false)).toBe(false);
    expect(canCopyChart(null, false)).toBe(false);
  });

  it('示例盘：不可复制', () => {
    expect(canCopyChart(mockResult, true)).toBe(false);
  });
});

describe('buildCopyMarkdown 复制门禁', () => {
  it('排盘后（idle）：复制文本含排盘与问题，不含解卦', () => {
    const markdown = build();
    expect(markdown).toContain('# 排盘');
    expect(markdown).toContain('# 问题');
    expect(markdown).toContain('这次合作能否成？');
    expect(markdown).toContain('## 本卦: 地水师');
    expect(markdown).not.toContain('# 解卦');
  });

  it('done + 非空稿：追加 # 解卦 及正文，问题保留', () => {
    const markdown = build({
      interpretStatus: 'done',
      interpretMarkdown: '卦主忧心此事，官鬼持世，宜守待时。',
    });
    expect(markdown).toContain('# 问题');
    expect(markdown).toContain('# 解卦');
    expect(markdown).toContain('这次合作能否成？');
    expect(markdown).toContain('官鬼持世，宜守待时。');
  });

  it('done + 空白稿：不追加解卦段，仍保留问题', () => {
    const markdown = build({ interpretStatus: 'done', interpretMarkdown: '   ' });
    expect(markdown).not.toContain('# 解卦');
    expect(markdown).toContain('# 问题');
    expect(markdown).toContain('这次合作能否成？');
  });

  it('aborted + 半成品：不进入复制', () => {
    const markdown = build({ interpretStatus: 'aborted', interpretMarkdown: '半截稿子，未完成。' });
    expect(markdown).not.toContain('# 解卦');
    expect(markdown).not.toContain('半截稿子');
  });

  it.each(['idle', 'running', 'paused', 'error'] as InterpretStatus[])(
    '%s 状态：半成品不进入复制',
    (status) => {
      const markdown = build({ interpretStatus: status, interpretMarkdown: '进行中的草稿。' });
      expect(markdown).not.toContain('# 解卦');
      expect(markdown).not.toContain('进行中的草稿');
    },
  );

  it('6 枚 coins：输出「起卦记录」与爻位标签', () => {
    const markdown = build();
    expect(markdown).toContain('## 起卦记录');
    expect(markdown).toContain('初爻 老阳·动');
    expect(markdown).toContain('六爻 少阴');
  });

  it('coins 不足 6 枚：不输出起卦记录', () => {
    const markdown = build({ coins: [9, 7, 8] });
    expect(markdown).not.toContain('## 起卦记录');
  });

  it('问题为空：占位为「（未填写）」', () => {
    const markdown = build({ question: '   ' });
    expect(markdown).toContain('（未填写）');
  });

  it('示例盘（useFallback）：返回空串', () => {
    expect(build({ useFallback: true, interpretStatus: 'done', interpretMarkdown: '示例稿。' })).toBe('');
  });

  it('变爻旬空归入变爻列，不混入空破列', () => {
    const result = {
      ...mockResult,
      yaos: mockResult.yaos.map((yao, index) =>
        index === 0 ? { ...yao, bianDizhi: '辰', bianWuxing: '土', bianLiuqin: '兄弟', bianKong: true } : yao,
      ),
    };
    const markdown = buildCopyMarkdown(result, {
      question: '变爻旬空归列',
      coins: COINS,
      interpretMarkdown: '',
      interpretStatus: 'idle',
    });
    const row = markdown.split('\n').find((line) => line.includes('兄弟辰土'));
    expect(row).toContain('兄弟辰土（变爻旬空）');
    const cells = row!.split('|');
    expect(cells[10]).toContain('变爻旬空');
    expect(cells[11]).not.toContain('变爻旬空');
  });

  it('盘面表头包含日建长生、变爻、空破', () => {
    const markdown = build();
    expect(markdown).toContain('| 日建长生 | 变爻 | 空破 | 伏神 |');
  });

  it('排盘主体始终包含本卦/变卦信息', () => {
    const markdown = build();
    expect(markdown).toContain('## 本卦: 地水师');
    expect(markdown).toContain('## 变卦: 雷水解');
  });
});
