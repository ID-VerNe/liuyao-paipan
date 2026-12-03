import type { DivinationResult } from './index';

export interface AgentConfig {
  base_url: string;
  model: string;
  api_key: string;
  temperature: number;
  reasoning_effort: string;
}

export interface PlanMeta {
  readonly time: string;
  readonly ganzhi: string;
  readonly bengua: string;
  readonly biangua: string;
  readonly yongshen: {
    readonly liuqin: string;
    readonly mode: string;
    readonly level: string;
    readonly score: number;
  };
  readonly terms: readonly string[];
  readonly hasKey: boolean;
}

export interface AgentStep {
  readonly title: string;
  readonly lines: readonly string[];
}

export interface KbSnippet {
  readonly id: number;
  readonly book: string;
  readonly author: string;
  readonly section: string;
  readonly text: string;
  readonly score?: number;
  readonly terms?: readonly string[];
}

export type InterpretStatus = 'idle' | 'running' | 'done' | 'paused' | 'error' | 'aborted';

/** Agent 当前所处进度阶段；空串表示尚未开始或已结束冻结。 */
export type AgentPhase = 'thinking' | 'tool' | 'writing' | 'done' | '';

/* ---------- Pi-style AgentLoop types ---------- */

export interface ToolEnvelope {
  ok: boolean;
  summary?: string;
  data?: Record<string, unknown>;
  refs?: readonly string[];
  next?: readonly string[];
  warnings?: readonly string[];
  error?: string;
  message?: string;
  suggested?: readonly string[];
}

export interface EvidenceSnippet extends KbSnippet {
  readonly citation: string;
  readonly chunk_id: number;
}

export interface AuditIssue {
  readonly code: string;
  readonly message: string;
  readonly severity?: 'error' | 'warning';
}

export interface AuditResult {
  readonly ok: boolean;
  readonly issues: readonly AuditIssue[];
  readonly checks?: readonly { name: string; ok: boolean; detail: string }[];
  readonly chart_hash?: string;
  readonly facts_summary?: Record<string, unknown>;
}

export interface AgentCase {
  chart: DivinationResult;
  chartId: string;
  question: string;
  category: string;
  gender: string;
  facts?: Record<string, unknown>;
  evidence: EvidenceSnippet[];
  searchAttempted?: boolean;
  draft: string;
  audit?: AuditResult;
  final?: string;
}

export type TraceType = 'tool_call' | 'tool_result' | 'assistant' | 'audit' | 'final' | 'error' | 'queue';

export interface AgentTraceItem {
  readonly id: string;
  readonly type: TraceType;
  readonly name?: string;
  readonly label: string;
  readonly args?: unknown;
  readonly result?: unknown;
  readonly ok?: boolean;
  readonly durationMs?: number;
}

