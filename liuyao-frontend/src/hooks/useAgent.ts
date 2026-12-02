import { useCallback, useRef, useState } from 'react';
import type { AgentCase, AgentTraceItem, AuditResult, EvidenceSnippet, InterpretStatus, PlanMeta } from '../types/agent';
import type { AgentRunRequest } from '../agent/loop';
import { runAgent } from '../agent/loop';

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

  const reset = useCallback(() => {
    abortRef.current?.abort();
    abortRef.current = null;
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
    setStatus((s) => (s === 'running' ? 'aborted' : s));
  }, []);

  const start = useCallback(async (req: AgentRunRequest) => {
    abortRef.current?.abort();
    const ac = new AbortController();
    abortRef.current = ac;

    setMeta(metaFromChart(req.chart));
    setTrace([]);
    setSnippets([]);
    setMarkdown('');
    setStatus('running');
    setAudit(null);
    setPendingQuestion(null);
    setError(null);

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
      );

      if (result.status === 'done') {
        setMarkdown(result.markdown ?? '');
        setStatus('done');
      } else if (result.status === 'paused') {
        setPendingQuestion(result.question ?? null);
        setStatus('paused');
      } else if (result.status === 'aborted') {
        setStatus((s) => (s === 'running' ? 'aborted' : s));
      } else {
        setError(result.error ?? '解卦失败');
        setStatus('error');
      }
    } catch (err) {
      if (ac.signal.aborted) return;
      setError(err instanceof Error ? err.message : '解卦失败');
      setStatus('error');
    }
  }, []);

  return { meta, trace, snippets, markdown, status, audit, pendingQuestion, error, start, stop, reset };
}
