import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'
import './admin.css'
import { admin, AdminError } from './api'
import { moscowToday, type PresetKey } from './format'
import { Experiments, Recent, Sources } from './Lists'
import Overview from './Overview'
import Questions from './Questions'
import { PeriodBar, periodOf, type Ctx } from './ui'
import Visitor from './Visitor'

/**
 * Админка: отдельный экран SPA на /admin. Весь код отсюда подгружается динамическим import() только на этом адресе,
 * в бандл посетителя он не попадает. Страница закрыта от индексации (и заголовком X-Robots-Tag, и тегом).
 */
const TABS = [
  { path: '/admin', label: 'Обзор' },
  { path: '/admin/sources', label: 'Источники' },
  { path: '/admin/experiments', label: 'A/B' },
  { path: '/admin/questions', label: 'Вопросы' },
  { path: '/admin/recent', label: 'Визиты' },
] as const

const PRESET_KEY = 'iq.admin.preset'
const readPreset = (): PresetKey => {
  try {
    const v = localStorage.getItem(PRESET_KEY)
    if (v === 'today' || v === 'yesterday' || v === '7d' || v === '30d') return v
  } catch { /* хранилище недоступно — берём значение по умолчанию */ }
  return '7d'
}

type Auth = 'checking' | 'out' | 'in'

export default function AdminApp() {
  const [auth, setAuth] = useState<Auth>('checking')
  const [path, setPath] = useState(location.pathname)
  const [preset, setPreset] = useState<PresetKey>(readPreset)
  const [refresh, setRefresh] = useState(0)

  useEffect(() => {
    document.title = 'Админка — IQ-тест'
    if (!document.querySelector('meta[name="robots"]')) {
      const m = document.createElement('meta')
      m.name = 'robots'
      m.content = 'noindex'
      document.head.append(m)
    }
  }, [])

  useEffect(() => {
    admin.me().then(() => setAuth('in'), () => setAuth('out'))
  }, [])

  useEffect(() => {
    const onPop = () => setPath(location.pathname)
    addEventListener('popstate', onPop)
    return () => removeEventListener('popstate', onPop)
  }, [])

  const nav = useCallback((to: string) => {
    history.pushState(null, '', to)
    setPath(to)
    scrollTo(0, 0)
  }, [])
  const onUnauthorized = useCallback(() => setAuth('out'), [])

  const choose = (key: PresetKey) => {
    setPreset(key)
    try { localStorage.setItem(PRESET_KEY, key) } catch { /* см. readPreset */ }
  }

  const today = moscowToday()
  const period = useMemo(() => periodOf(preset), [preset, today])
  const ctx: Ctx = { period, nav, onUnauthorized }

  if (auth === 'checking') return <main className="adm-shell"><div className="adm-state"><div className="spinner" role="status" aria-label="Загрузка" /></div></main>
  if (auth === 'out') return <Login onIn={() => setAuth('in')} />

  const logout = async () => {
    await admin.logout().catch(() => {})
    setAuth('out')
    nav('/admin')
  }

  const clean = path.replace(/\/+$/, '') || '/admin'
  const visitor = clean.match(/^\/admin\/visitor\/([0-9a-f-]{36})$/)
  const tab = TABS.find((t) => t.path === clean)
  const showPeriod = !visitor && clean !== '/admin/recent'

  return (
    <div className="adm-shell">
      <header className="adm-top">
        <div className="adm-top-row">
          <a className="brand" href="/admin" onClick={(e) => { e.preventDefault(); nav('/admin') }}>
            <span className="brand-mark" aria-hidden="true">IQ</span>Админка
          </a>
          <div className="adm-actions">
            <button className="link-btn" onClick={() => setRefresh((n) => n + 1)}>Обновить</button>
            <button className="link-btn" onClick={logout}>Выйти</button>
          </div>
        </div>
        <nav className="adm-tabs" aria-label="Разделы">
          {TABS.map((t) => (
            <a key={t.path} href={t.path} className={`adm-tab${tab?.path === t.path || (!tab && !visitor && t.path === '/admin') || (visitor && t.path === '/admin/recent') ? ' on' : ''}`}
              aria-current={tab?.path === t.path ? 'page' : undefined}
              onClick={(e) => { e.preventDefault(); nav(t.path) }}>
              {t.label}
            </a>
          ))}
        </nav>
      </header>
      <main className="adm-main" key={`${clean}|${refresh}`}>
        {showPeriod && <PeriodBar preset={preset} onChange={choose} />}
        {visitor ? <Visitor {...ctx} id={visitor[1]} />
          : clean === '/admin/sources' ? <Sources {...ctx} />
          : clean === '/admin/experiments' ? <Experiments {...ctx} />
          : clean === '/admin/questions' ? <Questions {...ctx} />
          : clean === '/admin/recent' ? <Recent {...ctx} />
          : <Overview {...ctx} />}
      </main>
    </div>
  )
}

function Login({ onIn }: { onIn: () => void }) {
  const [password, setPassword] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await admin.login(password)
      setPassword('')
      onIn()
    } catch (err) {
      setError(err instanceof AdminError ? err.message : 'Не удалось войти')
    }
    setBusy(false)
  }

  return (
    <main className="adm-shell adm-login">
      <form className="form-card" onSubmit={submit}>
        <h1 className="title-page">Вход в админку</h1>
        <label htmlFor="adm-password">Пароль</label>
        <input id="adm-password" type="password" autoComplete="current-password" autoFocus value={password}
          onChange={(e) => setPassword(e.target.value)} aria-invalid={error ? true : undefined} aria-describedby={error ? 'adm-error' : undefined} />
        {error && <p id="adm-error" className="alert-error" role="alert">{error}</p>}
        <button className="btn btn-primary" type="submit" disabled={busy || password === ''}>Войти</button>
      </form>
    </main>
  )
}
