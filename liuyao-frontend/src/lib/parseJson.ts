/**
 * 解析服务端 JSON，容忍共享主机在响应尾部注入的广告 / 统计脚本。
 *
 * 一些免费虚拟主机会在 PHP 响应后追加一小段 HTML，导致 JSON.parse 直接失败。
 * 这里先尝试正常解析；失败时从第一个 { 或 [ 开始做括号配对，截出第一段完整 JSON。
 */
export function parseJsonLoose<T = unknown>(text: string): T {
  const raw = text.replace(/^\uFEFF/, '').trim();
  try {
    return JSON.parse(raw) as T;
  } catch {
    // fall through
  }

  const start = raw.search(/(?:\[|\{)/);
  if (start < 0) throw new Error('响应中没有 JSON');

  let depth = 0;
  let inString = false;
  let escaped = false;

  for (let i = start; i < raw.length; i += 1) {
    const ch = raw[i];

    if (inString) {
      if (escaped) {
        escaped = false;
      } else if (ch === '\\') {
        escaped = true;
      } else if (ch === '"') {
        inString = false;
      }
      continue;
    }

    if (ch === '"') {
      inString = true;
      continue;
    }
    if (ch === '{' || ch === '[') depth += 1;
    if (ch === '}' || ch === ']') {
      depth -= 1;
      if (depth === 0) {
        return JSON.parse(raw.slice(start, i + 1)) as T;
      }
    }
  }

  throw new Error('JSON 不完整');
}
