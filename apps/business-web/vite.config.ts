import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// Dev proxy to the Laravel API (php artisan serve on :8000). Production serves the SPA and API on the same origin.
export default defineConfig({
  plugins: [vue()],
  server: { port: 5173, proxy: { '/api': 'http://127.0.0.1:8000' } },
  build: { sourcemap: 'hidden' },
})
