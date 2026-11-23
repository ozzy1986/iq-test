import { useMemo } from 'react'
import { admin, type VisitorInfo } from './api'
import { DEVICE_LABEL, eventText, place, rub, sourceName, timeOnly, when } from './format'
import { Loadable, useLoad, type Ctx } from './ui'

type Item = { at: string; kind: 'visit' | 'event' | 'session' | 'payment'; text: string; sub?: string }

const PAYMENT_STATUS: Record<string, string> = { succeeded: 'прошёл', pending: 'в обработке', failed: 'отклонён', canceled: 'отменён' }

/** Единая лента: визиты, события, прохождения и платежи по времени. Свежее — внизу, как в чате. */
function timeline(v: VisitorInfo): Item[] {
  const items: Item[] = []
  for (const x of v.visits) {
    items.push({
      at: x.started_at,
      kind: 'visit',
      text: `Визит · ${sourceName(x.source)}`,
      sub: [place(x.country, x.city), `${DEVICE_LABEL[x.device] ?? x.device}, ${x.os}, ${x.browser}`, x.utm.campaign && `кампания ${x.utm.campaign}`, x.utm.medium && `канал ${x.utm.medium}`, `страница ${x.landing_path}`]
        .filter(Boolean).join(' · '),
    })
  }
  for (const e of v.events) items.push({ at: e.at, kind: 'event', text: eventText(e.name, e.props) })
  for (const s of v.sessions) {
    items.push({ at: s.created_at, kind: 'session', text: 'Начал тест' })
    if (s.finished_at) items.push({ at: s.finished_at, kind: 'session', text: `Закончил тест${s.correct !== null ? ` · верно ${s.correct} из 30` : ''}` })
    else items.push({ at: s.created_at, kind: 'session', text: `Тест не закончен · ответов ${s.answered} из 30` })
  }
  for (const p of v.payments) items.push({ at: p.created_at, kind: 'payment', text: `Платёж ${rub(p.amount_kopecks)} · ${PAYMENT_STATUS[p.status] ?? p.status}` })
  // Стабильная сортировка: события с одинаковым временем остаются в порядке добавления.
  return items.sort((a, b) => a.at.localeCompare(b.at))
}

export default function Visitor({ id, nav, onUnauthorized }: Ctx & { id: string }) {
  const state = useLoad(() => admin.visitor(id), id, onUnauthorized)
  return (
    <div className="adm-stack">
      <button className="link-btn" onClick={() => nav('/admin/recent')}>← К визитам</button>
      <Loadable state={state}>{(v) => <Body v={v} />}</Loadable>
    </div>
  )
}

function Body({ v }: { v: VisitorInfo }) {
  const items = useMemo(() => timeline(v), [v])
  const paid = v.payments.some((p) => p.status === 'succeeded')
  return (
    <>
      <section className="card">
        <h2>Посетитель</h2>
        <p className="fineprint adm-id">{v.id}</p>
        <div className="adm-chips">
          {v.is_bot && <span className="chip adm-chip-bad">бот</span>}
          {paid && <span className="chip chip-ok">оплатил</span>}
          {v.experiments.map((e) => <span key={e.experiment} className="chip">{e.experiment}: {e.variant}</span>)}
        </div>
        <p className="muted">Впервые: {when(v.first_seen)} · последний раз: {when(v.last_seen)} · визитов: {v.visits.length}</p>
      </section>
      <section className="card">
        <h3>Что делал (по Москве)</h3>
        {v.events.length >= 400 && <p className="fineprint">Показаны последние 400 событий.</p>}
        <ol className="adm-timeline">
          {items.map((it, i) => (
            <li key={i} className={`adm-t-${it.kind}`}>
              <time dateTime={it.at}>{it.kind === 'visit' || it.kind === 'payment' ? when(it.at) : timeOnly(it.at)}</time>
              <div>
                <span>{it.text}</span>
                {it.sub && <small>{it.sub}</small>}
              </div>
            </li>
          ))}
        </ol>
      </section>
    </>
  )
}
