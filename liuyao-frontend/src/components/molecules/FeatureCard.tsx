export interface FeatureCardProps {
  readonly title: string;
  readonly value: string;
}

export default function FeatureCard({ title, value }: FeatureCardProps) {
  return (
    <div className="min-w-0 rounded-card border border-border bg-card p-4 text-center shadow-card">
      <span className="mb-1 block text-[11px] font-semibold text-primary">{title}</span>
      <p className="break-words text-sm font-semibold">{value}</p>
    </div>
  );
}
