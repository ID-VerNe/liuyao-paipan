import { useCallback, useEffect, useState } from 'react';
import type { DivinationResult } from '../../types';
import type { AgentTraceItem, InterpretStatus } from '../../types/agent';
import { useAgent } from '../../hooks/useAgent';
import { copyText } from '../../lib/clipboard';
import Markdown from '../atoms/Markdown';
import { extractHeadings } from '../../lib/markdown';
import { gateRequired, hasUnlock } from '../../lib/unlock';
import Icon from '../atoms/Icon';
import UnlockDialog from './UnlockDialog';

const AUDIT_LABELS: Record<string, string> = {
  sections: '结构',
  citations: '引用',
  dates: '日期',
  yongshen: '用神',
  tone: '措辞',
};

const GENDERS = ['未指定', '男', '女'] as const;

const BUSY_COPY_REASON_ID = 'interpret-copy-busy-reason';
const BUSY_START_REASON_ID = 'interpret-start-busy-reason';
const BUSY_COPY_REASON = '正在重新排盘，完成前不能复制当前解卦稿。';
const BUSY_START_REASON = '正在重新排盘，完成前不能开始新的解卦。';

function formatElapsed(totalSeconds: number): string {
  const safe = Math.max(0, Math.floor(totalSeconds));
  const minutes = Math.floor(safe / 60);
  const seconds = safe % 60;
  return minutes > 0 ? `${minutes} 分 ${seconds} 秒` : `${seconds} 秒`;
}

function stringify(value: unknown): string {
  try {
    return JSON.stringify(value, null, 2);
  } catch {
    return String(value);
  }
}

function typeLabel(type: AgentTraceItem['type']): string {
  switch (type) {
    case 'tool_call': return '调用工具';
    case 'tool_result': return '观察结果';
    case 'audit': return '复核';
    case 'final': return '完成';
    case 'error': return '错误';
    case 'queue': return '排队';
    default: return '推理';
  }
}

function typeClass(type: AgentTraceItem['type'], ok?: boolean): string {
  if (type === 'error' || ok === false) return 'bg-red-50 text-red-700 border-red-200';
  if (type === 'audit') return 'bg-amber-50 text-amber-800 border-amber-200';
  if (type === 'final') return 'bg-primary/5 text-primary border-primary/20';
  if (type === 'tool_call') return 'bg-primary/5 text-primary border-primary/20';
  if (type === 'queue') return 'bg-background text-text-muted border-border';
  return 'bg-background text-text-secondary border-border';
}

function TraceRow({ item }: { readonly item: AgentTraceItem }) {
  return (
    <li className="rounded-card border border-border/70 bg-background/50 px-3 py-2">
      <div className="flex flex-wrap items-center gap-2">
        <span className={`rounded border px-1.5 py-0.5 text-[11px] font-label ${typeClass(item.type, item.ok)}`}>
          {typeLabel(item.type)}
        </span>
        {item.name && <span className="text-xs font-semibold text-text-secondary">{item.name}</span>}
        <span className="text-xs break-all text-text-secondary">{item.label}</span>
        {typeof item.durationMs === 'number' && (
          <span className="ml-auto text-[11px] text-text-muted font-label">{item.durationMs}ms</span>
        )}
      </div>
      {item.type === 'tool_call' && item.args !== undefined && (
        <details className="mt-1">
          <summary className="flex min-h-11 cursor-pointer select-none items-center text-xs text-text-muted">参数</summary>
          <pre className="mt-1 whitespace-pre-wrap break-all text-[11px] leading-relaxed text-text-secondary">{stringify(item.args)}</pre>
        </details>
      )}
      {"result" in item && item.result !== undefined && (
        <details className="mt-1">
          <summary className="flex min-h-11 cursor-pointer select-none items-center text-xs text-text-muted">观察结果</summary>
          <pre className="mt-1 max-h-48 overflow-auto whitespace-pre-wrap break-all text-[11px] leading-relaxed text-text-secondary">{stringify(item.result)}</pre>
        </details>
      )}
    </li>
  );
}

export interface InterpretPanelProps {
  readonly chart: DivinationResult;
  readonly question: string;
  readonly onEditQuestion?: () => void;
  readonly onMarkdownChange?: (markdown: string) => void;
  readonly onStatusChange?: (status: InterpretStatus) => void;
  readonly busy?: boolean;
}

export default function InterpretPanel({
  chart,
  question,
  onEditQuestion,
  onMarkdownChange,
  onStatusChange,
  busy = false,
}: InterpretPanelProps) {
  const [gender, setGender] = useState('未指定');
  const [copied, setCopied] = useState(false);
  const [copyError, setCopyError] = useState(false);
  const [showTrace, setShowTrace] = useState(false);
  const [unlockOpen, setUnlockOpen] = useState(false);
  const [answer, setAnswer] = useState('');
  const { meta, trace, snippets, markdown, status, phase, elapsedSeconds, audit, pendingQuestion, error, unlockRequired, dismissUnlockRequired, start, continueRun, stop } = useAgent();

  // 票据被吊销 / 过期时会走到这里：服务端明确说 LOCKED，就重新要口令，别把它当普通失败
  useEffect(() => {
    if (unlockRequired) setUnlockOpen(true);
  }, [unlockRequired]);

  useEffect(() => {
    setAnswer('');
  }, [pendingQuestion]);

  useEffect(() => {
    onMarkdownChange?.(markdown);
  }, [markdown, onMarkdownChange]);

  useEffect(() => {
    onStatusChange?.(status);
  }, [status, onStatusChange]);

  const running = status === 'running';
  const startBusyDisabled = busy && !running;
  const hasResult = markdown.length > 0;
  const toolCalls = trace.filter((t) => t.type === 'tool_call').length;
  const phaseLabel = phase === 'tool'
    ? '正在调用工具'
    : phase === 'writing'
      ? '正在写稿'
      : '正在思考';
  const progressText = toolCalls > 0
    ? `${phaseLabel} · 已调用 ${toolCalls} 次工具`
    : '正在准备工具…';
  const headings = hasResult ? extractHeadings(markdown).filter((heading) => heading.level === 2) : [];

  const beginRun = useCallback(() => {
    const q = question.trim();
    if (!q) return;
    void start({ chart, question: q, category: 'auto', gender });
  }, [question, chart, gender, start]);

  const handleStart = useCallback(() => {
    setShowTrace(false);
    if (busy && !running) return;
    if (status === 'paused') return;
    if (running) {
      stop();
      return;
    }
    const q = question.trim();
    if (!q) return;
    void (async () => {
      // 先问服务端要不要口令，再决定弹框还是直接开跑：
      // 没配口令的部署不该被这个门拦住
      if (!hasUnlock() && await gateRequired()) {
        setUnlockOpen(true);
        return;
      }
      beginRun();
    })();
  }, [busy, status, running, stop, question, beginRun]);

  const handleCopy = useCallback(() => {
    if (!markdown || busy) return;
    void copyText(markdown).then(() => {
      setCopyError(false);
      setCopied(true);
      setTimeout(() => setCopied(false), 1800);
    }).catch(() => {
      setCopyError(true);
      setTimeout(() => setCopyError(false), 1800);
    });
  }, [markdown, busy]);

  const handleContinue = useCallback(() => {
    const text = answer.trim();
    if (!text) return;
    void continueRun(text);
  }, [answer, continueRun]);

  const startLabel = running
    ? '停止解卦'
    : status === 'paused'
      ? '请先补充信息'
      : hasResult
        ? '重新解卦'
        : '开始解卦';

  return (
    <>
      {/* live region 必须在 aria-busy 容器外，否则 busy 期间播报会被推迟到结束。 */}
      <p className="sr-only" role="status" aria-live="polite" aria-atomic="true">
        {error
          ? ''
          : running
            ? 'Agent 正在解卦。'
            : status === 'paused'
              ? 'Agent 需要补充信息，已暂停。'
              : status === 'done'
                ? '解卦完成。'
                : status === 'aborted'
                  ? '解卦已停止。'
                  : ''}
      </p>
    <section aria-busy={running} className="overflow-hidden rounded-2xl border border-border bg-card shadow-card">
      <div className="flex flex-wrap items-start justify-between gap-4 border-b border-border px-6 py-5">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <span className="h-2 w-2 rounded-full bg-gold" />
            <h2 className="font-headline text-lg font-bold tracking-wide text-primary sm:text-xl">AI 解卦</h2>
            <span className="rounded-full border border-border bg-background px-2 py-0.5 text-[11px] font-label text-text-secondary">
              过程可核对
            </span>
          </div>
          <p className="mt-1 max-w-2xl text-xs leading-6 text-text-secondary">
            Agent 会按需查看排盘、取用神、查规则与参考书；推理过程可以展开核对。
          </p>
          <p className="mt-1 text-[11px] text-text-muted">
            当前盘：{chart.bengua.name} → {chart.biangua.name} · {chart.time}
          </p>
        </div>
        {meta && (
          <div className="flex flex-wrap items-center gap-2 text-xs font-label text-text-secondary">
            <span className="rounded-full border border-border bg-background px-2 py-1">{meta.bengua} → {meta.biangua}</span>
            {meta.yongshen.liuqin !== '待取' && (
              <span className="rounded-full border border-border bg-background px-2 py-1">用神 {meta.yongshen.liuqin}</span>
            )}
            {meta.yongshen.mode && <span className="rounded-full border border-border bg-background px-2 py-1">{meta.yongshen.mode}</span>}
            {meta.yongshen.level && <span className="rounded-full border border-border bg-background px-2 py-1">旺衰 {meta.yongshen.level}</span>}
          </div>
        )}
      </div>

      <div className="space-y-5 px-6 py-5">
        <p className="text-xs text-text-muted">事项类别由 Agent 根据问题判断，无需手动选择；判断结果会显示在推理过程里。</p>

        <div className="flex flex-wrap items-center gap-x-3 gap-y-2 text-sm text-text-secondary">
          <span className="whitespace-nowrap">求测人（可选）</span>
          <select
            value={gender}
            onChange={(e) => setGender(e.target.value)}
            className="h-11 rounded-lg border border-border bg-background/60 px-3 text-sm text-text focus:border-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
            aria-label="求测人性别"
          >
            {GENDERS.map((g) => (
              <option key={g} value={g}>
                {g}
              </option>
            ))}
          </select>
          <span className="basis-full text-xs text-text-muted sm:basis-auto">感情/婚姻类可填；不确定就留空</span>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          <p id={BUSY_START_REASON_ID} className="sr-only">{BUSY_START_REASON}</p>
          <p id={BUSY_COPY_REASON_ID} className="sr-only">{BUSY_COPY_REASON}</p>
          <button
            type="button"
            onClick={handleStart}
            disabled={status === 'paused' || (!running && !question.trim()) || startBusyDisabled}
            title={startBusyDisabled ? BUSY_START_REASON : undefined}
            aria-describedby={startBusyDisabled ? BUSY_START_REASON_ID : undefined}
            className={`min-h-11 rounded-full px-6 py-2.5 text-sm font-semibold transition-colors active:scale-[0.98] motion-reduce:transform-none ${
              running
                ? 'bg-secondary text-white hover:opacity-90'
                : 'border border-primary/20 bg-primary text-white hover:bg-primary-hover disabled:border disabled:border-primary/20 disabled:bg-primary/10 disabled:text-primary/80 disabled:cursor-not-allowed'
            }`}
          >
            {startLabel}
          </button>
          {hasResult && status === 'done' && (
            <button
              type="button"
              onClick={handleCopy}
              disabled={busy}
              title={busy ? BUSY_COPY_REASON : undefined}
              aria-describedby={busy ? BUSY_COPY_REASON_ID : undefined}
              className={`flex min-h-11 items-center gap-2 rounded-full border px-4 py-2.5 text-sm transition-colors disabled:cursor-not-allowed disabled:opacity-60 ${
                copyError
                  ? 'border-red-200 bg-red-50 text-red-700'
                  : 'border-border text-text-secondary hover:border-primary hover:text-primary'
              }`}
            >
              <Icon name={copied ? 'check' : 'copy'} size={16} />
              {copyError ? '复制失败' : copied ? '已复制' : '复制解卦稿'}
            </button>
          )}
          {status === 'done' && hasResult && (
            <span className="text-xs text-text-muted font-label">耗时 {formatElapsed(elapsedSeconds)} · {toolCalls} 次工具调用</span>
          )}
        </div>

        {status === 'aborted' && (
          <p role="status" className="rounded-card border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            已停止 · 未完成{hasResult ? '；当前内容是一份未完成稿。' : '。'}
          </p>
        )}

        {error && (
          <div role="alert" className="rounded-card border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            {error}
          </div>
        )}

        {pendingQuestion && (
          <div role="status" className="rounded-card border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            <p>Agent 暂停追问：{pendingQuestion}</p>
            <div className="mt-3 space-y-2">
              <label htmlFor="agent-answer" className="text-xs font-semibold text-amber-900">
                补充一句具体问题，继续沿用这张盘
              </label>
              <textarea
                id="agent-answer"
                value={answer}
                onChange={(e) => setAnswer(e.target.value.slice(0, 200))}
                rows={2}
                maxLength={200}
                placeholder="例如：想问这次换工作能否在年底前定下来？"
                className="w-full resize-none rounded-lg border border-amber-300 bg-white px-3 py-2 text-base leading-relaxed text-text placeholder:text-text-muted focus:border-amber-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-400/40"
              />
              <div className="flex flex-wrap items-center gap-2">
                <button
                  type="button"
                  onClick={handleContinue}
                  disabled={!answer.trim() || busy}
                  className="min-h-11 rounded-full bg-amber-800 px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-amber-900 disabled:cursor-not-allowed disabled:opacity-60"
                >
                  继续解卦
                </button>
                <span className="text-[11px] text-amber-800/80">不想细说，也可直接选一个类别</span>
              </div>
            </div>
            <div className="mt-2 flex flex-wrap gap-2">
              <button
                type="button"
                onClick={() => { void continueRun('用户明确选择按感情（婚姻/感情）事项继续解读，请继续。', '感情'); }}
                disabled={busy}
                className="min-h-11 rounded-full border border-amber-300 bg-white px-4 py-2 text-sm font-semibold text-amber-900 transition-colors hover:bg-amber-100 disabled:cursor-not-allowed disabled:opacity-60"
              >
                按感情继续
              </button>
              <button
                type="button"
                onClick={() => { void continueRun('用户明确选择按事业事项继续解读，请继续。', '事业'); }}
                disabled={busy}
                className="min-h-11 rounded-full border border-amber-300 bg-white px-4 py-2 text-sm font-semibold text-amber-900 transition-colors hover:bg-amber-100 disabled:cursor-not-allowed disabled:opacity-60"
              >
                按事业继续
              </button>
              {onEditQuestion && (
                <button
                  type="button"
                  onClick={onEditQuestion}
                  className="min-h-11 rounded-full px-3 py-2 text-sm font-semibold text-amber-900 underline-offset-4 hover:underline"
                >
                  修改问题
                </button>
              )}
            </div>
          </div>
        )}

        {trace.length > 0 && (
          <div className="rounded-card border border-border/70 bg-background/40 p-4">
            <button
              type="button"
              onClick={() => setShowTrace((v) => !v)}
              aria-expanded={showTrace}
              className="flex min-h-11 w-full items-center justify-between gap-3 text-left"
            >
              <span className="text-xs font-semibold text-text-secondary">推理过程 · {toolCalls} 次工具调用</span>
              <span className="flex items-center gap-1 text-xs text-text-muted">
                {showTrace ? '收起' : '展开'}
                <Icon name={showTrace ? 'chevron-up' : 'chevron-down'} size={16} />
              </span>
            </button>
            {showTrace && (
              <ol className="mt-3 space-y-2">
                {trace.map((item) => <TraceRow key={item.id} item={item} />)}
                {running && (
                  <li className="flex items-center gap-3 px-1 py-2">
                    <span className="h-4 w-4 animate-spin rounded-full border-2 border-primary border-t-transparent motion-reduce:animate-none" />
                    <span className="text-xs text-text-secondary">Agent 正在思考下一步…</span>
                  </li>
                )}
              </ol>
            )}
            {running && !showTrace && (
              <p className="mt-2 text-xs text-text-muted">Agent 正在推理下一步…</p>
            )}
          </div>
        )}

        {audit && (
          <div className={`rounded-card border px-4 py-3 text-xs ${
            audit.ok
              ? 'border-primary/20 bg-primary/5 text-primary'
              : 'border-amber-200 bg-amber-50 text-amber-800'
          }`}>
            <div className="mb-1 font-semibold">{audit.ok ? '复核通过' : '复核未通过'}</div>
            {audit.checks && (
              <ul className="space-y-0.5">
                {audit.checks.map((c) => (
                  <li key={c.name}>{c.ok ? '✓' : '✗'} {AUDIT_LABELS[c.name] ?? '校验'}：{c.detail}</li>
                ))}
              </ul>
            )}
            {audit.issues?.length ? (
              <ul className="mt-2 space-y-0.5">
                {audit.issues.map((issue) => <li key={issue.code + issue.message}>· {issue.message}</li>)}
              </ul>
            ) : null}
          </div>
        )}

        {running && !hasResult && (
          <div className="py-4 text-center text-sm text-text-muted">
            <span className="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-primary border-t-transparent align-middle motion-reduce:animate-none" aria-hidden="true" />
            {progressText}
            <span aria-hidden="true"> · 已 {elapsedSeconds} 秒</span>
          </div>
        )}

        {hasResult && (
          <div className="rounded-card border border-border bg-card px-5 py-5">
            <div className="mb-3 flex flex-wrap items-center gap-2 border-b border-border/60 pb-3">
              <span className="font-label text-xs font-bold tracking-[0.2em] text-gold-text">解卦稿</span>
              <span className="text-[11px] text-text-muted">
                {meta ? `${meta.bengua} → ${meta.biangua}` : `${chart.bengua.name} → ${chart.biangua.name}`}
              </span>
            </div>
            {headings.length > 0 && (
              <nav aria-label="解卦稿章节" className="mb-4 flex flex-wrap gap-2">
                {headings.map((heading) => (
                  <a
                    key={heading.id}
                    href={`#${heading.id}`}
                    className="inline-flex min-h-11 items-center rounded-full border border-border bg-background/70 px-3 text-xs font-semibold text-text-secondary transition-colors hover:border-primary hover:text-primary"
                  >
                    {heading.text}
                  </a>
                ))}
              </nav>
            )}
            {running && (
              <p className="mb-2 text-center text-xs text-text-muted">
                {progressText}
                <span aria-hidden="true"> · 已 {elapsedSeconds} 秒</span>
              </p>
            )}
            <div className="mx-auto max-w-[42em]">
              <Markdown content={markdown} />
              {running && <span className="inline-block h-4 w-2 animate-pulse bg-primary/60 align-middle motion-reduce:animate-none" />}
            </div>
          </div>
        )}

        {snippets.length > 0 && (
          <div className="space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <span className="text-xs font-semibold text-text-secondary">参考书取证</span>
              <span className="text-[11px] text-text-muted font-label">{snippets.length} 段 · 本地语料库</span>
            </div>
            {snippets.map((s) => (
              <details key={s.citation + s.chunk_id} className="rounded-card border border-border/70 bg-background/50 px-3 py-2">
                <summary className="flex min-h-11 cursor-pointer select-none items-center text-xs text-text-secondary">
                  <span className="mr-2 font-label text-gold-text">[{s.citation}]</span>
                  《{s.book}》{s.section ? <span className="text-text-muted"> · {s.section}</span> : null}
                </summary>
                <p className="mt-2 text-xs leading-relaxed text-text-secondary">{s.text}</p>
              </details>
            ))}
          </div>
        )}

        {!hasResult && status === 'idle' && (
          <p className="text-xs leading-relaxed text-text-muted">
            这是一条真实的 Agent 轨迹：模型先分类，再按需取排盘/用神/事实，查规则和原典，写稿后由确定性复核，通过才提交。
          </p>
        )}

        <p className="border-t border-border/50 pt-3 text-xs leading-relaxed text-text-muted">
          提示：六爻属于中华传统文化中的占断体系，本解卦只提供观察角度与决策参考，不构成医疗、法律、投资或人身安全建议；重大决策请以现实条件与专业意见为准。
        </p>
      </div>
    </section>
    <UnlockDialog
      open={unlockOpen}
      onClose={() => {
        setUnlockOpen(false);
        dismissUnlockRequired();
      }}
      onUnlocked={() => {
        setUnlockOpen(false);
        beginRun();
      }}
    />
    </>
  );
}
