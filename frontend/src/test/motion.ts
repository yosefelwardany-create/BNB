import { vi } from 'vitest'

/**
 * Stand-ins for the media queries decoration listens to: the system's "reduce
 * motion" switch (flippable mid-test) and whether the pointer is a mouse.
 */
export function systemMotion({ reduce = false, finePointer = true }: { reduce?: boolean; finePointer?: boolean } = {}) {
  let reduced = reduce
  const listeners = new Set<() => void>()

  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => ({
      media: query,
      get matches() {
        if (query.includes('prefers-reduced-motion')) return reduced
        if (query.includes('pointer: fine')) return finePointer
        return false
      },
      addEventListener: (_type: string, listener: () => void) => listeners.add(listener),
      removeEventListener: (_type: string, listener: () => void) => listeners.delete(listener),
    })),
  )

  return {
    reduce(next: boolean) {
      reduced = next
      listeners.forEach((listener) => listener())
    },
  }
}
