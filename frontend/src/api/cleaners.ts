import { queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'
import type { Money } from '@/api/types'

/**
 * Cleaner accounts and who cleans where (routes/api/cleaners.php).
 *
 * The host's side only. Pay rates live here and nowhere a cleaner reads: the
 * cleaner portal never asks these endpoints, and the server refuses them to
 * a cleaner's login.
 */

export type CleanerStatus = 'active' | 'invited' | 'deactivated'
export type CleanerRank = 'primary' | 'backup'
export type PayRateUnit = 'per_hour' | 'per_turnover'
export type CleanerAccess = 'invite' | 'password'

export interface CleanerPayRate extends Money {
  unit: PayRateUnit
}

export interface CleanerCoverage {
  id: string
  name: string
  rank: CleanerRank
}

export interface Cleaner {
  /** The login's user id, or the invitation's id while they are invited. */
  id: string
  kind: 'member' | 'invitation'
  membership_id: string | null
  invitation_id: string | null
  name: string
  first_name: string | null
  last_name: string | null
  initials: string
  email: string | null
  phone: string | null
  notes: string | null
  pay_rate: CleanerPayRate | null
  status: CleanerStatus
  properties: CleanerCoverage[]
  upcoming_turnovers: number
  last_login_at: string | null
  joined_at: string | null
  invitation_expires_at: string | null
}

export interface CleanersResponse {
  data: Cleaner[]
  meta: {
    currencies: string[]
    default_currency: string
    pay_rate_units: PayRateUnit[]
    can: { create: boolean; update: boolean; deactivate: boolean; assign: boolean }
  }
}

/** The shared picker contract other screens use too. */
export interface CleanerOption {
  id: string
  name: string
  initials: string
  rank: CleanerRank | null
  active: boolean
}

export interface AssignedCleaner {
  id: string
  name: string
  initials: string
  active: boolean
}

/** A number on file with no login: shown, never given work automatically. */
export interface CleanerContact {
  id: string
  name: string
  phone: string | null
  is_primary: boolean
}

export interface PropertyCleaners {
  id: string
  name: string
  cleaner_access_notes: string | null
  primary: AssignedCleaner | null
  backups: AssignedCleaner[]
  contacts: CleanerContact[]
}

export interface CleanerInput {
  first_name?: string
  last_name?: string | null
  email?: string
  phone?: string | null
  notes?: string | null
  pay_rate?: { amount: string; currency: string; unit: PayRateUnit } | null
  properties?: { property_id: string; rank: CleanerRank }[]
  access?: CleanerAccess
  password?: string
}

export interface CleanerSaved {
  message: string
  data: Cleaner
  meta?: { accept_url?: string | null; moved?: number; unassigned?: number }
}

export interface AssignUnassignedResult {
  message: string
  data: { assigned: number; unassigned: number }
}

export const PAY_UNIT_LABELS: Record<PayRateUnit, string> = {
  per_hour: 'per hour',
  per_turnover: 'per turnover',
}

export const STATUS_LABELS: Record<CleanerStatus, { label: string; colour: string }> = {
  active: { label: 'Active', colour: 'emerald' },
  invited: { label: 'Invited', colour: 'sky' },
  deactivated: { label: 'Switched off', colour: 'slate' },
}

export const cleanersQuery = () =>
  queryOptions({
    queryKey: ['cleaners'] as const,
    queryFn: () => api.get<CleanersResponse>('operations/cleaners'),
    staleTime: FRESH.list,
  })

export const cleanerOptionsQuery = (propertyId?: string) =>
  queryOptions({
    queryKey: ['cleaners', 'options', propertyId ?? null] as const,
    queryFn: () =>
      api.get<{ data: CleanerOption[] }>('operations/cleaners/options', propertyId === undefined ? undefined : { property_id: propertyId }),
    staleTime: FRESH.list,
  })

export const cleanerAssignmentsQuery = () =>
  queryOptions({
    queryKey: ['cleaners', 'assignments'] as const,
    queryFn: () => api.get<{ data: PropertyCleaners[] }>('operations/cleaners/assignments'),
    staleTime: FRESH.list,
  })

export const createCleaner = (input: CleanerInput) => api.post<CleanerSaved>('operations/cleaners', input)

export const updateCleaner = (id: string, input: CleanerInput) => api.patch<CleanerSaved>(`operations/cleaners/${id}`, input)

export const setCleanerActive = (id: string, active: boolean) =>
  api.post<CleanerSaved>(`operations/cleaners/${id}/${active ? 'reactivate' : 'deactivate'}`)

export const renewCleanerInvitation = (id: string) => api.post<CleanerSaved>(`operations/cleaners/${id}/invitation`)

export const withdrawCleanerInvitation = (id: string) => api.delete<{ message: string }>(`operations/cleaners/${id}/invitation`)

export const saveCleanerAssignments = (
  propertyId: string,
  input: { primary_id: string | null; backup_ids: string[]; cleaner_access_notes: string | null },
) => api.put<{ message?: string; data: PropertyCleaners }>(`operations/cleaners/assignments/${propertyId}`, input)

export const assignUnassignedTurnovers = () => api.post<AssignUnassignedResult>('operations/cleaners/assign-unassigned')
