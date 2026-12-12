import { useId, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ApiError } from '@/api/client'
import { saveAirbnbLink, type AirbnbBookingLink } from '@/api/inboxTools'
import { airbnbLinkProblem } from '@/lib/airbnbLink'
import { toast } from '@/lib/toast'

/**
 * Typing a listing's Airbnb booking link: checked as it is typed, saved on
 * the listing, and every screen showing that listing's link told. Emptying
 * it and saving removes the saved link (a derived one, if any, is used
 * again). Shown only to people who may change the property.
 */
export function AirbnbLinkEditor({
  listingId,
  initial,
  onDone,
  autoFocus = false,
}: {
  listingId: string
  initial: string | null
  onDone: (link: AirbnbBookingLink | null) => void
  autoFocus?: boolean
}) {
  const id = useId()
  const queryClient = useQueryClient()
  const [value, setValue] = useState(initial ?? '')
  const [touched, setTouched] = useState(false)
  const clearing = value.trim() === ''
  const problem = clearing ? null : airbnbLinkProblem(value)

  const save = useMutation({
    mutationFn: () => saveAirbnbLink(listingId, clearing ? null : value.trim()),
    onSuccess: (response) => {
      void queryClient.invalidateQueries({ queryKey: ['airbnb-links'] })
      void queryClient.invalidateQueries({ queryKey: ['conversation-stay'] })
      toast(response.message)
      onDone(response.data)
    },
  })

  const serverProblem =
    save.error instanceof ApiError
      ? (save.error.fieldError('airbnb_booking_url') ?? save.error.message)
      : save.error !== null
        ? 'The link could not be saved.'
        : null

  return (
    <form
      className="airbnb-link-editor"
      onSubmit={(event) => {
        event.preventDefault()
        setTouched(true)
        if (problem === null && !save.isPending) save.mutate()
      }}
    >
      <label className="field__label" htmlFor={id}>
        Airbnb booking link
      </label>
      <input
        id={id}
        type="url"
        inputMode="url"
        autoComplete="off"
        spellCheck={false}
        placeholder="https://www.airbnb.com/rooms/…"
        value={value}
        autoFocus={autoFocus}
        aria-invalid={touched && problem !== null}
        aria-describedby={`${id}-hint`}
        onChange={(event) => {
          setValue(event.target.value)
          save.reset()
        }}
        onBlur={() => setTouched(true)}
      />
      <div id={`${id}-hint`} className={`small ${(touched && problem !== null) || serverProblem !== null ? 'airbnb-link-editor__problem' : 'faint'}`} role={serverProblem !== null ? 'alert' : undefined}>
        {serverProblem ??
          (touched && problem !== null
            ? problem
            : clearing && initial !== null
              ? 'Saving it empty removes the saved link.'
              : 'An https link on airbnb.com (or another Airbnb country site), or an abnb.me short link.')}
      </div>
      <div className="row">
        <button type="submit" className="btn btn--sm btn--primary" disabled={save.isPending || (clearing && initial === null)}>
          {save.isPending ? 'Saving…' : clearing && initial !== null ? 'Remove link' : 'Save link'}
        </button>
        <button type="button" className="btn btn--sm" onClick={() => onDone(null)}>
          Cancel
        </button>
      </div>
    </form>
  )
}
