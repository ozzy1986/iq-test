import { useId, type CSSProperties } from 'react'

/** Четырёхлучевая звезда в квадрате 0..24 — общий контур для знака, иконок и маркеров. */
export const STAR = 'M12 0C12.9 7.3 16.7 11.1 24 12C16.7 12.9 12.9 16.7 12 24C11.1 16.7 7.3 12.9 0 12C7.3 11.1 11.1 7.3 12 0Z'

const GRID = [6, 16, 26]

/**
 * Знак: матрица 3×3 из точек, на месте девятой — звезда. Это и есть задание теста с уже найденным ответом.
 * live — точки загораются по очереди (экран подсчёта результата).
 */
export function Mark({ className = '', live = false }: { className?: string; live?: boolean }) {
  const id = 'mk' + useId().replace(/[^\w-]/g, '')
  return (
    <svg className={`mark ${className}${live ? ' mark-live' : ''}`} viewBox="0 0 32 32" aria-hidden="true" focusable="false">
      <defs>
        <linearGradient id={id} x1="0" y1="0" x2="1" y2="1">
          <stop offset="0" stopColor="#d8ccff" />
          <stop offset="1" stopColor="#7fb2ff" />
        </linearGradient>
      </defs>
      {GRID.flatMap((y, r) => GRID.map((x, c) => r * 3 + c < 8 && (
        <circle key={`${r}${c}`} cx={x} cy={y} r="2.5" style={{ '--i': r * 3 + c } as CSSProperties} />
      )))}
      {/* Положение — на группе: CSS-анимация transform у самой звезды не сбивает её с места. */}
      <g transform="translate(19 19) scale(0.58)"><path className="mark-star" d={STAR} fill={`url(#${id})`} /></g>
    </svg>
  )
}

/** Маленькая звезда-иконка (маркер списка, «звезда навыка»). */
export const Star = ({ className }: { className?: string }) => (
  <svg className={className} viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d={STAR} /></svg>
)

/** Ночное небо за страницей: туманность и звёзды рисует CSS (.sky), картинок нет. */
export const Sky = () => <div className="sky" aria-hidden="true"><i /><i /></div>

/**
 * Навыки и их цвета — в том же порядке, что на звёздной карте результата (Categories::TITLES на сервере):
 * чип задания, звезда в прогрессе и луч карты у одного навыка одного цвета.
 */
const SKILLS: [RegExp, string][] = [[/визуальн/i, 's1'], [/числ/i, 's2'], [/логическ/i, 's3'], [/вербальн/i, 's4']]

/** Класс цвета навыка по названию категории задания; незнакомая категория — без цвета (акцент по умолчанию). */
export const skillClass = (category: string): string => SKILLS.find(([re]) => re.test(category))?.[1] ?? ''
