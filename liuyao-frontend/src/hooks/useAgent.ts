import { useCallback, useEffect, useRef, useState } from 'react';
import type { AgentCase, AgentTraceItem, AuditResult, EvidenceSnippet, InterpretStatus, PlanMeta } from '../types/agent';
import type { AgentRunRequest, AgentRunState } from '../agent/loop';
import { addUserAnswer, runAgent } from '../agent/loop';

export interface UseAgentReturn {
  readonly meta: PlanMeta | null;
  readonly trace: readonly AgentTraceItem[];
  readonly snippets: readonly EvidenceSnippet[];
  readonly markdown: string;
  readonly status: InterpretStatus;
  readonly audit: AuditResult | null;
  readonly pendingQuestion: string | null;
  readonly error: string | null;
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
  const [audit, setAudit] = useState<AuditResult | null>(null);
  const [pendingQuestion, setPendingQuestion] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const abortRef = useRef<AbortController | null>(null);
  const resumeRef = useRef<AgentRunState | null>(null);

  useEffect(() => () => {
    abortRef.current?.abort();
    abortRef.current = null;
  }, []);

  const reset = useCallback(() => {
    abortRef.current?.abort();
    abortRef.current = null;
    resumeRef.current = null;
    setMeta(null);
    setTrace([]);
    setSnippets([]);
    setMarkdown('');
    setStatus('idle');
    setAudit(null);
    setPendingQuestion(null);
    setError(null);
  }, []);

  const stop = useCallback(() => {
    abortRef.current?.abort();
    abortRef.current = null;
    resumeRef.current = null;
    setStatus((s) => (s === 'running' ? 'aborted' : s));
  }, []);

  const execute = useCallback(async (req: AgentRunRequest, resume?: AgentRunState) => {
    abortRef.current?.abort();
    const ac = new AbortController();
    abortRef.current = ac;

    if (!resume) {
      setMeta(metaFromChart(req.chart));
      setTrace([]);
      setSnippets([]);
      setMarkdown('');
      setAudit(null);
      setPendingQuestion(null);
      setError(null);
    } else {
      setPendingQuestion(null);
      setError(null);
    }
    setStatus('running');

    const appendTrace = (item: AgentTraceItem) => {
      setTrace((prev) => [...prev, item]);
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
            if (s === 'done') setStatus('done');
          },
        },
        ac.signal,
        resume,
      );

      if (result.status === 'done') {
        resumeRef.current = null;
        setMarkdown(result.markdown ?? '');
        setStatus('done');
      } else if (result.status === 'paused') {
        resumeRef.current = result.state ?? null;
        setPendingQuestion(result.question ?? null);
        setStatus('paused');
      } else if (result.status === 'aborted') {
        resumeRef.current = null;
        setStatus((s) => (s === 'running' ? 'aborted' : s));
      } else {
        resumeRef.current = null;
        setError(result.error ?? '解卦失败');
        setStatus('error');
      }
    } catch (err) {
      if (ac.signal.aborted) return;
      resumeRef.current = null;
      setError(err instanceof Error ? err.message : '解卦失败');
      setStatus('error');
    }
  }, []);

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

  return { meta, trace, snippets, markdown, status, audit, pendingQuestion, error, start, continueRun, stop, reset };
}
