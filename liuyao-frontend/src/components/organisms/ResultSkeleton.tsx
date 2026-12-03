export interface ResultSkeletonProps {
  readonly waitSeconds?: number;
}

/**
 * 骨架占位高度对齐真实结果（实测见 B 组计划测量表）：
 * - 390×844：TimeInfo 171 / 卦卡 282·284 / 六爻表 1043（六张卡片）
 * - 1440×900：TimeInfo 94 / 卦卡 304·304 / 六爻表 360（桌面表格）
 * 骨架整体仍 aria-hidden，语义 status 文案与 aria-live=off 不变。
 */
export default function ResultSkeleton({ waitSeconds = 0 }: ResultSkeletonProps) {
  return (
    <div className="space-y-6">
      {/* role=status 仅作语义锚点；实际加载播报由 HomePage 的单一 sr-only live region 承担。 */}
      <p role="status" aria-live="off" className="text-center text-sm text-text-secondary">
        <span>正在排盘，请稍候。</span>
        {waitSeconds >= 3 && <span aria-hidden="true"> 已等待 {waitSeconds} 秒。</span>}
      </p>
      <div aria-hidden="true" className="space-y-6">
        {/* TimeInfo 卡 */}
        <div className="grid min-h-[171px] grid-cols-2 gap-4 rounded-card border border-border bg-card p-5 shadow-card max-[359px]:grid-cols-1 sm:p-6 md:min-h-[94px] lg:grid-cols-4">
          {[0, 1, 2, 3].map((item) => (
            <div key={item} className="space-y-2">
              <div className="h-3 w-16 animate-pulse rounded bg-border/60 motion-reduce:animate-none" />
              <div className="h-5 w-28 animate-pulse rounded bg-border/45 motion-reduce:animate-none" />
            </div>
          ))}
        </div>
        {/* 两张 HexagramCard */}
        <div className="grid grid-cols-1 gap-4 min-[600px]:grid-cols-2 md:gap-6">
          {[0, 1].map((item) => (
            <div
              key={item}
              className="flex min-h-[283px] animate-pulse flex-col items-center space-y-4 rounded-card border border-border bg-card/70 p-6 sm:p-8 motion-reduce:animate-none md:min-h-[304px]"
            >
              <div className="h-5 w-14 rounded-full bg-border/60" />
              <div className="h-7 w-24 rounded bg-border/45" />
              <div className="h-24 w-24 rounded bg-border/45" />
              <div className="h-4 w-32 rounded bg-border/45" />
            </div>
          ))}
        </div>
        {/* YaoTable：手机六张卡片 / 桌面表格 */}
        <div className="overflow-hidden rounded-card border border-border bg-card/70 shadow-card">
          <div className="space-y-3 p-4 md:hidden">
            <div className="flex items-center justify-between border-b border-border px-1 py-3">
              <div className="h-4 w-20 animate-pulse rounded bg-border/60 motion-reduce:animate-none" />
              <div className="h-3 w-8 animate-pulse rounded bg-border/45 motion-reduce:animate-none" />
            </div>
            {[0, 1, 2, 3, 4, 5].map((item) => (
              <div key={item} className="h-[149px] animate-pulse rounded-card border border-border bg-card motion-reduce:animate-none" />
            ))}
          </div>
          <div className="hidden h-[360px] animate-pulse md:block motion-reduce:animate-none" />
        </div>
      </div>
    </div>
  );
}
