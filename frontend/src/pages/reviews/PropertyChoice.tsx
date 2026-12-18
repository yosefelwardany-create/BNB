import { useEffect, useId, useRef, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ChevronRight, HardDrive, Send } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import { NewBadge } from '@/components/NewBadge'
import { ToggleButtons } from '@/components/ToggleButtons'
import type { ReplyMode, ReviewChannel, ReviewSettings, ReviewSettingsProperty } from '@/api/reviews'
import { REPLY_MODES } from '@/api/reviews'
import { formatNumber } from '@/lib/format'
import { toast } from '@/lib/toast'

type ModeOption = (typeof REPLY_MODES)[number]

interface Failure {
  property: ReviewSettingsProperty
  reason: string
}

interface Applied {
  mode: ReplyMode
  changed: ReviewSettingsProperty[]
  failed: Failure[]
  latest: ReviewSettings | null
}

function errorText(error: unknown): string {
  return error instanceof ApiError ? error.message : 'That action could not be completed.'
}

function modeOf(value: ReplyMode): ModeOption {
  return (
    REPLY_MODES.find((option) => option.value === value) ?? { value, label: value, short: value, hint: '', brief: '' }
  )
}

function countOf(count: number): string {
  return `${formatNumber(count)} ${count === 1 ? 'property' : 'properties'}`
}

/** "3 of 5", or "Every property", and what the bot does across those. */
function summarise(settings: ReviewSettings): { scope: string; bot: string } {
  const included = settings.properties.filter((property) => property.selected)
  const drafts = included.filter((property) => property.reply_mode === 'draft').length
  const automatic = included.filter((property) => property.reply_mode === 'automatic').length
  const bot = [
    drafts > 0 ? `${formatNumber(drafts)} draft` : null,
    automatic > 0 ? `${formatNumber(automatic)} automatic` : null,
  ].filter((part) => part !== null)

  return {
    scope:
      settings.property_ids === null
        ? 'Every property'
        : `${formatNumber(included.length)} of ${formatNumber(settings.properties.length)}`,
    bot: `bot replies: ${bot.length === 0 ? 'off' : bot.join(', ')}`,
  }
}

/**
 * "Which properties": what the Reviews screen shows and adds up, which reviews
 * are imported, and which the bot may answer, kept for the account, with each
 * property's bot replies beside it.
 *
 * One line that opens onto a dense table, a row per property. The line says
 * what is chosen ("3 of 5 · bot replies: 1 draft"), so it can stay closed once
 * a choice has been made and the reviews come first. It starts open on an
 * account where nothing has been chosen yet, so the choice is found.
 *
 * "Apply to all" sets one mode on every included property through the same
 * per-property endpoint, one at a time, and reports the result once. Turning
 * more than one property to Automatic asks first, naming how many.
 */
export function PropertyChoice({
  settings,
  mayChoose,
  onSaved,
}: {
  settings: ReviewSettings
  mayChoose: boolean
  onSaved: (settings: ReviewSettings) => void
}) {
  const queryClient = useQueryClient()
  const id = useId()
  const titleId = `${id}-title`
  const bodyId = `${id}-body`
  const applyId = `${id}-apply`
  const confirmId = `${id}-confirm`

  const included = settings.properties.filter((property) => property.selected)
  const selected = included.map((property) => property.id)
  const everyIncluded = selected.length === settings.properties.length
  const someIncluded = selected.length > 0 && !everyIncluded

  const [open, setOpen] = useState(
    () => settings.property_ids === null && settings.properties.every((property) => property.reply_mode === 'off'),
  )
  const [applyMode, setApplyMode] = useState<ReplyMode | ''>('')
  const [confirming, setConfirming] = useState<ReplyMode | null>(null)
  const [failures, setFailures] = useState<Failure[]>([])
  const applyRow = useRef<HTMLDivElement>(null)
  const applyButton = useRef<HTMLButtonElement>(null)
  const cancelButton = useRef<HTMLButtonElement>(null)

  const choose = useMutation({
    mutationFn: (propertyIds: string[]) =>
      api.put<{ data: ReviewSettings }>('review-settings/properties', { property_ids: propertyIds }),
    onSuccess: (answer) => onSaved(answer.data),
  })

  const mode = useMutation({
    mutationFn: ({ property, value }: { property: ReviewSettingsProperty; value: ReplyMode }) =>
      api.put<{ data: ReviewSettings }>(`review-settings/properties/${property.id}`, { mode: value }),
    onSuccess: (answer) => onSaved(answer.data),
  })

  const applyToAll = useMutation({
    mutationFn: async ({ value, targets }: { value: ReplyMode; targets: ReviewSettingsProperty[] }) => {
      const result: Applied = { mode: value, changed: targets, failed: [], latest: null }

      // One at a time: each answer is the whole of the settings, so the last
      // one to land holds every change before it.
      for (const property of targets) {
        try {
          const answer = await api.put<{ data: ReviewSettings }>(`review-settings/properties/${property.id}`, {
            mode: value,
          })
          result.latest = answer.data
        } catch (error) {
          result.failed.push({ property, reason: errorText(error) })
        }
      }

      return result
    },
    onSuccess: (result) => {
      const label = modeOf(result.mode).label
      const done = result.changed.length - result.failed.length
      const missed = result.failed.map(({ property, reason }) => `${property.name} (${reason})`).join(', ')

      if (result.latest !== null) onSaved(result.latest)
      // What did not save is read back rather than guessed at.
      if (result.failed.length > 0) void queryClient.invalidateQueries({ queryKey: ['review-settings'] })

      setFailures(result.failed)
      setApplyMode('')

      if (result.failed.length === 0) {
        toast(`Bot replies: ${label} on ${countOf(done)}`)
      } else if (done > 0) {
        toast(`Bot replies: ${label} on ${formatNumber(done)} of ${countOf(result.changed.length)}`, {
          body: `Not changed: ${missed}.`,
          tone: 'error',
        })
      } else {
        toast('Bot replies were not changed', { body: `Not changed: ${missed}.`, tone: 'error' })
      }
    },
  })

  const busy = choose.isPending || mode.isPending || applyToAll.isPending
  const error = choose.error ?? mode.error ?? applyToAll.error
  const savingRow = mode.isPending ? mode.variables : undefined

  // The question takes the focus, so a keyboard lands on it.
  useEffect(() => {
    if (confirming !== null) cancelButton.current?.focus()
  }, [confirming])

  const toggle = (property: ReviewSettingsProperty, on: boolean) => {
    const next = on ? [...selected, property.id] : selected.filter((propertyId) => propertyId !== property.id)
    setFailures([])
    // Every property chosen is the same as none chosen: every property,
    // including ones added later.
    choose.mutate(next.length === settings.properties.length ? [] : next)
  }

  const changeMode = (property: ReviewSettingsProperty, value: ReplyMode) => {
    setFailures([])
    mode.mutate({ property, value })
  }

  // Only the included properties not already on that mode change.
  const targetsFor = (value: ReplyMode) => included.filter((property) => property.reply_mode !== value)
  const pending = confirming === null ? [] : targetsFor(confirming)

  const requestApply = () => {
    if (applyMode === '' || busy) return
    const targets = targetsFor(applyMode)
    setFailures([])

    if (targets.length === 0) {
      toast(`Every included property is already on ${modeOf(applyMode).label}`)
      setApplyMode('')
      return
    }

    if (applyMode === 'automatic' && targets.length > 1) {
      setConfirming(applyMode)
      return
    }

    applyToAll.mutate({ value: applyMode, targets })
  }

  const confirmApply = () => {
    if (confirming === null || busy) return
    const targets = targetsFor(confirming)
    setConfirming(null)
    // The question leaves with its buttons; the keyboard goes back to the choice.
    applyRow.current?.querySelector<HTMLElement>('[aria-pressed="true"]')?.focus()
    if (targets.length > 0) applyToAll.mutate({ value: confirming, targets })
  }

  const cancelApply = () => {
    setConfirming(null)
    applyButton.current?.focus()
  }

  const summary = summarise(settings)

  return (
    <section className="card review-scope mb-3" aria-labelledby={titleId}>
      <div className="review-scope__header">
        <h2 className="review-scope__heading">
          <button
            type="button"
            className="review-scope__toggle"
            aria-expanded={open}
            aria-controls={bodyId}
            onClick={() => setOpen((current) => !current)}
          >
            <ChevronRight size={16} className="review-scope__chevron" aria-hidden />
            <span id={titleId} className="review-scope__title">
              Which properties
            </span>
            <NewBadge feature="reviews-property-table" />{' '}
            {/* The spaces are for the name read aloud; the layout spaces them. */}
            <span className="review-scope__summary">
              <span aria-hidden="true">·</span> <span>{summary.scope}</span> <span aria-hidden="true">·</span>{' '}
              <span>{summary.bot}</span>
            </span>
          </button>
        </h2>
        <span className="review-scope__status small faint" role="status">
          {busy ? 'Saving…' : ''}
        </span>
      </div>

      {open && (
        <div id={bodyId} className="review-scope__body">
          <div className="review-scope__toolbar">
            <p className="review-scope__lede small faint">
              What this screen shows and adds up, which reviews are brought in from the channels, and which
              the bot may answer. Kept for the whole account.
            </p>

            {settings.can_choose_reply_mode && (
              <div
                ref={applyRow}
                className="review-scope__apply row--wrap"
                role="group"
                aria-label="Bot replies for every included property"
              >
                <span id={applyId} className="small strong muted nowrap">
                  Apply to all
                </span>
                {/* The modes as buttons, none lit until one is picked; Apply does it. */}
                <ToggleButtons
                  labelledBy={applyId}
                  value={applyMode === '' ? null : applyMode}
                  options={REPLY_MODES.map((option) => ({ value: option.value, label: option.short, title: option.hint }))}
                  onChange={(value) => {
                    setApplyMode(value)
                    setConfirming(null)
                  }}
                />
                <button
                  ref={applyButton}
                  type="button"
                  className="btn btn--sm"
                  disabled={applyMode === '' || busy}
                  onClick={requestApply}
                >
                  Apply
                </button>
              </div>
            )}
          </div>

          {!settings.ai_live && (
            <div className="notice notice--info small">
              No live AI is set up, so the bot writes a plain template and every draft waits for a person,
              whatever the mode.
            </div>
          )}

          {error !== null && (
            <div className="notice notice--error small" role="alert">
              {errorText(error)}
            </div>
          )}

          {failures.length > 0 && (
            <div className="notice notice--error small" role="alert">
              Not changed: {failures.map(({ property, reason }) => `${property.name} (${reason})`).join(', ')}.
            </div>
          )}

          {confirming !== null && (
            <div
              className="notice notice--warning review-scope__confirm"
              role="alertdialog"
              aria-label="Turn on automatic replies"
              aria-describedby={confirmId}
              onKeyDown={(event) => {
                if (event.key === 'Escape') cancelApply()
              }}
            >
              <p id={confirmId} className="small">
                Turn on <strong>Automatic</strong> bot replies for <strong>{countOf(pending.length)}</strong>? The
                bot then posts on its own wherever nothing about the stay looks wrong; anything else still waits
                for a person.
              </p>
              <div className="row">
                <button type="button" className="btn btn--sm btn--primary" disabled={busy} onClick={confirmApply}>
                  Turn on for {countOf(pending.length)}
                </button>
                <button ref={cancelButton} type="button" className="btn btn--sm btn--ghost" onClick={cancelApply}>
                  Cancel
                </button>
              </div>
            </div>
          )}

          <div className="review-scope__grid">
            <table className="review-scope__table">
              <thead>
                <tr>
                  <th scope="col" className="review-scope__check">
                    <label
                      className="review-scope__all"
                      title={
                        everyIncluded
                          ? 'Every property is included. Untick one below to leave it out.'
                          : 'Include every property'
                      }
                    >
                      <input
                        ref={(element) => {
                          if (element !== null) element.indeterminate = someIncluded
                        }}
                        type="checkbox"
                        checked={everyIncluded}
                        // None chosen reads as every one, so "none" is not a
                        // choice: from all, untick the ones to leave out.
                        disabled={!mayChoose || everyIncluded}
                        aria-disabled={busy || undefined}
                        onChange={() => {
                          if (!busy) {
                            setFailures([])
                            choose.mutate([])
                          }
                        }}
                      />
                      <span className="review-scope__all-text">All properties</span>
                    </label>
                  </th>
                  <th scope="col">Property</th>
                  <th scope="col">Replies go to</th>
                  <th scope="col">Bot replies</th>
                </tr>
              </thead>
              <tbody>
                {settings.properties.map((property) => {
                  const isLast = property.selected && selected.length === 1
                  const checkId = `${id}-include-${property.id}`

                  return (
                    <tr key={property.id} className={property.selected ? undefined : 'is-left-out'}>
                      <td className="review-scope__check">
                        <input
                          id={checkId}
                          type="checkbox"
                          checked={property.selected}
                          disabled={!mayChoose || isLast}
                          aria-disabled={busy || undefined}
                          title={isLast ? 'At least one property stays chosen.' : undefined}
                          onChange={(event) => {
                            if (!busy) toggle(property, event.target.checked)
                          }}
                        />
                      </td>
                      <td className="review-scope__name">
                        <label htmlFor={checkId}>{property.name}</label>
                      </td>
                      <td className="review-scope__where">
                        <ReplyTargets channels={property.channels} />
                      </td>
                      <td className="review-scope__mode">
                        {settings.can_choose_reply_mode ? (
                          <ModeSwitch
                            property={property}
                            busy={busy}
                            saving={savingRow?.property.id === property.id ? savingRow.value : null}
                            onChoose={(value) => changeMode(property, value)}
                          />
                        ) : (
                          <span
                            className={`mode-badge mode-badge--${property.reply_mode}`}
                            title={modeOf(property.reply_mode).hint}
                          >
                            {modeOf(property.reply_mode).label}
                          </span>
                        )}
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>

          <p className="review-scope__legend small faint">
            {REPLY_MODES.map((option) => (
              <span key={option.value}>
                <span className={`mode-dot mode-dot--${option.value}`} aria-hidden="true" />
                <strong>{option.short}</strong> {option.brief}
              </span>
            ))}
          </p>
        </div>
      )}
    </section>
  )
}

/**
 * Off, Draft or Auto for one property: three small toggle buttons, the one in
 * force pressed. Each says what it does on hover. While a save is out the
 * buttons stay focusable but do nothing, so a keyboard keeps its place.
 */
function ModeSwitch({
  property,
  busy,
  saving,
  onChoose,
}: {
  property: ReviewSettingsProperty
  busy: boolean
  saving: ReplyMode | null
  onChoose: (value: ReplyMode) => void
}) {
  return (
    <div
      className="mode-switch"
      role="group"
      aria-label={`Bot replies for ${property.name}`}
      aria-busy={saving !== null || undefined}
    >
      {REPLY_MODES.map((option) => {
        const pressed = option.value === property.reply_mode

        return (
          <button
            key={option.value}
            type="button"
            className={`mode-switch__option mode-switch__option--${option.value}`}
            aria-pressed={pressed}
            aria-disabled={busy || undefined}
            data-saving={saving === option.value || undefined}
            title={option.hint}
            onClick={() => {
              if (!busy && !pressed) onChoose(option.value)
            }}
          >
            {option.short}
          </button>
        )
      })}
    </div>
  )
}

/** Where a reply to this property's reviews goes, a badge per channel. */
function ReplyTargets({ channels }: { channels: ReviewChannel[] }) {
  if (channels.length === 0) return <span className="small faint">No channel connected</span>

  return (
    <span className="reply-targets">
      {channels.map((channel, index) => (
        <span
          // Two connections to the same channel are two badges.
          key={`${channel.channel}-${index}`}
          className={`reply-target reply-target--${channel.posts_replies ? 'posts' : 'local'}`}
          title={
            channel.posts_replies
              ? `A reply is posted on ${channel.name}.`
              : `${channel.name} takes no replies from here: a reply is kept here only.`
          }
        >
          {channel.posts_replies ? <Send size={11} aria-hidden /> : <HardDrive size={11} aria-hidden />}
          {channel.name}: {channel.posts_replies ? 'posted there' : 'saved here only'}
        </span>
      ))}
    </span>
  )
}
