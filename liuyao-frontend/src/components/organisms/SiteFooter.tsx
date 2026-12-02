export interface SiteFooterProps {
  readonly onPrivacy: () => void;
  readonly onAbout: () => void;
}

const LINK_CLASS = 'inline-flex min-h-11 items-center justify-center rounded-full px-2 text-xs text-text-secondary underline-offset-4 transition-colors hover:text-primary hover:underline';

export default function SiteFooter({ onPrivacy, onAbout }: SiteFooterProps) {
  return (
    <footer className="mt-10 border-t border-border/70 bg-background pb-[env(safe-area-inset-bottom)]">
      <div className="mx-auto max-w-[960px] space-y-3 px-4 py-6 text-center sm:py-8">
        <p className="font-headline text-sm font-black tracking-wide text-primary">六爻排盘</p>
        <p className="text-xs leading-6 text-text-secondary">
          基于京氏易传与增删卜易纳甲体系 · 传统文化学习与决策参考
        </p>
        <div className="flex flex-wrap items-center justify-center gap-1">
          <button type="button" onClick={onPrivacy} className={LINK_CLASS}>隐私说明</button>
          <span className="text-text-muted" aria-hidden="true">·</span>
          <button type="button" onClick={onAbout} className={LINK_CLASS}>关于</button>
          <span className="text-text-muted" aria-hidden="true">·</span>
          <a
            href="https://github.com/ID-VerNe/liuyao-paipan/issues"
            target="_blank"
            rel="noreferrer"
            className={LINK_CLASS}
          >
            联系支持
          </a>
        </div>
        <p className="text-[11px] text-text-muted">© 2026 六爻排盘 · 不构成医疗、法律、投资或人身安全建议</p>
      </div>
    </footer>
  );
}
