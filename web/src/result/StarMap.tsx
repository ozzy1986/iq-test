import { useId, useLayoutEffect, useRef, useState, type CSSProperties } from 'react'
import { reducedMotion } from '../motion'
import './StarMap.css'

/**
 * value — доля верных 0..1; null — значение закрыто (платные данные на клиент не приходят).
 * dots — ответы по заданиям категории (true — верно), в порядке заданий.
 */
export type Skill = { key: string; title: string; value: number | null; dots?: boolean[] }

type Props = {
  skills: Skill[]
  iq: number
  /** Процентиль 1..99 — длина дуги вокруг IQ. */
  percentile: number
  locked?: boolean
  onUnlock?: () => void
  cta?: string
  /** data-track кнопки (docs/analytics.md). */
  track?: string
}

// Геометрия в единицах viewBox (квадрат S×S): при ширине экрана 360 px единица ≈ пиксель.
const S = 320
const C = S / 2
const CORE = 36 // диск с IQ
const R0 = 46 // откуда начинаются оси и значения
const R = 92 // конец оси = 100%
const ARC = 106 // дуга с точками заданий
const COLORS = ['#a78bfa', '#60a5fa', '#34d399', '#f0abfc']
// Крест: первые два навыка — на вертикальной оси (у «Числовых закономерностей» самое длинное слово, сбоку оно
// не помещается на 360 px), остальные — по бокам. Подписи боковых осей стоят в углу над точками, а не рядом с ними.
const SLOTS = [-90, 90, 0, 180]
const SIDES = ['top', 'bottom', 'right', 'left']
const CYCLE = [0, 2, 1, 3] // обход по часовой стрелке: верх, право, низ, лево

/** FNV-1a: детерминированная «случайность», чтобы декорации не дрожали между рендерами. */
function hash(s: string): number {
  let h = 2166136261
  for (let i = 0; i < s.length; i++) h = Math.imul(h ^ s.charCodeAt(i), 16777619)
  return (h >>> 0) / 4294967296
}

// Фоновые звёзды одинаковы у всех: это декорация, а не данные. Генератор — LCG, чтобы точки не сбивались в кучки.
let seed = 7
const rnd = () => ((seed = (Math.imul(seed, 1103515245) + 12345) >>> 0) / 4294967296)
const STARS = Array.from({ length: 30 }, () => [4 + rnd() * (S - 8), 4 + rnd() * (S - 8), 0.5 + rnd() * 1.1])

const f = (n: number) => n.toFixed(1)
const pt = (deg: number, r: number) => [C + r * Math.cos((deg * Math.PI) / 180), C + r * Math.sin((deg * Math.PI) / 180)]
const pct = (v: number) => Math.round(Math.min(1, Math.max(0, v)) * 100)
const ms = (n: number, more?: object) => ({ '--d': `${Math.round(n)}ms`, ...more }) as CSSProperties

const Lock = () => (
  <svg className="sm-lock" viewBox="0 0 16 16" aria-hidden="true">
    <rect x="3" y="7" width="10" height="7" rx="1.6" />
    <path d="M5.5 7V5a2.5 2.5 0 0 1 5 0v2" fill="none" />
  </svg>
)

export default function StarMap({ skills, iq, percentile, locked = false, onUnlock, cta = 'Открыть полный профиль', track }: Props) {
  const [still] = useState(reducedMotion)
  const root = useRef<HTMLDivElement>(null)
  const u = useId().replace(/[^\w-]/g, '')
  const list = skills.slice(0, 4)
  const n = list.length

  // Закрытые навыки получают выдуманные значения и точки: под вуалью видна форма, но не данные.
  const items = list.map((s, i) => {
    const real = s.value != null
    const v = real ? (s.value as number) : 0.45 + 0.45 * hash(s.key)
    const dots = real ? s.dots ?? [] : Array.from({ length: 7 + (hash(s.key + 'n') > 0.5 ? 1 : 0) }, (_, j) => hash(s.key + j) < v)
    const a = SLOTS[i]
    const r = R0 + (R - R0) * Math.min(1, Math.max(0, v))
    return { s, i, real, v, dots, a, r, c: COLORS[i], side: SIDES[i] }
  })
  const first = Math.max(0, items.findIndex((it) => it.real))
  const order = CYCLE.filter((i) => i < n)
  const start = Math.max(0, order.indexOf(first))
  const ring = order.slice(start).concat(order.slice(0, start)) // контур начинается с открытого навыка
  const step = (k: number) => ring.indexOf(k) // порядок появления

  // Лепесток: кубические кривые с опорными точками на осях — стороны прогибаются к центру.
  let petal = ''
  ring.forEach((k, j) => {
    const a = items[k]
    const b = items[ring[(j + 1) % ring.length]]
    const [x, y] = pt(a.a, a.r)
    if (!j) petal = `M${f(x)} ${f(y)}`
    const [x1, y1] = pt(a.a, a.r * 0.7)
    const [x2, y2] = pt(b.a, b.r * 0.7)
    const [x3, y3] = pt(b.a, b.r)
    petal += `C${f(x1)} ${f(y1)} ${f(x2)} ${f(y2)} ${f(x3)} ${f(y3)}`
  })

  // Сколько места занимают точки вдоль дуги: по нему боковые подписи поднимаются над точками.
  const gap = (m: number) => Math.min(9, (0.62 * ARC) / Math.max(1, m - 1))
  let seq = 0
  const marks = (it: (typeof items)[number]) =>
    it.dots.map((ok, j) => {
      const g = gap(it.dots.length)
      const [x, y] = pt(it.a + ((j - (it.dots.length - 1) / 2) * g * 180) / Math.PI / ARC, ARC)
      const st = ms(1500 + 40 * seq++)
      const rr = g < 7 ? 2.2 : 2.8
      return ok ? (
        <g key={j} transform={`translate(${f(x)} ${f(y)})`}>
          <g className="sm-pop" style={st}>
            <circle r={rr * 2.4} fill={it.c} opacity="0.5" filter={`url(#s${u})`} />
            <circle r={rr} fill={it.c} />
            <circle r={rr * 0.4} fill="#fff" />
          </g>
        </g>
      ) : (
        <circle key={j} className="sm-miss sm-fade" cx={f(x)} cy={f(y)} r={rr - 0.4} style={st} />
      )
    })

  const node = (it: (typeof items)[number]) => {
    const [x, y] = pt(it.a, it.r)
    const [ax, ay] = pt(it.a, CORE + 3)
    const [ex, ey] = pt(it.a, ARC - 8)
    const k = step(it.i)
    return (
      <g key={it.s.key}>
        <line className="sm-axis" x1={f(ax)} y1={f(ay)} x2={f(ex)} y2={f(ey)} pathLength={1} style={ms(200 + 60 * k)} />
        <path className="sm-arc" d={arcPath(it.a, it.dots.length)} stroke={it.c} />
        <line className="sm-pulse" x1={f(ax)} y1={f(ay)} x2={f(x)} y2={f(y)} stroke={it.c} pathLength={100} style={ms(2300 + 650 * k)} />
        {marks(it)}
        <g transform={`translate(${f(x)} ${f(y)})`}>
          <circle className="sm-ping" r="6" stroke={it.c} style={ms(2100 + 300 * k)} />
          <g className="sm-node" style={ms(900 + 150 * k)}>
            <circle r="13" fill={it.c} opacity="0.42" filter={`url(#s${u})`} />
            <circle r="5.5" fill={it.c} stroke="#fff" strokeWidth="1.8" />
          </g>
        </g>
      </g>
    )
  }
  const arcPath = (deg: number, m: number) => {
    const half = ((Math.max(1, m - 1) / 2) * gap(m) + 6) / ARC
    const [x1, y1] = pt(deg - (half * 180) / Math.PI, ARC)
    const [x2, y2] = pt(deg + (half * 180) / Math.PI, ARC)
    return `M${f(x1)} ${f(y1)}A${ARC} ${ARC} 0 0 1 ${f(x2)} ${f(y2)}`
  }

  const back = items.filter((it) => !it.real)
  const front = items.filter((it) => it.real)
  const lift = Math.max(...items.map((it) => (Math.max(1, it.dots.length - 1) / 2) * gap(it.dots.length))) + 12

  const label =
    `Профиль навыков. IQ ${iq}, выше чем у ${percentile}% людей. ` +
    front.map((it) => `${it.s.title}: ${pct(it.v)}%${it.dots.length ? ` (${it.dots.filter(Boolean).length} из ${it.dots.length})` : ''}`).join('; ') +
    (back.length ? '. Остальные навыки доступны в полном отчёте.' : '.')

  useLayoutEffect(() => {
    const el = root.current
    if (!el || still) return
    const nums = [...el.querySelectorAll<HTMLElement>('[data-to]')]
    const put = (e: number) => nums.forEach((x) => (x.textContent = Math.round(+x.dataset.to! * e) + (x.dataset.suf ?? '')))
    put(0)
    let raf = 0
    let io: IntersectionObserver | undefined
    const go = () => {
      io?.disconnect()
      el.classList.add('sm-go')
      const t0 = performance.now()
      const tick = (t: number) => {
        const k = Math.min(1, (t - t0) / 1800)
        put(1 - (1 - k) ** 3)
        if (k < 1) raf = requestAnimationFrame(tick)
      }
      raf = requestAnimationFrame(tick)
    }
    // Карта строится, когда её видно: иначе анимация отыграла бы за краем экрана.
    if (typeof IntersectionObserver == 'function') {
      io = new IntersectionObserver((e) => e.some((x) => x.isIntersecting) && go(), { threshold: 0.35 })
      io.observe(el.querySelector('.sm')!)
    } else go()
    return () => {
      io?.disconnect()
      cancelAnimationFrame(raf)
    }
  }, [still])

  const grad = (id: string, x2 = 1, y2 = 1) => (
    <linearGradient id={id + u} x1="0" y1="0" x2={x2} y2={y2}>
      {COLORS.map((c, i) => <stop key={c} offset={i / 3} stopColor={c} />)}
    </linearGradient>
  )

  return (
    <div ref={root} className={`sm-card${locked ? ' sm-locked' : ''}${still ? ' sm-still sm-go' : ''}`}>
      {locked && <div className="sm-veil" style={ms(900)} />}
      <div className="sm-stage">
        <div className="sm" role="img" aria-label={label}>
          <svg className="sm-svg" viewBox={`0 0 ${S} ${S}`} aria-hidden="true">
            <defs>
              {grad('p')}
              <radialGradient id={'a' + u}>
                <stop offset="0" stopColor="#8b5cf6" stopOpacity="0.5" />
                <stop offset="0.45" stopColor="#3b82f6" stopOpacity="0.16" />
                <stop offset="1" stopColor="#3b82f6" stopOpacity="0" />
              </radialGradient>
              <linearGradient id={'w' + u} x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stopColor="#8b5cf6" stopOpacity="0" />
                <stop offset="1" stopColor="#a78bfa" stopOpacity="0.5" />
              </linearGradient>
              {/* Настоящее гауссово размытие, а не радиальные градиенты: от него «сказочная» дымка вокруг точек. */}
              <filter id={'s' + u} x="-150%" y="-150%" width="400%" height="400%"><feGaussianBlur stdDeviation="4.5" /></filter>
              <filter id={'h' + u} x="-50%" y="-50%" width="200%" height="200%"><feGaussianBlur stdDeviation="12" /></filter>
              {locked && <filter id={'b' + u} x="-20%" y="-20%" width="140%" height="140%"><feGaussianBlur stdDeviation="2.5" /></filter>}
            </defs>
            <circle className="sm-amb" cx={C} cy={C} r={R * 1.5} fill={`url(#a${u})`} />
            {[0, 1, 2, 3].map((g) => (
              <g key={g} className="sm-tw" style={{ '--t': `${2.8 + g * 1.1}s`, '--d': `${-g * 1.3}s` } as CSSProperties}>
                {STARS.filter((_, i) => i % 4 === g).map(([x, y, r], i) => <circle key={i} cx={f(x)} cy={f(y)} r={r.toFixed(2)} />)}
              </g>
            ))}
            <g className="sm-sweep">
              <path d={`M${C} ${C}L${pt(-30, R * 1.12).map(f).join(' ')}A${R * 1.12} ${R * 1.12} 0 0 1 ${f(C + R * 1.12)} ${C}Z`} fill={`url(#w${u})`} />
              <line x1={C} y1={C} x2={f(C + R * 1.12)} y2={C} />
            </g>
            <g className="sm-guides sm-fade">
              <path fillRule="evenodd" d={`M${C - R * 0.88} ${C}a${R * 0.88} ${R * 0.88} 0 1 0 ${R * 1.76} 0a${R * 0.88} ${R * 0.88} 0 1 0 ${-R * 1.76} 0ZM${C - R * 0.64} ${C}a${R * 0.64} ${R * 0.64} 0 1 0 ${R * 1.28} 0a${R * 0.64} ${R * 0.64} 0 1 0 ${-R * 1.28} 0Z`} className="sm-band" />
              {[0.52, 0.64, 0.76, 0.88].map((k) => <circle key={k} className="sm-dash" cx={C} cy={C} r={f(R * k)} />)}
              <circle className="sm-outer" cx={C} cy={C} r={R} />
            </g>
            {items.map((it, i) => (
              <g key={i} className={`sm-orbit${i % 2 ? ' sm-rev' : ''}`} style={{ '--t': `${47 + i}s` } as CSSProperties}>
                <circle cx={C} cy={C} r={f(R * (0.84 + i * 0.02))} stroke={it.c} strokeDasharray={`${2 + i} ${5 + i * 2}`} />
                <g transform={`rotate(${i * 90 + 45} ${C} ${C})`}>
                  <circle cx={f(C + R * (0.84 + i * 0.02))} cy={C} r="5" fill={it.c} opacity="0.55" filter={`url(#s${u})`} />
                  <circle cx={f(C + R * (0.84 + i * 0.02))} cy={C} r="1.6" fill="#fff" />
                </g>
              </g>
            ))}
            <g filter={locked ? `url(#b${u})` : undefined}>
              <path className="sm-halo" d={petal} stroke={`url(#p${u})`} filter={`url(#h${u})`} style={ms(1200)} />
              <path className="sm-fill" d={petal} fill={`url(#p${u})`} style={ms(1300)} />
              <path className="sm-line" d={petal} pathLength={1} style={ms(500)} />
              {back.map(node)}
            </g>
            <circle className="sm-bloom" cx={C} cy={C} r={CORE * 2.6} filter={`url(#h${u})`} />
          </svg>
          <svg className="sm-svg sm-front" viewBox={`0 0 ${S} ${S}`} aria-hidden="true">
            {front.map(node)}
            <g className="sm-core sm-fade">
              <circle cx={C} cy={C} r={CORE} className="sm-disk" />
              <circle cx={C} cy={C} r={CORE + 5} className="sm-track" />
            </g>
            <circle className="sm-prog" cx={C} cy={C} r={CORE + 5} stroke={`url(#q${u})`} pathLength={100}
              strokeDasharray={`${Math.min(99, Math.max(1, percentile))} 100`} transform={`rotate(-90 ${C} ${C})`} style={ms(100)} />
            <defs>{grad('q', 1, 0)}</defs>
          </svg>
          <div className="sm-iq sm-fade" aria-hidden="true">
            <b data-to={iq}>{iq}</b>
            <span>IQ</span>
          </div>
          {items.map((it) => {
            const k = step(it.i)
            const side = it.side === 'right' || it.side === 'left'
            const [x, y] = side ? [it.side === 'right' ? S - 2 : 2, C - lift] : pt(it.a, ARC + 10)
            return (
              <div key={it.s.key} className={`sm-label sm-${it.side}${it.real ? '' : ' sm-off'}`} aria-hidden="true"
                style={ms(950 + 150 * k, { left: f((x / S) * 100) + '%', top: f((y / S) * 100) + '%', color: it.c })}>
                <span className="sm-name">{it.s.title}</span>
                {it.real ? <b className="sm-val" data-to={pct(it.v)} data-suf="%">{pct(it.v)}%</b> : <Lock />}
              </div>
            )
          })}
        </div>
      </div>
      <p className="sm-legend sm-fade" style={ms(1500)} aria-hidden="true"><i className="sm-yes" />Верно<i className="sm-no" />Неверно</p>
      <ul className="sm-rows">
        {items.map((it, i) => {
          const ok = it.dots.filter(Boolean).length
          return (
            <li key={it.s.key} className={`sm-row sm-fade${it.real ? '' : ' sm-off'}`} style={ms(1600 + 90 * i, { color: it.c })} aria-hidden={!it.real}>
              <span className="sm-rn">{it.s.title}</span>
              <b>{it.real ? (it.dots.length ? `${ok}/${it.dots.length}` : `${pct(it.v)}%`) : <Lock />}</b>
              <span className="sm-bar"><i style={{ width: pct(it.v) + '%' }} /></span>
              <span className="sm-sq">{it.dots.map((d, j) => <i key={j} className={d ? 'sm-on' : undefined} />)}</span>
            </li>
          )
        })}
      </ul>
      {locked && (
        <button type="button" className="sm-cta" style={ms(1400)} onClick={onUnlock} data-track={track}>
          <Lock />
          {cta}
        </button>
      )}
    </div>
  )
}
