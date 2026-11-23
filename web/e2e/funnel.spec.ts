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

test('воронка: тест → бесплатный IQ → оплата → полный отчёт → повторное прохождение', async ({ page, isMobile }) => {
  // Системного меню «поделиться» нет — проверяем копирование; буфер обмена подменён, чтобы прочитать ссылку.
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'share', { value: undefined, configurable: true })
    Object.defineProperty(navigator, 'clipboard', {
      value: { writeText: async (t: string) => { (window as unknown as { __copied: string }).__copied = t } },
      configurable: true,
    })
  })
  const resultCalls: string[] = []
  const shareCalls: string[] = []
  page.on('request', (r) => { if (/\/api\/sessions\/[^/]+\/share$/.test(r.url()) && r.method() === 'POST') shareCalls.push(r.url()) })
  page.on('request', (r) => { if (/\/api\/sessions\/[^/]+\/result$/.test(r.url())) resultCalls.push(r.url()) })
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

  // Закрытый результат: IQ виден бесплатно, полный отчёт (/result) не запрашивается.
  await expect(page.getByRole('heading', { name: 'Ваш результат', level: 1 })).toBeVisible({ timeout: 15_000 })
  await expect(page.locator('.iqcard-sr')).toHaveText(/^IQ \d{2,3}, погрешность ±\d+$/)
  await expect(page.getByText(/Выше, чем у \d+% людей/)).toBeVisible()
  await expect(page.locator('[data-track=pay_top]')).toHaveText('Открыть полный отчёт за 29 ₽')
  await expect(page.locator('.offer-inline').getByText('7 дней за 29 ₽, затем 399 ₽ в месяц. Отмена в один клик.')).toBeVisible()
  await expect(page.locator('.sm-locked')).toBeVisible() // звёздная карта под замком
  await expect(page.locator('.sm-label:not(.sm-off)')).toHaveCount(1) // открыт один навык — самый сильный
  // Карточка «на кого из великих» — только если личности точно будут в отчёте (IQ от 105).
  const freeIq = Number((await page.locator('.iqcard-sr').textContent())!.match(/IQ (\d+)/)![1])
  await expect(page.locator('.perk')).toHaveCount(freeIq >= 105 ? 6 : 5)
  await expect(page.locator('.perk', { hasText: 'На кого из великих' })).toHaveCount(freeIq >= 105 ? 1 : 0)
  await expect(page.locator('.review, .person, .dyn')).toHaveCount(0)
  expect(resultCalls).toEqual([])
  await shot(page, 'locked')
  await expectNoHorizontalScroll(page)
  await expectTouchTargets(page)

  // Закреплённая кнопка (телефон): появляется после первой кнопки и прячется у нижнего предложения.
  const bar = page.locator('.paybar')
  await expect(bar).not.toHaveClass(/shown/)
  if (isMobile) {
    // Чуть ниже первой кнопки: она ушла под шапку, нижнее предложение ещё далеко.
    await page.evaluate(() => scrollBy(0, document.querySelector('.offer-inline')!.getBoundingClientRect().bottom + 20))
    await expect(bar).toHaveClass(/shown/)
    await expect(bar.getByRole('button')).toHaveText('Открыть полный отчёт за 29 ₽')
    await expect(bar).toContainText('399 ₽/мес')
  } else {
    await expect(bar).toBeHidden()
  }

  // Поле почты: шрифт ≥ 16 px, у конца страницы закреплённая кнопка его не перекрывает.
  await expectInputFontSize(page, '#lead-email')
  await page.locator('#lead-email').focus()
  await expect(bar).not.toHaveClass(/shown/)

  // Почта без оплаты: результат закрепляется за человеком.
  await page.getByRole('button', { name: 'Сохранить' }).click()
  await expect(page.getByRole('alert')).toHaveText('Проверьте адрес почты')
  await page.locator('#lead-email').fill('lead@example.com')
  await page.getByRole('button', { name: 'Сохранить' }).click()
  await expect(page.getByText('Результат сохранён за lead@example.com')).toBeVisible()

  // Оформление: из звёздной карты, проверка почты и имитация оплаты.
  await page.locator('.sm-cta').click()
  await expect(page).toHaveURL(/\/checkout$/)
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

  // Полный отчёт открыт и остаётся открытым после перезагрузки.
  await expect(page.locator('.review')).toBeVisible({ timeout: 10_000 })
  await page.reload()
  await expect(page.locator('.iqcard-sr')).toHaveText(/^IQ \d{2,3}, погрешность ±\d+$/)
  await expect(page.locator('.sm-card')).toBeVisible()
  await expect(page.locator('.sm-locked, .paybar, .perk')).toHaveCount(0)
  await expect(page.locator('.sm-label.sm-off')).toHaveCount(0) // все четыре навыка открыты
  await expect(page.locator('.skill-list li')).toHaveCount(4)
  // Личности — только с оценкой не дальше 15 пунктов; нет таких — раздела нет совсем.
  const figures = await (await page.request.get(page.url().replace(/^(https?:\/\/[^/]+)\/t\//, '$1/api/sessions/') + '/result')).json()
  await expect(page.locator('.person')).toHaveCount(figures.figures.length)
  await expect(page.locator('.person-photo')).toHaveCount(figures.figures.filter((f: { portrait: string | null }) => f.portrait).length)
  await expect(page.getByText('рядом с оценками:')).toHaveCount(figures.figures.length ? 1 : 0)
  if (figures.figures.length) {
    await expect(page.locator('.person-iq').first()).toHaveText(/^IQ ≈ \d+$/)
    await expect(page.getByText('Это популярные ретроспективные оценки, а не результаты измерений.')).toBeVisible()
  }
  await expect(page.locator('.dyn')).toHaveCount(0) // одна попытка — графика ещё нет
  await shot(page, 'result')
  await expectNoHorizontalScroll(page)
  await expectTouchTargets(page)
  await page.getByText('Вопрос 1', { exact: true }).click()
  await expect(page.locator('.review details[open] .answer.ok')).toBeVisible()
  await expect(page.getByText('Пробный период', { exact: true })).toBeVisible()

  // «Поделиться»: ссылка создаётся заранее, при показе отчёта; без системного меню — копирование и уведомление.
  await expect.poll(() => shareCalls.length).toBeGreaterThan(0) // ссылка уже создана, до нажатия
  await page.getByRole('button', { name: 'Поделиться результатом' }).click()
  await expect(page.getByRole('status').filter({ hasText: 'Ссылка скопирована' })).toBeVisible()
  const copied = await page.evaluate(() => (window as unknown as { __copied: string }).__copied)
  expect(copied).toMatch(/^http:\/\/[^/]+\/s\/[\w-]{16}$/)
  const image = await page.request.get(new URL(copied).pathname.replace('/s/', '/api/share/') + '.png')
  expect(image.headers()['content-type']).toBe('image/png')

  // Сертификат: имя попадает в ссылку, PDF отдаётся.
  await page.getByLabel(/Имя на сертификате/).fill('Анна Иванова')
  const href = await page.getByRole('link', { name: 'Скачать сертификат' }).getAttribute('href')
  expect(href).toMatch(/\/certificate\?name=%D0%90/)
  const pdf = await page.request.get(href!)
  expect(pdf.status()).toBe(200)
  expect(pdf.headers()['content-type']).toBe('application/pdf')
  expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-')

  // Отмена подписки в один клик, доступ сохраняется.
  await page.getByRole('button', { name: 'Отменить подписку' }).click()
  await page.getByRole('button', { name: 'Да, отменить' }).click()
  await expect(page.getByText('Отменена')).toBeVisible()
  await expect(page.locator('.review')).toBeVisible()

  // Повторное прохождение: задания новые, предложение больше не появляется, попытка попадает на график.
  await page.getByRole('button', { name: 'Пройти ещё раз' }).click()
  await answerFrom(page, 1)
  await expect(page.locator('.review')).toBeVisible({ timeout: 15_000 })
  await expect(page.locator('.perk')).toHaveCount(0)
  await expect(page.locator('.dyn-pt')).toHaveCount(2)
  await expect(page.locator('.dyn-pt.current')).toHaveCount(1)
  await shot(page, 'result-second-attempt')
  expect(bad).toEqual([])
})

test('отклонённый платёж показывает ошибку и не открывает результат', async ({ page }) => {
  // Мок-провайдер всегда успешен, поэтому отказ подставляем на уровне сети — ответом по контракту (402).
  await page.route('**/api/sessions/*/checkout', (route) =>
    route.fulfill({ status: 402, contentType: 'application/json', body: JSON.stringify({ detail: 'Платёж не прошёл. Попробуйте ещё раз.' }) }))
  await startTest(page)
  await answerFrom(page, 1)
  await expect(page.locator('.iqcard')).toBeVisible({ timeout: 15_000 })
  await page.locator('[data-track=pay_top]').click()
  await page.locator('#email').fill('buyer@example.com')
  await page.getByRole('button', { name: /Оплатить/ }).click()
  await expect(page.getByRole('alert')).toHaveText('Платёж не прошёл. Попробуйте ещё раз.')
  await expect(page.locator('.review')).toHaveCount(0)
  await page.getByRole('button', { name: '← Назад' }).click()
  await expect(page.locator('.sm-locked')).toBeVisible() // доступ не открылся
})

test('второй пробный по той же почте: новая цена показана и списывается только после подтверждения', async ({ page, browser }) => {
  const email = `twice-${test.info().project.name}@example.com`
  const payTrial = async (p: Page) => {
    await startTest(p)
    await answerFrom(p, 1)
    await expect(p.locator('[data-track=pay_top]')).toHaveText('Открыть полный отчёт за 29 ₽', { timeout: 15_000 })
    await p.locator('[data-track=pay_top]').click()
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
  await expect(second.locator('.review')).toHaveCount(0)
  await expect(second.getByRole('button', { name: 'Оплатить 399 ₽' })).toBeVisible()
  await second.getByRole('button', { name: 'Оплатить 399 ₽' }).click()
  await expect(second.getByRole('heading', { name: 'Оплата прошла' })).toBeVisible()
  await expect(second.locator('.review')).toBeVisible({ timeout: 10_000 })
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

test('платную часть нельзя получить в обход оплаты', async ({ page }) => {
  await startTest(page)
  const id = page.url().split('/t/')[1]
  // page.request — с cookie профиля этого браузера.
  expect((await page.request.get(`/api/sessions/${id}/result`)).status()).toBe(409) // тест не завершён
  const state = await (await page.request.get(`/api/sessions/${id}`)).json()
  expect(JSON.stringify(state)).not.toContain('"correct"') // ответы не уходят в браузер
  expect(state).not.toHaveProperty('profile_id') // профиль только в HttpOnly-cookie

  // Завершённый тест без подписки: бесплатен только preview; отчёт, ссылка и сертификат — 402.
  await answerFrom(page, 1)
  await expect(page.locator('.iqcard')).toBeVisible({ timeout: 15_000 })
  const done = await (await page.request.get(`/api/sessions/${id}`)).json()
  expect(done.preview).toMatchObject({ iq: expect.any(Number), teaser: { correct: expect.any(Number) } })
  expect(done.preview).not.toHaveProperty('breakdown')
  expect((await page.request.get(`/api/sessions/${id}/result`)).status()).toBe(402)
  expect((await page.request.get(`/api/sessions/${id}/certificate`)).status()).toBe(402)
  const origin = new URL(page.url()).origin
  expect((await page.request.post(`/api/sessions/${id}/share`, { headers: { Origin: origin } })).status()).toBe(402)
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
