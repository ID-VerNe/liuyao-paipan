import '@testing-library/jest-dom/vitest';
import { afterEach } from 'vitest';
import { cleanup } from '@testing-library/react';

// globals: false 时 Testing Library 不会自动注册 cleanup，这里手动清理 DOM。
afterEach(() => {
  cleanup();
});
