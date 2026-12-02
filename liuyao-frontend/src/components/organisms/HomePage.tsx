import { useEffect, useState, useCallback } from 'react';
import type { DivinationResult } from '../../types';
import { mockResult } from '../../data/mockData';
import { useDivination } from '../../hooks/useDivination';
import TimeInfo from '../molecules/TimeInfo';
import HexagramCard from '../molecules/HexagramCard';
import YaoTable from '../molecules/YaoTable';
import FeatureCard from '../molecules/FeatureCard';
import InterpretPanel from './InterpretPanel';

export interface HomePageProps {
  readonly result?: DivinationResult;
}

export default function HomePage({ result: propResult }: HomePageProps) {
  const { result: apiResult, loading, error, performDivination } = useDivination();
  const [copied, setCopied] = useState(false);
  const [useFallback, setUseFallback] = useState(false);
  const [question, setQuestion] = useState('');
  const [interpretMarkdown, setInterpretMarkdown] = useState('');

  // Fallback to mock data if API fails and user clicks "use mock data"
  const effectiveResult = apiResult ?? (useFallback ? propResult ?? mockResult : null);

  // Auto-generate on mount
  useEffect(() => {
    performDivination();
  }, [performDivination]);

  // A new chart invalidates the previous interpretation.
  useEffect(() => {
    setInterpretMarkdown('');
  }, [effectiveResult?.time]);

  const handleCopy = useCallback(() => {
    if (!effectiveResult) return;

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

    // Only append question and interpretation when an AI reading actually exists.
    if (interpretMarkdown.trim()) {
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

    navigator.clipboard.writeText(markdown).then(() => {
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    }).catch(() => {
      // Fallback for older browsers
      const ta = document.createElement('textarea');
      ta.value = markdown;
      ta.style.position = 'fixed';
      ta.style.left = '-9999px';
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    });
  }, [effectiveResult, question, interpretMarkdown]);

  const handleRetry = useCallback(() => {
    performDivination();
  }, [performDivination]);

  const handleUseFallback = useCallback(() => {
    setUseFallback(true);
  }, []);

  const features = effectiveResult
    ? [
        { title: '月卦身', value: effectiveResult.yueGuaShen },
        { title: '伏神', value: effectiveResult.fushen },
        { title: '反吟伏吟', value: effectiveResult.fanfuYin },
        { title: '三合局', value: effectiveResult.sanhe },
      ].filter((f) => f.value)
    : [];

  return (
    <div className="min-h-screen bg-background">

      <main className="max-w-[960px] mx-auto px-4 py-12 space-y-8">
        {/* 标题 */}
        <div className="text-center space-y-4">
          <h1 className="text-5xl font-black text-primary tracking-widest font-headline">
            六爻排盘
          </h1>
          <p className="text-xs tracking-tighter text-text opacity-80 font-label">
            纳甲 · 世应 · 六亲 · 六神 · 伏神 · 月卦身 · 反吟伏吟 · 自坐长生 · 三合局
          </p>
          <div className="w-16 h-1 bg-primary mx-auto mt-6" />
        </div>

        {/* 加载状态 */}
        {loading && !effectiveResult && (
          <div className="text-center py-16 space-y-4">
            <div className="inline-block w-12 h-12 border-4 border-primary border-t-transparent rounded-full animate-spin" />
            <p className="text-text opacity-60">正在排盘...</p>
          </div>
        )}

        {/* 错误状态 */}
        {error && !effectiveResult && (
          <div className="text-center py-16 space-y-4">
            <div className="bg-red-50 border border-red-200 rounded-xl p-6 max-w-md mx-auto">
              <p className="text-red-700 font-bold mb-2">排盘失败</p>
              <p className="text-red-500 text-sm mb-4">{error}</p>
              <div className="flex justify-center gap-3">
                <button
                  onClick={handleRetry}
                  className="bg-primary hover:bg-primary-hover text-white font-bold px-6 py-2 rounded-full transition-all text-sm"
                >
                  重试
                </button>
                <button
                  onClick={handleUseFallback}
                  className="border border-border text-text font-bold px-6 py-2 rounded-full transition-all text-sm hover:bg-card"
                >
                  使用示例数据
                </button>
              </div>
            </div>
          </div>
        )}

        {/* 加载中但已有旧数据 */}
        {loading && effectiveResult && (
          <div className="text-center py-2">
            <div className="inline-block w-5 h-5 border-2 border-primary border-t-transparent rounded-full animate-spin mr-2 align-middle" />
            <span className="text-sm text-text opacity-60 align-middle">重新排盘中...</span>
          </div>
        )}

        {/* 排盘结果 */}
        {effectiveResult && (
          <>
            {/* 时间信息 */}
            <TimeInfo data={effectiveResult} />

            {/* 卦象卡片 */}
            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
              <HexagramCard data={effectiveResult.bengua} />
              <HexagramCard data={effectiveResult.biangua} />
            </div>

            {/* 六爻表格 */}
            <YaoTable yaos={effectiveResult.yaos} />

            {/* 增强功能卡片 */}
            {features.length > 0 && (
              <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                {features.map((f) => (
                  <FeatureCard key={f.title} title={f.title} value={f.value} />
                ))}
              </div>
            )}

            {/* AI 解卦 */}
            <InterpretPanel
              chart={effectiveResult}
              question={question}
              onQuestionChange={setQuestion}
              onMarkdownChange={setInterpretMarkdown}
            />

            {/* 底部按钮 */}
            <div className="flex flex-col items-center gap-6 pt-12">
              <div className="flex gap-4">
                <button
                  onClick={handleCopy}
                  className="bg-primary hover:bg-primary-hover text-white font-bold px-12 py-3 rounded-full transition-all active:scale-95 shadow-lg flex items-center gap-2 cursor-pointer"
                >
                  <span>{copied ? '✓' : '📋'}</span>
                  {copied ? '已复制' : '复制全部 (Markdown)'}
                </button>
                <button
                  onClick={handleRetry}
                  disabled={loading}
                  className="border border-primary text-primary font-bold px-8 py-3 rounded-full transition-all hover:bg-primary hover:text-white disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  重新排盘
                </button>
              </div>
              <p className="text-xs text-text opacity-60">
                提示：本系统基于京氏易传与增删卜易纳甲理论体系
              </p>
            </div>
          </>
        )}
      </main>
    </div>
  );
}