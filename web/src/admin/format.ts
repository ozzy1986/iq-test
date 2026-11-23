import type { Period, Step } from './api'

const TZ = 'Europe/Moscow'

/** Сегодняшняя дата по Москве (YYYY-MM-DD): отчёты считаются по московским суткам, где бы ни был владелец. */
export function moscowToday(now = new Date()): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now)
}

export function shiftDay(day: string, delta: number): string {
  const d = new Date(day + 'T00:00:00Z')
  d.setUTCDate(d.getUTCDate() + delta)
  return d.toISOString().slice(0, 10)
}

export type PresetKey = 'today' | 'yesterday' | '7d' | '30d'
export const PRESETS: { key: PresetKey; label: string }[] = [
  { key: 'today', label: 'Сегодня' },
  { key: 'yesterday', label: 'Вчера' },
  { key: '7d', label: '7 дней' },
  { key: '30d', label: '30 дней' },
]

export function presetPeriod(key: PresetKey, today = moscowToday()): Period {
  switch (key) {
    case 'today': return { from: today, to: today }
    case 'yesterday': { const y = shiftDay(today, -1); return { from: y, to: y } }
    case '7d': return { from: shiftDay(today, -6), to: today }
    case '30d': return { from: shiftDay(today, -29), to: today }
  }
}

const nf = new Intl.NumberFormat('ru-RU')
export const num = (n: number) => nf.format(n)
export const pct = (v: number | null) => (v === null ? '—' : `${v.toLocaleString('ru-RU', { maximumFractionDigits: 1 })}%`)
export const rub = (kopecks: number | null) => (kopecks === null ? '—' : `${nf.format(Math.round(kopecks / 100))} ₽`)
export const seconds = (ms: number | null) => (ms === null ? '—' : `${(ms / 1000).toLocaleString('ru-RU', { maximumFractionDigits: 1 })} с`)

export function when(iso: string): string {
  return new Date(iso).toLocaleString('ru-RU', { timeZone: TZ, day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
}
export function timeOnly(iso: string): string {
  return new Date(iso).toLocaleTimeString('ru-RU', { timeZone: TZ, hour: '2-digit', minute: '2-digit', second: '2-digit' })
}
export function dayLabel(day: string): string {
  return new Date(day + 'T12:00:00Z').toLocaleDateString('ru-RU', { timeZone: 'UTC', day: 'numeric', month: 'short' })
}
export function ago(iso: string | null, now = Date.now()): string {
  if (!iso) return 'ещё не считалось'
  const min = Math.max(0, Math.round((now - new Date(iso).getTime()) / 60000))
  if (min < 1) return 'только что'
  if (min < 60) return `${min} мин назад`
  const h = Math.floor(min / 60)
  return h < 24 ? `${h} ч назад` : dayLabel(iso.slice(0, 10))
}

export const STEP_LABEL: Record<string, string> = {
  visitors: 'Посетители',
  landing: 'Увидели главную',
  quiz_start: 'Начали тест',
  q5: 'Ответили на 5',
  q15: 'Ответили на 15',
  q30_answered: 'Ответили на все 30',
  quiz_finish: 'Завершили тест',
  paywall_view: 'Увидели предложение',
  checkout_view: 'Открыли оплату',
  paid: 'Оплатили',
}
export const FURTHEST_LABEL: Record<Step, string> = {
  visit: 'Зашёл',
  landing: 'Главная',
  quiz: 'Проходит тест',
  finish: 'Закончил тест',
  paywall: 'Видел цену',
  checkout: 'Открыл оплату',
  paid: 'Оплатил',
}
export const SOURCE_LABEL: Record<string, string> = { direct: 'Прямые заходы', unknown: 'Не определён', other: 'Прочие' }
export const sourceName = (s: string) => SOURCE_LABEL[s] ?? s

export const DEVICE_LABEL: Record<string, string> = { mobile: 'Телефон', tablet: 'Планшет', desktop: 'Компьютер' }
export const place = (country: string | null, city: string | null) => [city, country].filter(Boolean).join(', ') || 'место неизвестно'

const EVENT_LABEL: Record<string, string> = {
  page_view: 'Открыл страницу',
  screen_view: 'Экран',
  click: 'Нажал',
  scroll_depth: 'Прокрутил',
  visibility: 'Вкладка',
  question_view: 'Вопрос',
  paywall_view: 'Увидел предложение',
  checkout_view: 'Открыл оплату',
  checkout_submit: 'Отправил оплату',
  share_click: 'Поделился',
  js_error: 'Ошибка в браузере',
}
const SCREEN_LABEL: Record<string, string> = {
  landing: 'главная', quiz: 'тест', analyzing: 'подсчёт', paywall: 'предложение', checkout: 'оплата', result: 'результат', notfound: 'не найдено',
}

export function eventText(name: string, props: Record<string, string | number | boolean | null> | null): string {
  const base = EVENT_LABEL[name] ?? name
  const p = props ?? {}
  switch (name) {
    case 'screen_view': return `${base}: ${SCREEN_LABEL[String(p.screen)] ?? String(p.screen ?? '')}`
    case 'question_view': return `${base} ${p.n ?? ''}`
    case 'page_view': return `${base} ${p.path ?? ''}`
    case 'click': return `${base}: ${p.id ?? ''}`
    case 'scroll_depth': return `${base} до ${p.pct ?? ''}%`
    case 'visibility': return p.state === 'hidden' ? 'Свернул вкладку' : 'Вернулся на вкладку'
    case 'js_error': return `${base}: ${p.msg ?? ''}`
    default: return base
  }
}
