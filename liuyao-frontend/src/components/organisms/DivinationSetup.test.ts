import { describe, it, expect } from 'vitest';
import { coinValueForBacks } from '../../lib/coin';

describe('coinValueForBacks', () => {
  it('按传统钱法映射背数（背=3 阳，字=2 阴）', () => {
    expect(coinValueForBacks(0)).toBe(6); // 三字：老阴
    expect(coinValueForBacks(1)).toBe(7); // 一背二字：少阳
    expect(coinValueForBacks(2)).toBe(8); // 二背一字：少阴
    expect(coinValueForBacks(3)).toBe(9); // 三背：老阳
  });
});
