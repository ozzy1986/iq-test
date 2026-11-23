import { admin, type Metric } from './api'
import { DEVICE_LABEL, FURTHEST_LABEL, num, pct, place, rub, sourceName, when } from './format'
import { Fresh, Loadable, useLoad, type Ctx } from './ui'

/** Источники: что приносит каждый канал — посетители, доходимость до теста и оплаты, выручка на посетителя. */
export function Sources({ period, onUnauthorized }: Ctx) {
  const state = useLoad(() => admin.sources(period), `${period.from}|${period.to}`, onUnauthorized)
  return (
    <Loadable state={state}>
      {(d) => (
        <div className="adm-stack">
          {d.sources.length === 0 && <p className="muted">За этот период данных нет.</p>}
          <ul className="adm-rows">
            {d.sources.map((s) => (
              <li key={s.source} className="card adm-source">
                <div className="adm-source-head">
                  <h3>{sourceName(s.source)}</h3>
                  <b>{rub(s.revenue_kopecks)}</b>
                </div>
                <dl className="adm-grid4">
                  <div><dt>Посетители</dt><dd>{num(s.visitors)}</dd></div>
                  <div><dt>Начали тест</dt><dd>{num(s.quiz_start)}<small>{pct(s.quiz_start_pct)}</small></dd></div>
                  <div><dt>Закончили</dt><dd>{num(s.quiz_finish)}<small>{pct(s.quiz_finish_pct)}</small></dd></div>
                  <div><dt>Оплатили</dt><dd>{num(s.paid)}<small>{pct(s.paid_pct)}</small></dd></div>
                </dl>
                <p className="fineprint">Выручка на посетителя: <b>{rub(s.revenue_per_visitor_kopecks)}</b></p>
              </li>
            ))}
          </ul>
          <Fresh at={d.updated_at} />
        </div>
      )}
    </Loadable>
  )
}

const VERDICT_CLASS = { low_data: 'chip', better: 'chip chip-ok', worse: 'chip adm-chip-bad', no_difference: 'chip' } as const

function MetricCell({ title, m }: { title: string; m: Metric }) {
  return (
    <div className="adm-metric">
      <dt>{title}</dt>
      <dd>{pct(m.rate_pct)}<small>{num(m.count)}{m.p_value !== null ? ` · p=${m.p_value.toLocaleString('ru-RU')}` : ''}</small></dd>
    </div>
  )
}

/** A/B: варианты рядом с контролем, p-value двустороннего z-теста и вывод простыми словами. */
export function Experiments({ period, onUnauthorized }: Ctx) {
  const state = useLoad(() => admin.experiments(period), `${period.from}|${period.to}`, onUnauthorized)
  return (
    <Loadable state={state}>
      {(d) => (
        <div className="adm-stack">
          {d.experiments.length === 0 && <p className="muted">За этот период у экспериментов нет данных.</p>}
          {d.experiments.map((e) => (
            <section key={e.key} className="card">
              <div className="adm-source-head">
                <h3>{e.key}</h3>
                <span className={e.active ? 'chip chip-ok' : 'chip'}>{e.active ? 'идёт' : 'остановлен'}</span>
              </div>
              <ul className="adm-rows">
                {e.variants.map((v) => (
                  <li key={v.variant} className="adm-variant">
                    <div className="adm-source-head">
                      <b>Вариант {v.variant}{v.control ? ' (контроль)' : ''}</b>
                      <span className="muted">{num(v.visitors)} посетителей</span>
                    </div>
                    <dl className="adm-grid3">
                      <MetricCell title="Начали тест" m={v.metrics.quiz_start} />
                      <MetricCell title="Закончили" m={v.metrics.quiz_finish} />
                      <MetricCell title="Оплатили" m={v.metrics.paid} />
                    </dl>
                    {!v.control && (['quiz_start', 'quiz_finish', 'paid'] as const).map((k) => {
                      const verdict = v.metrics[k].verdict
                      return verdict && (
                        <p key={k} className="adm-verdict">
                          <span className={VERDICT_CLASS[verdict.code]}>{{ quiz_start: 'Начало', quiz_finish: 'Финиш', paid: 'Оплата' }[k]}</span> {verdict.text}
                        </p>
                      )
                    })}
                  </li>
                ))}
              </ul>
            </section>
          ))}
          <p className="fineprint">
            Вывод делается, когда в каждом варианте не меньше {d.min_visitors} посетителей. p — вероятность увидеть такую
            разницу случайно; меньше 0,05 — различие, скорее всего, настоящее. Посетители суммируются по дням.
          </p>
          <Fresh at={d.updated_at} />
        </div>
      )}
    </Loadable>
  )
}

const STEP_CLASS: Record<string, string> = { paid: 'chip chip-ok', checkout: 'chip chip-accent', paywall: 'chip chip-accent' }

/** Последние 50 визитов: откуда, где, с чего, как далеко дошёл. Нажатие открывает ленту посетителя. */
export function Recent({ nav, onUnauthorized }: Ctx) {
  const state = useLoad(() => admin.recent(), 'recent', onUnauthorized)
  return (
    <Loadable state={state}>
      {(d) => (
        <div className="adm-stack">
          {d.visits.length === 0 && <p className="muted">Визитов пока нет.</p>}
          <ul className="adm-rows">
            {d.visits.map((v) => (
              <li key={v.id}>
                <a className="card adm-visit" href={`/admin/visitor/${v.visitor_id}`} onClick={(e) => { e.preventDefault(); nav(`/admin/visitor/${v.visitor_id}`) }}>
                  <div className="adm-source-head">
                    <b>{sourceName(v.source)}</b>
                    <span className="muted">{when(v.started_at)}</span>
                  </div>
                  <p className="muted">{place(v.country, v.city)} · {DEVICE_LABEL[v.device] ?? v.device}, {v.os}, {v.browser}</p>
                  <span className={STEP_CLASS[v.step] ?? 'chip'}>{FURTHEST_LABEL[v.step]}</span>
                </a>
              </li>
            ))}
          </ul>
        </div>
      )}
    </Loadable>
  )
}
