import { lazy } from 'react'

/**
 * Оплата и результат нужны только после последнего ответа — в стартовый JS они не входят. Quiz запускает prefetch
 * сразу после первого ответа, поэтому к концу теста чанки уже в кэше и переход не показывает спиннер.
 */
const loadPaywall = () => import('./Paywall')
const loadCheckout = () => import('./Checkout')
const loadResult = () => import('./Result')

export const Paywall = lazy(loadPaywall)
export const Checkout = lazy(loadCheckout)
export const ResultScreen = lazy(loadResult)

export const prefetchScreens = () => {
  for (const load of [loadPaywall, loadCheckout, loadResult]) load().catch(() => {})
}
