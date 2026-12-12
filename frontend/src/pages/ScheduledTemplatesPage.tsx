import { useId, useState } from 'react'
import { createPortal } from 'react-dom'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, CalendarClock, Plus, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { ScheduledTemplate, ScheduledTemplatePreview, ScheduleTimingRule } from '@/api/scheduling'
import { QueryState } from '@/components/QueryState'
import { StayPresets } from '@/components/StayPresets'
import { useAuth } from '@/lib/auth'
import { formatDay, formatMoment, zoneLabel } from '@/lib/datetime'
import { usePropertyOptions } from '@/lib/options'
import { toast } from '@/lib/toast'

interface TemplateList {
    data: ScheduledTemplate[]
    meta: { vocabulary: Record<string, Record<string, string>> }
}

type Anchor = 'check_in' | 'check_out' | 'absolute'

interface Draft {
    name: string
    propertyId: string
    body: string
    anchor: Anchor
    days: number
    direction: 'before' | 'after'
    time: string
    at: string
}

const EMPTY: Draft = {
    name: '',
    propertyId: '',
    body: 'Hi {{ guest.first_name }}, ',
    anchor: 'check_in',
    days: 1,
    direction: 'before',
    time: '10:00',
    at: '',
}

function draftTiming(draft: Draft): ScheduleTimingRule {
    if (draft.anchor === 'absolute') {
        return {
            anchor: 'absolute',
            offset_minutes: 0,
            time: null,
            at: draft.at.replace('T', ' '),
        }
    }

    const minutes = draft.days * 1440

    return {
        anchor: draft.anchor,
        offset_minutes: draft.direction === 'before' ? -minutes : minutes,
        time: draft.time === '' ? null : draft.time,
        at: null,
    }
}

function fromTemplate(template: ScheduledTemplate): Draft {
    const timing = template.timing

    return {
        name: template.name,
        propertyId: template.property?.id ?? '',
        body: template.body,
        anchor: timing?.anchor === 'absolute' || timing?.anchor === 'check_out' ? timing.anchor : 'check_in',
        days: Math.abs(Math.trunc((timing?.offset_minutes ?? 0) / 1440)),
        direction: (timing?.offset_minutes ?? 0) < 0 ? 'before' : 'after',
        time: timing?.time ?? '',
        at: (timing?.at ?? '').replace(' ', 'T'),
    }
}

/**
 * Messages written once for a property and sent at a point of every stay.
 *
 * Writing one sends nothing. Each is switched on per property by a person,
 * after a preview of exactly who would get it and when; from then on every
 * upcoming booking there gets it once, in that person's name, and each queued
 * message can be changed or cancelled in its thread like any other.
 */
export function ScheduledTemplatesPage() {
    const { can } = useAuth()
    const queryClient = useQueryClient()
    const [editing, setEditing] = useState<ScheduledTemplate | 'new' | null>(null)
    const [applying, setApplying] = useState<ScheduledTemplate | null>(null)

    const list = useQuery({
        queryKey: ['scheduled-templates'],
        queryFn: () => api.get<TemplateList>('scheduled-templates'),
    })

    const refresh = () =>
        void queryClient.invalidateQueries({
            queryKey: ['scheduled-templates'],
        })

    const switchOff = useMutation({
        mutationFn: ({ template, propertyId }: { template: ScheduledTemplate; propertyId: string }) =>
            api.post<{ message: string }>(`scheduled-templates/${template.id}/deactivate`, { property_id: propertyId }),
        onSuccess: (result) => {
            refresh()
            toast(result.message)
        },
    })

    const manage = can('templates.manage')
    const templates = list.data?.data ?? []

    return (
        <>
            <div className="page-header">
                <div>
                    <Link to="/inbox" className="small row">
                        <ArrowLeft size={14} aria-hidden /> Inbox
                    </Link>
                    <h1>Scheduled templates</h1>
                    <div className="page-header__subtitle">
                        Written once for a property, sent at a point of each stay. Nothing is sent until somebody
                        switches a template on for a property.
                    </div>
                </div>
                {manage && (
                    <button type="button" className="btn btn--primary btn--sm" onClick={() => setEditing('new')}>
                        <Plus size={15} aria-hidden /> New scheduled template
                    </button>
                )}
            </div>

            {/* Round 8: three ready-made stay messages, each added switched off. */}
            {manage && <StayPresets />}

            <QueryState
                isLoading={list.isLoading}
                error={list.error}
                isEmpty={templates.length === 0}
                emptyTitle="No scheduled templates yet"
                emptyBody="Write one for a property, for example the day before check-in at 10:00 with the arrival details."
            >
                <div className="stack">
                    {templates.map((template) => (
                        <article key={template.id} className="card card__body" aria-label={template.name}>
                            <div className="row row--between wrap">
                                <div>
                                    <h2>{template.name}</h2>
                                    <div className="small faint row">
                                        <CalendarClock size={13} aria-hidden />
                                        {template.timing_label ?? 'No time set'}
                                        {template.property !== null && ` · written for ${template.property.name}`}
                                    </div>
                                </div>
                                {manage && (
                                    <span className="row">
                                        <button
                                            type="button"
                                            className="btn btn--sm btn--ghost"
                                            onClick={() => setEditing(template)}
                                        >
                                            Edit
                                        </button>
                                        <button
                                            type="button"
                                            className="btn btn--sm"
                                            onClick={() => setApplying(template)}
                                        >
                                            Apply to…
                                        </button>
                                    </span>
                                )}
                            </div>

                            <p className="scheduled__body mt-2">{template.body}</p>

                            <div className="row wrap mt-2" aria-label="Switched on for">
                                {template.activations.length === 0 ? (
                                    <span className="small faint">
                                        Off everywhere. It sends nothing until it is switched on for a property.
                                    </span>
                                ) : (
                                    template.activations.map((activation) => (
                                        <span key={activation.property.id} className="template-activation small">
                                            <strong>{activation.property.name}</strong>
                                            <span className="faint">
                                                {' '}
                                                · on since {formatDay(activation.activated_at)}
                                                {activation.activated_by !== null &&
                                                    ` by ${activation.activated_by.name}`}
                                            </span>
                                            {manage && (
                                                <button
                                                    type="button"
                                                    className="btn btn--ghost btn--sm"
                                                    aria-label={`Switch off for ${activation.property.name ?? 'this property'}`}
                                                    disabled={switchOff.isPending}
                                                    onClick={() => {
                                                        if (
                                                            window.confirm(
                                                                `Switch "${template.name}" off for ${activation.property.name ?? 'this property'}? Messages it queued there that have not gone are cancelled.`,
                                                            )
                                                        ) {
                                                            switchOff.mutate({
                                                                template,
                                                                propertyId: activation.property.id,
                                                            })
                                                        }
                                                    }}
                                                >
                                                    <X size={13} aria-hidden />
                                                </button>
                                            )}
                                        </span>
                                    ))
                                )}
                            </div>
                            {template.waiting > 0 && (
                                <div className="small faint mt-1">
                                    {template.waiting} {template.waiting === 1 ? 'message' : 'messages'} waiting to go.
                                </div>
                            )}
                        </article>
                    ))}
                </div>
            </QueryState>

            {editing !== null && (
                <TemplateEditor
                    template={editing === 'new' ? null : editing}
                    vocabulary={list.data?.meta.vocabulary ?? {}}
                    onClose={() => setEditing(null)}
                    onSaved={refresh}
                />
            )}

            {applying !== null && (
                <ApplyDialog template={applying} onClose={() => setApplying(null)} onApplied={refresh} />
            )}
        </>
    )
}

function TemplateEditor({
    template,
    vocabulary,
    onClose,
    onSaved,
}: {
    template: ScheduledTemplate | null
    vocabulary: Record<string, Record<string, string>>
    onClose: () => void
    onSaved: () => void
}) {
    const uid = useId()
    const { options: properties } = usePropertyOptions()
    const [draft, setDraft] = useState<Draft>(template === null ? EMPTY : fromTemplate(template))

    const save = useMutation({
        mutationFn: () => {
            const payload = {
                name: draft.name,
                body: draft.body,
                property_id: draft.propertyId,
                timing: draftTiming(draft),
            }
            return template === null
                ? api.post('scheduled-templates', payload)
                : api.patch(`scheduled-templates/${template.id}`, payload)
        },
        onSuccess: () => {
            onSaved()
            onClose()
            toast(template === null ? 'Saved. It is off until you apply it to a property.' : 'Saved.')
        },
    })

    const error = save.error instanceof ApiError ? save.error : null
    const canSave =
        draft.name.trim() !== '' &&
        draft.propertyId !== '' &&
        draft.body.trim() !== '' &&
        (draft.anchor !== 'absolute' || draft.at !== '')

    return createPortal(
        <div className="dialog-backdrop" role="presentation" onClick={onClose}>
            <div
                className="dialog dialog--wide"
                role="dialog"
                aria-modal="true"
                aria-label={template === null ? 'New scheduled template' : 'Edit scheduled template'}
                onClick={(event) => event.stopPropagation()}
            >
                <header className="dialog__header row row--between">
                    <div>
                        <h2>{template === null ? 'New scheduled template' : `Edit “${template.name}”`}</h2>
                        <p className="small muted">Saving sends nothing. Apply it to a property to switch it on.</p>
                    </div>
                    <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
                        <X size={16} aria-hidden />
                    </button>
                </header>

                <form
                    className="dialog__body stack"
                    onSubmit={(event) => {
                        event.preventDefault()
                        if (canSave) save.mutate()
                    }}
                >
                    {error !== null && (
                        <div className="notice notice--error" role="alert">
                            {['body', 'timing', 'property_id', 'name']
                                .map((field) => error.fieldError(field))
                                .filter(Boolean)
                                .join(' ') || error.message}
                        </div>
                    )}

                    <div className="grid grid--two">
                        <div className="field">
                            <label className="field__label" htmlFor={`${uid}-name`}>
                                Name
                            </label>
                            <input
                                id={`${uid}-name`}
                                value={draft.name}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        name: event.target.value,
                                    })
                                }
                            />
                        </div>
                        <div className="field">
                            <label className="field__label" htmlFor={`${uid}-property`}>
                                Written for
                            </label>
                            <select
                                id={`${uid}-property`}
                                value={draft.propertyId}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        propertyId: event.target.value,
                                    })
                                }
                            >
                                <option value="">Choose a property</option>
                                {properties.map((option) => (
                                    <option key={option.value} value={option.value}>
                                        {option.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <fieldset className="field">
                        <legend className="field__label">When it is sent</legend>
                        <div className="row wrap">
                            <select
                                aria-label="Counted from"
                                value={draft.anchor}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        anchor: event.target.value as Anchor,
                                    })
                                }
                            >
                                <option value="check_in">Relative to check-in</option>
                                <option value="check_out">Relative to check-out</option>
                                <option value="absolute">On a date</option>
                            </select>

                            {draft.anchor === 'absolute' ? (
                                <input
                                    type="datetime-local"
                                    aria-label="Date and time"
                                    value={draft.at}
                                    onChange={(event) =>
                                        setDraft({
                                            ...draft,
                                            at: event.target.value,
                                        })
                                    }
                                />
                            ) : (
                                <>
                                    <input
                                        type="number"
                                        min={0}
                                        max={60}
                                        aria-label="Days"
                                        className="schedule-picker__amount"
                                        value={draft.days}
                                        onChange={(event) =>
                                            setDraft({
                                                ...draft,
                                                days: Math.max(0, Math.min(60, Number(event.target.value) || 0)),
                                            })
                                        }
                                    />
                                    <span className="small">{draft.days === 1 ? 'day' : 'days'}</span>
                                    <select
                                        aria-label="Before or after"
                                        value={draft.direction}
                                        onChange={(event) =>
                                            setDraft({
                                                ...draft,
                                                direction: event.target.value as Draft['direction'],
                                            })
                                        }
                                    >
                                        <option value="before">before</option>
                                        <option value="after">after</option>
                                    </select>
                                    <span className="small">
                                        {draft.anchor === 'check_in' ? 'check-in' : 'check-out'} at
                                    </span>
                                    <input
                                        type="time"
                                        aria-label="Time of day"
                                        value={draft.time}
                                        onChange={(event) =>
                                            setDraft({
                                                ...draft,
                                                time: event.target.value,
                                            })
                                        }
                                    />
                                </>
                            )}
                        </div>
                        <p className="small faint">
                            On each property&apos;s own clock.
                            {draft.anchor === 'absolute' && ' A date reaches the guests staying on it.'}
                            {draft.anchor !== 'absolute' &&
                                draft.time === '' &&
                                ' With no time, it follows the check-in or check-out time.'}
                        </p>
                    </fieldset>

                    <div className="field">
                        <label className="field__label" htmlFor={`${uid}-body`}>
                            Message
                        </label>
                        <textarea
                            id={`${uid}-body`}
                            rows={6}
                            value={draft.body}
                            onChange={(event) => setDraft({ ...draft, body: event.target.value })}
                        />
                        <details className="small mt-1">
                            <summary>Words filled in for each guest</summary>
                            {Object.entries(vocabulary).map(([group, entries]) => (
                                <div key={group} className="mt-1">
                                    <strong>{group}</strong>
                                    <div className="row wrap">
                                        {Object.entries(entries).map(([name, description]) => (
                                            <button
                                                key={name}
                                                type="button"
                                                className="btn btn--ghost btn--sm"
                                                title={description}
                                                onClick={() =>
                                                    setDraft({
                                                        ...draft,
                                                        body: `${draft.body}{{ ${name} }}`,
                                                    })
                                                }
                                            >
                                                {`{{ ${name} }}`}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </details>
                    </div>

                    <div className="row row--between">
                        <span />
                        <span className="row">
                            <button type="button" className="btn btn--sm" onClick={onClose}>
                                Cancel
                            </button>
                            <button
                                type="submit"
                                className="btn btn--sm btn--primary"
                                disabled={!canSave || save.isPending}
                            >
                                {save.isPending ? 'Saving…' : 'Save'}
                            </button>
                        </span>
                    </div>
                </form>
            </div>
        </div>,
        document.body,
    )
}

const SKIP_REASONS: Record<keyof ScheduledTemplatePreview['skipped'], string> = {
    history: 'conversation is from before go-live, so it is left as history',
    time_passed: 'the time has already passed',
    already_queued: 'already queued or cancelled before',
    no_conversation: 'no conversation yet (picked up when one starts)',
}

/**
 * Switch a template on for properties: choose them, see exactly who would get
 * it and when, then confirm.
 */
function ApplyDialog({
    template,
    onClose,
    onApplied,
}: {
    template: ScheduledTemplate
    onClose: () => void
    onApplied: () => void
}) {
    const { can } = useAuth()
    const { options: properties } = usePropertyOptions()
    const [chosen, setChosen] = useState<string[]>(() => {
        const on = template.activations.map((activation) => activation.property.id)
        return on.length > 0 ? on : template.property !== null ? [template.property.id] : []
    })
    const [checked, setChecked] = useState(false)

    const preview = useMutation({
        mutationFn: () =>
            api.post<{ data: ScheduledTemplatePreview }>(`scheduled-templates/${template.id}/preview`, {
                property_ids: chosen,
            }),
        onSuccess: () => setChecked(false),
    })

    const activate = useMutation({
        mutationFn: () =>
            api.post<{ message: string }>(`scheduled-templates/${template.id}/activate`, {
                property_ids: chosen,
                confirm: true,
            }),
        onSuccess: (result) => {
            onApplied()
            onClose()
            toast(result.message)
        },
    })

    const result = preview.data?.data
    const mayActivate = can('messages.send')
    const error = activate.error ?? preview.error

    return createPortal(
        <div className="dialog-backdrop" role="presentation" onClick={onClose}>
            <div
                className="dialog dialog--wide"
                role="dialog"
                aria-modal="true"
                aria-label="Apply to properties"
                onClick={(event) => event.stopPropagation()}
            >
                <header className="dialog__header row row--between">
                    <div>
                        <h2>Apply “{template.name}”</h2>
                        <p className="small muted">{template.timing_label}. Messages go out in your name.</p>
                    </div>
                    <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
                        <X size={16} aria-hidden />
                    </button>
                </header>

                <div className="dialog__body stack">
                    {error !== null && (
                        <div className="notice notice--error" role="alert">
                            {error instanceof ApiError ? error.message : 'That could not be done.'}
                        </div>
                    )}

                    <fieldset className="field">
                        <legend className="field__label">Properties</legend>
                        <div className="template-properties">
                            {properties.map((option) => (
                                <label key={option.value} className="row small">
                                    <input
                                        type="checkbox"
                                        checked={chosen.includes(option.value)}
                                        onChange={(event) => {
                                            preview.reset()
                                            setChosen(
                                                event.target.checked
                                                    ? [...chosen, option.value]
                                                    : chosen.filter((id) => id !== option.value),
                                            )
                                        }}
                                    />
                                    {option.label}
                                </label>
                            ))}
                        </div>
                    </fieldset>

                    <div>
                        <button
                            type="button"
                            className="btn btn--sm"
                            disabled={chosen.length === 0 || preview.isPending}
                            onClick={() => preview.mutate()}
                        >
                            {preview.isPending ? 'Checking…' : 'Preview who would get it'}
                        </button>
                    </div>

                    {result !== undefined && (
                        <section aria-label="Preview" className="stack">
                            <p>
                                <strong>
                                    {result.will_queue} {result.will_queue === 1 ? 'guest' : 'guests'}
                                </strong>{' '}
                                would get it now; each new booking gets it too.
                            </p>
                            {Object.entries(result.skipped)
                                .filter(([, count]) => count > 0)
                                .map(([reason, count]) => (
                                    <div key={reason} className="small faint">
                                        {count} skipped: {SKIP_REASONS[reason as keyof typeof SKIP_REASONS]}
                                    </div>
                                ))}
                            {result.sample.length > 0 && (
                                <div className="table-wrap">
                                    <table className="data small">
                                        <thead>
                                            <tr>
                                                <th>Guest</th>
                                                <th>Stay</th>
                                                <th>Sends</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {result.sample.map((row) => (
                                                <tr key={row.reservation_id}>
                                                    <td>
                                                        {row.guest_first_name ?? 'Guest'}
                                                        <div className="faint">{row.property_name}</div>
                                                    </td>
                                                    <td>
                                                        {formatDay(row.check_in)} – {formatDay(row.check_out)}
                                                    </td>
                                                    <td>
                                                        {row.send_at !== null
                                                            ? formatMoment(row.send_at, {
                                                                  timeZone: row.timezone,
                                                              })
                                                            : '—'}
                                                        <div className="faint">{zoneLabel(row.timezone)}</div>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                            {result.sample[0] !== undefined && (
                                <div>
                                    <div className="small faint">
                                        What {result.sample[0].guest_first_name ?? 'the first guest'} would read:
                                    </div>
                                    <p className="scheduled__body template-sample">{result.sample[0].body}</p>
                                </div>
                            )}

                            {mayActivate ? (
                                <>
                                    <label className="row small">
                                        <input
                                            type="checkbox"
                                            checked={checked}
                                            onChange={(event) => setChecked(event.target.checked)}
                                        />
                                        I have checked who gets it and when.
                                    </label>
                                    <div className="row row--between">
                                        <span />
                                        <button
                                            type="button"
                                            className="btn btn--primary btn--sm"
                                            disabled={!checked || activate.isPending}
                                            onClick={() => activate.mutate()}
                                        >
                                            {activate.isPending
                                                ? 'Switching on…'
                                                : `Switch on for ${chosen.length} ${chosen.length === 1 ? 'property' : 'properties'}`}
                                        </button>
                                    </div>
                                </>
                            ) : (
                                <div className="notice">
                                    Switching it on sends messages in your name; your login may not send messages.
                                </div>
                            )}
                        </section>
                    )}
                </div>
            </div>
        </div>,
        document.body,
    )
}
