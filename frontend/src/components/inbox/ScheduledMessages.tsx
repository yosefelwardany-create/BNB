import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { CalendarClock } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { ScheduledMessage } from '@/api/types'
import { choicePayload, type ScheduleChoice } from '@/api/scheduling'
import { SchedulePicker } from '@/components/inbox/SchedulePicker'
import { toast } from '@/lib/toast'
import { formatCountdown, formatMoment } from '@/lib/datetime'
import { useNow } from '@/lib/useNow'

/** Who or what queued it, in a few words. */
function origin(item: ScheduledMessage): string | null {
  if (item.source === 'template' && item.template != null) {
    return item.created_by != null
      ? `Template “${item.template.name}”, switched on by ${item.created_by.name}`
      : `Template “${item.template.name}”`
  }

  return item.created_by != null ? `by ${item.created_by.name}` : null
}

/**
 * Change the words or the time of a scheduled message, or cancel it.
 */
function ScheduledEditor({
  item,
  conversationId,
  timeZone,
  onDone,
  onChanged,
}: {
  item: ScheduledMessage
  conversationId: string
  timeZone: string | null
  onDone: () => void
  onChanged: () => void
}) {
  const [body, setBody] = useState(item.body)
  const [choice, setChoice] = useState<ScheduleChoice | null>(null)

  const save = useMutation({
    mutationFn: () =>
      api.patch(`scheduled-messages/${item.id}`, {
        body,
        // The time changes only if somebody chose a new one.
        ...(choice !== null ? choicePayload(choice) : {}),
      }),
    onSuccess: () => {
      onDone()
      onChanged()
      toast('Scheduled message updated.')
    },
  })

  return (
    <form
      className="mt-2"
      onSubmit={(event) => {
        event.preventDefault()
        if (body.trim() !== '') save.mutate()
      }}
    >
      <textarea rows={3} value={body} aria-label="Scheduled message" onChange={(event) => setBody(event.target.value)} />

      <div className="small faint mt-1">
        Now set for {formatMoment(item.send_at, { timeZone })}
        {item.timing_label != null && ` (${item.timing_label.toLowerCase()})`}. Choose another time below, or keep it.
      </div>
      <SchedulePicker
        conversationId={conversationId}
        timeZone={timeZone}
        value={choice}
        onChange={setChoice}
        error={save.error instanceof ApiError ? save.error.message : save.error !== null ? 'That change could not be saved.' : null}
      />

      <div className="row row--between mt-2 wrap">
        <span />
        <span className="row">
          <button type="button" className="btn btn--sm" onClick={onDone}>
            Keep as it was
          </button>
          <button type="submit" className="btn btn--sm btn--primary" disabled={save.isPending || body.trim() === ''}>
            {save.isPending ? 'Saving…' : 'Save'}
          </button>
        </span>
      </div>
    </form>
  )
}

function useCancel(onChanged: () => void) {

  return useMutation({
    mutationFn: (id: string) => api.post(`scheduled-messages/${id}/cancel`),
    onSuccess: () => {
      onChanged()
      toast('Cancelled. It will not be sent.')
    },
  })
}

/**
 * Scheduled messages due within three days, shown where they will appear in
 * the conversation: translucent, labelled "Scheduled", with the time it goes
 * and a live countdown, so nobody reads one as already sent.
 */
export function GhostBubbles({
  items,
  conversationId,
  timeZone,
  canSend,
  onChanged,
}: {
  items: ScheduledMessage[]
  conversationId: string
  timeZone: string | null
  canSend: boolean
  onChanged: () => void
}) {
  const now = useNow()
  const [editing, setEditing] = useState<string | null>(null)
  const cancel = useCancel(onChanged)

  return (
    <>
      {items.map((item) => {
        const failed = item.status === 'failed'
        const by = origin(item)

        return (
          <div
            key={item.id}
            className={failed ? 'bubble bubble--out bubble--ghost bubble--ghost-failed' : 'bubble bubble--out bubble--ghost'}
            role="group"
            aria-label={failed ? 'Scheduled message, not sent' : 'Scheduled message, not sent yet'}
          >
            <div className="row row--between small">
              <span className="row bubble__ghost-label">
                <CalendarClock size={13} aria-hidden />
                <strong>{failed ? 'Not sent' : item.status === 'sending' ? 'Sending…' : 'Scheduled'}</strong>
                {by !== null && <span className="faint">{by}</span>}
              </span>
            </div>

            {editing === item.id ? (
              <ScheduledEditor
                item={item}
                conversationId={conversationId}
                timeZone={timeZone}
                onDone={() => setEditing(null)}
                onChanged={onChanged}
              />
            ) : (
              <>
                <div className="bubble__body">{item.body}</div>
                {item.translation != null && (
                  <div className="translation-note small" title={item.translation.original}>
                    Goes in {item.translation.target_language_name ?? 'the guest’s language'}, translated from what you wrote
                  </div>
                )}
                <div className="row row--between mt-1 wrap small">
                  <span className="faint">
                    {failed ? 'Was due' : 'Sends'} <time dateTime={item.send_at}>{formatMoment(item.send_at, { timeZone })}</time>
                    {!failed && <> · {formatCountdown(item.send_at, now).replace(/^in /, 'sends in ')}</>}
                  </span>
                  {canSend && item.status === 'pending' && (
                    <span className="row">
                      <button type="button" className="btn btn--sm btn--ghost" onClick={() => setEditing(item.id)}>
                        Edit
                      </button>
                      <button
                        type="button"
                        className="btn btn--sm btn--ghost"
                        onClick={() => cancel.mutate(item.id)}
                        disabled={cancel.isPending}
                      >
                        Cancel message
                      </button>
                    </span>
                  )}
                </div>
                {failed && item.failure_reason !== null && (
                  <div className="small mt-1" role="note">
                    {item.failure_reason}
                  </div>
                )}
              </>
            )}
          </div>
        )
      })}
    </>
  )
}

/**
 * Scheduled messages further ahead than the conversation shows, and older
 * ones that could not be sent: each can be changed or cancelled until it goes.
 */
export function ScheduledList({
  items,
  conversationId,
  canSend,
  timeZone,
  onChanged,
}: {
  items: ScheduledMessage[]
  conversationId: string
  canSend: boolean
  timeZone: string | null
  onChanged: () => void
}) {
  const [editing, setEditing] = useState<string | null>(null)
  const cancel = useCancel(onChanged)

  if (items.length === 0) return null

  return (
    <div className="inbox__scheduled" aria-label="Scheduled messages">
      {cancel.error !== null && (
        <div className="notice notice--error" role="alert">
          {cancel.error instanceof ApiError ? cancel.error.message : 'That change could not be saved.'}
        </div>
      )}
      {items.map((item) => {
        const by = origin(item)

        return (
          <div key={item.id} className={`scheduled scheduled--${item.status}`}>
            <div className="row row--between small">
              <span className="row wrap">
                <CalendarClock size={14} aria-hidden />
                <strong>
                  {item.status === 'failed'
                    ? 'Not sent'
                    : item.status === 'sending'
                      ? 'Sending…'
                      : `Scheduled for ${formatMoment(item.send_at, { timeZone })}`}
                </strong>
                {item.timing_label != null && item.status === 'pending' && (
                  <span className="faint">{item.timing_label}</span>
                )}
                {by !== null && <span className="faint">{by}</span>}
              </span>

              {canSend && item.status === 'pending' && editing !== item.id && (
                <span className="row">
                  <button type="button" className="btn btn--sm btn--ghost" onClick={() => setEditing(item.id)}>
                    Edit
                  </button>
                  <button
                    type="button"
                    className="btn btn--sm btn--ghost"
                    onClick={() => cancel.mutate(item.id)}
                    disabled={cancel.isPending}
                  >
                    Cancel message
                  </button>
                </span>
              )}
            </div>

            {editing === item.id ? (
              <ScheduledEditor
                item={item}
                conversationId={conversationId}
                timeZone={timeZone}
                onDone={() => setEditing(null)}
                onChanged={onChanged}
              />
            ) : (
              <div className="mt-1 scheduled__body">{item.body}</div>
            )}

            {item.status === 'failed' && item.failure_reason !== null && (
              <div className="small faint mt-1">{item.failure_reason}</div>
            )}
          </div>
        )
      })}
    </div>
  )
}
