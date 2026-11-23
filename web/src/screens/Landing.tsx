import { useEffect, useState } from 'react'
import { screen } from '../analytics'
import { api, price, saved, type Offer } from '../api'
import type { Nav } from '../App'
import { FigCell } from '../Figure'
import { useTitle } from '../ui'

type Props = { nav: Nav; start: () => void; starting: boolean; error: string }

export default function Landing({ nav, start, starting, error }: Props) {
  const [offer, setOffer] = useState<Offer | null>(null)
  const questions = offer?.questions ?? 30
  const minutes = offer?.minutes ?? 15
  const resumeId = saved.get()
  useTitle('Узнайте свой IQ')

  useEffect(() => {
    screen('landing')
    api.track('landing_view')
    api.plan().then(setOffer).catch(() => {})
  }, [])

  const cta = (
    <button className="btn btn-primary btn-lg" data-track="start_test" onClick={start} disabled={starting}>
      {starting ? 'Готовим тест…' : 'Начать тест'}
    </button>
  )

  return (
    <main className="screen landing">
      <section className="hero">
        <p className="chip chip-accent">Бесплатно · без регистрации</p>
        <h1 className="title-hero">Узнайте свой IQ за {minutes} минут</h1>
        <p className="lead">{questions} заданий на визуальные матрицы, числовые ряды, логику и аналогии. Сложность растёт от вопроса к вопросу, а набор заданий каждый раз новый.</p>

        <div className="hero-art" aria-hidden="true">
          <FigCell fig={{ shape: 'circle', count: 1, fill: 'solid', rot: 0 }} />
          <FigCell fig={{ shape: 'square', count: 1, fill: 'light', rot: 0 }} />
          <FigCell fig={{ shape: 'triangle', count: 1, fill: 'none', rot: 0 }} />
          <FigCell fig={null} />
        </div>

        <div className="cta-block">
          {cta}
          {resumeId && (
            <button className="btn btn-ghost btn-lg" onClick={() => nav(`/t/${resumeId}`)}>Продолжить прошлый тест</button>
          )}
          {error && <p className="alert-error" role="alert">{error}</p>}
          <p className="fineprint">
            Тест бесплатный. Подробный отчёт с результатом — по подписке
            {offer && `: ${offer.plan.trial_days} дней за ${price(offer.plan.trial_amount)}, затем ${price(offer.plan.amount)} в месяц`}.
            Отмена в один клик.
          </p>
        </div>
      </section>

      <ul className="facts">
        <li><b>{questions}</b><span>вопросов</span></li>
        <li><b>~{minutes}</b><span>минут</span></li>
        <li><b>4</b><span>навыка</span></li>
      </ul>

      <section className="how">
        <h2 className="title-section">Как это работает</h2>
        <ol>
          <li className="card"><h3>Проходите тест</h3><p>Один вопрос на экран, к прошлым можно вернуться. Прогресс сохраняется.</p></li>
          <li className="card"><h3>Видите, что будет в отчёте</h3><p>До оплаты показываем состав отчёта и все условия подписки.</p></li>
          <li className="card"><h3>Получаете результат</h3><p>IQ по стандартной шкале с погрешностью, процентиль, профиль по четырём навыкам и разбор каждого вопроса.</p></li>
        </ol>
        <div className="cta-block">{cta}</div>
      </section>

      <p className="fineprint center-text">
        Тест носит развлекательно-познавательный характер и не является клинической или профессиональной
        психометрической диагностикой.
      </p>
    </main>
  )
}
