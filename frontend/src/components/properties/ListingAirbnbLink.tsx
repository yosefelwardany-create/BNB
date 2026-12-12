import { useState } from 'react'
import { Copy, Pencil } from 'lucide-react'
import type { AirbnbBookingLink } from '@/api/inboxTools'
import { AirbnbLinkEditor } from '@/components/AirbnbLinkEditor'
import { LinkSource } from '@/components/inbox/BookingLinkTools'
import { copyText } from '@/lib/clipboard'
import { toast } from '@/lib/toast'

/**
 * A listing's Airbnb booking link on the property's listings: a chip that
 * copies it, where it came from, and the field to change it for whoever may
 * change the property. Without one it says so, and offers to add it.
 */
export function ListingAirbnbLink({ listingId, link }: { listingId: string; link: AirbnbBookingLink | undefined }) {
  const [editing, setEditing] = useState(false)

  if (link === undefined) return null

  if (editing) {
    return (
      <div className="listing-airbnb-link listing-airbnb-link--editing">
        <AirbnbLinkEditor listingId={listingId} initial={link.custom_url} autoFocus onDone={() => setEditing(false)} />
      </div>
    )
  }

  return (
    <div className="listing-airbnb-link">
      {link.url !== null ? (
        <>
          <button
            type="button"
            className="listing-airbnb-link__chip"
            title={link.url}
            aria-label="Copy the Airbnb booking link"
            onClick={() => {
              const url = link.url ?? ''
              void copyText(url).then((copied) =>
                copied
                  ? toast('Copied', { body: 'The Airbnb booking link is on your clipboard.' })
                  : toast('Could not copy', { body: url, tone: 'error' }),
              )
            }}
          >
            <Copy size={12} aria-hidden /> Airbnb link
          </button>
          <LinkSource link={link} />
          {link.can_edit === true && (
            <button type="button" className="btn btn--ghost btn--sm" aria-label="Edit the Airbnb booking link" onClick={() => setEditing(true)}>
              <Pencil size={12} aria-hidden />
            </button>
          )}
        </>
      ) : link.can_edit === true ? (
        <button type="button" className="btn btn--ghost btn--sm listing-airbnb-link__add" onClick={() => setEditing(true)}>
          No Airbnb link yet — add one
        </button>
      ) : (
        <span className="small faint">No Airbnb link yet</span>
      )}
    </div>
  )
}
