import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ExternalLink, ImageOff, Play, ShieldAlert, Wrench } from 'lucide-react'
import { ApiError } from '@/api/client'
import {
  AIRBNB_RESOLUTION_CENTER,
  createDamageClaim,
  createMaintenanceTicket,
  refreshSchedule,
  type ClaimResponse,
  type TicketResponse,
  type TurnoverDetail,
  type TurnoverMedia,
} from '@/api/turnoverSchedule'
import type { MessageAttachment } from '@/api/types'
import { Lightbox } from '@/components/inbox/MessageAttachments'
import { ConfirmDialog } from '@/components/turnovers/host/ConfirmDialog'
import { useAttachmentBlob, useInView } from '@/lib/attachments'
import { formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'

const STAGES: Record<string, string> = {
  before: 'Before',
  after: 'After',
  damage: 'Damage',
  issue: 'Issue',
  supplies: 'Supplies',
  left_behind: 'Left behind',
  ready: 'Ready',
}

function nameOf(media: TurnoverMedia): string {
  const stage = media.stage === null ? null : (STAGES[media.stage] ?? media.stage)

  return media.caption ?? media.checklist_item_label ?? (stage !== null ? `${stage} ${media.media_type}` : media.media_type === 'video' ? 'Video' : 'Photo')
}

/** The shape the shared lightbox reads. */
function asPicture(media: TurnoverMedia): MessageAttachment {
  return {
    id: media.id,
    message_id: null,
    kind: 'image',
    name: nameOf(media),
    mime_type: media.mime_type,
    size: media.size_bytes,
    source: 'upload',
    href: media.href,
    thumbnail_href: null,
    failure_reason: null,
  }
}

type Confirming = { kind: 'ticket' | 'claim'; media: TurnoverMedia } | null

/**
 * What the cleaner photographed or filmed: thumbnails that open full size,
 * videos that play in place, and for each one what a host can make of it.
 */
export function MediaGallery({ turnover }: { turnover: TurnoverDetail }) {
  const queryClient = useQueryClient()
  const [open, setOpen] = useState<number | null>(null)
  const [confirming, setConfirming] = useState<Confirming>(null)
  const [tickets, setTickets] = useState<Record<string, TicketResponse['data']['ticket']>>({})
  const [claims, setClaims] = useState<Record<string, ClaimResponse['data']['claim']>>({})

  const pictures = turnover.media.filter((media) => media.media_type === 'image')
  const reservation = turnover.reservation

  const ticket = useMutation({
    mutationFn: (media: TurnoverMedia) => createMaintenanceTicket(media.id),
    onSuccess: (result, media) => {
      setTickets((all) => ({ ...all, [media.id]: result.data.ticket }))
      setConfirming(null)
      toast(result.created ? 'Maintenance ticket created' : 'This already has a ticket', {
        body: `${result.data.ticket.reference}: ${result.data.ticket.title}`,
      })
      void refreshSchedule(queryClient)
    },
    onError: (error) => toast('No ticket was created', { tone: 'error', body: error instanceof ApiError ? error.message : undefined }),
  })

  const claim = useMutation({
    mutationFn: (media: TurnoverMedia) => createDamageClaim(media.id),
    onSuccess: (result, media) => {
      setClaims((all) => ({ ...all, [media.id]: result.data.claim }))
      setConfirming(null)
      toast(result.created ? 'Damage claim recorded' : 'This already has a damage claim', {
        body: 'Pending, with no amount yet. Nothing was charged or sent to the guest.',
      })
      void refreshSchedule(queryClient)
    },
    onError: (error) => toast('No claim was recorded', { tone: 'error', body: error instanceof ApiError ? error.message : undefined }),
  })

  if (turnover.media.length === 0) {
    return <p className="small muted th-empty-line">No photos or videos yet.</p>
  }

  const code = reservation?.confirmation_code ?? null
  const bookingLink = code === null ? '/reservations' : `/reservations?search=${encodeURIComponent(code)}`

  return (
    <>
      <ul className="th-gallery">
        {turnover.media.map((media) => {
          const madeTicket = tickets[media.id] ?? media.maintenance_ticket
          const madeClaim = claims[media.id] ?? media.damage_claim

          return (
            <li key={media.id} className="th-gallery__item">
              {media.media_type === 'video' ? (
                <VideoTile media={media} />
              ) : (
                <ImageTile media={media} onOpen={() => setOpen(pictures.findIndex((each) => each.id === media.id))} />
              )}
              <div className="th-gallery__meta small">
                <span className="th-gallery__name">{nameOf(media)}</span>
                <span className="muted">
                  {media.stage !== null && `${STAGES[media.stage] ?? media.stage} · `}
                  {media.uploaded_by ?? 'Cleaner'}
                  {media.created_at !== null && ` · ${formatMoment(media.created_at, { timeZone: turnover.timezone })}`}
                </span>
              </div>
              <div className="th-gallery__actions">
                {madeTicket !== null && madeTicket !== undefined ? (
                  <Link className="th-result" to="/operations">
                    <Wrench size={13} aria-hidden /> Ticket {madeTicket.reference}
                  </Link>
                ) : (
                  turnover.can.create_ticket && (
                    <button type="button" className="btn btn--sm" onClick={() => setConfirming({ kind: 'ticket', media })}>
                      <Wrench size={14} aria-hidden /> Create maintenance ticket
                    </button>
                  )
                )}
                {madeClaim !== null && madeClaim !== undefined ? (
                  <>
                    <Link className="th-result" to={bookingLink}>
                      <ShieldAlert size={13} aria-hidden /> Damage claim{code !== null && ` on ${code}`}
                    </Link>
                    {reservation?.is_airbnb === true && (
                      <a className="th-result" href={claims[media.id]?.resolution_center_url ?? AIRBNB_RESOLUTION_CENTER} target="_blank" rel="noreferrer">
                        File it with Airbnb <ExternalLink size={12} aria-hidden />
                      </a>
                    )}
                  </>
                ) : (
                  turnover.can.create_claim && (
                    <button type="button" className="btn btn--sm" onClick={() => setConfirming({ kind: 'claim', media })}>
                      <ShieldAlert size={14} aria-hidden /> Create damage claim
                    </button>
                  )
                )}
              </div>
            </li>
          )
        })}
      </ul>

      {reservation === null && turnover.can.create_ticket && (
        <p className="small muted">This clean is not tied to a booking, so a damage claim cannot be recorded from it.</p>
      )}

      {open !== null && open >= 0 && (
        <Lightbox pictures={pictures.map(asPicture)} index={open} onMove={setOpen} onClose={() => setOpen(null)} />
      )}

      {confirming?.kind === 'ticket' && (
        <ConfirmDialog
          title="Create a maintenance ticket?"
          confirmLabel="Create ticket"
          busy={ticket.isPending}
          onConfirm={() => ticket.mutate(confirming.media)}
          onCancel={() => setConfirming(null)}
        >
          <p>
            A maintenance task for {turnover.property.name}, titled from “{nameOf(confirming.media)}”, with this{' '}
            {confirming.media.media_type === 'video' ? 'video' : 'photo'} attached and a link back to {turnover.reference}.
          </p>
          <p className="small muted">Asking twice gives you the same ticket.</p>
        </ConfirmDialog>
      )}

      {confirming?.kind === 'claim' && (
        <ConfirmDialog
          title="Record a damage claim?"
          confirmLabel="Record claim"
          busy={claim.isPending}
          onConfirm={() => claim.mutate(confirming.media)}
          onCancel={() => setConfirming(null)}
        >
          <p>
            A pending damage claim on booking {code ?? 'for this stay'}, with no amount yet, and this{' '}
            {confirming.media.media_type === 'video' ? 'video' : 'photo'} as its evidence. You fill in the amount on the
            booking.
          </p>
          <p className="small">Nothing is charged, and nothing is sent to the guest or the channel.</p>
          {reservation?.is_airbnb === true && (
            <p className="notice notice--info small">
              This is an Airbnb booking. Habitat cannot file a claim with Airbnb: the claim is kept here for your records,
              and you file it yourself in Airbnb’s Resolution Center.
            </p>
          )}
        </ConfirmDialog>
      )}

    </>
  )
}

function ImageTile({ media, onOpen }: { media: TurnoverMedia; onOpen: () => void }) {
  const [ref, seen] = useInView<HTMLButtonElement>()
  const picture = useAttachmentBlob(media.url === null ? media.href : null, seen)
  const src = media.url ?? (picture.status === 'ready' ? picture.url : null)

  return (
    <button ref={ref} type="button" className="th-gallery__thumb" onClick={onOpen} aria-label={`Open ${nameOf(media)}`}>
      {src !== null ? (
        <img src={src} alt="" loading="lazy" />
      ) : picture.status === 'failed' ? (
        <span className="th-gallery__fallback">
          <ImageOff size={20} aria-hidden />
        </span>
      ) : (
        <span className="skeleton th-gallery__fallback" aria-hidden />
      )}
    </button>
  )
}

/**
 * A video plays in place. Where the storage gives a direct link it streams;
 * otherwise it is fetched through the API when asked for, not before.
 */
function VideoTile({ media }: { media: TurnoverMedia }) {
  const [wanted, setWanted] = useState(false)
  const blob = useAttachmentBlob(media.url === null ? media.href : null, wanted)
  const src = media.url ?? (blob.status === 'ready' ? blob.url : null)

  if (src !== null) {
    return (
      <video className="th-gallery__video" controls preload="metadata" src={src} aria-label={nameOf(media)}>
        Your browser cannot play this video.
      </video>
    )
  }

  return (
    <button type="button" className="th-gallery__thumb th-gallery__thumb--video" onClick={() => setWanted(true)} aria-label={`Play ${nameOf(media)}`}>
      {blob.status === 'failed' ? (
        <span className="th-gallery__fallback small">{blob.message}</span>
      ) : (
        <span className="th-gallery__fallback">
          {wanted ? <span className="small">Loading…</span> : <Play size={22} aria-hidden />}
          {media.duration_seconds !== null && !wanted && (
            <span className="th-gallery__duration">
              {Math.floor(media.duration_seconds / 60)}:{String(media.duration_seconds % 60).padStart(2, '0')}
            </span>
          )}
        </span>
      )}
    </button>
  )
}
