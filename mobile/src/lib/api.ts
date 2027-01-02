import { Platform } from 'react-native'
import { photoPart } from './photoPart'
import type { Pose } from './pose'

/** Habitat's API, as the supervisor app uses it (docs/api.md, Photo checks). */

export type CheckKind = 'cleaning' | 'checkout'
export type CheckStatus = 'in_progress' | 'needs_fix' | 'needs_review' | 'passed' | 'approved' | 'recorded'
export type ShotStatus = 'open' | 'checking' | 'pass' | 'fail' | 'retake' | 'unchecked'

export interface Picture {
  id: string
  url: string | null
}

/** The picture to match, and how the phone was held for it, if known. */
export interface Reference extends Picture {
  pose: Pose | null
}

export interface CheckSummary {
  id: string
  kind: CheckKind
  status: CheckStatus
  status_label: string
  finished_at: string | null
}

export interface Place {
  key: string
  property_id: string
  unit_id: string | null
  name: string
  unit_name: string | null
  standard: { id: string; is_active: boolean; angles: number; ready_angles: number } | null
  clean: {
    id: string
    reference: string
    status_label: string
    due_at: string | null
    assignee: string | null
    checks: Partial<Record<CheckKind, CheckSummary>> | null
  } | null
  last_cleaning: CheckSummary | null
  last_checkout: CheckSummary | null
  open_damage: number
}

export interface Finding {
  id: string
  kind: 'cleanliness' | 'arrangement' | 'missing' | 'damage'
  note: string
  fix: string | null
  location: string | null
  status: 'open' | 'resolved' | 'dismissed'
}

export interface Shot {
  id: string
  angle_id: string
  status: ShotStatus
  photo: Picture | null
  compared_with: Picture | null
  reason: string | null
  can_recheck: boolean
  findings: Finding[]
}

export interface CheckAngle {
  id: string
  room: string
  name: string
  guidance: string | null
  reference: Reference | null
  shot: Shot | null
}

export interface Check extends CheckSummary {
  property: { id: string; name: string }
  unit: { id: string; name: string } | null
  task: { id: string; reference: string; status: string; checklist_open: string[]; blocked_reason: string | null } | null
  angles: CheckAngle[]
}

export interface Angle {
  id: string
  room: string
  name: string
  guidance: string | null
  look_for: string | null
  reference: Reference | null
}

export interface Standard {
  id: string
  name: string
  unit_name: string | null
  is_active: boolean
  angles: Angle[]
}

export interface AngleInput {
  room: string
  name: string
  guidance: string | null
  look_for: string | null
}

export interface Organization {
  id: string
  name: string
}

export interface SignedIn {
  token: string
  user: { name: string }
  organizations: Organization[]
}

export type LoginAnswer = SignedIn | { mfa_required: true; challenge: string }

/** A request Habitat refused, or that never reached it (status 0). */
export class ApiError extends Error {
  constructor(
    public readonly status: number,
    message: string,
  ) {
    super(message)
    this.name = 'ApiError'
  }
}

/**
 * The address somebody typed, as the API's: https unless it is a machine on
 * this network, and without a trailing path.
 */
export function serverAddress(typed: string): string | null {
  const raw = typed.trim().replace(/\/+$/, '').replace(/\/api(\/v1)?$/i, '')
  const match = /^(?:(https?):\/\/)?([a-z0-9.-]+)(:\d+)?$/i.exec(raw)
  if (match === null) return null

  const [, scheme, host = '', port = ''] = match
  const local = /^(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/.test(host)
  if (!local && (!host.includes('.') || scheme?.toLowerCase() === 'http')) return null

  return `${scheme?.toLowerCase() ?? (local ? 'http' : 'https')}://${host.toLowerCase()}${port}`
}

export interface Connection {
  server: string
  token?: string
  organizationId?: string
  /** Called when the server no longer knows this sign-in. */
  onSignedOut?: () => void
}

export type Api = ReturnType<typeof createApi>

export function createApi({ server, token, organizationId, onSignedOut }: Connection) {
  async function request<T>(method: string, path: string, body?: object | FormData, seconds = 30): Promise<T> {
    const abort = new AbortController()
    const timer = setTimeout(() => abort.abort(), seconds * 1000)
    const form = body instanceof FormData

    let response: Response
    let payload: { message?: string; errors?: Record<string, string[]> } | null
    try {
      response = await fetch(`${server}/api/v1/${path}`, {
        method,
        signal: abort.signal,
        headers: {
          Accept: 'application/json',
          ...(form || body === undefined ? {} : { 'Content-Type': 'application/json' }),
          ...(token === undefined ? {} : { Authorization: `Bearer ${token}` }),
          ...(organizationId === undefined ? {} : { 'X-Organization': organizationId }),
        },
        body: body === undefined ? undefined : form ? body : JSON.stringify(body),
      })
      payload = (await response.json().catch(() => null)) as typeof payload
    } catch {
      throw new ApiError(0, 'Habitat could not be reached. Check your connection and try again.')
    } finally {
      clearTimeout(timer)
    }

    if (response.ok && payload !== null) return payload as T
    if (response.status === 401 && token !== undefined) onSignedOut?.()

    const first = Object.values(payload?.errors ?? {})[0]?.[0]
    throw new ApiError(
      response.status,
      first ??
        (response.status === 403
          ? 'You do not have permission to do this. Ask your manager.'
          : response.status >= 500 || payload?.message == null || payload.message === ''
            ? 'Habitat could not do that just now. Try again in a moment.'
            : payload.message),
    )
  }

  const data = async <T>(promise: Promise<{ data: T }>): Promise<T> => (await promise).data

  async function upload<T>(path: string, uri: string, fields: object = {}): Promise<T> {
    const form = new FormData()
    for (const [name, value] of Object.entries(fields)) if (value != null) form.append(name, String(value))
    await photoPart(form, uri)

    return data(request<{ data: T }>('POST', path, form, 90))
  }

  return {
    login: (email: string, password: string) =>
      request<LoginAnswer>('POST', 'auth/login', { email, password, device_name: `Habitat Supervisor (${Platform.OS})` }),
    answerMfa: (challenge: string, code: string) =>
      request<SignedIn>('POST', 'auth/mfa/challenge', { challenge, code, device_name: `Habitat Supervisor (${Platform.OS})` }),
    logout: () => request('POST', 'auth/logout'),

    /** Alerts on this phone, at the address Expo gave it. */
    addPhone: (address: string) => request('PUT', 'photo-checks/device', { token: address, platform: Platform.OS }),

    places: () => request<{ data: Place[]; meta: { may_manage: boolean } }>('GET', 'photo-checks/places'),

    openStandard: (place: Pick<Place, 'property_id' | 'unit_id'>) =>
      data(request<{ data: Standard }>('POST', 'photo-checks/standards', { property_id: place.property_id, unit_id: place.unit_id })),
    standard: (id: string) => data(request<{ data: Standard }>('GET', `photo-checks/standards/${id}`)),
    setActive: (id: string, active: boolean) =>
      data(request<{ data: Standard }>('PATCH', `photo-checks/standards/${id}`, { is_active: active })),
    addAngle: (standardId: string, angle: AngleInput) =>
      data(request<{ data: Angle }>('POST', `photo-checks/standards/${standardId}/angles`, angle)),
    sendReference: (angleId: string, uri: string, pose: Pose | null) => upload<Angle>(`photo-checks/angles/${angleId}/reference`, uri, pose ?? {}),

    startCheck: (kind: CheckKind, place: Pick<Place, 'property_id' | 'unit_id' | 'clean'>) =>
      data(
        request<{ data: Check }>('POST', 'photo-checks/checks', {
          kind,
          ...(place.clean === null ? { property_id: place.property_id, unit_id: place.unit_id } : { task_id: place.clean.id }),
        }),
      ),
    check: (id: string) => data(request<{ data: Check }>('GET', `photo-checks/checks/${id}`)),
    requestShot: (checkId: string, angleId: string) =>
      data(request<{ data: Shot }>('POST', `photo-checks/checks/${checkId}/angles/${angleId}/shots`)),
    sendShot: (shotId: string, uri: string) => upload<Shot>(`photo-checks/shots/${shotId}/photo`, uri),
    recheck: (shotId: string) => data(request<{ data: Shot }>('POST', `photo-checks/shots/${shotId}/recheck`)),
  }
}
