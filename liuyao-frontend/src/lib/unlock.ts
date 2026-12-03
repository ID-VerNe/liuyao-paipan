import { parseJsonLoose } from './parseJson';

/**
 * 访问口令与解锁票据（#71）。
 *
 * - 口令只在「解锁」这一次请求里出现，服务端校验通过后回来一张 HMAC 票据；
 * - 票据按站长要求存 localStorage：关掉浏览器再回来不用重输；
 * - 票据只进请求头（`X-Liuyao-Unlock`），不进 Cookie——Cookie 会被同源请求自动带上，
 *   header 只有在我们的代码里显式添加；
 * - 是否启用口令由 `/llm.php?action=health` 的 `gate` 决定，没配口令的部署不该被弹框。
 */

const TICKET_KEY = 'liuyao.unlock.v1';
export const UNLOCK_HEADER = 'X-Liuyao-Unlock';

/** 这次请求需要先去解锁：上层据此弹口令框，而不是把「没解锁」显示成解卦失败 */
export class UnlockRequiredError extends Error {
  constructor() {
    super('解卦需要先输入访问口令');
    this.name = 'UnlockRequiredError';
  }
}

export interface UnlockState {
  readonly ticket: string;
  readonly expiresAt: number;
  readonly label: string;
}

/** 读票据；过期就地清掉，别把一张死票一直带在请求里 */
export function readUnlock(): UnlockState | null {
  try {
    const raw = window.localStorage.getItem(TICKET_KEY);
    if (!raw) return null;
    const parsed = parseJsonLoose<Partial<UnlockState>>(raw);
    const ticket = typeof parsed.ticket === 'string' ? parsed.ticket : '';
    if (!ticket) return null;
    const expiresAt = Number(parsed.expiresAt ?? 0);
    // 没有过期时间或已经过期：清掉。留着只会让每次请求都带一张必被拒的票
    if (!Number.isFinite(expiresAt) || expiresAt <= 0 || expiresAt * 1000 <= Date.now()) {
      window.localStorage.removeItem(TICKET_KEY);
      return null;
    }
    return { ticket, expiresAt, label: String(parsed.label ?? '') };
  } catch {
    // 隐私模式 / 被禁用 localStorage：当作没解锁，但不要让整页崩掉
    return null;
  }
}

export function hasUnlock(): boolean {
  return readUnlock() !== null;
}

export function saveUnlock(ticket: string, expiresAt: number, label = ''): void {
  try {
    window.localStorage.setItem(TICKET_KEY, JSON.stringify({ ticket, expiresAt, label }));
  } catch {
    // 存不进去就只能本次会话有效，不影响功能
  }
}

export function clearUnlock(): void {
  try {
    window.localStorage.removeItem(TICKET_KEY);
  } catch {
    /* 同上 */
  }
}

/** 缓存「本站要不要口令」：一个页面生命周期问一次就够 */
let gateCache: boolean | null = null;

/** 仅测试用：清掉缓存的 gate 探测结果 */
export function resetGateCache(): void {
  gateCache = null;
}

/**
 * 本站是否要求口令。
 *
 * 探测失败时按「要」处理：多问一次口令，比把「没解锁」当成可用来得好。
 */
export async function gateRequired(): Promise<boolean> {
  if (gateCache !== null) return gateCache;
  try {
    // 探测必须有超时：health 慢或挂住时，点「开始解卦」不能变成界面毫无反应
    const controller = new AbortController();
    const timer = window.setTimeout(() => controller.abort(), 5000);
    const response = await fetch('/llm.php?action=health', {
      cache: 'no-store',
      signal: controller.signal,
    }).finally(() => window.clearTimeout(timer));
    if (!response.ok) return true;
    const text = await response.text();
    const json = parseJsonLoose<{ data?: { gate?: boolean } }>(text);
    gateCache = Boolean(json.data?.gate);
    return gateCache;
  } catch {
    return true;
  }
}

interface UnlockResponse {
  ok?: boolean;
  error?: string;
  message?: string;
  data?: { ticket?: string; expires_at?: number; ttl?: number; label?: string };
}

function messageFor(error: string, fallback: string): string {
  switch (error) {
    case 'BAD_PASSWORD':
      return '口令不正确';
    case 'LOCKED':
      return '口令错误次数过多，请稍后再试';
    case 'NOT_CONFIGURED':
      return '本站未启用访问口令';
    default:
      return fallback;
  }
}

/** 提交口令；成功就把票据存好，失败抛带人话的 Error */
export async function requestUnlock(password: string): Promise<UnlockState> {
  const response = await fetch('/api.php?action=unlock', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ password }),
    cache: 'no-store',
  });
  const text = await response.text();
  let json: UnlockResponse = {};
  try {
    json = parseJsonLoose<UnlockResponse>(text);
  } catch {
    json = {};
  }

  if (!response.ok || json.ok === false) {
    throw new Error(messageFor(String(json.error ?? ''), String(json.message ?? `解锁失败：HTTP ${response.status}`)));
  }

  const ticket = json.data?.ticket ?? '';
  if (!ticket) throw new Error('解锁成功但没拿到票据，请刷新后重试');
  const expiresAt = Number(json.data?.expires_at ?? 0);
  const label = String(json.data?.label ?? '');
  saveUnlock(ticket, expiresAt, label);
  gateCache = true;
  return { ticket, expiresAt, label };
}
