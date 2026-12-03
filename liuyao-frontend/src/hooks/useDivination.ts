import { useState, useCallback, useEffect, useRef } from 'react';
import type { DivinationResult } from '../types';
import { parseJsonLoose } from '../lib/parseJson';

export interface UseDivinationReturn {
  readonly result: DivinationResult | null;
  readonly loading: boolean;
  readonly error: string | null;
  readonly revision: number;
  /** 请求代次：每次 performDivination 发出瞬间自增，供等待秒数按代次重置。 */
  readonly generation: number;
  readonly performDivination: (coins?: readonly number[]) => void;
  readonly restore: (result: DivinationResult, coins: readonly number[] | null) => void;
  readonly reset: () => void;
  readonly coins: readonly number[] | null;
}

const API_BASE = '';
const REQUEST_TIMEOUT_MS = 30_000;
export const REQUEST_TIMEOUT_MESSAGE = '排盘请求超时（30 秒）。请检查网络后重试。';

export function messageForError(err: unknown): string {
  if (err instanceof Error) {
    const status = err.message.match(/API 请求失败: (\d{3})/)?.[1];
    if (status === '502') return '服务暂时不可用（502）。请检查网络后重试。';
    if (status) return `排盘服务返回 ${status}。请稍后重试。`;
    if (err.message.includes('Failed to fetch')) return '无法连接排盘服务。请检查网络后重试。';
    console.error('[divination]', err);
    return '排盘服务暂时不可用，请稍后重试。';
  }
  return '未知错误，请稍后重试。';
}

export function useDivination(): UseDivinationReturn {
  const [result, setResult] = useState<DivinationResult | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [coins, setCoins] = useState<readonly number[] | null>(null);
  const [revision, setRevision] = useState(0);
  const [generation, setGeneration] = useState(0);
  const requestIdRef = useRef(0);
  const abortRef = useRef<AbortController | null>(null);
  const timeoutRef = useRef<number | null>(null);
  const timedOutRef = useRef(false);

  const clearRequestTimeout = useCallback(() => {
    if (timeoutRef.current !== null) {
      window.clearTimeout(timeoutRef.current);
      timeoutRef.current = null;
    }
  }, []);

  const cancelPending = useCallback(() => {
    requestIdRef.current += 1;
    clearRequestTimeout();
    abortRef.current?.abort();
    abortRef.current = null;
  }, [clearRequestTimeout]);

  useEffect(() => () => {
    requestIdRef.current += 1;
    clearRequestTimeout();
    abortRef.current?.abort();
    abortRef.current = null;
  }, [clearRequestTimeout]);

  const performDivination = useCallback(async (coins?: readonly number[]) => {
    const requestId = requestIdRef.current + 1;
    requestIdRef.current = requestId;
    setGeneration((value) => value + 1);
    clearRequestTimeout();
    abortRef.current?.abort();
    const controller = new AbortController();
    abortRef.current = controller;
    timedOutRef.current = false;
    const timeoutId = window.setTimeout(() => {
      timedOutRef.current = true;
      controller.abort();
    }, REQUEST_TIMEOUT_MS);
    timeoutRef.current = timeoutId;

    setLoading(true);
    setError(null);

    try {
      const url = `${API_BASE}/api.php`;
      const options: RequestInit = {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ coins: coins || 'random' }),
        signal: controller.signal,
      };

      const response = await fetch(url, options);
      if (requestId !== requestIdRef.current) return;
      if (!response.ok) {
        throw new Error(`API 请求失败: ${response.status}`);
      }

      const text = await response.text();
      if (requestId !== requestIdRef.current) return;
      const data = parseJsonLoose<DivinationResult & { coins?: readonly number[]; error?: string }>(text);
      if (requestId !== requestIdRef.current) return;

      if (data.error) {
        throw new Error(data.error);
      }

      setResult(data as DivinationResult);
      setRevision((value) => value + 1);
      if (data.coins) {
        setCoins(data.coins);
      }
    } catch (err) {
      if (requestId !== requestIdRef.current) return;
      if (controller.signal.aborted) {
        // 仅真正的 30s 超时才出超时文案；被新请求取代 / 卸载 / reset 的中止不报错。
        if (timedOutRef.current) setError(REQUEST_TIMEOUT_MESSAGE);
        return;
      }
      // 重排失败不清空上一次成功结果；页面用非阻塞提示说明仍在显示旧盘。
      setError(messageForError(err));
    } finally {
      window.clearTimeout(timeoutId);
      if (timeoutRef.current === timeoutId) timeoutRef.current = null;
      if (requestId === requestIdRef.current) {
        setLoading(false);
        abortRef.current = null;
      }
    }
  }, [clearRequestTimeout]);

  const reset = useCallback(() => {
    cancelPending();
    setResult(null);
    setError(null);
    setCoins(null);
    setLoading(false);
    setRevision((value) => value + 1);
  }, [cancelPending]);

  const restore = useCallback((nextResult: DivinationResult, nextCoins: readonly number[] | null) => {
    cancelPending();
    setResult(nextResult);
    setCoins(nextCoins);
    setError(null);
    setLoading(false);
    setRevision((value) => value + 1);
  }, [cancelPending]);

  return { result, loading, error, revision, generation, performDivination, restore, reset, coins };
}

