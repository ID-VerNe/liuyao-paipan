import type { DivinationResult } from '../types';
import type {
  AgentCase,
  AgentTraceItem,
  ToolEnvelope,
} from '../types/agent';
import { AGENT_TOOLS, executeTool } from './tools';
import { parseJsonLoose } from '../lib/parseJson';
import { authFetch } from '../lib/session';
import { UNLOCK_HEADER, UnlockRequiredError, clearUnlock, readUnlock } from '../lib/unlock';
import { LLM_REQUEST_TIMEOUT_MS, isTimeoutError, withTimeout } from './timeout';

interface ChatToolCall {
  id: string;
  type: 'function';
  function: { name: string; arguments: string };
}

export interface ChatMessage {
  role: 'system' | 'user' | 'assistant' | 'tool';
  content: string | null;
  tool_calls?: ChatToolCall[];
  tool_call_id?: string;
  name?: string;
}

export interface AgentRunState {
  readonly req: AgentRunRequest;
  readonly messages: ChatMessage[];
  readonly agentCase: AgentCase;
  readonly toolCalls: number;
}

/** 把用户对暂停追问的答复写回原 case，再由 runAgent(resume) 继续。 */
export function addUserAnswer(
  state: AgentRunState,
  answer: string,
  category?: string,
  appendToQuestion = true,
): void {
  const text = answer.trim();
  if (!text) return;
  state.messages.push({ role: 'user', content: `用户补充：${text}` });
  if (appendToQuestion) {
    state.agentCase.question = `${state.agentCase.question}\n补充：${text}`.trim();
  }
  if (category?.trim()) state.agentCase.category = category.trim();
}

export interface AgentRunRequest {
  chart: DivinationResult;
  question: string;
  category: string;
  gender: string;
}

export interface AgentRunCallbacks {
  onTrace: (item: AgentTraceItem) => void;
  onCase: (agentCase: AgentCase) => void;
  onMeta?: (meta: { bengua: string; biangua: string; category: string; chartId: string }) => void;
  onStatus?: (status: 'thinking' | 'tool' | 'writing' | 'done') => void;
  /** 全站并发满、进入排队轮询时回调；waitedMs 是已经等过的总时长 */
  onQueue?: (waitedMs: number) => void;
}

export interface AgentRunResult {
  status: 'done' | 'paused' | 'error' | 'aborted';
  markdown?: string;
  question?: string;
  error?: string;
  state?: AgentRunState;
}

const MAX_STEPS = 24;
const MAX_TOOL_CALLS = 24;
const COMPACT_CHARS = 90000;

const SYSTEM_PROMPT = `你是六爻解卦 Agent。你只负责在确定性事实层之上做规则推理、取象与表达。

硬规则：
1. 排盘、干支、世应、纳甲、六亲、旬空、月建、日辰、旺衰、动变、应期只能由工具给出；禁止自己推算、修改或补造。
2. 类别由你根据问题语义判断；classify_question 只是参考工具，不要要求用户先选分类。你判断后，把 category 传给 resolve_yongshen / get_facts，再按需调用 inspect_chart。
3. 需要规则时调用 lookup_rule；写稿前至少调用一次 search_references（最多 3 条），需要上下文再 read_reference。即使没检索到直接原文，也要留下这次检索记录。
4. 写稿用 save_draft；提交前必须 audit_draft；有 issue 就改稿再 audit；最后 submit_report。save_draft 会拒绝没有检索记录的稿。
5. 引用参考书只能写 [S#]，编号必须来自 search_references 的返回。事实层没有的日期、动爻、地支、书名一律不许编。
6. 输出六节：## 一句话断语、## 取用神、## 旺衰与动变、## 应期、## 趋避建议、## 依据。
7. 疾病、法律、投资、人身安全类问题，必须附现实建议，不作绝对化承诺。
8. 信息不足或事项确实有歧义时调用 ask_user，但不要把“选分类”推给用户；能按语义判断就直接判断。
9. 对“今晚/几点/中午/吃什么/现在去哪”这类即时问题，直接给候选时段和现实条件，不要套用“行期未定”“出行模板”之类泛化判词；即时饮食问题不列远期应期，应期节只写当天时段（如午时 11:00–13:00）或现实安排。
10. 盘面有伏神时以 facts 的 fushen_all 为准；只有工具明确说没有伏神时，才能写“无伏神”。
11. 问题含“今天/明天/后天/具体日期”时，先调用 resolve_date（或看 facts.target_dates），以指定流日为断事基准；不要用远期应期表替代指定日期。不确定当前时间时调用 get_current_time，禁止凭记忆猜日期。
12. 饮食、口味、消化类问题，妻财看食物与花费，子孙看口福与消化；子孙不上卦时，要写明伏神与飞神的受制关系，不能一笔带过。菜名/食物类型必须从卦象取象（卦名、卦象、五行、六亲、六神），不能只给菜单式断语。
13. 正文只写卦理与结论，不写 facts、事实层、工具名或内部评分；引用编号只放在「依据」节，提交后系统会转换为《书名》。
14. 看到伏神的飞神月破/日冲时，要明确指出“飞破伏出”是伏神更容易显现的条件；看到动爻冲世/合世时，要写对求测人自身选择的影响，不能只写动爻对用神的作用。

你的上下文很小；每一步只取当前需要的东西。`;

function newCase(req: AgentRunRequest): AgentCase {
  return {
    chart: req.chart,
    chartId: '',
    question: req.question,
    category: req.category || 'auto',
    gender: req.gender || '未指定',
    evidence: [],
    searchAttempted: false,
    draft: '',
  };
}

function traceId(prefix: string): string {
  return `${prefix}-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 7)}`;
}

function contentLength(messages: ChatMessage[]): number {
  return messages.reduce((n, m) => n + (m.content?.length ?? 0) + (m.tool_calls ? JSON.stringify(m.tool_calls).length : 0), 0);
}

function compact(messages: ChatMessage[], agentCase: AgentCase): ChatMessage[] {
  const system = messages.find((m) => m.role === 'system');
  const firstUser = messages.find((m) => m.role === 'user');
  const tail = messages.filter((m) => m.role !== 'system' && m.role !== 'user').slice(-10);
  const factSummary = agentCase.facts
    ? JSON.stringify({
        yongshen: agentCase.facts.yongshen,
        wangshuai: agentCase.facts.wangshuai,
        dongbian: agentCase.facts.dongbian,
        target_dates: agentCase.facts.target_dates,
        yingqi: agentCase.facts.yingqi,
      }).slice(0, 3500)
    : '（尚未取事实层）';
  const handoff = `【case_handoff】类别：${agentCase.category}；问题：${agentCase.question}；证据：${agentCase.evidence.map((s) => s.citation + '《' + s.book + '》').join('、') || '无'}；稿件：${agentCase.draft ? agentCase.draft.length + ' 字' : '未保存'}；事实摘要：${factSummary}`;
  return [
    system ?? { role: 'system', content: SYSTEM_PROMPT },
    firstUser ?? { role: 'user', content: agentCase.question },
    { role: 'system', content: handoff },
    ...tail,
  ];
}

/** 排队上限：超过就报错，避免用户对着"排队中"无限等下去 */
const MAX_QUEUE_WAIT_MS = 300_000;
/** 单次等待的上下限，防止服务端给个离谱的 Retry-After 把界面卡住 */
const MIN_QUEUE_WAIT_MS = 2_000;
const MAX_QUEUE_WAIT_MS_ONCE = 15_000;
/** 抖动上限：同一批被挡的客户端会在同一秒醒来，不加抖动就是自己制造惊群 */
const QUEUE_JITTER_MS = 1_000;

function sleep(ms: number, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) {
      reject(new DOMException('aborted', 'AbortError'));
      return;
    }
    const timer = setTimeout(() => {
      signal?.removeEventListener('abort', onAbort);
      resolve();
    }, ms);
    const onAbort = () => {
      clearTimeout(timer);
      reject(new DOMException('aborted', 'AbortError'));
    };
    signal?.addEventListener('abort', onAbort, { once: true });
  });
}

export async function callLlm(
  messages: ChatMessage[],
  signal?: AbortSignal,
  onQueue?: (waitedMs: number) => void,
): Promise<ChatMessage> {
  const startedAt = Date.now();
  for (;;) {
    // 超时必须按"单次请求"算，不能把排队等待也算进 120 秒里：
    // 否则排队刚开始就会被超时打断，等于排队功能没用。
    // 但 body 读取也必须留在超时之内：fetch 在"收到响应头"就 resolve，
    // 一旦上游/反代发完头再把 body 挂住，光包 fetch 会一直挂到用户手动停止。
    const { response, text } = await withTimeout(
      async (s) => {
        const unlock = readUnlock();
        const r = await authFetch('/llm.php', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            // 没解锁就不带这个头，服务端回 403 LOCKED，由上层弹口令框
            ...(unlock ? { [UNLOCK_HEADER]: unlock.ticket } : {}),
          },
          body: JSON.stringify({
            messages,
            tools: AGENT_TOOLS,
            tool_choice: 'auto',
            stream: false,
          }),
          signal: s,
        });
        return { response: r, text: await r.text() };
      },
      LLM_REQUEST_TIMEOUT_MS,
      signal,
    );
    let json: unknown;
    try {
      json = parseJsonLoose(text);
    } catch {
      throw new Error(`LLM 代理返回非 JSON：${text.slice(0, 200)}`);
    }
    const obj = json as Record<string, unknown>;
    if (!response.ok || obj.ok === false) {
      // 没解锁 / 票据被吊销：清掉本地票据，让上层重新弹框，而不是显示成解卦失败
      if (response.status === 403 && String(obj.error ?? '') === 'LOCKED') {
        clearUnlock();
        throw new UnlockRequiredError();
      }
      // 全站并发满：服务端不排队（那会占住 PHP worker），约定用 429 + SERVER_BUSY +
      // Retry-After 让客户端轮询。这是"排队"，不是"失败"，所以不往上抛。
      if (response.status === 429 && String(obj.error ?? '') === 'SERVER_BUSY') {
        const retryAfter = Number(response.headers.get('Retry-After') ?? '5');
        const base = Math.max(MIN_QUEUE_WAIT_MS, Math.round((Number.isFinite(retryAfter) ? retryAfter : 5) * 1000));
        const wait = Math.min(MAX_QUEUE_WAIT_MS_ONCE, base) + Math.floor(Math.random() * QUEUE_JITTER_MS);
        const waited = Date.now() - startedAt;
        if (waited + wait <= MAX_QUEUE_WAIT_MS) {
          onQueue?.(waited);
          await sleep(wait, signal);
          continue;
        }
        throw new Error('排队时间过长，请稍后再试');
      }
      throw new Error(String(obj.message ?? `LLM 请求失败：HTTP ${response.status}`));
    }
    const choices = obj.choices as Array<{ message?: ChatMessage }> | undefined;
    const message = choices?.[0]?.message;
    if (!message) throw new Error('LLM 返回缺少 choices[0].message');
    return {
      role: 'assistant',
      content: message.content ?? null,
      tool_calls: Array.isArray(message.tool_calls) ? message.tool_calls : undefined,
    };
  }
}

function parseArgs(raw: string): Record<string, unknown> {
  try {
    const v = JSON.parse(raw || '{}');
    return v && typeof v === 'object' && !Array.isArray(v) ? v as Record<string, unknown> : {};
  } catch {
    return {};
  }
}

function summarizeResult(result: ToolEnvelope): string {
  if (result.summary) return result.summary;
  if (result.error) return `${result.error}：${result.message ?? ''}`;
  return result.ok ? '完成' : '失败';
}

/**
 * Pi-style 单 Agent 循环：
 * LLM → tool_calls → observation → LLM，直到 submit_report 或 ask_user。
 */
export async function runAgent(
  req: AgentRunRequest,
  callbacks: AgentRunCallbacks,
  signal?: AbortSignal,
  resume?: AgentRunState,
): Promise<AgentRunResult> {
  const agentCase = resume?.agentCase ?? newCase(req);
  const messages: ChatMessage[] = resume?.messages ?? [
    { role: 'system', content: SYSTEM_PROMPT },
    {
      role: 'user',
      content: `所问何事：${req.question}\n事项类别：由你根据问题判断，不要要求用户先选分类。\n求测人性别：${agentCase.gender}\n\n页面已经完成排盘，chart 已放在 case 中。请先判断类别，再按需调用工具；不要一次把全部上下文拉满。`,
    },
  ];
  let toolCalls = resume?.toolCalls ?? 0;

  callbacks.onMeta?.({
    bengua: agentCase.chart.bengua.name,
    biangua: agentCase.chart.biangua.name,
    category: agentCase.category,
    chartId: '',
  });

  for (let step = 0; step < MAX_STEPS; step++) {
    if (signal?.aborted) return { status: 'aborted' };
    callbacks.onStatus?.('thinking');

    if (contentLength(messages) > COMPACT_CHARS) {
      const compacted = compact(messages, agentCase);
      messages.splice(0, messages.length, ...compacted);
      callbacks.onTrace({ id: traceId('compact'), type: 'assistant', label: `上下文压缩：保留最近 10 条工具交互`, ok: true });
    }

    let message: ChatMessage;
    try {
      message = await callLlm(messages, signal, callbacks.onQueue);
    } catch (err) {
      if (signal?.aborted) return { status: 'aborted' };
      const text = isTimeoutError(err)
        ? err.message
        : err instanceof Error
          ? err.message
          : 'LLM 请求失败';
      callbacks.onTrace({ id: traceId('error'), type: 'error', label: text, ok: false });
      return { status: 'error', error: text };
    }

    messages.push(message);

    const calls = message.tool_calls ?? [];
    if (!calls.length) {
      const content = message.content?.trim() ?? '';
      if (content) {
        callbacks.onTrace({ id: traceId('assistant'), type: 'assistant', label: `模型输出 ${content.length} 字`, result: content.slice(0, 1200), ok: true });
        // 模型有时会直接写完稿；把它当作候选稿，但必须走工具复核
        if (content.length > 300 && /^##\s+/m.test(content)) {
          agentCase.draft = content;
          callbacks.onCase(agentCase);
        }
      }
      messages.push({
        role: 'system',
        content: '还没有通过工具提交。若稿子已经写好，请调用 save_draft 保存，然后 audit_draft；根据 issues 修稿，最后 submit_report。不要直接结束。',
      });
      continue;
    }

    for (let callIndex = 0; callIndex < calls.length; callIndex++) {
      const call = calls[callIndex];
      if (signal?.aborted) return { status: 'aborted' };
      toolCalls++;
      if (toolCalls > MAX_TOOL_CALLS) {
        const text = `工具调用超过上限 ${MAX_TOOL_CALLS}，请 audit 后提交`;
        callbacks.onTrace({ id: traceId('error'), type: 'error', label: text, ok: false });
        return { status: 'error', error: text };
      }

      const name = call.function.name;
      const args = parseArgs(call.function.arguments);
      callbacks.onTrace({ id: traceId('call'), type: 'tool_call', name, label: `调用 ${name}`, args, ok: true });
      callbacks.onStatus?.('tool');

      const started = performance.now();
      const result = await executeTool(name, args, agentCase, signal);
      const durationMs = Math.round(performance.now() - started);
      callbacks.onTrace({
        id: traceId('result'),
        type: 'tool_result',
        name,
        label: summarizeResult(result),
        result: result.data ?? result,
        ok: result.ok,
        durationMs,
      });
      callbacks.onCase(agentCase);

      if (name === 'save_draft' && result.ok) callbacks.onStatus?.('writing');

      messages.push({
        role: 'tool',
        tool_call_id: call.id,
        name,
        content: JSON.stringify(result),
      });

      if (result.ok && result.data && (result.data as Record<string, unknown>).pause) {
        const question = String((result.data as Record<string, unknown>).question ?? '请补充信息');
        // 同一个 assistant 消息里可能还有未执行的 tool_calls；补上占位结果，
        // 否则暂停后恢复会话时，上游会看到缺失 tool_result 的非法消息序列。
        for (const pending of calls.slice(callIndex + 1)) {
          messages.push({
            role: 'tool',
            tool_call_id: pending.id,
            name: pending.function.name,
            content: JSON.stringify({ ok: false, error: 'PAUSED', message: '等待用户补充信息后再继续' }),
          });
        }
        return {
          status: 'paused',
          question,
          state: { req, messages, agentCase, toolCalls },
        };
      }

      if (name === 'audit_draft') {
        const audit = agentCase.audit;
        callbacks.onTrace({
          id: traceId('audit'),
          type: 'audit',
          label: audit?.ok ? '复核通过' : `复核未通过（${audit?.issues?.length ?? 0} 个问题）`,
          result: audit,
          ok: Boolean(audit?.ok),
        });
      }

      if (name === 'submit_report') {
        if (agentCase.final) {
          callbacks.onTrace({ id: traceId('final'), type: 'final', label: '已提交解卦稿', result: agentCase.final, ok: true });
          callbacks.onStatus?.('done');
          return { status: 'done', markdown: agentCase.final };
        }
        // 被 audit 拒绝：继续循环，让模型修稿
        messages.push({
          role: 'system',
          content: 'submit_report 被拒绝。请根据 data.audit.issues 修稿，save_draft 后重新 audit，再 submit_report。',
        });
      }
    }
  }

  const text = `超过最大步数 ${MAX_STEPS}，未提交成稿`;
  callbacks.onTrace({ id: traceId('error'), type: 'error', label: text, ok: false });
  return { status: 'error', error: text };
}
