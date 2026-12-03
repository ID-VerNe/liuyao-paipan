import Icon from '../atoms/Icon';

const BUSY_REASON_ID = 'result-actions-busy-reason';
const BUSY_REASON = '正在重新排盘，完成前操作暂不可用。';

export interface ResultActionsProps {
  readonly canCopy: boolean;
  readonly canShare: boolean;
  readonly copied: boolean;
  readonly shareState: 'idle' | 'copied' | 'failed';
  readonly loading: boolean;
  readonly copyHint?: string;
  readonly onCopy: () => void;
  readonly onShare: () => void;
  readonly onRecast: () => void;
}

export default function ResultActions({
  canCopy,
  canShare,
  copied,
  shareState,
  loading,
  copyHint = '排盘完成后可复制排盘与问题',
  onCopy,
  onShare,
  onRecast,
}: ResultActionsProps) {
  return (
    <section
      id="copy"
      aria-label="结果操作"
      className="scroll-mt-24 rounded-card border border-border bg-card px-4 py-4 shadow-card sm:px-5"
    >
      <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
        {loading && <p id={BUSY_REASON_ID} className="sr-only">{BUSY_REASON}</p>}
        {canCopy && (
          <button
            type="button"
            onClick={onCopy}
            disabled={loading}
            title={loading ? BUSY_REASON : '包含排盘与已锁定问题；解卦完成后会追加完整解卦稿'}
            aria-describedby={loading ? BUSY_REASON_ID : undefined}
            className="flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 whitespace-nowrap rounded-full bg-primary px-6 py-3 text-sm font-semibold text-white shadow-action transition-colors hover:bg-primary-hover active:scale-[0.98] motion-reduce:transform-none disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
          >
            <Icon name={copied ? 'check' : 'copy'} size={16} />
            {copied ? '已复制' : '复制全部'}
          </button>
        )}
        {canShare && (
          <button
            type="button"
            onClick={onShare}
            disabled={loading}
            title={loading ? BUSY_REASON : undefined}
            aria-describedby={loading ? BUSY_REASON_ID : undefined}
            className="flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 whitespace-nowrap rounded-full border border-border px-6 py-3 text-sm font-semibold text-text-secondary transition-colors hover:border-primary hover:text-primary disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
          >
            <Icon name="share" size={16} />
            {shareState === 'copied'
              ? '已复制'
              : shareState === 'failed'
                ? '分享失败'
                : '分享文案'}
          </button>
        )}
        <button
          type="button"
          onClick={onRecast}
          disabled={loading}
          title={loading ? BUSY_REASON : undefined}
          aria-describedby={loading ? BUSY_REASON_ID : undefined}
          className="flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 whitespace-nowrap rounded-full border border-primary px-6 py-3 text-sm font-semibold text-primary transition-colors hover:bg-primary hover:text-white disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
        >
          <Icon name="refresh" size={16} />
          重新排盘
        </button>
        {!canCopy && (
          <p className="text-xs leading-6 text-text-muted sm:ml-auto">
            {copyHint}
          </p>
        )}
      </div>
    </section>
  );
}
