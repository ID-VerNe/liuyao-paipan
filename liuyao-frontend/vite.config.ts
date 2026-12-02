import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    proxy: {
      '/api.php': {
        target: 'http://localhost:8080',
        changeOrigin: true,
      },
      '/agent.php': {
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
})