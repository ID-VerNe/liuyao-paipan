import { useCallback, useEffect, useRef, useState } from 'react';
import type { AgentCase, AgentPhase, AgentTraceItem, AuditResult, EvidenceSnippet, InterpretStatus, PlanMeta } from '../types/agent';
import type { AgentRunRequest, AgentRunState } from '../agent/loop';
import { addUserAnswer, runAgent } from '../agent/loop';
import { UnlockRequiredError } from '../lib/unlock';

export interface UseAgentReturn {
  readonly meta: PlanMeta | null;
  readonly trace: readonly AgentTraceItem[];
  readonly snippets: readonly EvidenceSnippet[];
  readonly markdown: string;
  readonly status: InterpretStatus;
  readonly phase: AgentPhase;
  readonly elapsedSeconds: number;
  readonly audit: AuditResult | null;
  readonly pendingQuestion: string | null;
  readonly error: string | null;
  /** 解卦被访问口令挡住：上层据此弹口令框，而不是把文案当普通错误展示 */
  readonly unlockRequired: boolean;
  /** 用户关掉口令框时调用，否则下一次请求不会再触发 false→true 的跃迁 */
  readonly dismissUnlockRequired: () => void;
  readonly start: (req: AgentRunRequest) => Promise<void>;
  readonly continueRun: (answer: string, category?: string) => Promise<void>;
  readonly stop: () => void;
  readonly reset: () => void;
}

function metaFromChart(chart: AgentRunRequest['chart']): PlanMeta {
  return {
    time: chart.time,
    ganzhi: chart.ganzhi,
    bengua: chart.bengua.name,
    biangua: chart.biangua.name,
    yongshen: { liuqin: '待取', mode: '', level: '', score: 0 },
    terms: [],
    hasKey: true,
  };
}

export function useAgent(): UseAgentReturn {
  const [meta, setMeta] = useState<PlanMeta | null>(null);
  const [trace, setTrace] = useState<readonly AgentTraceItem[]>([]);
  const [snippets, setSnippets] = useState<readonly EvidenceSnippet[]>([]);
  const [markdown, setMarkdown] = useState('');
  const [status, setStatus] = useState<InterpretStatus>('idle');
  const [phase, setPhase] = useState<AgentPhase>('');
  const [elapsedSeconds, setElapsedSeconds] = useState(0);
  const [audit, setAudit] = useState<AuditResult | null>(null);
  const [pendingQuestion, setPendingQuestion] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [unlockRequired, setUnlockRequired] = useState(false);
  const abortRef = useRef<AbortController | null>(null);
  const resumeRef = useRef<AgentRunState | null>(null);
  const elapsedTimerRef = useRef<number | null>(null);

  const stopElapsed = useCallback(() => {
    if (elapsedTimerRef.current !== null) {
      window.clearInterval(elapsedTimerRef.current);
      elapsedTimerRef.current = null;
    }
  }, []);

  useEffect(() => () => {
    abortRef.current?.abort();
    abortRef.current = null;
    stopElapsed();
  }, [stopElapsed]);

  const reset = useCallback(() => {
    abortRef.current?.abort();
    abortRef.current = null;
    resumeRef.current = null;
    stopElapsed();
    setMeta(null);
    setTrace([]);
    setSnippets([]);
    setMarkdown('');
    setStatus('idle');
    setPhase('');
    setElapsedSeconds(0);
    setAudit(null);
    setPendingQuestion(null);
    setError(null);
    setUnlockRequired(false);
  }, [stopElapsed]);

  const dismissUnlockRequired = useCallback(() => {
    setUnlockRequired(false);
  }, []);

  const stop = useCallback(() => {
    abortRef.current?.abort();
    abortRef.current = null;
    resumeRef.current = null;
    stopElapsed();
    setPhase('');
    setStatus((s) => (s === 'running' ? 'aborted' : s));
  }, [stopElapsed]);

  const execute = useCallback(async (req: AgentRunRequest, resume?: AgentRunState) => {
    abortRef.current?.abort();
    const ac = new AbortController();
    abortRef.current = ac;

    stopElapsed();
    if (!resume) {
      setMeta(metaFromChart(req.chart));
      setTrace([]);
      setSnippets([]);
      setMarkdown('');
      setAudit(null);
      setPendingQuestion(null);
      setError(null);
      setUnlockRequired(false);
      setPhase('thinking');
      setElapsedSeconds(0);
    } else {
      setPendingQuestion(null);
      setError(null);
    }
    elapsedTimerRef.current = window.setInterval(() => setElapsedSeconds((v) => v + 1), 1000);
    setStatus('running');

    const appendTrace = (item: AgentTraceItem) => {
      setTrace((prev) => [...prev, item]);
    };

    // 全站并发满时 runAgent 会进来轮询；每 15 秒最多记一条，避免把推理过程刷满。
    let lastQueueTrace = 0;
    const appendQueueTrace = (waitedMs: number) => {
      const now = Date.now();
      if (now - lastQueueTrace < 15_000) return;
      lastQueueTrace = now;
      appendTrace({
        id: `queue-${now.toString(36)}`,
        type: 'queue',
        // 文案自带秒数，就不再给 durationMs——它会被渲染成 "150000ms"，
        // 而这里的值其实是"累计已等"，不是单次耗时。
        label: `并发已满，正在排队（已等 ${Math.round(waitedMs / 1000)} 秒）`,
      });
    };

    const applyCase = (agentCase: AgentCase) => {
      setSnippets([...agentCase.evidence]);
      if (agentCase.audit) setAudit(agentCase.audit);
      const draft = agentCase.final ?? agentCase.draft;
      if (draft) setMarkdown(draft);
      if (agentCase.facts) {
        const y = agentCase.facts.yongshen as Record<string, unknown> | undefined;
        const w = agentCase.facts.wangshuai as Record<string, unknown> | undefined;
        if (y) {
          setMeta((m) => m ? {
            ...m,
            yongshen: {
              liuqin: String(y.liuqin ?? m.yongshen.liuqin),
              mode: String(y.mode ?? m.yongshen.mode),
              level: String(w?.level ?? m.yongshen.level),
              score: Number(w?.score ?? m.yongshen.score),
            },
          } : m);
        }
      }
    };

    try {
      const result = await runAgent(
        req,
        {
          onTrace: appendTrace,
          onCase: applyCase,
          onMeta: (m) => setMeta((prev) => prev ? { ...prev, bengua: m.bengua, biangua: m.biangua } : prev),
          onStatus: (s) => {
            setPhase(s);
            if (s === 'done') setStatus('done');
          },
          onQueue: appendQueueTrace,
        },
        ac.signal,
        resume,
      );

      if (result.status === 'done') {
        resumeRef.current = null;
        stopElapsed();
        setMarkdown(result.markdown ?? '');
        setPhase('done');
        setStatus('done');
      } else if (result.status === 'paused') {
        resumeRef.current = result.state ?? null;
        stopElapsed();
        setPhase('');
        setPendingQuestion(result.question ?? null);
        setStatus('paused');
      } else if (result.status === 'aborted') {
        resumeRef.current = null;
        stopElapsed();
        setPhase('');
        setStatus((s) => (s === 'running' ? 'aborted' : s));
      } else {
        resumeRef.current = null;
        stopElapsed();
        setPhase('');
        setError(result.error ?? '解卦失败');
        setStatus('error');
      }
    } catch (err) {
      if (ac.signal.aborted) return;
      resumeRef.current = null;
      stopElapsed();
      setPhase('');
      // 没解锁不是"失败"：状态回到 idle，交给上层弹口令框，输入后可以原样重开
      if (err instanceof UnlockRequiredError) {
        setUnlockRequired(true);
        setError(null);
        setStatus('idle');
        return;
      }
      setError(err instanceof Error ? err.message : '解卦失败');
      setStatus('error');
    }
  }, [stopElapsed]);

  const start = useCallback(async (req: AgentRunRequest) => {
    resumeRef.current = null;
    await execute(req);
  }, [execute]);

  const continueRun = useCallback(async (answer: string, category?: string) => {
    const state = resumeRef.current;
    if (!state) return;
    resumeRef.current = null;
    addUserAnswer(state, answer, category, !category);
    await execute(state.req, state);
  }, [execute]);

  return { meta, trace, snippets, markdown, status, phase, elapsedSeconds, audit, pendingQuestion, error, unlockRequired, dismissUnlockRequired, start, continueRun, stop, reset };
}
