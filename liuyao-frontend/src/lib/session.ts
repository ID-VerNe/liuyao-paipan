import { parseJsonLoose } from './parseJson';

/**
 * 会话令牌：服务端签发、只放内存。
 *
 * - 不写 localStorage / sessionStorage / Cookie，避免被插件、XSS 或后续功能顺手读走；
 * - 30 分钟 TTL，提前 60 秒续签；
 * - 并发请求共享同一个换取 Promise，不会同时打爆 /api.php?action=session；
 * - 收到 401 时丢掉旧令牌、重新换取，并把原请求重试一次（只一次，避免死循环）。
 */

const TOKEN_HEADER = 'X-Liuyao-Token';
const REFRESH_AHEAD_SECONDS = 60;

interface SessionResponse {
  ok?: boolean;
  error?: string;
  message?: string;
  data?: {
    token?: string;
    expires_at?: number;
    ttl?: number;
  };
}

let token = '';
let expiresAt = 0;
let pending: Promise<string> | null = null;

function nowSeconds(): number {
  return Date.now() / 1000;
}

function hasUsableToken(): boolean {
  return token !== '' && expiresAt - nowSeconds() > REFRESH_AHEAD_SECONDS;
}

async function requestToken(withExisting: boolean): Promise<string> {
  const headers: Record<string, string> = {};
  if (withExisting && token !== '') {
    headers[TOKEN_HEADER] = token;
  }

  const response = await fetch('/api.php?action=session', {
    method: 'GET',
    headers,
    cache: 'no-store',
  });
  const text = await response.text();

  let json: SessionResponse = {};
  try {
    json = parseJsonLoose<SessionResponse>(text);
  } catch {
    json = {};
  }

  if (!response.ok) {
    // 旧令牌失效（过期 / 绑定变化）：丢掉后无令牌重新换取一次
    if (response.status === 401 && withExisting && token !== '') {
      token = '';
      expiresAt = 0;
      return requestToken(false);
    }
    throw new Error(String(json.message ?? json.error ?? `会话初始化失败：HTTP ${response.status}`));
  }

  const next = json.data?.token;
  if (!next) throw new Error('会话初始化返回缺少 token');

  token = next;
  expiresAt = Number(json.data?.expires_at ?? 0);
  return token;
}

/** 取一个可用令牌；force=true 时强制重新签发（401 重试用） */
export async function acquireToken(force = false): Promise<string> {
  if (!force && hasUsableToken()) return token;
  if (pending) return pending;

  const existing = token !== '';
  pending = requestToken(existing).finally(() => {
    pending = null;
  });
  return pending;
}

function withToken(init: RequestInit, value: string): RequestInit {
  const headers = new Headers(init.headers);
  headers.set(TOKEN_HEADER, value);
  return { ...init, headers };
}

/** 带令牌的 fetch：401 时自动换一次令牌并重试一次 */
export async function authFetch(input: string, init: RequestInit = {}): Promise<Response> {
  const first = await acquireToken();
  const response = await fetch(input, withToken(init, first));
  if (response.status !== 401) return response;

  const refreshed = await acquireToken(true);
  return fetch(input, withToken(init, refreshed));
}

/** 测试/排障用：清空内存中的令牌 */
export function resetSessionToken(): void {
  token = '';
  expiresAt = 0;
  pending = null;
}
