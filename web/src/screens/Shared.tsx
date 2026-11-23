import { useMemo } from 'react'
import IqCard from '../result/IqCard'
import { useTitle } from '../ui'

type Shared = { iq: number; percentile: number; level: string }

/** Результат друга: index.php кладёт его в страницу блоком <script type="application/json" id="iq-share"> (docs/api.md). */
function readShared(): Shared | null {
  try {
    const data: unknown = JSON.parse(document.getElementById('iq-share')?.textContent ?? 'null')
    if (typeof data !== 'object' || data === null) return null
    const d = data as Partial<Shared>
    return typeof d.iq === 'number' && typeof d.percentile === 'number' && typeof d.level === 'string'
      ? { iq: d.iq, percentile: d.percentile, level: d.level }
      : null
  } catch {
    return null // битый блок — как его отсутствие
  }
}

/**
 * Главная — обычной загрузкой: только страница «/» приходит с первым заданием (блок iq-first), и тест начинается
 * прямо на ней, без лишнего экрана.
 */
const toHome = () => location.assign('/')

/** Экран по ссылке /s/{share_id}: результат друга и приглашение пройти тест. Ничего, кроме трёх чисел, о нём не известно. */
export default function Shared() {
  const shared = useMemo(readShared, [])
  useTitle(shared ? `IQ друга — ${shared.iq}` : 'Ссылка не найдена')

  if (!shared)
    return (
      <main className="screen center">
        <h1 className="title-page">Ссылка не найдена</h1>
        <p className="muted">Возможно, она набрана с ошибкой. Зато тест можно пройти прямо сейчас.</p>
        <button className="btn btn-primary btn-lg shared-btn" data-track="shared_start" onClick={toHome}>Пройти тест</button>
      </main>
    )

  return (
    <main className="screen shared">
      <header className="shared-head">
        <p className="chip chip-accent">Результат IQ-теста</p>
        <h1 className="title-page">Ваш друг прошёл IQ-тест</h1>
      </header>
      <IqCard iq={shared.iq} percentile={shared.percentile} level={{ title: shared.level }} tag="Друг" who="IQ друга:" />
      <section className="card shared-cta">
        <h2>А какой IQ у вас?</h2>
        <p className="muted">30 заданий на логику и мышление, около 15 минут. Свой IQ вы увидите сразу после теста — бесплатно.</p>
        <button className="btn btn-primary btn-lg" data-track="shared_start" onClick={toHome}>Пройти тест</button>
      </section>
    </main>
  )
}
