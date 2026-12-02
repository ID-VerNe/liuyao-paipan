import { useState, useCallback } from 'react';
import type { DivinationResult } from '../types';
import { parseJsonLoose } from '../lib/parseJson';

export interface UseDivinationReturn {
  readonly result: DivinationResult | null;
  readonly loading: boolean;
  readonly error: string | null;
  readonly performDivination: (coins?: readonly number[]) => void;
  readonly restore: (result: DivinationResult, coins: readonly number[] | null) => void;
  readonly reset: () => void;
  readonly coins: readonly number[] | null;
}

const API_BASE = '';

function messageForError(err: unknown): string {
  if (err instanceof Error) {
    const status = err.message.match(/API 请求失败: (\d{3})/)?.[1];
    if (status === '502') return '服务暂时不可用（502）。请检查网络后重试，或先查看示例数据。';
    if (status) return `排盘服务返回 ${status}。请稍后重试，或先查看示例数据。`;
    if (err.message.includes('Failed to fetch')) return '无法连接排盘服务。请检查网络后重试，或先查看示例数据。';
    console.error('[divination]', err);
    return '排盘服务暂时不可用，请稍后重试，或先查看示例数据。';
  }
  return '未知错误，请稍后重试。';
}

export function useDivination(): UseDivinationReturn {
  const [result, setResult] = useState<DivinationResult | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [coins, setCoins] = useState<readonly number[] | null>(null);

  const performDivination = useCallback(async (coins?: readonly number[]) => {
    setLoading(true);
    setError(null);

    try {
      const url = `${API_BASE}/api.php`;
      const options: RequestInit = {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ coins: coins || 'random' }),
      };

      const response = await fetch(url, options);
      if (!response.ok) {
        throw new Error(`API 请求失败: ${response.status}`);
      }

      const text = await response.text();
      const data = parseJsonLoose<DivinationResult & { coins?: readonly number[]; error?: string }>(text);

      if (data.error) {
        throw new Error(data.error);
      }

      setResult(data as DivinationResult);
      if (data.coins) {
        setCoins(data.coins);
      }
    } catch (err) {
      // 重排失败不清空上一次成功结果；页面用非阻塞提示说明仍在显示旧盘。
      setError(messageForError(err));
    } finally {
      setLoading(false);
    }
  }, []);

  const reset = useCallback(() => {
    setResult(null);
    setError(null);
    setCoins(null);
    setLoading(false);
  }, []);

  const restore = useCallback((nextResult: DivinationResult, nextCoins: readonly number[] | null) => {
    setResult(nextResult);
    setCoins(nextCoins);
    setError(null);
    setLoading(false);
  }, []);

  return { result, loading, error, performDivination, restore, reset, coins };
}
