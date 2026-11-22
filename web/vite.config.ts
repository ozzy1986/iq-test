import react from '@vitejs/plugin-react'
import { mkdirSync, renameSync, rmSync } from 'node:fs'
import { resolve } from 'node:path'
import { defineConfig, type Plugin } from 'vite'

const PUBLIC = resolve(__dirname, '../public_html')
const VIEWS = resolve(__dirname, '../app/views')

/**
 * Сборка кладёт JS/CSS/шрифты в public_html/assets (их отдаёт nginx хостинга), а HTML-шаблон —
 * в app/views/app.html: страницу отдаёт public_html/index.php вместе с заголовками безопасности.
 * public_html целиком не очищается — там лежат api.php, index.php и .htaccess.
 */
function phpLayout(): Plugin {
  return {
    name: 'php-layout',
    apply: 'build',
    buildStart() {
      rmSync(resolve(PUBLIC, 'assets'), { recursive: true, force: true })
    },
    closeBundle() {
      mkdirSync(VIEWS, { recursive: true })
      renameSync(resolve(PUBLIC, 'index.html'), resolve(VIEWS, 'app.html'))
    },
  }
}

export default defineConfig({
  plugins: [react(), phpLayout()],
  build: {
    outDir: PUBLIC,
    emptyOutDir: false,
    assetsDir: 'assets',
  },
  server: {
    port: 5173,
    proxy: { '/api': `http://127.0.0.1:${process.env.API_PORT ?? 8130}` },
  },
})
