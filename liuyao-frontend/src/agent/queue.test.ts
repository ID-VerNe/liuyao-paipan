import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest';
import { callLlm } from './loop';
import type { ChatMessage } from './loop';

vi.mock('../lib/session', () => ({
  authFetch: (...args: Parameters<typeof fetch>) => fetch(...args),
}));

const messages: ChatMessage[] = [{ role: 'user', content: '测试排队' }];

function busy(): Response {
  return new Response(JSON.stringify({ ok: false, error: 'SERVER_BUSY', message: '已为你排队' }), {
    status: 429,
    headers: { 'Content-Type': 'application/json', 'Retry-After': '2' },
  });
}

function ok(): Response {
  return new Response(JSON.stringify({
    ok: true,
    choices: [{ message: { role: 'assistant', content: '好的' } }],
  }), { status: 200, headers: { 'Content-Type': 'application/json' } });
}

describe('LLM 排队轮询', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it('全站并发满时按 Retry-After 重试，成功后拿到结果', async () => {
    let calls = 0;
    vi.stubGlobal('fetch', vi.fn(async () => {
      calls++;
      return calls <= 2 ? busy() : ok();
    }));

    const queued: number[] = [];
    const promise = callLlm(messages, undefined, (waited) => queued.push(waited));
    // 只给 8 秒：Retry-After=2s（+≤1s 抖动），两次重试足够；
    // 若哪天把等待改回固定 5 秒或忽略 Retry-After，这里推到 8 秒时 calls 还停在 2。
    for (let i = 0; i < 4; i++) await vi.advanceTimersByTimeAsync(2000);

    const message = await promise;
    expect(message.content).toBe('好的');
    expect(calls).toBe(3);
    expect(queued.length).toBe(2);
    // 第二次等待必须≈Retry-After（2 秒）+ 抖动，不是 MIN/MAX 夹出来的别的值
    expect(queued[1]).toBeGreaterThanOrEqual(2000);
    expect(queued[1]).toBeLessThanOrEqual(3000);
  });

  it('同 IP 已有解卦在进行（CONCURRENCY_LIMITED）不排队，直接报错', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(
      JSON.stringify({ ok: false, error: 'CONCURRENCY_LIMITED', message: '已有一次解卦正在进行' }),
      { status: 429, headers: { 'Content-Type': 'application/json', 'Retry-After': '5' } },
    )));

    await expect(callLlm(messages)).rejects.toThrow('已有一次解卦正在进行');
  });

  it('排队超过上限后报错，而不是无限等', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => busy()));
    const promise = callLlm(messages);
    const assertion = expect(promise).rejects.toThrow('排队');
    for (let i = 0; i < 200; i++) await vi.advanceTimersByTimeAsync(2000);
    await assertion;
  });
});
