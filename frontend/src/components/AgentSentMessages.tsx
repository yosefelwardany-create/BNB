import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { MessageSquareText } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from '@/api/client'
import type { AgentSentMessage, AgentSentMessagesResponse } from '@/api/agentMessages'
import { Chip } from '@/components/Chip'
import { NewBadge } from '@/components/NewBadge'
import { Segmented } from '@/components/Segmented'
import { formatDay, formatMoment } from '@/lib/datetime'

type Scope = 'this' | 'all'
type Range = '7' | '14' | '30'

const PER_PAGE = 20

/** The tallest day's bar, in pixels; the rest are drawn to scale. */
const BAR = 28

const HOW: Record<AgentSentMessage['how'], { label: string; colour: 'amber' | 'emerald' | 'indigo' }> = {
  // Nobody read it first: the one worth noticing.
  on_its_own: { label: 'Sent on its own', colour: 'amber' },
  approved: { label: 'Draft sent by a person', colour: 'emerald' },
  action: { label: 'Approved proposal', colour: 'indigo' },
}

/** "14" over "Mon", read in UTC so a bare date never moves a day. */
function dayParts(date: string): { day: string; weekday: string } {
  const at = new Date(`${date}T00:00:00Z`)

  return {
    day: String(at.getUTCDate()),
    weekday: new Intl.DateTimeFormat('en-GB', { weekday: 'short', timeZone: 'UTC' }).format(at),
  }
}

/**
 * The messages the agents sent: how many each sent, day by day, and every
 * one with what it was answering — the guest's message, or the event that
 * sent it — its thread and its property.
 *
 * Opens on this agent; "All agents" puts every agent the person may see side
 * by side. Counted on the account's calendar days, quiet days as zero.
 * Read-only: each entry links to its thread, where anything is done.
 */
export function AgentSentMessages({ propertyId }: { propertyId: string }) {
  const [scope, setScope] = useState<Scope>('this')
  const [range, setRange] = useState<Range>('14')
  const [page, setPage] = useState(1)

  const sent = useQuery({
    queryKey: ['agent-sent-messages', scope === 'this' ? propertyId : 'all', range, page],
    queryFn: () =>
      api.get<AgentSentMessagesResponse>('agents/sent-messages', {
        days: range,
        page: String(page),
        per_page: String(PER_PAGE),
        ...(scope === 'this' ? { property_id: propertyId } : {}),
      }),
    // The table keeps its shape while the next page or range loads.
    placeholderData: keepPreviousData,
  })

  const meta = sent.data?.meta
  const rows = sent.data?.data ?? []
  const days = meta?.days ?? []
  const agents = meta?.agents ?? []
  const most = Math.max(1, ...days.flatMap((day) => Object.values(day.by_agent)))

  return (
    <section className="stack sent-messages" aria-labelledby="agent-sent-messages-title">
      <div className="row row--between row--wrap gap-2">
        <span className="row gap-1">
          <h3 id="agent-sent-messages-title" className="row gap-1">
            <MessageSquareText size={15} aria-hidden /> Messages sent
          </h3>
          <NewBadge feature="agent-sent-messages" />
        </span>
        <div className="row row--wrap gap-2">
          <Segmented<Scope>
            label="Whose messages"
            value={scope}
            onChange={(next) => {
              setScope(next)
              setPage(1)
            }}
            options={[
              { value: 'this', label: 'This agent' },
              { value: 'all', label: 'All agents' },
            ]}
          />
          <Segmented<Range>
            label="How far back"
            value={range}
            onChange={(next) => {
              setRange(next)
              setPage(1)
            }}
            options={[
              { value: '7', label: '7 days' },
              { value: '14', label: '14 days' },
              { value: '30', label: '30 days' },
            ]}
          />
        </div>
      </div>

      {sent.error !== null && <p role="alert">{sent.error.message}</p>}

      {meta !== undefined && (
        <p className="small faint">
          {meta.total === 0
            ? `Nothing sent between ${formatDay(meta.from, { timeZone: 'UTC' })} and ${formatDay(meta.to, { timeZone: 'UTC' })}.`
            : `${meta.total} ${meta.total === 1 ? 'message' : 'messages'} sent between ${formatDay(meta.from, { timeZone: 'UTC' })} and ${formatDay(meta.to, { timeZone: 'UTC' })}, counted on days in ${meta.timezone}.`}
        </p>
      )}

      {agents.length > 0 && (
        <div className="sent-days__scroll">
          <table className="sent-days" aria-label="Messages sent per day">
            <thead>
              <tr>
                <th scope="col">Agent</th>
                {days.map((day) => {
                  const { day: number, weekday } = dayParts(day.date)

                  return (
                    <th key={day.date} scope="col" className="sent-days__day">
                      <abbr title={formatDay(day.date, { timeZone: 'UTC' })}>
                        <span className="faint">{weekday.slice(0, 2)}</span>
                        <br />
                        {number}
                      </abbr>
                    </th>
                  )
                })}
                <th scope="col">Total</th>
              </tr>
            </thead>
            <tbody>
              {agents.map((agent) => (
                <tr key={agent.property_id}>
                  <th scope="row" className="sent-days__agent">
                    <span>{agent.agent_name ?? agent.property_name}</span>
                    {agent.agent_name !== null && <span className="small faint">{agent.property_name}</span>}
                  </th>
                  {days.map((day) => {
                    const count = day.by_agent[agent.property_id] ?? 0

                    return (
                      <td key={day.date} className={`sent-days__cell${count === 0 ? ' is-zero' : ''}`}>
                        <span
                          className="sent-days__bar"
                          aria-hidden="true"
                          style={{ height: `${Math.max(2, Math.round((count / most) * BAR))}px` }}
                        />
                        <span className="sent-days__count">{count}</span>
                      </td>
                    )
                  })}
                  <td className="sent-days__total">{agent.total}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {rows.length > 0 && (
        <ul className="sent-log" aria-label="Each message sent">
          {rows.map((message) => (
            <SentMessage key={message.id} message={message} showAgent={scope === 'all'} />
          ))}
        </ul>
      )}

      {meta !== undefined && meta.last_page > 1 && (
        <div className="row row--between">
          <button
            type="button"
            className="btn btn--sm btn--ghost"
            disabled={page <= 1 || sent.isFetching}
            onClick={() => setPage((current) => current - 1)}
          >
            Newer
          </button>
          <span className="small faint">
            Page {meta.current_page} of {meta.last_page}
          </span>
          <button
            type="button"
            className="btn btn--sm btn--ghost"
            disabled={page >= meta.last_page || sent.isFetching}
            onClick={() => setPage((current) => current + 1)}
          >
            Older
          </button>
        </div>
      )}
    </section>
  )
}

function SentMessage({ message, showAgent }: { message: AgentSentMessage; showAgent: boolean }) {
  const how = HOW[message.how] ?? { label: message.how, colour: 'slate' as const }
  const answering = message.answering
  const thread = message.conversation

  return (
    <li className="bordered p-2 stack stack--tight small">
      <div className="row row--between row--wrap gap-1">
        <span className="faint">
          {message.sent_at !== null && formatMoment(message.sent_at)}
          {showAgent && <> · {message.agent_name ?? 'The agent'}</>}
          {message.property !== null && <> · {message.property.name}</>}
        </span>
        <span className="row gap-1">
          {message.delivery === 'simulated' && <Chip label="Not sent: simulated" colour="slate" />}
          {message.delivery === 'failed' && <Chip label="Failed" colour="rose" />}
          <Chip
            label={message.how === 'approved' && message.approved_by !== null ? `Draft sent by ${message.approved_by}` : how.label}
            colour={how.colour}
          />
        </span>
      </div>

      {answering !== null && (
        <p className="sent-log__context">
          <span className="faint">
            {answering.kind === 'event' ? 'Because of: ' : `${thread?.participant_type === 'owner' ? 'Owner' : 'Guest'} wrote: `}
          </span>
          {answering.kind === 'event' ? answering.text : <q>{answering.text}</q>}
          {answering.at !== null && <span className="faint"> · {formatMoment(answering.at)}</span>}
        </p>
      )}

      <p className="sent-log__said">
        <span className="faint">Agent sent: </span>
        {message.preview}
      </p>

      {thread !== null && (
        <Link to={thread.url} className="sent-log__thread">
          Open the thread with {thread.title}
        </Link>
      )}
    </li>
  )
}
