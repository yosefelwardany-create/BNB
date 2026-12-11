import { useMutation, useQueryClient } from '@tanstack/react-query'
import { MailCheck, ShieldAlert } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { AgentConfiguration, InquiryPreapprovalSetting as Setting } from '@/api/types'
import { CollapsibleCard } from '@/components/CollapsibleCard'
import { formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'
import { NewBadge } from '@/components/NewBadge'

/**
 * "Let the agent pre-approve inquiries", for one property.
 *
 * Saved the moment it is switched, apart from the brief's Save, because it is
 * not part of what the agent says: it lets the agent answer guests on Airbnb,
 * so turning it on is checked against the person (they must be able to
 * pre-approve by hand) and stamped with who and when. Where the property's
 * inquiries come through a channel that cannot pre-approve (Hostex), the
 * switch stays off and says why.
 */
export function InquiryPreapprovalSetting({
  propertyId,
  agentName,
  agentEnabled,
  setting,
  mayConfigure,
  maySend,
}: {
  propertyId: string
  agentName: string
  /** Saved state of the agent's main switch: off, it acts on nothing. */
  agentEnabled: boolean
  setting: Setting
  mayConfigure: boolean
  maySend: boolean
}) {
  const queryClient = useQueryClient()

  const save = useMutation({
    mutationFn: (enabled: boolean) =>
      api.patch<{ data: Setting }>(`properties/${propertyId}/agent/inquiry-preapproval`, { enabled }),
    onSuccess: (response, enabled) => {
      // Only this part of the configuration: the brief's unsaved edits
      // above are left as they are.
      queryClient.setQueryData<{ data: AgentConfiguration }>(['agent', propertyId], (current) =>
        current === undefined ? current : { data: { ...current.data, inquiry_preapproval: response.data } },
      )
      toast(enabled ? `${agentName} may pre-approve new inquiries` : `${agentName} no longer pre-approves inquiries`)
    },
    onError: (error) =>
      toast(error instanceof ApiError ? error.message : 'The setting could not be saved.', { tone: 'error' }),
  })

  const disabled = !setting.supported || !mayConfigure || !maySend || !agentEnabled || save.isPending

  return (
    <CollapsibleCard
      icon={<MailCheck size={16} aria-hidden />}
      title="Airbnb inquiries"
      badge={<NewBadge feature="inquiry-auto-preapprove" />}
      summary={
        !setting.supported ? 'Not available for this property' : setting.enabled ? 'Pre-approves on its own' : 'Off — a person answers'
      }
    >
      {/* Said first where it cannot be switched on, so the reason is read before the switch. */}
      {!setting.supported && setting.unsupported_reason !== null && (
        <p className="notice" role="status">
          {setting.unsupported_reason}
        </p>
      )}
      <label className="toggle-row">
        <span className="toggle-row__text">
          <span className="toggle-row__title">Let the agent pre-approve inquiries</span>
          <span className="small faint">
            Off by default. When on, {agentName} pre-approves a new Airbnb inquiry that comes through Channex when
            every night asked about is free in Habitat&rsquo;s calendar and the stay fits the room&rsquo;s minimum and
            maximum. It never sends a special offer, and inquiries from before you switch it on are left alone.
            Anything it will not pre-approve stays in the inbox for a person, with why.
          </span>
        </span>
        <input
          type="checkbox"
          role="switch"
          className="switch"
          aria-label="Let the agent pre-approve inquiries"
          checked={setting.enabled}
          disabled={disabled}
          onChange={(event) => save.mutate(event.target.checked)}
        />
      </label>

      {setting.enabled && (
        <p className="small faint">
          Switched on by {setting.authorized_by?.name ?? 'a person'}
          {setting.since !== null && <>, {formatMoment(setting.since)}</>}. Inquiries that arrived before then are
          not pre-approved.
        </p>
      )}
      {setting.supported && !agentEnabled && (
        <p className="small faint">Turn the agent on first: switched off, it pre-approves nothing.</p>
      )}
      {setting.supported && mayConfigure && !maySend && (
        <p className="small faint">Switching this on needs permission to message guests as well.</p>
      )}
      <p className="field__hint small faint">
        <ShieldAlert size={13} aria-hidden /> A pre-approval lets the guest book those dates at the listed price and
        cannot be undone from Habitat. Each one is in the agent&rsquo;s activity and the bell.
      </p>
    </CollapsibleCard>
  )
}
