import { Component, type ErrorInfo, type ReactNode } from 'react';

interface ErrorBoundaryProps {
  readonly children: ReactNode;
}

interface ErrorBoundaryState {
  readonly hasError: boolean;
}

export default class ErrorBoundary extends Component<ErrorBoundaryProps, ErrorBoundaryState> {
  state: ErrorBoundaryState = { hasError: false };

  static getDerivedStateFromError(): ErrorBoundaryState {
    return { hasError: true };
  }

  componentDidCatch(error: Error, info: ErrorInfo): void {
    console.error('[render]', error, info.componentStack);
  }

  private handleBack = (): void => {
    this.setState({ hasError: false });
  };

  render() {
    if (!this.state.hasError) return this.props.children;

    return (
      <main id="main" className="mx-auto flex min-h-screen max-w-[960px] flex-col items-center justify-center px-4 py-16 text-center">
        <p className="font-label text-xs font-semibold uppercase tracking-[0.18em] text-primary">六爻排盘</p>
        <h1 className="mt-4 font-headline text-3xl font-black text-primary sm:text-4xl">页面暂时出了点问题</h1>
        <p className="mt-4 max-w-md text-sm leading-7 text-text-secondary">
          排盘数据仍保存在本机，不会因为这次渲染错误被清空。你可以先返回排盘；如果问题持续，再重新加载页面。
        </p>
        <div className="mt-8 flex w-full flex-col justify-center gap-3 sm:flex-row">
          <button
            type="button"
            onClick={this.handleBack}
            className="min-h-11 rounded-full bg-primary px-6 py-3 text-sm font-semibold text-white shadow-action transition-colors hover:bg-primary-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          >
            返回排盘
          </button>
          <button
            type="button"
            onClick={() => window.location.reload()}
            className="min-h-11 rounded-full border border-border px-6 py-3 text-sm font-semibold text-text-secondary transition-colors hover:border-primary hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          >
            重新加载
          </button>
        </div>
      </main>
    );
  }
}
