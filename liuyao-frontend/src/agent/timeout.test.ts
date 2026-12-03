import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { LLM_REQUEST_TIMEOUT_MS, LlmTimeoutError, isTimeoutError, withTimeout } from './timeout';

describe('withTimeout', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('超时触发：以 LlmTimeoutError reject，可被 isTimeoutError 识别，文案明确 120 秒', async () => {
    const pending = new Promise<never>(() => {});
    const promise = withTimeout(() => pending, LLM_REQUEST_TIMEOUT_MS);
    // 提前挂载捕获，避免拒绝在 handler 挂载前 settle 产生未处理 rejection。
    const settled = promise.then(
      () => 'resolved' as const,
      (err: unknown) => err,
    );

    await vi.advanceTimersByTimeAsync(LLM_REQUEST_TIMEOUT_MS);

    const err = await settled;
    expect(err).toBeInstanceOf(LlmTimeoutError);
    expect(isTimeoutError(err)).toBe(true);
    expect((err as Error).message).toBe(
      '模型响应超时（120 秒），已保留当前推理记录，可重试或重新解卦',
    );
  });

  it('正常完成：按原值 resolve，不触发超时', async () => {
    const promise = withTimeout(async () => 'done', LLM_REQUEST_TIMEOUT_MS);
    await expect(promise).resolves.toBe('done');
    // 未到超时时间，计时器已随完成清理：推进到超时点不应再产生拒绝
    await vi.advanceTimersByTimeAsync(LLM_REQUEST_TIMEOUT_MS);
    await expect(promise).resolves.toBe('done');
  });

  it('外部 abort：原样中止，不被误判为超时', async () => {
    const external = new AbortController();
    const pending = new Promise<never>(() => {});
    const promise = withTimeout(() => pending, LLM_REQUEST_TIMEOUT_MS, external.signal);
    const settled = promise.then(
      () => 'resolved' as const,
      (err: unknown) => err,
    );

    external.abort();

    const err = await settled;
    expect(isTimeoutError(err)).toBe(false);
    // 外部中止后超时计时器已清理：推进到超时点不应再产生超时错误
    await vi.advanceTimersByTimeAsync(LLM_REQUEST_TIMEOUT_MS);
    expect(isTimeoutError(await settled)).toBe(false);
  });
});
