import { useEffect, useRef, useState } from 'react'

/** A box's size in pixels, measured, for a scene laid out in numbers. */
export function useSize(fallback: { width: number; height: number }) {
  const ref = useRef<HTMLDivElement>(null)
  const [size, setSize] = useState(fallback)

  useEffect(() => {
    const element = ref.current
    if (element === null || typeof ResizeObserver === 'undefined') return

    const observer = new ResizeObserver(([entry]) => {
      const width = Math.round(entry?.contentRect.width ?? 0)
      const height = Math.round(entry?.contentRect.height ?? 0)
      if (width > 0 && height > 0) {
        setSize((current) => (current.width === width && current.height === height ? current : { width, height }))
      }
    })
    observer.observe(element)

    return () => observer.disconnect()
  }, [])

  return { ref, ...size }
}
