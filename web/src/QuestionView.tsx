import { useEffect, useRef, type ReactNode, type Ref } from 'react'
import type { Question } from './api'
import { Matrix, OptionBody, sizesVary } from './Figure'

const LETTERS = 'ABCDEF'
const KEYS = ['123456', 'abcdef', 'фисвуа'] // цифры и буквы A–F в обеих раскладках

type Props = {
  q: Question
  chosen?: number
  busy: boolean
  onChoose: (option: number) => void
  /** На главной формулировка — h2 (h1 там — заголовок страницы), в тесте — h1. */
  level: 1 | 2
  headingRef?: Ref<HTMLHeadingElement>
}

/** Задание: категория, формулировка, ряд или матрица и варианты. Одна разметка на главной и в тесте. */
export function QuestionView({ q, chosen, busy, onChoose, level, headingRef }: Props) {
  const visual = !!q.options[0]?.fig
  const vary = sizesVary([...(q.figure?.cells ?? []), ...q.options.map((o) => o.fig)])
  const H = level === 1 ? 'h1' : 'h2'
  return (
    <div className="question">
      <p className="chip chip-accent">{q.category}</p>
      <H className="prompt" ref={headingRef} tabIndex={-1}>{q.prompt}</H>
      {q.series && <p className="series">{q.series}</p>}
      {q.figure && <Matrix figure={q.figure} vary={vary} />}
      <div className={visual ? 'options options-visual' : 'options'} role="group" aria-label="Варианты ответа">
        {q.options.map((option, i) => (
          <button key={i} data-track="answer" className={'option' + (chosen === i ? ' selected' : '')} onClick={() => onChoose(i)}
            aria-pressed={chosen === i} aria-label={option.fig ? `Вариант ${LETTERS[i]}` : undefined} disabled={busy}>
            <i aria-hidden="true">{LETTERS[i]}</i>
            <OptionBody option={option} vary={vary} />
          </button>
        ))}
      </div>
    </div>
  )
}

/** Строка над заданием: слева «Назад» (или подсказка на главной), справа номер вопроса, под ней — прогресс. */
export function Progress({ index, total, left }: { index: number; total: number; left: ReactNode }) {
  return (
    <>
      <div className="progress-row">
        {left}
        <span className="muted" aria-live="polite">Вопрос {index + 1} из {total}</span>
      </div>
      <div className="progress" role="progressbar" aria-label="Прогресс теста" aria-valuemin={0}
        aria-valuemax={total} aria-valuenow={index}>
        <div style={{ width: `${(index / total) * 100}%` }} />
      </div>
    </>
  )
}

/** Ответ клавишами 1–6 / A–F на десктопе. */
export function useOptionKeys(count: number, choose: (option: number) => void, enabled = true) {
  const latest = useRef({ count, choose })
  latest.current = { count, choose }
  useEffect(() => {
    if (!enabled) return
    const onKey = (e: KeyboardEvent) => {
      if (e.ctrlKey || e.metaKey || e.altKey) return
      const key = e.key.toLowerCase()
      const option = KEYS.map((row) => row.indexOf(key)).find((i) => i >= 0)
      if (option !== undefined && option < latest.current.count) latest.current.choose(option)
    }
    addEventListener('keydown', onKey)
    return () => removeEventListener('keydown', onKey)
  }, [enabled])
}
