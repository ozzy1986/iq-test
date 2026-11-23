import { useMemo } from 'react'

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

/** Экран по ссылке /s/{share_id}: результат друга и приглашение пройти тест. Ничего, кроме трёх чисел, о нём не известно. */
export default function Shared({ nav }: { nav: (path: string) => void }) {
  const shared = useMemo(readShared, [])

  return (
    <main className="screen result">
      <section className="card score">
        {shared ? (
          <>
            <p className="chip chip-accent">Результат IQ-теста</p>
            <h1 className="iq" aria-label={`IQ друга: ${shared.iq}`}>{shared.iq}</h1>
            <p className="level">{shared.level}</p>
            <p className="percentile">IQ друга: {shared.iq} — выше, чем у <b>{shared.percentile}%</b> людей</p>
          </>
        ) : (
          <>
            <h1>Ссылка не найдена</h1>
            <p className="muted">Возможно, она набрана с ошибкой. Зато тест можно пройти прямо сейчас.</p>
          </>
        )}
        <button className="btn btn-primary" data-track="shared_start" onClick={() => nav('/')}>Пройти тест</button>
      </section>
    </main>
  )
}
