import { describe, expect, it } from 'vitest';
import indexHtml from '../../index.html?raw';
import hostCleanup from '../../public/host-cleanup.js?raw';
import { CSP_DIRECTIVES, cspContent, cspMetaTag, injectCspHtml } from './csp';

/** 把 CSP 串解析成 directive -> 值列表，避免用正则在整串上乱匹配。 */
function parse(csp: string): Map<string, string[]> {
  const map = new Map<string, string[]>();
  for (const part of csp.split(';')) {
    const tokens = part.trim().split(/\s+/).filter(Boolean);
    if (tokens.length === 0) continue;
    map.set(tokens[0], tokens.slice(1));
  }
  return map;
}

describe('首页 CSP', () => {
  const directives = parse(cspContent());

  it('覆盖脚本、样式、连接、图片、字体五个执行面', () => {
    for (const name of ['default-src', 'script-src', 'style-src', 'connect-src', 'img-src', 'font-src']) {
      expect(directives.has(name), `缺少 ${name}`).toBe(true);
    }
  });

  it('script-src 只有 self，没有任何内联/远端放行', () => {
    expect(directives.get('script-src')).toEqual(["'self'"]);
  });

  it('不出现会静默放开脚本的来源', () => {
    const script = directives.get('script-src') ?? [];
    for (const bad of ["'unsafe-inline'", "'unsafe-eval'", '*', 'http:', 'https:']) {
      expect(script, `script-src 不应包含 ${bad}`).not.toContain(bad);
    }
    // default-src 兜底也不能是通配
    expect(directives.get('default-src')).toEqual(["'self'"]);
  });

  it('关掉 object / base / form 这三条老注入面', () => {
    expect(directives.get('object-src')).toEqual(["'none'"]);
    expect(directives.get('base-uri')).toEqual(["'none'"]);
    expect(directives.get('form-action')).toEqual(["'self'"]);
  });

  it('不下发 frame-ancestors（经 meta 会被浏览器忽略，必须走响应头）', () => {
    expect(cspContent()).not.toContain('frame-ancestors');
  });

  it('每条指令都带值，拼回去与原文一致', () => {
    for (const [name, values] of directives) {
      expect(values.length, `${name} 没有值`).toBeGreaterThan(0);
    }
    expect(cspContent().split('; ').length).toBe(CSP_DIRECTIVES.length);
  });

  it('meta 标签是单行且引号配对', () => {
    const tag = cspMetaTag();
    expect(tag.startsWith('<meta http-equiv="Content-Security-Policy" content="')).toBe(true);
    expect(tag.endsWith('" />')).toBe(true);
    expect(tag.split('\n').length).toBe(1);
    // content 里不能出现未转义的双引号，否则属性会被截断
    const inner = tag.slice(tag.indexOf('content="') + 9, -4);
    expect(inner).not.toContain('"');
  });
});

describe('构建期注入', () => {
  it('把 meta 插在 <head> 之后，且在第一个 <script> 之前', () => {
    const out = injectCspHtml(indexHtml);
    const at = out.indexOf(cspMetaTag());
    expect(at).toBeGreaterThan(out.indexOf('<head>'));
    // 这一条是关键：meta CSP 只对解析到它之后的内容生效，
    // 排在入口 module script 后面就等于那段脚本没被覆盖
    expect(at).toBeLessThan(out.indexOf('<script'));
  });

  it('注入不动原有的脚本/样式引用', () => {
    const out = injectCspHtml(indexHtml);
    const tags = (html: string) => [...html.matchAll(/<(?:script|link)\b[^>]*>/g)].map((m) => m[0]);
    expect(tags(out)).toEqual(tags(indexHtml));
  });

  it('没有 <head> 时原样返回（不去猜结构）', () => {
    const broken = '<div>no head</div>';
    expect(injectCspHtml(broken)).toBe(broken);
  });
});

describe('index.html 与 CSP 的配合', () => {
  const scriptTags = [...indexHtml.matchAll(/<script\b[^>]*>/g)].map((m) => m[0]);

  it('没有任何内联脚本（否则 script-src self 会把自己的脚本挡掉）', () => {
    const inline = scriptTags.filter((tag) => !/\bsrc=/.test(tag));
    expect(inline, `发现内联脚本：${inline.join(' | ')}`).toEqual([]);
  });

  it('宿主注入清理脚本以外部文件方式引入', () => {
    expect(indexHtml).toContain('<script src="/host-cleanup.js"></script>');
  });

  it('清理脚本只删宿主机那一条广告，不做别的', () => {
    expect(hostCleanup).toContain('http://host.coms.su/');
    expect(hostCleanup).toContain('Host Provided By ShanHuYun Free Hosting');
    // 它会在每个页面执行，出现网络请求 / 改 DOM 之外的副作用就是越界
    expect(hostCleanup).not.toMatch(/fetch\(|XMLHttpRequest|localStorage|document\.cookie/);
  });

  it('样式表与图标都在同源路径下', () => {
    const refs = [...indexHtml.matchAll(/(?:href|src)="([^"]+)"/g)].map((m) => m[1]);
    const remote = refs.filter((ref) => /^(?:https?:)?\/\//.test(ref));
    expect(remote, `出现跨源引用：${remote.join(', ')}`).toEqual([]);
  });
});
