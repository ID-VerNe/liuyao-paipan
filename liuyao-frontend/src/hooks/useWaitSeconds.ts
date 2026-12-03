import { useEffect, useState } from 'react';

/**
 * 排盘等待秒数：
 * - `loading` 进入 true 或同一轮 loading 内请求代次（`generation`）变化时，从 0 重新计数；
 * - `loading` 结束归零冻结。
 * 代次变化覆盖「已 loading 时再次重排」(true → true) 的边界，避免沿用上次累计秒数。
 */
export function useWaitSeconds(loading: boolean, generation: number): number {
  const [waitSeconds, setWaitSeconds] = useState(0);

  useEffect(() => {
    if (!loading) {
      setWaitSeconds(0);
      return;
    }
    setWaitSeconds(0);
    const timer = window.setInterval(() => setWaitSeconds((value) => value + 1), 1000);
    return () => window.clearInterval(timer);
  }, [loading, generation]);

  return waitSeconds;
}
