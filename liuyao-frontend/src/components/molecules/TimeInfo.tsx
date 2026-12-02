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
    <section className="bg-card rounded-xl p-8 border border-border shadow-sm relative overflow-hidden">
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-8">
        {items.map((item) => (
          <div key={item.label} className="space-y-1">
            <span className="text-xs text-primary font-bold">{item.label}</span>
            <p className={`text-lg font-bold ${item.highlight ? 'text-primary' : ''}`}>{item.value}</p>
          </div>
        ))}
      </div>
    </section>
  );
}