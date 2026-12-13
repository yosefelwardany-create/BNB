import { Eye } from 'lucide-react'
import { Link } from 'react-router-dom'
import type { PortalMeta } from '@/api/cleaner'

/**
 * Who a host is looking through the eyes of, and the way back.
 *
 * Shown on every preview: nothing on the page may be mistaken for the host's
 * own view, and nothing in it changes anything.
 */
export function PreviewBanner({ preview, sample }: { preview: PortalMeta['preview'] | undefined; sample: boolean }) {
  const name = sample ? 'a sample cleaner' : (preview?.name ?? 'a cleaner')

  return (
    <div className="cleaner-preview" role="region" aria-label="Cleaner view preview">
      <Eye size={16} aria-hidden />
      <p className="cleaner-preview__text">
        <strong>Viewing as {name}</strong>
        <span className="cleaner-preview__sep" aria-hidden>
          {' · '}
        </span>
        <Link to="/turnovers" className="cleaner-preview__exit">
          Exit cleaner view
        </Link>
      </p>
      <p className="cleaner-preview__note small">
        {sample
          ? 'A made-up day. Tick the checklist to see how it feels: nothing is saved.'
          : 'Preview only: nothing is changed while viewing as a cleaner.'}
      </p>
    </div>
  )
}
