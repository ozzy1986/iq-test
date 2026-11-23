import { useState } from 'react'
import { admin, type QuestionRow } from './api'
import { QuestionChart } from './charts'
import { num, pct, seconds } from './format'
import { Fresh, Loadable, useLoad, type Ctx } from './ui'

/** Вопросы: где люди бросают тест (главный график) и сколько думают. Нажатие на столбик — подробности позиции. */
export default function Questions({ period, onUnauthorized }: Ctx) {
  const state = useLoad(() => admin.questions(period), `${period.from}|${period.to}`, onUnauthorized)
  const [metric, setMetric] = useState<'dropoff' | 'time'>('dropoff')
  const [selected, setSelected] = useState(0)

  return (
    <Loadable state={state}>
      {(d) => {
        const rows = d.positions
        const active = rows.find((r) => r.position === selected) ?? worst(rows)
        const empty = rows.every((r) => r.answered + r.dropoffs + r.views === 0)
        return (
          <div className="adm-stack">
            <section className="card">
              <div className="adm-source-head">
                <h2>{metric === 'dropoff' ? 'Где бросают тест' : 'Сколько думают'}</h2>
                <div className="adm-seg" role="group" aria-label="Показатель">
                  <button className={`adm-chip${metric === 'dropoff' ? ' on' : ''}`} aria-pressed={metric === 'dropoff'} onClick={() => setMetric('dropoff')}>Отвал</button>
                  <button className={`adm-chip${metric === 'time' ? ' on' : ''}`} aria-pressed={metric === 'time'} onClick={() => setMetric('time')}>Время</button>
                </div>
              </div>
              {empty ? <p className="muted">За этот период данных нет.</p> : (
                <>
                  <QuestionChart rows={rows} metric={metric} selected={active.position} onSelect={setSelected} />
                  <Detail row={active} />
                </>
              )}
              <p className="fineprint">
                Отвал на вопросе — доля дошедших до него (ответили или остановились), кто остановился и не вернулся за 2 часа.
                Красным — три самых проблемных вопроса. Время — медиана активного времени на вопросе.
              </p>
            </section>

            {!empty && (
              <section className="card">
                <h3>По вопросам</h3>
                <div className="adm-scroll">
                  <table className="adm-table">
                    <thead>
                      <tr><th>№</th><th>Тип</th><th>Дошли</th><th>Отвал</th><th>Медиана</th></tr>
                    </thead>
                    <tbody>
                      {rows.map((r) => (
                        <tr key={r.position} className={r.position === active.position ? 'sel' : undefined} onClick={() => setSelected(r.position)}>
                          <td>{r.position}</td>
                          <td>{r.category_title ?? '—'}</td>
                          <td>{num(r.reached)}</td>
                          <td>{pct(r.dropoff_pct)}</td>
                          <td>{seconds(r.median_ms)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </section>
            )}
            <Fresh at={d.updated_at} />
          </div>
        )
      }}
    </Loadable>
  )
}

/** Позиция по умолчанию — с самым большим отвалом. */
function worst(rows: QuestionRow[]): QuestionRow {
  return rows.reduce((a, b) => ((b.dropoff_pct ?? -1) > (a.dropoff_pct ?? -1) ? b : a), rows[0])
}

function Detail({ row }: { row: QuestionRow }) {
  return (
    <div className="adm-detail" aria-live="polite">
      <b>Вопрос {row.position}</b>
      <span className="muted">{row.category_title ?? 'тип не определён'}</span>
      <dl className="adm-grid4">
        <div><dt>Отвал</dt><dd>{pct(row.dropoff_pct)}<small>{num(row.dropoffs)} из {num(row.reached)}</small></dd></div>
        <div><dt>Ответили</dt><dd>{num(row.answered)}</dd></div>
        <div><dt>Медиана</dt><dd>{seconds(row.median_ms)}<small>{row.timed ? `замеров: ${num(row.timed)}` : 'нет замеров'}</small></dd></div>
        <div><dt>75% быстрее</dt><dd>{seconds(row.p75_ms)}</dd></div>
      </dl>
    </div>
  )
}
