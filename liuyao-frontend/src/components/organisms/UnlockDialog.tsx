import { useEffect, useId, useRef, useState } from 'react';
import Dialog from '../atoms/Dialog';
import { requestUnlock } from '../../lib/unlock';

export interface UnlockDialogProps {
  readonly open: boolean;
  readonly onClose: () => void;
  /** 解锁成功：上层接着跑原本要跑的解卦 */
  readonly onUnlocked: () => void;
}

/**
 * 访问口令输入框（#71）。
 *
 * 排盘不需要口令，所以这里只挡「解卦」。口令错误会显示服务端给的人话
 * （错口令 / 次数过多 / 未启用），不把 HTTP 状态码直接抛给用户。
 */
export default function UnlockDialog({ open, onClose, onUnlocked }: UnlockDialogProps) {
  const inputId = useId();
  const hintId = useId();
  const [password, setPassword] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // state 在同一 tick 里不会立刻更新，光靠 busy 挡不住连点两次（每次错口令都白扣一次失败计数）
  const busyRef = useRef(false);

  // 每次打开都清空：上一次输错的残留在输入框里既没意义也不安全
  useEffect(() => {
    if (open) {
      setPassword('');
      setError(null);
      setBusy(false);
      busyRef.current = false;
    }
  }, [open]);

  const submit = async () => {
    if (busyRef.current) return;
    // 只判"是不是空的"，发送时用原始值：口令首尾的空格也是口令的一部分，
    // 这里 trim 掉就会出现"我明明输对了却一直错"
    if (!password.trim()) {
      setError('请输入访问口令');
      return;
    }
    busyRef.current = true;
    setBusy(true);
    setError(null);
    try {
      await requestUnlock(password);
      busyRef.current = false;
      setBusy(false);
      onUnlocked();
    } catch (err) {
      setError(err instanceof Error ? err.message : '解锁失败，请稍后再试');
      busyRef.current = false;
      setBusy(false);
    }
  };

  return (
    <Dialog
      open={open}
      title="输入访问口令"
      onClose={onClose}
      footer={(
        <div className="flex flex-wrap items-center justify-end gap-2">
          <button
            type="button"
            onClick={onClose}
            className="min-h-11 rounded-lg border border-border px-4 text-sm font-semibold text-text-secondary transition-colors hover:bg-background"
          >
            取消
          </button>
          <button
            type="button"
            onClick={() => { void submit(); }}
            disabled={busy}
            className="min-h-11 rounded-lg bg-primary px-4 text-sm font-semibold text-white transition-opacity disabled:opacity-50"
          >
            {busy ? '校验中…' : '解锁解卦'}
          </button>
        </div>
      )}
    >
      <form
        className="space-y-3"
        onSubmit={(event) => {
          event.preventDefault();
          void submit();
        }}
      >
        <p>本站的解卦功能需要访问口令。<strong className="text-text">排盘不受影响</strong>，不输口令也可以正常起卦与查看卦象。</p>
        <label htmlFor={inputId} className="block text-xs font-semibold text-text-secondary">访问口令</label>
        <input
          id={inputId}
          type="password"
          value={password}
          autoComplete="current-password"
          aria-describedby={hintId}
          aria-invalid={error ? 'true' : undefined}
          onChange={(event) => setPassword(event.target.value)}
          className="w-full rounded-lg border border-border bg-background px-3 py-2 text-sm text-text outline-none focus:border-primary"
          placeholder="向站长索取"
        />
        <p id={hintId} className="text-xs text-text-muted">
          口令只在解锁时用一次，之后浏览器会保存一张票据；换掉口令后旧票据立即失效。
        </p>
        {error && (
          <p role="alert" className="rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-700">
            {error}
          </p>
        )}
        {/* 回车提交：对话框里的 form 需要一个可聚焦的提交按钮，这里用隐藏按钮兜住键盘操作 */}
        <button type="submit" className="sr-only">提交</button>
      </form>
    </Dialog>
  );
}
