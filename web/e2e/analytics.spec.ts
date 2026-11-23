import { expect, test } from '@playwright/test'

type Ev = { n: string; t: number; p?: Record<string, unknown> }
type Batch = { v: number; ctx: Record<string, any>; events: Ev[] }

// Эндпойнт /api/collect подменяется: проверяем контракт docs/analytics.md §3–§4, а не бэкенд.
test('трекер: пачки по контракту, UTM, эксперимент, flush на pagehide, ms у ответа', async ({ page }) => {
  const problems: string[] = []
  page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) problems.push(`${m.type()}: ${m.text()}`) })
  page.on('pageerror', (e) => problems.push(`pageerror: ${e.message}`))

  const batches: Batch[] = []
  const sizes: number[] = []
  // Запрос из pagehide при уходе со страницы route-обработчик может не успеть поймать, а 'request' видит всегда.
  page.on('request', (req) => {
    if (!req.url().endsWith('/api/collect')) return
    expect(req.method()).toBe('POST')
    expect(req.headers()['content-type']).toContain('application/json')
    sizes.push(req.postData()!.length)
    batches.push(req.postDataJSON())
  })
  await page.route('**/api/collect', (route) => route.fulfill({ status: 204 }))
  const answerBodies: Record<string, unknown>[] = []
  await page.route('**/api/sessions/*/answers/*', async (route) => {
    answerBodies.push(route.request().postDataJSON())
    await route.continue()
  })
  // В dev мета-тега нет (его ставит index.php): добавляем сами.
  // Запросы из pagehide Playwright не отдаёт (страница уже уходит): фиксируем вызовы fetch в localStorage.
  await page.addInitScript(() => {
    const orig = window.fetch
    window.fetch = (input, init) => {
      if (String(input).endsWith('/api/collect'))
        localStorage.setItem('probe', JSON.stringify([...JSON.parse(localStorage.getItem('probe') ?? '[]'), { keepalive: init?.keepalive, body: init?.body }]))
      return orig(input, init)
    }
    document.addEventListener('DOMContentLoaded', () => {
      const m = document.createElement('meta')
      m.name = 'iq-exp'
      m.content = 'smoke=b;hero=a'
      document.head.append(m)
    })
  })

  await page.goto('/?utm_source=tg&utm_campaign=launch')
  await page.evaluate(() => scrollTo(0, document.documentElement.scrollHeight))
  await page.locator('#test').getByRole('button', { name: 'Начать тест' }).click()
  await expect(page.getByRole('button', { name: '← Назад' })).toBeVisible()
  await expect(page.getByText('Вопрос 1 из 30')).toBeVisible()
  await page.waitForTimeout(400)
  await page.locator('.option').first().click()
  await expect(page.getByText('Вопрос 2 из 30')).toBeVisible()
  await page.evaluate(() => setTimeout(() => { throw new Error('boom https://x.test/a.js?secret=1') }, 0))

  // Периодический flush (5 с), без ухода со страницы.
  await expect.poll(() => batches.length, { timeout: 9000 }).toBeGreaterThan(0)
  // flush на pagehide: уходим со страницы — оставшиеся события должны доехать.
  await page.locator('.option').first().click()
  await expect(page.getByText('Вопрос 3 из 30')).toBeVisible()
  const before = await page.evaluate(() => JSON.parse(localStorage.getItem('probe')!).length)
  await page.goto('/api/health')
  const probe = await page.evaluate(() => JSON.parse(localStorage.getItem('probe')!) as { keepalive: boolean; body: string }[])
  expect(probe.length).toBeGreaterThan(before)
  expect(probe.every((c) => c.keepalive === true)).toBe(true)
  batches.push(...probe.slice(before).map((c) => JSON.parse(c.body)))

  const events = batches.flatMap((b) => b.events)
  const names = new Set(events.map((e) => e.n))
  for (const n of ['page_view', 'screen_view', 'question_view', 'click', 'scroll_depth', 'js_error', 'focus_enter'])
    expect(names, n).toContain(n)

  for (const b of batches) {
    expect(b.v).toBe(1)
    expect(b.events.length).toBeGreaterThan(0)
    expect(b.events.length).toBeLessThanOrEqual(50)
    expect(b.events[0].t).toBe(0)
    for (const e of b.events) {
      expect(e.t).toBeGreaterThanOrEqual(0)
      expect(Number.isInteger(e.t)).toBe(true)
      expect(Object.keys(e.p ?? {}).length).toBeLessThanOrEqual(8)
    }
    expect(b.ctx).toMatchObject({
      path: expect.stringMatching(/^\//), ref: null,
      utm: { source: 'tg', medium: null, campaign: 'launch', content: null, term: null },
      sw: expect.any(Number), sh: expect.any(Number), dpr: expect.any(Number),
      tz: expect.any(String), lang: expect.any(String), wd: expect.any(Boolean),
      exp: { smoke: 'b', hero: 'a' },
    })
  }
  expect(Math.max(...sizes)).toBeLessThan(16 * 1024)

  const views = events.filter((e) => e.n === 'screen_view').map((e) => e.p!.screen)
  expect(views).toEqual(expect.arrayContaining(['landing', 'quiz']))
  expect(events.find((e) => e.n === 'page_view')!.p).toEqual({ path: '/' })
  expect(events.some((e) => e.n === 'page_view' && /^\/t\//.test(String(e.p!.path)))).toBe(true) // SPA-переход
  expect(events.filter((e) => e.n === 'question_view').map((e) => e.p!.n)).toEqual(expect.arrayContaining([1, 2, 3]))
  expect(events.filter((e) => e.n === 'click').map((e) => e.p!.id)).toEqual(expect.arrayContaining(['start_test', 'answer']))
  const depths = events.filter((e) => e.n === 'scroll_depth').map((e) => e.p!.pct)
  expect(depths.every((d) => [25, 50, 75, 100].includes(d as number))).toBe(true)
  expect(depths.filter((d) => d === 100).length).toBeLessThanOrEqual(2) // раз на страницу: лендинг и тест
  const err = events.find((e) => e.n === 'js_error')!
  expect(String(err.p!.msg)).toContain('boom https://x.test/a.js')
  expect(String(err.p!.msg)).not.toContain('secret')

  // §4: активное время на вопросе уходит целым числом; на первом ≥ 400 мс.
  expect(answerBodies.length).toBeGreaterThanOrEqual(2)
  expect(Number.isInteger(answerBodies[0].ms)).toBe(true)
  expect(answerBodies[0].ms as number).toBeGreaterThanOrEqual(350)
  expect(answerBodies[0].ms as number).toBeLessThan(20_000)

  expect(problems.filter((p) => !p.includes('boom'))).toEqual([])
})

test('трекер: без UTM и мета-тега — null и пустые exp, внешний referrer берётся', async ({ page }) => {
  const batches: Batch[] = []
  page.on('request', (req) => { if (req.url().endsWith('/api/collect')) batches.push(req.postDataJSON()) })
  await page.route('**/api/collect', (route) => route.fulfill({ status: 204 }))
  await page.goto('/', { referer: 'https://t.me/some_channel' })
  await expect(page.getByRole('heading', { level: 1 })).toContainText('Узнайте свой IQ')
  await page.evaluate(() => dispatchEvent(new Event('pagehide')))
  await expect.poll(() => batches.length).toBeGreaterThan(0)
  expect(batches[0].ctx.exp).toEqual({})
  expect(batches[0].ctx.utm).toEqual({ source: null, medium: null, campaign: null, content: null, term: null })
  expect(batches[0].ctx.ref).toBe('https://t.me/some_channel')
})
