export type Fig = {
  shape: 'circle' | 'square' | 'triangle' | 'diamond' | 'cross' | 'arrow'
  count: number
  fill: 'solid' | 'none' | 'light'
  rot: number
  size?: number
}
export type Option = { text?: string; fig?: Fig }
export type Question = {
  id: string
  prompt: string
  series?: string
  figure?: { cols: number; cells: (Fig | null)[] }
  options: Option[]
  category: string
}
export type Plan = {
  id: string
  title: string
  currency: string
  trial_amount: number
  trial_days: number
  amount: number
  period_days: number
}
/** Предложение к оплате: из SessionState или из ответа 409 «Цена изменилась». */
export type PriceOffer = { trial: boolean; amount: number; days: number }
export type Subscription = {
  trial: boolean
  plan: string
  status: 'active' | 'canceled'
  started_at: string
  current_period_end: string
  active: boolean
}
export type SessionState = {
  id: string
  status: 'started' | 'finished'
  questions: Question[]
  answers: Record<string, number>
  plan: Plan
  /** Что будет списано сейчас: пробный период для новых, полная цена для вернувшихся. */
  offer: PriceOffer
  subscription: Subscription | null
  access: boolean
  email: string | null
  lead_email: string | null
  /** Бесплатная часть результата: есть только у завершённого прохождения, подписка не нужна. */
  preview?: Preview
}
/** Бесплатно после завершения (docs/api.md): IQ и одна самая сильная категория. Остальное — только в Result. */
export type Preview = {
  duration_sec: number
  answered: number
  total: number
  categories: string[]
  iq: number
  margin: number
  percentile: number
  level: { title: string; text: string }
  teaser: { key: string; title: string; correct: number; total: number }
}
/** Историческая личность с популярной ретроспективной оценкой IQ (не измерение). */
export type Figure = { name: string; years: string; field: string; iq: number; portrait: string | null }
export type Result = {
  iq: number
  margin: number
  history: { id: string; finished_at: string; iq: number; current: boolean }[]
  percentile: number
  level: { title: string; text: string }
  correct: number
  total: number
  duration_sec: number
  breakdown: { key: string; title: string; correct: number; total: number }[]
  insights: string[]
  review: {
    n: number
    category: string
    prompt: string
    series: string | null
    figure: Question['figure'] | null
    difficulty: number
    your: Option | null
    right: Option
    is_correct: boolean
    explain: string
  }[]
  /** Три личности с ближайшей оценкой, по возрастанию iq. */
  figures: Figure[]
  subscription: Subscription
}
export type Share = { url: string; image: string }

export class ApiError extends Error {
  /** offer — новая цена при 409 «Цена изменилась» у оплаты: показать её и дождаться подтверждения. */
  constructor(public status: number, message: string, public offer?: PriceOffer) {
    super(message)
  }
}

const isOffer = (o: unknown): o is PriceOffer =>
  typeof o === 'object' && o !== null &&
  typeof (o as PriceOffer).trial === 'boolean' && typeof (o as PriceOffer).amount === 'number' && typeof (o as PriceOffer).days === 'number'

const TIMEOUT_MS = 15_000
const FALLBACK = 'Что-то пошло не так. Попробуйте ещё раз.'

async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
  let res: Response
  try {
    res = await fetch('/api' + path, {
      method,
      headers: body ? { 'Content-Type': 'application/json' } : undefined,
      body: body ? JSON.stringify(body) : undefined,
      // Профиль — в HttpOnly-cookie, которую ставит сервер; она уходит только на свой адрес (/api того же сайта).
      credentials: 'same-origin',
      signal: AbortSignal.timeout(TIMEOUT_MS),
    })
  } catch {
    throw new ApiError(0, 'Нет соединения. Проверьте интернет и попробуйте ещё раз.')
  }
  if (!res.ok) {
    const data = await res.json().catch(() => null)
    throw new ApiError(res.status, typeof data?.detail === 'string' ? data.detail : FALLBACK, isOffer(data?.offer) ? data.offer : undefined)
  }
  return res.status === 204 ? (undefined as T) : res.json()
}

export type Offer = { plan: Plan; questions: number; minutes: number }
let planRequest: Promise<Offer> | undefined
/** Тариф уже пришёл со страницей (блок первого задания) — повторно спрашивать сервер не нужно. */
export const seedPlan = (offer: Offer) => {
  planRequest ??= Promise.resolve(offer)
}

/** Ответ на первое задание с главной: прохождение создаётся вместе с ним (docs/api.md, POST /api/sessions). */
export type FirstAnswer = { token: string; option: number; ms?: number }

export const api = {
  /** Тариф запрашивается один раз за визит: цена на всех экранах берётся с сервера. */
  plan: () => (planRequest ??= request<Offer>('GET', '/plan').catch((e) => {
    planRequest = undefined
    throw e
  })),
  /** Профиль (подписка и история) сервер берёт из своей cookie или выдаёт новый — клиент его не знает. */
  create: (first?: FirstAnswer) => request<SessionState>('POST', '/sessions', first ? { first } : undefined),
  get: (id: string) => request<SessionState>('GET', `/sessions/${id}`),
  /** ms — активное время на вопросе (docs/analytics.md §4); бэкенд без поддержки лишнее поле игнорирует. */
  answer: (id: string, qid: string, option: number, ms?: number) =>
    request<unknown>('PUT', `/sessions/${id}/answers/${qid}`, ms === undefined ? { option } : { option, ms }),
  finish: (id: string) => request<SessionState>('POST', `/sessions/${id}/finish`),
  lead: (id: string, email: string) => request<SessionState>('POST', `/sessions/${id}/lead`, { email }),
  /** expected_amount — сумма, которую человек видел на кнопке: сервер не спишет другую (ответит 409 с новой ценой). */
  checkout: (id: string, email: string, expectedAmount: number) =>
    request<SessionState>('POST', `/sessions/${id}/checkout`, { email, expected_amount: expectedAmount }),
  cancel: (id: string) => request<SessionState>('POST', `/sessions/${id}/subscription/cancel`),
  result: (id: string) => request<Result>('GET', `/sessions/${id}/result`),
  /** Ссылка «поделиться»: идемпотентно, повторный вызов вернёт ту же. Только при подписке. */
  share: (id: string) => request<Share>('POST', `/sessions/${id}/share`),
  /** Адрес PDF-сертификата: скачивается обычной ссылкой (Content-Disposition: attachment), cookie уходит сама. */
  certificateUrl: (id: string, name: string) => {
    const n = name.trim().slice(0, 60)
    return `/api/sessions/${id}/certificate` + (n ? `?name=${encodeURIComponent(n)}` : '')
  },
  track: (name: string, session_id?: string) => {
    request('POST', '/events', { name, session_id }).catch(() => {})
  },
}

const KEY = 'iq.session'
const read = (key: string) => {
  try {
    return localStorage.getItem(key)
  } catch {
    return null // приватный режим — живём без сохранения
  }
}
const write = (key: string, value: string | null) => {
  try {
    if (value) localStorage.setItem(key, value)
    else localStorage.removeItem(key)
  } catch {
    /* см. выше */
  }
}
/** Последнее прохождение — для кнопки «Продолжить» на главной. */
export const saved = {
  get: () => read(KEY),
  set: (id: string | null) => write(KEY, id),
}
write('iq.profile', null) // профиль из прежней версии больше не нужен: его заменила cookie

/** Где человек остановился в прохождениях этого визита: главная показывает «Продолжить» без запроса к API. */
export type Progress = { id: string; status: SessionState['status']; answered: number; total: number }
const known = new Map<string, Progress>()
export const progress = {
  get: (id: string) => known.get(id),
  set: (p: Progress) => void known.set(p.id, p),
  of: (s: SessionState): Progress =>
    ({ id: s.id, status: s.status, answered: Object.keys(s.answers).length, total: s.questions.length }),
}

export const sleep = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms))
export const isEmail = (value: string) => /^[^@\s]+@[^@\s]+\.[^@\s]{2,}$/.test(value.trim())
export const price = (kopecks: number) => `${Math.round(kopecks / 100)} ₽`
export const clock = (sec: number) => `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')}`
export const date = (iso: string) =>
  new Date(iso).toLocaleDateString('ru-RU', { day: 'numeric', month: 'long', year: 'numeric' }).replace(/\s*г\.$/, '')
