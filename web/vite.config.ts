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

/**
 * Шрифты, которые нужны на первом экране (latin и cyrillic), грузятся сразу из <head>, а не после разбора CSS:
 * иначе цепочка HTML → CSS → шрифт добавляет круг запросов к первой отрисовке текста.
 * crossorigin обязателен даже для своего домена — шрифты запрашиваются в анонимном CORS-режиме.
 */
function preloadFonts(): Plugin {
  return {
    name: 'preload-fonts',
    apply: 'build',
    transformIndexHtml: {
      order: 'post',
      handler(_html, ctx) {
        return Object.keys(ctx.bundle ?? {})
          .filter((file) => /\/onest-(latin|cyrillic)-[\w-]+\.woff2$/.test(file))
          .map((file) => ({
            tag: 'link',
            attrs: { rel: 'preload', as: 'font', type: 'font/woff2', href: `/${file}`, crossorigin: '' },
            injectTo: 'head-prepend' as const,
          }))
      },
    },
  }
}

export default defineConfig({
  plugins: [react(), phpLayout(), preloadFonts()],
  build: {
    outDir: PUBLIC,
    emptyOutDir: false,
    assetsDir: 'assets',
    // Шрифты не вшиваются в CSS base64-строкой: CSS блокирует первую отрисовку, а крошечный шрифт грузится отдельно.
    assetsInlineLimit: (file) => (file.endsWith('.woff2') ? false : undefined),
  },
  server: {
    port: 5173,
    proxy: { '/api': `http://127.0.0.1:${process.env.API_PORT ?? 8130}` },
  },
})
