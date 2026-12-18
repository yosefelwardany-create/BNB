import { Bot } from 'lucide-react'
import { useBoardSettings, useSaveBoardSettings } from '@/api/operationsBoard'
import { describeFailure } from '@/components/operations/cardFacts'
import { toast } from '@/lib/toast'

/**
 * "Bots manage this board": the account's switch for the bots' part in
 * Operations. Somebody who may change it gets the switch; everybody else is
 * told whether it is on.
 *
 * Off, the bots stop changing the board. Nothing they already did is undone.
 */
export function BotsSetting({ fallback }: { fallback: boolean | undefined }) {
  const settings = useBoardSettings()
  const save = useSaveBoardSettings()
  const data = settings.data?.data
  const enabled = data?.bots_enabled ?? fallback

  if (enabled === undefined) return null

  if (data?.can_manage !== true) {
    return (
      <p className="ops-bots-status" role="status">
        <Bot size={15} aria-hidden />
        {enabled
          ? 'The bots manage this board: every change they make says why and can be undone.'
          : 'The bots are paused: they are not changing this board.'}
      </p>
    )
  }

  return (
    <label className="toggle-row ops-bots-setting">
      <span className="toggle-row__text">
        <span className="toggle-row__title">
          <Bot size={15} aria-hidden /> Bots manage this board
        </span>
        <span className="small faint">
          {enabled
            ? 'The property bots add, move, label and remove cards from guest messages and bookings. Each change says why and can be undone. Nothing is sent to guests.'
            : 'Off: the bots leave the board alone. Nothing they already did is undone.'}
        </span>
      </span>
      <input
        type="checkbox"
        role="switch"
        className="switch"
        aria-label="Bots manage this board"
        checked={enabled}
        disabled={save.isPending}
        onChange={(event) =>
          save.mutate(event.target.checked, {
            onSuccess: (response) =>
              toast(response.data.bots_enabled ? 'The bots manage this board' : 'The bots are paused on this board'),
            onError: (error) => toast(describeFailure(error, 'The setting could not be saved.').message, { tone: 'error' }),
          })
        }
      />
    </label>
  )
}
