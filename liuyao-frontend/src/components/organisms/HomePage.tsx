import { useEffect, useState, useCallback } from 'react';
import type { DivinationResult } from '../../types';
import type { InterpretStatus } from '../../types/agent';
import { mockResult } from '../../data/mockData';
import { useDivination } from '../../hooks/useDivination';
import { copyText } from '../../lib/clipboard';
import TimeInfo from '../molecules/TimeInfo';
import HexagramCard from '../molecules/HexagramCard';
import YaoTable from '../molecules/YaoTable';
import FeatureCard from '../molecules/FeatureCard';
import InterpretPanel from './InterpretPanel';
import Icon from '../atoms/Icon';

export interface HomePageProps {
  readonly result?: DivinationResult;
}

export default function HomePage({ result: propResult }: HomePageProps) {
  const { result: apiResult, loading, error, performDivination } = useDivination();
  const [copied, setCopied] = useState(false);
  const [useFallback, setUseFallback] = useState(false);
  const [question, setQuestion] = useState('');
  const [interpretMarkdown, setInterpretMarkdown] = useState('');
  const [interpretStatus, setInterpretStatus] = useState<InterpretStatus>('idle');

  // Fallback to mock data if the API fails and the user chooses to view an example.
  const effectiveResult = useFallback ? propResult ?? mockResult : apiResult;

  // Auto-generate on mount, unless a result was supplied for preview.
  useEffect(() => {
    if (propResult) return;
    performDivination();
  }, [performDivination, propResult]);

  // A new chart invalidates the previous interpretation.
  useEffect(() => {
    setInterpretMarkdown('');
    setInterpretStatus('idle');
  }, [effectiveResult?.time]);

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
      lines.push(question.trim() || '（未填写）');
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
  }, [effectiveResult, question, interpretMarkdown, interpretStatus, useFallback]);

  const handleRetry = useCallback(() => {
    setUseFallback(false);
    performDivination();
  }, [performDivination]);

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

  return (
    <div className="min-h-screen bg-background">
      <a
        href="#main"
        className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-full focus:border focus:border-primary focus:bg-card focus:px-4 focus:py-2 focus:text-sm focus:text-primary"
      >
        跳到主要内容
      </a>

      <main id="main" tabIndex={-1} className="mx-auto max-w-[960px] space-y-6 px-4 py-8 outline-none sm:space-y-8 sm:py-12">
        <div className="space-y-4 text-center">
          <h1 className="font-headline text-4xl font-black tracking-widest text-primary sm:text-5xl">
            六爻排盘
          </h1>
          <p className="font-label text-xs tracking-normal text-text-secondary">
            纳甲 · 世应 · 六亲 · 六神 · 伏神 · 月卦身 · 反吟伏吟 · 自坐长生 · 三合局
          </p>
          <div className="mx-auto mt-6 h-1 w-16 bg-primary" />
        </div>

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
            <div className="inline-block h-12 w-12 animate-spin rounded-full border-4 border-primary border-t-transparent motion-reduce:animate-none" />
            <p className="text-text-secondary">正在排盘...</p>
          </div>
        )}

        {error && !effectiveResult && (
          <div className="py-16">
            <div className="mx-auto max-w-md rounded-card border border-red-200 bg-red-50 p-6 text-center">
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
              </div>
            </div>
          </div>
        )}

        {error && effectiveResult && !useFallback && (
          <div role="status" className="flex flex-wrap items-center justify-between gap-3 rounded-card border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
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
            <span className="mr-2 inline-block h-5 w-5 animate-spin rounded-full border-2 border-primary border-t-transparent align-middle motion-reduce:animate-none" />
            <span className="align-middle text-sm text-text-secondary">重新排盘中...</span>
          </div>
        )}

        {effectiveResult && (
          <>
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

            {useFallback ? (
              <section className="rounded-card border border-amber-200 bg-amber-50 p-5 text-sm leading-7 text-amber-900">
                <p className="font-semibold">示例数据不参与 AI 解卦</p>
                <p className="mt-1">当前显示的是 2024-10-24 的示例盘，仅用于查看表格与排版；请退出示例后重新排盘，再开始解卦。</p>
              </section>
            ) : (
              <InterpretPanel
                key={`${effectiveResult.time}-${effectiveResult.bengua.name}-${effectiveResult.biangua.name}`}
                chart={effectiveResult}
                question={question}
                onQuestionChange={setQuestion}
                onMarkdownChange={setInterpretMarkdown}
                onStatusChange={setInterpretStatus}
              />
            )}

            <div className="flex flex-col items-center gap-5 pt-6 sm:gap-6 sm:pt-12">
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
    </div>
  );
}
