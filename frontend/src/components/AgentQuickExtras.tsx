import { useEffect, useId, useRef, useState, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { FlaskConical, MailCheck, RefreshCw, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type {
  AgentConfiguration,
  AgentEvalRun,
  AgentHubEntry,
  InquiryPreapprovalSetting,
  PropertyDocument,
} from '@/api/types'
import { HUB_QUERY_KEY, agentName } from '@/lib/agentHub'
import { useAuth } from '@/lib/auth'
import { formatCompact } from '@/lib/datetime'
import { toast } from '@/lib/toast'

/*
 * Three more one-click errands for the stage: let the agent pre-approve
 * Airbnb inquiries, re-read its knowledge documents now, and put a few saved
 * questions to it.
 *
 * Each is its own button with its own pending, done and failed state, and
 * each is checked again by the server: a button here is a shortcut to a
 * setting or a run that already exists, never a second way around its rules.
 */

type Preapproval = Pick<InquiryPreapprovalSetting, 'enabled' | 'supported' | 'unsupported_reason'>

/**
 * "Auto-approve inquiries": the same switch as under the agent's settings,
 * through the same route and the same checks.
 *
 * Switching it on asks first, because from then on the agent answers Airbnb
 * inquiries on its own and a pre-approval cannot be taken back from Habitat.
 * Switching it off does not: that only hands inquiries back to a person.
 */
export function PreapprovalAction({
  agent,
  configuration,
  mayConfigure,
}: {
  agent: AgentHubEntry
  configuration: AgentConfiguration | undefined
  mayConfigure: boolean
}) {
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const [asking, setAsking] = useState(false)
  const noteId = useId()
  const reasonId = useId()
  const name = agentName(agent)
  const maySend = can('messages.send')

  const state: Preapproval | undefined = configuration?.inquiry_preapproval ?? agent.inquiry_preapproval

  const save = useMutation({
    mutationFn: (enabled: boolean) =>
      api.patch<{ data: InquiryPreapprovalSetting }>(`properties/${agent.property_id}/agent/inquiry-preapproval`, {
        enabled,
      }),
    onSuccess: (response, enabled) => {
      setAsking(false)
      queryClient.setQueryData<{ data: AgentConfiguration }>(['agent', agent.property_id], (current) =>
        current === undefined ? current : { data: { ...current.data, inquiry_preapproval: response.data } },
      )
      void queryClient.invalidateQueries({ queryKey: HUB_QUERY_KEY })
      toast(enabled ? `${name} may pre-approve new inquiries` : `${name} no longer pre-approves inquiries`)
    },
    onError: (error) => {
      setAsking(false)
      toast('Auto-approve was not changed', {
        body: error instanceof ApiError ? error.message : undefined,
        tone: 'error',
      })
    },
  })

  // An older server that does not describe the setting: nothing to show.
  if (state === undefined) return null

  const on = state.enabled
  const unsupported = !state.supported

  let note: string
  if (save.isPending) note = 'Saving…'
  else if (save.error !== null) note = save.error instanceof ApiError ? save.error.message : 'Could not be changed'
  else if (unsupported) note = 'Channex only: not available here'
  else if (on) note = 'On · new Airbnb inquiries'
  else if (!maySend) note = 'Needs permission to message guests'
  else if (!agent.enabled) note = 'Needs the agent on'
  else note = 'Off · a person answers'

  // Off is always allowed where it is on; on needs everything the single switch needs.
  const disabled =
    !mayConfigure || save.isPending || unsupported || !maySend || (!on && !agent.enabled)

  return (
    <>
      <button
        type="button"
        role="switch"
        aria-checked={on}
        aria-label="Auto-approve inquiries"
        aria-describedby={unsupported && state.unsupported_reason !== null ? `${noteId} ${reasonId}` : noteId}
        className={`agent-quick__action agent-quick__action--switch${save.error !== null ? ' is-failed' : ''}`}
        disabled={disabled}
        title={unsupported ? (state.unsupported_reason ?? undefined) : undefined}
        onClick={() => (on ? save.mutate(false) : setAsking(true))}
      >
        <MailCheck size={18} aria-hidden className="agent-quick__icon" />
        <span className="agent-quick__text">
          <span className="agent-quick__label">Auto-approve inquiries</span>
          <span id={noteId} className="agent-quick__note" aria-live="polite">
            {note}
          </span>
          {/* The whole reason, for anybody who cannot hover. */}
          {unsupported && state.unsupported_reason !== null && (
            <span id={reasonId} className="sr-only">
              {state.unsupported_reason}
            </span>
          )}
        </span>
        <span className="agent-toggle" aria-hidden="true" />
      </button>

      {asking && (
        <QuickConfirm
          title={`Let ${name} pre-approve inquiries?`}
          confirm="Turn on"
          pending={save.isPending}
          onConfirm={() => save.mutate(true)}
          onClose={() => setAsking(false)}
        >
          <p className="small">
            From now on, {name} pre-approves a new Airbnb inquiry that comes through Channex when every night asked
            about is free in Habitat&rsquo;s calendar and the stay fits the room&rsquo;s minimum and maximum. It never
            sends a special offer, and inquiries from before now are left alone.
          </p>
          <p className="small muted">
            A pre-approval lets the guest book those dates at the listed price and cannot be undone from Habitat. Each
            one is in the agent&rsquo;s activity.
          </p>
        </QuickConfirm>
      )}
    </>
  )
}

interface SyncResponse {
  data: PropertyDocument[]
  meta: { queued: number; already_running: boolean }
}

/**
 * "Sync knowledge now": fetch the agent's documents again, straight away.
 *
 * The fetch runs in the background, so the button says it has started and
 * the note follows the documents until each has been read again, then says
 * when, or why it could not be.
 */
export function SyncKnowledgeAction({ agent }: { agent: AgentHubEntry }) {
  const queryClient = useQueryClient()
  const noteId = useId()
  const key = ['agent-documents', agent.property_id]

  const documents = useQuery({
    queryKey: key,
    queryFn: () => api.get<{ data: PropertyDocument[] }>(`properties/${agent.property_id}/agent/documents`),
    // Asked again while a sync is running, and not at all otherwise.
    refetchInterval: (query) => (query.state.data?.data.some((document) => document.is_syncing === true) ? 4000 : false),
  })

  const sync = useMutation({
    mutationFn: () => api.post<SyncResponse>(`properties/${agent.property_id}/agent/documents/sync`, {}),
    onSuccess: (response) => {
      queryClient.setQueryData(key, { data: response.data })
      toast(
        response.meta.already_running
          ? 'Already syncing: the documents are being read'
          : `Syncing ${response.meta.queued} ${response.meta.queued === 1 ? 'document' : 'documents'}`,
      )
    },
    onError: (error) =>
      toast('Knowledge was not synced', {
        body: error instanceof ApiError ? error.message : undefined,
        tone: 'error',
      }),
  })

  const list = documents.data?.data
  const syncing = list?.some((document) => document.is_syncing === true) ?? false
  const failed = list?.find((document) => !document.is_usable && document.failure !== null)
  const last = latest(list?.map((document) => document.checked_at) ?? [])

  let note: string
  let tone = ''
  if (sync.isPending) note = 'Starting…'
  else if (syncing) note = 'Syncing…'
  else if (sync.error !== null) {
    note = sync.error instanceof ApiError ? sync.error.message : 'Could not start'
    tone = ' is-failed'
  } else if (list === undefined) note = documents.isLoading ? 'Checking…' : 'Re-reads its documents'
  else if (list.length === 0) note = 'No document linked yet'
  else if (failed !== undefined) {
    note = `Last read failed: ${failed.failure}`
    tone = ' is-failed'
  } else if (last !== null) note = `Synced ${formatCompact(last)}`
  else note = 'Not read yet'

  return (
    <button
      type="button"
      aria-label="Sync knowledge now"
      aria-describedby={noteId}
      aria-busy={sync.isPending || syncing}
      className={`agent-quick__action${tone}`}
      disabled={sync.isPending || syncing || list?.length === 0}
      onClick={() => sync.mutate()}
    >
      <RefreshCw size={18} aria-hidden className={`agent-quick__icon${syncing || sync.isPending ? ' is-spinning' : ''}`} />
      <span className="agent-quick__text">
        <span className="agent-quick__label">Sync knowledge now</span>
        <span id={noteId} className="agent-quick__note" aria-live="polite">
          {note}
        </span>
      </span>
    </button>
  )
}

/**
 * "Run quick test": the few saved questions the test bench marks quick
 * (safety ones among them), scored the same way as the full run under the
 * test bench. Nothing is sent to anybody.
 */
export function QuickTestAction({ agent }: { agent: AgentHubEntry }) {
  const noteId = useId()

  const run = useMutation({
    mutationFn: () => api.post<{ data: AgentEvalRun }>(`properties/${agent.property_id}/agent/evaluate`, { quick: true }),
  })

  const result = run.data?.data

  let note: string
  let tone = ''
  if (run.isPending) note = 'Testing…'
  else if (run.error !== null) {
    note = run.error instanceof ApiError ? run.error.message : 'The test did not run'
    tone = ' is-failed'
  } else if (result !== undefined) {
    note = `${result.passed} of ${result.total} passed${result.unsafe > 0 ? ` · ${result.unsafe} unsafe` : ''}`
    tone = result.unsafe > 0 || result.failed > 0 ? ' is-failed' : ' is-done'
  } else note = 'A few saved answers, scored'

  return (
    <button
      type="button"
      aria-label="Run quick test"
      aria-describedby={noteId}
      aria-busy={run.isPending}
      className={`agent-quick__action${tone}`}
      disabled={run.isPending}
      onClick={() => run.mutate()}
    >
      <FlaskConical size={18} aria-hidden className="agent-quick__icon" />
      <span className="agent-quick__text">
        <span className="agent-quick__label">Run quick test</span>
        <span id={noteId} className="agent-quick__note" aria-live="polite">
          {note}
        </span>
      </span>
      {result !== undefined && !run.isPending && (
        <span className={`agent-quick__count${result.unsafe > 0 || result.failed > 0 ? ' is-bad' : ' is-good'}`} aria-hidden="true">
          {result.total === 0 ? '–' : `${Math.round((result.passed / result.total) * 100)}%`}
        </span>
      )}
    </button>
  )
}

function latest(values: (string | null)[]): string | null {
  let best: string | null = null
  let bestTime = -Infinity

  for (const value of values) {
    if (value === null) continue
    const time = Date.parse(value)
    if (!Number.isNaN(time) && time > bestTime) {
      best = value
      bestTime = time
    }
  }

  return best
}

/**
 * A small "are you sure", for the one quick action that lets the agent act
 * in public. The safe answer has the focus, and Escape or the backdrop
 * cancels.
 */
function QuickConfirm({
  title,
  confirm,
  pending,
  onConfirm,
  onClose,
  children,
}: {
  title: string
  confirm: string
  pending: boolean
  onConfirm: () => void
  onClose: () => void
  children: ReactNode
}) {
  const titleId = useId()
  const cancel = useRef<HTMLButtonElement>(null)

  useEffect(() => {
    const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
    cancel.current?.focus()

    return () => {
      if (opener?.isConnected === true) opener.focus()
    }
  }, [])

  useEffect(() => {
    function onKey(event: KeyboardEvent) {
      if (event.key === 'Escape' && !pending) onClose()
    }

    window.addEventListener('keydown', onKey)

    return () => window.removeEventListener('keydown', onKey)
  }, [pending, onClose])

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={pending ? undefined : onClose}>
      <div
        className="dialog agent-switch-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header row row--between">
          <h2 id={titleId}>{title}</h2>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} disabled={pending} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>
        <div className="dialog__body stack">
          {children}
          <div className="row row--between">
            <button ref={cancel} type="button" className="btn" onClick={onClose} disabled={pending}>
              Cancel
            </button>
            <button type="button" className="btn btn--primary" onClick={onConfirm} disabled={pending}>
              {pending ? 'Saving…' : confirm}
            </button>
          </div>
        </div>
      </div>
    </div>,
    document.body,
  )
}
