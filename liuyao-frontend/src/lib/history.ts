import type { DivinationResult } from '../types';

export interface HistoryEntry {
  readonly id: string;
  readonly question: string;
  readonly result: DivinationResult;
  readonly coins: readonly number[] | null;
  readonly savedAt: number;
}

const STORAGE_KEY = 'liuyao:history:v1';
const MAX_ENTRIES = 20;

function hasResult(value: unknown): value is DivinationResult {
  if (!value || typeof value !== 'object') return false;
  const result = value as Partial<DivinationResult>;
  return typeof result.time === 'string'
    && typeof result.ganzhi === 'string'
    && Boolean(result.bengua && typeof result.bengua === 'object')
    && Boolean(result.biangua && typeof result.biangua === 'object')
    && Array.isArray(result.yaos);
}

function randomIdSuffix(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID().slice(0, 8);
  }
  return Math.random().toString(36).slice(2, 10);
}

export function makeHistoryId(question: string, result: DivinationResult): string {
  return `${result.time}|${result.bengua.name}|${result.biangua.name}|${question}|${randomIdSuffix()}`;
}

export function readHistory(): HistoryEntry[] {
  try {
    const raw = window.localStorage.getItem(STORAGE_KEY);
    if (!raw) return [];
    const list: unknown = JSON.parse(raw);
    if (!Array.isArray(list)) return [];
    const entries = list
      .filter((entry): entry is HistoryEntry => {
        if (!entry || typeof entry !== 'object') return false;
        const item = entry as Partial<HistoryEntry>;
        return typeof item.id === 'string'
          && typeof item.question === 'string'
          && typeof item.savedAt === 'number'
          && hasResult(item.result);
      })
      .slice(0, MAX_ENTRIES);
    if (entries.length !== list.length) persist(entries);
    return entries;
  } catch {
    return [];
  }
}

function persist(list: HistoryEntry[]): void {
  try {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(list.slice(0, MAX_ENTRIES)));
  } catch {
    // 隐私模式或存储满时静默降级：当前会话仍可继续使用内存列表。
  }
}

export function addHistoryEntry(entry: Omit<HistoryEntry, 'id' | 'savedAt'>): HistoryEntry[] {
  const id = makeHistoryId(entry.question, entry.result);
  const next: HistoryEntry[] = [
    { ...entry, id, savedAt: Date.now() },
    ...readHistory().filter((item) => item.id !== id),
  ].slice(0, MAX_ENTRIES);
  persist(next);
  return next;
}

export function removeHistoryEntry(id: string): HistoryEntry[] {
  const next = readHistory().filter((item) => item.id !== id);
  persist(next);
  return next;
}

export function clearHistory(): void {
  try {
    window.localStorage.removeItem(STORAGE_KEY);
  } catch {
    // ignore
  }
}
