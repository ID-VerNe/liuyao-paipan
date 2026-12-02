interface Block {
  type: 'h' | 'p' | 'ul' | 'ol' | 'quote' | 'hr';
  level?: number;
  text?: string;
  items?: string[];
}

export interface MarkdownHeading {
  readonly id: string;
  readonly text: string;
  readonly level: number;
}

function slugifyHeading(text: string): string {
  const base = text
    .normalize('NFKC')
    .replace(/^[\d.\s、]+/, '')
    .replace(/[^\p{L}\p{N}]+/gu, '-')
    .replace(/^-+|-+$/g, '')
    .toLowerCase();
  return base || 'section';
}

export function assignHeadingIds(blocks: readonly Block[]): Map<number, string> {
  const ids = new Map<number, string>();
  const seen = new Map<string, number>();
  blocks.forEach((block, index) => {
    if (block.type !== 'h') return;
    const base = slugifyHeading(block.text ?? '');
    const count = seen.get(base) ?? 0;
    seen.set(base, count + 1);
    ids.set(index, count === 0 ? `md-${base}` : `md-${base}-${count + 1}`);
  });
  return ids;
}

export function extractHeadings(markdown: string): MarkdownHeading[] {
  const blocks = parseBlocks(markdown);
  const ids = assignHeadingIds(blocks);
  return blocks
    .map((block, index) => (
      block.type === 'h'
        ? { id: ids.get(index) ?? `md-section-${index}`, text: block.text ?? '', level: block.level ?? 2 }
        : null
    ))
    .filter((heading): heading is MarkdownHeading => heading !== null);
}

export function parseBlocks(md: string): Block[] {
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
