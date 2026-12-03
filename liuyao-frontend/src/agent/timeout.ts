/**
 * LLM 单次请求超时控制。
 *
 * - 外层 signal 负责用户停止 / 组件卸载；这里在其之外叠加 120s 超时。
 * - 超时以 `LlmTimeoutError` reject，便于上层与普通网络错误、用户中止区分。
 * - 计时器无论成功、失败还是被中止都会清理，不改变 Agent 步数 / 工具调用上限语义。
 */

export const LLM_REQUEST_TIMEOUT_MS = 120_000;

export class LlmTimeoutError extends Error {
  constructor(timeoutMs: number) {
    super(`模型响应超时（${Math.round(timeoutMs / 1000)} 秒），已保留当前推理记录，可重试或重新解卦`);
    this.name = 'LlmTimeoutError';
  }
}

/** 判别是否为 LLM 响应超时错误（区别于用户中止与普通网络错误）。 */
export function isTimeoutError(err: unknown): err is LlmTimeoutError {
  return err instanceof LlmTimeoutError;
}

/**
 * 在外部 signal 之外叠加超时竞态：
 * - 超时触发：以 `LlmTimeoutError` reject；
 * - 外部 signal 中止：原样透传外部 abort reason，不包成超时；
 * - 正常完成：按原值 resolve。
 * 定时器在 settle / abort 后一律清理。
 */
export function withTimeout<T>(
  run: (signal: AbortSignal) => Promise<T>,
  timeoutMs: number,
  external?: AbortSignal,
): Promise<T> {
  return new Promise<T>((resolve, reject) => {
    const controller = new AbortController();
    let settled = false;

    const timer = window.setTimeout(() => {
      if (settled) return;
      controller.abort(new LlmTimeoutError(timeoutMs));
    }, timeoutMs);

    const cleanup = () => {
      window.clearTimeout(timer);
      external?.removeEventListener('abort', handleExternalAbort);
    };

    const handleExternalAbort = () => {
      if (settled) return;
      controller.abort(external?.reason);
    };

    if (external) {
      if (external.aborted) {
        controller.abort(external.reason);
      } else {
        external.addEventListener('abort', handleExternalAbort);
      }
    }

    controller.signal.addEventListener('abort', () => {
      if (settled) return;
      settled = true;
      cleanup();
      const reason = controller.signal.reason;
      reject(reason instanceof Error ? reason : new Error(String(reason ?? 'aborted')));
    });

    run(controller.signal).then(
      (value) => {
        if (settled) return;
        settled = true;
        cleanup();
        resolve(value);
      },
      (err) => {
        if (settled) return;
        settled = true;
        cleanup();
        reject(err);
      },
    );
  });
}
