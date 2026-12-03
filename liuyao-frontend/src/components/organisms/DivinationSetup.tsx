import { useState } from 'react';
import Icon from '../atoms/Icon';
import { coinValueForBacks } from '../../lib/coin';

type CastMode = 'quick' | 'coins';

interface CoinLine {
  readonly faces: readonly ('字' | '背')[];
  readonly value: number;
}

const LINE_NAMES = ['初爻', '二爻', '三爻', '四爻', '五爻', '六爻'] as const;

function tossLine(): CoinLine {
  const faces = [0, 1, 2].map(() => {
    const buffer = new Uint8Array(1);
    crypto.getRandomValues(buffer);
    return buffer[0] % 2 === 1 ? '背' : '字';
  });
  const backs = faces.filter((f) => f === '背').length;
  const value = coinValueForBacks(backs);
  return { faces, value };
}

function valueLabel(value: number): string {
  if (value === 6) return '老阴 · 动';
  if (value === 7) return '少阳';
  if (value === 8) return '少阴';
  return '老阳 · 动';
}

export interface DivinationSetupProps {
  readonly question: string;
  readonly onQuestionChange: (value: string) => void;
  readonly onCast: (coins?: readonly number[]) => void;
  readonly loading: boolean;
}

export default function DivinationSetup({ question, onQuestionChange, onCast, loading }: DivinationSetupProps) {
  const [mode, setMode] = useState<CastMode>('quick');
  const [coinLines, setCoinLines] = useState<readonly CoinLine[]>([]);

  const questionReady = question.trim().length > 0;
  const nearLimit = question.length >= 180;

  const handleMode = (next: CastMode) => {
    setMode(next);
    setCoinLines([]);
  };

  const handleToss = () => {
    if (loading || coinLines.length >= 6) return;
    const next = [...coinLines, tossLine()];
    setCoinLines(next);
    if (next.length === 6) {
      const values = next.map((line) => line.value);
      window.setTimeout(() => onCast(values), 0);
    }
  };

  return (
    <section className="rounded-2xl border border-border bg-card p-5 shadow-card sm:p-7">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="font-headline text-xl font-bold tracking-wide text-primary">先问事，再起卦</h2>
          <p className="mt-1 text-sm leading-6 text-text-secondary">
            三枚硬币投六次，或快速起卦；卦成后再由 AI 按这张盘解读。
          </p>
        </div>
        <span className="rounded-full border border-border bg-background px-3 py-1 text-[11px] font-label text-text-muted">
          第 1 步 / 共 2 步
        </span>
      </div>

      <div className="mt-5 space-y-2">
        <label htmlFor="divination-question" className="text-sm font-semibold text-text">所问何事</label>
        <textarea
          id="divination-question"
          value={question}
          onChange={(e) => onQuestionChange(e.target.value.slice(0, 200))}
          rows={3}
          placeholder="一句话写清：问什么、大概什么时间段。例如「今晚几点出门跑步比较合适？」"
          className="w-full resize-none rounded-xl border border-border bg-background/60 px-4 py-3 text-base leading-relaxed placeholder:text-text-muted focus:border-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
          maxLength={200}
          aria-describedby="divination-question-help divination-question-count"
        />
        <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 text-xs text-text-muted">
          <span id="divination-question-help">事项越具体，取用神越准；信息不足时 Agent 会暂停追问。</span>
          <span id="divination-question-count" className={`font-label ${nearLimit ? 'text-amber-700' : ''}`}>
            {question.length}/200{nearLimit ? ' · 接近上限' : ''}
          </span>
        </div>
      </div>

      <div className="mt-6 flex flex-wrap gap-2" role="group" aria-label="起卦方式">
        <button
          type="button"
          aria-pressed={mode === 'quick'}
          onClick={() => handleMode('quick')}
          className={`min-h-11 rounded-full border px-4 py-2 text-sm font-semibold transition-colors ${
            mode === 'quick'
              ? 'border-primary bg-primary text-white'
              : 'border-border bg-background text-text-secondary hover:border-primary hover:text-primary'
          }`}
        >
          快速起卦
        </button>
        <button
          type="button"
          aria-pressed={mode === 'coins'}
          onClick={() => handleMode('coins')}
          className={`min-h-11 rounded-full border px-4 py-2 text-sm font-semibold transition-colors ${
            mode === 'coins'
              ? 'border-primary bg-primary text-white'
              : 'border-border bg-background text-text-secondary hover:border-primary hover:text-primary'
          }`}
        >
          六次投币
        </button>
      </div>

      {mode === 'quick' ? (
        <div className="mt-4 rounded-xl border border-border/70 bg-background/50 p-4">
          <p className="text-sm leading-6 text-text-secondary">
            由系统随机生成六爻。起卦完成后，问题与这张盘一起锁定，不会在你查看结果时悄悄换盘。
          </p>
          <button
            type="button"
            onClick={() => onCast()}
            disabled={!questionReady || loading}
            className="mt-4 flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-full bg-primary px-6 py-3 text-sm font-semibold text-white shadow-action transition-colors hover:bg-primary-hover disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
          >
            <Icon name="refresh" size={16} />
            {loading ? '正在起卦…' : '快速起卦'}
          </button>
          {!questionReady && <p className="mt-2 text-xs text-text-muted">先写下所问何事，再起卦。</p>}
        </div>
      ) : (
        <div className="mt-4 rounded-xl border border-border/70 bg-background/50 p-4">
          <p className="text-sm leading-6 text-text-secondary">
            三枚硬币投六次，从初爻到六爻。每次投掷会显示三枚硬币是字还是背，以及对应的爻值。
          </p>
          <div className="mt-3 space-y-2">
            {LINE_NAMES.map((name, index) => {
              const line = coinLines[index];
              return (
                <div key={name} className="flex min-h-11 items-center gap-3 rounded-lg border border-border/60 bg-card px-3 py-2">
                  <span className="w-12 shrink-0 text-xs font-semibold text-text-secondary">{name}</span>
                  <span className="min-w-0 flex-1 text-sm text-text">
                    {line ? `${line.faces.join(' · ')} → ${valueLabel(line.value)}` : '待投掷'}
                  </span>
                  {line && <span className="font-label text-xs text-gold-text">{line.value}</span>}
                </div>
              );
            })}
          </div>
          {coinLines.length < 6 ? (
            <button
              type="button"
              onClick={handleToss}
              disabled={!questionReady || loading}
              className="mt-4 flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-full bg-primary px-6 py-3 text-sm font-semibold text-white shadow-action transition-colors hover:bg-primary-hover disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
            >
              投掷{LINE_NAMES[coinLines.length]}
            </button>
          ) : (
            <p className="mt-4 text-sm font-semibold text-primary">六爻已成，正在排盘…</p>
          )}
          {coinLines.length > 0 && !loading && (
            <button
              type="button"
              onClick={() => setCoinLines([])}
              className="mt-3 min-h-11 rounded-full px-2 text-xs font-semibold text-text-secondary underline-offset-4 hover:underline"
            >
              重新投掷
            </button>
          )}
          {!questionReady && <p className="mt-2 text-xs text-text-muted">先写下所问何事，再起卦。</p>}
        </div>
      )}

      <p className="mt-5 border-t border-border/50 pt-3 text-xs leading-relaxed text-text-muted">
        起卦完成后，本盘与所问何事会一起锁定；复制结果时也会带上起卦记录。
      </p>
    </section>
  );
}
