import type {
  AgentCase,
  AuditResult,
  EvidenceSnippet,
  ToolEnvelope,
} from '../types/agent';
import { parseJsonLoose } from '../lib/parseJson';
import { authFetch } from '../lib/session';

export interface AgentToolSchema {
  readonly type: 'function';
  readonly function: {
    readonly name: string;
    readonly description: string;
    readonly parameters: Record<string, unknown>;
  };
}

const noArgs = {
  type: 'object',
  properties: {
    // 部分 OpenAI 兼容网关会拒绝 properties 为空的工具 schema；留一个可忽略字段
    _: { type: 'string', description: '无需填写，可忽略' },
  },
  additionalProperties: false,
} as const;

export const AGENT_TOOLS: readonly AgentToolSchema[] = [
  {
    type: 'function',
    function: {
      name: 'classify_question',
      description: '参考分类：按关键词给出类别、时间范围、自占/代占。最终类别由你判断，不要把选分类推给用户。',
      parameters: {
        type: 'object',
        properties: {
          question: { type: 'string', description: '用户原问题' },
        },
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'get_current_time',
      description: '查询服务器当前时间，以及当前卦的起卦时间、流日干支（北京时间）。不要凭记忆猜日期。',
      parameters: noArgs,
    },
  },
  {
    type: 'function',
    function: {
      name: 'resolve_date',
      description: '把“明天/后天/12月3日/2026-12-03/下周三”等日期表达换算成公历日期与流日干支；不要自己推算。',
      parameters: {
        type: 'object',
        properties: {
          expression: { type: 'string', description: '用户原话中的日期表达，如“明天”“12月3日”' },
          basis: {
            type: 'string',
            enum: ['chart', 'now'],
            description: '以起卦时间为基准（默认）或以当前真实时间为基准',
          },
        },
        required: ['expression'],
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'cast_chart',
      description: '读取当前排盘；只有明确要求重新起卦时才传 coins。',
      parameters: {
        type: 'object',
        properties: {
          coins: {
            type: 'array',
            minItems: 6,
            maxItems: 6,
            items: { type: 'integer', enum: [6, 7, 8, 9] },
            description: '六个爻值，6 老阴 / 7 少阳 / 8 少阴 / 9 老阳',
          },
        },
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'inspect_chart',
      description: '查看当前卦的紧凑排盘：卦名、世应、六爻、动爻。不要自己推排盘。',
      parameters: noArgs,
    },
  },
  {
    type: 'function',
    function: {
      name: 'resolve_yongshen',
      description: '按事项取用神：六亲、明现/伏藏/两现、世应关系、伏神。',
      parameters: {
        type: 'object',
        properties: {
          question: { type: 'string' },
          category: { type: 'string' },
        },
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'get_facts',
      description: '读取确定性事实层：旺衰、动变、特殊结构、应期；可按 section 只取一节。',
      parameters: {
        type: 'object',
        properties: {
          section: {
            type: 'string',
            enum: ['all', 'yongshen', 'wangshuai', 'dongbian', 'special', 'target_dates', 'yingqi', 'lines', 'hours', 'assists'],
          },
          include_hours: { type: 'boolean', description: 'yingqi 时附带十二时辰生克候选' },
          question: { type: 'string' },
          category: { type: 'string' },
        },
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'lookup_rule',
      description: '按主题加载规则集的一小节，例如 取用神、旺衰、动变、应期、趋避、结论、禁止。',
      parameters: {
        type: 'object',
        properties: {
          topic: { type: 'string' },
          limit: { type: 'integer', minimum: 1, maximum: 3 },
        },
        required: ['topic'],
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'search_references',
      description: '检索参考书原文；一次最多 3 条，返回 [S#] 片段编号。先宽后窄，需要上下文再 read_reference。',
      parameters: {
        type: 'object',
        properties: {
          query: { type: 'string', description: '检索意图或关键词' },
          terms: { type: 'array', items: { type: 'string' }, description: '可选精确检索词' },
          limit: { type: 'integer', minimum: 1, maximum: 3 },
        },
        required: ['query'],
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'read_reference',
      description: '展开某条参考书片段的完整上下文。',
      parameters: {
        type: 'object',
        properties: {
          chunk_id: { type: 'integer', description: 'search_references 返回的 chunk_id' },
        },
        required: ['chunk_id'],
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'save_draft',
      description: '保存当前解卦稿到 case；保存后再 audit_draft。',
      parameters: {
        type: 'object',
        properties: {
          markdown: { type: 'string', description: '完整 Markdown 稿，六个小节齐全' },
        },
        required: ['markdown'],
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'audit_draft',
      description: '确定性复核当前稿：小节、引用编号、应期日期、用神/动爻一致性和绝对化措辞。',
      parameters: {
        type: 'object',
        properties: {
          draft: { type: 'string', description: '可选；不传则复核 save_draft 的稿' },
        },
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'submit_report',
      description: '最终提交；会再跑一次 audit，未通过则拒绝。',
      parameters: {
        type: 'object',
        properties: {
          draft: { type: 'string', description: '可选；不传则提交 save_draft 的稿' },
        },
        additionalProperties: false,
      },
    },
  },
  {
    type: 'function',
    function: {
      name: 'ask_user',
      description: '信息不足、类别冲突或需要用户确认时暂停并追问。',
      parameters: {
        type: 'object',
        properties: {
          question: { type: 'string' },
          reason: { type: 'string' },
        },
        required: ['question'],
        additionalProperties: false,
      },
    },
  },
];

interface ToolsResponse extends ToolEnvelope {
  data?: Record<string, unknown>;
}

async function postTool(
  tool: string,
  args: Record<string, unknown>,
  agentCase: AgentCase,
  signal?: AbortSignal,
): Promise<ToolsResponse> {
  const response = await authFetch('/tools.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      tool,
      args,
      case: {
        chart: agentCase.chart,
        question: agentCase.question,
        category: agentCase.category,
        gender: agentCase.gender,
      },
    }),
    signal,
  });
  const text = await response.text();
  let json: unknown;
  try {
    json = parseJsonLoose(text);
  } catch {
    return { ok: false, error: 'BAD_TOOL_RESPONSE', message: text.slice(0, 200) };
  }
  if (!response.ok) {
    const err = json as { message?: string; error?: string };
    return { ok: false, error: err.error ?? `HTTP_${response.status}`, message: err.message ?? `工具请求失败：HTTP ${response.status}` };
  }
  return json as ToolsResponse;
}

function asRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' && !Array.isArray(value) ? value as Record<string, unknown> : {};
}

/**
 * 执行一次工具调用。
 * 本地工具（save_draft / ask_user）直接改 case；其余走 PHP ToolCore。
 */
export async function executeTool(
  name: string,
  rawArgs: unknown,
  agentCase: AgentCase,
  signal?: AbortSignal,
): Promise<ToolsResponse> {
  const args = asRecord(rawArgs);

  if (name === 'save_draft') {
    if (!agentCase.searchAttempted) {
      return {
        ok: false,
        error: 'REFERENCE_SEARCH_REQUIRED',
        message: '写稿前至少要先调用一次 search_references 取证；即使没有检索到直接原文，也要留下检索记录。',
        suggested: ['search_references'],
      };
    }
    const markdown = String(args.markdown ?? '');
    if (!markdown.trim()) return { ok: false, error: 'EMPTY_DRAFT', message: '稿子为空' };
    agentCase.draft = markdown;
    return { ok: true, summary: `稿子已保存（${markdown.length} 字）`, data: { draft_length: markdown.length }, next: ['audit_draft'] };
  }

  if (name === 'ask_user') {
    return {
      ok: true,
      summary: '需要用户补充信息',
      data: { pause: true, question: String(args.question ?? '请补充所问何事与时间范围') },
      next: [],
    };
  }

  if (name === 'audit_draft' || name === 'submit_report') {
    const draft = String(args.draft ?? agentCase.draft ?? '');
    if (draft.trim()) agentCase.draft = draft;
    args.draft = draft;
    args.evidence = agentCase.evidence.map((s) => ({
      citation: s.citation,
      chunk_id: s.chunk_id,
      book: s.book,
      section: s.section,
      text: s.text,
    }));
  }

  if ((name === 'get_facts' || name === 'resolve_yongshen') && typeof args.category === 'string' && args.category.trim()) {
    agentCase.category = args.category.trim();
  }

  const result = await postTool(name, args, agentCase, signal);

  if (name === 'search_references') agentCase.searchAttempted = true;

  if (name === 'search_references' && result.ok) {
    const data = asRecord(result.data);
    const rawSnippets = Array.isArray(data.snippets) ? data.snippets : [];
    const base = agentCase.evidence.length;
    const snippets: EvidenceSnippet[] = rawSnippets.map((raw, i) => {
      const s = asRecord(raw);
      return {
        citation: `S${base + i + 1}`,
        chunk_id: Number(s.id ?? s.chunk_id ?? -1),
        id: Number(s.id ?? -1),
        book: String(s.book ?? '未知'),
        author: String(s.author ?? ''),
        section: String(s.section ?? ''),
        text: String(s.text ?? ''),
        score: typeof s.score === 'number' ? s.score : undefined,
        terms: Array.isArray(s.terms) ? s.terms.map(String) : undefined,
      };
    });
    agentCase.evidence.push(...snippets);
    result.data = { ...data, snippets };
    result.refs = snippets.map((s) => s.citation);
  }

  if (name === 'classify_question' && result.ok) {
    const data = asRecord(result.data);
    const category = String(data.category ?? '');
    const confidence = Number(data.confidence ?? 0);
    if (category && confidence >= 0.6) agentCase.category = category;
  }

  if (name === 'cast_chart' && result.ok) {
    const data = asRecord(result.data);
    if (data.chart && typeof data.chart === 'object') {
      agentCase.chart = data.chart as AgentCase['chart'];
      agentCase.chartId = String(data.chart_id ?? '');
      agentCase.facts = undefined;
      agentCase.evidence = [];
      agentCase.draft = '';
      agentCase.audit = undefined;
      agentCase.final = undefined;
    } else if (data.chart_id) {
      agentCase.chartId = String(data.chart_id);
    }
  }

  if (name === 'get_facts' && result.ok) {
    const data = asRecord(result.data);
    if (data.chart_id) agentCase.chartId = String(data.chart_id);
    if (data.yongshen || data.wangshuai || data.dongbian || data.yingqi) {
      agentCase.facts = data;
    }
  }

  if (name === 'resolve_yongshen' && result.ok) {
    const data = asRecord(result.data);
    if (data.chart_id) agentCase.chartId = String(data.chart_id);
    if (data.yongshen) agentCase.facts = { ...(agentCase.facts ?? {}), ...data };
  }

  if ((name === 'audit_draft' || name === 'submit_report') && result.data) {
    const data = asRecord(result.data);
    const audit = data.audit ?? data;
    if (audit && typeof audit === 'object') agentCase.audit = audit as AuditResult;
    if (name === 'submit_report' && result.ok && typeof data.markdown === 'string') {
      agentCase.final = data.markdown;
    }
  }

  return result;
}
