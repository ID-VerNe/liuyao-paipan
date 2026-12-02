import type { ReactNode } from 'react';
import { assignHeadingIds, parseBlocks } from '../../lib/markdown';

function renderInline(text: string, key: string): ReactNode[] {
  const parts = text.split(/(\*\*[^*]+\*\*|`[^`]+`|\[S\d+\])/g).filter(Boolean);
  return parts.map((part, i) => {
    const k = `${key}-${i}`;
    if (part.startsWith('**') && part.endsWith('**')) {
      return <strong key={k} className="font-bold text-primary">{part.slice(2, -2)}</strong>;
    }
    if (part.startsWith('`') && part.endsWith('`')) {
      return <code key={k} className="px-1 py-0.5 rounded bg-background border border-border text-xs">{part.slice(1, -1)}</code>;
    }
    if (/^\[S\d+\]$/.test(part)) {
      return <span key={k} className="ml-0.5 inline-block align-super text-xs text-gold-text font-label">{part}</span>;
    }
    return <span key={k}>{part}</span>;
  });
}

export interface MarkdownProps {
  readonly content: string;
}

export default function Markdown({ content }: MarkdownProps) {
  const blocks = parseBlocks(content);
  const headingIds = assignHeadingIds(blocks);
  return (
    <div className="space-y-3 leading-relaxed">
      {blocks.map((b, i) => {
        const key = `b-${i}`;
        if (b.type === 'hr') return <div key={key} className="my-4 h-px bg-border" />;
        if (b.type === 'h') {
          const cls = b.level === 1
            ? 'text-2xl font-black text-primary pt-2'
            : b.level === 2
              ? 'text-lg font-bold text-primary pt-3 pb-1 border-b border-border/60'
              : 'text-base font-semibold text-text pt-2';
          return <h3 key={key} id={headingIds.get(i)} className={`${cls} scroll-mt-28`}>{renderInline(b.text ?? '', key)}</h3>;
        }
        if (b.type === 'quote') {
          return (
            <blockquote key={key} className="border-l-4 border-gold/60 bg-gold/5 px-3 py-2 text-sm leading-7 text-text-secondary">
              {renderInline(b.text ?? '', key)}
            </blockquote>
          );
        }
        if (b.type === 'ul' || b.type === 'ol') {
          const items = (b.items ?? []).map((item, j) => (
            <li key={`${key}-${j}`}>{renderInline(item, `${key}-${j}`)}</li>
          ));
          return b.type === 'ul' ? (
            <ul key={key} className="list-disc space-y-1 pl-5 text-base leading-8">{items}</ul>
          ) : (
            <ol key={key} className="list-decimal space-y-1 pl-5 text-base leading-8">{items}</ol>
          );
        }
        return <p key={key} className="text-base leading-8 text-text [text-wrap:pretty]">{renderInline(b.text ?? '', key)}</p>;
      })}
    </div>
  );
}
