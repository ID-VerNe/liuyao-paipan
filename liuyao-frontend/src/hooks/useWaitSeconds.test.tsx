import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { renderHook, act } from '@testing-library/react';
import { useWaitSeconds } from './useWaitSeconds';

describe('useWaitSeconds', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('loading 后每秒递增，loading 结束归零', async () => {
    const { result, rerender } = renderHook(
      ({ loading, generation }: { loading: boolean; generation: number }) => useWaitSeconds(loading, generation),
      { initialProps: { loading: false, generation: 0 } },
    );

    expect(result.current).toBe(0);

    rerender({ loading: true, generation: 0 });
    await act(async () => { await vi.advanceTimersByTimeAsync(1000); });
    expect(result.current).toBe(1);
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current).toBe(3);

    rerender({ loading: false, generation: 0 });
    expect(result.current).toBe(0);
  });

  it('同一 loading 内换代（generation 变化）从 0 重新计数', async () => {
    const { result, rerender } = renderHook(
      ({ loading, generation }: { loading: boolean; generation: number }) => useWaitSeconds(loading, generation),
      { initialProps: { loading: false, generation: 0 } },
    );

    rerender({ loading: true, generation: 1 });
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    expect(result.current).toBe(3);

    // 仍在 loading，仅换代次：秒数必须从 0 重新开始
    rerender({ loading: true, generation: 2 });
    expect(result.current).toBe(0);
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current).toBe(2);
  });
});
