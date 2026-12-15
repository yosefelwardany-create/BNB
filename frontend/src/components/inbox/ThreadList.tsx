import { memo, useCallback, useRef } from 'react'
import { UnitColorDot } from '@/components/UnitColorDot'
import { useVirtualizer } from '@tanstack/react-virtual'
import { BedDouble } from 'lucide-react'
import type { Conversation } from '@/api/types'
import { AgentFace, ANSWERING } from './AgentOnDuty'
import { Chip } from '@/components/Chip'
import { ListSkeleton, QueryState } from '@/components/QueryState'
import { channelLabel } from '@/lib/channelLabel'
import { formatCompact } from '@/lib/datetime'
import { observeRectOrAssume } from '@/lib/virtual'
import { channelChipColour, ENQUIRIES, TOPIC_COLOURS } from './topics'
import { AttentionPills } from './AttentionPills'
import { NewBadge } from '@/components/NewBadge'

/**
 * A row's height before it is measured: a title, where the guest is and who
 * answers them, a preview, a line of chips.
 */
const ROW_ESTIMATE = 112

interface ThreadListProps {
  conversations: Conversation[]
  activeId: string | null
  onSelect: (id: string) => void
  isLoading: boolean
  error: unknown
  /** The search being shown, for the empty state. */
  term: string
  total: number | undefined
  hasNextPage: boolean
  isFetchingNextPage: boolean
  fetchNextPage: () => Promise<unknown>
}

/**
 * The inbox's list of threads, down the left.
 *
 * Only the rows in view are drawn, and each row redraws only when its own
 * thread changes or it becomes (or stops being) the open one. The page around
 * it holds the reply being typed, the thread and its dialogs; none of that
 * reaches here, so typing a reply no longer redraws a few hundred rows a
 * keystroke, and a poll that changes one thread redraws one row.
 */
export const ThreadList = memo(function ThreadList({
  conversations,
  activeId,
  onSelect,
  isLoading,
  error,
  term,
  total,
  hasNextPage,
  isFetchingNextPage,
  fetchNextPage,
}: ThreadListProps) {
  const scroller = useRef<HTMLElement>(null)

  const virtualizer = useVirtualizer({
    count: conversations.length,
    getScrollElement: () => scroller.current,
    estimateSize: () => ROW_ESTIMATE,
    // A measured height stays with its thread when the list above it changes.
    getItemKey: useCallback((index: number) => conversations[index]?.id ?? index, [conversations]),
    overscan: 6,
    observeElementRect: observeRectOrAssume,
  })

  return (
    <aside ref={scroller} className="inbox__list card">
      <QueryState
        isLoading={isLoading}
        error={error}
        isEmpty={conversations.length === 0}
        emptyTitle={term !== '' ? 'No match' : 'Nothing here'}
        emptyBody={term !== '' ? `No conversation matches “${term}”.` : 'No conversations match this filter.'}
        skeleton={<ListSkeleton rows={6} />}
      >
        <div className="inbox__rows" style={{ height: virtualizer.getTotalSize() }}>
          {virtualizer.getVirtualItems().map((row) => {
            const item = conversations[row.index]
            if (item === undefined) return null

            return (
              <div
                key={row.key}
                ref={virtualizer.measureElement}
                data-index={row.index}
                className="inbox__row"
                style={{ transform: `translateY(${row.start}px)` }}
              >
                <ThreadRow conversation={item} active={item.id === activeId} first={row.index === 0} onSelect={onSelect} />
              </div>
            )
          })}
        </div>

        {hasNextPage && (
          <button
            type="button"
            className="btn btn--sm btn--ghost inbox__more"
            onClick={() => void fetchNextPage()}
            disabled={isFetchingNextPage}
          >
            {isFetchingNextPage ? 'Loading…' : `Show more (${conversations.length} of ${total ?? '…'})`}
          </button>
        )}
      </QueryState>
    </aside>
  )
})

const ThreadRow = memo(function ThreadRow({
  conversation: item,
  active,
  first = false,
  onSelect,
}: {
  conversation: Conversation
  active: boolean
  /** The top row carries the "New" label for the room and agent line; one is enough. */
  first?: boolean
  onSelect: (id: string) => void
}) {
  return (
    <button
      type="button"
      className={active ? 'inbox__item inbox__item--active' : 'inbox__item'}
      onClick={() => onSelect(item.id)}
    >
      <div className="row row--between">
        <span className="strong truncate">{item.title}</span>
        <span className="row">
          {item.unread_count > 0 && <span className="chip chip--indigo">{item.unread_count}</span>}
          {item.last_message_at !== null && (
            <time className="small faint inbox__when" dateTime={item.last_message_at}>
              {formatCompact(item.last_message_at, { timeZone: item.property?.timezone })}
            </time>
          )}
        </span>
      </div>

      <RoomAndAgent conversation={item} labelled={first} />

      {/* The guest's latest words in the account's language, when they were translated. */}
      {item.last_message_translation != null ? (
        <div
          className="small faint truncate"
          title={`Translated from ${item.last_message_translation.source_language_name ?? 'another language'}`}
        >
          {item.last_message_translation.text}
        </div>
      ) : (
        <div className="small faint truncate">{item.last_message_preview ?? '—'}</div>
      )}

      <div className="row mt-1 wrap">
        {item.channel !== null && (
          <Chip
            label={channelLabel(item.source_channel ?? item.channel)}
            colour={channelChipColour(item.source_channel ?? item.channel)}
          />
        )}

        {/* In the "Needs attention" queue: why, most urgent first, in place
            of the chips that would say the same again. */}
        <AttentionPills reasons={item.attention_reasons} timeZone={item.property?.timezone} />

        {item.needs_human != null && !hasReason(item, 'needs_help') && <Chip label="Needs help" colour="rose" />}

        {/* What the thread is about; the reason is on the thread. */}
        {(item.topics ?? [])
          .filter((topic) => !hasReason(item, topic.key))
          .map((topic) => (
            <Chip key={topic.key} label={topic.label} colour={TOPIC_COLOURS[topic.key] ?? 'slate'} />
          ))}

        {/* An inquiry or pre-approval: a guest asking, not booked. */}
        {item.reservation != null && ENQUIRIES.includes(item.reservation.status) && (
          <Chip label={item.reservation.status_label} colour="sky" />
        )}

        {/* How long a guest has been waiting, stated rather than
            left to be worked out from a timestamp. */}
        {item.is_awaiting_reply && item.minutes_waiting !== null && !hasReason(item, 'waiting') && (
          <Chip
            label={`Waiting ${formatWait(item.minutes_waiting)}`}
            colour={item.minutes_waiting > 240 ? 'rose' : 'amber'}
          />
        )}
      </div>
    </button>
  )
})

function hasReason(item: Conversation, key: string): boolean {
  return (item.attention_reasons ?? []).some((reason) => reason.key === key)
}

/**
 * Which room the guest is booked in (else the property) and the property's
 * agent, by face and name: one line, the room giving way first on a phone.
 */
function RoomAndAgent({ conversation, labelled }: { conversation: Conversation; labelled: boolean }) {
  const { room, agent } = conversation
  if (room == null && agent == null) return null

  return (
    <div className="inbox-where small">
      {room != null && (
        <span className="inbox-where__room" title={room.kind === 'listing' ? `Room: ${room.name}` : `Property: ${room.name}`}>
          <BedDouble size={12} aria-hidden className="inbox-where__icon" />
          <UnitColorDot propertyId={conversation.property_id} listingId={conversation.listing_id} size={8} />
          <span className="truncate">{room.name}</span>
        </span>
      )}
      {agent != null && (
        <span
          className={agent.enabled ? 'inbox-where__agent' : 'inbox-where__agent inbox-where__agent--off'}
          title={agentTitle(conversation)}
        >
          {/* Glowing while it answers this guest on its own. */}
          <AgentFace agent={agent} active={conversation.agent_active === true} />
          <span className="truncate">{agent.name}</span>
          {!agent.enabled && <span className="sr-only"> (switched off)</span>}
          {conversation.agent_active === true && <span className="sr-only"> · {ANSWERING}</span>}
        </span>
      )}
      {labelled && <NewBadge feature="inbox-row-room-agent" />}
    </div>
  )
}

/** The agent's tooltip on a row: answering, else why not, else who it is. */
function agentTitle({ agent, agent_active: active, agent_state_reason: reason }: Conversation): string {
  if (agent == null) return ''
  if (!agent.enabled) return `${agent.name} is switched off for this property`
  if (active === true) return ANSWERING

  return reason != null && reason !== '' ? `${agent.name}: ${reason}` : `Answered by ${agent.name}`
}

function formatWait(minutes: number): string {
  if (minutes < 60) return `${Math.round(minutes)}m`
  if (minutes < 60 * 24) return `${Math.round(minutes / 60)}h`

  return `${Math.round(minutes / (60 * 24))}d`
}
