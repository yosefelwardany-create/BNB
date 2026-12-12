import { useRef, useState, type KeyboardEvent } from 'react'
import { initials } from '@/lib/format'
import { railName, type CalendarRailListing } from './api'

/**
 * The month view's listings, one photo each: a column down the left, a strip
 * along the top on a phone. One is shown at a time.
 *
 * A listbox to the keyboard: one tab stop, the arrow keys (and Home, End)
 * move along it, Enter or Space shows the listing under focus.
 */
export function ListingRail({
  listings,
  selected,
  onSelect,
}: {
  listings: CalendarRailListing[]
  selected: string | null
  onSelect: (listingId: string) => void
}) {
  const rail = useRef<HTMLDivElement>(null)
  const [focused, setFocused] = useState<string | null>(null)
  const current = focused ?? selected ?? listings[0]?.listing_id ?? null

  function onKeyDown(event: KeyboardEvent) {
    const index = listings.findIndex((listing) => listing.listing_id === current)
    const step = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[event.key]
    let next: number | null = null

    if (step !== undefined) next = Math.min(listings.length - 1, Math.max(0, index + step))
    else if (event.key === 'Home') next = 0
    else if (event.key === 'End') next = listings.length - 1
    else if ((event.key === 'Enter' || event.key === ' ') && current !== null) {
      event.preventDefault()
      onSelect(current)
      return
    }

    if (next === null) return

    event.preventDefault()
    const target = listings[next]
    if (target === undefined) return

    setFocused(target.listing_id)
    rail.current?.querySelector<HTMLElement>(`[data-listing="${CSS.escape(target.listing_id)}"]`)?.focus()
  }

  return (
    <div
      ref={rail}
      className="cal-rail"
      role="listbox"
      aria-label="Listings"
      aria-orientation="vertical"
      onKeyDown={onKeyDown}
      onBlur={(event) => {
        if (!event.currentTarget.contains(event.relatedTarget)) setFocused(null)
      }}
    >
      {listings.map((listing) => {
        const name = railName(listing)
        const isSelected = listing.listing_id === selected

        return (
          <button
            key={listing.listing_id}
            type="button"
            role="option"
            aria-selected={isSelected}
            tabIndex={listing.listing_id === current ? 0 : -1}
            data-listing={listing.listing_id}
            className={`cal-rail__item${isSelected ? ' cal-rail__item--selected' : ''}`}
            title={listing.listing_status !== 'published' ? `${name} · not on sale (${listing.listing_status})` : name}
            onFocus={() => setFocused(listing.listing_id)}
            onClick={() => onSelect(listing.listing_id)}
          >
            <Thumbnail listing={listing} name={name} />
            <span className="sr-only">{name}</span>
          </button>
        )
      })}
    </div>
  )
}

function Thumbnail({ listing, name }: { listing: CalendarRailListing; name: string }) {
  const [failed, setFailed] = useState(false)

  if (listing.photo_url === null || failed) {
    return (
      <span className="cal-rail__initials" aria-hidden="true">
        {initials(listing.property_name ?? name)}
      </span>
    )
  }

  return (
    <img
      className="cal-rail__photo"
      src={listing.photo_url}
      alt=""
      loading="lazy"
      decoding="async"
      onError={() => setFailed(true)}
    />
  )
}
