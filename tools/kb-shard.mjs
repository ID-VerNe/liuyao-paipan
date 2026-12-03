#!/usr/bin/env node
/**
 * 知识库派生文件构建：meta.json + offsets.json
 *
 * 目的：`/tools.php` 每次请求都要读 5.7MB 的 chunks.json 才能拿到一个 `book` 字段、
 * 才能展开一条正文。拆成两份小文件后：
 *   - meta.json    书目去重表 + 每 chunk 的 book 下标 + 术语表（约 34KB）
 *   - offsets.json 每 chunk 在 chunks.json 里的字节区间（约 76KB）
 * 于是检索只需要 index + meta，取正文只需要 fseek 那一段字节。
 *
 * 用法：
 *   node tools/kb-shard.mjs            # 重建 kb/ 下的派生文件（build-kb.mjs 末尾会自动调）
 *   node tools/kb-shard.mjs <kbDir>    # 指定目录，例如 tests/fixtures/kb
 *
 * chunks.json / index.json 的格式保持不变：offsets 是对着磁盘上那份 chunks.json 的
 * **真实字节**算出来的，所以改上游输出格式不会让偏移悄悄错位。
 */

import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';

const WS = new Set([0x20, 0x0a, 0x0d, 0x09]);
const QUOTE = 0x22;
const BACKSLASH = 0x5c;
const LBRACE = 0x7b;
const RBRACE = 0x7d;
const LBRACKET = 0x5b;
const RBRACKET = 0x5d;
const COMMA = 0x2c;
const COLON = 0x3a;

/** 跳过字符串；buf[i] 必须是起始引号，返回结束引号之后的字节下标 */
function scanString(buf, i) {
  i += 1;
  while (i < buf.length) {
    const b = buf[i];
    if (b === BACKSLASH) { i += 2; continue; }
    if (b === QUOTE) return i + 1;
    i += 1;
  }
  throw new Error(`unterminated string at ${i}`);
}

/** 跳过任意 JSON 值，返回该值之后的字节下标 */
function scanValue(buf, i) {
  const b = buf[i];
  if (b === QUOTE) return scanString(buf, i);
  if (b === LBRACE || b === LBRACKET) {
    let depth = 0;
    while (i < buf.length) {
      const c = buf[i];
      if (c === QUOTE) { i = scanString(buf, i); continue; }
      if (c === LBRACE || c === LBRACKET) { depth += 1; i += 1; continue; }
      if (c === RBRACE || c === RBRACKET) {
        depth -= 1;
        i += 1;
        if (depth === 0) return i;
        continue;
      }
      i += 1;
    }
    throw new Error('unbalanced container');
  }
  while (i < buf.length) {
    const c = buf[i];
    if (c === COMMA || c === RBRACKET || c === RBRACE || WS.has(c)) return i;
    i += 1;
  }
  return i;
}

/**
 * 扫描 JSON 文本，返回每个顶层值的字节区间。
 *
 * 直接按 UTF-8 字节扫，不转成 JS 字符串：多字节字符的每个字节都 >= 0x80，不可能等于
 * `"` `{` `}` `[` `]` `,` `:` 这些 ASCII 结构字符，所以字节级状态机是安全的，
 * 也比逐字符 Buffer.byteLength 快一个数量级。
 *
 * @param {Buffer} buf
 * @returns {{key: string|null, start: number, end: number}[]} end 是闭区间末字节下标
 */
export function scanTopLevelRanges(buf) {
  const skipWs = () => { while (i < buf.length && WS.has(buf[i])) i += 1; };
  let i = 0;
  // UTF-8 BOM：不跳过会被当成"顶层不是数组也不是对象"。构建期能容忍就容忍，
  // 不要因为一个 BOM 让整个流程卡住。
  if (buf.length >= 3 && buf[0] === 0xef && buf[1] === 0xbb && buf[2] === 0xbf) {
    i = 3;
  }
  skipWs();
  if (i >= buf.length) throw new Error('empty json');

  const ranges = [];
  const open = buf[i];
  if (open === LBRACKET) {
    i += 1;
    for (;;) {
      skipWs();
      if (i >= buf.length) throw new Error('unterminated array');
      if (buf[i] === RBRACKET) return ranges;
      if (buf[i] === COMMA) { i += 1; continue; }
      const start = i;
      i = scanValue(buf, i);
      ranges.push({ key: null, start, end: i - 1 });
    }
  }
  if (open === LBRACE) {
    i += 1;
    for (;;) {
      skipWs();
      if (i >= buf.length) throw new Error('unterminated object');
      if (buf[i] === RBRACE) return ranges;
      if (buf[i] === COMMA) { i += 1; continue; }
      const keyStart = i;
      i = scanString(buf, i);
      const key = JSON.parse(buf.toString('utf8', keyStart, i));
      skipWs();
      if (buf[i] !== COLON) throw new Error(`expected colon at ${i}`);
      i += 1;
      skipWs();
      const start = i;
      i = scanValue(buf, i);
      ranges.push({ key, start, end: i - 1 });
    }
  }
  throw new Error('top-level value must be an array or an object');
}

/**
 * 为一个已经存在的 kb 目录生成 meta.json 与 offsets.json。
 * 不校验具体业务字段，只要求 chunks.json 是「对象数组」或「id → 对象」。
 *
 * @param {string} kbDir
 * @param {{selfCheck?: boolean}} [opts]
 * @returns {{chunks: number, terms: number, books: number}}
 */
export function buildShard(kbDir, opts = {}) {
  const chunksFile = path.join(kbDir, 'chunks.json');
  const indexFile = path.join(kbDir, 'index.json');
  if (!fs.existsSync(chunksFile)) throw new Error(`chunks.json 不存在：${chunksFile}`);

  const buf = fs.readFileSync(chunksFile);
  const ranges = scanTopLevelRanges(buf);
  const parsed = JSON.parse(buf.toString('utf8'));
  const isArray = Array.isArray(parsed);
  const entries = isArray ? parsed.map((c, n) => [String(n), c]) : Object.entries(parsed);

  if (ranges.length !== entries.length) {
    throw new Error(`顶层值数量对不上：ranges=${ranges.length} entries=${entries.length}`);
  }

  const books = [];
  const intern = (arr, value) => {
    const key = value == null ? '' : String(value);
    const at = arr.indexOf(key);
    if (at >= 0) return at;
    arr.push(key);
    return arr.length - 1;
  };

  const offsets = {};
  const bookOf = {};
  entries.forEach(([key, chunk], n) => {
    const r = ranges[n];
    if (!isArray && r.key !== key) throw new Error(`键错位：${r.key} != ${key}`);
    const len = r.end - r.start + 1;
    offsets[key] = [r.start, len];
    // 只记 book，因为检索时只有它参与 perBook 裁剪。author/section 只在最终入选的
    // 那几条上需要，直接从那几条的正文切片里拿——这样 meta 才压得下来。
    bookOf[key] = intern(books, chunk.book);
    if (opts.selfCheck !== false) {
      // 自检：切出来的这段字节必须能独立解析，且与原对象逐字段一致。
      // 偏移算错时构建期就炸，而不是等到线上 read_reference 返回半截 JSON。
      const slice = buf.subarray(r.start, r.start + len).toString('utf8');
      let decoded;
      try {
        decoded = JSON.parse(slice);
      } catch (e) {
        throw new Error(`chunk ${key} 的字节区间切不出合法 JSON：${e.message}`);
      }
      for (const field of ['book', 'author', 'section', 'text']) {
        if (JSON.stringify(decoded[field] ?? null) !== JSON.stringify(chunk[field] ?? null)) {
          throw new Error(`chunk ${key} 的 ${field} 与切片不一致，偏移算错了`);
        }
      }
    }
  });

  let vocab = [];
  if (fs.existsSync(indexFile)) {
    const index = JSON.parse(fs.readFileSync(indexFile, 'utf8'));
    vocab = Object.keys(index.terms || {});
  }

  // 指纹：把 chunks.json 的真实字节数与 sha1 写进两份派生文件。
  // 没有它的话，"shard 中途失败留下新 chunks + 旧 offsets"这种半成品会被静默当成健康：
  // 运行期偏移全错 → chunkAt 返回 null → search 变空，而 stats() 照样报计数。
  //
  // 运行期只用 bytes（filesize，O(1)）；sha1 留给人工/构建期核对——要验哈希就得把
  // 5.7MB 读一遍，那正是本文件想省掉的开销。
  const fingerprint = {
    bytes: buf.length,
    chunks: entries.length,
    sha1: crypto.createHash('sha1').update(buf).digest('hex'),
  };

  const meta = {
    version: 1,
    chunks: entries.length,
    terms: vocab.length,
    books,
    bookOf,
    vocab,
    fingerprint,
  };

  fs.mkdirSync(kbDir, { recursive: true });
  fs.writeFileSync(path.join(kbDir, 'meta.json'), JSON.stringify(meta), 'utf8');
  fs.writeFileSync(
    path.join(kbDir, 'offsets.json'),
    JSON.stringify({ version: 1, chunks: offsets, fingerprint }),
    'utf8',
  );

  return { chunks: entries.length, terms: vocab.length, books: books.length };
}

function main() {
  const args = process.argv.slice(2);
  const kbDir = args[0]
    ? path.resolve(args[0])
    : path.join(path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..'), 'kb');
  const result = buildShard(kbDir);
  const size = (f) => (fs.statSync(path.join(kbDir, f)).size / 1024).toFixed(1);
  console.log(
    `✔ 派生文件已生成：chunk ${result.chunks} / 术语 ${result.terms} / 书目 ${result.books}`,
  );
  console.log(`  meta.json ${size('meta.json')} KB，offsets.json ${size('offsets.json')} KB`);
}

if (process.argv[1] && path.resolve(process.argv[1]) === path.resolve(fileURLToPath(import.meta.url))) {
  main();
}
