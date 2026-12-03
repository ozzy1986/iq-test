import { Suspense, useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react'
import { screen } from './analytics'
import { api, ApiError, progress, saved, type Progress, type SessionState } from './api'
import { Mark, Sky } from './brand'
import { reducedMotion } from './motion'
import Home from './screens/Home'
import { Checkout, ResultScreen, SharedScreen } from './screens/lazy'
import Quiz from './screens/Quiz'
import { ErrorBoundary, Status } from './ui'

const ROUTE = /^\/t\/([0-9a-f-]{36})(\/checkout)?\/?$/
/** Результат друга: /s/{share_id}. Сам результат страница получает от сервера (блок iq-share), id клиенту не нужен. */
const SHARED = /^\/s\/[^/]+\/?$/

export type Nav = (path: string, replace?: boolean) => void

/**
 * Передача прохождения от главной тесту при «превращении»: состояние уже пришло в ответ на первый ответ,
 * второй запрос не нужен; top — откуда доезжает блок задания.
 */
let handoff: { state: SessionState; top: number } | null = null
const takeHandoff = (id: string) => {
  const h = handoff?.state.id === id ? handoff : null
  handoff = null
  return h
}

/**
 * «Назад» с /t/<id> возвращает на главную: там нет второго «свежего» задания (токен страницы уже потрачен), зато
 * шапка, строка под заголовком и блок теста предлагают «Продолжить тест» — прогресс известен без запроса к API.
 * «Вперёд» снова открывает тест на том же вопросе.
 */
export default function App() {
  const [path, setPath] = useState(location.pathname)
  const [starting, setStarting] = useState(false)
  const [resume, setResume] = useState<Progress | null>(null)
  const [cta, setCta] = useState(false)

  useEffect(() => {
    const onPop = () => setPath(location.pathname)
    addEventListener('popstate', onPop)
    return () => removeEventListener('popstate', onPop)
  }, [])

  const scrollTop = useRef(false)
  const nav: Nav = useCallback((to, replace) => {
    if (replace) history.replaceState(null, '', to)
    else history.pushState(null, '', to)
    scrollTop.current = true
    setPath(to)
  }, [])
  // Прокрутка наверх — после отрисовки нового экрана, но до кадра: старый экран не мелькает прокрученным сверху.
  useLayoutEffect(() => {
    if (scrollTop.current) scrollTo(0, 0)
    scrollTop.current = false
  }, [path])

  const start = useCallback(async () => {
    setStarting(true)
    try {
      const s = await api.create()
      saved.set(s.id)
      nav(`/t/${s.id}`)
    } catch {
      /* экран результата покажет ошибку сам при следующей попытке */
    }
    setStarting(false)
  }, [nav])

  const enter = useCallback((state: SessionState, top: number) => {
    saved.set(state.id)
    progress.set(progress.of(state))
    handoff = { state, top }
    nav(`/t/${state.id}`)
  }, [nav])

  const match = path.match(ROUTE)
  const shared = !match && SHARED.test(path)

  // На главной: есть ли прохождение, которое можно продолжить. Новому посетителю запрос не нужен (ничего не сохранено).
  useEffect(() => {
    if (match || shared) return
    const id = saved.get()
    if (!id) return setResume(null)
    const known = progress.get(id)
    if (known) return setResume(known)
    let alive = true
    api.get(id).then((s) => {
      progress.set(progress.of(s))
      if (alive) setResume(progress.of(s))
    }).catch((e: ApiError) => {
      if (e.status === 404) saved.set(null)
    })
    return () => { alive = false }
  }, [path]) // match выводится из path

  const toTest = useCallback(() => scrollTo({ top: 0, behavior: reducedMotion() ? 'auto' : 'smooth' }), [])
  const resumable = resume?.status === 'started'
  // На странице друга кнопка в шапке видна сразу и ведёт на главную обычной загрузкой: первое задание приходит только
  // со страницей «/» (блок iq-first), так тест начинается сразу, а не с запасной кнопки.
  const showCta = shared || (!match && cta)

  return (
    <div className="app">
      <Sky />
      <header className="site-header">
        <div className="header-inner">
          <a className="brand" href="/" aria-label="IQ-тест — на главную" onClick={(e) => { e.preventDefault(); nav('/') }}>
            <Mark /><span>IQ<i>-тест</i></span>
          </a>
          {!match && (
            <button className={'btn btn-primary nav-cta' + (showCta ? ' shown' : '')} aria-hidden={!showCta} tabIndex={showCta ? 0 : -1}
              data-track={shared ? 'shared_header_start' : resumable ? 'resume_test' : 'start_test'}
              onClick={() => (shared ? location.assign('/') : resumable ? nav(`/t/${resume.id}`) : toTest())}>
              {!shared && resumable ? 'Продолжить тест' : 'Начать тест'}
            </button>
          )}
        </div>
      </header>
      <ErrorBoundary key={path}>
        {match
          ? <Flow key={match[1]} id={match[1]} checkout={!!match[2]} nav={nav} start={start} starting={starting} />
          : shared
            ? <Suspense fallback={<Status />}><SharedScreen /></Suspense>
            : <Home nav={nav} resume={resume} onEnter={enter} onCta={setCta} toTest={toTest} />}
      </ErrorBoundary>
      <footer className="site-footer">
        <div className="footer-inner">
          <p>© {new Date().getFullYear()} IQ-тест</p>
          <p>Самозанятый, ИНН 930201331920</p>
          {/* Лицензия базы городов (CC BY 4.0) требует ссылку на источник. */}
          <p><a className="footer-link" href="https://db-ip.com" target="_blank" rel="noopener">IP Geolocation by DB-IP</a></p>
        </div>
      </footer>
    </div>
  )
}

/** Экран определяется состоянием на сервере — обновление страницы ничего не сбрасывает. */
type FlowProps = { id: string; checkout: boolean; nav: Nav; start: () => void; starting: boolean }

function Flow({ id, checkout, nav, start, starting }: FlowProps) {
  const [entered] = useState(() => takeHandoff(id))
  const [state, setState] = useState<SessionState | null>(entered?.state ?? null)
  const [error, setError] = useState<ApiError | null>(null)

  useEffect(() => {
    if (entered) return
    api.get(id).then((s) => { saved.set(s.id); setState(s) }).catch((e: ApiError) => {
      if (e.status === 404) saved.set(null)
      setError(e)
    })
  }, [id, entered])

  useEffect(() => {
    if (state) progress.set(progress.of(state))
  }, [state])

  useEffect(() => {
    if (state && checkout && (state.access || state.status !== 'finished')) nav(`/t/${id}`, true)
  }, [state, checkout, id, nav])

  const notFound = error?.status === 404
  useEffect(() => { if (notFound) screen('notfound') }, [notFound])

  if (notFound)
    return <Status title="Тест не найден" text="Ссылка устарела, введена с ошибкой или тест начат в другом браузере."
      action={{ label: 'На главную', onClick: () => nav('/') }} />
  if (error)
    return <Status title="Не удалось загрузить тест" text={error.message}
      action={{ label: 'Повторить', onClick: () => location.reload() }} />
  if (!state) return <Status />

  if (state.status === 'started') return <Quiz state={state} onFinished={setState} enterTop={entered?.top} />
  return (
    <Suspense fallback={<Status />}>
      {checkout && !state.access
        ? <Checkout state={state} onPaid={(s) => { setState(s); nav(`/t/${id}`, true) }} nav={nav} />
        // Без подписки — бесплатный IQ и предложение открыть отчёт; с подпиской — полный отчёт.
        : <ResultScreen state={state} onState={setState} nav={nav} retake={start} retaking={starting} />}
    </Suspense>
  )
}
