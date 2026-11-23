import { lazy } from 'react'

/**
 * Оплата и результат нужны только после последнего ответа — в стартовый JS они не входят. Quiz запускает prefetch
 * сразу после первого ответа, поэтому к концу теста чанки уже в кэше и переход не показывает спиннер.
 * Экран результата один на оба состояния: закрытый (бесплатный IQ + предложение) и полный отчёт.
 */
const loadCheckout = () => import('./Checkout')
const loadResult = () => import('./Result')

export const Checkout = lazy(loadCheckout)
export const ResultScreen = lazy(loadResult)
/** Результат друга по ссылке /s/{share_id}: открывают его не проходившие тест, в стартовый JS он не нужен. */
export const SharedScreen = lazy(() => import('./Shared'))

export const prefetchScreens = () => {
  for (const load of [loadCheckout, loadResult]) load().catch(() => {})
}
