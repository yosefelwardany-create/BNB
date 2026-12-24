import { useEffect, useRef, useSyncExternalStore } from 'react'
import { useLively } from '@/lib/motionLevel'

/**
 * The sky behind the workspace: a slow aurora in the brand's own greens, a
 * faint grid floor running to a horizon, a grain that keeps the gradients from
 * banding, and a soft light that follows the pointer.
 *
 * Costs next to nothing. One fixed layer, painted once; what moves are three
 * soft blobs and a grid, each on its own compositor layer and animated by
 * transform only, so nothing is laid out or repainted for them. The moving
 * part stays below the top bar, whose frosted glass would otherwise have to be
 * redrawn on every frame. The pointer's light is moved by one passive listener,
 * at most once a frame, and only on devices with a mouse.
 *
 * Holds still when the person has switched the background animation off, chose
 * Calm motion, asked their system for less motion, or put the tab away.
 */
export function FutureBackdrop({ animated = true }: { animated?: boolean }) {
  const lively = useLively()
  const fine = useFinePointer()
  const moving = animated && lively
  const light = useRef<HTMLDivElement>(null)

  useEffect(() => {
    const element = light.current
    if (!moving || !fine || element === null) return

    let x = 0
    let y = 0
    let frame = 0
    const onMove = (event: PointerEvent) => {
      x = event.clientX
      y = event.clientY
      if (frame !== 0) return
      frame = requestAnimationFrame(() => {
        frame = 0
        element.style.transform = `translate3d(${x}px, ${y}px, 0)`
        element.style.opacity = '1'
      })
    }
    const onLeave = () => {
      element.style.opacity = '0'
    }

    window.addEventListener('pointermove', onMove, { passive: true })
    document.documentElement.addEventListener('pointerleave', onLeave)

    return () => {
      window.removeEventListener('pointermove', onMove)
      document.documentElement.removeEventListener('pointerleave', onLeave)
      cancelAnimationFrame(frame)
      element.style.opacity = '0'
    }
  }, [moving, fine])

  return (
    <div className="backdrop" data-still={moving ? undefined : 'true'} data-testid="backdrop" aria-hidden="true">
      <div className="backdrop__field">
        <div className="backdrop__aurora backdrop__aurora--a" />
        <div className="backdrop__aurora backdrop__aurora--b" />
        <div className="backdrop__aurora backdrop__aurora--c" />
        <div className="backdrop__horizon">
          <div className="backdrop__grid" />
        </div>
        {moving && fine && <div ref={light} className="backdrop__light" data-testid="backdrop-light" />}
      </div>
      <div className="backdrop__grain" />
    </div>
  )
}

const FINE_POINTER = '(hover: hover) and (pointer: fine)'

function finePointerQuery(): MediaQueryList | null {
  if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return null
  return window.matchMedia(FINE_POINTER)
}

function subscribeFinePointer(listener: () => void) {
  const query = finePointerQuery()
  query?.addEventListener('change', listener)
  return () => query?.removeEventListener('change', listener)
}

/** True on a device with a mouse or trackpad, where a light can follow it. */
function useFinePointer(): boolean {
  return useSyncExternalStore(
    subscribeFinePointer,
    () => finePointerQuery()?.matches ?? false,
    () => false,
  )
}
