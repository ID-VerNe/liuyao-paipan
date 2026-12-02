import type { ReactNode } from 'react';

interface Block {
  type: 'h' | 'p' | 'ul' | 'ol' | 'quote' | 'hr';
  level?: number;
  text?: string;
  items?: string[];
}

function parseBlocks(md: string): Block[] {
  const lines = md.replace(/\r\n/g, '\n').split('\n');
  const blocks: Block[] = [];
  let paragraph: string[] = [];
  let list: string[] = [];
  let listType: 'ul' | 'ol' | null = null;

  const flushParagraph = () => {
    if (paragraph.length) {
      blocks.push({ type: 'p', text: paragraph.join(' ') });
      paragraph = [];
    }
  };
  const flushList = () => {
    if (list.length && listType) {
      blocks.push({ type: listType, items: [...list] });
    }
    list = [];
    listType = null;
  };

  for (const raw of lines) {
    const line = raw.trimEnd();
    const trimmed = line.trim();
    if (!trimmed) {
      flushParagraph();
      flushList();
      continue;
    }
    if (/^#{1,4}\s+/.test(trimmed)) {
      flushParagraph();
      flushList();
      const level = trimmed.match(/^#+/)?.[0].length ?? 1;
      blocks.push({ type: 'h', level, text: trimmed.replace(/^#{1,4}\s+/, '') });
      continue;
    }
    if (/^[-*]\s+/.test(trimmed)) {
      flushParagraph();
      if (listType !== 'ul') { flushList(); listType = 'ul'; }
      list.push(trimmed.replace(/^[-*]\s+/, ''));
      continue;
    }
    if (/^\d+[.、]\s+/.test(trimmed)) {
      flushParagraph();
      if (listType !== 'ol') { flushList(); listType = 'ol'; }
      list.push(trimmed.replace(/^\d+[.、]\s+/, ''));
      continue;
    }
    if (trimmed.startsWith('>')) {
      flushParagraph();
      flushList();
      blocks.push({ type: 'quote', text: trimmed.replace(/^>\s?/, '') });
      continue;
    }
    if (/^[-—]{3,}$/.test(trimmed)) {
      flushParagraph();
      flushList();
      blocks.push({ type: 'hr' });
      continue;
    }
    flushList();
    paragraph.push(trimmed);
  }
  flushParagraph();
  flushList();
  return blocks;
}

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
  return (
    <div className="space-y-3 leading-relaxed">
      {blocks.map((b, i) => {
        const key = `b-${i}`;
        if (b.type === 'hr') return <div key={key} className="h-px bg-border my-4" />;
        if (b.type === 'h') {
          const cls = b.level === 1
            ? 'text-2xl font-black text-primary pt-2'
            : b.level === 2
              ? 'text-lg font-bold text-primary pt-3 pb-1 border-b border-border/60'
              : 'text-base font-semibold text-text pt-2';
          return <h3 key={key} className={cls}>{renderInline(b.text ?? '', key)}</h3>;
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
        return <p key={key} className="text-base leading-8 text-text">{renderInline(b.text ?? '', key)}</p>;
      })}
    </div>
  );
}
