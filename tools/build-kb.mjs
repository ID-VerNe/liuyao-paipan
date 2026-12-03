#!/usr/bin/env node
/**
 * 六爻参考书 → 知识库构建脚本
 *
 * 读取 参考书/ 下的 .md / .txt（自动识别 UTF-8 / GB18030），
 * 按章节切分为 chunk，并为「领域词表」建立倒排索引，供解卦 Agent 取证引用。
 *
 * 用法: node tools/build-kb.mjs
 * 输出: kb/chunks.json, kb/index.json, kb/manifest.json
 *       + kb/meta.json, kb/offsets.json（末尾由 kb-shard.mjs 生成，
 *         让 /tools.php 不必每次请求都解析 5.7MB 正文）
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { buildShard } from './kb-shard.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const BOOK_DIR = path.join(ROOT, '参考书');
const OUT_DIR = path.join(ROOT, 'kb');

const TARGET = 620;   // 目标 chunk 长度（字符）
const MAX = 900;      // 硬上限
const MIN = 90;       // 低于此长度的碎片丢弃
const OVERLAP = 90;   // 跨 chunk 句尾重叠

/** 书名映射 */
function resolveBook(fileName) {
  const map = [
    ['多重取象', { book: '六爻多重取象', author: '佚名' }],
    ['风水浅谈', { book: '六爻及卦象预测风水浅谈', author: '佚名' }],
    ['快速构思法', { book: '六爻快速构思法', author: '佚名' }],
    ['六爻类象', { book: '六爻类象', author: '佚名' }],
    ['面授课堂笔记', { book: '六爻面授课堂笔记', author: '张鼎' }],
    ['趋避初探', { book: '六爻趋避初探', author: '王虎应' }],
    ['特训班讲义', { book: '六爻特训班讲义', author: '曲炜' }],
    ['六爻心法', { book: '六爻心法', author: '朱邦复' }],
    ['通灵感应断', { book: '六爻通灵感应断', author: '张成达' }],
    ['古籍经典合集', { book: null, author: null }],
  ];
  for (const [key, v] of map) if (fileName.includes(key)) return v;
  return { book: path.basename(fileName).slice(0, 24), author: null };
}

/** 解码：先 UTF-8，乱码比例高则回退 GB18030 */
function decode(buf) {
  const utf8 = new TextDecoder('utf-8').decode(buf);
  const bad = (utf8.match(/\uFFFD/g) || []).length;
  if (bad / Math.max(utf8.length, 1) < 0.005) return { text: utf8, encoding: 'utf-8' };
  const gb = new TextDecoder('gb18030').decode(buf);
  return { text: gb, encoding: 'gb18030' };
}

/** 清洗正文 */
function clean(text) {
  return text
    .replace(/\r\n?/g, '\n')
    .replace(/!\[[^\]]*\]\([^)]*\)/g, '')            // 图片
    .replace(/\[[^\]]{0,20}\]\([^)]*\)/g, '')        // 链接
    .replace(/[\u200b-\u200f\uFEFF]/g, '')
    .replace(/^[ \t]*[-—=*_]{6,}[ \t]*$/gm, '')      // 分隔线
    .replace(/^[ \t]*第?\s*\d{1,4}\s*页[ \t]*$/gm, '') // 页码
    .replace(/^[ \t]*[-–]\s*\d{1,4}\s*[-–][ \t]*$/gm, '')
    .replace(/[ \t]{2,}/g, ' ')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

const HEADING_PATTERNS = [
  /^#{1,6}\s+(.{1,40})$/,
  /^第[一二三四五六七八九十百千0-9]{1,6}[章回节卷篇]\s*.{0,30}$/,
  /^卷[一二三四五六七八九十]{1,3}\s*.{0,20}$/,
  /^[一二三四五六七八九十]{1,3}[、.．]\s*.{0,24}$/,
];

function headingOf(p) {
  const oneLine = p.replace(/\n/g, ' ').trim();
  if (oneLine.length > 42) return null;
  for (const re of HEADING_PATTERNS) {
    const m = oneLine.match(re);
    if (m) return (m[1] || oneLine).trim();
  }
  return null;
}

/** 古籍合集内部书名识别 */
const ANCIENT_BOOKS = ['增删卜易', '卜筮正宗', '卜筮全书', '易林补遗', '易冒', '易隐', '火珠林'];
const ANCIENT_AUTHOR = {
  增删卜易: '清·野鹤老人', 卜筮正宗: '清·王洪绪', 卜筮全书: '明·姚际隆',
  易林补遗: '明·张世宝', 易冒: '清·程良玉', 易隐: '清·曹九锡', 火珠林: '宋·麻衣道者',
};
const BOOK_HEADING_RE = /^《?(增删卜易|卜筮正宗|卜签正宗|卜筮全书|易林补遗|易冒|易隐|火珠林)》?(?:卷[一二三四五六七八九十]+|序|跋|凡例|题辞)?$/;
const BOOK_ALIAS = { 卜签正宗: '卜筮正宗' };

/** 长段落按句子切分 */
function splitSentences(text) {
  const out = [];
  let cur = '';
  for (const ch of text) {
    cur += ch;
    if ('。！？；'.includes(ch) || ch === '\n') {
      if (cur.trim()) out.push(cur.trim());
      cur = '';
    }
  }
  if (cur.trim()) out.push(cur.trim());
  return out;
}

function chunkText(text, meta) {
  // 把 Markdown 标题行切成独立段落，避免被前后正文粘住而漏识别
  text = text.replace(/^(#{1,6}\s+.+)$/gm, '\n\n$1\n\n').replace(/\n{3,}/g, '\n\n');
  const paragraphs = text.split(/\n{2,}/).map((p) => p.trim()).filter(Boolean);
  const chunks = [];
  let section = [];
  let buf = '';
  let carry = '';

  const flush = () => {
    const body = (carry + buf).trim();
    if (body.length > 0) {
      // 硬切，保证不丢字
      for (let start = 0; start < body.length; start += MAX) {
        const piece = body.slice(start, start + MAX).trim();
        if (piece.length >= MIN || (start === 0 && piece.length >= 40)) {
          chunks.push({
            book: meta.book || '未分组',
            author: meta.author,
            section: section.join(' / ') || meta.book || '',
            text: piece,
          });
        }
      }
    }
    // 保留句尾做重叠
    const tail = body.slice(-OVERLAP);
    const cut = tail.search(/[。！？；\n]/);
    carry = cut >= 0 ? tail.slice(cut + 1) : '';
    buf = '';
  };

  for (const p of paragraphs) {
    const h = headingOf(p);
    if (h) {
      if (buf.trim().length >= MIN) flush();
      buf = '';
      const depthGuess = p.startsWith('#') ? (p.match(/^#+/)?.[0].length || 1) : 2;
      section = section.slice(0, Math.max(0, depthGuess - 1));
      section.push(h);
      const bookHit = h.match(BOOK_HEADING_RE);
      if (bookHit) {
        const name = BOOK_ALIAS[bookHit[1]] || bookHit[1];
        meta.book = name;
        meta.author = ANCIENT_AUTHOR[name] || null;
        section = [h];
      } else if (meta.book === null) {
        const ancient = ANCIENT_BOOKS.find((b) => h.includes(b));
        if (ancient) {
          meta.book = ancient;
          meta.author = ANCIENT_AUTHOR[ancient] || null;
          section = [h];
        }
      }
      continue;
    }
    const head = p.slice(0, 60);
    if (meta.book === null) {
      const ancient = ANCIENT_BOOKS.find((b) => head.includes(`《${b}》`));
      if (ancient) { meta.book = ancient; meta.author = ANCIENT_AUTHOR[ancient] || null; section = []; }
      else continue; // 目录阶段，跳过
    }
    for (const sentence of splitSentences(p)) {
      if (buf.length + sentence.length > MAX) flush();
      buf += (buf ? '\n' : '') + sentence;
      if (buf.length >= TARGET) flush();
    }
  }
  if (buf.trim().length >= MIN) flush();
  return chunks;
}

function countTerm(haystack, term) {
  let count = 0, idx = 0;
  while (true) {
    const at = haystack.indexOf(term, idx);
    if (at < 0) break;
    count++;
    idx = at + term.length;
    if (count > 40) break;
  }
  return count;
}

function main() {
  if (!fs.existsSync(BOOK_DIR)) {
    console.error(`未找到参考书目录: ${BOOK_DIR}`);
    process.exit(1);
  }
  const terms = fs.readFileSync(path.join(ROOT, 'tools', 'kb-terms.txt'), 'utf8')
    .split(/\r?\n/).map((t) => t.trim()).filter(Boolean);
  const files = fs.readdirSync(BOOK_DIR).filter((f) => /\.(md|txt)$/i.test(f));

  let chunks = [];
  const fileStats = [];
  for (const file of files) {
    const raw = fs.readFileSync(path.join(BOOK_DIR, file));
    const { text, encoding } = decode(raw);
    const meta = { ...resolveBook(file), book: resolveBook(file).book };
    const cleaned = clean(text);
    const produced = chunkText(cleaned, meta);
    chunks.push(...produced);
    fileStats.push({ file, encoding, chars: cleaned.length, chunks: produced.length, book: produced[0]?.book ?? meta.book });
    console.log(`  ${file.slice(0, 40).padEnd(42)} ${encoding.padEnd(8)} ${String(cleaned.length).padStart(8)} 字 → ${produced.length} chunk`);
  }

  // 去重
  const seen = new Set();
  chunks = chunks.filter((c) => {
    const key = c.text.slice(0, 120);
    if (seen.has(key)) return false;
    seen.add(key);
    return true;
  });
  chunks.forEach((c, i) => { c.id = i; });

  // 倒排索引（领域词）
  const postings = {};
  const df = {};
  for (const t of terms) { postings[t] = []; df[t] = 0; }
  chunks.forEach((c) => {
    for (const t of terms) {
      const tf = countTerm(c.text, t);
      if (tf > 0) { postings[t].push([c.id, tf]); df[t]++; }
    }
  });
  // 丢掉 df 过高（泛词）或为 0 的词
  const N = chunks.length;
  const kept = {};
  for (const t of terms) {
    if (df[t] > 0 && df[t] <= N * 0.35) kept[t] = postings[t];
  }

  fs.mkdirSync(OUT_DIR, { recursive: true });
  fs.writeFileSync(path.join(OUT_DIR, 'chunks.json'), JSON.stringify(chunks), 'utf8');
  fs.writeFileSync(path.join(OUT_DIR, 'index.json'), JSON.stringify({ N, terms: kept, df: Object.fromEntries(Object.keys(kept).map((t) => [t, df[t]])) }), 'utf8');
  fs.writeFileSync(path.join(OUT_DIR, 'manifest.json'), JSON.stringify({
    builtAt: new Date().toISOString(),
    chunks: N,
    terms: Object.keys(kept).length,
    books: [...new Set(chunks.map((c) => c.book))],
    files: fileStats,
  }, null, 2), 'utf8');

  const shard = buildShard(OUT_DIR);
  console.log(`\n✔ chunk 总数 ${N}，索引词 ${Object.keys(kept).length} 个`);
  console.log(`  派生: kb/meta.json + kb/offsets.json（书目 ${shard.books} 个，自检通过）`);
  console.log(`  输出: kb/chunks.json (${(fs.statSync(path.join(OUT_DIR, 'chunks.json')).size / 1024 / 1024).toFixed(2)} MB)`);
}

main();
