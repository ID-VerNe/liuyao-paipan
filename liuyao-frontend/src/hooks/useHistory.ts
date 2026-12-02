import { useCallback, useState } from 'react';
import type { DivinationResult } from '../types';
import {
  addHistoryEntry,
  clearHistory,
  readHistory,
  removeHistoryEntry,
} from '../lib/history';
import type { HistoryEntry } from '../lib/history';

export interface UseHistoryReturn {
  readonly entries: readonly HistoryEntry[];
  readonly add: (question: string, result: DivinationResult, coins: readonly number[] | null) => void;
  readonly remove: (id: string) => void;
  readonly clear: () => void;
}

export function useHistory(): UseHistoryReturn {
  const [entries, setEntries] = useState<readonly HistoryEntry[]>(() => readHistory());

  const add = useCallback((question: string, result: DivinationResult, coins: readonly number[] | null) => {
    setEntries(addHistoryEntry({ question, result, coins }));
  }, []);

  const remove = useCallback((id: string) => {
    setEntries(removeHistoryEntry(id));
  }, []);

  const clear = useCallback(() => {
    clearHistory();
    setEntries([]);
  }, []);

  return { entries, add, remove, clear };
}
