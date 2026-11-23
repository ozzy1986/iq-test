import { useEffect, useRef, useState } from 'react'
import { activeMs, screen, track } from '../analytics'
import { api, ApiError, price, seedPlan, sleep, type Offer, type Progress as Resume, type SessionState } from '../api'
import type { Nav } from '../App'
import { first, markFirstUsed } from '../first'
import { motionMs } from '../motion'
import { Progress, QuestionView, useOptionKeys } from '../QuestionView'

/** Заголовок вкладки главной — тот же, что ставит сервер (PageMeta): после «Назад» с теста он возвращается. */
export const HOME_TITLE = 'IQ-тест онлайн — 30 заданий на логику и мышление'

type Props = {
  nav: Nav
  /** Незаконченное (или прошлое) прохождение этого браузера — для «Продолжить». */
  resume: Resume | null
  /** Прохождение создано — главная «превращается» в тест; top — где сейчас блок задания. */
  onEnter: (state: SessionState, top: number) => void
  /** Блок задания ушёл с экрана (true) или вернулся (false): шапка показывает или прячет кнопку. */
  onCta: (show: boolean) => void
  /** Кнопки «Начать тест» внизу и в шапке возвращают к заданию. */
  toTest: () => void
}

/**
 * Главная: тест начинается прямо здесь. Первое задание пришло вместе со страницей (first.ts), без запроса к API;
 * прохождение создаётся в момент ответа, и страница плавно превращается в тест (режим фокуса).
 * Без вставленного задания (dev-сервер, бот, старая страница) на его месте — кнопка «Начать тест».
 */
export default function Home({ nav, resume, onEnter, onCta, toTest }: Props) {
  const [embedded] = useState(first)
  const [offer, setOffer] = useState<Offer | null>(embedded?.offer ?? null)
  const [chosen, setChosen] = useState<number>()
  const [busy, setBusy] = useState(false)
  const [leaving, setLeaving] = useState(false)
  const [error, setError] = useState('')
  const block = useRef<HTMLElement>(null)
  const shownAt = useRef(0)
  const q = embedded?.question
  const questions = offer?.questions ?? 30
  const minutes = offer?.minutes ?? 15

  useEffect(() => {
    document.title = HOME_TITLE
    screen('landing')
    api.track('landing_view')
    if (embedded) {
      seedPlan(embedded.offer)
      shownAt.current = activeMs()
      track('question_view', { qid: embedded.question.id, n: 1 })
    } else {
      api.plan().then(setOffer).catch(() => {})
    }
  }, [embedded])

  // Кнопка в шапке нужна, только когда задания не видно.
  useEffect(() => {
    const el = block.current
    if (!el || typeof IntersectionObserver === 'undefined') return
    const io = new IntersectionObserver(([e]) => onCta(!e.isIntersecting), { rootMargin: '-64px 0px 0px 0px' })
    io.observe(el)
    return () => {
      io.disconnect()
      onCta(false)
    }
  }, [onCta])

  /** Прохождение создаётся, пока главная гаснет; затем тест открывается на месте блока задания. */
  const enter = async (create: () => Promise<SessionState>) => {
    setBusy(true)
    setError('')
    setLeaving(true)
    try {
      const [state] = await Promise.all([create(), sleep(motionMs() + 60)])
      track('focus_enter')
      onEnter(state, block.current?.getBoundingClientRect().top ?? 0)
    } catch (e) {
      setLeaving(false)
      setBusy(false)
      setChosen(undefined)
      setError((e as Error).message)
    }
  }

  const answer = (option: number) => {
    if (busy || !embedded) return
    setChosen(option)
    const ms = activeMs() - shownAt.current
    enter(() => api.create({ token: embedded.token, option, ms }).then(
      (state) => {
        markFirstUsed()
        return state
      },
      (e: ApiError) => {
        if (e.status !== 422) throw e
        // Задание устарело (страница открыта больше суток назад): обычное прохождение с новым первым вопросом.
        markFirstUsed()
        return api.create()
      },
    ))
  }
  const start = () => {
    if (!busy) enter(() => api.create())
  }
  useOptionKeys(q?.options.length ?? 0, answer, !!q && !busy)

  const started = resume?.status === 'started' ? resume : null
  const goResume = () => resume && nav(`/t/${resume.id}`)
  const prices = offer && `${offer.plan.trial_days} дней за ${price(offer.plan.trial_amount)}, затем ${price(offer.plan.amount)} в месяц`

  return (
    <main className={'screen landing' + (leaving ? ' leaving' : '')}>
      <section className="hero fade-away">
        <h1 className="title-hero">Узнайте свой IQ</h1>
        {resume
          ? (
            <button className="trust trust-link" data-track="resume_test" onClick={goResume}>
              {started ? `Незаконченный тест: ${started.answered} из ${started.total} · Продолжить →` : 'Ваш прошлый тест · Открыть →'}
            </button>
          )
          : <p className="trust">{questions} заданий · ~{minutes} минут · без регистрации</p>}
      </section>

      <section className="quiz-block" id="test" ref={block} aria-label="Тест">
        <Progress index={0} total={questions} left={<span className="start-hint fade-away">{q ? 'Ответьте, чтобы начать' : ''}</span>} />
        {q
          ? <QuestionView q={q} chosen={chosen} busy={busy} onChoose={answer} level={2} />
          : (
            <div className="question start-card">
              <p className="chip chip-accent">Матрицы · числа · логика · слова</p>
              <h2 className="prompt">{questions} заданий, сложность растёт от вопроса к вопросу. Набор каждый раз новый.</h2>
              {started
                ? (
                  <div className="cta-block">
                    <button className="btn btn-primary btn-lg" data-track="resume_test" onClick={goResume}>Продолжить тест</button>
                    <button className="btn btn-ghost btn-lg" data-track="start_test" onClick={start} disabled={busy}>Начать заново</button>
                  </div>
                )
                : (
                  <button className="btn btn-primary btn-lg" data-track="start_test" onClick={start} disabled={busy}>
                    {busy ? 'Готовим тест…' : 'Начать тест'}
                  </button>
                )}
            </div>
          )}
      </section>

      {error && <p className="alert-error" role="alert">{error}</p>}
      <p className="fineprint fade-away">
        Пройти тест — бесплатно. Подробный отчёт с результатом — по подписке{prices && `: ${prices}`}. Отмена в один клик.
      </p>

      <div className="below fade-away">
        <section className="how">
          <h2 className="title-section">Как это устроено</h2>
          <ol>
            <li className="card"><h3>Отвечаете на {questions} заданий</h3><p>Один вопрос на экран, к прошлым можно вернуться. Прогресс сохраняется в этом браузере — можно закрыть вкладку и продолжить позже.</p></li>
            <li className="card"><h3>Смотрите, что будет в отчёте</h3><p>До оплаты показываем состав отчёта и все условия подписки.</p></li>
            <li className="card"><h3>Получаете результат</h3><p>IQ по стандартной шкале, процентиль, профиль по четырём навыкам и разбор каждого вопроса.</p></li>
          </ol>
        </section>

        <section>
          <h2 className="title-section">Что будет в отчёте</h2>
          <ul className="checks">
            <li><b>IQ с погрешностью</b> — шкала со средним 100 и стандартным отклонением 15</li>
            <li><b>Процентиль</b> — какая доля людей набирает меньше</li>
            <li><b>Профиль по 4 навыкам</b> — визуальные паттерны, числа, логика, слова</li>
            <li><b>Разбор всех {questions} вопросов</b> — верные ответы с объяснениями</li>
          </ul>
        </section>

        {offer && (
          <section>
            <h2 className="title-section">Сколько стоит</h2>
            <div className="card terms">
              <div className="price-row"><span>Пробный доступ на {offer.plan.trial_days} дней</span><b>{price(offer.plan.trial_amount)}</b></div>
              <div className="price-row then"><span>Затем, если не отменить</span><b>{price(offer.plan.amount)} / {offer.plan.period_days} дней</b></div>
              <ul>
                <li>Сам тест проходится бесплатно — платить нужно только за отчёт.</li>
                <li>Подписка отменяется в один клик на странице отчёта.</li>
                <li>После отмены доступ сохраняется до конца оплаченного периода.</li>
                <li>Все условия ещё раз показываем перед оплатой.</li>
              </ul>
            </div>
          </section>
        )}

        <section className="faq">
          <h2 className="title-section">Вопросы</h2>
          <details>
            <summary>Как считается результат?</summary>
            <p>Задания похожи на те, что используют в классических тестах интеллекта: матрицы, числовые ряды, логика и аналогии. Ответы оцениваются по модели IRT с учётом сложности каждого задания и переводятся в шкалу IQ.</p>
          </details>
          <details>
            <summary>Сколько времени занимает тест?</summary>
            <p>Около {minutes} минут. Жёсткого ограничения по времени нет.</p>
          </details>
          <details>
            <summary>Нужна ли регистрация?</summary>
            <p>Нет. Прохождение привязано к этому браузеру, почта нужна только для оплаты.</p>
          </details>
          <details>
            <summary>Что бесплатно, а что по подписке?</summary>
            <p>Тест проходится бесплатно. Отчёт с результатом открывается по подписке{offer && `: пробный доступ — ${price(offer.plan.trial_amount)} на ${offer.plan.trial_days} дней, дальше ${price(offer.plan.amount)} каждые ${offer.plan.period_days} дней`}, пока вы её не отмените.</p>
          </details>
          <details>
            <summary>Можно пройти ещё раз?</summary>
            <p>Да. Задания каждый раз собираются заново, поэтому повторное прохождение — это новый тест, а не те же вопросы.</p>
          </details>
        </section>

        <p className="fineprint center-text">
          Тест носит развлекательно-познавательный характер и не является клинической или профессиональной
          психометрической диагностикой.
        </p>
        <div className="cta-block cta-bottom">
          <button className="btn btn-primary btn-lg" data-track={started ? 'resume_test' : 'start_test'} onClick={started ? goResume : toTest}>
            {started ? 'Продолжить тест' : 'Начать тест'}
          </button>
        </div>
      </div>
    </main>
  )
}
