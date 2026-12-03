import { lazy, Suspense, useEffect, useRef, useState } from 'react'
import { activeMs, screen, track } from '../analytics'
import { api, ApiError, price, seedPlan, sleep, type Offer, type Progress as Resume, type SessionState } from '../api'
import type { Nav } from '../App'
import { Star } from '../brand'
import { first, markFirstUsed } from '../first'
import { motionMs } from '../motion'
import { Progress, QuestionView, useOptionKeys } from '../QuestionView'

/** Заголовок вкладки главной — тот же, что ставит сервер (PageMeta): после «Назад» с теста он возвращается. */
export const HOME_TITLE = 'IQ-тест онлайн — 30 заданий на логику и мышление'

/** Пример отчёта — звёздная карта из чанка результата: грузится, только когда до блока дочитали. */
const Showcase = lazy(() => import('./Showcase'))

/** Четыре навыка: порядок и цвета — как на звёздной карте (brand.tsx), число заданий — как в Categories::BLUEPRINT. */
const SKILLS = [
  ['s1', 'Визуальные паттерны', 'Находить правило в матрицах и рядах фигур', 12],
  ['s2', 'Числовые закономерности', 'Видеть, как устроен числовой ряд', 8],
  ['s3', 'Логические выводы', 'Делать выводы из условий задачи', 5],
  ['s4', 'Вербальная логика', 'Аналогии и связи между словами', 5],
] as const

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
        <p className="eyebrow"><Star />IQ покажем сразу — бесплатно</p>
        <h1 className="title-hero">Узнайте свой <span className="grad">IQ</span></h1>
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
        Тест и ваш IQ — бесплатно. Полный отчёт с разбором — по подписке{prices && `: ${prices}`}. Отмена в один клик.
      </p>

      <div className="below fade-away">
        <section>
          <h2 className="title-section">Что вы увидите после теста</h2>
          <p className="section-lead">
            IQ — сразу и бесплатно. В полном отчёте — карта четырёх навыков, разбор каждого задания и сертификат.
          </p>
          <Demo />
        </section>

        <section>
          <h2 className="title-section">Четыре навыка — четыре звезды</h2>
          <p className="section-lead">Каждый ответ зажигает звезду своего навыка. Из них и складывается ваша карта.</p>
          <ul className="skills">
            {SKILLS.map(([cls, title, text, count]) => (
              <li key={cls} className={`skill ${cls}`}>
                <Star className="skill-star" />
                <b>{title}</b>
                <span>{text}</span>
                <em>{count} заданий</em>
              </li>
            ))}
          </ul>
        </section>

        <section className="how">
          <h2 className="title-section">Как это устроено</h2>
          <ol>
            <li className="card"><h3>Отвечаете на {questions} заданий</h3><p>Один вопрос на экран, к прошлым можно вернуться. Прогресс сохраняется в этом браузере — можно закрыть вкладку и продолжить позже.</p></li>
            <li className="card"><h3>Сразу видите свой IQ</h3><p>Бесплатно и без регистрации: число по стандартной шкале, ваше место среди других людей и самый сильный навык.</p></li>
            <li className="card"><h3>Если захотите — открываете полный отчёт</h3><p>Профиль по четырём навыкам, разбор каждого задания с объяснением, сертификат с вашим именем и ссылка, которой можно поделиться.</p></li>
          </ol>
        </section>

        {offer && (
          <section>
            <h2 className="title-section">Сколько стоит</h2>
            <div className="card terms">
              <div className="price-row free"><span>Тест и ваш IQ</span><b>Бесплатно</b></div>
              <div className="price-row"><span>Полный отчёт: пробный доступ на {offer.plan.trial_days} дней</span><b>{price(offer.plan.trial_amount)}</b></div>
              <div className="price-row then"><span>Затем, если не отменить</span><b>{price(offer.plan.amount)} / {offer.plan.period_days} дней</b></div>
              <ul>
                <li>Платить нужно только за полный отчёт — и только если он вам нужен.</li>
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
            <p>Тест и итоговый IQ — бесплатно. Полный отчёт (профиль по навыкам, разбор заданий, сертификат) открывается по подписке{offer && `: пробный доступ — ${price(offer.plan.trial_amount)} на ${offer.plan.trial_days} дней, дальше ${price(offer.plan.amount)} каждые ${offer.plan.period_days} дней`}, пока вы её не отмените.</p>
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

/** Пример отчёта подгружается, когда до него осталось меньше экрана: в стартовый JS звёздная карта не входит. */
function Demo() {
  const box = useRef<HTMLDivElement>(null)
  const [near, setNear] = useState(false)
  useEffect(() => {
    const el = box.current
    if (!el || typeof IntersectionObserver === 'undefined') return setNear(true)
    const io = new IntersectionObserver((e) => e.some((x) => x.isIntersecting) && setNear(true), { rootMargin: '600px 0px' })
    io.observe(el)
    return () => io.disconnect()
  }, [])
  const wait = <div className="demo-wait" />
  return (
    <div className="demo" ref={box}>
      <span className="demo-tag">Пример отчёта</span>
      {near ? <Suspense fallback={wait}><Showcase /></Suspense> : wait}
    </div>
  )
}
