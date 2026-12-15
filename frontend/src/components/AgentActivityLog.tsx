import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { GraduationCap, History, ShieldAlert } from 'lucide-react'
import { api } from '@/api/client'
import type { AgentActivity } from '@/api/types'
import { AgentSentMessages } from '@/components/AgentSentMessages'
import { Chip } from '@/components/Chip'
import { useAuth } from '@/lib/auth'
import { formatMoment } from '@/lib/datetime'

/**
 * What this property's agent has actually done.
 *
 * The question it exists to answer is not "is it working" but "did anything go
 * out without a person reading it", so that count is stated at the top rather
 * than left to be counted off the rows. Everything else is secondary: an
 * operator reading this at speed should be able to stop reading as soon as that
 * number is zero.
 *
 * Nothing here is editable. An activity row is what happened.
 */
const KINDS: Record<
  AgentActivity['kind'],
  { label: string; colour: 'emerald' | 'amber' | 'rose' | 'slate' | 'indigo' }
> = {
  asked: { label: 'Asked', colour: 'slate' },
  answered: { label: 'Answered', colour: 'emerald' },
  drafted: { label: 'Drafted', colour: 'slate' },
  held: { label: 'Held for a person', colour: 'amber' },
  acted: { label: 'Acted', colour: 'emerald' },
  failed: { label: 'No answer', colour: 'rose' },
  expired: { label: 'Timed out', colour: 'slate' },
  // A person answered a guest it handed over, and it kept how.
  learned_from_reply: { label: 'Learned from a reply', colour: 'indigo' },
}

export function AgentActivityLog({ propertyId }: { propertyId: string }) {
  const { can } = useAuth()
  const activity = useQuery({
    queryKey: ['agent-activity', propertyId],
    queryFn: () =>
      api.get<{ data: AgentActivity[]; meta: { autonomous_count: number } }>(
        `properties/${propertyId}/agent/activity`,
      ),
  })

  const rows = activity.data?.data ?? []
  const autonomous = activity.data?.meta.autonomous_count ?? 0

  return (
    <section className="card mb-3">
      <header className="card__header row row--between">
        <h2>
          <History size={16} aria-hidden /> What the agent did
        </h2>
        {rows.length > 0 && (
          <span className="small faint">
            {autonomous === 0
              ? 'Nothing went out unread'
              : `${autonomous} went out without a person reading it`}
          </span>
        )}
      </header>

      <div className="card__body stack">
        {/* It quotes guests, so it is for those who may read the inbox. */}
        {can('messages.view') && (
          <>
            <AgentSentMessages propertyId={propertyId} />
            <h3 className="small">Everything it did</h3>
          </>
        )}

        {rows.length === 0 ? (
          <p className="small muted">
            Nothing yet. Every question put to this agent and every answer it gives is recorded
            here, including the ones nobody was watching.
          </p>
        ) : (
          rows.map((row) => {
            const kind = KINDS[row.kind] ?? { label: row.kind, colour: 'slate' as const }

            return (
              <div key={row.id} className="row row--between bordered p-2">
                <span className="stack stack--tight">
                  <span className="small">
                    {row.kind === 'learned_from_reply' && (
                      <GraduationCap size={13} aria-hidden className="activity__icon" />
                    )}
                    {row.summary}
                  </span>
                  <span className="small faint">
                    {row.agent_name ?? 'The agent'}
                    {row.occurred_at !== null && <> · {formatMoment(row.occurred_at)}</>}
                    {row.actor !== undefined && row.actor !== null && (
                      <> · {row.kind === 'learned_from_reply' ? 'sent by' : 'asked by'} {row.actor}</>
                    )}
                    {row.url != null && (
                      <>
                        {' · '}
                        <Link to={row.url}>Open the conversation</Link>
                      </>
                    )}
                  </span>
                </span>

                <span className="row">
                  {row.is_autonomous && (
                    <span className="small" title="This could have reached a guest unread">
                      <ShieldAlert size={13} aria-hidden /> unread
                    </span>
                  )}
                  <Chip label={kind.label} colour={kind.colour} />
                </span>
              </div>
            )
          })
        )}
      </div>
    </section>
  )
}
