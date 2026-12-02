export interface ResultSkeletonProps {
  readonly waitSeconds?: number;
}

export default function ResultSkeleton({ waitSeconds = 0 }: ResultSkeletonProps) {
  return (
    <div className="space-y-6">
      {/* role=status 仅作语义锚点；实际加载播报由 HomePage 的单一 sr-only live region 承担。 */}
      <p role="status" aria-live="off" className="text-center text-sm text-text-secondary">
        <span>正在排盘，请稍候。</span>
        {waitSeconds >= 3 && <span aria-hidden="true"> 已等待 {waitSeconds} 秒。</span>}
      </p>
      <div aria-hidden="true" className="space-y-6">
        <div className="grid grid-cols-2 gap-4 rounded-card border border-border bg-card p-5 shadow-card max-[359px]:grid-cols-1 sm:p-6">
          {[0, 1, 2, 3].map((item) => (
            <div key={item} className="space-y-2">
              <div className="h-3 w-16 animate-pulse rounded bg-border/60 motion-reduce:animate-none" />
              <div className="h-5 w-28 animate-pulse rounded bg-border/45 motion-reduce:animate-none" />
            </div>
          ))}
        </div>
        <div className="grid grid-cols-1 gap-4 min-[600px]:grid-cols-2 md:gap-6">
          {[0, 1].map((item) => (
            <div key={item} className="h-64 animate-pulse rounded-card border border-border bg-card/70 motion-reduce:animate-none" />
          ))}
        </div>
        <div className="h-80 animate-pulse rounded-card border border-border bg-card/70 motion-reduce:animate-none" />
      </div>
    </div>
  );
}
