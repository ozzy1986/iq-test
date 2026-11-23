import { useEffect, useId, useRef } from 'react'
import { reducedMotion } from '../motion'
import './IqCard.css'

type Props = {
  iq: number
  /** Погрешность; на чужом результате (/s/…) её нет. */
  margin?: number
  percentile: number
  level: { title: string; text?: string }
  /** Подпись маркера на кривой. */
  tag?: string
  /** Чей результат — для экранного диктора. */
  who?: string
}

const W = 320, H = 120, LO = 55, HI = 145, BASE = H - 22, TOP = 28, FROM = 70, MS = 1200
const px = (v: number) => ((v - LO) / (HI - LO)) * W
const py = (v: number) => BASE - Math.exp(-((v - 100) ** 2) / 450) * (BASE - TOP)
const clamp = (v: number) => Math.min(HI, Math.max(LO, v))
const ticks = [70, 85, 100, 115, 130]

let line = ''
for (let v = LO; v <= HI; v++) line += `${line ? 'L' : 'M'}${px(v).toFixed(1)} ${py(v).toFixed(1)}`
const area = `${line}L${W} ${BASE}L0 ${BASE}Z`

export default function IqCard({ iq, margin, percentile, level, tag: mark = 'Вы', who = 'IQ' }: Props) {
  // id клипа уникален на странице: две карточки (или карточка и её копия при переходе) не делят один clipPath.
  const clipId = 'iqc' + useId().replace(/[^\w-]/g, '')
  // Ширина ярлыка под текст («Вы», «Друг»): шрифт 10px, примерно 6.5px на букву.
  const half = Math.max(16, Math.ceil(mark.length * 3.4 + 7))
  const num = useRef<HTMLSpanElement>(null)
  const clip = useRef<SVGRectElement>(null)
  const vline = useRef<SVGLineElement>(null)
  const dot = useRef<SVGCircleElement>(null)
  const tag = useRef<SVGGElement>(null)
  const skip = reducedMotion()

  useEffect(() => {
    const start = Math.min(FROM, iq)
    // Один прогресс на счётчик, заливку и маркер: они не расходятся ни на кадр.
    const draw = (t: number) => {
      const v = start + (iq - start) * t
      const x = px(clamp(v)), y = py(clamp(v))
      if (num.current) num.current.textContent = String(Math.round(v))
      clip.current?.setAttribute('width', x.toFixed(1))
      vline.current?.setAttribute('x1', x.toFixed(1))
      vline.current?.setAttribute('x2', x.toFixed(1))
      vline.current?.setAttribute('y1', (y + 6).toFixed(1))
      vline.current?.setAttribute('y2', String(BASE))
      dot.current?.setAttribute('cx', x.toFixed(1))
      dot.current?.setAttribute('cy', y.toFixed(1))
      tag.current?.setAttribute('transform', `translate(${Math.min(W - half, Math.max(half, x)).toFixed(1)} 0)`)
    }
    if (skip) { draw(1); return }
    draw(0)
    let raf = 0, t0 = 0
    const step = (now: number) => {
      t0 ||= now
      const p = Math.min(1, (now - t0) / MS)
      draw(1 - (1 - p) ** 3)
      if (p < 1) raf = requestAnimationFrame(step)
    }
    raf = requestAnimationFrame(step)
    return () => cancelAnimationFrame(raf)
  }, [iq, skip, half])

  return (
    <section className="iqcard">
      <p className="iqcard-num">
        <span className="iqcard-sr">{who} {iq}{margin != null && `, погрешность ±${margin}`}</span>
        <span aria-hidden="true">
          <span className="iqcard-value" ref={num}>{skip ? iq : Math.min(FROM, iq)}</span>
          {margin != null && <small>±{margin}</small>}
        </span>
      </p>
      <svg className="iqcard-bell" viewBox={`0 0 ${W} ${H}`} aria-hidden="true" focusable="false">
        <defs><clipPath id={clipId}><rect ref={clip} x="0" y="0" width="0" height={H} /></clipPath></defs>
        <path d={area} className="iqcard-area" clipPath={`url(#${clipId})`} />
        <path d={line} className="iqcard-line" pathLength={1} />
        <line ref={vline} className="iqcard-mark" />
        <circle ref={dot} className="iqcard-dot" r="5" />
        <g ref={tag} className="iqcard-tag">
          <rect x={-half} y="0" width={half * 2} height="15" rx="7.5" />
          <text y="11" textAnchor="middle">{mark}</text>
        </g>
        {ticks.map((v) => <text key={v} x={px(v)} y={H - 4} textAnchor="middle" className="iqcard-tick">{v}</text>)}
      </svg>
      <p className="iqcard-pct">Выше, чем у <b>{percentile}%</b> людей</p>
      <h2 className="iqcard-title">{level.title}</h2>
      {level.text && <p className="iqcard-text">{level.text}</p>}
    </section>
  )
}
