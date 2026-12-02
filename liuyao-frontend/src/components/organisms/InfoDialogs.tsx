import Dialog from '../atoms/Dialog';
import { GLOSSARY_TERMS } from '../../data/glossary';

interface InfoDialogProps {
  readonly open: boolean;
  readonly onClose: () => void;
}

export function PrivacyDialog({ open, onClose }: InfoDialogProps) {
  return (
    <Dialog open={open} title="隐私说明" onClose={onClose}>
      <div className="space-y-3">
        <p>你输入的问题可能包含私人信息，请只写完成本次排盘所需的内容。</p>
        <ul className="list-disc space-y-2 pl-5">
          <li>点击“起卦”时，问题与六爻结果会发送到本机排盘服务；点击“开始解卦”时，问题与盘面会发送给本机模型代理用于生成解卦稿。</li>
          <li>排盘历史只保存在当前浏览器的 localStorage，不会上传到账户或云端；最多保留 20 条。</li>
          <li>可以在“排盘历史”中逐条删除或清空；清除浏览器站点数据也会删除本地历史。</li>
          <li>页面不使用广告追踪；分享文案只在你主动点击“分享文案”时复制到剪贴板。</li>
        </ul>
        <p className="text-xs text-text-muted">如果问题涉及医疗、法律、投资或人身安全，请同时咨询相应专业人士。</p>
      </div>
    </Dialog>
  );
}

export function AboutDialog({ open, onClose }: InfoDialogProps) {
  return (
    <Dialog open={open} title="关于六爻排盘" onClose={onClose}>
      <div className="space-y-3">
        <p>这是一个基于京氏易传与增删卜易纳甲体系的辅助排盘工具：先问事，再起卦，随后可让 Agent 按盘面逐步解读。</p>
        <p>排盘结果与解卦稿用于传统文化学习和决策参考，不构成医疗、法律、投资或人身安全建议。请把最终判断留给自己。</p>
        <p>
          问题、建议或缺陷反馈可提交到
          {' '}
          <a
            href="https://github.com/ID-VerNe/liuyao-paipan/issues"
            target="_blank"
            rel="noreferrer"
            className="font-semibold text-primary underline underline-offset-4"
          >
            GitHub Issues
          </a>
          。
        </p>
      </div>
    </Dialog>
  );
}

export function GlossaryDialog({ open, onClose }: InfoDialogProps) {
  return (
    <Dialog open={open} title="名词解释" onClose={onClose}>
      <dl className="divide-y divide-border/60">
        {GLOSSARY_TERMS.map((item) => (
          <div key={item.term} className="grid gap-1 py-3 sm:grid-cols-[7rem_1fr] sm:gap-3">
            <dt className="font-headline text-sm font-black text-primary">{item.term}</dt>
            <dd className="text-sm leading-7 text-text-secondary">{item.description}</dd>
          </div>
        ))}
      </dl>
    </Dialog>
  );
}
