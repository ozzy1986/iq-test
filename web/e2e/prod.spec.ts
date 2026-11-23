import { expect, test, type Page } from '@playwright/test'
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

  await page.locator('#test .option').first().click()
  await expect(page.getByText('Вопрос 2 из 30')).toBeVisible()
  await page.reload() // глубокая ссылка отдаётся через index.php; прохождение открывается по cookie профиля
  await expect(page.getByText('Вопрос 2 из 30')).toBeVisible()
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

// ---- Главная с тестом на первом экране и режим фокуса (задачи 5.1, 5.2) ----

const UUID_PATH = /\/t\/[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/

/** Запросы к API страницы (метод и путь) и тела POST /api/sessions. */
function watchApi(page: Page) {
  const calls: string[] = []
  const creates: Record<string, unknown>[] = []
  page.on('request', (r) => {
    const path = new URL(r.url()).pathname
    if (!path.startsWith('/api/')) return
    calls.push(`${r.method()} ${path}`)
    if (r.method() === 'POST' && path === '/api/sessions') creates.push(r.postDataJSON() ?? {})
  })
  return { calls, creates }
}

function watchProblems(page: Page) {
  const problems: string[] = []
  page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) problems.push(`${m.type()}: ${m.text()}`) })
  page.on('pageerror', (e) => problems.push(`pageerror: ${e.message}`))
  return problems
}

test('первый экран: задание без запросов к API, первый ответ превращает главную в тест', async ({ page }) => {
  const problems = watchProblems(page)
  const api = watchApi(page)
  await page.addInitScript(() => {
    ;(window as unknown as Win).__csp = []
    document.addEventListener('securitypolicyviolation', (e) => (window as unknown as Win).__csp.push(`${e.violatedDirective} ${e.blockedURI}`))
  })
  await page.goto('/')

  // Задание пришло в HTML блоком данных; CSP (script-src 'self') чтению не мешает.
  expect(await page.locator('script#iq-first[type="application/json"]').count()).toBe(1)
  await expect(page.getByRole('heading', { level: 1 })).toContainText('Узнайте свой IQ')
  const block = page.locator('#test')
  await expect(block.getByRole('heading', { level: 2 })).toBeVisible()
  await expect(block.getByText('Вопрос 1 из 30')).toBeVisible()
  // Всё задание — до последнего варианта — на первом экране.
  const bottom = await page.evaluate(() => [...document.querySelectorAll('#test .option')].at(-1)!.getBoundingClientRect().bottom)
  expect(bottom).toBeLessThanOrEqual(page.viewportSize()!.height)
  await expect(page.locator('.nav-cta')).toBeHidden() // задание видно — кнопка в шапке не нужна
  expect(await page.evaluate(() => document.title)).toBe('IQ-тест онлайн — 30 заданий на логику и мышление')

  await page.waitForTimeout(300)
  // До ответа — только статистика: ни прохождения, ни тарифа (цены тоже пришли со страницей).
  expect(api.calls.filter((c) => !/^POST \/api\/(events|collect)$/.test(c))).toEqual([])
  await expect(page.getByText(/7 дней за 29 ₽, затем 399 ₽ в месяц/)).toBeVisible()

  await block.locator('.option').nth(1).click()
  await expect(page).toHaveURL(UUID_PATH)
  await expect(page.getByText('Вопрос 2 из 30')).toBeVisible()
  await expect(page.getByRole('heading', { level: 1, name: 'Узнайте свой IQ' })).toHaveCount(0)
  await expect(page.getByText('Как это устроено')).toHaveCount(0)
  await expect(page.getByRole('button', { name: '← Назад' })).toBeEnabled()
  expect(api.creates).toHaveLength(1)
  const first = api.creates[0].first as { token: string; option: number; ms: number }
  expect(first.option).toBe(1)
  expect(first.token).toMatch(/^[A-Za-z0-9_-]{76}$/)
  expect(Number.isInteger(first.ms)).toBe(true)
  expect(api.calls.filter((c) => c.startsWith('GET /api/sessions'))).toEqual([]) // состояние пришло с ответом
  const id = page.url().split('/t/')[1]

  // Ответ на первое задание сохранён: «Назад» внутри теста показывает его выбранным.
  await page.getByRole('button', { name: '← Назад' }).click()
  await expect(page.getByText('Вопрос 1 из 30')).toBeVisible()
  await expect(page.locator('.option.selected')).toHaveCount(1)
  await expect(page.locator('.option').nth(1)).toHaveClass(/selected/)
  await page.getByRole('button', { name: 'Далее →' }).click()
  await page.locator('.option').first().click()
  await expect(page.getByText('Вопрос 3 из 30')).toBeVisible()

  // «Назад» браузера: главная, второго «свежего» задания нет — предлагает продолжить.
  await page.goBack()
  await expect(page).toHaveURL(/\/$/)
  await expect(page.getByRole('button', { name: 'Незаконченный тест: 2 из 30 · Продолжить →' })).toBeVisible()
  await expect(page.locator('#test .option')).toHaveCount(0)
  await page.locator('#test').getByRole('button', { name: 'Продолжить тест' }).click()
  await expect(page).toHaveURL(new RegExp(`/t/${id}$`))
  await expect(page.getByText('Вопрос 3 из 30')).toBeVisible()

  // Перезагрузка /t/<id> восстанавливает прохождение.
  await page.reload()
  await expect(page.getByText('Вопрос 3 из 30')).toBeVisible()
  expect(api.creates).toHaveLength(1)

  expect(await page.evaluate(() => (window as unknown as Win).__csp)).toEqual([])
  expect(problems).toEqual([])
})

test('шапка: «Начать тест» появляется, когда задание ушло с экрана, и возвращает к нему', async ({ page }) => {
  const problems = watchProblems(page)
  await page.goto('/')
  const cta = page.locator('.nav-cta')
  await expect(cta).toBeHidden()
  await page.getByRole('heading', { name: 'Вопросы' }).scrollIntoViewIfNeeded()
  await expect(cta).toBeVisible()
  await expect(cta).toHaveText('Начать тест')
  await cta.click()
  await expect(page.locator('#test .option').first()).toBeInViewport()
  await expect(cta).toBeHidden()
  expect(problems).toEqual([])
})

test('незаконченный тест: шапка и главная предлагают «Продолжить тест»', async ({ page }) => {
  await page.goto('/')
  await page.locator('#test .option').first().click()
  await expect(page.getByText('Вопрос 2 из 30')).toBeVisible()
  const id = page.url().split('/t/')[1]

  // Новый заход на главную (сервер говорит, что тест не завершён): свежее задание есть, но и путь назад — тоже.
  await page.goto('/')
  await expect(page.locator('#test .option').first()).toBeVisible()
  await expect(page.getByRole('button', { name: 'Незаконченный тест: 1 из 30 · Продолжить →' })).toBeVisible()
  await page.getByRole('heading', { name: 'Вопросы' }).scrollIntoViewIfNeeded()
  const cta = page.locator('.nav-cta')
  await expect(cta).toHaveText('Продолжить тест')
  await cta.click()
  await expect(page).toHaveURL(new RegExp(`/t/${id}$`))
  await expect(page.getByText('Вопрос 2 из 30')).toBeVisible()
})

test('устаревшее задание (422) — тест всё равно начинается, с новым первым вопросом', async ({ page }) => {
  const api = watchApi(page)
  await page.route('**/api/sessions', async (route) => {
    if (route.request().postDataJSON()?.first)
      return route.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ detail: 'Задание устарело, обновите страницу' }) })
    return route.continue()
  })
  await page.goto('/')
  await page.locator('#test .option').first().click()
  await expect(page).toHaveURL(UUID_PATH)
  await expect(page.getByText('Вопрос 1 из 30')).toBeVisible()
  await expect(page.getByRole('button', { name: '← Назад' })).toBeDisabled()
  expect(api.creates.map((b) => 'first' in b)).toEqual([true, false])
})

test('без анимаций (prefers-reduced-motion) переход мгновенный; бот получает главную без задания', async ({ page, browser }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' })
  await page.goto('/')
  const started = Date.now()
  await page.locator('#test .option').first().click()
  await expect(page.getByText('Вопрос 2 из 30')).toBeVisible()
  expect(Date.now() - started).toBeLessThan(5000)

  const bot = await browser.newContext({ userAgent: 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', baseURL: page.url() })
  const p = await bot.newPage()
  await p.goto('/')
  await expect(p.getByRole('heading', { level: 1 })).toContainText('Узнайте свой IQ')
  expect(await p.locator('script#iq-first').count()).toBe(0)
  await expect(p.locator('#test').getByRole('button', { name: 'Начать тест' })).toBeVisible()
  await bot.close()
})

test('первый экран без сдвигов вёрстки (CLS ≈ 0)', async ({ page }) => {
  await page.addInitScript(() => {
    ;(window as unknown as { __cls: number }).__cls = 0
    new PerformanceObserver((list) => {
      for (const e of list.getEntries() as (PerformanceEntry & { value: number; hadRecentInput: boolean })[])
        if (!e.hadRecentInput) (window as unknown as { __cls: number }).__cls += e.value
    }).observe({ type: 'layout-shift', buffered: true })
  })
  await page.goto('/')
  await expect(page.locator('#test .option').first()).toBeVisible()
  await page.waitForLoadState('networkidle')
  await page.waitForTimeout(500)
  const cls = await page.evaluate(() => (window as unknown as { __cls: number }).__cls)
  expect(cls, `CLS ${cls}`).toBeLessThan(0.02)
})

// ---- Мобильная вёрстка во встроенном браузере Telegram (задача 5.4) ----

// Android WebView (маркер «; wv)») и iOS WKWebView (без токена Safari): сервер не считает их ботами.
const ANDROID_WV = 'Mozilla/5.0 (Linux; Android 13; Pixel 6a; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/120.0.6099.230 Mobile Safari/537.36'
const IOS_WV = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148'
const PHONES = [
  { name: '360x640', width: 360, height: 640, ua: ANDROID_WV },
  { name: '375x667', width: 375, height: 667, ua: IOS_WV },
  { name: '390x844', width: 390, height: 844, ua: IOS_WV },
  { name: '412x915', width: 412, height: 915, ua: ANDROID_WV },
]

for (const phone of PHONES) {
  test(`телефон ${phone.name}: без горизонтальной прокрутки, задание с вариантами целиком на первом экране`, async ({ browser }, info) => {
    const context = await browser.newContext({
      baseURL: info.project.use.baseURL, viewport: { width: phone.width, height: phone.height },
      userAgent: phone.ua, isMobile: true, hasTouch: true,
    })
    const page = await context.newPage()
    // Несколько раз: первое задание каждый раз другое (ряд, матрица, логика, слова), и каждое должно помещаться.
    for (let i = 0; i < 4; i++) {
      await page.goto('/')
      await expect(page.locator('#test .option').first()).toBeVisible()
      const m = await page.evaluate(() => ({
        overflow: document.documentElement.scrollWidth - innerWidth,
        bottom: Math.max(...[...document.querySelectorAll('#test .option')].map((o) => o.getBoundingClientRect().bottom)),
        small: [...document.querySelectorAll('button, summary, a')]
          .map((el) => ({ el, r: el.getBoundingClientRect() }))
          .filter(({ r }) => r.width > 0 && r.top >= 0 && r.top < innerHeight && r.height < 44)
          .map(({ el }) => el.className || el.textContent!.slice(0, 20)),
      }))
      expect(m.overflow, 'горизонтальная прокрутка').toBeLessThanOrEqual(0)
      expect(m.bottom, 'нижний вариант ответа ниже края экрана').toBeLessThanOrEqual(phone.height)
      expect(m.small, 'кнопки ниже 44 px').toEqual([])
    }
    await context.close()
  })
}

test('альбомный телефон 844×390: без горизонтальной прокрутки, зоны нажатия не меньше 44 px', async ({ browser }, info) => {
  const context = await browser.newContext({
    baseURL: info.project.use.baseURL, viewport: { width: 844, height: 390 }, userAgent: ANDROID_WV, isMobile: true, hasTouch: true,
  })
  const page = await context.newPage()
  await page.goto('/')
  await expect(page.locator('#test .option').first()).toBeVisible()
  await page.locator('.nav-cta').evaluate((el) => el.classList.add('shown')) // кнопка в шапке — самый низкий элемент
  const m = await page.evaluate(() => ({
    overflow: document.documentElement.scrollWidth - innerWidth,
    small: [...document.querySelectorAll('button, summary')].filter((el) => el.getBoundingClientRect().height < 44).map((el) => el.className || el.textContent),
  }))
  expect(m.overflow).toBeLessThanOrEqual(0)
  expect(m.small).toEqual([])
  await context.close()
})

test('шрифты: два preload-файла (latin, cyrillic), лишние подмножества не грузятся, до 30 КБ', async ({ page }) => {
  const fonts: string[] = []
  page.on('response', (r) => { if (r.url().endsWith('.woff2')) fonts.push(new URL(r.url()).pathname) })
  const res = await page.goto('/')
  const html = await res!.text()
  const preloaded = [...html.matchAll(/<link rel="preload" as="font" type="font\/woff2" href="([^"]+)" crossorigin/g)].map((m) => m[1])
  expect(preloaded).toHaveLength(2)
  expect(preloaded.some((p) => p.includes('onest-latin'))).toBe(true)
  expect(preloaded.some((p) => p.includes('onest-cyrillic'))).toBe(true)
  await expect(page.getByRole('heading', { level: 1 })).toContainText('Узнайте свой IQ')
  await page.waitForLoadState('networkidle')
  // latin-ext, vietnamese, math и прочее из fontsource не нужны: всё — в двух файлах плюс крошечные «₽» и стрелки.
  expect(fonts.filter((f) => !/onest-(latin|cyrillic|currency|symbols)-/.test(f))).toEqual([])
  for (const p of preloaded) expect(fonts).toContain(p)
  let total = 0
  for (const f of fonts) total += (await (await page.request.get(f)).body()).length
  expect(total, `шрифты на первом экране, байт: ${total}`).toBeLessThanOrEqual(30 * 1024)
})

test('оплата и результат — отдельные чанки: в стартовый JS не входят, после первого ответа подгружаются заранее', async ({ page }) => {
  // IqCard и StarMap живут в чанках результата (IqCard — общий с экраном /s/…), не в стартовом.
  const js: string[] = []
  page.on('response', (r) => {
    const p = new URL(r.url()).pathname
    if (p.startsWith('/assets/') && p.endsWith('.js')) js.push(p)
  })
  const lazy = () => js.filter((p) => /\/(Checkout|Result|IqCard)-/.test(p)).length
  await page.goto('/')
  await expect(page.locator('#test .option').first()).toBeVisible()
  await page.waitForLoadState('networkidle')
  expect(lazy()).toBe(0)
  await page.locator('#test .option').first().click()
  await expect(page.getByText('Вопрос 2 из 30')).toBeVisible()
  await expect.poll(lazy, { timeout: 10_000 }).toBe(3)
  expect(js.some((p) => /\/Shared-/.test(p))).toBe(false) // страница друга — только по своей ссылке
})

// ---- «Поделиться» и страница друга /s/{id} (задача 6.7): блок iq-share вставляет index.php ----

test('ссылка «поделиться»: страница друга показывает IQ, кнопка ведёт на главную с тестом', async ({ page, browser, baseURL }) => {
  const origin = baseURL!
  const headers = { Origin: origin }
  await page.goto('/')
  const s = await (await page.request.post('/api/sessions', { data: {}, headers })).json()
  for (const q of s.questions) await page.request.put(`/api/sessions/${s.id}/answers/${q.id}`, { data: { option: 0 }, headers })
  const done = await (await page.request.post(`/api/sessions/${s.id}/finish`, { headers })).json()
  const email = `share-${test.info().project.name}-${Date.now()}@example.com`
  expect((await page.request.post(`/api/sessions/${s.id}/checkout`, { data: { email, expected_amount: done.offer.amount }, headers })).status()).toBe(200)
  const share = await (await page.request.post(`/api/sessions/${s.id}/share`, { headers })).json()
  expect(share.url).toMatch(/\/s\/[\w-]{16}$/)

  // Друг открывает ссылку в своём браузере: без cookie, без запросов к API за результатом.
  const ctx = await browser.newContext({ baseURL: origin, userAgent: await page.evaluate(() => navigator.userAgent) })
  const friend = await ctx.newPage()
  const problems = watchProblems(friend)
  const api = watchApi(friend)
  const res = await friend.goto(new URL(share.url).pathname)
  expect(res!.status()).toBe(200)
  expect(await friend.locator('meta[property="og:image"]').getAttribute('content')).toContain('/api/share/')
  await expect(friend.getByRole('heading', { level: 1 })).toHaveText('Ваш друг прошёл IQ-тест')
  await expect(friend.locator('.iqcard-sr')).toHaveText(`IQ друга: ${done.preview.iq}`)
  await expect(friend.getByText(`Выше, чем у ${done.preview.percentile}% людей`)).toBeVisible()
  await expect(friend.getByRole('heading', { name: done.preview.level.title })).toBeVisible()
  expect(api.calls.filter((c) => !/^POST \/api\/(events|collect)$/.test(c))).toEqual([])

  // «Начать тест» в шапке — на главную, где тест начинается с первого задания.
  await friend.locator('.site-header').getByRole('button', { name: 'Начать тест' }).click()
  await expect(friend).toHaveURL(/\/$/)
  await expect(friend.locator('#test .option').first()).toBeVisible()
  expect(problems).toEqual([])

  // Неизвестная ссылка: 404 и понятный экран.
  const missing = await friend.goto('/s/AAAAAAAAAAAAAAAA')
  expect(missing!.status()).toBe(404)
  await expect(friend.getByRole('heading', { name: 'Ссылка не найдена' })).toBeVisible()
  await ctx.close()
})
