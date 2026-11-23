import { expect, test, type APIRequestContext } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { fileURLToPath } from 'node:url'
import { ADMIN_PASSWORD, serverEnv } from './server-env'

// Админка (4.8): вход, обзор, вопросы, лента посетителя, выход. Данные — через настоящий API сайта от имени
// «посетителей» (cookie посетителя подставляется вручную), сводки — настоящий cron/rollup.php.

const UA = 'Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'

type Visitor = { source: string; answers: number }
const VISITORS: Visitor[] = [
  { source: 'e2e_tg', answers: 6 },
  { source: 'e2e_vk', answers: 3 },
]

async function visit(playwright: typeof import('@playwright/test'), baseURL: string, v: Visitor) {
  const host = new URL(baseURL).hostname
  const ctx: APIRequestContext = await playwright.request.newContext({
    baseURL,
    extraHTTPHeaders: { Origin: baseURL, 'User-Agent': UA },
    storageState: {
      cookies: [{ name: 'iq_v', value: randomUUID(), domain: host, path: '/', expires: -1, httpOnly: true, secure: false, sameSite: 'Lax' }],
      origins: [],
    },
  })
  const collect = (events: { n: string; t: number; p?: Record<string, unknown> }[]) =>
    ctx.post('/api/collect', {
      data: {
        v: 1,
        ctx: { path: '/', ref: null, utm: { source: v.source, medium: 'post', campaign: 'launch', content: null, term: null }, sw: 390, sh: 844, dpr: 3, tz: 'Europe/Moscow', lang: 'ru-RU', wd: false, exp: {} },
        events,
      },
    })
  expect((await collect([{ n: 'page_view', t: 0, p: { path: '/' } }, { n: 'screen_view', t: 10, p: { screen: 'landing' } }])).status()).toBe(204)

  const created = await ctx.post('/api/sessions', { data: {} })
  expect(created.status()).toBe(201)
  const state = (await created.json()) as { id: string; questions: { id: string }[] }
  const views = []
  for (let i = 0; i < v.answers; i++) {
    const answered = await ctx.put(`/api/sessions/${state.id}/answers/${state.questions[i].id}`, { data: { option: 0, ms: 2000 + 500 * i } })
    expect(answered.status()).toBe(200)
    views.push({ n: 'question_view', t: 100 + i, p: { qid: state.questions[i].id, n: i + 1 } })
  }
  expect((await collect([{ n: 'screen_view', t: 0, p: { screen: 'quiz' } }, ...views])).status()).toBe(204)
  await ctx.dispose()
}

test.beforeAll(async ({ playwright, baseURL }) => {
  for (const v of VISITORS) await visit(playwright, baseURL!, v)
  // Тот же cron, что на хостинге; окружение — то же, что у PHP-сервера теста.
  execFileSync('php', ['app/cron/rollup.php', '--days=2'], {
    cwd: fileURLToPath(new URL('../..', import.meta.url)),
    env: { ...process.env, ...serverEnv(new URL(baseURL!).origin) },
  })
})

test('админка: вход, обзор, вопросы, лента посетителя, выход', async ({ page, request }) => {
  const problems: string[] = []
  page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) problems.push(`${m.type()}: ${m.text()}`) })
  page.on('pageerror', (e) => problems.push(`pageerror: ${e.message}`))
  const collected: string[] = []
  page.on('request', (r) => { if (r.url().endsWith('/api/collect')) collected.push(r.url()) })

  // Без входа API закрыто.
  expect((await request.get('/api/admin/summary')).status()).toBe(401)

  await page.goto('/admin')
  await expect(page.getByRole('heading', { name: 'Вход в админку' })).toBeVisible()
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex')

  // Неверный пароль — понятная ошибка, и остаёмся на входе.
  await page.getByLabel('Пароль').fill('не тот пароль')
  await page.getByRole('button', { name: 'Войти' }).click()
  await expect(page.getByRole('alert')).toHaveText('Неверный пароль')

  await page.getByLabel('Пароль').fill(ADMIN_PASSWORD)
  await page.getByRole('button', { name: 'Войти' }).click()

  // Обзор: период по умолчанию — 7 дней, в нём сегодняшние посетители.
  await expect(page.getByRole('heading', { name: 'Воронка' })).toBeVisible()
  await page.getByRole('button', { name: '30 дней' }).click()
  await expect(page.getByRole('button', { name: '30 дней' })).toHaveAttribute('aria-pressed', 'true')
  const visitors = page.locator('.adm-kpi', { hasText: 'Посетители' }).locator('b')
  await expect(visitors).toHaveText(/^[1-9]/)
  await expect(page.locator('.adm-funnel li', { hasText: 'Начали тест' }).locator('b')).toHaveText(/^[1-9]/)
  await page.getByRole('button', { name: 'Сегодня' }).click()
  await expect(page.getByRole('heading', { name: 'По дням' })).toBeVisible()

  // Источники.
  await page.getByRole('link', { name: 'Источники' }).click()
  await expect(page.getByRole('heading', { name: 'e2e_tg' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'e2e_vk' })).toBeVisible()

  // Вопросы: главный график и таблица по позициям.
  await page.getByRole('link', { name: 'Вопросы' }).click()
  await expect(page.getByRole('heading', { name: 'Где бросают тест' })).toBeVisible()
  await expect(page.getByRole('img', { name: 'Отвал по вопросам' })).toBeVisible()
  const firstRow = page.locator('.adm-table tbody tr').first()
  await expect(firstRow.locator('td').nth(2)).toHaveText(/^[1-9]/)  // дошли до 1-го вопроса
  await page.getByRole('button', { name: 'Время' }).click()
  await expect(page.getByRole('heading', { name: 'Сколько думают' })).toBeVisible()

  // Визиты → лента посетителя.
  await page.getByRole('link', { name: 'Визиты' }).click()
  const card = page.locator('a.adm-visit', { hasText: 'e2e_tg' }).first()
  await expect(card).toBeVisible()
  await card.click()
  await expect(page.getByRole('heading', { name: 'Посетитель' })).toBeVisible()
  const timeline = page.locator('.adm-timeline')
  await expect(timeline).toContainText('Визит · e2e_tg')
  await expect(timeline).toContainText('Экран: главная')
  await expect(timeline).toContainText('Начал тест')
  await expect(timeline).toContainText('Вопрос 6')

  // Выход: вход снова нужен, и API снова закрыто.
  await page.getByRole('button', { name: 'Выйти' }).click()
  await expect(page.getByRole('heading', { name: 'Вход в админку' })).toBeVisible()
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Вход в админку' })).toBeVisible()
  expect((await page.request.get('/api/admin/summary')).status()).toBe(401)

  // Админ — не посетитель: статистика сайта на /admin не отправляется и cookie посетителя не выдаётся.
  expect(collected).toEqual([])
  expect((await page.context().cookies()).some((c) => /^(__Host-)?iq_v$/.test(c.name))).toBe(false)
  expect(problems.filter((p) => !p.includes('401'))).toEqual([])
})
