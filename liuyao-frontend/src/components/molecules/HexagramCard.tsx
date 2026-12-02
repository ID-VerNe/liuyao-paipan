import type { Hexagram } from '../../types';
import Badge from '../atoms/Badge';
import HexagramSymbol from '../atoms/HexagramSymbol';

export interface HexagramCardProps {
  readonly data: Hexagram;
}

export default function HexagramCard({ data }: HexagramCardProps) {
  const extra = data.extra?.trim();
  return (
    <div className="space-y-4 rounded-card border border-border bg-card p-6 text-center sm:p-8">
      <Badge text={data.type} variant={data.type === '本卦' ? 'bengua' : 'biangua'} />
      <h2 className="text-2xl font-bold sm:text-3xl">{data.name}</h2>
      <HexagramSymbol upper={data.upperSymbol} lower={data.lowerSymbol} />
      <div className="flex flex-wrap justify-center gap-x-4 gap-y-1 text-sm font-semibold text-text">
        <span>{data.gongwei}</span>
        {extra && extra !== data.name.trim() && <span>{extra}</span>}
        <span>五行：{data.wuxing}</span>
      </div>
    </div>
  );
}
