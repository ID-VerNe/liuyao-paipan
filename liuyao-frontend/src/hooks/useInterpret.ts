import { useCallback, useRef, useState } from 'react';
import type { DivinationResult } from '../types';
import type { AgentConfig, AgentStep, InterpretStatus, KbSnippet, PlanMeta } from '../types/agent';

interface PlanRequest {
  chart: DivinationResult;
  question: string;
  category: string;
  gender: string;
  config: AgentConfig;
}

export interface UseInterpretReturn {
  readonly meta: PlanMeta | null;
  readonly steps: readonly AgentStep[];
  readonly snippets: readonly KbSnippet[];
  readonly markdown: string;
  readonly status: InterpretStatus;
  readonly mode: 'rules' | 'llm' | null;
  readonly error: string | null;
  readonly start: (req: PlanRequest) => Promise<void>;
  readonly stop: () => void;
  readonly reset: () => void;
}

export function useInterpret(): UseInterpretReturn {
  const [meta, setMeta] = useState<PlanMeta | null>(null);
  const [steps, setSteps] = useState<readonly AgentStep[]>([]);
  const [snippets, setSnippets] = useState<readonly KbSnippet[]>([]);
  const [markdown, setMarkdown] = useState('');
  const [status, setStatus] = useState<InterpretStatus>('idle');
  const [mode, setMode] = useState<'rules' | 'llm' | null>(null);
  const [error, setError] = useState<string | null>(null);
  const abortRef = useRef<AbortController | null>(null);

  const reset = useCallback(() => {
    abortRef.current?.abort();
    abortRef.current = null;
    setMeta(null);
    setSteps([]);
    setSnippets([]);
    setMarkdown('');
    setStatus('idle');
    setMode(null);
    setError(null);
  }, []);

  const stop = useCallback(() => {
    abortRef.current?.abort();
    abortRef.current = null;
    setStatus((s) => (s === 'running' ? 'done' : s));
  }, []);

  const start = useCallback(async (req: PlanRequest) => {
    abortRef.current?.abort();
    const ac = new AbortController();
    abortRef.current = ac;

    setMeta(null);
    setSteps([]);
    setSnippets([]);
    setMarkdown('');
    setError(null);
    setMode(null);
    setStatus('running');

    try {
      const res = await fetch('/agent.php?action=plan', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(req),
        signal: ac.signal,
      });
      if (!res.ok) throw new Error(`解卦请求失败：HTTP ${res.status}`);
      if (!res.body) throw new Error('当前浏览器不支持流式响应');

      const reader = res.body.getReader();
      const decoder = new TextDecoder();
      let buffer = '';

      const handleBlock = (block: string) => {
        let event = 'message';
        let data = '';
        for (const line of block.split('\n')) {
          if (line.startsWith('event:')) event = line.slice(6).trim();
          else if (line.startsWith('data:')) data += line.slice(5).trim();
        }
        if (!data) return;
        let payload: unknown;
        try {
          payload = JSON.parse(data);
        } catch {
          return;
        }

        if (event === 'meta') {
          setMeta(payload as PlanMeta);
        } else if (event === 'step') {
          const step = payload as AgentStep;
          setSteps((prev) => (prev.some((s) => s.title === step.title) ? prev : [...prev, step]));
        } else if (event === 'evidence') {
          const p = payload as { snippets?: KbSnippet[] };
          setSnippets(p.snippets ?? []);
        } else if (event === 'draft') {
          const p = payload as { markdown?: string };
          setMarkdown(p.markdown ?? '');
          setMode('rules');
        } else if (event === 'delta') {
          const p = payload as { text?: string };
          setMode((m) => m ?? 'llm');
          setMarkdown((prev) => prev + (p.text ?? ''));
        } else if (event === 'done') {
          const p = payload as { mode?: 'rules' | 'llm' };
          if (p.mode) setMode(p.mode);
          setStatus((s) => (s === 'error' ? s : 'done'));
        } else if (event === 'error') {
          const p = payload as { message?: string };
          setError(p.message ?? '解卦失败');
          setStatus('error');
        }
      };

      while (true) {
        const { value, done } = await reader.read();
        if (done) break;
        buffer += decoder.decode(value, { stream: true }).replace(/\r\n/g, '\n');
        let idx = buffer.indexOf('\n\n');
        while (idx >= 0) {
          const block = buffer.slice(0, idx);
          buffer = buffer.slice(idx + 2);
          if (block.trim()) handleBlock(block);
          idx = buffer.indexOf('\n\n');
        }
      }
      if (buffer.trim()) handleBlock(buffer);
      setStatus((s) => (s === 'error' ? s : 'done'));
    } catch (err) {
      if (ac.signal.aborted) return;
      setError(err instanceof Error ? err.message : '解卦失败');
      setStatus('error');
    }
  }, []);

  return { meta, steps, snippets, markdown, status, mode, error, start, stop, reset };
}
