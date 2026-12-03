import { describe, it, expect } from 'vitest';
import { render, screen } from '@testing-library/react';
import ResultActions from './ResultActions';

const noop = () => {};

function renderActions(props: Partial<Parameters<typeof ResultActions>[0]> = {}) {
  return render(
    <ResultActions
      canCopy={false}
      canShare
      copied={false}
      shareState="idle"
      loading={false}
      onCopy={noop}
      onShare={noop}
      onRecast={noop}
      {...props}
    />,
  );
}

describe('ResultActions 复制门禁与禁用态', () => {
  it('canCopy=false：不渲染复制按钮，仅保留分享与重新排盘', () => {
    renderActions({ canCopy: false });
    expect(screen.queryByRole('button', { name: /复制全部|已复制/ })).toBeNull();
    expect(screen.getByRole('button', { name: /分享文案/ })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /重新排盘/ })).toBeInTheDocument();
  });

  it('loading=true：复制 / 分享 / 重新排盘三个按钮均 disabled', () => {
    renderActions({ canCopy: true, loading: true });
    expect(screen.getByRole('button', { name: /复制全部/ })).toBeDisabled();
    expect(screen.getByRole('button', { name: /分享文案/ })).toBeDisabled();
    expect(screen.getByRole('button', { name: /重新排盘/ })).toBeDisabled();
  });

  it('canCopy=false 且 copyHint：显示示例盘不可复制提示', () => {
    renderActions({ canCopy: false, copyHint: '示例盘不参与复制' });
    expect(screen.getByText('示例盘不参与复制')).toBeInTheDocument();
  });

  it('canCopy=true 且非 loading：排盘后无需解卦即可复制', () => {
    renderActions({ canCopy: true, loading: false });
    const button = screen.getByRole('button', { name: /复制全部/ });
    expect(button).toBeEnabled();
    expect(button).toHaveAttribute(
      'title',
      '包含排盘与已锁定问题；解卦完成后会追加完整解卦稿',
    );
  });
});
