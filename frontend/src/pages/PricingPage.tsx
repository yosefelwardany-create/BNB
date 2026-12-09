import { useState } from 'react'
import { createPortal } from 'react-dom'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2, X } from 'lucide-react'
import { ApiError, api } from '@/api/client'
import type { Money } from '@/api/types'
import type {
  PricingActivation,
  PricingChangePage,
  PricingMode,
  PricingNight,
  PricingPreview,
  PricingPropertyDetail,
  PricingPropertySummary,
  PricingSettingsUpdate,
  StrategyDescription,
  StrategyKey,
  StrategySettings,
} from '@/api/pricing'
import { Chip } from '@/components/Chip'
import { QueryState } from '@/components/QueryState'
import { useAuth } from '@/lib/auth'
import { formatDay, formatMoment } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'
import { toast } from '@/lib/toast'

/**
 * Manage > Pricing.
 *
 * One property at a time: its pricing mode, the strategies it uses, its
 * minimum nightly price, the next 30 nights as the engine prices them, and
 * the log of everything automatic pricing changed.
 *
 * Decisions this screen carries, so nobody has to rediscover them:
 *
 *  - Off is the default and a property only becomes Automatic through the
 *    preview: the dialog says how many nights change and by how much in
 *    total, and the server refuses the confirmation if those numbers moved
 *    since (a booking came in), rather than changing prices nobody agreed to.
 *  - The preview is of the saved settings, so it is only offered once the form
 *    is saved. Showing a preview of unsaved strategies and then applying the
 *    saved ones would make the confirmation a lie.
 *  - Reading needs `revenue.view`; every control that changes something needs
 *    `revenue.manage`, and is not rendered without it. The server checks both
 *    again.
 *  - Amounts are typed in the property's currency and sent as minor units.
 */
export function PricingPage() {
  const [chosen, setChosen] = useState<string | null>(null)
  const [listingId, setListingId] = useState<string | null>(null)

  const properties = useQuery({
    queryKey: ['pricing-properties'],
    queryFn: () => api.get<{ data: PricingPropertySummary[] }>('pricing/properties'),
  })

  const list = properties.data?.data ?? []
  const propertyId = chosen ?? list[0]?.id ?? null

  const detail = useQuery({
    queryKey: ['pricing-property', propertyId, listingId],
    queryFn: () =>
      api.get<{ data: PricingPropertyDetail }>(
        `pricing/properties/${propertyId}`,
        listingId === null ? undefined : { listing_id: listingId },
      ),
    enabled: propertyId !== null,
    placeholderData: keepPreviousData,
  })

  const data = detail.data?.data

  return (
    <>
      <div className="page-header">
        <div>
          <h1>Pricing</h1>
          <div className="page-header__subtitle">
            Automatic pricing per property. Off until you turn it on; a manual price on a night is never touched.
          </div>
        </div>

        {list.length > 0 && (
          <div className="row">
            <select
              aria-label="Property"
              value={propertyId ?? ''}
              onChange={(event) => {
                setChosen(event.target.value)
                setListingId(null)
              }}
              style={{ width: 'auto' }}
            >
              {list.map((property) => (
                <option key={property.id} value={property.id}>
                  {property.name} · {MODE_LABELS[property.mode]}
                </option>
              ))}
            </select>
            {data !== undefined && data.listings.length > 1 && (
              <select
                aria-label="Listing"
                value={data.listing_id ?? ''}
                onChange={(event) => setListingId(event.target.value)}
                style={{ width: 'auto' }}
              >
                {data.listings.map((listing) => (
                  <option key={listing.id} value={listing.id}>
                    {listing.name}
                  </option>
                ))}
              </select>
            )}
          </div>
        )}
      </div>

      <QueryState
        isLoading={properties.isLoading}
        error={properties.error}
        isEmpty={list.length === 0}
        emptyTitle="No properties"
        emptyBody="Add a property first; its pricing settings appear here."
      >
        <QueryState isLoading={detail.isLoading} error={detail.error}>
          {data !== undefined && (
            <PricingEditor key={`${data.property.id}:${JSON.stringify(data.settings)}`} detail={data} listingId={listingId} />
          )}
        </QueryState>
      </QueryState>
    </>
  )
}

const MODE_LABELS: Record<PricingMode, string> = {
  off: 'Off',
  suggest: 'Suggest only',
  automatic: 'Automatic',
}

const MODE_EXPLANATIONS: Record<PricingMode, string> = {
  off: 'Nothing automatic. Nights are priced by the base rate, your pricing rules and manual prices, as before. The minimum nightly price below still applies once you set one.',
  suggest:
    'Works out what the strategies would set and shows it in the table below. Changes no price and sends nothing to any channel.',
  automatic:
    'Applies the strategies to the coming nights and sends the changed prices to the connected channels. Recomputed after the property’s midnight and after every booking or cancellation. Every change is logged and can be reverted.',
}

interface Draft {
  mode: PricingMode
  minimum: string
  fixedCosts: string
  strategies: StrategySettings
}

function PricingEditor({ detail, listingId }: { detail: PricingPropertyDetail; listingId: string | null }) {
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const canManage = can('revenue.manage') && detail.can_manage
  const currency = detail.property.currency
  const saved = detail.settings

  const initial: Draft = {
    mode: saved.mode,
    minimum: toDecimalInput(saved.minimum_nightly_rate),
    fixedCosts: toDecimalInput(saved.fixed_costs_per_night),
    strategies: saved.strategies,
  }

  const [draft, setDraft] = useState<Draft>(initial)
  const [previewing, setPreviewing] = useState(false)
  const [needsSave, setNeedsSave] = useState(false)

  const dirty = JSON.stringify(draft) !== JSON.stringify(initial)
  const leavingAutomatic = saved.mode === 'automatic' && draft.mode !== 'automatic'

  const refresh = (next?: PricingPropertyDetail) => {
    if (next !== undefined) {
      queryClient.setQueryData(['pricing-property', detail.property.id, listingId], { data: next })
    }
    void queryClient.invalidateQueries({ queryKey: ['pricing-properties'] })
    void queryClient.invalidateQueries({ queryKey: ['pricing-changes', detail.property.id] })
    void queryClient.invalidateQueries({ queryKey: ['pricing-property', detail.property.id] })
  }

  const save = useMutation({
    mutationFn: () => {
      const body: PricingSettingsUpdate = {
        mode: draft.mode,
        minimum_nightly_rate: toMinorUnits(draft.minimum, currency),
        fixed_costs_per_night: toMinorUnits(draft.fixedCosts, currency),
        strategies: draft.strategies,
        listing_id: listingId,
      }

      return api.put<{ data: PricingPropertyDetail }>(`pricing/properties/${detail.property.id}`, body)
    },
    onSuccess: (result) => {
      toast(leavingAutomatic ? 'Automatic pricing is off' : 'Pricing settings saved', {
        body: leavingAutomatic ? 'Every night is back to its price without automation.' : undefined,
      })
      refresh(result.data)
    },
  })

  const error = save.error instanceof ApiError ? save.error : null
  const fieldErrors = error === null ? [] : Object.values(error.errors).flat()

  const chooseMode = (mode: PricingMode) => {
    setNeedsSave(false)

    if (mode === 'automatic' && saved.mode !== 'automatic') {
      // Automatic is only reached through the preview of the saved settings.
      if (dirty) {
        setNeedsSave(true)
        return
      }
      setPreviewing(true)
      return
    }

    setDraft({ ...draft, mode })
  }

  const setStrategy = <K extends StrategyKey>(key: K, value: StrategySettings[K]) =>
    setDraft({ ...draft, strategies: { ...draft.strategies, [key]: value } })

  return (
    <>
      {detail.channels.length === 0 || !detail.channels.some((channel) => channel.receives_rates) ? (
        <div className="notice notice--warning mb-3">
          No connected channel takes prices from Habitat for this property, so prices set here reach your booking site and
          quotes only. Airbnb or Booking.com keep their own prices until a channel that sends rates is connected.
        </div>
      ) : (
        <p className="small muted">
          Changed nights are sent to{' '}
          {detail.channels
            .filter((channel) => channel.receives_rates)
            .map((channel) => channel.name)
            .join(', ')}{' '}
          by the existing channel push.
          {detail.channels.some((channel) => !channel.receives_rates) &&
            ` Not sent to ${detail.channels
              .filter((channel) => !channel.receives_rates)
              .map((channel) => channel.name)
              .join(', ')}, which does not take rates from Habitat.`}
        </p>
      )}

      <div className="grid grid--two mb-3">
        <section className="card">
          <header className="card__header">
            <h2>Mode</h2>
          </header>
          <div className="card__body">
            <fieldset className="field">
              <legend className="field__label">Pricing mode</legend>
              {(['off', 'suggest', 'automatic'] as const).map((mode) => (
                <label key={mode} className="row small" style={{ alignItems: 'flex-start' }}>
                  <input
                    type="radio"
                    name="pricing-mode"
                    value={mode}
                    checked={draft.mode === mode}
                    disabled={!canManage}
                    onChange={() => chooseMode(mode)}
                  />
                  <span>
                    <strong>{MODE_LABELS[mode]}</strong>
                    {mode === 'off' && <span className="muted"> (default)</span>}
                    <br />
                    <span className="muted">{MODE_EXPLANATIONS[mode]}</span>
                  </span>
                </label>
              ))}
            </fieldset>

            {needsSave && (
              <div className="notice notice--warning" role="alert">
                Save your changes first. The preview shows what the saved settings would do, so what you confirm is what
                runs.
              </div>
            )}
            {leavingAutomatic && (
              <div className="notice notice--warning">
                Saving turns Automatic off: every night goes back to its price without automation, each one is logged, and
                the changed nights are sent to the channels.
              </div>
            )}
            {saved.mode === 'automatic' && (
              <p className="small muted">
                Turned on
                {saved.activated_by !== null && <> by {saved.activated_by.name}</>}
                {saved.activated_at !== null && <> on {formatMoment(saved.activated_at)}</>}.
                {saved.last_run_at !== null && <> Last recomputed {formatMoment(saved.last_run_at)}.</>}
              </p>
            )}
            {canManage && saved.mode === 'automatic' && !dirty && (
              <button type="button" className="btn btn--sm" onClick={() => setPreviewing(true)}>
                Preview and apply now
              </button>
            )}
          </div>
        </section>

        <section className="card">
          <header className="card__header">
            <h2>Minimum nightly price</h2>
          </header>
          <div className="card__body">
            <p className="small muted mt-0">
              A hard floor: no rule, strategy or combination of them prices a night below it, on any channel, in quotes
              or from the agent. A manual price below it is refused. Leave both empty for no floor.
            </p>
            <div className="field">
              <label className="field__label" htmlFor="pricing-minimum">
                Minimum nightly price ({currency})
              </label>
              <input
                id="pricing-minimum"
                type="number"
                min={0}
                step="0.01"
                inputMode="decimal"
                value={draft.minimum}
                disabled={!canManage}
                onChange={(event) => setDraft({ ...draft, minimum: event.target.value })}
              />
            </div>
            <div className="field">
              <label className="field__label" htmlFor="pricing-fixed-costs">
                Fixed costs per night ({currency})
              </label>
              <input
                id="pricing-fixed-costs"
                type="number"
                min={0}
                step="0.01"
                inputMode="decimal"
                value={draft.fixedCosts}
                disabled={!canManage}
                onChange={(event) => setDraft({ ...draft, fixedCosts: event.target.value })}
              />
              <span className="field__hint">
                Cleaning spread over an average stay plus the platform fee. A night below its own costs loses money, so
                the floor is the higher of the two.
              </span>
            </div>
            <p className="small mb-2">
              Floor in use: <strong>{formatMoney(saved.floor)}</strong>
            </p>
          </div>
        </section>
      </div>

      <section className="card mb-3">
        <header className="card__header">
          <h2>Strategies</h2>
        </header>
        <div className="card__body stack">
          <p className="small muted mt-0">
            Seasons, weekends, far-out and pacing multiply together. Gap nights and last-minute decay do not stack: the
            deeper of the two applies. The floor is applied last.
          </p>
          {detail.strategies.map((strategy) => (
            <StrategyEditor
              key={strategy.key}
              description={strategy}
              settings={draft.strategies}
              disabled={!canManage}
              onChange={setStrategy}
            />
          ))}
        </div>
      </section>

      {canManage && (
        <div className="mb-3">
          {error !== null && (
            <div className="notice notice--error" role="alert">
              {fieldErrors.length > 0 ? fieldErrors.join(' ') : error.message}
            </div>
          )}
          <div className="row">
            <button type="button" className="btn btn--primary" disabled={!dirty || save.isPending} onClick={() => save.mutate()}>
              {save.isPending ? 'Saving…' : 'Save'}
            </button>
            {dirty && (
              <button type="button" className="btn btn--ghost" onClick={() => setDraft(initial)}>
                Discard changes
              </button>
            )}
          </div>
        </div>
      )}

      <NightsTable detail={detail} />

      <ChangeLog propertyId={detail.property.id} canManage={canManage} onReverted={() => refresh()} />

      {previewing && (
        <PreviewDialog
          detail={detail}
          listingId={listingId}
          onClose={() => setPreviewing(false)}
          onActivated={(result) => {
            setPreviewing(false)
            toast('Automatic pricing is on', {
              body: `${pluralNights(result.run.nights)} changed, ${signedMoney(result.run.total_change)} in total.`,
            })
            refresh(result.data)
          }}
        />
      )}
    </>
  )
}

const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']

function StrategyEditor({
  description,
  settings,
  disabled,
  onChange,
}: {
  description: StrategyDescription
  settings: StrategySettings
  disabled: boolean
  onChange: <K extends StrategyKey>(key: K, value: StrategySettings[K]) => void
}) {
  const key = description.key
  const enabled = settings[key].enabled

  const toggle = (
    <label className="row">
      <input
        type="checkbox"
        checked={enabled}
        disabled={disabled}
        onChange={(event) => onChange(key, { ...settings[key], enabled: event.target.checked })}
      />
      <strong>{description.label}</strong>
    </label>
  )

  return (
    <div className="stack" style={{ gap: 6 }} data-strategy={key}>
      {toggle}
      <span className="small muted">{description.description}</span>
      {enabled && <div style={{ paddingLeft: 26 }}>{strategyFields(settings, disabled, onChange, key)}</div>}
    </div>
  )
}

function strategyFields(
  settings: StrategySettings,
  disabled: boolean,
  onChange: <K extends StrategyKey>(key: K, value: StrategySettings[K]) => void,
  key: StrategyKey,
) {
  switch (key) {
    case 'last_minute_decay': {
      const decay = settings.last_minute_decay
      const steps = decay.steps_percent

      return (
        <div className="stack" style={{ gap: 8 }}>
          <NumberField
            label="Look at the next (days)"
            value={decay.window_days}
            disabled={disabled}
            onChange={(value) => onChange('last_minute_decay', { ...decay, window_days: value })}
          />
          <span className="field__label">Drop per night of the first unbooked run (%)</span>
          <div className="row wrap">
            {steps.map((step, index) => (
              <span key={index} className="row" style={{ gap: 4 }}>
                <input
                  type="number"
                  min={0}
                  max={90}
                  step="0.5"
                  aria-label={`Night ${index + 1} drop`}
                  value={step}
                  disabled={disabled}
                  style={{ width: 70 }}
                  onChange={(event) =>
                    onChange('last_minute_decay', {
                      ...decay,
                      steps_percent: steps.map((current, at) => (at === index ? numberFrom(event.target.value) : current)),
                    })
                  }
                />
                {!disabled && steps.length > 1 && (
                  <button
                    type="button"
                    className="btn btn--ghost btn--sm"
                    aria-label={`Remove night ${index + 1}`}
                    onClick={() =>
                      onChange('last_minute_decay', { ...decay, steps_percent: steps.filter((_, at) => at !== index) })
                    }
                  >
                    <Trash2 size={14} aria-hidden />
                  </button>
                )}
              </span>
            ))}
            {!disabled && steps.length < 30 && (
              <button
                type="button"
                className="btn btn--ghost btn--sm"
                onClick={() =>
                  onChange('last_minute_decay', {
                    ...decay,
                    steps_percent: [...steps, Math.min(90, (steps[steps.length - 1] ?? 0) + 5)],
                  })
                }
              >
                <Plus size={14} aria-hidden /> Add a step
              </button>
            )}
          </div>
          <span className="field__hint">
            The first unbooked night gets the first step, the next the second, and so on; the last step repeats until a
            booked night ends the run. A night goes back to its price as soon as it is booked or the days move on.
          </span>
        </div>
      )
    }
    case 'gap_fill': {
      const gap = settings.gap_fill
      return (
        <div className="row wrap">
          <NumberField label="Longest gap (nights)" value={gap.max_gap_nights} disabled={disabled} onChange={(value) => onChange('gap_fill', { ...gap, max_gap_nights: value })} />
          <NumberField label="Gap discount (%)" value={gap.gap_percent} disabled={disabled} onChange={(value) => onChange('gap_fill', { ...gap, gap_percent: value })} />
          <NumberField label="Single orphan night discount (%)" value={gap.orphan_percent} disabled={disabled} onChange={(value) => onChange('gap_fill', { ...gap, orphan_percent: value })} />
        </div>
      )
    }
    case 'weekday_premiums': {
      const premiums = settings.weekday_premiums
      return (
        <div className="stack" style={{ gap: 8 }}>
          <div className="row wrap">
            <span className="field__label">Weekend nights</span>
            {WEEKDAYS.map((day, index) => (
              <label key={day} className="row small" style={{ gap: 4 }}>
                <input
                  type="checkbox"
                  checked={premiums.weekend_days.includes(index)}
                  disabled={disabled}
                  onChange={(event) =>
                    onChange('weekday_premiums', {
                      ...premiums,
                      weekend_days: event.target.checked
                        ? [...premiums.weekend_days, index].sort((a, b) => a - b)
                        : premiums.weekend_days.filter((value) => value !== index),
                    })
                  }
                />
                {day}
              </label>
            ))}
          </div>
          <div className="row wrap">
            <NumberField label="Weekend (%)" value={premiums.weekend_percent} disabled={disabled} onChange={(value) => onChange('weekday_premiums', { ...premiums, weekend_percent: value })} />
            <NumberField label="Weekdays (%)" value={premiums.weekday_percent} disabled={disabled} onChange={(value) => onChange('weekday_premiums', { ...premiums, weekday_percent: value })} />
          </div>
        </div>
      )
    }
    case 'early_booking': {
      const early = settings.early_booking
      return (
        <div className="row wrap">
          <NumberField label="Nights at least this far ahead (days)" value={early.days_ahead} disabled={disabled} onChange={(value) => onChange('early_booking', { ...early, days_ahead: value })} />
          <NumberField label="Surcharge (%)" value={early.percent} disabled={disabled} onChange={(value) => onChange('early_booking', { ...early, percent: value })} />
        </div>
      )
    }
    case 'occupancy_pacing': {
      const pacing = settings.occupancy_pacing
      return (
        <div className="row wrap">
          <NumberField label="Over the next (days)" value={pacing.window_days} disabled={disabled} onChange={(value) => onChange('occupancy_pacing', { ...pacing, window_days: value })} />
          <NumberField label="Target occupancy (%)" value={pacing.target_percent} disabled={disabled} onChange={(value) => onChange('occupancy_pacing', { ...pacing, target_percent: value })} />
          <NumberField label="Leeway (± points)" value={pacing.band_percent} disabled={disabled} onChange={(value) => onChange('occupancy_pacing', { ...pacing, band_percent: value })} />
          <NumberField label="Raise when ahead (%)" value={pacing.raise_percent} disabled={disabled} onChange={(value) => onChange('occupancy_pacing', { ...pacing, raise_percent: value })} />
          <NumberField label="Lower when behind (%)" value={pacing.lower_percent} disabled={disabled} onChange={(value) => onChange('occupancy_pacing', { ...pacing, lower_percent: value })} />
        </div>
      )
    }
    case 'seasonal': {
      const seasonal = settings.seasonal
      const windows = seasonal.windows
      const update = (index: number, patch: Partial<(typeof windows)[number]>) =>
        onChange('seasonal', { ...seasonal, windows: windows.map((window, at) => (at === index ? { ...window, ...patch } : window)) })

      return (
        <div className="stack" style={{ gap: 8 }}>
          {windows.length === 0 && <span className="small muted">No windows yet.</span>}
          {windows.map((window, index) => (
            <div key={index} className="row wrap">
              <input aria-label={`Window ${index + 1} name`} placeholder="Name" value={window.name} disabled={disabled} style={{ width: 180 }} onChange={(event) => update(index, { name: event.target.value })} />
              <input aria-label={`Window ${index + 1} from`} type="date" value={window.from} disabled={disabled} style={{ width: 'auto' }} onChange={(event) => update(index, { from: event.target.value })} />
              <input aria-label={`Window ${index + 1} to`} type="date" value={window.to} disabled={disabled} style={{ width: 'auto' }} onChange={(event) => update(index, { to: event.target.value })} />
              <input aria-label={`Window ${index + 1} percent`} type="number" step="0.5" value={window.percent} disabled={disabled} style={{ width: 80 }} onChange={(event) => update(index, { percent: numberFrom(event.target.value) })} />
              <span className="small muted">%</span>
              {!disabled && (
                <button type="button" className="btn btn--ghost btn--sm" aria-label={`Remove window ${index + 1}`} onClick={() => onChange('seasonal', { ...seasonal, windows: windows.filter((_, at) => at !== index) })}>
                  <Trash2 size={14} aria-hidden />
                </button>
              )}
            </div>
          ))}
          {!disabled && windows.length < 20 && (
            <button
              type="button"
              className="btn btn--ghost btn--sm"
              style={{ alignSelf: 'flex-start' }}
              onClick={() => onChange('seasonal', { ...seasonal, windows: [...windows, { name: '', from: '', to: '', percent: 10 }] })}
            >
              <Plus size={14} aria-hidden /> Add a window
            </button>
          )}
          <span className="field__hint">A negative percentage lowers prices in the window (a quiet season).</span>
        </div>
      )
    }
  }
}

function NumberField({
  label,
  value,
  disabled,
  onChange,
}: {
  label: string
  value: number
  disabled: boolean
  onChange: (value: number) => void
}) {
  return (
    <label className="field" style={{ marginBottom: 0, minWidth: 150 }}>
      <span className="field__label">{label}</span>
      <input type="number" step="any" value={value} disabled={disabled} onChange={(event) => onChange(numberFrom(event.target.value))} />
    </label>
  )
}

function NightsTable({ detail }: { detail: PricingPropertyDetail }) {
  const off = detail.settings.mode === 'off'

  return (
    <section className="card mb-3">
      <header className="card__header row row--between">
        <h2>Next 30 nights</h2>
        <span className="small muted">
          {off ? 'Off: no strategy adjustment.' : detail.settings.mode === 'suggest' ? 'Suggest only: what Automatic would set. Nothing is changed.' : 'Automatic.'}
        </span>
      </header>
      {detail.notes.length > 0 && (
        <div className="card__body">
          {detail.notes.map((note) => (
            <div key={note} className="notice notice--info">
              {note}
            </div>
          ))}
        </div>
      )}
      <div className="table-wrap">
        <table className="data" aria-label="Next 30 nights">
          <thead>
            <tr>
              <th>Night</th>
              <th className="numeric">Base</th>
              <th className="numeric">Strategy adjustment</th>
              <th className="numeric">Floor</th>
              <th className="numeric">Final</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {detail.nights.map((night) => (
              <NightRow key={night.date} night={night} off={off} />
            ))}
          </tbody>
        </table>
      </div>
    </section>
  )
}

function NightRow({ night, off }: { night: PricingNight; off: boolean }) {
  const adjusted = !off && night.adjustment_basis_points !== 0

  return (
    <tr>
      <td>
        {formatDay(night.date)} <span className="faint small">{weekday(night.date)}</span>
      </td>
      <td className="numeric">{formatMoney(night.base)}</td>
      <td className="numeric">
        {adjusted ? (
          <>
            {signedMoney(night.adjustment)} <span className="muted small">({percent(night.adjustment_basis_points)})</span>
            {night.strategies.length > 0 && (
              <div className="faint small">{night.strategies.map((strategy) => `${strategy.label} ${percent(strategy.basis_points)}`).join(' · ')}</div>
            )}
          </>
        ) : (
          '—'
        )}
      </td>
      <td className="numeric">{formatMoney(night.floor)}</td>
      <td className="numeric">
        <strong>{formatMoney(night.final)}</strong>
        {night.changes && !off && <div className="faint small">now {formatMoney(night.current)}</div>}
      </td>
      <td>
        <span className="row wrap" style={{ gap: 4 }}>
          {night.override !== null && <Chip label="Override" colour="amber" />}
          {!night.available && <Chip label="Booked or closed" colour="slate" />}
          {night.floor_applied && <Chip label="At floor" colour="rose" />}
          {night.held && <Chip label="Reverted" colour="sky" />}
        </span>
      </td>
    </tr>
  )
}

function PreviewDialog({
  detail,
  listingId,
  onClose,
  onActivated,
}: {
  detail: PricingPropertyDetail
  listingId: string | null
  onClose: () => void
  onActivated: (result: PricingActivation) => void
}) {
  const id = detail.property.id
  const turningOn = detail.settings.mode !== 'automatic'

  const preview = useQuery({
    queryKey: ['pricing-preview', id],
    queryFn: () => api.get<{ data: PricingPreview }>(`pricing/properties/${id}/preview`),
    gcTime: 0,
  })

  const figures = preview.data?.data

  const activate = useMutation({
    mutationFn: (numbers: PricingPreview) =>
      api.post<PricingActivation>(`pricing/properties/${id}/activate`, {
        confirm: true,
        nights: numbers.nights,
        total_change: numbers.total_change.amount,
        listing_id: listingId,
      }),
    onSuccess: onActivated,
    onError: (failure) => {
      // The calendar moved since the preview: show the new numbers.
      if (failure instanceof ApiError && failure.isConflict) void preview.refetch()
    },
  })

  const failure = activate.error instanceof ApiError ? activate.error : null

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div
        className="dialog dialog--wide"
        role="dialog"
        aria-modal="true"
        aria-label={turningOn ? 'Turn on Automatic pricing' : 'Apply automatic pricing now'}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header row row--between">
          <div>
            <h2>{turningOn ? 'Turn on Automatic pricing' : 'Apply automatic pricing now'}</h2>
            <p className="small muted">{detail.property.name}</p>
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>
        <div className="dialog__body stack">
          <QueryState isLoading={preview.isLoading} error={preview.error}>
            {figures !== undefined && (
              <>
                <p data-testid="pricing-confirm-summary">
                  {figures.nights === 0 ? (
                    <>No night changes today. Automatic will recompute after each midnight and booking.</>
                  ) : (
                    <>
                      <strong>{pluralNights(figures.nights)}</strong> will change, by{' '}
                      <strong>{signedMoney(figures.total_change)}</strong> in total ({figures.lower} lower, {figures.higher}{' '}
                      higher), between {formatDay(figures.from)} and {formatDay(figures.to)}.
                    </>
                  )}
                </p>
                <p className="small muted mt-0">
                  Nights with a manual price, booked nights and nights below the minimum are left as they are. Every change
                  is logged and can be reverted.
                </p>
                {figures.notes.map((note) => (
                  <div key={note} className="notice notice--info">
                    {note}
                  </div>
                ))}
                {figures.changes.length > 0 && (
                  <div className="table-wrap" style={{ maxHeight: 280, overflowY: 'auto' }}>
                    <table className="data">
                      <thead>
                        <tr>
                          <th>Night</th>
                          {detail.listings.length > 1 && <th>Listing</th>}
                          <th className="numeric">Now</th>
                          <th className="numeric">After</th>
                          <th>Why</th>
                        </tr>
                      </thead>
                      <tbody>
                        {figures.changes.map((change) => (
                          <tr key={`${change.listing_id}:${change.date}`}>
                            <td>{formatDay(change.date)}</td>
                            {detail.listings.length > 1 && <td>{change.listing_name}</td>}
                            <td className="numeric">{formatMoney(change.old)}</td>
                            <td className="numeric">{formatMoney(change.new)}</td>
                            <td className="small">{change.reason}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
                {failure !== null && (
                  <div className="notice notice--error" role="alert">
                    {Object.values(failure.errors).flat()[0] ?? failure.message}
                  </div>
                )}
                <div className="row">
                  <button
                    type="button"
                    className="btn btn--primary"
                    disabled={activate.isPending || preview.isFetching}
                    onClick={() => activate.mutate(figures)}
                  >
                    {activate.isPending
                      ? 'Applying…'
                      : turningOn
                        ? `Turn on Automatic and change ${pluralNights(figures.nights)}`
                        : `Apply now and change ${pluralNights(figures.nights)}`}
                  </button>
                  <button type="button" className="btn btn--ghost" onClick={onClose}>
                    Cancel
                  </button>
                </div>
              </>
            )}
          </QueryState>
        </div>
      </div>
    </div>,
    document.body,
  )
}

function ChangeLog({ propertyId, canManage, onReverted }: { propertyId: string; canManage: boolean; onReverted: () => void }) {
  const changes = useQuery({
    queryKey: ['pricing-changes', propertyId],
    queryFn: () => api.get<PricingChangePage>(`pricing/properties/${propertyId}/changes`),
  })

  const revert = useMutation({
    mutationFn: (id: string) => api.post<{ data: { new: Money } }>(`pricing/changes/${id}/revert`),
    onSuccess: (result) => {
      toast('Reverted', { body: `Back to ${formatMoney(result.data.new)}. Automation leaves that night alone now.` })
      onReverted()
    },
    onError: (failure) =>
      toast('Could not revert', { body: failure instanceof Error ? failure.message : undefined, tone: 'error' }),
  })

  const rows = changes.data?.data ?? []

  return (
    <section className="card mb-3">
      <header className="card__header row row--between">
        <h2>Change log</h2>
        {changes.data !== undefined && <span className="small muted">{changes.data.meta.total} change(s)</span>}
      </header>
      <QueryState
        isLoading={changes.isLoading}
        error={changes.error}
        isEmpty={rows.length === 0}
        emptyTitle="No automatic changes yet"
        emptyBody="Every price automatic pricing sets or restores is listed here, with a revert."
      >
        <div className="table-wrap">
          <table className="data" aria-label="Change log">
            <thead>
              <tr>
                <th>Night</th>
                <th className="numeric">Old</th>
                <th className="numeric">New</th>
                <th>Why</th>
                <th>When</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {rows.map((change) => (
                <tr key={change.id}>
                  <td>
                    {formatDay(change.night)}
                    {change.listing.name !== null && <div className="faint small">{change.listing.name}</div>}
                  </td>
                  <td className="numeric">{formatMoney(change.old)}</td>
                  <td className="numeric">
                    {formatMoney(change.new)} <span className="faint small">{signedMoney(change.change)}</span>
                  </td>
                  <td className="small">
                    {change.kind === 'revert' && <Chip label="Revert" colour="sky" />}{' '}
                    {change.kind === 'switched_off' && <Chip label="Turned off" colour="slate" />} {change.reason}
                  </td>
                  <td className="small muted">
                    {formatMoment(change.created_at)}
                    {change.by !== null && <div>{change.by.name}</div>}
                    {change.reverted_at !== null && <div>Reverted {formatMoment(change.reverted_at)}</div>}
                  </td>
                  <td>
                    {canManage && change.revertible && (
                      <button
                        type="button"
                        className="btn btn--sm"
                        disabled={revert.isPending}
                        onClick={() => revert.mutate(change.id)}
                      >
                        Revert
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </QueryState>
    </section>
  )
}

/** Currencies with no minor unit, or with three. Everything else has two. */
const MINOR_DIGITS: Record<string, number> = {
  JPY: 0, KRW: 0, CLP: 0, ISK: 0, VND: 0, PYG: 0, UGX: 0, XOF: 0, XAF: 0,
  BHD: 3, KWD: 3, OMR: 3, JOD: 3, TND: 3,
}

function minorDigits(currency: string): number {
  return MINOR_DIGITS[currency.toUpperCase()] ?? 2
}

/** A typed amount as minor units, or null when empty. */
function toMinorUnits(value: string, currency: string): number | null {
  if (value.trim() === '') return null
  const amount = Number(value)
  if (!Number.isFinite(amount) || amount < 0) return null

  return Math.round(amount * 10 ** minorDigits(currency))
}

function toDecimalInput(money: Money | null): string {
  return money === null ? '' : money.formatted
}

function numberFrom(value: string): number {
  const number = Number(value)
  return Number.isFinite(number) ? number : 0
}

function percent(basisPoints: number): string {
  const value = basisPoints / 100
  const text = Number.isInteger(value) ? String(value) : value.toFixed(1)
  return `${basisPoints > 0 ? '+' : ''}${text}%`
}

function signedMoney(money: Money): string {
  const text = formatMoney(money)
  return money.amount > 0 ? `+${text}` : text
}

function pluralNights(count: number): string {
  return count === 1 ? '1 night' : `${count} nights`
}

/** The weekday of a calendar date, read in UTC so it never moves. */
function weekday(date: string): string {
  return WEEKDAYS[new Date(`${date}T12:00:00Z`).getUTCDay()] ?? ''
}
