import { useQuery } from '@tanstack/react-query'
import { homeDayQuery, homeDaysQuery } from '@/api/home'
import { ApiError } from '@/api/client'
import { AgentDialog } from '@/components/AgentGroups'
import { dayName } from '@/components/home/dayName'
import { Transcript } from '@/components/home/Transcript'
import { addCalendarDays } from '@/lib/format'

/** Any earlier day, by date or from the list of days that have something in them. */
export function DayPicker({
  today,
  shown,
  onPick,
  onClose,
}: {
  today: string
  shown: string | null
  onPick: (date: string | null) => void
  onClose: () => void
}) {
  const days = useQuery(homeDaysQuery())
  const earlier = (days.data ?? []).filter((day) => day.date !== today)
  const count = (amount: number, one: string, many: string) => `${amount} ${amount === 1 ? one : many}`

  return (
    <AgentDialog title="Earlier days" description="Each day is one conversation. Earlier ones can be read, not changed." className="home-drawer" onClose={onClose}>
      <label className="home-days__date">
        Go to a date
        <input
          type="date"
          className="input"
          max={addCalendarDays(today, -1)}
          value={shown ?? ''}
          onChange={(event) => {
            const date = event.target.value
            if (/^\d{4}-\d{2}-\d{2}$/.test(date) && date < today) onPick(date)
          }}
        />
      </label>

      {days.isPending && <span className="skeleton" role="status" aria-label="Loading earlier days" />}
      {days.isError && (
        <p className="home-error" role="alert">
          The list could not be loaded.{' '}
          <button type="button" className="link-button" onClick={() => void days.refetch()}>
            Try again
          </button>
        </p>
      )}
      {days.isSuccess && earlier.length === 0 && <p className="small muted">There are no earlier days yet.</p>}
      {earlier.length > 0 && (
        <ul className="home-days__list">
          {earlier.map((day) => (
            <li key={day.date}>
              <button type="button" aria-current={day.date === shown ? 'date' : undefined} onClick={() => onPick(day.date)}>
                <strong>{dayName(day.date)}</strong>
                <span>
                  {count(day.messages, 'message', 'messages')}
                  {day.decisions > 0 && `, ${count(day.decisions, 'decision', 'decisions')}`}
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}
      <div className="row row--end">
        <button type="button" className="btn" onClick={() => onPick(null)}>
          {shown === null ? 'Stay on today' : 'Back to today'}
        </button>
      </div>
    </AgentDialog>
  )
}

/** An earlier day, to read. Nothing in it can be pressed but its links and what is still open. */
export function EarlierDay({ date, onBack }: { date: string; onBack: () => void }) {
  const day = useQuery({ ...homeDayQuery(date), retry: (count, error) => !(error instanceof ApiError) && count < 2 })
  const nothing = day.isSuccess ? day.data.entries.length === 0 : day.error instanceof ApiError && day.error.status === 404

  return (
    <>
      {day.isPending && <span className="skeleton" role="status" aria-label="Loading that day" />}
      {nothing && <p className="home-nothing">Nothing was said on {dayName(date)}.</p>}
      {day.isError && !nothing && (
        <p className="home-error home-nothing" role="alert">
          That day could not be loaded.{' '}
          <button type="button" className="link-button" onClick={() => void day.refetch()}>
            Try again
          </button>
        </p>
      )}
      {day.isSuccess && !nothing && <Transcript key={date} entries={day.data.entries} label={`The conversation on ${dayName(date)}`} />}
      <div className="home-past">
        <p>
          <strong>{dayName(date)}</strong> is an earlier day. You can read it, not change it.
        </p>
        <button type="button" className="btn btn--primary" onClick={onBack}>
          Back to today
        </button>
      </div>
    </>
  )
}
