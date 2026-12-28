import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Check, Receipt, Wrench, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import { claimFromFinding, decideFinding, photoChecksKey, ticketFromFinding, type Finding } from '@/api/photoChecks'
import { ConfirmDialog } from '@/components/turnovers/host/ConfirmDialog'
import { useAuth } from '@/lib/auth'
import { toast } from '@/lib/toast'

/**
 * What a manager can do about one finding. Something to clean can only be
 * waved through (cleaning it means a new photo); damage can become a
 * maintenance ticket or a claim, and be marked dealt with.
 */
export function FindingActions({ finding, reservationId }: { finding: Finding; reservationId: string | null }) {
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const [claiming, setClaiming] = useState(false)
  const damage = finding.kind === 'damage'

  const act = useMutation({
    mutationFn: (action: 'dismiss' | 'resolve' | 'ticket' | 'claim') => {
      if (action === 'ticket') return ticketFromFinding(finding.id)
      if (action === 'claim') return claimFromFinding(finding.id)

      return decideFinding(finding.id, action === 'dismiss' ? 'dismissed' : 'resolved')
    },
    onSuccess: (result, action) => {
      setClaiming(false)
      if (action === 'ticket') toast(`Ticket ${result.data.ticket?.reference ?? ''} created`)
      if (action === 'claim') toast('Damage claim recorded on the booking', { body: 'Nothing was charged. Fill in the amount on the booking.' })
      void queryClient.invalidateQueries({ queryKey: photoChecksKey })
    },
    onError: (error) => {
      setClaiming(false)
      toast('That did not work', { tone: 'error', body: error instanceof ApiError ? error.message : undefined })
    },
  })

  if (!can('inspections.manage')) return null

  return (
    <div className="row pc-actions">
      {finding.ticket !== null && (
        <Link className="small" to={`/operations?card=${finding.ticket.id}`}>
          {finding.ticket.reference}
        </Link>
      )}
      {finding.fee_claim_id !== null && (
        <span className="small muted">Claim recorded on the booking</span>
      )}
      {finding.status === 'open' && damage && finding.ticket === null && can('tasks.create') && (
        <button type="button" className="btn btn--sm" disabled={act.isPending} onClick={() => act.mutate('ticket')}>
          <Wrench size={14} aria-hidden /> Create ticket
        </button>
      )}
      {finding.status === 'open' && damage && finding.fee_claim_id === null && reservationId !== null && can('reservations.update') && (
        <button type="button" className="btn btn--sm" disabled={act.isPending} onClick={() => setClaiming(true)}>
          <Receipt size={14} aria-hidden /> Record claim
        </button>
      )}
      {finding.status === 'open' && damage && (
        <button type="button" className="btn btn--sm" disabled={act.isPending} onClick={() => act.mutate('resolve')}>
          <Check size={14} aria-hidden /> Dealt with
        </button>
      )}
      {finding.status === 'open' && (
        <button type="button" className="btn btn--sm btn--ghost" disabled={act.isPending} onClick={() => act.mutate('dismiss')}>
          <X size={14} aria-hidden /> Not a problem
        </button>
      )}
      {finding.status !== 'open' && <span className="small muted">{finding.status === 'dismissed' ? 'Not a problem' : 'Dealt with'}</span>}

      {claiming && (
        <ConfirmDialog
          title="Record a damage claim on this booking?"
          confirmLabel="Record claim"
          busy={act.isPending}
          onConfirm={() => act.mutate('claim')}
          onCancel={() => setClaiming(false)}
        >
          <p>
            “{finding.note}” is added to the booking as a pending claim, with the photo. Look at both photos first: the AI can be wrong. The
            guest is not charged or told anything.
          </p>
        </ConfirmDialog>
      )}
    </div>
  )
}
