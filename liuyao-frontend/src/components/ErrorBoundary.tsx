import { Component, createRef, type ErrorInfo, type ReactNode } from 'react';
import HistoryDialog from './organisms/HistoryDialog';
import {
  clearHistory,
  readHistory,
  removeHistoryEntry,
  type HistoryEntry,
} from '../lib/history';

interface ErrorBoundaryProps {
  readonly children: ReactNode;
}

interface ErrorBoundaryState {
  readonly hasError: boolean;
  readonly historyOpen: boolean;
  readonly historyEntries: readonly HistoryEntry[];
}

export default class ErrorBoundary extends Component<ErrorBoundaryProps, ErrorBoundaryState> {
  state: ErrorBoundaryState = { hasError: false, historyOpen: false, historyEntries: [] };

  private readonly titleRef = createRef<HTMLHeadingElement>();

  static getDerivedStateFromError(): ErrorBoundaryState {
    return { hasError: true, historyOpen: false, historyEntries: [] };
  }

  componentDidCatch(error: Error, info: ErrorInfo): void {
    console.error('[render]', error, info.componentStack);
  }

  componentDidMount(): void {
    this.focusTitleIfNeeded(false);
  }

  componentDidUpdate(_prevProps: ErrorBoundaryProps, prevState: ErrorBoundaryState): void {
    this.focusTitleIfNeeded(prevState.hasError);
  }

  private focusTitleIfNeeded(prevHasError: boolean): void {
    if (!prevHasError && this.state.hasError) {
      this.titleRef.current?.focus();
    }
  }

  private handleBack = (): void => {
    this.setState({ hasError: false, historyOpen: false });
  };

  private openHistory = (): void => {
    this.setState({ historyEntries: readHistory(), historyOpen: true });
  };

  private closeHistory = (): void => {
    this.setState({ historyOpen: false });
  };

  private handleRemoveHistory = (id: string): void => {
    this.setState({ historyEntries: removeHistoryEntry(id) });
  };

  private handleClearHistory = (): void => {
    clearHistory();
    this.setState({ historyEntries: [] });
  };

  render() {
    if (!this.state.hasError) return this.props.children;

    return (
      <main
        id="main"
        role="alert"
        className="mx-auto flex min-h-screen max-w-[960px] flex-col items-center justify-center px-4 py-16 text-center"
      >
        <p className="font-label text-xs font-semibold uppercase tracking-[0.18em] text-primary">六爻排盘</p>
        <h1
          ref={this.titleRef}
          tabIndex={-1}
          className="mt-4 font-headline text-3xl font-black text-primary outline-none sm:text-4xl"
        >
          页面暂时出了点问题
        </h1>
        <p className="mt-4 max-w-md text-sm leading-7 text-text-secondary">
          排盘历史仍保存在本机；可先查看历史清单，返回排盘后再恢复对应盘。如果问题持续，再重新加载页面。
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
          <button
            type="button"
            onClick={this.openHistory}
            className="min-h-11 rounded-full border border-border px-6 py-3 text-sm font-semibold text-text-secondary transition-colors hover:border-primary hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          >
            查看排盘历史
          </button>
        </div>
        <HistoryDialog
          open={this.state.historyOpen}
          entries={this.state.historyEntries}
          readOnly
          onClose={this.closeHistory}
          onRemove={this.handleRemoveHistory}
          onClear={this.handleClearHistory}
        />
      </main>
    );
  }
}
