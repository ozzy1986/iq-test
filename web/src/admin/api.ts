/** Клиент админского API (docs/api.md, раздел «Админка»). Этот файл и всё в src/admin грузятся только на /admin. */

export type Counts = {
  visitors: number
  visits: number
  landing: number
  quiz_start: number
  q5: number
  q15: number
  q30_answered: number
  quiz_finish: number
  paywall_view: number
  checkout_view: number
  paid: number
  revenue_kopecks: number
}
export type Summary = {
  from: string
  to: string
  source: string | null
  experiment: string | null
  totals: Counts & { revenue_per_visitor_kopecks: number | null }
  steps: { key: keyof Counts; count: number; pct_of_previous: number | null; pct_of_visitors: number | null }[]
  days: ({ day: string } & Counts)[]
  sources: string[]
  experiments: string[]
  updated_at: string | null
}
export type SourceRow = {
  source: string
  visitors: number
  quiz_start: number
  quiz_start_pct: number | null
  quiz_finish: number
  quiz_finish_pct: number | null
  paid: number
  paid_pct: number | null
  revenue_kopecks: number
  revenue_per_visitor_kopecks: number | null
}
export type Sources = { sources: SourceRow[]; updated_at: string | null }
export type Verdict = { code: 'low_data' | 'better' | 'worse' | 'no_difference'; text: string }
export type Metric = { count: number; rate_pct: number | null; p_value: number | null; verdict: Verdict | null }
export type Experiments = {
  min_visitors: number
  experiments: {
    key: string
    active: boolean
    control: string
    variants: {
      variant: string
      control: boolean
      visitors: number
      revenue_kopecks: number
      metrics: Record<'quiz_start' | 'quiz_finish' | 'paid', Metric>
    }[]
  }[]
  updated_at: string | null
}
export type QuestionRow = {
  position: number
  category: string
  category_title: string | null
  views: number
  answered: number
  dropoffs: number
  reached: number
  dropoff_pct: number | null
  timed: number
  median_ms: number | null
  p75_ms: number | null
}
export type Questions = { positions: QuestionRow[]; updated_at: string | null }
export type Step = 'visit' | 'landing' | 'quiz' | 'finish' | 'paywall' | 'checkout' | 'paid'
export type RecentVisit = {
  id: number
  visitor_id: string
  started_at: string
  source: string
  landing_path: string
  country: string | null
  city: string | null
  device: string
  os: string
  browser: string
  step: Step
}
export type Recent = { visits: RecentVisit[] }
export type VisitorInfo = {
  id: string
  first_seen: string
  last_seen: string
  is_bot: boolean
  experiments: { experiment: string; variant: string }[]
  visits: {
    id: number
    started_at: string
    last_at: string
    source: string
    referrer_host: string | null
    utm: Record<'source' | 'medium' | 'campaign' | 'content' | 'term', string | null>
    landing_path: string
    country: string | null
    city: string | null
    device: string
    os: string
    browser: string
    screen_w: number | null
    events: number
  }[]
  events: { at: string; visit_id: number; name: string; props: Record<string, string | number | boolean | null> | null }[]
  sessions: { id: string; created_at: string; finished_at: string | null; status: string; answered: number; iq: number | null; correct: number | null }[]
  payments: { id: number; session_id: string; created_at: string; amount_kopecks: number; currency: string; status: string }[]
}

export class AdminError extends Error {
  constructor(public status: number, message: string) {
    super(message)
  }
}

async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
  let res: Response
  try {
    res = await fetch('/api/admin' + path, {
      method,
      headers: body ? { 'Content-Type': 'application/json' } : undefined,
      body: body ? JSON.stringify(body) : undefined,
      credentials: 'same-origin',
      signal: AbortSignal.timeout(20_000),
    })
  } catch {
    throw new AdminError(0, 'Нет соединения. Проверьте интернет.')
  }
  if (!res.ok) {
    const data = await res.json().catch(() => null)
    throw new AdminError(res.status, typeof data?.detail === 'string' ? data.detail : 'Что-то пошло не так.')
  }
  return res.status === 204 ? (undefined as T) : res.json()
}

const query = (p: Record<string, string | null | undefined>) => {
  const q = new URLSearchParams()
  for (const [k, v] of Object.entries(p)) if (v) q.set(k, v)
  const s = q.toString()
  return s ? '?' + s : ''
}

export type Period = { from: string; to: string }

export const admin = {
  me: () => request<{ admin: true; expires_at: string }>('GET', '/me'),
  login: (password: string) => request<{ admin: true; expires_at: string }>('POST', '/login', { password }),
  logout: () => request<void>('POST', '/logout'),
  summary: (p: Period, source?: string | null, experiment?: string | null) =>
    request<Summary>('GET', '/summary' + query({ ...p, source, experiment })),
  sources: (p: Period) => request<Sources>('GET', '/sources' + query(p)),
  experiments: (p: Period) => request<Experiments>('GET', '/experiments' + query(p)),
  questions: (p: Period) => request<Questions>('GET', '/questions' + query(p)),
  recent: () => request<Recent>('GET', '/recent'),
  visitor: (id: string) => request<VisitorInfo>('GET', '/visitor/' + encodeURIComponent(id)),
}
