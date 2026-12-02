import { useEffect, useId, useRef } from 'react';
import type { ReactNode } from 'react';
import Icon from './Icon';

export interface DialogProps {
  readonly open: boolean;
  readonly title: string;
  readonly onClose: () => void;
  readonly children: ReactNode;
  readonly footer?: ReactNode;
}

/**
 * 原生 dialog：showModal 会隔离背景焦点；Escape 由浏览器处理。
 * 关闭时让父级状态同步，避免残留 aria-modal 语义。
 */
export default function Dialog({ open, title, onClose, children, footer }: DialogProps) {
  const ref = useRef<HTMLDialogElement>(null);
  const titleId = useId();

  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    if (open && !el.open) el.showModal();
    if (!open && el.open) el.close();
  }, [open]);

  return (
    <dialog
      ref={ref}
      role="dialog"
      aria-modal={open ? 'true' : undefined}
      aria-labelledby={titleId}
      onClose={onClose}
      onClick={(event) => {
        if (event.target === event.currentTarget) onClose();
      }}
      className="m-auto w-[min(92vw,42rem)] max-h-[85vh] overflow-hidden rounded-2xl border border-border bg-card p-0 text-text shadow-xl backdrop:bg-black/40"
    >
      <div className="flex items-start justify-between gap-3 border-b border-border px-4 py-3 sm:px-5">
        <h2 id={titleId} className="font-headline text-lg font-black tracking-wide text-primary">{title}</h2>
        <button
          type="button"
          onClick={onClose}
          aria-label="关闭"
          className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-text-secondary transition-colors hover:bg-background hover:text-primary"
        >
          <Icon name="close" size={18} />
        </button>
      </div>
      <div className="max-h-[65vh] overflow-y-auto px-4 py-4 pb-6 text-sm leading-7 text-text-secondary sm:px-5 sm:pb-7">
        {children}
      </div>
      {footer && <div className="border-t border-border px-4 py-3 sm:px-5">{footer}</div>}
    </dialog>
  );
}
