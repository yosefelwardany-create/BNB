import { createPortal } from 'react-dom'
import { auraOf } from '@/components/home/auraOf'

/** The light round the edge of the screen while an agent is being spoken to. */
export function Aura({ colours }: { colours: string[] }) {
  return createPortal(
    <div className="home-aura" style={auraOf(colours)} aria-hidden="true">
      <span className="home-aura__glow" />
      <span className="home-aura__line" />
    </div>,
    document.body,
  )
}
