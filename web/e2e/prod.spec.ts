import { expect, test } from '@playwright/test'

// Боевая сборка без Vite: страницу отдаёт public_html/index.php, статику — встроенный сервер.
// Запуск: npm run build && npm run test:e2e:prod

type Win = { __csp: string[] }

test('сборка: CSP без нарушений, ассеты грузятся, API работает', async ({ page }) => {
  const problems: string[] = []
  page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) problems.push(`${m.type()}: ${m.text()}`) })
  page.on('pageerror', (e) => problems.push(`pageerror: ${e.message}`))
  page.on('requestfailed', (r) => problems.push(`failed: ${r.url()}`))
  const assets: number[] = []
  page.on('response', (r) => { if (new URL(r.url()).pathname.startsWith('/assets/')) assets.push(r.status()) })
  await page.addInitScript(() => {
    ;(window as unknown as Win).__csp = []
    document.addEventListener('securitypolicyviolation', (e) => (window as unknown as Win).__csp.push(`${e.violatedDirective} ${e.blockedURI}`))
  })

  const res = await page.goto('/')
  const csp = res!.headers()['content-security-policy'] ?? ''
  expect(csp).toContain("script-src 'self'")
  expect(csp).toContain("style-src 'self'")
  expect(csp).not.toContain('unsafe-inline')
  expect(res!.headers()['x-frame-options']).toBe('DENY')
  await expect(page.getByRole('heading', { level: 1 })).toContainText('Узнайте свой IQ')
  expect(assets.length).toBeGreaterThanOrEqual(2) // js + css (+ шрифты)
  expect(assets.every((s) => s === 200)).toBe(true)

  await page.locator('main').getByRole('button', { name: 'Начать тест' }).first().click()
  await expect(page.getByText('Вопрос 1 из 30')).toBeVisible()
  await page.reload() // глубокая ссылка отдаётся через index.php; прохождение открывается по cookie профиля
  await expect(page.getByText('Вопрос 1 из 30')).toBeVisible()
  expect((await page.context().cookies()).some((c) => /^(__Host-)?iq_p$/.test(c.name) && c.httpOnly)).toBe(true)

  expect(await page.evaluate(() => (window as unknown as Win).__csp)).toEqual([])
  expect(problems).toEqual([])
})
