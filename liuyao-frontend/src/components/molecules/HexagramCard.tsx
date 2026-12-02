import type { Hexagram } from '../../types';
import Badge from '../atoms/Badge';
import HexagramSymbol from '../atoms/HexagramSymbol';

export interface HexagramCardProps {
  readonly data: Hexagram;
}

export default function HexagramCard({ data }: HexagramCardProps) {
  return (
    <div className="bg-card rounded-xl p-8 border border-border text-center space-y-4">
      <Badge text={data.type} variant={data.type === '本卦' ? 'bengua' : 'biangua'} />
      <h2 className="text-3xl font-bold">{data.name}</h2>
      <HexagramSymbol upper={data.upperSymbol} lower={data.lowerSymbol} />
      <div className="flex justify-center gap-4 text-sm font-bold text-text">
        <span>{data.gongwei}</span>
        {data.extra && <span>{data.extra}</span>}
        <span>五行：{data.wuxing}</span>
      </div>
    </div>
  );
}