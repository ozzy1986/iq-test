import { defineConfig, devices } from '@playwright/test'
import { serverEnv } from './e2e/server-env'

// Боевая сборка: только php -S с dev-router, без Vite. Предварительно: npm run build.
const port = Number(process.env.E2E_API_PORT ?? 8130)
const env = serverEnv(`http://127.0.0.1:${port}`)

export default defineConfig({
  testDir: 'e2e',
  testMatch: 'prod.spec.ts',
  timeout: 60_000,
  workers: 1,
  reporter: 'list',
  use: { baseURL: `http://127.0.0.1:${port}` },
  projects: [
    { name: 'mobile', use: { ...devices['Pixel 7'] } },
    { name: 'desktop', use: { viewport: { width: 1280, height: 800 } } },
  ],
  webServer: {
    command: `php tools/e2e-reset.php && php -S 127.0.0.1:${port} -t public_html tools/dev-router.php`,
    cwd: '..',
    url: `http://127.0.0.1:${port}/api/health`,
    env,
    reuseExistingServer: false,
  },
})
