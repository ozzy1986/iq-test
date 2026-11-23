import { expect, test, type Page } from '@playwright/test'

const TOTAL = 30

async function expectNoHorizontalScroll(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
}

/** Все видимые кнопки не ниже 44 px — минимальная зона нажатия пальцем. */
async function expectTouchTargets(page: Page) {
  if ((page.viewportSize()?.width ?? 0) > 600) return // мышью попасть проще
  const small = await page.evaluate(() =>
    [...document.querySelectorAll('button, summary')]
      .filter((el) => (el as HTMLElement).offsetParent !== null)
      .map((el) => ({ label: el.textContent!.trim().slice(0, 30), height: el.getBoundingClientRect().height }))
      .filter((b) => b.height < 44))
  expect(small).toEqual([])
}

/** Поля ввода не меньше 16 px: иначе iOS (Safari, WKWebView в Telegram) при фокусе приближает страницу. */
async function expectInputFontSize(page: Page, selector: string) {
  const size = await page.locator(selector).evaluate((el) => parseFloat(getComputedStyle(el).fontSize))
  expect(size).toBeGreaterThanOrEqual(16)
}

/** Снимок экрана целиком — в test-results, чтобы глазами посмотреть вёрстку после прогона. */
async function shot(page: Page, name: string) {
  await page.screenshot({ path: `test-results/screens/${test.info().project.name}-${name}.png`, fullPage: true })
}

/**
 * Dev-сервер Vite отдаёт свой index.html без PHP: вставленного первого задания нет, и главная показывает
 * запасной путь — кнопку «Начать тест» на месте задания (прохождение создаётся по клику). Путь с заданием на
 * первом экране и «превращением» проверяет prod.spec.ts на боевой сборке.
 */
async function startTest(page: Page) {
  await page.goto('/')
  await page.locator('#test').getByRole('button', { name: 'Начать тест' }).click()
  await expect(page).toHaveURL(/\/t\/[0-9a-f-]{36}$/)
  await expect(page.getByRole('button', { name: '← Назад' })).toBeVisible()
  await expect(page.getByText(`Вопрос 1 из ${TOTAL}`)).toBeVisible()
}

async function answerFrom(page: Page, first: number, shots?: string) {
  for (let n = first; n <= TOTAL; n++) {
    await expect(page.getByText(`Вопрос ${n} из ${TOTAL}`)).toBeVisible()
    if (shots && [8, 20, 30].includes(n)) await shot(page, `${shots}-${n}`)
    await page.locator('.option').first().click()
  }
}

test('воронка: тест → paywall → оплата → результат → повторное прохождение', async ({ page }) => {
  // Обычное прохождение не упирается в лимиты частоты и не получает 5xx.
  const bad: string[] = []
  page.on('response', (r) => { if (r.url().includes('/api/') && (r.status() === 429 || r.status() >= 500)) bad.push(`${r.status()} ${r.url()}`) })
  await page.goto('/')
  await expect(page.getByRole('heading', { level: 1 })).toContainText('Узнайте свой IQ')
  await expect(page.getByText('7 дней за 29 ₽, затем 399 ₽ в месяц')).toBeVisible() // обе цены названы до старта
  await expectNoHorizontalScroll(page)
  await expectTouchTargets(page)

  await page.locator('#test').getByRole('button', { name: 'Начать тест' }).click()
  await expect(page).toHaveURL(/\/t\/[0-9a-f-]{36}$/)
  await expectTouchTargets(page)

  // Прогресс переживает перезагрузку страницы, к прошлому вопросу можно вернуться.
  await page.locator('.option').first().click()
  await page.locator('.option').first().click()
  await expect(page.getByText(`Вопрос 3 из ${TOTAL}`)).toBeVisible()
  await page.reload()
  await expect(page.getByText(`Вопрос 3 из ${TOTAL}`)).toBeVisible()
  await page.getByRole('button', { name: '← Назад' }).click()
  await expect(page.getByText(`Вопрос 2 из ${TOTAL}`)).toBeVisible()
  await expect(page.locator('.option.selected')).toHaveCount(1)
  await expectNoHorizontalScroll(page)
  await page.getByRole('button', { name: 'Далее →' }).click()

  await answerFrom(page, 3, 'quiz')

  // Paywall: отчёт готов, но сам результат не показан.
  await expect(page.getByRole('heading', { name: 'Ваш отчёт готов' })).toBeVisible({ timeout: 15_000 })
  await expect(page.locator('.iq')).toHaveCount(0)
  await expect(page.getByText('Затем, если не отменить')).toBeVisible() // полная цена рядом с пробной
  await expect(page.getByText('399 ₽ в месяц', { exact: true })).toBeVisible()
  await shot(page, 'paywall')
  await expectNoHorizontalScroll(page)
  await expectTouchTargets(page)

  // Поле почты: шрифт ≥ 16 px, а при фокусе закреплённая кнопка его не перекрывает (узкий экран с клавиатурой).
  await expectInputFontSize(page, '#lead-email')
  await page.locator('#lead-email').focus()
  const covered = await page.evaluate(() => {
    const input = document.querySelector('#lead-email')!.getBoundingClientRect()
    const cta = document.querySelector('.sticky-cta')!
    const bar = cta.getBoundingClientRect()
    return getComputedStyle(cta).position === 'sticky' && input.bottom > bar.top && input.top < bar.bottom
  })
  expect(covered).toBe(false)

  // Почта без оплаты: результат закрепляется за человеком.
  await page.getByRole('button', { name: 'Сохранить' }).click()
  await expect(page.getByRole('alert')).toHaveText('Проверьте адрес почты')
  await page.locator('#lead-email').fill('lead@example.com')
  await page.getByRole('button', { name: 'Сохранить' }).click()
  await expect(page.getByText('Результат сохранён за lead@example.com')).toBeVisible()

  // Оформление: проверка почты и имитация оплаты.
  await page.getByRole('button', { name: /Открыть результат/ }).click()
  await expect(page.getByRole('heading', { name: 'Оформление подписки' })).toBeVisible()
  await expect(page.getByText('Демо-режим.', { exact: true })).toBeVisible()
  await expect(page.getByText(/Следующее списание — .+/)).toBeVisible()
  await shot(page, 'checkout')
  await expectNoHorizontalScroll(page)
  await expectInputFontSize(page, '#email')
  await page.getByRole('button', { name: /Оплатить/ }).click()
  await expect(page.getByRole('alert')).toHaveText('Проверьте адрес почты')
  // Почта своя у каждого проекта: база общая на прогон, а пробный период — один на почту.
  await page.locator('#email').fill(`buyer-${test.info().project.name}@example.com`)
  await page.getByRole('button', { name: /Оплатить/ }).click()
  await expect(page.getByRole('heading', { name: 'Оплата прошла' })).toBeVisible()

  // Результат открыт и остаётся открытым после перезагрузки.
  await expect(page.locator('.iq')).toBeVisible({ timeout: 10_000 })
  await page.reload()
  await expect(page.locator('.iq')).toContainText(/\d{2,3}±\d/)
  await expect(page.getByText('Выше, чем у')).toBeVisible()
  await shot(page, 'result')
  await expectNoHorizontalScroll(page)
  await expectTouchTargets(page)
  await page.getByText('Вопрос 1', { exact: true }).click()
  await expect(page.locator('.review details[open] .answer.ok')).toBeVisible()
  await expect(page.locator('.history li')).toHaveCount(1)
  await expect(page.getByText('Пробный период', { exact: true })).toBeVisible()

  // Отмена подписки в один клик, доступ сохраняется.
  await page.getByRole('button', { name: 'Отменить подписку' }).click()
  await page.getByRole('button', { name: 'Да, отменить' }).click()
  await expect(page.getByText('Отменена')).toBeVisible()
  await expect(page.locator('.iq')).toBeVisible()

  // Повторное прохождение: задания новые, paywall больше не появляется, попытка попадает в историю.
  await page.getByRole('button', { name: 'Пройти ещё раз с новыми заданиями' }).click()
  await answerFrom(page, 1)
  await expect(page.locator('.iq')).toBeVisible({ timeout: 15_000 })
  await expect(page.locator('.history li')).toHaveCount(2)
  await shot(page, 'result-second-attempt')
  expect(bad).toEqual([])
})

test('отклонённый платёж показывает ошибку и не открывает результат', async ({ page }) => {
  // Мок-провайдер всегда успешен, поэтому отказ подставляем на уровне сети — ответом по контракту (402).
  await page.route('**/api/sessions/*/checkout', (route) =>
    route.fulfill({ status: 402, contentType: 'application/json', body: JSON.stringify({ detail: 'Платёж не прошёл. Попробуйте ещё раз.' }) }))
  await startTest(page)
  await answerFrom(page, 1)
  await expect(page.getByRole('heading', { name: 'Ваш отчёт готов' })).toBeVisible({ timeout: 15_000 })
  await page.getByRole('button', { name: /Открыть результат/ }).click()
  await page.locator('#email').fill('buyer@example.com')
  await page.getByRole('button', { name: /Оплатить/ }).click()
  await expect(page.getByRole('alert')).toHaveText('Платёж не прошёл. Попробуйте ещё раз.')
  await expect(page.locator('.iq')).toHaveCount(0)
})

test('второй пробный по той же почте: новая цена показана и списывается только после подтверждения', async ({ page, browser }) => {
  const email = `twice-${test.info().project.name}@example.com`
  const payTrial = async (p: Page) => {
    await startTest(p)
    await answerFrom(p, 1)
    await expect(p.getByRole('heading', { name: 'Ваш отчёт готов' })).toBeVisible({ timeout: 15_000 })
    await p.getByRole('button', { name: /Открыть результат — 29 ₽/ }).click()
    await p.locator('#email').fill(email)
    await p.getByRole('button', { name: 'Оплатить 29 ₽' }).click()
  }
  await payTrial(page)
  await expect(page.getByRole('heading', { name: 'Оплата прошла' })).toBeVisible()

  // Другой браузер — новый профиль: экран обещает пробный, но по этой почте он уже был.
  const other = await browser.newContext()
  const second = await other.newPage()
  await payTrial(second)
  await expect(second.getByRole('alert')).toHaveText('Цена изменилась: 399 ₽. Нажмите «Оплатить» ещё раз, чтобы подтвердить.')
  await expect(second.locator('.iq')).toHaveCount(0)
  await expect(second.getByRole('button', { name: 'Оплатить 399 ₽' })).toBeVisible()
  await second.getByRole('button', { name: 'Оплатить 399 ₽' }).click()
  await expect(second.getByRole('heading', { name: 'Оплата прошла' })).toBeVisible()
  await expect(second.locator('.iq')).toBeVisible({ timeout: 10_000 })
  await expect(second.getByText('Пробный период', { exact: true })).toHaveCount(0)
  await other.close()
})

test('ответ с клавиатуры', async ({ page, isMobile }) => {
  test.skip(isMobile, 'на телефоне нет клавиатуры')
  await startTest(page)
  await page.keyboard.press('2')
  await expect(page.getByText(`Вопрос 2 из ${TOTAL}`)).toBeVisible()
  await expect(page.locator('h1.prompt')).toBeFocused() // фокус переходит на новый вопрос
})

test('неизвестная ссылка ведёт на понятный экран', async ({ page }) => {
  await page.goto('/t/00000000-0000-4000-8000-000000000000')
  await expect(page.getByRole('heading', { name: 'Тест не найден' })).toBeVisible()
  await page.getByRole('button', { name: 'На главную' }).click()
  await expect(page).toHaveURL(/\/$/)
})

test('оплаченную ссылку нельзя открыть в обход paywall', async ({ page }) => {
  await startTest(page)
  const id = page.url().split('/t/')[1]
  // page.request — с cookie профиля этого браузера.
  expect((await page.request.get(`/api/sessions/${id}/result`)).status()).toBe(409) // тест не завершён
  const state = await (await page.request.get(`/api/sessions/${id}`)).json()
  expect(JSON.stringify(state)).not.toContain('"correct"') // ответы не уходят в браузер
  expect(state).not.toHaveProperty('profile_id') // профиль только в HttpOnly-cookie
})

test('профиль — в HttpOnly-cookie; чужая ссылка в другом браузере не открывается', async ({ page, browser, request }) => {
  await startTest(page)
  const id = page.url().split('/t/')[1]
  const cookie = (await page.context().cookies()).find((c) => /^(__Host-)?iq_p$/.test(c.name))
  expect(cookie?.httpOnly).toBe(true)
  expect(cookie?.sameSite).toBe('Lax')
  expect(await page.evaluate(() => document.cookie)).not.toContain('iq_p') // скрипты страницы её не видят

  // Ссылку переслали: у получателя другой браузер — тест не найден, ни экран, ни API.
  const other = await browser.newContext()
  const stranger = await other.newPage()
  await stranger.goto(page.url())
  await expect(stranger.getByRole('heading', { name: 'Тест не найден' })).toBeVisible()
  await other.close()
  expect((await request.get(`/api/sessions/${id}`)).status()).toBe(404) // запрос без cookie

  // Свой браузер по-прежнему видит прохождение.
  await page.reload()
  await expect(page.getByText(`Вопрос 1 из ${TOTAL}`)).toBeVisible()
})
