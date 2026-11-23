import { useEffect, useId, useRef, useState } from 'react'
import { track } from '../analytics'
import { api, type Figure, type Result } from '../api'

/** Исторические личности с ближайшей «народной» оценкой IQ. Честно: это не измерения. */
export function Figures({ items, iq }: { items: Figure[]; iq: number }) {
  return (
    <section>
      <h2>На кого из великих вы похожи</h2>
      <p className="muted section-lead">Ваш результат — {iq} — рядом с оценками:</p>
      <ul className="people">
        {items.map((f) => (
          <li key={f.name} className="person">
            <span className="person-mark" aria-hidden="true">{f.name.charAt(0)}</span>
            <span className="person-body">
              <b>{f.name}</b>
              <span>{f.field}, <span className="nowrap">{f.years}</span></span>
            </span>
            <span className="person-iq">IQ ≈ {f.iq}</span>
          </li>
        ))}
      </ul>
      <p className="fineprint">Это популярные ретроспективные оценки, а не результаты измерений.</p>
    </section>
  )
}

const short = (iso: string) =>
  new Date(iso).toLocaleDateString('ru-RU', { day: 'numeric', month: 'short' }).replace('.', '')

/** Линия IQ по попыткам (последние 8), текущая выделена. Нужна от двух попыток. */
export function Dynamics({ items }: { items: Result['history'] }) {
  const pts = items.slice(-8)
  const W = 320, H = 150, PX = 22, TOP = 30, BOTTOM = H - 28
  const iqs = pts.map((p) => p.iq)
  let lo = Math.min(...iqs) - 6, hi = Math.max(...iqs) + 6
  if (hi - lo < 24) { const mid = (hi + lo) / 2; lo = mid - 12; hi = mid + 12 }
  const x = (i: number) => PX + (i * (W - 2 * PX)) / Math.max(1, pts.length - 1)
  const y = (v: number) => BOTTOM - ((v - lo) / (hi - lo)) * (BOTTOM - TOP)
  const line = pts.map((p, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)} ${y(p.iq).toFixed(1)}`).join('')
  const area = `${line}L${x(pts.length - 1).toFixed(1)} ${BOTTOM}L${x(0).toFixed(1)} ${BOTTOM}Z`
  // Несколько попыток в один день — подписываем временем, иначе под точками одна и та же дата.
  const same = new Set(pts.map((p) => short(p.finished_at))).size < pts.length
  const when = (iso: string) => same ? new Date(iso).toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' }) : short(iso)
  const label = 'Динамика IQ: ' + pts.map((p) => `${short(p.finished_at)} — ${p.iq}${p.current ? ' (эта попытка)' : ''}`).join(', ')

  return (
    <svg className="dyn" viewBox={`0 0 ${W} ${H}`} role="img" aria-label={label}>
      <line className="dyn-base" x1={PX - 10} x2={W - PX + 10} y1={BOTTOM} y2={BOTTOM} />
      <path className="dyn-area" d={area} />
      <path className="dyn-line" d={line} />
      {pts.map((p, i) => (
        <g key={p.id} className={p.current ? 'dyn-pt current' : 'dyn-pt'}>
          {p.current && <circle cx={x(i)} cy={y(p.iq)} r="10" className="dyn-halo" />}
          <circle cx={x(i)} cy={y(p.iq)} r={p.current ? 5.5 : 4} />
          <text x={x(i)} y={y(p.iq) - 12} textAnchor="middle" className="dyn-val">{p.iq}</text>
          <text x={x(i)} y={H - 8} textAnchor="middle" className="dyn-date">{p.current ? 'сейчас' : when(p.finished_at)}</text>
        </g>
      ))}
    </svg>
  )
}

/** Короткое уведомление внизу экрана; читается экранным диктором. */
function useToast() {
  const [text, setText] = useState('')
  const timer = useRef<ReturnType<typeof setTimeout>>(undefined)
  useEffect(() => () => clearTimeout(timer.current), [])
  const show = (t: string) => {
    clearTimeout(timer.current)
    setText(t)
    timer.current = setTimeout(() => setText(''), 2600)
  }
  const node = <div className={'toast' + (text ? ' shown' : '')} role="status" aria-live="polite">{text}</div>
  return [show, node] as const
}

/**
 * «Поделиться»: ссылка создаётся на сервере (идемпотентно), затем системное меню или копирование.
 * Запрос стартует уже на pointerdown: к click ссылка обычно готова, и браузер не теряет «жест пользователя»,
 * без которого navigator.share отказывает (Safari, встроенный браузер Telegram).
 */
export function ShareButton({ id }: { id: string }) {
  const link = useRef<Promise<string> | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [manual, setManual] = useState('')
  const [toast, toastNode] = useToast()

  const prepare = () => {
    link.current ??= api.share(id).then((s) => s.url).catch((e) => {
      link.current = null
      throw e
    })
    return link.current
  }

  const copy = async (url: string) => {
    try {
      await navigator.clipboard.writeText(url)
      track('share_click', { method: 'copy' })
      toast('Ссылка скопирована')
    } catch {
      setManual(url) // буфер обмена недоступен — показываем ссылку, её можно выделить и скопировать
    }
  }

  const share = async () => {
    setBusy(true)
    setError('')
    try {
      const url = await prepare()
      if (typeof navigator.share === 'function') {
        try {
          await navigator.share({ url, title: 'Мой результат IQ-теста' })
          track('share_click', { method: 'native' })
        } catch (e) {
          if ((e as Error).name !== 'AbortError') await copy(url) // отказ системы, а не человек закрыл меню
        }
      } else {
        await copy(url)
      }
    } catch (e) {
      setError((e as Error).message)
    }
    setBusy(false)
  }

  return (
    <>
      <button className="btn btn-primary" data-track="share" onPointerDown={() => void prepare().catch(() => {})} onClick={share} disabled={busy}>
        <ShareIcon />{busy ? 'Готовим ссылку…' : 'Поделиться результатом'}
      </button>
      {manual && (
        <input className="share-url" readOnly value={manual} aria-label="Ссылка на результат" onFocus={(e) => e.currentTarget.select()} />
      )}
      {error && <p className="alert-error" role="alert">{error}</p>}
      {toastNode}
    </>
  )
}

const ShareIcon = () => (
  <svg className="btn-icon" viewBox="0 0 20 20" aria-hidden="true">
    <path d="M10 13V3M6 7l4-4 4 4M4 11v5a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1v-5" />
  </svg>
)

/** PDF-сертификат: обычная ссылка на скачивание, имя — необязательно, до 60 символов (сервер обрежет так же). */
export function Certificate({ id }: { id: string }) {
  const [name, setName] = useState('')
  const field = useId()
  return (
    <div className="card cert-card">
      <h3>Сертификат PDF</h3>
      <label htmlFor={field}>Имя на сертификате <span className="optional">— необязательно</span></label>
      <input id={field} type="text" autoComplete="name" maxLength={60} placeholder="Например, Анна Иванова" enterKeyHint="done"
        value={name} onChange={(e) => setName(e.target.value)} />
      <a className="btn btn-ghost" href={api.certificateUrl(id, name)} download="iq-certificate.pdf" data-track="certificate">
        <DownloadIcon />Скачать сертификат
      </a>
    </div>
  )
}

const DownloadIcon = () => (
  <svg className="btn-icon" viewBox="0 0 20 20" aria-hidden="true">
    <path d="M10 3v10M6 9l4 4 4-4M4 16h12" />
  </svg>
)
