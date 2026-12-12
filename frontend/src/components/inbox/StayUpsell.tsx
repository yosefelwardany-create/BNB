import { useId, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Gift } from 'lucide-react'
import { ApiError } from '@/api/client'
import { NewBadge } from '@/components/NewBadge'
import { saveGapNightDiscount, stayUpsellsQuery, type StayOffer } from '@/api/guestContext'
import { formatDayShort } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'
import { toast } from '@/lib/toast'

/**
 * Small offers for the guest's own stay: an extra night in a one- or
 * two-night gap next to the stay (priced by Habitat's pricing, less the
 * property's gap-night discount, never below its minimum nightly price), a
 * late checkout when nobody arrives that day, an early check-in when nobody
 * leaves.
 *
 * One click puts a friendly offer in the reply; it is never sent from here,
 * and the booking does not change until a person changes it. Nothing shows
 * when there is nothing to offer (a past or cancelled stay, a history
 * thread, nothing free).
 *
 * Two places, neither costing the conversation height: one chip in the
 * composer's tools while the guest sidebar is closed (its words show only
 * where the composer is wide; elsewhere the gift icon, with the offer in its
 * tooltip), and every offer, with the property's discount, in the sidebar.
 */

function draft(offer: StayOffer, onInsert: (text: string) => void) {
  onInsert(offer.text)
  if (offer.needs_price) {
    toast('Fill in the price', { body: 'No matching extra is set up for this property, so the offer says [price] where the price goes.' })
  }
}

/** "Offer extra night · 19 Dec · €112.00", "Offer late checkout · €25.00". */
function offerLabel(offer: StayOffer): string {
  if (offer.kind === 'extra_night') {
    const day = formatDayShort(offer.dates[0])
    return offer.nights === 1
      ? `Offer extra night · ${day} · ${formatMoney(offer.price)}`
      : `Offer ${offer.nights} extra nights · from ${day} · ${formatMoney(offer.price)}`
  }

  const name = offer.kind === 'late_checkout' ? 'Offer late checkout' : 'Offer early check-in'

  return offer.price === null ? name : `${name} · ${formatMoney(offer.price)}`
}

/** The composer's chip: the best offer, drafted in one click. */
export function StayUpsellButton({
  conversationId,
  language,
  onInsert,
}: {
  conversationId: string
  /** The guest's language where the chat is translated, else English. */
  language: string
  onInsert: (text: string) => void
}) {
  const upsells = useQuery(stayUpsellsQuery(conversationId, language))
  const best = upsells.data?.data.offers[0]
  if (best === undefined) return null
  const label = offerLabel(best)

  return (
    <span className="stay-upsell">
      <button
        type="button"
        className="btn btn--sm btn--ghost stay-upsell__chip"
        title={`${label}: put the offer in the reply (nothing is sent)`}
        aria-label={`${label}: put the offer in the reply`}
        onClick={() => draft(best, onInsert)}
      >
        <Gift size={14} aria-hidden /> <span className="composer-tool__text stay-upsell__text">{label}</span>
        <NewBadge feature="stay-offers" />
      </button>
    </span>
  )
}

/** The sidebar's section: every offer for the stay, and the property's discount. */
export function StayOffers({
  conversationId,
  language,
  onInsert,
}: {
  conversationId: string
  language: string
  /** Fills the composer; absent for someone who cannot write to the guest. */
  onInsert: ((text: string) => void) | null
}) {
  const upsells = useQuery(stayUpsellsQuery(conversationId, language))
  const data = upsells.data?.data
  if (data === undefined || data.offers.length === 0) return null

  return (
    <section className="guest-sidebar__section stay-offers" aria-label="Offers for this stay">
      <div className="small strong guest-sidebar__label">
        <Gift size={13} aria-hidden /> Offers for this stay
      </div>
      <ul className="stay-offers__list">
        {data.offers.map((offer) => (
          <li key={offer.kind + ('side' in offer ? offer.side : '')}>
            {onInsert !== null ? (
              <button
                type="button"
                className="btn btn--sm btn--ghost stay-offers__offer"
                title="Put the offer in the reply (nothing is sent)"
                onClick={() => draft(offer, onInsert)}
              >
                {offerLabel(offer)}
              </button>
            ) : (
              <span className="small">{offerLabel(offer)}</span>
            )}
            <div className="small faint">{offer.price_note}</div>
          </li>
        ))}
      </ul>
      <p className="small faint">Puts the offer in the reply. Nothing is sent, and the booking changes only when you change it.</p>
      {data.can_change_discount && data.property_id !== null && (
        <DiscountSetting
          key={`${data.property_id}:${data.discount_percent}`}
          propertyId={data.property_id}
          current={data.discount_percent}
          conversationId={conversationId}
        />
      )}
    </section>
  )
}

function DiscountSetting({ propertyId, current, conversationId }: { propertyId: string; current: number; conversationId: string }) {
  const [value, setValue] = useState(String(current))
  const id = useId()
  const queryClient = useQueryClient()
  const save = useMutation({
    mutationFn: () => saveGapNightDiscount(propertyId, Number(value)),
    onSuccess: () => {
      toast('Gap-night discount saved')
      void queryClient.invalidateQueries({ queryKey: ['stay-upsells', conversationId] })
    },
  })
  const parsed = Number(value)
  const valid = value.trim() !== '' && Number.isInteger(parsed) && parsed >= 0 && parsed <= 50

  return (
    <form
      className="stay-offers__discount"
      onSubmit={(event) => {
        event.preventDefault()
        if (valid) save.mutate()
      }}
    >
      <label htmlFor={id} className="small">
        Gap-night discount for this property (%)
      </label>
      <div className="row">
        <input id={id} type="number" min={0} max={50} step={1} value={value} onChange={(event) => setValue(event.target.value)} />
        <button type="submit" className="btn btn--sm" disabled={!valid || save.isPending || parsed === current}>
          {save.isPending ? 'Saving…' : 'Save'}
        </button>
      </div>
      <p className="small faint">Never below the property's minimum nightly price.</p>
      {save.isError && (
        <p className="small stay-offers__error" role="alert">
          {save.error instanceof ApiError ? save.error.message : 'The discount could not be saved.'}
        </p>
      )}
    </form>
  )
}
