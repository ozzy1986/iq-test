import type { Counts, QuestionRow, Summary } from './api'
import { dayLabel, num, pct, STEP_LABEL } from './format'

/** Воронка: полоса на шаг, ширина — доля от самого большого шага; рядом — доля от предыдущего (честно, даже если >100%). */
export function Funnel({ steps }: { steps: Summary['steps'] }) {
  const max = Math.max(1, ...steps.map((s) => s.count))
  return (
    <ol className="adm-funnel">
      {steps.map((s) => (
        <li key={s.key}>
          <div className="adm-funnel-head">
            <span>{STEP_LABEL[s.key] ?? s.key}</span>
            <b>{num(s.count)}</b>
          </div>
          <div className="adm-track" aria-hidden="true"><div className={`adm-fill${s.key === 'paid' ? ' money' : ''}`} style={{ width: `${(s.count / max) * 100}%` }} /></div>
          <div className="adm-funnel-foot">
            {s.pct_of_previous !== null ? <span>{pct(s.pct_of_previous)} от предыдущего шага</span> : <span>&nbsp;</span>}
            {s.pct_of_visitors !== null && <span>{pct(s.pct_of_visitors)} от посетителей</span>}
          </div>
        </li>
      ))}
    </ol>
  )
}

/** Столбики по дням. Без библиотек: SVG, цвета — классами (CSP запрещает inline-стили в разметке, атрибуты SVG — можно). */
export function DayBars({ days, pick, label, format = num }: {
  days: ({ day: string } & Counts)[]
  pick: (d: Counts) => number
  label: string
  format?: (n: number) => string
}) {
  const W = 320
  const H = 90
  const values = days.map(pick)
  const max = Math.max(1, ...values)
  const gap = days.length > 31 ? 1 : 3
  const bw = Math.max(1, (W - gap * (days.length - 1)) / days.length)
  const total = values.reduce((a, b) => a + b, 0)
  return (
    <figure className="adm-chart">
      <figcaption>{label}: <b>{format(total)}</b></figcaption>
      <svg viewBox={`0 0 ${W} ${H + 16}`} role="img" aria-label={`${label} по дням`}>
        <line className="adm-axis" x1="0" x2={W} y1={H} y2={H} />
        {days.map((d, i) => {
          const h = (values[i] / max) * (H - 4)
          return (
            <rect key={d.day} className="adm-bar" x={i * (bw + gap)} y={H - h} width={bw} height={Math.max(h, values[i] > 0 ? 2 : 0)} rx={Math.min(3, bw / 2)}>
              <title>{`${dayLabel(d.day)}: ${format(values[i])}`}</title>
            </rect>
          )
        })}
        <text className="adm-tick" x="0" y={H + 13}>{days.length ? dayLabel(days[0].day) : ''}</text>
        <text className="adm-tick" x={W} y={H + 13} textAnchor="end">{days.length ? dayLabel(days[days.length - 1].day) : ''}</text>
      </svg>
    </figure>
  )
}

/** Отвал по позициям вопроса: 30 столбиков, самые «горячие» три подсвечены, нажатие выбирает позицию. */
export function QuestionChart({ rows, metric, selected, onSelect }: {
  rows: QuestionRow[]
  metric: 'dropoff' | 'time'
  selected: number
  onSelect: (position: number) => void
}) {
  const W = 330
  const H = 130
  const value = (r: QuestionRow) => (metric === 'dropoff' ? r.dropoff_pct : r.median_ms === null ? null : r.median_ms / 1000)
  const values = rows.map(value)
  const max = Math.max(metric === 'dropoff' ? 10 : 5, ...values.map((v) => v ?? 0))
  const hot = new Set(
    rows
      .map((r, i) => ({ n: r.position, v: values[i] ?? 0 }))
      .filter((x) => x.v > 0)
      .sort((a, b) => b.v - a.v)
      .slice(0, 3)
      .map((x) => x.n),
  )
  const slot = W / rows.length
  const unit = metric === 'dropoff' ? '%' : ' с'
  return (
    <svg className="adm-qchart" viewBox={`0 0 ${W} ${H + 18}`} role="img" aria-label={metric === 'dropoff' ? 'Отвал по вопросам' : 'Время на вопрос'}>
      {[0.5, 1].map((f) => (
        <g key={f}>
          <line className="adm-grid" x1="0" x2={W} y1={H - f * (H - 12)} y2={H - f * (H - 12)} />
          <text className="adm-tick" x="2" y={H - f * (H - 12) - 3}>{Math.round(max * f)}{unit}</text>
        </g>
      ))}
      <line className="adm-axis" x1="0" x2={W} y1={H} y2={H} />
      {rows.map((r, i) => {
        const v = values[i] ?? 0
        const h = (v / max) * (H - 12)
        const cls = `adm-bar${hot.has(r.position) ? ' hot' : ''}${selected === r.position ? ' sel' : ''}`
        return (
          <g key={r.position} className="adm-qcol" onClick={() => onSelect(r.position)}>
            <rect className="adm-hit" x={i * slot} y="0" width={slot} height={H + 18} />
            <rect className={cls} x={i * slot + 1.5} y={H - h} width={slot - 3} height={Math.max(h, v > 0 ? 2 : 0)} rx="2" />
            {(r.position === 1 || r.position % 5 === 0 || selected === r.position) && (
              <text className={`adm-tick${selected === r.position ? ' sel' : ''}`} x={i * slot + slot / 2} y={H + 13} textAnchor="middle">{r.position}</text>
            )}
          </g>
        )
      })}
    </svg>
  )
}
