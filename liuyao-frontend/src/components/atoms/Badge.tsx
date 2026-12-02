export interface BadgeProps {
  readonly text: string;
  readonly variant: 'shi' | 'ying' | 'dong' | 'jing' | 'bengua' | 'biangua';
}

const variants = {
  shi: 'bg-shi-bg text-shi border border-shi/20',
  ying: 'bg-ying-bg text-ying border border-ying/20',
  dong: 'bg-primary text-white',
  jing: 'bg-border/25 text-text-muted',
  bengua: 'font-semibold text-white bg-primary px-3 py-1 rounded-full',
  biangua: 'font-semibold text-primary border border-primary px-3 py-1 rounded-full',
};

export default function Badge({ text, variant }: BadgeProps) {
  return (
    <span className={`inline-flex items-center justify-center rounded-md px-2 py-0.5 text-[11px] leading-5 ${variants[variant]}`}>
      {text}
    </span>
  );
}
