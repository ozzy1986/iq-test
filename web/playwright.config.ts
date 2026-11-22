import { defineConfig, devices } from '@playwright/test'

// Тесты сами поднимают PHP-API на чистой базе iq_e2e* и dev-сервер фронтенда.
// Для параллельных прогонов в разных worktree задайте свои E2E_DB, E2E_API_PORT и E2E_WEB_PORT.
const db = process.env.E2E_DB ?? 'iq_e2e'
const apiPort = Number(process.env.E2E_API_PORT ?? 8130)
const webPort = Number(process.env.E2E_WEB_PORT ?? 5173)
const env = {
  IQ_ENV: 'test',
  IQ_DB_NAME: db,
  IQ_DB_HOST: '127.0.0.1',
  IQ_DB_USER: 'iq',
  IQ_DB_PASS: 'iq-local-dev',
  IQ_ORIGIN: `http://localhost:${webPort}`,
  IQ_SECRET: 'e2e-secret-0123456789abcdef0123456789abcdef',
}

export default defineConfig({
  testDir: 'e2e',
  testIgnore: 'prod.spec.ts', // боевая сборка проверяется отдельным конфигом
  timeout: 120_000,
  workers: 1,
  reporter: 'list',
  use: { baseURL: `http://localhost:${webPort}`, trace: 'retain-on-failure' },
  projects: [
    { name: 'mobile', use: { ...devices['Pixel 7'] } },
    { name: 'desktop', use: { viewport: { width: 1280, height: 800 } } },
  ],
  webServer: [
    {
      command: `php tools/e2e-reset.php && php -S 127.0.0.1:${apiPort} -t public_html tools/dev-router.php`,
      cwd: '..',
      url: `http://127.0.0.1:${apiPort}/api/health`,
      env,
      reuseExistingServer: false,
    },
    {
      command: `npx vite --port ${webPort} --strictPort`,
      url: `http://localhost:${webPort}`,
      env: { API_PORT: String(apiPort) },
      reuseExistingServer: false,
    },
  ],
})
