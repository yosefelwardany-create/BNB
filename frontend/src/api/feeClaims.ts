import type { Money } from '@/api/types'

/** What a fee or claim on a booking is for. */
export type FeeClaimKind = 'late_checkout' | 'extra_guest' | 'pet' | 'damage' | 'other'

export type FeeClaimStatus = 'pending' | 'paid' | 'waived'

/** A photo or file kept with a claim: uploaded, or pointed at in the guest thread. */
export interface FeeClaimEvidence {
  id: string
  kind: 'image' | 'file'
  source: 'upload' | 'thread'
  name: string
  mime_type: string | null
  size: number | null
  /** Read through the API, with the booking's checks, never by a link of its own. */
  href: string
  thumbnail_href: string | null
}

/** One extra fee or damage claim on a booking. Tracking only: nothing here charges a guest. */
export interface FeeClaim {
  id: string
  reservation_id: string
  kind: FeeClaimKind
  kind_label: string
  description: string
  amount: Money
  status: FeeClaimStatus
  status_label: string
  paid_at: string | null
  waived_reason: string | null
  notes: string | null
  created_by: string | null
  created_at: string | null
  status_changed_by: string | null
  status_changed_at: string | null
  evidence: FeeClaimEvidence[]
}

/** A file in the booking's guest thread, offered as evidence. */
export interface FeeClaimThreadFile {
  id: string
  conversation_id: string
  kind: string
  name: string
  href: string
  thumbnail_href: string | null
}

/** Per currency, never summed across currencies. */
export interface FeeClaimTotal {
  currency: string
  pending: Money
  paid: Money
  waived: Money
}

export interface FeeClaimList {
  data: FeeClaim[]
  meta: {
    totals: FeeClaimTotal[]
    /** The booking's own currency first, then the account's list. */
    currencies: string[]
    kinds: Record<FeeClaimKind, string>
    storage: { durable: boolean; problem: string | null; notice: string | null }
    channel: { is_airbnb: boolean; resolution_center_url: string }
    /** Null when this login may not read the thread. */
    thread_files: FeeClaimThreadFile[] | null
  }
}

export const feeClaimsKey = (reservationId: string) => ['reservations', reservationId, 'fee-claims'] as const
