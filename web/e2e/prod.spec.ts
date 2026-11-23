import { expect, test } from '@playwright/test'
import { gzipSync } from 'node:zlib'
import { ADMIN_PASSWORD } from './server-env'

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

// Админка (4.8): код живёт в отдельном чанке, посетители его не скачивают, а /admin — не «посетитель».
test('бандл посетителя без админки, начальный JS в бюджете; /admin — отдельный чанк без cookie и статистики', async ({ page, request, browser }) => {
  const js: string[] = []
  page.on('response', (r) => {
    const p = new URL(r.url()).pathname
    if (p.startsWith('/assets/') && p.endsWith('.js')) js.push(p)
  })
  await page.goto('/')
  await expect(page.getByRole('heading', { level: 1 })).toContainText('Узнайте свой IQ')
  await page.waitForLoadState('networkidle')
  expect(js.length).toBeGreaterThan(0)
  expect(js.some((p) => p.includes('AdminApp'))).toBe(false)
  let gz = 0
  for (const p of js) {
    const body = await (await request.get(p)).body()
    const text = body.toString('utf8')
    expect(text, p).not.toContain('/api/admin')
    expect(text, p).not.toContain('Вход в админку')
    gz += gzipSync(body).length
  }
  expect(gz, `начальный JS, gzip: ${gz} байт`).toBeLessThanOrEqual(90 * 1024)

  // Страница админки: noindex, без cookie посетителя; в чистом контексте, чтобы cookie главной не мешала.
  const fresh = await browser.newContext({ baseURL: page.url() })
  const clean = await fresh.newPage()
  const res = await clean.goto('/admin')
  expect(res!.headers()['x-robots-tag']).toBe('noindex')
  expect(res!.headers()['set-cookie']).toBeUndefined()
  expect(await clean.locator('meta[name="robots"]').first().getAttribute('content')).toBe('noindex')
  await fresh.close()

  // Вход и экраны: чанк админки грузится своим файлом, CSP не нарушается, статистика не отправляется.
  const admin = await (await browser.newContext({ baseURL: page.url() })).newPage()
  const adminJs: string[] = []
  const collected: string[] = []
  const problems: string[] = []
  admin.on('response', (r) => {
    const p = new URL(r.url()).pathname
    if (p.startsWith('/assets/') && p.endsWith('.js')) adminJs.push(p)
  })
  admin.on('request', (r) => { if (r.url().endsWith('/api/collect')) collected.push(r.url()) })
  admin.on('console', (m) => { if (['error', 'warning'].includes(m.type()) && !m.text().includes('401')) problems.push(m.text()) })
  admin.on('pageerror', (e) => problems.push(e.message))
  await admin.addInitScript(() => {
    ;(window as unknown as { __csp: string[] }).__csp = []
    document.addEventListener('securitypolicyviolation', (e) => (window as unknown as { __csp: string[] }).__csp.push(`${e.violatedDirective} ${e.blockedURI}`))
  })
  await admin.goto('/admin')
  await expect(admin.getByRole('heading', { name: 'Вход в админку' })).toBeVisible()
  expect(adminJs.some((p) => p.includes('AdminApp'))).toBe(true)
  await admin.getByLabel('Пароль').fill(ADMIN_PASSWORD)
  await admin.getByRole('button', { name: 'Войти' }).click()
  await expect(admin.getByRole('heading', { name: 'Воронка' })).toBeVisible()
  await admin.getByRole('link', { name: 'Вопросы' }).click()
  await expect(admin.getByRole('heading', { name: 'Где бросают тест' })).toBeVisible()
  expect(await admin.evaluate(() => (window as unknown as { __csp: string[] }).__csp)).toEqual([])
  expect(collected).toEqual([])
  expect(problems).toEqual([])
})
