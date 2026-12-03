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
        const parsed = JSON.parse(raw.slice(start, i + 1)) as T;
        // 先确认这一段真的是合法 JSON 再告警：否则前缀根本解不出来时会先打一条
        // "已按首个完整 JSON 解析"的误导日志，然后才抛错。
        warnInjectedTail(raw.slice(i + 1));
        return parsed;
      }
    }
  }

  throw new Error('JSON 不完整');
}

/**
 * 尾部有多余字节时告警一次。
 *
 * 兜底本身要保留（否则线上直接坏掉），但**不能静默**：尾部多出来的东西不是我们发的，
 * 今天是一段广告 `<div>`，明天可以是一段改 `fetch` 目标的脚本，而且它跑在**站点 origin 内**。
 * 悄悄吞掉等于把"响应完整性问题"变成了"前端一直好好的"。
 *
 * 只打印长度与一小段前缀：这段内容来自响应体，没必要整段刷进控制台。
 */
function warnInjectedTail(tail: string): void {
  if (typeof console === 'undefined' || typeof console.warn !== 'function') return;
  const flat = tail.replace(/\s+/g, ' ').trim();
  if (flat === '') return;
  const snippet = flat.length > 80 ? `${flat.slice(0, 80)}…` : flat;
  console.warn(
    `[liuyao] 响应里 JSON 之后还有 ${flat.length} 个字符，已按首个完整 JSON 解析。` +
      '这部分不是服务端发出的（共享主机会在响应尾部注入广告/脚本，见 deploy/HOST-MIGRATION.md），' +
      `内容开头：${snippet}`,
  );
}
