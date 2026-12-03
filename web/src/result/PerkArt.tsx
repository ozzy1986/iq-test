import type { CSSProperties } from 'react'
import { Mark } from '../brand'

/**
 * Картинки к пунктам «Что в полном отчёте»: показывают, как выглядит закрытая часть, а не описывают её словами.
 * Всё здесь — иллюстрации: из настоящих данных берутся только бесплатные (IQ, процентиль, лучший навык).
 */

/** Сертификат: кремовый лист в рамке, уже с IQ человека — не хватает только имени. */
export function CertArt({ iq, percentile, big }: { iq: number; percentile: number; big?: boolean }) {
  return (
    <span className={'pa pa-cert' + (big ? ' pa-big' : '')} aria-hidden="true">
      <span className="cert-paper">
        <b>Сертификат</b>
        {big && <span className="cert-sub">о прохождении IQ-теста</span>}
        {big && <span className="cert-name">Ваше имя</span>}
        <span className="cert-iq"><i>IQ</i>{iq}</span>
        {big && <span className="cert-pct">Выше, чем у {percentile}% людей</span>}
      </span>
    </span>
  )
}

/** Карточка для мессенджеров: число и место среди людей на ночном небе. */
export function ShareArt({ iq, percentile }: { iq: number; percentile: number }) {
  return (
    <span className="pa pa-share" aria-hidden="true">
      <Mark />
      <b>{iq}</b>
      <span>выше, чем у {percentile}%</span>
    </span>
  )
}

/** Разбор заданий: строки «верно / неверно» без текста — содержание закрыто. */
export function ReviewArt() {
  return (
    <span className="pa pa-review" aria-hidden="true">
      <i className="ok">✓</i><u /><i className="bad">✕</i><u /><i className="ok">✓</i><u />
    </span>
  )
}

/** Разбор крупно: раскрытое задание с вашим и верным ответом и объяснением (текст — «рыба»). */
export function ReviewBigArt() {
  return (
    <span className="pa pa-review pa-big" aria-hidden="true">
      <span className="rv-head"><i className="bad">✕</i><b>Задание с ошибкой</b><em>пример разбора</em></span>
      <u className="w80" /><u className="w55" />
      <span className="rv-answers"><span className="bad">Ваш ответ<u /></span><span className="ok">Верный ответ<u /></span></span>
      <span className="rv-why">Почему так</span>
      <u className="w90" /><u className="w70" />
    </span>
  )
}

/** Профиль навыков: четыре полосы цветов навыков; настоящее значение — только у открытого (лучшего). */
export function SkillsArt({ open, value }: { open: number; value: number }) {
  const fake = [72, 54, 86, 63]
  return (
    <span className="pa pa-skills" aria-hidden="true">
      {fake.map((w, i) => (
        <i key={i} className={`s${i + 1}` + (i === open ? '' : ' off')} style={{ '--w': `${i === open ? Math.round(value * 100) : w}%` } as CSSProperties} />
      ))}
    </span>
  )
}

/** Исторические личности: три портрета размыты до неузнаваемости — кто именно, покажет отчёт. */
export function FiguresArt() {
  return (
    <span className="pa pa-figures" aria-hidden="true">
      {['newton', 'curie', 'einstein'].map((n) => <img key={n} src={`/figures/${n}.webp`} width={34} height={34} loading="lazy" decoding="async" alt="" />)}
    </span>
  )
}

/** Динамика: линия попыток, последняя точка — следующая попытка. */
export function DynArt() {
  return (
    <span className="pa pa-dyn" aria-hidden="true">
      <svg viewBox="0 0 76 56">
        <path d="M8 42L26 34L44 37L62 18" />
        <circle cx="8" cy="42" r="2.6" /><circle cx="26" cy="34" r="2.6" /><circle cx="44" cy="37" r="2.6" />
        <circle className="now" cx="62" cy="18" r="4" />
      </svg>
    </span>
  )
}
