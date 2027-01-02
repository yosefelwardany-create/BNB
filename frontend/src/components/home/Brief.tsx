import { useState, type ReactNode } from 'react'
import { Clock3 } from 'lucide-react'
import type { HomeChange, HomeRoom } from '@/api/home'
import { BrandMark } from '@/components/BrandMark'
import { Notice } from '@/components/home/EntryBlocks'
import { formatCompact } from '@/lib/datetime'

/** How many changes are read at a glance before the rest are asked for. */
const AT_A_GLANCE = 3

export interface SinceLastVisit {
  at: string
  changes: HomeChange[]
}

/** The room's first words: one sentence about today, and what moved while nobody was looking. */
export function Brief({
  room,
  since,
  folded,
}: {
  room: HomeRoom | undefined
  since: SinceLastVisit | null
  /** No space for the list between the desks: one line opens it. */
  folded: boolean
}) {
  return (
    <div className="home-brief">
      <span className="home-brief__mark">
        <BrandMark size={46} />
      </span>
      {room === undefined ? (
        <span className="skeleton home-brief__loading" aria-label="Reading your properties" role="status" />
      ) : (
        <>
          <p className="home-brief__sentence">{room.brief.sentence}</p>
          {room.brief.detail !== null && <p className="home-brief__detail">{room.brief.detail}</p>}
          {folded ? (
            <Folded room={room} since={since} />
          ) : (
            <>
              <Since since={since} timezone={room.workspace.timezone} />
              <Caveats room={room} />
            </>
          )}
        </>
      )}
    </div>
  )
}

function Since({ since, timezone }: { since: SinceLastVisit | null; timezone: string }) {
  const [all, setAll] = useState(false)
  if (since === null || since.changes.length === 0) return null

  const shown = all ? since.changes : since.changes.slice(0, AT_A_GLANCE)
  const rest = since.changes.length - shown.length

  return (
    <section className="home-since" aria-label="Since your last visit">
      <p className="home-since__when">
        <Clock3 size={13} aria-hidden /> Since you were here, {formatCompact(since.at, { timeZone: timezone })}
      </p>
      <ul>
        {shown.map((change, index) => (
          <li key={`${change.text}-${index}`} className={`home-since__change home-since__change--${change.tone}`}>
            {change.text}
          </li>
        ))}
      </ul>
      {rest > 0 && (
        <button type="button" className="link-button" onClick={() => setAll(true)}>
          {rest} more
        </button>
      )}
    </section>
  )
}

/** What could not be read, and whether open questions are answered by a live model. Never left out. */
export function Caveats({ room }: { room: HomeRoom }) {
  if (room.stale.length === 0 && room.live_ai) return null

  return (
    <div className="home-caveats">
      {room.stale.map((item) => (
        <Notice key={item.label} tone="warning" text={`${item.label}: ${item.message}`} />
      ))}
      {!room.live_ai && (
        <Notice
          tone="neutral"
          text="No live AI model is connected. Figures and records are real; answers to open questions are simulated and marked."
        />
      )}
    </div>
  )
}

/** The same, folded to one line once the conversation has the middle of the screen. */
export function BriefLine({ room, since }: { room: HomeRoom; since: SinceLastVisit | null }) {
  return (
    <div className="home-line">
      <p>{room.brief.sentence}</p>
      <Folded room={room} since={since}>
        {room.brief.detail !== null && <p>{room.brief.detail}</p>}
      </Folded>
    </div>
  )
}

/** How much there is to know, in a line that opens. Nothing to know, no line. */
function Folded({ room, since, children }: { room: HomeRoom; since: SinceLastVisit | null; children?: ReactNode }) {
  const changes = since?.changes.length ?? 0
  const notes = room.stale.length + (room.live_ai ? 0 : 1)
  const parts = [
    changes > 0 && `${changes} ${changes === 1 ? 'change' : 'changes'} since you were here`,
    notes > 0 && `${notes} ${notes === 1 ? 'thing' : 'things'} to know`,
  ].filter(Boolean)
  if (parts.length === 0) return null

  return (
    <details className="home-folded">
      <summary>{parts.join(', ')}</summary>
      <div className="home-folded__more">
        {children}
        <Since since={since} timezone={room.workspace.timezone} />
        <Caveats room={room} />
      </div>
    </details>
  )
}
