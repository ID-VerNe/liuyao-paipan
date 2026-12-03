import { defineConfig, type Plugin } from 'vitest/config'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'
import { injectCspHtml } from './src/lib/csp.ts'

/**
 * 只在 build 产物里注入 CSP meta。
 *
 * dev 下不能注入：HMR 走 ws://localhost:5173，会被 `connect-src 'self'` 挡掉；
 * 而"宿主机往响应里塞广告/脚本"只发生在线上，dev 页面没有这个风险。
 *
 * 真正的实现是 `src/lib/csp.ts` 里的 `injectCspHtml()`，这样单测能覆盖到注入本身
 * （插件只在 build 时跑，CI 的 `pnpm test` 不构建）。
 */
function injectCsp(): Plugin {
  return {
    name: 'liuyao-inject-csp',
    apply: 'build',
    transformIndexHtml: (html: string) => injectCspHtml(html),
  }
}

export default defineConfig({
  plugins: [react(), tailwindcss(), injectCsp()],
  server: {
    proxy: {
      '/api.php': {
        target: 'http://localhost:8080',
        changeOrigin: true,
      },
      '/tools.php': {
        target: 'http://localhost:8080',
        changeOrigin: true,
      },
      '/llm.php': {
        target: 'http://localhost:8080',
        changeOrigin: true,
      },
    },
  },
  test: {
    environment: 'jsdom',
    setupFiles: './src/test/setup.ts',
    globals: false,
    css: false,
  },
})
