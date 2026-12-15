import { useEffect, useId, useRef, useState, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Pencil, Trash2, Users, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import type { AgentGroup, AgentHubEntry } from '@/api/types'
import { AgentAvatar } from '@/components/AgentAvatar'
import { NewBadge } from '@/components/NewBadge'
import { agentName } from '@/lib/agentHub'
import {
  agentGroupsQuery,
  createGroup,
  deleteGroup,
  invalidateGroups,
  membersOn,
  updateGroup,
} from '@/lib/agentGroups'
import { toast } from '@/lib/toast'

/**
 * Named groups of agents, and the pieces that choose agents by them.
 *
 * A group is a shortcut for picking: "the Lisbon flats" ticks those agents in
 * one click, on the multi-select bar or when sharing a learning. It changes
 * nothing about the agents by existing. Somebody limited to some properties
 * sees only their members of a group, and the server keeps the others.
 */

function sameSet(a: string[], b: string[]): boolean {
  return a.length === b.length && a.every((id) => b.includes(id))
}

/**
 * One-click presets: "All agents" and every saved group. Picking replaces the
 * selection; it never switches anything.
 */
export function GroupPresets({
  agents,
  picked,
  onPick,
  label = 'Pick agents by group',
}: {
  agents: AgentHubEntry[]
  picked: string[]
  onPick: (ids: string[]) => void
  label?: string
}) {
  const groups = useQuery(agentGroupsQuery())
  const all = agents.map((agent) => agent.property_id)

  return (
    <div className="agent-presets" role="group" aria-label={label}>
      <button
        type="button"
        className="agent-preset"
        aria-pressed={all.length > 0 && sameSet(all, picked)}
        disabled={all.length === 0}
        onClick={() => onPick(all)}
      >
        All agents <span className="agent-preset__count">{all.length}</span>
      </button>
      {(groups.data ?? []).map((group) => {
        const ids = membersOn(group, agents)

        return (
          <button
            key={group.id}
            type="button"
            className="agent-preset"
            aria-pressed={ids.length > 0 && sameSet(ids, picked)}
            disabled={ids.length === 0}
            onClick={() => onPick(ids)}
          >
            {group.name} <span className="agent-preset__count">{ids.length}</span>
          </button>
        )
      })}
    </div>
  )
}

/**
 * The presets, plus saving the current selection as a group and managing
 * the groups: shown on the Agents page's multi-select bar.
 */
export function AgentGroupBar({
  agents,
  picked,
  onPick,
}: {
  agents: AgentHubEntry[]
  picked: string[]
  onPick: (ids: string[]) => void
}) {
  const [managing, setManaging] = useState<{ startWith?: string[] } | null>(null)

  return (
    <div className="agent-bulk__groups">
      <GroupPresets agents={agents} picked={picked} onPick={onPick} />
      <div className="row wrap">
        <button
          type="button"
          className="btn btn--sm btn--ghost"
          disabled={picked.length === 0}
          onClick={() => setManaging({ startWith: picked })}
        >
          Save as group
        </button>
        <button type="button" className="btn btn--sm btn--ghost" onClick={() => setManaging({})}>
          <Users size={14} aria-hidden /> Manage groups
        </button>
      </div>

      {managing !== null && (
        <AgentGroupsDialog agents={agents} startWith={managing.startWith} onClose={() => setManaging(null)} />
      )}
    </div>
  )
}

/**
 * A toggle button per agent, with its face and its property.
 *
 * Buttons rather than a list of checkboxes, so the choice reads at a glance
 * across a whole wall of agents: a chosen agent is lit, the rest are dimmed.
 * Each is a real button with aria-pressed, so Tab moves between them and
 * Space or Enter turns one on or off.
 */
export function AgentChecklist({
  agents,
  value,
  onChange,
  label,
}: {
  agents: AgentHubEntry[]
  value: string[]
  onChange: (ids: string[]) => void
  label: string
}) {
  const chosen = agents.filter((agent) => value.includes(agent.property_id)).length

  return (
    <div className="agent-checklist" role="group" aria-label={label}>
      {agents.length === 0 ? (
        <p className="small muted">No other agents to choose.</p>
      ) : (
        <>
          <div className="agent-checklist__head">
            <span className="small muted" aria-live="polite">
              {chosen} of {agents.length} chosen
            </span>
            <NewBadge feature="agent-toggle-picker" />
          </div>
          <ul className="agent-checklist__list">
            {agents.map((agent) => {
              const on = value.includes(agent.property_id)

              return (
                <li key={agent.property_id}>
                  <button
                    type="button"
                    className={`agent-toggle-pick${on ? ' is-on' : ''}`}
                    aria-pressed={on}
                    onClick={() =>
                      onChange(on ? value.filter((id) => id !== agent.property_id) : [...value, agent.property_id])
                    }
                  >
                    <span className="agent-toggle-pick__face" aria-hidden="true">
                      <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initial} size={24} />
                    </span>
                    <span className="agent-toggle-pick__who">
                      <strong>{agentName(agent)}</strong>
                      <span className="small faint">{agent.property.name}</span>
                    </span>
                    <span className="agent-toggle-pick__mark" aria-hidden="true">
                      <Check size={13} />
                    </span>
                  </button>
                </li>
              )
            })}
          </ul>
        </>
      )}
    </div>
  )
}

/**
 * A dialog on the page's top layer: the safe control has the focus, Escape
 * and the backdrop close it unless something is being saved, and the focus
 * goes back to whatever opened it.
 */
export function AgentDialog({
  title,
  description,
  busy = false,
  onClose,
  className = '',
  children,
}: {
  title: string
  description?: ReactNode
  busy?: boolean
  onClose: () => void
  className?: string
  children: ReactNode
}) {
  const titleId = useId()
  const box = useRef<HTMLDivElement>(null)

  useEffect(() => {
    const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
    // The first control that is not the close cross: usually Cancel or a field.
    const first = box.current?.querySelector<HTMLElement>(
      '.dialog__body [data-autofocus], .dialog__body input, .dialog__body button:not([disabled])',
    )
    first?.focus()

    return () => {
      if (opener?.isConnected === true) opener.focus()
    }
  }, [])

  useEffect(() => {
    function onKey(event: KeyboardEvent) {
      if (event.key === 'Escape' && !busy) onClose()
    }

    window.addEventListener('keydown', onKey)

    return () => window.removeEventListener('keydown', onKey)
  }, [busy, onClose])

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={busy ? undefined : onClose}>
      <div
        ref={box}
        className={`dialog ${className}`}
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header row row--between">
          <div>
            <h2 id={titleId}>{title}</h2>
            {description !== undefined && <p className="small muted">{description}</p>}
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} disabled={busy} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>
        <div className="dialog__body stack">{children}</div>
      </div>
    </div>,
    document.body,
  )
}

interface Draft {
  id: string | null
  name: string
  members: string[]
}

/**
 * Making, renaming, changing and deleting the account's groups.
 *
 * Opened with agents already chosen, it starts on a new group of them.
 */
export function AgentGroupsDialog({
  agents,
  startWith,
  onClose,
}: {
  agents: AgentHubEntry[]
  startWith?: string[]
  onClose: () => void
}) {
  const queryClient = useQueryClient()
  const groups = useQuery(agentGroupsQuery())
  const nameId = useId()
  const [draft, setDraft] = useState<Draft | null>(
    startWith !== undefined ? { id: null, name: '', members: startWith } : null,
  )
  const [deleting, setDeleting] = useState<string | null>(null)

  const save = useMutation({
    mutationFn: (value: Draft) =>
      value.id === null
        ? createGroup(value.name.trim(), value.members)
        : updateGroup(value.id, { name: value.name.trim(), property_ids: value.members }),
    onSuccess: (response, value) => {
      invalidateGroups(queryClient)
      toast(value.id === null ? `Group “${response.data.name}” saved` : `Group “${response.data.name}” updated`)
      setDraft(null)
    },
  })

  const remove = useMutation({
    mutationFn: (id: string) => deleteGroup(id),
    onSuccess: () => {
      invalidateGroups(queryClient)
      setDeleting(null)
      toast('Group deleted. The agents in it are unchanged.')
    },
  })

  const byId = new Map(agents.map((agent) => [agent.property_id, agent]))
  const busy = save.isPending || remove.isPending

  return (
    <AgentDialog
      title={draft === null ? 'Groups of agents' : draft.id === null ? 'New group' : `Edit “${groupName(groups.data, draft.id)}”`}
      description="A group picks several agents in one click. It changes nothing about them by itself."
      busy={busy}
      onClose={onClose}
      className="agent-groups-dialog"
    >
      {draft !== null ? (
        <form
          className="stack"
          onSubmit={(event) => {
            event.preventDefault()
            save.mutate(draft)
          }}
        >
          <label className="field" htmlFor={nameId}>
            <span className="field__label">Group name</span>
            <input
              id={nameId}
              type="text"
              value={draft.name}
              maxLength={80}
              placeholder="The Lisbon flats"
              onChange={(event) => setDraft({ ...draft, name: event.target.value })}
            />
          </label>

          <AgentChecklist
            agents={agents}
            value={draft.members}
            onChange={(members) => setDraft({ ...draft, members })}
            label="Agents in this group"
          />

          {save.error !== null && (
            <div className="notice notice--error small" role="alert">
              {save.error instanceof ApiError ? save.error.message : 'The group could not be saved.'}
            </div>
          )}

          <div className="row row--between">
            <button type="button" className="btn" onClick={() => setDraft(null)} disabled={busy}>
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn--primary"
              disabled={busy || draft.name.trim() === '' || draft.members.length === 0}
            >
              {save.isPending ? 'Saving…' : `Save group of ${draft.members.length}`}
            </button>
          </div>
        </form>
      ) : (
        <>
          {groups.error !== null && (
            <div className="notice notice--error small" role="alert">
              {groups.error instanceof ApiError ? groups.error.message : 'The groups could not be loaded.'}
            </div>
          )}

          {groups.isLoading ? (
            <p className="small muted">Loading…</p>
          ) : (groups.data ?? []).length === 0 ? (
            <p className="small muted">No groups yet. Make one for agents you often change together.</p>
          ) : (
            <ul className="agent-groups__list" aria-label="Saved groups">
              {(groups.data ?? []).map((group) => {
                const names = group.property_ids
                  .map((id) => byId.get(id))
                  .filter((agent): agent is AgentHubEntry => agent !== undefined)
                  .map((agent) => agentName(agent))

                return (
                  <li key={group.id} className="agent-groups__row">
                    <div className="agent-groups__who">
                      <strong>{group.name}</strong>
                      <span className="small faint">
                        {group.property_ids.length} {group.property_ids.length === 1 ? 'agent' : 'agents'}
                        {names.length > 0 && `: ${names.slice(0, 4).join(', ')}${names.length > 4 ? ', …' : ''}`}
                      </span>
                    </div>
                    <div className="row">
                      <button
                        type="button"
                        className="btn btn--sm btn--ghost"
                        aria-label={`Edit ${group.name}`}
                        disabled={busy}
                        onClick={() => {
                          remove.reset()
                          setDeleting(null)
                          setDraft({ id: group.id, name: group.name, members: membersOn(group, agents) })
                        }}
                      >
                        <Pencil size={14} aria-hidden /> Edit
                      </button>
                      <button
                        type="button"
                        className="btn btn--sm btn--ghost"
                        aria-label={`Delete ${group.name}`}
                        disabled={busy}
                        onClick={() => {
                          remove.reset()
                          setDeleting(group.id)
                        }}
                      >
                        <Trash2 size={14} aria-hidden /> Delete
                      </button>
                    </div>

                    {deleting === group.id && (
                      <div className="agent-groups__confirm notice notice--warning small" role="group" aria-label={`Delete ${group.name}?`}>
                        <span>
                          Delete &ldquo;{group.name}&rdquo;? The agents in it are not changed.
                        </span>
                        {remove.error !== null && (
                          <span role="alert">
                            {remove.error instanceof ApiError ? remove.error.message : 'It could not be deleted.'}
                          </span>
                        )}
                        <span className="row">
                          <button type="button" className="btn btn--sm" onClick={() => setDeleting(null)} disabled={busy}>
                            Keep it
                          </button>
                          <button
                            type="button"
                            className="btn btn--sm btn--danger"
                            onClick={() => remove.mutate(group.id)}
                            disabled={busy}
                          >
                            {remove.isPending ? 'Deleting…' : 'Delete group'}
                          </button>
                        </span>
                      </div>
                    )}
                  </li>
                )
              })}
            </ul>
          )}

          <div className="row row--between">
            <button type="button" className="btn" onClick={onClose}>
              Close
            </button>
            <button
              type="button"
              className="btn btn--primary"
              onClick={() => setDraft({ id: null, name: '', members: [] })}
            >
              New group
            </button>
          </div>
        </>
      )}
    </AgentDialog>
  )
}

function groupName(groups: AgentGroup[] | undefined, id: string): string {
  return groups?.find((group) => group.id === id)?.name ?? 'group'
}
