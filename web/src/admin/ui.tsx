import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react'
import { AdminError, type Period } from './api'
import { PRESETS, ago, presetPeriod, type PresetKey } from './format'

export type Nav = (path: string) => void

/** Контекст экранов: период, навигация и реакция на «сессия истекла». */
export type Ctx = {
  period: Period
  nav: Nav
  onUnauthorized: () => void
}

/** Загрузка данных экрана: повторяется при смене ключа, 401 отправляет на вход, ошибка показывается с кнопкой «Повторить». */
export function useLoad<T>(load: () => Promise<T>, key: string, onUnauthorized: () => void) {
  const [state, setState] = useState<{ data: T | null; error: string; loading: boolean }>({ data: null, error: '', loading: true })
  const run = useRef(load)
  run.current = load
  const unauthorized = useRef(onUnauthorized)
  unauthorized.current = onUnauthorized
  const [tick, setTick] = useState(0)

  useEffect(() => {
    let alive = true
    setState((s) => ({ ...s, loading: true, error: '' }))
    run.current().then(
      (data) => { if (alive) setState({ data, error: '', loading: false }) },
      (e: unknown) => {
        if (!alive) return
        if (e instanceof AdminError && e.status === 401) unauthorized.current()
        setState((s) => ({ data: s.data, error: e instanceof Error ? e.message : 'Ошибка', loading: false }))
      },
    )
    return () => { alive = false }
  }, [key, tick])

  return { ...state, reload: useCallback(() => setTick((t) => t + 1), []) }
}

export function Loadable<T>({ state, children }: { state: ReturnType<typeof useLoad<T>>; children: (data: T) => ReactNode }) {
  if (state.error && !state.data)
    return (
      <div className="adm-state" role="alert">
        <p>{state.error}</p>
        <button className="btn btn-ghost" onClick={state.reload}>Повторить</button>
      </div>
    )
  if (!state.data) return <div className="adm-state"><div className="spinner" role="status" aria-label="Загрузка" /></div>
  return (
    <div className={state.loading ? 'adm-stale' : undefined} aria-busy={state.loading}>
      {state.error && <p className="alert-error" role="alert">{state.error}</p>}
      {children(state.data)}
    </div>
  )
}

export function PeriodBar({ preset, onChange }: { preset: PresetKey; onChange: (key: PresetKey) => void }) {
  return (
    <div className="adm-presets" role="group" aria-label="Период">
      {PRESETS.map((p) => (
        <button key={p.key} className={`adm-chip${preset === p.key ? ' on' : ''}`} aria-pressed={preset === p.key} onClick={() => onChange(p.key)}>
          {p.label}
        </button>
      ))}
    </div>
  )
}

export function periodOf(key: PresetKey): Period {
  return presetPeriod(key)
}

/** Свежесть сводок: данные считает cron раз в 5 минут. */
export function Fresh({ at }: { at: string | null }) {
  return <p className="fineprint adm-fresh">Сводки обновлены: {ago(at)} · пересчёт каждые 5 минут, даты — по Москве</p>
}

export function Kpi({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return (
    <li className="adm-kpi">
      <span>{label}</span>
      <b>{value}</b>
      {hint && <em>{hint}</em>}
    </li>
  )
}
