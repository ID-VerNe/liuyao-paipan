import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
  clearUnlock,
  gateRequired,
  hasUnlock,
  readUnlock,
  requestUnlock,
  resetGateCache,
  saveUnlock,
} from './unlock';

const KEY = 'liuyao.unlock.v1';

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

describe('解锁票据', () => {
  beforeEach(() => {
    window.localStorage.clear();
    resetGateCache();
    vi.unstubAllGlobals();
  });

  it('存进去能读出来，过期的会就地清掉', () => {
    saveUnlock('v1.payload.sig', Math.floor(Date.now() / 1000) + 600, 'me');
    const state = readUnlock();
    expect(state?.ticket).toBe('v1.payload.sig');
    expect(state?.label).toBe('me');
    expect(hasUnlock()).toBe(true);

    saveUnlock('v1.old.sig', Math.floor(Date.now() / 1000) - 10, 'me');
    expect(readUnlock()).toBeNull();
    // 过期票据必须从存储里删掉，而不是每次读都判一遍
    expect(window.localStorage.getItem(KEY)).toBeNull();
  });

  it('存储里的垃圾值不会被当成已解锁', () => {
    window.localStorage.setItem(KEY, 'not-json');
    expect(readUnlock()).toBeNull();

    window.localStorage.setItem(KEY, JSON.stringify({ ticket: '' }));
    expect(readUnlock()).toBeNull();

    clearUnlock();
    expect(window.localStorage.getItem(KEY)).toBeNull();
  });

  it('gate=false 时说明本站不要求口令', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => jsonResponse({ ok: true, data: { gate: false } })));
    await expect(gateRequired()).resolves.toBe(false);
  });

  it('探测失败按「要口令」处理，不把没解锁当成可用', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('', { status: 502 })));
    await expect(gateRequired()).resolves.toBe(true);
  });

  it('口令正确时保存票据', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => jsonResponse({
      ok: true,
      data: { ticket: 'v1.t.s', expires_at: Math.floor(Date.now() / 1000) + 600, label: 'me' },
    })));

    await requestUnlock('correct-horse');
    expect(readUnlock()?.ticket).toBe('v1.t.s');
  });

  it('错口令抛人话，并且不落盘任何票据', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => jsonResponse({ ok: false, error: 'BAD_PASSWORD' }, 403)));
    await expect(requestUnlock('wrong')).rejects.toThrow('口令不正确');
    expect(readUnlock()).toBeNull();
  });

  it('锁定与未启用两种错误各有各的文案', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => jsonResponse({ ok: false, error: 'LOCKED' }, 429)));
    await expect(requestUnlock('x')).rejects.toThrow('次数过多');

    vi.stubGlobal('fetch', vi.fn(async () => jsonResponse({ ok: false, error: 'NOT_CONFIGURED' }, 503)));
    await expect(requestUnlock('x')).rejects.toThrow('未启用');
  });

  it('返回 200 却没有票据时不要假装成功', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => jsonResponse({ ok: true, data: {} })));
    await expect(requestUnlock('x')).rejects.toThrow('没拿到票据');
  });
});
