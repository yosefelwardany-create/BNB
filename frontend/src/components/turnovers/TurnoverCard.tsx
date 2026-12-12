import { useState, type CSSProperties } from 'react'
import { Baby, BedDouble, Camera, CircleCheck, History, Home, LogIn, LogOut, PawPrint, StickyNote, Timer } from 'lucide-react'
import type { Turnover, TurnoverNote } from '@/api/turnovers'
import { Chip } from '@/components/Chip'
import { formatClock, formatDayShort, zoneLabel } from '@/lib/datetime'

/**
 * One turnover, as a cleaner reads it standing in a corridor: who leaves and
 * when, who comes next and when, how long there is in between, what changed,
 * what to know, and the button that says it is done.
 *
 * Every time is the property's own clock, written through lib/datetime. The
 * zone is named on the card when the list spans more than one.
 */
export function TurnoverCard({
  turnover,
  showZone,
  highlighted = false,
  onMarkReady,
}: {
  turnover: Turnover
  /** Name the zone on this card: the list spans several. */
  showZone: boolean
  highlighted?: boolean
  onMarkReady: (turnover: Turnover) => void
}) {
  const { departure, next_arrival: next, task, window: gap } = turnover
  const timeZone = turnover.timezone
  const ready = task?.ready ?? null
  const headingId = `turnover-${turnover.id}-title`
  const clock = (value: string | null) => formatClock(value, { timeZone })

  const flags: { label: string; colour: string }[] = []
  if (departure.late_checkout) flags.push({ label: `Late checkout until ${clock(departure.at)}`, colour: 'amber' })
  if (next?.same_day === true) flags.push({ label: 'Same-day check-in', colour: 'rose' })
  if (next?.early_check_in === true && next.at !== null) {
    flags.push({ label: `Early check-in from ${clock(next.at)}`, colour: 'amber' })
  }

  const departureNotes = turnover.notes.filter((note) => note.which === 'departure')
  const arrivalNotes = turnover.notes.filter((note) => note.which === 'arrival')

  return (
    <article
      className={`turnover${highlighted ? ' turnover--highlight' : ''}${ready !== null ? ' turnover--ready' : ''}`}
      id={task === null ? `turnover-${turnover.id}` : `turnover-task-${task.id}`}
      aria-labelledby={headingId}
      data-testid="turnover-card"
    >
      <header className="turnover__head">
        <Photo url={turnover.property.photo_url} place={turnover.property.name} seed={turnover.property.id} />
        <div className="turnover__title">
          <h2 id={headingId}>
            {turnover.property.name}
            {turnover.unit !== null && <span className="turnover__unit"> · {turnover.unit.name}</span>}
          </h2>
          <p className="turnover__when small muted">
            {formatDayShort(turnover.date)}
            {showZone && <> · {zoneLabel(timeZone, new Date(departure.at))}</>}
          </p>
        </div>
        {task !== null && (
          <Chip label={ready !== null ? 'Ready' : task.status_label} colour={ready !== null ? 'emerald' : task.status_colour} />
        )}
      </header>

      {flags.length > 0 && (
        <ul className="turnover__flags" aria-label="Heads-up">
          {flags.map((flag) => (
            <li key={flag.label} className={`chip chip--${flag.colour}`}>
              {flag.label}
            </li>
          ))}
        </ul>
      )}

      <dl className="turnover__moves">
        <div className="turnover__move">
          <dt>
            <LogOut size={15} aria-hidden /> Out
          </dt>
          <dd>
            <strong className="turnover__time">{clock(departure.at)}</strong>
            <span className="turnover__who">
              {guestLine(departure.guest_first_name, departure.guests)}
              {departure.checked_out && <span className="faint"> · left</span>}
            </span>
          </dd>
        </div>
        <div className="turnover__move">
          <dt>
            <LogIn size={15} aria-hidden /> Next in
          </dt>
          <dd>
            {next === null ? (
              <span className="muted">Nobody booked yet</span>
            ) : (
              <>
                <strong className="turnover__time">
                  {next.same_day ? clock(next.at) : `${formatDayShort(next.date)}, ${clock(next.at)}`}
                </strong>
                <span className="turnover__who">
                  {guestLine(next.guest_first_name, next.guests)} · {next.nights} {next.nights === 1 ? 'night' : 'nights'}
                </span>
              </>
            )}
          </dd>
        </div>
      </dl>

      <p className={`turnover__window${gap.too_short ? ' turnover__window--tight' : ''}`}>
        <Timer size={15} aria-hidden />
        <span>
          {gap.minutes === null
            ? `No one arriving after: the clean takes about ${duration(gap.estimated_minutes)}`
            : gap.minutes < 0
              ? `The stays overlap by ${duration(-gap.minutes)}: check with the team`
              : `${duration(gap.minutes)} to turn it · the clean takes about ${duration(gap.estimated_minutes)}`}
          {gap.too_short && gap.minutes !== null && gap.minutes >= 0 && <strong> · tight</strong>}
        </span>
      </p>

      {turnover.changes.length > 0 && (
        <ul className="turnover__changes" aria-label="Changes to these bookings">
          {turnover.changes.map((change, index) => (
            <li key={`${change.reservation_id}-${change.changed_at ?? index}-${change.summary}`}>
              <History size={14} aria-hidden />
              <span>
                <strong>{change.summary}</strong>
                {change.which === 'arrival' && <span className="faint"> (next guest)</span>}
                {change.changed_at !== null && (
                  <span className="muted">
                    {' '}
                    · changed {change.today ? 'today' : formatDayShort(change.changed_at, { timeZone })} {clock(change.changed_at)}
                  </span>
                )}
              </span>
            </li>
          ))}
        </ul>
      )}

      {(arrivalNotes.length > 0 || departureNotes.length > 0) && (
        <div className="turnover__notes">
          <Notes notes={arrivalNotes} heading="For the next guest" />
          <Notes notes={departureNotes} heading="From the stay ending" />
        </div>
      )}

      <footer className="turnover__foot">
        {task === null ? (
          <p className="small muted">No clean has been made for this departure yet. Operations can add one.</p>
        ) : (
          <p className="turnover__task small muted">
            {task.reference}
            {' · '}
            {task.assignee?.name ?? task.team?.name ?? 'Not given to anyone yet'}
            {task.checklist.total > 0 && ` · checklist ${task.checklist.done}/${task.checklist.total}`}
            {task.estimated_minutes !== null && ` · about ${duration(task.estimated_minutes)}`}
          </p>
        )}

        {ready !== null ? (
          <p className="turnover__ready">
            <CircleCheck size={16} aria-hidden />
            <span>
              Ready at {clock(ready.at)}
              {ready.by_name !== null && ` by ${ready.by_name}`} · {ready.photos} {ready.photos === 1 ? 'photo' : 'photos'}
            </span>
          </p>
        ) : task?.can_mark_ready === true ? (
          <button type="button" className="btn btn--primary btn--lg turnover__cta" onClick={() => onMarkReady(turnover)}>
            <Camera size={17} aria-hidden /> Mark unit ready
          </button>
        ) : (
          task?.cannot_mark_ready_reason != null && <p className="small muted">{task.cannot_mark_ready_reason}</p>
        )}
      </footer>
    </article>
  )
}

const NOTE_ICONS = { pets: PawPrint, infant: Baby, cot: Baby, extra_bed: BedDouble, note: StickyNote }

function Notes({ notes, heading }: { notes: TurnoverNote[]; heading: string }) {
  if (notes.length === 0) return null

  const tags = notes.filter((note) => note.kind !== 'note')
  const texts = notes.filter((note) => note.kind === 'note')

  return (
    <section className="turnover__note-group" aria-label={heading}>
      <h3 className="turnover__note-heading">{heading}</h3>
      {tags.length > 0 && (
        <ul className="turnover__tags">
          {tags.map((note) => {
            const Icon = NOTE_ICONS[note.kind]
            return (
              <li key={`${note.kind}-${note.text}`} className="turnover__tag">
                <Icon size={14} aria-hidden /> {note.text}
              </li>
            )
          })}
        </ul>
      )}
      {texts.map((note) => (
        <p key={`${note.label}-${note.text}`} className="turnover__note">
          <span className="turnover__note-label">{note.label}:</span> {note.text}
        </p>
      ))}
    </section>
  )
}

function guestLine(name: string | null, guests: number | null): string {
  const who = name ?? 'Guest'
  if (guests === null) return who

  return `${who} · ${guests} ${guests === 1 ? 'guest' : 'guests'}`
}

/** "45 min", "2 h", "3 h 15 min", "1 day 2 h": a stretch of time, not a moment. */
function duration(minutes: number): string {
  const total = Math.max(0, Math.round(minutes))
  const days = Math.floor(total / 1440)
  const hours = Math.floor((total % 1440) / 60)
  const mins = total % 60
  const parts: string[] = []

  if (days > 0) parts.push(`${days} ${days === 1 ? 'day' : 'days'}`)
  if (hours > 0) parts.push(`${hours} h`)
  if (mins > 0 && days === 0) parts.push(`${mins} min`)

  return parts.length === 0 ? '0 min' : parts.join(' ')
}

/** The property's photo, or a steady placeholder when there is none or it will not load. */
function Photo({ url, place, seed }: { url: string | null; place: string; seed: string }) {
  const [failed, setFailed] = useState<string | null>(null)

  if (url !== null && url !== '' && failed !== url) {
    return (
      <div className="turnover__photo">
        <img src={url} alt="" loading="lazy" referrerPolicy="no-referrer" onError={() => setFailed(url)} />
      </div>
    )
  }

  const angle = ([...seed].reduce((sum, char) => sum + char.charCodeAt(0), 0) % 9) * 20

  return (
    <div className="turnover__photo turnover__photo--placeholder" style={{ '--seed': `${angle}deg` } as CSSProperties} aria-hidden="true">
      {place === '' ? <Home size={20} /> : place.slice(0, 1).toUpperCase()}
    </div>
  )
}
