import type { Offer, Question } from './api'

/**
 * Первое задание, которое index.php вставил в страницу блоком <script type="application/json" id="iq-first">
 * (блок данных не исполняется, CSP его не трогает). Токен — зашифрованный seed теста: по нему сервер создаст
 * прохождение с этим же заданием в момент первого ответа.
 *
 * Блока может не быть: dev-сервер Vite без PHP, бот, закэшированная старая страница. Тогда главная работает
 * по-старому — кнопка «Начать тест» создаёт прохождение. Токен используется один раз за загрузку страницы:
 * после ответа (или «Назад» с теста) главная предлагает продолжить, а не начинать тот же тест второй раз.
 */
export type First = { token: string; question: Question; offer: Offer }

let cached: First | null | undefined
let used = false

const isFirst = (d: unknown): d is First => {
  const f = d as First | null
  return typeof f === 'object' && f !== null && typeof f.token === 'string' &&
    typeof f.question?.id === 'string' && typeof f.question.prompt === 'string' && Array.isArray(f.question.options) &&
    f.question.options.length > 0 && typeof f.offer?.plan?.amount === 'number'
}

export function first(): First | null {
  if (used) return null
  if (cached === undefined) {
    cached = null
    try {
      const data: unknown = JSON.parse(document.getElementById('iq-first')?.textContent ?? 'null')
      if (isFirst(data)) cached = data
    } catch {
      /* битый блок — как его отсутствие */
    }
  }
  return cached
}

export const markFirstUsed = () => {
  used = true
}
