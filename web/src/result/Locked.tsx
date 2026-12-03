import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react'
import { screen, track } from '../analytics'
import { api, clock, isEmail, price, type SessionState } from '../api'
import type { Nav } from '../App'
import { useTitle } from '../ui'
import IqCard from './IqCard'
import { CertArt, DynArt, FiguresArt, ReviewArt, ReviewBigArt, ShareArt, SkillsArt } from './PerkArt'
import StarMap, { type Skill } from './StarMap'

type Props = { state: SessionState; onState: (s: SessionState) => void; nav: Nav }

const plural = (n: number, one: string, few: string, many: string) => {
  const d = n % 10, h = n % 100
  return d === 1 && h !== 11 ? one : d >= 2 && d <= 4 && (h < 12 || h > 14) ? few : many
}
/** С какого IQ в отчёте гарантированно есть исторические личности (Result.figures, docs/api.md). */
const FIGURES_FROM = 105
/** С какого IQ первым и крупно показываем сертификат, а не разбор заданий (100 — среднее по шкале). */
const PROUD_FROM = 100

/** Пункт «Что в полном отчёте»: картинка-превью, для первого пункта — крупная. */
type Perk = { title: string; text: string; art: ReactNode; big?: ReactNode }
const days = (n: number) => `${n} ${plural(n, 'день', 'дня', 'дней')}`

/** Сумма не разрывается переносом: «29» и «₽» на разных строках кнопки выглядят как ошибка. */
const rub = (kopecks: number) => price(kopecks).replace(' ', ' ')

/** Кнопка и мелкий шрифт из offer/plan: обе суммы — рядом с кнопкой, а не где-то ниже. */
function offerText({ offer, plan }: Pick<SessionState, 'offer' | 'plan'>) {
  return offer.trial
    ? {
        cta: `Открыть полный отчёт за ${rub(offer.amount)}`,
        // Внизу карточка уже называется «Полный отчёт», а короткая подпись не переносится на 360 px.
        again: `Открыть отчёт за ${rub(offer.amount)}`,
        terms: `${days(offer.days)} за ${rub(offer.amount)}, затем ${rub(plan.amount)} в месяц. Отмена в один клик.`,
        // Для закреплённой панели: те же суммы и срок, но в одну строку на экране 360 px.
        short: `${days(offer.days)} за ${rub(offer.amount)}, затем ${rub(plan.amount)}/мес · отмена в один клик`,
      }
    : {
        cta: `Открыть полный отчёт за ${rub(offer.amount)} в месяц`,
        again: `Открыть отчёт за ${rub(offer.amount)} в месяц`,
        terms: `Подписка ${rub(offer.amount)} в месяц, продлевается автоматически. Отмена в один клик.`,
        short: `Продлевается раз в месяц · отмена в один клик`,
      }
}

const Lock = ({ className = 'lock' }: { className?: string }) => (
  <svg className={className} viewBox="0 0 16 16" aria-hidden="true">
    <rect x="3" y="7" width="10" height="7" rx="1.6" />
    <path d="M5.5 7V5a2.5 2.5 0 0 1 5 0v2" fill="none" />
  </svg>
)

/**
 * Закрытый результат: IQ бесплатно (вау-момент), остальное — карточками под замком и одной понятной ценой.
 * Данные — только из SessionState.preview: /result без подписки не запрашивается.
 */
export default function Locked({ state, onState, nav }: Props) {
  const preview = state.preview!
  const { teaser } = preview
  const { cta, again, terms, short } = offerText(state)
  const go = () => nav(`/t/${state.id}/checkout`)

  useTitle(`Ваш IQ — ${preview.iq}`)
  useEffect(() => {
    // Тот же сигнал воронки, что слал прежний paywall: человек увидел предложение.
    screen('paywall')
    track('paywall_view')
    api.track('paywall_view', state.id)
  }, [state.id])

  // Порядок категорий — как в контракте (оси карты те же, что в полном отчёте); открыта только самая сильная.
  const skills: Skill[] = preview.categories.map((title) =>
    title === teaser.title
      ? { key: teaser.key, title, value: teaser.total ? teaser.correct / teaser.total : 0,
          dots: Array.from({ length: teaser.total }, (_, i) => i < teaser.correct) }
      : { key: title, title, value: null })

  // Что показать первым и крупно, зависит от результата. Высоким результатом хочется гордиться — впереди сертификат
  // и карточка для мессенджеров. При результате ниже среднего важнее понять, где потерялись баллы, и попробовать
  // снова — впереди разбор заданий и динамика, а сертификат в конце.
  const high = preview.iq >= PROUD_FROM
  const open = skills.findIndex((s) => s.value != null)
  const all: Record<string, Perk> = {
    review: { title: `Разбор всех ${preview.total} заданий`, text: 'Верные ответы и объяснения к каждому',
      art: <ReviewArt />, big: <ReviewBigArt /> },
    skills: { title: 'Сильные стороны и зоны роста', text: 'Профиль по четырём навыкам и выводы',
      art: <SkillsArt open={open} value={skills[open]?.value ?? 0} /> },
    figures: { title: 'На кого из великих вы похожи', text: 'Исторические личности с близкой оценкой IQ', art: <FiguresArt /> },
    cert: { title: 'Сертификат PDF с вашим именем', text: 'Дата, IQ и процентиль — можно распечатать',
      art: <CertArt iq={preview.iq} percentile={preview.percentile} />, big: <CertArt iq={preview.iq} percentile={preview.percentile} big /> },
    share: { title: 'Ссылка «поделиться»', text: 'С красивой картинкой для мессенджеров',
      art: <ShareArt iq={preview.iq} percentile={preview.percentile} /> },
    dyn: { title: 'Динамика при повторных попытках', text: 'Каждый раз новые задания, результат на графике', art: <DynArt /> },
  }
  const perks = (high
    // Личности есть только у результатов от ~105 (оценки не дальше 15 пунктов): пустой раздел не обещаем.
    ? ['cert', 'skills', ...(preview.iq >= FIGURES_FROM ? ['figures'] : []), 'share', 'review', 'dyn']
    : ['review', 'skills', 'dyn', 'cert', 'share']).map((key) => all[key])

  // Закреплённая кнопка: появляется, когда первая ушла вверх, и прячется у нижнего предложения,
  // чтобы не закрывать конец страницы (форму почты, подвал).
  const topCta = useRef<HTMLDivElement>(null)
  const bottomCta = useRef<HTMLElement>(null)
  const [sticky, setSticky] = useState(false)
  useEffect(() => {
    const top = topCta.current, bottom = bottomCta.current
    if (!top || !bottom) return
    // Прокрутка, а не IntersectionObserver: при быстром рывке (или переходе по якорю) блок может «перепрыгнуть»
    // экран целиком, и наблюдатель не сообщит о пересечении.
    let raf = 0
    const check = () => {
      raf = 0
      setSticky(top.getBoundingClientRect().bottom < 64 && bottom.getBoundingClientRect().top > innerHeight)
    }
    const onScroll = () => { raf ||= requestAnimationFrame(check) }
    check()
    addEventListener('scroll', onScroll, { passive: true })
    addEventListener('resize', onScroll, { passive: true })
    return () => {
      cancelAnimationFrame(raf)
      removeEventListener('scroll', onScroll)
      removeEventListener('resize', onScroll)
    }
  }, [])

  return (
    <main className="screen result locked-result">
      <header className="result-head">
        <h1>Ваш результат</h1>
        <p><span className="done-mark" aria-hidden="true">✓</span>Тест пройден: {preview.answered} из {preview.total} ответов за {clock(preview.duration_sec)}</p>
      </header>

      <div className="result-top">
        <IqCard iq={preview.iq} margin={preview.margin} percentile={preview.percentile} level={preview.level} />
        <div className="offer-inline" ref={topCta}>
          <button className="btn btn-primary btn-lg" data-track="pay_top" onClick={go}>{cta}</button>
          <p className="offer-terms">{terms}</p>
        </div>
      </div>

      <section>
        <h2>Профиль по навыкам</h2>
        <p className="muted section-lead">Ваш лучший навык — «{teaser.title}»: {teaser.correct} из {teaser.total}. Ещё {skills.length - 1} — в полном отчёте.</p>
        <StarMap skills={skills} iq={preview.iq} percentile={preview.percentile} locked onUnlock={go} track="pay_map" />
      </section>

      <section>
        <h2>Что в полном отчёте</h2>
        <ul className="perks">
          {perks.map(({ title, text, art, big }, i) => (
            <li key={title} className={'perk' + (i === 0 && big ? ' perk-wide' : '')}>
              {i === 0 && big ? big : art}
              <span className="perk-body"><b>{title}</b><span>{text}</span></span>
              <span className="perk-lock"><Lock /></span>
            </li>
          ))}
        </ul>
      </section>

      <section className="offer-card card" ref={bottomCta} aria-labelledby="offer-title">
        <h2 id="offer-title">Полный отчёт</h2>
        <div className="offer-price">
          <b>{price(state.offer.amount)}</b>
          <span>{state.offer.trial ? `за ${days(state.offer.days)} доступа` : 'в месяц'}</span>
        </div>
        <ul className="offer-points">
          {state.offer.trial
            ? <li>Затем {price(state.plan.amount)} раз в {state.plan.period_days} дней, если не отменить.</li>
            : <li>Подписка продлевается раз в {state.plan.period_days} дней, пока вы её не отмените.</li>}
          <li>Отмена — одной кнопкой на странице результата{state.offer.trial && ', в том числе в пробный период'}.</li>
          <li>Повторные попытки с новыми заданиями — без ограничений.</li>
        </ul>
        <button className="btn btn-primary btn-lg" data-track="pay_bottom" onClick={go}>{again}</button>
      </section>

      <LeadForm state={state} onState={onState} />

      <div className={'paybar' + (sticky ? ' shown' : '')} inert={!sticky} aria-hidden={!sticky}>
        <div className="paybar-inner">
          <button className="btn btn-primary" data-track="pay_sticky" onClick={go}>{cta}</button>
          <p className="offer-terms">{short}</p>
        </div>
      </div>
    </main>
  )
}

/** Не готов платить сейчас — оставь почту: результат не пропадёт, а у нас появляется контакт. */
function LeadForm({ state, onState }: Pick<Props, 'state' | 'onState'>) {
  const [email, setEmail] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  if (state.lead_email)
    return (
      <div className="card lead-card" role="status">
        <b>Результат сохранён за {state.lead_email}</b>
        <p className="muted">Вернуться к нему можно по ссылке на эту страницу. В демо-режиме письма не отправляются.</p>
      </div>
    )

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (!isEmail(email)) {
      setError('Проверьте адрес почты')
      return
    }
    setBusy(true)
    setError('')
    try {
      onState(await api.lead(state.id, email))
    } catch (err) {
      setError((err as Error).message)
    }
    setBusy(false)
  }

  return (
    <form className="card lead-card" onSubmit={submit} noValidate>
      <label htmlFor="lead-email"><b>Не готовы сейчас?</b> Сохраним результат и пришлём ссылку на него</label>
      <div className="inline-form">
        <input id="lead-email" type="email" inputMode="email" autoComplete="email" placeholder="you@example.com"
          autoCapitalize="none" spellCheck={false} value={email} onChange={(e) => setEmail(e.target.value)}
          disabled={busy} aria-invalid={!!error} />
        <button className="btn btn-ghost" data-track="lead_submit" type="submit" disabled={busy}>{busy ? 'Сохраняем…' : 'Сохранить'}</button>
      </div>
      {error && <p className="alert-error" role="alert">{error}</p>}
    </form>
  )
}
