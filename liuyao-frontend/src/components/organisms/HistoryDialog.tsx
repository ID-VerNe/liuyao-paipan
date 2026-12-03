import Dialog from '../atoms/Dialog';
import type { HistoryEntry } from '../../lib/history';

export interface HistoryDialogProps {
  readonly open: boolean;
  readonly entries: readonly HistoryEntry[];
  readonly onClose: () => void;
  readonly onRestore?: (entry: HistoryEntry) => void;
  readonly onRemove: (id: string) => void;
  readonly onClear: () => void;
  /** 只读模式：隐藏恢复动作，保留删除/清空/关闭；用于 ErrorBoundary 兜底页。 */
  readonly readOnly?: boolean;
}

export default function HistoryDialog({
  open,
  entries,
  onClose,
  onRestore,
  onRemove,
  onClear,
  readOnly = false,
}: HistoryDialogProps) {
  return (
    <Dialog
      open={open}
      title="排盘历史"
      onClose={onClose}
      footer={entries.length > 0 ? (
        <div className="flex items-center justify-between gap-3">
          <p className="text-xs text-text-muted">只保存在本浏览器，最多 20 条</p>
          <button
            type="button"
            onClick={() => {
              if (window.confirm('清空全部排盘历史？此操作不可撤销。')) onClear();
            }}
            className="min-h-11 rounded-full px-3 text-xs font-semibold text-text-secondary underline-offset-4 hover:text-primary hover:underline"
          >
            清空历史
          </button>
        </div>
      ) : undefined}
    >
      {readOnly && (
        <p className="mb-3 rounded-card border border-border bg-background/40 px-3 py-2 text-xs leading-6 text-text-secondary">
          历史仅保存在本浏览器；请先返回排盘，再在页头「排盘历史」中恢复对应盘。
        </p>
      )}
      {entries.length === 0 ? (
        <p className="rounded-card border border-border bg-background/40 px-4 py-5 text-center text-sm text-text-secondary">
          还没有排盘历史。起卦成功后，这张盘会自动保存在这里。
        </p>
      ) : (
        <ul className="space-y-2">
          {entries.map((entry) => (
            <li key={entry.id} className="rounded-card border border-border/70 bg-background/40 p-3">
              <div className="flex items-start justify-between gap-2">
                {readOnly ? (
                  <div className="min-w-0 flex-1">
                    <p className="break-words text-sm font-semibold leading-6 text-text">{entry.question}</p>
                    <p className="mt-1 text-xs text-text-secondary">
                      {entry.result.bengua.name} → {entry.result.biangua.name} · {entry.result.time}
                    </p>
                  </div>
                ) : (
                  <button
                    type="button"
                    onClick={() => onRestore?.(entry)}
                    className="min-w-0 flex-1 rounded-lg text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                  >
                    <p className="break-words text-sm font-semibold leading-6 text-text">{entry.question}</p>
                    <p className="mt-1 text-xs text-text-secondary">
                      {entry.result.bengua.name} → {entry.result.biangua.name} · {entry.result.time}
                    </p>
                  </button>
                )}
                <button
                  type="button"
                  onClick={() => onRemove(entry.id)}
                  aria-label={`删除“${entry.question}”这条历史`}
                  className="min-h-11 shrink-0 rounded-full px-2 text-xs text-text-muted underline-offset-4 hover:text-primary hover:underline"
                >
                  删除
                </button>
              </div>
            </li>
          ))}
        </ul>
      )}
    </Dialog>
  );
}
