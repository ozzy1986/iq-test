import { useEffect, useState } from 'react'
import { screen } from '../analytics'
import { api, clock, date, price, type Result, type SessionState } from '../api'
import type { Nav } from '../App'
import { Matrix, OptionBody, sizesVary } from '../Figure'
import IqCard from '../result/IqCard'
import Locked from '../result/Locked'
import { Certificate, Dynamics, Figures, ShareButton } from '../result/Extras'
import StarMap from '../result/StarMap'
import '../result/Result.css'
import { Status, useTitle } from '../ui'

type Props = {
  state: SessionState
  onState: (s: SessionState) => void
  nav: Nav
  retake: () => void
  retaking: boolean
}

/**
 * Экран завершённого теста. IQ бесплатен всем (SessionState.preview); без подписки рядом — предложение открыть
 * отчёт, с подпиской — полный отчёт из /result. Без доступа /result не запрашивается: ответ был бы 402.
 */
export default function ResultScreen(props: Props) {
  return props.state.access ? <Full {...props} /> : <Locked state={props.state} onState={props.onState} nav={props.nav} />
}

function Full({ state, onState, retake, retaking }: Props) {
  const [result, setResult] = useState<Result | null>(null)
  const [error, setError] = useState('')

  useEffect(() => {
    api.result(state.id).then(setResult).catch((e: Error) => setError(e.message))
  }, [state.id])

  useEffect(() => screen('result'), [])
  useTitle(result ? `Ваш IQ — ${result.iq}` : 'Ваш результат')
  if (error)
    return <Status title="Не удалось открыть отчёт" text={error}
      action={{ label: 'Повторить', onClick: () => location.reload() }} />
  if (!result) return <Status />

  return (
    <main className="screen result">
      <header className="result-head">
        <h1>Ваш результат</h1>
        <p><span className="done-mark" aria-hidden="true">✓</span>{result.correct} из {result.total} верных ответов за {clock(result.duration_sec)}</p>
      </header>

      <div className="result-top">
        <IqCard iq={result.iq} margin={result.margin} percentile={result.percentile} level={result.level} />
        <details className="method">
          <summary><span><b>Как посчитан результат</b></span></summary>
          <p>
            Шкала стандартная для IQ-тестов: среднее значение 100, стандартное отклонение 15. Около 68% людей
            получают от 85 до 115.
          </p>
          <p>
            Оценка учитывает не только число верных ответов, но и то, какие именно задания решены: у каждого
            своя сложность и своя вероятность случайного угадывания (модель IRT, которую используют в
            современных тестах). Погрешность ±{result.margin} показывает разброс оценки для теста такой длины.
          </p>
          <p>
            Сложность заданий задана экспертно и уточняется по ответам участников по мере накопления
            данных. Теста на представительной выборке не проводилось, поэтому результат ориентировочный.
            Точный IQ определяет только очный тест у психолога.
          </p>
        </details>
      </div>

      <section>
        <h2>Профиль по навыкам</h2>
        <StarMap iq={result.iq} percentile={result.percentile}
          skills={result.breakdown.map((b) => ({ key: b.key, title: b.title, value: b.total ? b.correct / b.total : 0,
            dots: result.review.filter((r) => r.category === b.title).map((r) => r.is_correct) }))} />
      </section>

      <section>
        <h2>Сильные стороны и зоны роста</h2>
        <ul className="insights">
          {result.insights.map((text) => <li key={text}>{text}</li>)}
        </ul>
      </section>

      {result.figures.length > 0 && <Figures items={result.figures} iq={result.iq} />}

      <section>
        <h2>Динамика</h2>
        <div className="card">
          {result.history.length > 1 && <Dynamics items={result.history} />}
          <p className="muted">
            {result.history.length > 1
              ? 'Каждая попытка — новый набор заданий, поэтому рост результата отражает навык, а не память.'
              : 'Пройдите тест ещё раз через несколько дней: задания будут новыми, а результат появится на графике.'}
          </p>
          <button className="btn btn-primary" data-track="retake" onClick={retake} disabled={retaking}>
            {retaking ? 'Готовим тест…' : 'Пройти ещё раз'}
          </button>
        </div>
      </section>

      <section>
        <h2>Поделиться результатом</h2>
        <div className="card share-card">
          <p className="muted">Ссылка откроет карточку с вашим IQ — с красивым превью в мессенджерах. Ответы и почта не видны.</p>
          <ShareButton id={state.id} />
        </div>
        <Certificate id={state.id} />
      </section>

      <section>
        <h2>Разбор вопросов</h2>
        <div className="review">
          {result.review.map((r) => (
            <details key={r.n}>
              <summary>
                <i className={r.is_correct ? 'mark-ok' : 'mark-bad'} aria-label={r.is_correct ? 'Верно' : 'Неверно'}>{r.is_correct ? '✓' : '✕'}</i>
                <span><b>Вопрос {r.n}</b><em>{r.category} · сложность {r.difficulty} из 5</em></span>
              </summary>
              <p>{r.prompt}</p>
              {r.series && <p className="series series-sm">{r.series}</p>}
              {r.figure && <Matrix figure={r.figure} small vary={sizesVary([...r.figure.cells, r.your?.fig, r.right.fig])} />}
              <div className="answers">
                {!r.is_correct && r.your && <div className="answer bad"><span>Ваш ответ</span><OptionBody option={r.your} vary={sizesVary([...(r.figure?.cells ?? []), r.your.fig, r.right.fig])} /></div>}
                <div className="answer ok"><span>Верный ответ</span><OptionBody option={r.right} vary={sizesVary([...(r.figure?.cells ?? []), r.your?.fig, r.right.fig])} /></div>
              </div>
              <p className="muted">{r.explain}</p>
            </details>
          ))}
        </div>
      </section>

      <SubscriptionCard state={state} onState={onState} />

      <p className="fineprint">
        Результат — ориентировочная оценка по короткому тесту. Он не заменяет профессиональную
        психометрическую диагностику.
      </p>
    </main>
  )
}

function SubscriptionCard({ state, onState }: Pick<Props, 'state' | 'onState'>) {
  const sub = state.subscription!
  const [confirming, setConfirming] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const cancel = async () => {
    setBusy(true)
    setError('')
    try {
      onState(await api.cancel(state.id))
      setConfirming(false)
    } catch (e) {
      setError((e as Error).message)
    }
    setBusy(false)
  }

  return (
    <section>
      <h2>Подписка</h2>
      <div className="card">
        {sub.status === 'active' ? (
          <>
            <div className="price-row"><span>Статус</span><b className="ok-text">{sub.trial ? 'Пробный период' : 'Активна'}</b></div>
            <div className="price-row"><span>Следующее списание</span><span>{date(sub.current_period_end)}, {price(state.plan.amount)}</span></div>
            {confirming ? (
              <div className="confirm">
                <p>Отменить подписку? {sub.trial && `${price(state.plan.amount)} не спишутся. `}Отчёты и новые прохождения останутся доступны до {date(sub.current_period_end)}.</p>
                <div className="confirm-actions">
                  <button className="btn btn-danger" data-track="cancel_subscription" onClick={cancel} disabled={busy}>{busy ? 'Отменяем…' : 'Да, отменить'}</button>
                  <button className="btn btn-ghost" onClick={() => setConfirming(false)} disabled={busy}>Оставить</button>
                </div>
              </div>
            ) : (
              <button className="link-btn" data-track="cancel_open" onClick={() => setConfirming(true)}>Отменить подписку</button>
            )}
            {error && <p className="alert-error" role="alert">{error}</p>}
          </>
        ) : (
          <>
            <div className="price-row"><span>Статус</span><b>Отменена</b></div>
            <p className="muted">Списаний больше не будет. Отчёты и новые прохождения доступны до {date(sub.current_period_end)}.</p>
          </>
        )}
        <p className="fineprint">Оплата — демо, деньги не списывались.</p>
      </div>
    </section>
  )
}
