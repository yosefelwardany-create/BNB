import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'

/** A link to one of Habitat's own screens, or out to the place a last step has to be done. */
export function HomeLink({ href, className, children }: { href: string; className?: string; children: ReactNode }) {
  if (/^https?:\/\//.test(href)) {
    return (
      <a href={href} className={className} target="_blank" rel="noreferrer">
        {children}
      </a>
    )
  }

  return (
    <Link to={href.replace(/^\/app(?=\/|$)/, '') || '/'} className={className}>
      {children}
    </Link>
  )
}
