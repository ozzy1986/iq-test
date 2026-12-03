import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { activeMs, screen, track } from '../analytics'
import { api, progress, sleep, type SessionState } from '../api'
import { Mark } from '../brand'
import { motionMs, reducedMotion } from '../motion'
import { Progress, QuestionView, useOptionKeys } from '../QuestionView'
import { Status, useTitle } from '../ui'
import { prefetchScreens } from './lazy'

const STEPS = ['Проверяем ответы', 'Считаем баллы по четырём навыкам', 'Собираем отчёт']

type Props = {
  state: SessionState
  onFinished: (s: SessionState) => void
  /** Тест открылся «превращением» главной: где был блок задания (px от верха окна) — оттуда он и доезжает. */
  enterTop?: number
}

export default function Quiz({ state, onFinished, enterTop }: Props) {
  const { questions } = state
  const [answers, setAnswers] = useState(state.answers)
  const [index, setIndex] = useState(() => {
    const first = questions.findIndex((q) => !(q.id in state.answers))
    return first === -1 ? questions.length - 1 : first
  })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [analyzing, setAnalyzing] = useState(false)
  const heading = useRef<HTMLHeadingElement>(null)
  const block = useRef<HTMLDivElement>(null)
  const mounted = useRef(false)
  const spent = useRef<Record<string, number>>({}) // накопленное активное время по вопросам
  const mark = useRef(0)

  const q = questions[index]
  const last = index === questions.length - 1
  const chosen = answers[q.id]
  useTitle(`Вопрос ${index + 1} из ${questions.length}`)

  // При смене вопроса переводим фокус на формулировку: скринридер читает новый вопрос,
  // а клавиатурный фокус не остаётся на исчезнувшей кнопке.
  useEffect(() => {
    if (mounted.current || enterTop !== undefined) heading.current?.focus({ preventScroll: true })
    mounted.current = true
    scrollTo(0, 0)
  }, [index]) // enterTop важен только при первом показе

  // Режим фокуса (FLIP): блок задания стоял на главной ниже заголовка; после перехода он рисуется сверху и
  // плавно доезжает с прежнего места — только transform, без скачка вёрстки.
  useLayoutEffect(() => {
    const el = block.current
    if (enterTop === undefined || !el || reducedMotion() || typeof el.animate !== 'function') return
    scrollTo(0, 0)
    const dy = enterTop - el.getBoundingClientRect().top
    if (Math.abs(dy) > 1)
      el.animate([{ transform: `translateY(${dy}px)` }, { transform: 'none' }], { duration: motionMs() * 1.4, easing: 'cubic-bezier(0.2, 0.7, 0.2, 1)' })
  }, []) // один раз, при входе

  useEffect(() => screen('quiz'), [])
  useEffect(() => {
    const t = setTimeout(prefetchScreens, 1500) // не мешаем отрисовке второго вопроса
    return () => clearTimeout(t)
  }, [])
  useEffect(() => {
    const id = q.id
    mark.current = activeMs()
    track('question_view', { qid: id, n: index + 1 })
    return () => { spent.current[id] = (spent.current[id] ?? 0) + activeMs() - mark.current }
  }, [index, q.id])

  /** Время на вопросе с прошлой отправки ответа; счётчик обнуляется. */
  const takeMs = (id: string) => {
    const total = (spent.current[id] ?? 0) + activeMs() - mark.current
    spent.current[id] = 0
    mark.current = activeMs()
    return total
  }

  const finish = async () => {
    setAnalyzing(true)
    setBusy(true)
    setError('')
    try {
      const [next] = await Promise.all([api.finish(state.id), sleep(2600)])
      onFinished(next)
    } catch (e) {
      setAnalyzing(false)
      setBusy(false)
      setError((e as Error).message)
    }
  }

  const choose = async (option: number) => {
    if (busy) return
    setBusy(true)
    setError('')
    const next = { ...answers, [q.id]: option }
    setAnswers(next)
    try {
      await api.answer(state.id, q.id, option, takeMs(q.id))
      progress.set({ id: state.id, status: 'started', answered: Object.keys(next).length, total: questions.length })
      await sleep(220) // дать увидеть выбранный вариант
      if (!last) setIndex(index + 1)
      else if (questions.every((x) => x.id in next)) return finish()
    } catch (e) {
      setAnswers(answers)
      setError((e as Error).message)
    }
    setBusy(false)
  }

  useOptionKeys(q.options.length, choose)

  if (analyzing) return <Analyzing />

  return (
    <main className={'screen quiz' + (enterTop !== undefined ? ' entered' : '')}>
      <div className="quiz-block" ref={block}>
        <Progress index={index} total={questions.length} lit={questions.map((x) => (x.id in answers ? x.category : null))}
          left={<button className="link-btn" data-track="back" onClick={() => setIndex(index - 1)} disabled={index === 0 || busy}>← Назад</button>} />
        <QuestionView key={q.id} q={q} chosen={chosen} busy={busy} onChoose={choose} level={1} headingRef={heading} />
      </div>

      {error && <p className="alert-error" role="alert">{error}</p>}
      {chosen !== undefined && !busy && (
        last
          ? <button className="btn btn-primary btn-lg" data-track="finish" onClick={finish}>Завершить тест</button>
          : <button className="btn btn-ghost btn-lg" data-track="next" onClick={() => setIndex(index + 1)}>Далее →</button>
      )}
    </main>
  )
}

function Analyzing() {
  const [step, setStep] = useState(0)
  useTitle('Тест завершён')
  useEffect(() => screen('analyzing'), [])
  useEffect(() => {
    const t = setInterval(() => setStep((s) => Math.min(s + 1, STEPS.length - 1)), 850)
    return () => clearInterval(t)
  }, [])
  return (
    <Status>
      <Mark className="mark-lg" live />
      <h1 className="title-page">Тест завершён</h1>
      <ul className="steps">
        {STEPS.map((text, i) => (
          <li key={text} className={i < step ? 'done' : i === step ? 'active' : ''}>{text}</li>
        ))}
      </ul>
    </Status>
  )
}
