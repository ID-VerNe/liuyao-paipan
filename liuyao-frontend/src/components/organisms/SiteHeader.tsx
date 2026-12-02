export interface SiteHeaderProps {
  readonly hasChart: boolean;
  readonly hasQuestion: boolean;
  readonly onHistory: () => void;
  readonly onGlossary: () => void;
}

const LINK_CLASS = 'flex min-h-11 items-center rounded-full px-2 text-xs font-semibold text-text-secondary transition-colors hover:bg-card hover:text-primary sm:px-3';

export default function SiteHeader({ hasChart, hasQuestion, onHistory, onGlossary }: SiteHeaderProps) {
  return (
    <header className="border-b border-border/70 bg-background/90 pt-[env(safe-area-inset-top)]">
      <div className="mx-auto flex max-w-[960px] flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-2 sm:py-3">
        <a href="#main" className="flex min-h-11 items-center gap-2 rounded-full text-text no-underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40">
          <span className="flex h-7 w-7 items-center justify-center rounded-full border border-primary/30 bg-card font-headline text-sm font-black text-primary">
            易
          </span>
          <span className="font-headline text-base font-black tracking-wide text-primary">六爻排盘</span>
        </a>

        <nav aria-label="站内导航" className="flex flex-wrap items-center gap-0.5">
          <a href={hasQuestion ? '#divination' : '#main'} className={LINK_CLASS}>问事</a>
          {hasChart && <a href="#chart" className={LINK_CLASS}>排盘</a>}
          {hasChart && <a href="#ai" className={LINK_CLASS}>解卦</a>}
          <button type="button" onClick={onHistory} className={LINK_CLASS}>排盘历史</button>
          <button type="button" onClick={onGlossary} className={LINK_CLASS}>名词解释</button>
        </nav>
      </div>
    </header>
  );
}
