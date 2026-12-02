import type { DivinationResult } from '../../types';

export interface TimeInfoProps {
  readonly data: Pick<DivinationResult, 'time' | 'ganzhi' | 'xunkong' | 'yuejian' | 'richen'>;
}

export default function TimeInfo({ data }: TimeInfoProps) {
  const items = [
    { label: '起卦时间', value: data.time },
    { label: '干支历', value: data.ganzhi },
    { label: '旬空信息', value: data.xunkong, highlight: true },
    { label: '月建日辰', value: `月建：${data.yuejian} | 日辰：${data.richen}` },
  ];

  return (
    <section className="bg-card rounded-card p-5 sm:p-6 border border-border shadow-card relative overflow-hidden">
      <div className="grid grid-cols-2 gap-4 max-[359px]:grid-cols-1 sm:gap-6 lg:grid-cols-[minmax(220px,1.25fr)_minmax(160px,1fr)_minmax(120px,0.8fr)_minmax(160px,1fr)]">
        {items.map((item) => (
          <div key={item.label} className="min-w-0 space-y-1">
            <span className="block text-[11px] sm:text-xs text-primary font-semibold">{item.label}</span>
            <p className={`break-words text-sm sm:text-base font-semibold leading-6 ${item.highlight ? 'text-primary' : ''}`}>
              {item.value}
            </p>
          </div>
        ))}
      </div>
    </section>
  );
}
