import { afterEach, describe, expect, it, vi } from 'vitest';

import { parseJsonLoose } from './parseJson';

/** 线上宿主机追加的那段东西（缩略）。 */
const INJECT =
  '<div style="text-align:center"><a href="http://host.coms.su/">Host Provided By ShanHuYun Free Hosting</a></div>';

afterEach(() => {
  vi.restoreAllMocks();
});

describe('parseJsonLoose', () => {
  it('正常 JSON 照常解析，且不告警', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    expect(parseJsonLoose<{ ok: boolean }>('{"ok":true}')).toEqual({ ok: true });
    expect(warn).not.toHaveBeenCalled();
  });

  it('容忍前导 BOM 与空白', () => {
    expect(parseJsonLoose<{ ok: boolean }>('\uFEFF  {"ok":true}\n')).toEqual({ ok: true });
  });

  it('尾部被注入时仍能解析出 JSON', () => {
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    expect(parseJsonLoose<{ ok: boolean }>(`{"ok":true}${INJECT}`)).toEqual({ ok: true });
  });

  // 这条是这个函数存在的唯一理由之外的第二件事：兜底可以留，但不能无声无息。
  it('尾部被注入时必须告警，且说清不是服务端发的', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    parseJsonLoose(`{"ok":true}${INJECT}`);

    expect(warn).toHaveBeenCalledTimes(1);
    const message = String(warn.mock.calls[0]?.[0] ?? '');
    expect(message).toContain('不是服务端发出的');
    expect(message).toContain('HOST-MIGRATION');
    expect(message).toContain('host.coms.su');
  });

  it('告警里的片段不会无限长', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    parseJsonLoose(`{"ok":true}${'x'.repeat(5000)}`);

    const message = String(warn.mock.calls[0]?.[0] ?? '');
    expect(message.length).toBeLessThan(400);
    expect(message).toContain('5000 个字符');
  });

  it('尾部只有空白时不告警', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    parseJsonLoose('{"ok":true}\n\n  \n');
    expect(warn).not.toHaveBeenCalled();
  });

  it('字符串里的括号不参与配对', () => {
    expect(parseJsonLoose<{ a: string }>('{"a":"} not the end"}')).toEqual({ a: '} not the end' });
  });

  it('转义引号不提前结束字符串', () => {
    expect(parseJsonLoose<{ a: string }>('{"a":"say \\"hi\\""}')).toEqual({ a: 'say "hi"' });
  });

  it('没有 JSON 时抛错', () => {
    expect(() => parseJsonLoose('<html>502</html>')).toThrow('响应中没有 JSON');
  });

  it('JSON 不完整时抛错', () => {
    expect(() => parseJsonLoose('{"ok":true,')).toThrow('JSON 不完整');
  });
});
