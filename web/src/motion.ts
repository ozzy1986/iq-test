/** Анимации «превращения» главной в тест: только transform/opacity, при prefers-reduced-motion — мгновенно. */
export const reducedMotion = (): boolean => {
  try {
    return matchMedia('(prefers-reduced-motion: reduce)').matches
  } catch {
    return false
  }
}

/** Длительность затухания главной; задаётся в CSS (--focus-ms), чтобы стили и скрипт не разошлись. */
export function motionMs(): number {
  if (reducedMotion()) return 0
  const ms = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--focus-ms'))
  return Number.isFinite(ms) ? ms : 280
}
