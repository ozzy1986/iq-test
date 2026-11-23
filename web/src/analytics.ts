import { all as experiments } from './experiments'

/** Собственная статистика: события копятся и уходят пачкой на /api/collect (контракт — docs/analytics.md). */
type Props = Record<string, string | number | boolean | null>
type Ev = { n: string; t: number; p?: Props }

const ENDPOINT = '/api/collect'
const MAX_EVENTS = 50
const MAX_BODY = 15_000
const FLUSH_MS = 5000
const UTM = ['source', 'medium', 'campaign', 'content', 'term']

let queue: Ev[] = []
let start = 0
let timer: ReturnType<typeof setTimeout> | undefined
let page = ''
let depth = 0
let errors = 0

const now = () => performance.now()
const guard = <A extends unknown[]>(fn: (...a: A) => void) => (...a: A) => {
  try {
    fn(...a)
  } catch {
    /* статистика не должна ломать сайт */
  }
}

/** Активное время: только пока вкладка видима. Нужно для `ms` у ответа на вопрос. */
let visible = true
let since = 0
let acc = 0
export const activeMs = (): number => Math.round(acc + (visible ? now() - since : 0))

function utm(): Record<string, string | null> {
  let found: Record<string, string | null> | undefined
  try {
    const raw = sessionStorage.getItem('iq.utm')
    if (raw) found = JSON.parse(raw)
  } catch { /* нет хранилища или битое значение */ }
  const q = new URLSearchParams(location.search)
  if (!found && UTM.some((k) => q.get('utm_' + k))) {
    found = Object.fromEntries(UTM.map((k) => [k, q.get('utm_' + k)?.slice(0, 64) || null]))
    try {
      sessionStorage.setItem('iq.utm', JSON.stringify(found))
    } catch { /* ок */ }
  }
  return found ?? Object.fromEntries(UTM.map((k) => [k, null]))
}

let ctxUtm: Record<string, string | null> | undefined
let ref: string | null | undefined

/** UTM и referrer берутся с посадочной страницы, пока в адресе ещё есть query. */
function landing() {
  ctxUtm ??= utm()
  if (ref === undefined) {
    ref = null
    try {
      if (document.referrer && new URL(document.referrer).origin !== location.origin) ref = document.referrer.slice(0, 255)
    } catch { /* ок */ }
  }
}

function ctx() {
  landing()
  let tz = ''
  try {
    tz = Intl.DateTimeFormat().resolvedOptions().timeZone
  } catch { /* ок */ }
  return {
    path: location.pathname, ref, utm: ctxUtm,
    sw: window.screen.width, sh: window.screen.height, dpr: Math.round(devicePixelRatio * 100) / 100,
    tz, lang: navigator.language, wd: !!navigator.webdriver, exp: experiments(),
  }
}

function send(events: Ev[], c: ReturnType<typeof ctx>) {
  const body = JSON.stringify({ v: 1, ctx: c, events })
  if (body.length > MAX_BODY && events.length > 1) {
    const mid = events.length >> 1
    const shift = events[mid].t
    send(events.slice(0, mid), c)
    send(events.slice(mid).map((e) => ({ ...e, t: e.t - shift })), c)
    return
  }
  fetch(ENDPOINT, {
    method: 'POST', keepalive: true, credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json' }, body,
  }).catch(() => {})
}

export const flush = guard(() => {
  clearTimeout(timer)
  timer = undefined
  if (!queue.length) return
  const events = queue
  queue = []
  send(events, ctx())
})

export const track = guard((n: string, p?: Props) => {
  if (!queue.length) start = now()
  queue.push({ n, t: Math.round(now() - start), ...(p && { p }) })
  if (queue.length >= MAX_EVENTS) flush()
  else timer ??= setTimeout(flush, FLUSH_MS)
})

export const screen = (name: string) => track('screen_view', { screen: name })

function pageView() {
  if (location.pathname === page) return
  page = location.pathname
  depth = 0
  track('page_view', { path: page })
}

const clean = (s: string) => s.replace(/(https?:\/\/[^\s?#]*)[?#]\S*/g, '$1').slice(0, 128)

function onError(msg: unknown) {
  if (errors++ < 10) track('js_error', { msg: clean(String(msg)) })
}

function onScroll() {
  const h = document.documentElement.scrollHeight
  if (!h) return
  const pct = ((scrollY + innerHeight) / h) * 100
  for (const mark of [25, 50, 75, 100]) {
    if (pct >= mark - 1 && depth < mark) {
      depth = mark
      track('scroll_depth', { pct: mark })
    }
  }
}

export function init() {
  try {
    since = now()
    landing()
    for (const m of ['pushState', 'replaceState'] as const) {
      const orig = history[m]
      history[m] = function (this: History, ...args: Parameters<typeof orig>) {
        const r = orig.apply(this, args)
        guard(pageView)()
        return r
      }
    }
    addEventListener('popstate', guard(pageView))
    addEventListener('scroll', guard(onScroll), { passive: true })
    addEventListener('error', guard((e: ErrorEvent) => onError(e.message || 'error')))
    addEventListener('unhandledrejection', guard((e: PromiseRejectionEvent) => onError(e.reason?.message ?? e.reason)))
    addEventListener('pagehide', flush)
    document.addEventListener('visibilitychange', guard(() => {
      const hidden = document.visibilityState === 'hidden'
      if (hidden && visible) acc += now() - since
      if (!hidden && !visible) since = now()
      visible = !hidden
      track('visibility', { state: hidden ? 'hidden' : 'visible' })
      if (hidden) flush()
    }))
    document.addEventListener('click', guard((e: MouseEvent) => {
      const id = (e.target as Element | null)?.closest?.('[data-track]')?.getAttribute('data-track')
      if (id && /^[a-z0-9_]{1,48}$/.test(id)) track('click', { id })
    }), true)
    visible = document.visibilityState !== 'hidden'
    pageView()
  } catch {
    /* см. guard */
  }
}
