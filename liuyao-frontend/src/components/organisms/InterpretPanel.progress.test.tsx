import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import InterpretPanel from './InterpretPanel';
import { useAgent, type UseAgentReturn } from '../../hooks/useAgent';
import { mockResult } from '../../data/mockData';
import type { AgentTraceItem } from '../../types/agent';

vi.mock('../../hooks/useAgent');
const mockedUseAgent = vi.mocked(useAgent);

const toolTrace = (id: string): AgentTraceItem => ({
  id,
  type: 'tool_call',
  name: 'get_facts',
  label: '调用 get_facts',
  ok: true,
});

function makeReturn(overrides: Partial<UseAgentReturn>): UseAgentReturn {
  return {
    meta: null,
    trace: [],
    snippets: [],
    markdown: '',
    status: 'idle',
    phase: '',
    elapsedSeconds: 0,
    audit: null,
    pendingQuestion: null,
    error: null,
    unlockRequired: false,
    dismissUnlockRequired: () => {},
    start: vi.fn(),
    continueRun: vi.fn(),
    stop: vi.fn(),
    reset: vi.fn(),
    ...overrides,
  };
}

function renderPanel(overrides: Partial<UseAgentReturn>) {
  mockedUseAgent.mockReturnValue(makeReturn(overrides));
  return render(<InterpretPanel chart={mockResult} question="这次合作能否成？" />);
}

describe('InterpretPanel 进度阶段与耗时', () => {
  it('running · tool：显示正在调用工具与工具次数，逐秒秒数在 aria-hidden 内', () => {
    renderPanel({
      status: 'running',
      phase: 'tool',
      elapsedSeconds: 5,
      trace: [toolTrace('a'), toolTrace('b'), toolTrace('c')],
    });
    expect(screen.getByText(/正在调用工具/)).toBeInTheDocument();
    expect(screen.getByText(/已调用 3 次工具/)).toBeInTheDocument();
    const elapsed = screen.getByText(/已 5 秒/);
    expect(elapsed.closest('[aria-hidden="true"]')).not.toBeNull();
  });

  it('running · writing：显示正在写稿', () => {
    renderPanel({ status: 'running', phase: 'writing', elapsedSeconds: 12, trace: [toolTrace('a')] });
    expect(screen.getByText(/正在写稿/)).toBeInTheDocument();
  });

  it('running · thinking 且尚未调用工具：保留“正在准备工具…”文案', () => {
    renderPanel({ status: 'running', phase: 'thinking', elapsedSeconds: 2, trace: [] });
    expect(screen.getByText('正在准备工具…')).toBeInTheDocument();
  });

  it('done：显示耗时 X 分 Y 秒与工具次数，终态耗时不隐藏', () => {
    renderPanel({
      status: 'done',
      phase: 'done',
      elapsedSeconds: 95,
      markdown: '成卦已定，宜守待时。',
      trace: [toolTrace('a'), toolTrace('b'), toolTrace('c')],
    });
    const done = screen.getByText(/耗时 1 分 35 秒 · 3 次工具调用/);
    expect(done.closest('[aria-hidden="true"]')).toBeNull();
  });
});
