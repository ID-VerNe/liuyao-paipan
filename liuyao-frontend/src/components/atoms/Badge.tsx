export interface BadgeProps {
  readonly text: string;
  readonly variant: 'shi' | 'ying' | 'dong' | 'jing' | 'bengua' | 'biangua';
}

const variants = {
  shi: 'bg-shi-bg text-shi border border-shi-bg',
  ying: 'bg-ying-bg text-ying border border-ying-bg',
  dong: 'bg-primary text-white text-xs',
  jing: 'bg-gray-100 text-gray-500 text-xs',
  bengua: 'text-xs font-bold text-white bg-primary inline-block px-3 py-1 rounded-full',
  biangua: 'text-xs font-bold text-primary border border-primary inline-block px-3 py-1 rounded-full',
};

export default function Badge({ text, variant }: BadgeProps) {
  return (
    <span className={`px-2 py-0.5 rounded ${variants[variant]}`}>
      {text}
    </span>
  );
}