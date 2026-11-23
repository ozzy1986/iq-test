/** Варианты A/B-экспериментов: сервер кладёт их в `<meta name="iq-exp" content="smoke=a;hero=b">`. */
let cache: Record<string, string> | undefined

export const all = (): Record<string, string> => {
  if (!cache) {
    cache = {}
    try {
      const raw = document.querySelector('meta[name="iq-exp"]')?.getAttribute('content') ?? ''
      for (const pair of raw.split(';')) {
        const [k, v] = pair.split('=')
        if (/^[a-z0-9_]{1,32}$/.test(k ?? '') && /^[a-z0-9_]{1,16}$/.test(v ?? '')) cache[k] = v
      }
    } catch {
      /* без тега — без вариантов */
    }
  }
  return cache
}

export const variant = (key: string): string | null => all()[key] ?? null
