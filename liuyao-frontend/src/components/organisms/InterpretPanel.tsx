import { useCallback, useEffect, useRef, useState } from 'react';
import type { DivinationResult } from '../../types';
import type { AgentTraceItem } from '../../types/agent';
import { useAgent } from '../../hooks/useAgent';
import Markdown from '../atoms/Markdown';

const CATEGORIES = ['财运', '事业', '感情', '婚姻', '疾病', '出行', '行人', '失物', '官讼', '考试', '谋事', '其他'] as const;

function stringify(value: unknown): string {
  try {
    return JSON.stringify(value, null, 2);
  } catch {
    return String(value);
  }
}

function typeLabel(type: AgentTraceItem['type']): string {
  switch (type) {
    case 'tool_call': return 'CALL';
    case 'tool_result': return 'OBS';
    case 'audit': return 'AUDIT';
    case 'final': return 'FINAL';
    case 'error': return 'ERR';
    default: return 'AI';
  }
}

function typeClass(type: AgentTraceItem['type'], ok?: boolean): string {
  if (type === 'error' || ok === false) return 'bg-red-50 text-red-700 border-red-200';
  if (type === 'audit') return 'bg-amber-50 text-amber-800 border-amber-200';
  if (type === 'final') return 'bg-green-50 text-green-700 border-green-200';
  if (type === 'tool_call') return 'bg-primary/5 text-primary border-primary/20';
  return 'bg-background text-text/70 border-border';
}

function TraceRow({ item }: { readonly item: AgentTraceItem }) {
  return (
    <li className="rounded-lg border border-border/70 bg-background/50 px-3 py-2">
      <div className="flex items-center gap-2 flex-wrap">
        <span className={`text-[10px] font-label px-1.5 py-0.5 rounded border ${typeClass(item.type, item.ok)}`}>
          {typeLabel(item.type)}
        </span>
        {item.name && <span className="text-[11px] font-bold text-text/80">{item.name}</span>}
        <span className="text-xs text-text/65 break-all">{item.label}</span>
        {typeof item.durationMs === 'number' && (
          <span className="text-[10px] text-text/40 font-label ml-auto">{item.durationMs}ms</span>
        )}
      </div>
      {item.type === 'tool_call' && item.args !== undefined && (
        <details className="mt-2">
          <summary className="cursor-pointer text-[10px] text-text/45 select-none">参数</summary>
          <pre className="mt-1 text-[10px] leading-relaxed text-text/55 whitespace-pre-wrap break-all">{stringify(item.args)}</pre>
        </details>
      )}
      {"result" in item && item.result !== undefined && (
        <details className="mt-2">
          <summary className="cursor-pointer text-[10px] text-text/45 select-none">观察结果</summary>
          <pre className="mt-1 max-h-48 overflow-auto text-[10px] leading-relaxed text-text/55 whitespace-pre-wrap break-all">{stringify(item.result)}</pre>
        </details>
      )}
    </li>
  );
}

export interface InterpretPanelProps {
  readonly chart: DivinationResult;
  readonly question: string;
  readonly onQuestionChange: (value: string) => void;
  readonly onMarkdownChange?: (markdown: string) => void;
}

export default function InterpretPanel({ chart, question, onQuestionChange, onMarkdownChange }: InterpretPanelProps) {
  const [category, setCategory] = useState<string>('其他');
  const [gender, setGender] = useState('未指定');
  const [copied, setCopied] = useState(false);
  const { meta, trace, snippets, markdown, status, audit, pendingQuestion, error, start, stop } = useAgent();
  const autoRan = useRef(false);

  useEffect(() => {
    onMarkdownChange?.(markdown);
  }, [markdown, onMarkdownChange]);

  useEffect(() => {
    if (autoRan.current) return;
    const params = new URLSearchParams(window.location.search);
    const q = params.get('q')?.trim();
    if (!q) return;
    autoRan.current = true;
    const cat = params.get('category') || '其他';
    onQuestionChange(q);
    setCategory(cat);
    void start({ chart, question: q, category: cat, gender: '未指定' });
  }, [chart, start, onQuestionChange]);

  const running = status === 'running';
  const hasResult = markdown.length > 0;

  const handleStart = useCallback(() => {
    if (running) {
      stop();
      return;
    }
    const q = question.trim();
    if (!q) return;
    void start({ chart, question: q, category, gender });
  }, [running, stop, question, chart, category, gender, start]);

  const handleCopy = useCallback(() => {
    if (!markdown) return;
    void navigator.clipboard.writeText(markdown).then(() => {
      setCopied(true);
      setTimeout(() => setCopied(false), 1800);
    });
  }, [markdown]);

  return (
    <section className="bg-card border border-border rounded-2xl overflow-hidden shadow-sm">
      <div className="px-6 py-5 border-b border-border flex items-center justify-between gap-4 flex-wrap">
        <div>
          <div className="flex items-center gap-2">
            <span className="w-2 h-2 rounded-full bg-gold" />
            <h2 className="text-xl font-black text-primary font-headline tracking-wide">AI 解卦</h2>
            <span className="text-[10px] font-label px-2 py-0.5 rounded-full border border-border text-text/60">
              Pi-style 单 Agent · 工具循环
            </span>
          </div>
          <p className="text-xs text-text/60 mt-1">
            Agent 按需调用排盘、事实层、规则与参考书；每一步的 tool call / observation 都可展开核对。
          </p>
        </div>
        {meta && (
          <div className="flex items-center gap-2 text-xs font-label flex-wrap">
            <span className="px-2 py-1 rounded-full bg-background border border-border">{meta.bengua} → {meta.biangua}</span>
            <span className="px-2 py-1 rounded-full bg-background border border-border">用神 {meta.yongshen.liuqin}</span>
            {meta.yongshen.mode && <span className="px-2 py-1 rounded-full bg-background border border-border">{meta.yongshen.mode}</span>}
            {meta.yongshen.level && <span className="px-2 py-1 rounded-full bg-background border border-border">旺衰 {meta.yongshen.level}</span>}
          </div>
        )}
      </div>

      <div className="px-6 py-5 space-y-5">
        <div className="space-y-2">
          <label className="text-sm font-bold text-text">所问何事</label>
          <textarea
            value={question}
            onChange={(e) => onQuestionChange(e.target.value)}
            rows={3}
            placeholder="一句话写清：问什么、大概什么时间段。例如「今晚几点出门跑步比较合适？」"
            className="w-full rounded-xl border border-border bg-background/60 px-4 py-3 text-sm leading-relaxed focus:outline-none focus:border-primary resize-y"
            maxLength={200}
          />
          <div className="flex justify-between text-[11px] text-text/50">
            <span>事项越具体，取用神越准；信息不足时 Agent 会暂停追问。</span>
            <span className="font-label">{question.length}/200</span>
          </div>
        </div>

        <div className="flex flex-wrap gap-2">
          {CATEGORIES.map((c) => (
            <button
              key={c}
              type="button"
              onClick={() => setCategory(c)}
              className={`px-3 py-1.5 rounded-full text-xs border transition-colors ${
                category === c
                  ? 'bg-primary text-white border-primary'
                  : 'border-border text-text/70 hover:border-primary hover:text-primary'
              }`}
            >
              {c}
            </button>
          ))}
        </div>

        {(category === '感情' || category === '婚姻') && (
          <div className="flex items-center gap-3 text-xs text-text/70">
            <span>求测人</span>
            <select
              value={gender}
              onChange={(e) => setGender(e.target.value)}
              className="px-2 py-1 rounded-lg border border-border bg-background/60"
            >
              <option value="未指定">未指定（以应爻看对方）</option>
              <option value="男">男</option>
              <option value="女">女</option>
            </select>
            <span className="opacity-60">男测妻财、女测官鬼</span>
          </div>
        )}

        <div className="flex items-center gap-4 flex-wrap">
          <button
            type="button"
            onClick={handleStart}
            disabled={!running && !question.trim()}
            className={`px-8 py-3 rounded-full font-bold text-sm transition-all shadow-sm ${
              running
                ? 'bg-secondary text-white hover:opacity-90'
                : 'bg-primary text-white hover:bg-primary-hover disabled:opacity-40 disabled:cursor-not-allowed'
            }`}
          >
            {running ? '停止解卦' : hasResult ? '重新解卦' : '开始解卦'}
          </button>
          {hasResult && (
            <button
              type="button"
              onClick={handleCopy}
              className="px-5 py-3 rounded-full text-sm border border-border text-text/70 hover:border-primary hover:text-primary"
            >
              {copied ? '✓ 已复制' : '复制解卦稿'}
            </button>
          )}
          {status === 'done' && (
            <span className="text-[11px] text-text/50 font-label">Agent 已完成 · {trace.filter((t) => t.type === 'tool_call').length} 次工具调用</span>
          )}
        </div>

        {error && (
          <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            {error}
          </div>
        )}

        {pendingQuestion && (
          <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            Agent 暂停追问：{pendingQuestion}。把补充信息写进上方问题后重新开始。
          </div>
        )}

        {trace.length > 0 && (
          <div className="rounded-xl border border-border/70 bg-background/40 p-4 space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold text-text/70 tracking-wider">AGENT TRACE</span>
              <span className="text-[10px] text-text/40 font-label">{trace.length} 条事件</span>
            </div>
            <ol className="space-y-2">
              {trace.map((item) => <TraceRow key={item.id} item={item} />)}
              {running && (
                <li className="flex gap-3 items-center px-1">
                  <span className="w-4 h-4 border-2 border-primary border-t-transparent rounded-full animate-spin" />
                  <span className="text-xs text-text/60">Agent 正在思考下一步…</span>
                </li>
              )}
            </ol>
          </div>
        )}

        {audit && (
          <div className={`rounded-xl border px-4 py-3 text-xs ${audit.ok ? 'border-green-200 bg-green-50 text-green-800' : 'border-amber-200 bg-amber-50 text-amber-800'}`}>
            <div className="font-bold mb-1">{audit.ok ? '复核通过' : '复核未通过'}</div>
            {audit.checks && (
              <ul className="space-y-0.5">
                {audit.checks.map((c) => (
                  <li key={c.name}>{c.ok ? '✓' : '✗'} {c.name}：{c.detail}</li>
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

        {status === 'running' && !hasResult && (
          <div className="text-center py-6 text-sm text-text/50">
            <span className="inline-block w-4 h-4 border-2 border-primary border-t-transparent rounded-full animate-spin align-middle mr-2" />
            Agent 正在逐步探索…
          </div>
        )}

        {hasResult && (
          <div className="rounded-xl border border-border bg-card px-5 py-5">
            <div className="flex items-center gap-2 mb-3 pb-3 border-b border-border/60">
              <span className="text-xs font-black tracking-[0.2em] text-gold font-label">解卦稿</span>
              <span className="text-[10px] text-text/40">
                {meta ? `${meta.bengua} → ${meta.biangua}` : ''}
              </span>
            </div>
            <Markdown content={markdown} />
            {running && <span className="inline-block w-2 h-4 bg-primary/60 animate-pulse align-middle" />}
          </div>
        )}

        {snippets.length > 0 && (
          <div className="space-y-2">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold text-text/70 tracking-wider">参考书取证</span>
              <span className="text-[10px] text-text/40 font-label">{snippets.length} 段 · 来自本地语料库</span>
            </div>
            {snippets.map((s) => (
              <details key={s.citation + s.chunk_id} className="rounded-lg border border-border/70 bg-background/50 px-3 py-2">
                <summary className="cursor-pointer text-xs text-text/75 select-none">
                  <span className="text-gold font-label mr-2">[{s.citation}]</span>
                  《{s.book}》{s.section ? <span className="text-text/45"> · {s.section}</span> : null}
                </summary>
                <p className="mt-2 text-[11px] leading-relaxed text-text/60">{s.text}</p>
              </details>
            ))}
          </div>
        )}

        {!hasResult && status === 'idle' && (
          <p className="text-[11px] text-text/45 leading-relaxed">
            这是一条真实的 Agent 轨迹：模型先分类，再按需取排盘/用神/事实，查规则和原典，写稿后由确定性 audit 复核，通过才提交。
          </p>
        )}

        <p className="text-[10px] text-text/40 leading-relaxed border-t border-border/50 pt-3">
          提示：六爻属于中华传统文化中的占断体系，本解卦只提供观察角度与决策参考，不构成医疗、法律、投资或人身安全建议；重大决策请以现实条件与专业意见为准。
        </p>
      </div>
    </section>
  );
}
