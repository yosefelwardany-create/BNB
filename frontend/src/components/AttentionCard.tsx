import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { LifeBuoy } from 'lucide-react'
import { api } from '@/api/client'
import type { AttentionItem, InboxSummary } from '@/api/types'
import { Chip } from '@/components/Chip'
import { QueryState } from '@/components/QueryState'
import { formatMoment, formatWaiting } from '@/lib/datetime'

const COLOURS: Record<AttentionItem['kind'], 'rose' | 'amber' | 'sky' | 'slate'> = {
  failed: 'rose',
  held: 'amber',
  handed_over: 'amber',
  needs_room: 'sky',
  money_claim: 'rose',
  complaint: 'rose',
}

/**
 * Stopped by bots, or needing a person now: what the bot handed over (held,
 * could not send, could not tell the room) and money claims and complaints
 * nobody has answered. Longest waiting first. Polled with the inbox badge.
 */
export function AttentionCard() {
  const summary = useQuery({
    queryKey: ['conversations', 'summary'],
    queryFn: () => api.get<{ data: InboxSummary }>('conversations/summary'),
    refetchInterval: 60_000,
  })
  const list = useQuery({
    queryKey: ['conversations', 'attention'],
    queryFn: () => api.get<{ data: AttentionItem[] }>('conversations/attention'),
    refetchInterval: 60_000,
  })
  const items = list.data?.data ?? []
  const count = summary.data?.data.attention ?? items.length

  return (
    <section className={`card attention${count > 0 ? ' attention--waiting' : ''}`} aria-labelledby="attention-title" style={{ marginBottom: 18 }}>
      <div className="card__header">
        <h2 id="attention-title" className="row">
          <LifeBuoy size={18} aria-hidden /> Stopped by bots: needs staff now
          <span className="attention__count" aria-label={`${count} waiting`}>
            {count}
          </span>
        </h2>
        <Link to="/inbox?filter=needs_help" className="small">
          Needs help in the inbox
        </Link>
      </div>
      <QueryState isLoading={list.isLoading} error={list.error}>
        {items.length === 0 ? (
          <div className="empty">
            <div className="empty__title">Nothing is waiting on staff</div>
            <p className="small">The bots have not handed anything over, and no claim or complaint is unanswered.</p>
          </div>
        ) : (
          <ul className="attention__list">
            {items.map((item) => (
              <li key={item.id} className="attention__item">
                <Link to={`/inbox?conversation=${item.id}`} className="attention__link">
                  <span className="attention__who">
                    <span className="strong">{item.guest ?? 'Guest'}</span>
                    {item.property !== null && <span className="small faint"> · {item.property}</span>}
                  </span>
                  <Chip label={item.label} colour={COLOURS[item.kind]} />
                  {item.reason !== null && <span className="small attention__reason">{item.reason}</span>}
                  <span
                    className="small faint attention__wait"
                    title={item.waiting_since === null ? undefined : `Since ${formatMoment(item.waiting_since)}`}
                  >
                    Waiting {formatWaiting(item.minutes_waiting)}
                  </span>
                </Link>
              </li>
            ))}
          </ul>
        )}
      </QueryState>
    </section>
  )
}
