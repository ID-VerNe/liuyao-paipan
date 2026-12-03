import { beforeEach, describe, expect, it, vi } from 'vitest';
import { callLlm } from './loop';
import type { ChatMessage } from './loop';
import { UnlockRequiredError, readUnlock, saveUnlock } from '../lib/unlock';

vi.mock('../lib/session', () => ({
  authFetch: (...args: Parameters<typeof fetch>) => fetch(...args),
}));

const messages: ChatMessage[] = [{ role: 'user', content: '测试解锁' }];

function ok(): Response {
  return new Response(JSON.stringify({
    ok: true,
    choices: [{ message: { role: 'assistant', content: '好' } }],
  }), { status: 200, headers: { 'Content-Type': 'application/json' } });
}

describe('解卦请求携带解锁票据', () => {
  beforeEach(() => {
    window.localStorage.clear();
    vi.unstubAllGlobals();
  });

  it('已解锁时带 X-Liuyao-Unlock', async () => {
    saveUnlock('v1.t.s', Math.floor(Date.now() / 1000) + 600, 'me');
    const fetchMock = vi.fn(async () => ok());
    vi.stubGlobal('fetch', fetchMock);

    await callLlm(messages);

    const [, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    const headers = init.headers as Record<string, string>;
    expect(headers['X-Liuyao-Unlock']).toBe('v1.t.s');
  });

  it('没解锁时不带这个头（服务端据此回 LOCKED）', async () => {
    const fetchMock = vi.fn(async () => ok());
    vi.stubGlobal('fetch', fetchMock);

    await callLlm(messages);

    const [, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    const headers = init.headers as Record<string, string>;
    expect(headers['X-Liuyao-Unlock']).toBeUndefined();
  });

  it('服务端回 403 LOCKED 时抛 UnlockRequiredError，并清掉本地票据', async () => {
    saveUnlock('v1.stale.s', Math.floor(Date.now() / 1000) + 600, 'old');
    vi.stubGlobal('fetch', vi.fn(async () => new Response(
      JSON.stringify({ ok: false, error: 'LOCKED', message: '解卦需要先输入访问口令' }),
      { status: 403, headers: { 'Content-Type': 'application/json' } },
    )));

    await expect(callLlm(messages)).rejects.toBeInstanceOf(UnlockRequiredError);
    // 票据被吊销时不清掉的话，每次点解卦都会拿着同一张死票重试
    expect(readUnlock()).toBeNull();
  });
});
