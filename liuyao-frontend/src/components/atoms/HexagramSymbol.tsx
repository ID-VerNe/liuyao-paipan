export interface HexagramSymbolProps {
  readonly upper: string;
  readonly lower: string;
}

export default function HexagramSymbol({ upper, lower }: HexagramSymbolProps) {
  return (
    <div className="text-7xl text-gold py-4 leading-none font-headline text-center flex items-center justify-center gap-2">
      <span>{upper}</span>
      <span className="text-4xl text-text opacity-30">|</span>
      <span>{lower}</span>
    </div>
  );
}