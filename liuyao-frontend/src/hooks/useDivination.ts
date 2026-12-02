import { useState, useCallback } from 'react';
import type { DivinationResult } from '../types';
import { parseJsonLoose } from '../lib/parseJson';

export interface UseDivinationReturn {
  readonly result: DivinationResult | null;
  readonly loading: boolean;
  readonly error: string | null;
  readonly performDivination: (coins?: readonly number[]) => void;
  readonly coins: readonly number[] | null;
}

const API_BASE = '';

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
      const message = err instanceof Error ? err.message : '未知错误';
      setError(message);
      setResult(null);
    } finally {
      setLoading(false);
    }
  }, []);

  return { result, loading, error, performDivination, coins };
}