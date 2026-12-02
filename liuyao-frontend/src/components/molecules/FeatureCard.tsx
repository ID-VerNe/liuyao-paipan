export interface FeatureCardProps {
  readonly title: string;
  readonly value: string;
}

export default function FeatureCard({ title, value }: FeatureCardProps) {
  return (
    <div className="bg-card p-4 rounded-xl border border-border shadow-sm text-center">
      <span className="text-xs text-primary font-bold block mb-1">{title}</span>
      <p className="font-bold">{value}</p>
    </div>
  );
}