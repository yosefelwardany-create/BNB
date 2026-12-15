import { useState } from 'react'
import { initials } from '@/lib/format'

/**
 * The photo a calendar row or rail item is known by, or its initials.
 *
 * Never a broken-image glyph and never an empty box: with no address, or
 * once the picture fails to load, the property's initials are drawn instead.
 * The failure is remembered for that one address, not for the listing, so a
 * fresh address (a signed link renewed when the list is read again) is tried
 * rather than the initials sticking for good; the rail used to keep one
 * "failed" flag per item, and a link that expired once left initials there
 * until the page was reloaded.
 *
 * Sent without a referrer, as the booking and turnover cards do: images
 * imported from a channel live on its own image host, which can refuse a
 * picture asked for from another site.
 */
export function ListingPhoto({
  url,
  name,
  className,
  fallbackClassName,
}: {
  url: string | null | undefined
  /** What the initials are taken from: the property's name. */
  name: string
  className: string
  fallbackClassName: string
}) {
  const [failed, setFailed] = useState<string | null>(null)

  if (url === null || url === undefined || url === '' || failed === url) {
    return (
      <span className={fallbackClassName} aria-hidden="true" data-testid="listing-photo-fallback">
        {initials(name)}
      </span>
    )
  }

  return (
    <img
      className={className}
      src={url}
      alt=""
      loading="lazy"
      decoding="async"
      referrerPolicy="no-referrer"
      onError={() => setFailed(url)}
    />
  )
}
