import { useEffect, useRef, useState, useCallback } from 'react';
import type { DivinationResult } from '../../types';
import type { InterpretStatus } from '../../types/agent';
import { mockResult } from '../../data/mockData';
import { useDivination } from '../../hooks/useDivination';
import { useHistory } from '../../hooks/useHistory';
import type { HistoryEntry } from '../../lib/history';
import { copyText } from '../../lib/clipboard';
import TimeInfo from '../molecules/TimeInfo';
import HexagramCard from '../molecules/HexagramCard';
import YaoTable from '../molecules/YaoTable';
import FeatureCard from '../molecules/FeatureCard';
import InterpretPanel from './InterpretPanel';
import DivinationSetup from './DivinationSetup';
import SiteHeader from './SiteHeader';
import SiteFooter from './SiteFooter';
import HistoryDialog from './HistoryDialog';
import { AboutDialog, GlossaryDialog, PrivacyDialog } from './InfoDialogs';
import Icon from '../atoms/Icon';

export interface HomePageProps {
  readonly result?: DivinationResult;
}

function valueLabel(value: number): string {
  if (value === 6) return '老阴·动';
  if (value === 7) return '少阳';
  if (value === 8) return '少阴';
  return '老阳·动';
}

export default function HomePage({ result: propResult }: HomePageProps) {
  const { result: apiResult, loading, error, performDivination, restore, reset, coins } = useDivination();
  const { entries: historyEntries, add: addHistory, remove: removeHistory, clear: clearHistory } = useHistory();
  const [copied, setCopied] = useState(false);
  const [shareState, setShareState] = useState<'idle' | 'copied' | 'failed'>('idle');
  const [useFallback, setUseFallback] = useState(false);
  const [question, setQuestion] = useState('');
  const [lockedQuestion, setLockedQuestion] = useState('');
  const [interpretMarkdown, setInterpretMarkdown] = useState('');
  const [interpretStatus, setInterpretStatus] = useState<InterpretStatus>('idle');
  const [dialog, setDialog] = useState<'history' | 'privacy' | 'glossary' | 'about' | null>(null);
  const [restoreVersion, setRestoreVersion] = useState(0);
  const lastSavedRef = useRef('');

  // Fallback to mock data if the API fails and the user chooses to view an example.
  const effectiveResult = useFallback ? propResult ?? mockResult : apiResult;

  // A new chart invalidates the previous interpretation.
  useEffect(() => {
    setInterpretMarkdown('');
    setInterpretStatus('idle');
  }, [effectiveResult?.time]);

  // 起卦成功后自动留一份本地历史；示例盘与无问题盘不写入。
  useEffect(() => {
    if (!effectiveResult || useFallback) return;
    const q = (lockedQuestion || question).trim();
    if (!q) return;
    const key = `${effectiveResult.time}|${effectiveResult.bengua.name}|${effectiveResult.biangua.name}|${q}`;
    if (lastSavedRef.current === key) return;
    lastSavedRef.current = key;
    addHistory(q, effectiveResult, coins);
  }, [effectiveResult, useFallback, lockedQuestion, question, coins, addHistory]);

  const handleCopy = useCallback(() => {
    if (!effectiveResult || useFallback) return;

    const lines: string[] = [];
    lines.push('# 排盘');
    lines.push('');
    lines.push(`**起卦时间**: ${effectiveResult.time}`);
    lines.push(`**干支**: ${effectiveResult.ganzhi}`);
    lines.push(`**旬空**: ${effectiveResult.xunkong}`);
    lines.push('');
    lines.push(`## 本卦: ${effectiveResult.bengua.name} (${effectiveResult.bengua.upperSymbol}${effectiveResult.bengua.lowerSymbol})`);
    lines.push(`${effectiveResult.bengua.gongwei} (${effectiveResult.bengua.wuxing})`);
    lines.push(`## 变卦: ${effectiveResult.biangua.name} (${effectiveResult.biangua.upperSymbol}${effectiveResult.biangua.lowerSymbol})`);
    lines.push(`${effectiveResult.biangua.gongwei} (${effectiveResult.biangua.wuxing})`);
    lines.push('');
    if (coins && coins.length === 6) {
      lines.push('## 起卦记录');
      lines.push('');
      lines.push(coins.map((value, index) => `${['初爻', '二爻', '三爻', '四爻', '五爻', '六爻'][index]} ${valueLabel(value)}`).join('；'));
      lines.push('');
    }
    lines.push('## 六爻详情');
    lines.push('| 爻位 | 世应 | 动静 | 爻象 | 六神 | 地支 | 五行 | 六亲 | 自坐长生 | 伏神 |');
    lines.push('|------|------|------|------|------|------|------|------|----------|------|');
    for (const yao of effectiveResult.yaos) {
      const dong = yao.isMoving ? '动' : '静';
      lines.push(`| ${yao.position} | ${yao.shiYing} | ${dong} | ${yao.symbol} | ${yao.animal} | ${yao.dizhi} | ${yao.wuxing} | ${yao.liuqin} | ${yao.shiErGong} | ${yao.fushen} |`);
    }
    lines.push('');

    if (effectiveResult.yueGuaShen) {
      lines.push(`**月卦身**: ${effectiveResult.yueGuaShen}`);
    }
    if (effectiveResult.fushen) {
      lines.push(`**伏神**: ${effectiveResult.fushen}`);
    }
    if (effectiveResult.fanfuYin) {
      lines.push(`**反吟伏吟**: ${effectiveResult.fanfuYin}`);
    }
    if (effectiveResult.sanhe) {
      lines.push(`**三合局**: ${effectiveResult.sanhe}`);
    }

    // Only append a completed reading; partial drafts stay out of the copy.
    if (interpretStatus === 'done' && interpretMarkdown.trim()) {
      lines.push('');
      lines.push('# 问题');
      lines.push('');
      lines.push(lockedQuestion.trim() || question.trim() || '（未填写）');
      lines.push('');
      lines.push('# 解卦');
      lines.push('');
      lines.push(interpretMarkdown.trim());
    }

    const markdown = lines.join('\n');

    void copyText(markdown).then(() => {
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    }).catch(() => {
      setCopied(false);
    });
  }, [effectiveResult, lockedQuestion, question, coins, interpretMarkdown, interpretStatus, useFallback]);

  const handleShare = useCallback(async () => {
    if (!effectiveResult || useFallback) return;
    const q = lockedQuestion.trim() || question.trim() || '（未填写问题）';
    const lines = [
      `【六爻排盘】${q}`,
      `${effectiveResult.time} · ${effectiveResult.ganzhi}`,
      `${effectiveResult.bengua.name}（${effectiveResult.bengua.gongwei}） → ${effectiveResult.biangua.name}（${effectiveResult.biangua.gongwei}）`,
      `旬空：${effectiveResult.xunkong}`,
    ];
    if (coins && coins.length === 6) {
      lines.push(`起卦记录：${coins.map((value, index) => `${['初', '二', '三', '四', '五', '上'][index]} ${valueLabel(value)}`).join('；')}`);
    }
    lines.push(`站点：${window.location.origin}`);
    const text = lines.join('\n');

    try {
      await copyText(text);
      setShareState('copied');
    } catch {
      setShareState('failed');
    }
    setTimeout(() => setShareState('idle'), 2000);
  }, [coins, effectiveResult, lockedQuestion, question, useFallback]);

  const handleCast = useCallback((nextCoins?: readonly number[]) => {
    const q = question.trim();
    if (!q) return;
    setLockedQuestion(q);
    setUseFallback(false);
    setCopied(false);
    setShareState('idle');
    setInterpretMarkdown('');
    setInterpretStatus('idle');
    performDivination(nextCoins);
  }, [performDivination, question]);

  const handleEditQuestion = useCallback(() => {
    setUseFallback(false);
    setLockedQuestion('');
    setCopied(false);
    setShareState('idle');
    setInterpretMarkdown('');
    setInterpretStatus('idle');
    setDialog(null);
    reset();
  }, [reset]);

  const handleRestoreHistory = useCallback((entry: HistoryEntry) => {
    setUseFallback(false);
    setQuestion(entry.question);
    setLockedQuestion(entry.question);
    setCopied(false);
    setShareState('idle');
    setInterpretMarkdown('');
    setInterpretStatus('idle');
    setDialog(null);
    setRestoreVersion((value) => value + 1);
    restore(entry.result, entry.coins);
  }, [restore]);

  const handleRetry = useCallback(() => {
    setUseFallback(false);
    if (!effectiveResult && question.trim()) setLockedQuestion(question.trim());
    performDivination();
  }, [effectiveResult, performDivination, question]);

  const handleUseFallback = useCallback(() => {
    setUseFallback(true);
  }, []);

  const handleExitFallback = useCallback(() => {
    setUseFallback(false);
    performDivination();
  }, [performDivination]);

  const features = effectiveResult
    ? [
        { title: '月卦身', value: effectiveResult.yueGuaShen },
        { title: '伏神', value: effectiveResult.fushen },
        { title: '反吟伏吟', value: effectiveResult.fanfuYin },
        { title: '三合局', value: effectiveResult.sanhe },
      ].filter((f) => f.value)
    : [];

  const canCopy = !useFallback && interpretStatus === 'done' && Boolean(interpretMarkdown.trim());
  const hasChart = Boolean(effectiveResult && !useFallback);
  const hasQuestion = !useFallback && (Boolean(effectiveResult) || (!loading && !error));

  return (
    <div className="min-h-screen bg-background">
      <a
        href="#main"
        className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-full focus:border focus:border-primary focus:bg-card focus:px-4 focus:py-2 focus:text-sm focus:text-primary"
      >
        跳到主要内容
      </a>

      <SiteHeader
        hasChart={hasChart}
        hasQuestion={hasQuestion}
        onHistory={() => setDialog('history')}
        onGlossary={() => setDialog('glossary')}
      />

      <main
        id="main"
        tabIndex={-1}
        aria-busy={loading}
        className="mx-auto max-w-[960px] space-y-6 px-4 py-8 outline-none sm:space-y-8 sm:py-12"
      >
        <div className="space-y-4 text-center">
          <h1 className="font-headline text-4xl font-black tracking-widest text-primary sm:text-5xl">
            六爻排盘
          </h1>
          <p className="font-label text-xs tracking-normal text-text-secondary">
            纳甲 · 世应 · 六亲 · 六神 · 伏神 · 月卦身 · 反吟伏吟 · 自坐长生 · 三合局
          </p>
          <div className="mx-auto mt-6 h-1 w-16 bg-primary" />
        </div>

        <p className="sr-only" role="status" aria-live="polite" aria-atomic="true">
          {loading
            ? '正在排盘。'
            : error
              ? ''
              : useFallback
                ? '已显示示例数据。'
                : effectiveResult
                  ? '排盘完成，可以查看本卦、变卦与六爻详情。'
                  : ''}
        </p>

        {useFallback && (
          <div role="status" className="flex flex-wrap items-center justify-between gap-3 rounded-card border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <p>
              <strong>示例数据</strong> · {mockResult.time} · 非真实起卦；此盘不参与 AI 解卦与复制。
            </p>
            <button
              type="button"
              onClick={handleExitFallback}
              className="min-h-11 cursor-pointer rounded-full border border-amber-300 px-4 py-2 text-sm font-semibold text-amber-900 transition-colors hover:bg-amber-100"
            >
              退出示例并重排
            </button>
          </div>
        )}

        {loading && !effectiveResult && (
          <div className="space-y-4 py-16 text-center">
            <div className="inline-block h-12 w-12 animate-spin rounded-full border-4 border-primary border-t-transparent motion-reduce:animate-none" aria-hidden="true" />
            <p className="text-text-secondary">正在排盘...</p>
          </div>
        )}

        {error && !effectiveResult && (
          <div className="py-16">
            <div role="alert" className="mx-auto max-w-md rounded-card border border-red-200 bg-red-50 p-6 text-center">
              <p className="mb-2 text-sm font-semibold text-red-700">排盘失败</p>
              <p className="mb-4 text-sm leading-6 text-red-700">{error}</p>
              <div className="flex flex-wrap justify-center gap-3">
                <button
                  type="button"
                  onClick={handleRetry}
                  className="min-h-11 cursor-pointer rounded-full bg-primary px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-primary-hover"
                >
                  重试
                </button>
                <button
                  type="button"
                  onClick={handleUseFallback}
                  className="min-h-11 cursor-pointer rounded-full border border-border px-5 py-2.5 text-sm font-semibold text-text-secondary transition-colors hover:bg-card"
                >
                  使用示例数据
                </button>
                <button
                  type="button"
                  onClick={handleEditQuestion}
                  className="min-h-11 cursor-pointer rounded-full border border-border px-5 py-2.5 text-sm font-semibold text-text-secondary transition-colors hover:bg-card"
                >
                  修改问题
                </button>
              </div>
            </div>
          </div>
        )}

        {!effectiveResult && !loading && !error && !useFallback && (
          <div id="divination" className="scroll-mt-24 space-y-3">
            <DivinationSetup
              question={question}
              onQuestionChange={setQuestion}
              onCast={handleCast}
              loading={loading}
            />
            <p className="text-center text-xs leading-6 text-text-secondary">
              问题会随起卦/解卦请求发送到本机服务；历史只保存在本浏览器。
              {' '}
              <button
                type="button"
                onClick={() => setDialog('privacy')}
                className="underline underline-offset-4 hover:text-primary"
              >
                隐私说明
              </button>
            </p>
          </div>
        )}

        {error && effectiveResult && !useFallback && (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-card border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <p>重排失败：{error} 仍显示上一次排盘（{effectiveResult.time}）。</p>
            <button
              type="button"
              onClick={handleRetry}
              className="min-h-11 cursor-pointer rounded-full border border-amber-300 px-4 py-2 text-sm font-semibold text-amber-900 transition-colors hover:bg-amber-100"
            >
              再试一次
            </button>
          </div>
        )}

        {loading && effectiveResult && (
          <div className="py-1 text-center">
            <span className="mr-2 inline-block h-5 w-5 animate-spin rounded-full border-2 border-primary border-t-transparent align-middle motion-reduce:animate-none" aria-hidden="true" />
            <span className="align-middle text-sm text-text-secondary">重新排盘中...</span>
          </div>
        )}

        {effectiveResult && (
          <>
            {!useFallback && (
              <section id="divination" className="flex scroll-mt-24 flex-wrap items-start justify-between gap-3 rounded-card border border-border bg-card px-4 py-3 shadow-card sm:px-5">
                <div className="min-w-0">
                  <p className="font-label text-[11px] tracking-[0.16em] text-text-muted">所问何事</p>
                  <p className="mt-1 whitespace-pre-wrap break-words text-sm leading-6 text-text">
                    {lockedQuestion.trim() || question.trim() || '（未填写）'}
                  </p>
                </div>
                <button
                  type="button"
                  onClick={handleEditQuestion}
                  className="min-h-11 shrink-0 rounded-full px-3 py-2 text-xs font-semibold text-primary underline-offset-4 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                >
                  修改问题
                </button>
              </section>
            )}

            {!useFallback && coins && coins.length === 6 && (
              <section className="rounded-card border border-border/70 bg-background/40 px-4 py-3">
                <div className="flex flex-wrap items-center gap-2">
                  <span className="font-label text-[11px] tracking-[0.16em] text-gold-text">起卦记录</span>
                  {coins.map((value, index) => (
                    <span key={index} className="rounded-full border border-border bg-card px-2 py-1 text-[11px] text-text-secondary">
                      {['初', '二', '三', '四', '五', '上'][index]} · {valueLabel(value)}
                    </span>
                  ))}
                </div>
              </section>
            )}

            <div id="chart" className="scroll-mt-24 space-y-6">
            <TimeInfo data={effectiveResult} />

            <div className="grid grid-cols-1 gap-4 min-[600px]:grid-cols-2 md:gap-6">
              <HexagramCard data={effectiveResult.bengua} />
              <HexagramCard data={effectiveResult.biangua} />
            </div>

            <YaoTable yaos={effectiveResult.yaos} />

            {features.length > 0 && (
              <div className="flex flex-wrap justify-center gap-3">
                {features.map((f) => (
                  <div key={f.title} className="w-[calc(50%-0.375rem)] min-w-0 sm:w-[220px]">
                    <FeatureCard title={f.title} value={f.value} />
                  </div>
                ))}
              </div>
            )}
            </div>

            {useFallback ? (
              <section className="rounded-card border border-amber-200 bg-amber-50 p-5 text-sm leading-7 text-amber-900">
                <p className="font-semibold">示例数据不参与 AI 解卦</p>
                <p className="mt-1">当前显示的是 2024-10-24 的示例盘，仅用于查看表格与排版；请退出示例后重新排盘，再开始解卦。</p>
              </section>
            ) : (
              <div id="ai" className="scroll-mt-24">
                <InterpretPanel
                  key={`${effectiveResult.time}-${effectiveResult.bengua.name}-${effectiveResult.biangua.name}-${restoreVersion}`}
                  chart={effectiveResult}
                  question={lockedQuestion}
                  onEditQuestion={handleEditQuestion}
                  onMarkdownChange={setInterpretMarkdown}
                  onStatusChange={setInterpretStatus}
                />
              </div>
            )}

            <div id="copy" className="flex scroll-mt-24 flex-col items-center gap-5 pt-6 sm:gap-6 sm:pt-12">
              <div className="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:gap-4">
                {canCopy && (
                  <button
                    type="button"
                    onClick={handleCopy}
                    title="包含排盘、问题与已完成的解卦稿"
                    className="flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 whitespace-nowrap rounded-full bg-primary px-6 py-3 text-sm font-semibold text-white shadow-action transition-colors hover:bg-primary-hover active:scale-[0.98] motion-reduce:transform-none sm:w-auto"
                  >
                    <Icon name={copied ? 'check' : 'copy'} size={16} />
                    {copied ? '已复制' : '复制全部'}
                  </button>
                )}
                {hasChart && (
                  <button
                    type="button"
                    onClick={handleShare}
                    className="flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 whitespace-nowrap rounded-full border border-border px-6 py-3 text-sm font-semibold text-text-secondary transition-colors hover:border-primary hover:text-primary sm:w-auto"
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
                  onClick={handleRetry}
                  disabled={loading}
                  className="flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 whitespace-nowrap rounded-full border border-primary px-6 py-3 text-sm font-semibold text-primary transition-colors hover:bg-primary hover:text-white disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
                >
                  <Icon name="refresh" size={16} />
                  重新排盘
                </button>
              </div>
              <p className="text-center text-xs leading-6 text-text-secondary">
                提示：本系统基于京氏易传与增删卜易纳甲理论体系
              </p>
            </div>
          </>
        )}
      </main>

      <SiteFooter
        onPrivacy={() => setDialog('privacy')}
        onAbout={() => setDialog('about')}
      />

      <HistoryDialog
        open={dialog === 'history'}
        entries={historyEntries}
        onClose={() => setDialog(null)}
        onRestore={handleRestoreHistory}
        onRemove={removeHistory}
        onClear={clearHistory}
      />
      <PrivacyDialog open={dialog === 'privacy'} onClose={() => setDialog(null)} />
      <GlossaryDialog open={dialog === 'glossary'} onClose={() => setDialog(null)} />
      <AboutDialog open={dialog === 'about'} onClose={() => setDialog(null)} />
    </div>
  );
}
