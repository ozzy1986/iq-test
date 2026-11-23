import { useId, useState, type CSSProperties, type ReactNode } from 'react'
import { reducedMotion } from '../motion'
import './StarMap.css'

/** value — доля верных ответов 0..1; null — значение закрыто (платные данные на клиент не приходят). */
export type Skill = { key: string; title: string; value: number | null }

type Props = { skills: Skill[]; locked: boolean; onUnlock?: () => void; cta?: string; /** data-track кнопки (docs/analytics.md). */ track?: string }

// Геометрия в единицах viewBox: квадрат не нужен — сверху и снизу место под подписи, а CTA садится ниже центра.
const W = 360
const H = 320
const CX = 180
const CY = 150
const R = 100
const MIN_R = 0.14 // звезда с нулём не должна слипаться с центром
const RAYS_MS = 350
const TOTAL_MS = 1600

/** FNV-1a: детерминированная «случайность» из ключей, чтобы декоративная карта не дрожала между рендерами. */
function hash(s: string): number {
  let h = 2166136261
  for (let i = 0; i < s.length; i++) h = Math.imul(h ^ s.charCodeAt(i), 16777619)
  return (h >>> 0) / 4294967296
}

// Фоновые звёзды одинаковы у всех: это декорация, а не данные.
const BG = Array.from({ length: 18 }, (_, i) => {
  const a = hash('bg' + i)
  const b = hash('y' + i)
  const c = hash('r' + i)
  return { x: 8 + a * (W - 16), y: 8 + b * (H - 16), r: 0.5 + c * 0.9, o: 0.2 + c * 0.45 }
})

const pct = (v: number) => Math.round(Math.min(1, Math.max(0, v)) * 100)
const ms = (n: number) => ({ '--d': `${Math.round(n)}ms` }) as CSSProperties

const Lock = () => (
  <svg className="sm-lock" viewBox="0 0 16 16" aria-hidden="true">
    <rect x="3" y="7" width="10" height="7" rx="1.6" />
    <path d="M5.5 7V5a2.5 2.5 0 0 1 5 0v2" fill="none" />
  </svg>
)

export default function StarMap({ skills, locked, onUnlock, cta = 'Открыть полный профиль', track }: Props) {
  const [still] = useState(reducedMotion)
  const uid = useId().replace(/[^\w-]/g, '')
  const n = skills.length
  const step = (TOTAL_MS - RAYS_MS) / n
  // В закрытом режиме реальным считается только первый навык; остальным рисуются выдуманные значения.
  const real = skills.map((s, i) => !(locked && i > 0) && s.value != null)

  const pts = skills.map((s, i) => {
    const a = -Math.PI / 2 - Math.PI / n + (i * 2 * Math.PI) / n
    const cos = Math.cos(a)
    const sin = Math.sin(a)
    const v = real[i] ? (s.value as number) : 0.38 + 0.5 * hash(s.key)
    const r = R * (MIN_R + (1 - MIN_R) * Math.min(1, Math.max(0, v)))
    const side = sin < -0.49 ? 'top' : sin > 0.49 ? 'bottom' : cos > 0 ? 'right' : 'left'
    // Ширина подписи: до края карты сбоку и не шире расстояния между соседними лучами — подписи не наползают.
    const lx = ((CX + (R + 12) * cos) / W) * 100
    const gap = ((2 * Math.PI * (R + 12)) / n / W) * 100 * 0.92
    const mw = side === 'right' ? 99 - lx : side === 'left' ? lx - 1 : Math.min(44, gap, 2 * Math.min(lx, 100 - lx) - 2)
    return {
      x: CX + r * cos, y: CY + r * sin,
      ex: CX + R * cos, ey: CY + R * sin,
      lx, mw, ly: ((CY + (R + 12) * sin) / H) * 100,
      side, t: RAYS_MS + i * step,
    }
  })

  const ray = (i: number) => {
    const p = pts[i]
    return <line key={'r' + i} className="sm-ray" x1={CX} y1={CY} x2={p.ex} y2={p.ey} pathLength={1} style={ms(i * 40)} />
  }
  const star = (i: number) => (
    <g key={'s' + i} transform={`translate(${pts[i].x.toFixed(1)} ${pts[i].y.toFixed(1)})`}>
      <g className="sm-star" style={ms(pts[i].t)}>
        <circle r="11" fill={`url(#h${uid})`} />
        <circle r="3.2" className="sm-core" />
      </g>
    </g>
  )
  const segs: ReactNode[] = []
  for (let i = 0; i < n; i++) {
    const a = pts[i]
    const b = pts[(i + 1) % n]
    const props = { x1: a.x, y1: a.y, x2: b.x, y2: b.y, pathLength: 1, style: { ...ms(a.t + 90), '--t': `${Math.round(step - 90)}ms` } as CSSProperties }
    segs.push(<line key={'g' + i} className="sm-seg sm-glow" {...props} />, <line key={'l' + i} className="sm-seg" {...props} />)
  }

  const first = skills[0]
  const label = locked
    ? `Профиль навыков. ${first ? `${first.title}: ${real[0] ? pct(first.value as number) + '%' : 'нет данных'}. ` : ''}` +
      'Остальные навыки доступны в полном отчёте.'
    : 'Профиль навыков. ' +
      skills.map((s, i) => `${s.title}: ${real[i] ? pct(s.value as number) + '%' : 'нет данных'}`).join('; ') + '.'

  return (
    <div className={`sm-card${locked ? ' sm-locked' : ''}${still ? ' sm-still' : ''}${n > 5 ? ' sm-dense' : ''}`}>
      {locked && <div className="sm-veil" style={ms(pts[0].t + 90)} />}
      <div className="sm-stage">
        <div className="sm" role="img" aria-label={label}>
          <svg className="sm-svg" viewBox={`0 0 ${W} ${H}`} aria-hidden="true">
            <defs>
              <radialGradient id={'h' + uid}>
                <stop offset="0" stopColor="#fff6d6" stopOpacity="0.95" />
                <stop offset="0.35" stopColor="#ffe08a" stopOpacity="0.45" />
                <stop offset="1" stopColor="#ffe08a" stopOpacity="0" />
              </radialGradient>
              {locked && (
                <filter id={'b' + uid} x="-20%" y="-20%" width="140%" height="140%">
                  <feGaussianBlur stdDeviation="2" />
                </filter>
              )}
            </defs>
            <g className="sm-bg">
              {BG.map((s, i) => <circle key={i} cx={s.x.toFixed(1)} cy={s.y.toFixed(1)} r={s.r.toFixed(2)} opacity={s.o.toFixed(2)} />)}
            </g>
            {[0.5, 1].map((k) => <circle key={k} className="sm-ring" cx={CX} cy={CY} r={R * (MIN_R + (1 - MIN_R) * k)} />)}
            {pts.map((_, i) => (locked && i === 0 ? null : ray(i)))}
            <g className="sm-data" filter={locked ? `url(#b${uid})` : undefined}>
              <polygon className="sm-fill" points={pts.map((p) => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' ')} style={ms(TOTAL_MS - 150)} />
              {segs}
              {pts.map((_, i) => (locked && i === 0 ? null : star(i)))}
            </g>
            <circle className="sm-center" cx={CX} cy={CY} r="2" />
          </svg>
          {locked && (
            <svg className="sm-svg sm-front" viewBox={`0 0 ${W} ${H}`} aria-hidden="true">
              {ray(0)}
              {star(0)}
            </svg>
          )}
          {skills.map((s, i) => (
            <div
              key={s.key}
              className={`sm-label sm-${pts[i].side}${real[i] ? '' : ' sm-off'}`}
              style={{ left: pts[i].lx.toFixed(2) + '%', top: pts[i].ly.toFixed(2) + '%', maxWidth: pts[i].mw.toFixed(1) + '%', ...ms(pts[i].t) }}
              aria-hidden="true"
            >
              <span className="sm-val">{real[i] ? `${pct(s.value as number)}%` : locked ? <Lock /> : '?'}</span>
              <span className="sm-title">{s.title}</span>
            </div>
          ))}
        </div>
        {locked && (
          <button type="button" className="sm-cta" style={ms(pts[0].t + 400)} onClick={onUnlock} data-track={track}>
            <Lock />
            {cta}
          </button>
        )}
      </div>
    </div>
  )
}
