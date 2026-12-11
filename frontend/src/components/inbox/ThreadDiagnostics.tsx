import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Bot, DoorOpen } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { AgentPauseState, Listing, Paginated } from '@/api/types'
import { toast } from '@/lib/toast'
import { formatMoment } from '@/lib/datetime'

/** What GET conversations/{id}/bot-status answers. */
export interface BotStatus {
  state: 'answered' | 'answering' | 'held' | 'failed' | 'blocked' | 'waiting' | 'nothing_to_answer'
  code: string
  reason: string
  message_id: string | null
  message_at: string | null
  /** Whether the agent is paused for this guest, said beside whatever stopped it. */
  pause?: AgentPauseState | null
}

/**
 * A conversation the channel could not put on a room: it sits on its
 * property, the bot leaves it alone, and a person chooses the room.
 */
export function RoomChooser({
  conversationId,
  propertyId,
  reason,
  canChoose,
}: {
  conversationId: string
  propertyId: string | null
  reason: string | null
  canChoose: boolean
}) {
  const queryClient = useQueryClient()
  const [listingId, setListingId] = useState('')
  const rooms = useQuery({
    queryKey: ['listings', { property_id: propertyId, for: 'room-chooser' }],
    queryFn: () => api.get<Paginated<Listing>>('listings', { property_id: propertyId ?? '', per_page: 100 }),
    enabled: propertyId !== null && canChoose,
  })

  const choose = useMutation({
    mutationFn: () => api.post(`conversations/${conversationId}/room`, { listing_id: listingId }),
    onSuccess: async () => {
      toast('Room chosen.')
      await queryClient.invalidateQueries({ queryKey: ['conversation', conversationId] })
      await queryClient.invalidateQueries({ queryKey: ['conversations'] })
    },
    onError: (error) => toast(error instanceof ApiError ? error.message : 'The room could not be saved.', { tone: 'error' }),
  })

  return (
    <div className="notice notice--warning inbox__handoff" role="status" aria-label="Choose the room">
      <DoorOpen size={16} aria-hidden />
      <div>
        <strong>Which room is this about?</strong>
        <div className="small">
          {reason ?? 'The channel did not say which room this guest is asking about.'} The bot does not answer
          until a room is chosen.
        </div>
      </div>
      {canChoose && (
        <div className="row">
          <label className="sr-only" htmlFor={`room-${conversationId}`}>
            Room
          </label>
          <select
            id={`room-${conversationId}`}
            className="input"
            value={listingId}
            onChange={(event) => setListingId(event.target.value)}
          >
            <option value="">Choose a room…</option>
            {(rooms.data?.data ?? []).map((room) => (
              <option key={room.id} value={room.id}>
                {room.name}
              </option>
            ))}
          </select>
          <button
            type="button"
            className="btn btn--sm"
            disabled={listingId === '' || choose.isPending}
            onClick={() => choose.mutate()}
          >
            Save room
          </button>
        </div>
      )}
    </div>
  )
}

/**
 * "Why did the bot not answer?" Asked on demand, answered in one sentence:
 * the first thing that stopped it, or what it did.
 */
export function BotStatusButton({
  conversationId,
  timeZone,
}: {
  conversationId: string
  timeZone: string | null
}) {
  const [open, setOpen] = useState(false)
  const status = useQuery({
    queryKey: ['conversation', conversationId, 'bot-status'],
    queryFn: () => api.get<{ data: BotStatus }>(`conversations/${conversationId}/bot-status`),
    enabled: open,
  })
  const result = status.data?.data

  return (
    <div className="inbox__bot-status">
      <button
        type="button"
        className="btn btn--ghost btn--sm"
        aria-expanded={open}
        onClick={() => {
          setOpen(!open)
          if (open) return
          void status.refetch()
        }}
      >
        <Bot size={14} aria-hidden /> Why no bot reply?
      </button>
      {open && (
        <div className="small inbox__bot-status-answer" role="status" aria-label="Bot status">
          {status.isLoading && 'Checking…'}
          {status.error !== null && 'This could not be checked just now.'}
          {result !== undefined && (
            <>
              <span>{result.reason}</span>
              {result.message_at !== null && (
                <span className="faint">
                  {' '}
                  (guest&apos;s message {formatMoment(result.message_at, { timeZone })})
                </span>
              )}
              <PauseNote status={result} timeZone={timeZone} />
            </>
          )}
        </div>
      )}
    </div>
  )
}

/**
 * The pause, where the answer above is about something else: paused too (so
 * the next reply would be held as well), or let back in by a person.
 */
function PauseNote({ status, timeZone }: { status: BotStatus; timeZone: string | null }) {
  const pause = status.pause
  if (pause == null || status.code === 'paused') return null

  if (pause.paused && pause.reasons[0] !== undefined) {
    return <span className="inbox__bot-status-pause"> It is also paused for this guest: {pause.reasons[0].text}</span>
  }

  if (!pause.paused && pause.resumed !== null) {
    return (
      <span className="faint">
        {' '}
        {pause.resumed.by ?? 'A person'} let it answer this guest again, {formatMoment(pause.resumed.at, { timeZone })}.
      </span>
    )
  }

  return null
}
