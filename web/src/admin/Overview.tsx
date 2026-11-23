import { useState } from 'react'
import { admin } from './api'
import { DayBars, Funnel } from './charts'
import { num, pct, rub, sourceName } from './format'
import { Fresh, Kpi, Loadable, useLoad, type Ctx } from './ui'

/** Обзор: итоги периода, воронка с долями между шагами, выручка, ряд по дням. Фильтры — источник и вариант эксперимента. */
export default function Overview({ period, onUnauthorized }: Ctx) {
  const [source, setSource] = useState('')
  const [experiment, setExperiment] = useState('')
  const state = useLoad(
    () => admin.summary(period, source || null, experiment || null),
    `${period.from}|${period.to}|${source}|${experiment}`,
    onUnauthorized,
  )

  return (
    <Loadable state={state}>
      {(s) => (
        <div className="adm-stack">
          <ul className="adm-kpis">
            <Kpi label="Выручка" value={rub(s.totals.revenue_kopecks)} />
            <Kpi label="Оплатили" value={num(s.totals.paid)} hint={`${pct(s.steps.find((x) => x.key === 'paid')?.pct_of_visitors ?? null)} от посетителей`} />
            <Kpi label="Посетители" value={num(s.totals.visitors)} hint={`визитов: ${num(s.totals.visits)}`} />
            <Kpi label="Выручка на посетителя" value={rub(s.totals.revenue_per_visitor_kopecks)} />
          </ul>

          <div className="adm-filters">
            <label>
              Источник
              <select value={source} onChange={(e) => setSource(e.target.value)}>
                <option value="">Все</option>
                {s.sources.map((x) => <option key={x} value={x}>{sourceName(x)}</option>)}
                {source && !s.sources.includes(source) && <option value={source}>{sourceName(source)}</option>}
              </select>
            </label>
            <label>
              Эксперимент
              <select value={experiment} onChange={(e) => setExperiment(e.target.value)}>
                <option value="">Все посетители</option>
                {s.experiments.map((x) => <option key={x} value={x}>{x.replace(':', ' → ')}</option>)}
                {experiment && !s.experiments.includes(experiment) && <option value={experiment}>{experiment}</option>}
              </select>
            </label>
          </div>

          <section className="card">
            <h2>Воронка</h2>
            <Funnel steps={s.steps} />
            <p className="fineprint">
              Посетители считаются по дням: кто заходил три дня подряд, в сумме за период — три. Доля больше 100% бывает,
              когда тест начинают без просмотра главной (прямая ссылка, возврат к тесту).
            </p>
          </section>

          <section className="card">
            <h2>По дням</h2>
            <DayBars days={s.days} pick={(d) => d.visitors} label="Посетители" />
            <DayBars days={s.days} pick={(d) => d.quiz_start} label="Начали тест" />
            <DayBars days={s.days} pick={(d) => d.revenue_kopecks} label="Выручка" format={rub} />
          </section>
          <Fresh at={s.updated_at} />
        </div>
      )}
    </Loadable>
  )
}
