/**
 * 传统三枚钱法：字为阴（2），背为阳（3）。一背为单（少阳），二背为拆（少阴）。
 * 0 背=6 老阴，1 背=7 少阳，2 背=8 少阴，3 背=9 老阳。
 */
export function coinValueForBacks(backs: number): number {
  return [6, 7, 8, 9][backs] ?? 0;
}
