import { describe, it, expect } from 'vitest';
import { REQUEST_TIMEOUT_MESSAGE, messageForError } from './useDivination';

describe('messageForError 排盘错误文案', () => {
  it('HTTP 502 → 服务暂时不可用（502）', () => {
    expect(messageForError(new Error('API 请求失败: 502'))).toBe('服务暂时不可用（502）。请检查网络后重试。');
  });

  it('其他 4xx/5xx → 排盘服务返回 <状态码>', () => {
    expect(messageForError(new Error('API 请求失败: 500'))).toBe('排盘服务返回 500。请稍后重试。');
    expect(messageForError(new Error('API 请求失败: 400'))).toBe('排盘服务返回 400。请稍后重试。');
    expect(messageForError(new Error('API 请求失败: 429'))).toBe('排盘服务返回 429。请稍后重试。');
  });

  it('Failed to fetch → 无法连接排盘服务', () => {
    expect(messageForError(new Error('Failed to fetch'))).toBe('无法连接排盘服务。请检查网络后重试。');
  });

  it('未知类型错误 → 兜底文案', () => {
    expect(messageForError('boom')).toBe('未知错误，请稍后重试。');
    expect(messageForError({ code: 500 })).toBe('未知错误，请稍后重试。');
  });

  it('30 秒超时文案为独立常量，不走 messageForError 网络错误分支', () => {
    expect(REQUEST_TIMEOUT_MESSAGE).toBe('排盘请求超时（30 秒）。请检查网络后重试。');
  });
});
