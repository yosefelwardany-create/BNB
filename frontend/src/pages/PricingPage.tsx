import { useState } from 'react'
import { createPortal } from 'react-dom'
import { useSearchParams } from 'react-router-dom'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { SlidersHorizontal, X } from 'lucide-react'
import { ApiError, api } from '@/api/client'
import type { Money } from '@/api/types'
import type {
  PricingActivation,
  PricingChangePage,
  PricingDraftPreview,
  PricingMode,
  PricingNight,
  PricingPreview,
  PricingPropertyDetail,
  PricingPropertySummary,
  PricingSettingsUpdate,
  StrategyKey,
  StrategySettings,
} from '@/api/pricing'
import { NewBadge } from '@/components/NewBadge'
import { Chip } from '@/components/Chip'
import { QueryState } from '@/components/QueryState'
import { useAuth } from '@/lib/auth'
import { formatDay, formatMoment } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'
import { toast } from '@/lib/toast'
import { useDebouncedValue } from '@/lib/useDebouncedValue'
import { FloorCard } from './pricing/FloorCard'
import { ManualPriceButton, ManualPriceEditor } from './pricing/ManualPriceEditor'
import { ModeCards } from './pricing/ModeCards'
import { PreviewStrip, type ManualPriceControls, type PreviewStatus } from './pricing/PreviewStrip'
import { StrategyCard } from './pricing/StrategyCard'
import {
  MODE_LABELS,
  moneyOf,
  percent,
  pluralNights,
  signedMoney,
  toDecimalInput,
  toMinorUnits,
  weekday,
  type PreviewSpan,
} from './pricing/format'
import { cachePatch, nightKey, useManualPrices, type ManualPriceChange, type ManualPriceTarget } from './pricing/manualPrices'

/**
 * Manage > Pricing.
 *
 * One property at a time: its pricing mode, its minimum nightly price, the
 * strategies it uses with a live preview of what they do, the next 30 nights
 * as the engine prices them, and the log of everything automatic pricing
 * changed.
 *
 * Decisions this screen carries, so nobody has to rediscover them:
 *
 *  - Off is the default and a property only becomes Automatic through the
 *    preview: the dialog says how many nights change and by how much in
 *    total, and the server refuses the confirmation if those numbers moved
 *    since (a booking came in), rather than changing prices nobody agreed to.
 *  - That confirmation is of the saved settings, so it is only offered once
 *    the form is saved. Showing it for unsaved strategies and then applying
 *    the saved ones would make the confirmation a lie.
 *  - The live preview is different: it is of the settings as typed, saved or
 *    not, and changes nothing (`GET .../draft-preview`). It is there to see a
 *    strategy's effect while editing it, and applies the strategies even
 *    while the mode is Off, saying so.
 *  - Reading needs `revenue.view`; every control that changes something needs
 *    `revenue.manage`, and is disabled or not rendered without it. The server
 *    checks both again.
 *  - A night's manual price is the exception: it is changed or removed on the
 *    spot from the 30-night table and the live preview through the
 *    calendar's own endpoint, so it takes the calendar's permissions
 *    (`calendar.update` and `listings.update`), is checked against the saved
 *    floor there, and reaches the channels like any calendar edit.
 *  - Amounts are typed in the property's currency and sent as minor units.
 */
export function PricingPage() {
  // A link from elsewhere (the calendar's month view) may name the property.
  const [params] = useSearchParams()
  const [chosen, setChosen] = useState<string | null>(() => params.get('property'))
  const [listingId, setListingId] = useState<string | null>(null)
  // Kept here so saving (which remounts the editor) does not reset it.
  const [span, setSpan] = useState<PreviewSpan>(14)

  const properties = useQuery({
    queryKey: ['pricing-properties'],
    queryFn: () => api.get<{ data: PricingPropertySummary[] }>('pricing/properties'),
  })

  const list = properties.data?.data ?? []
  // One named by a link counts only once it is one of this person's properties.
  const propertyId = (chosen !== null && list.some((property) => property.id === chosen) ? chosen : null) ?? list[0]?.id ?? null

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
          <div className="row wrap">
            <select
              aria-label="Property"
              value={propertyId ?? ''}
              onChange={(event) => {
                setChosen(event.target.value)
                setListingId(null)
              }}
              style={{ width: 'auto', maxWidth: '100%' }}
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
                style={{ width: 'auto', maxWidth: '100%' }}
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
            <PricingEditor
              key={`${data.property.id}:${JSON.stringify(data.settings)}`}
              detail={data}
              listingId={listingId}
              span={span}
              onSpan={setSpan}
            />
          )}
        </QueryState>
      </QueryState>
    </>
  )
}

/** What each mode does, in full, under the cards for the one chosen. */
const MODE_EXPLANATIONS: Record<PricingMode, string> = {
  off: 'Nothing automatic. Nights are priced by the base rate, your pricing rules and manual prices, as before. The minimum nightly price below still applies once you set one.',
  suggest:
    'Works out what the strategies would set and shows it in the preview and the table below. Changes no price and sends nothing to any channel.',
  automatic:
    'Applies the strategies to the coming nights and sends the changed prices to the connected channels. Recomputed after the property’s midnight and after every booking or cancellation. Every change is logged and can be reverted.',
}

/** The two families of strategy, because they combine differently. */
const STRATEGY_GROUPS: { group: 'market' | 'fill'; title: string; rule: string }[] = [
  {
    group: 'market',
    title: 'What a night is worth',
    rule: 'These multiply together: +10% for a weekend inside a +20% festival makes +32%.',
  },
  {
    group: 'fill',
    title: 'Selling empty nights',
    rule: 'These do not stack: when both apply to a night, the deeper discount is used.',
  },
]

interface Draft {
  mode: PricingMode
  minimum: string
  fixedCosts: string
  strategies: StrategySettings
}

function PricingEditor({
  detail,
  listingId,
  span,
  onSpan,
}: {
  detail: PricingPropertyDetail
  listingId: string | null
  span: PreviewSpan
  onSpan: (span: PreviewSpan) => void
}) {
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const canManage = can('revenue.manage') && detail.can_manage
  // The calendar's permissions, because that is the endpoint a manual price
  // goes through; the server checks them again.
  const canSetManual = can('calendar.update') && can('listings.update')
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

  // The settings as typed, for the live preview: asked for once typing
  // pauses, and never saved by it.
  const typed = (value: Draft) =>
    JSON.stringify({
      minimum_nightly_rate: toMinorUnits(value.minimum, currency),
      fixed_costs_per_night: toMinorUnits(value.fixedCosts, currency),
      strategies: value.strategies,
    })
  const settings = typed(draft)
  const settled = useDebouncedValue(settings, 400)
  const settingsDirty = settings !== typed(initial)

  const preview = useQuery({
    queryKey: ['pricing-draft-preview', detail.property.id, detail.listing_id, settled],
    queryFn: ({ signal }) =>
      api.get<{ data: PricingDraftPreview }>(
        `pricing/properties/${detail.property.id}/draft-preview`,
        { settings: settled, listing_id: detail.listing_id },
        signal,
      ),
    placeholderData: keepPreviousData,
  })

  // The last preview that worked stays on screen, dimmed, while what is
  // typed cannot be saved (a season with no name yet, say).
  const [shown, setShown] = useState<PricingDraftPreview | undefined>(undefined)
  if (preview.data !== undefined && preview.data.data !== shown) setShown(preview.data.data)

  const previewError = preview.error instanceof ApiError ? preview.error : null
  const previewStatus: PreviewStatus = preview.isError
    ? previewError?.isValidation === true
      ? 'invalid'
      : 'error'
    : preview.isPending
      ? 'loading'
      : preview.isFetching || settled !== settings
        ? 'updating'
        : 'ready'

  // One night's manual price, changed or removed on the spot. The table and
  // the preview are changed at once and asked for again once the server has
  // answered, so what stays on screen is the server's.
  const manualPrices = useManualPrices({
    patches: [
      cachePatch<{ data: PricingPropertyDetail }>(['pricing-property', detail.property.id], (cached, change) => ({
        ...cached,
        data: { ...cached.data, nights: withManualPrice(cached.data.nights, change) },
      })),
      cachePatch<{ data: PricingDraftPreview }>(['pricing-draft-preview', detail.property.id], (cached, change) => ({
        ...cached,
        data: { ...cached.data, nights: withManualPrice(cached.data.nights, change) },
      })),
    ],
    refresh: [['pricing-property', detail.property.id], ['pricing-draft-preview', detail.property.id], ['calendar']],
  })
  const [editing, setEditing] = useState<{ target: ManualPriceTarget; anchor: HTMLElement | SVGElement } | null>(null)

  const manual: ManualPriceControls | undefined = canSetManual
    ? {
        targetFor: (night) =>
          night.override === null || night.pending !== undefined
            ? null
            : {
                listingId: night.listing_id,
                listingName: detail.listings.length > 1 ? detail.listings.find((listing) => listing.id === night.listing_id)?.name : undefined,
                date: night.date,
                amount: night.override.amount,
                currency: night.override.currency,
                // The saved minimum is the one the server holds a new price to.
                floor: saved.floor !== null && saved.floor.currency === night.override.currency ? saved.floor.amount : null,
                automatic: saved.mode === 'automatic',
              },
        open: (target, anchor) => setEditing({ target, anchor }),
        openKey: editing === null ? null : nightKey(editing.target.listingId, editing.target.date),
        failureFor: manualPrices.failureFor,
      }
    : undefined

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

  const modeNote = `${settingsDirty ? 'Not saved yet. ' : ''}${
    draft.mode === 'off'
      ? 'Off: what the strategies switched on would charge. Nothing is applied while the mode is Off.'
      : draft.mode === 'suggest'
        ? 'Suggest only: what Automatic would charge. No price changes.'
        : 'Automatic: what the strategies charge.'
  }`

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

      <section className="card mb-3">
        <header className="card__header">
          <h2>Mode</h2>
        </header>
        <div className="card__body stack">
          <ModeCards value={draft.mode} disabled={!canManage} onChoose={chooseMode} />
          <p className="small muted pricing-flush">{MODE_EXPLANATIONS[draft.mode]}</p>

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
            <p className="small muted pricing-flush">
              Turned on
              {saved.activated_by !== null && <> by {saved.activated_by.name}</>}
              {saved.activated_at !== null && <> on {formatMoment(saved.activated_at)}</>}.
              {saved.last_run_at !== null && <> Last recomputed {formatMoment(saved.last_run_at)}.</>}
            </p>
          )}
          {canManage && saved.mode === 'automatic' && !dirty && (
            <div>
              <button type="button" className="btn btn--sm" onClick={() => setPreviewing(true)}>
                Preview and apply now
              </button>
            </div>
          )}
        </div>
      </section>

      <div className="mb-3">
        <FloorCard
          currency={currency}
          minimum={draft.minimum}
          fixedCosts={draft.fixedCosts}
          saved={saved.floor}
          nights={detail.nights}
          disabled={!canManage}
          onMinimum={(minimum) => setDraft({ ...draft, minimum })}
          onFixedCosts={(fixedCosts) => setDraft({ ...draft, fixedCosts })}
        />
      </div>

      <div className="pricing-workbench mb-3">
        <section className="card pricing-strategies">
          <header className="card__header">
            <h2 className="pricing-heading">
              <SlidersHorizontal size={18} aria-hidden /> Strategies <NewBadge feature="strategy-night-strips" />
            </h2>
          </header>
          <div className="card__body stack">
            <p className="small muted pricing-flush">
              Switch on the ones you want. Each card shows what it would do to one of your coming nights; the preview
              shows them all together. The floor is applied last.
            </p>
            {STRATEGY_GROUPS.map(({ group, title, rule }) => {
              const members = detail.strategies.filter((strategy) => strategy.group === group)
              if (members.length === 0) return null

              return (
                <div key={group} className="strategy-group">
                  <h3 className="strategy-group__title">{title}</h3>
                  <p className="strategy-group__rule">{rule}</p>
                  <div className="strategy-list">
                    {members.map((strategy) => (
                      <StrategyCard
                        key={strategy.key}
                        description={strategy}
                        settings={draft.strategies}
                        currency={currency}
                        example={shown?.examples[strategy.key] ?? (preview.isError ? { night: null, notes: [] } : undefined)}
                        strip={shown?.strategies?.[strategy.key]}
                        status={previewStatus}
                        disabled={!canManage}
                        onChange={setStrategy}
                      />
                    ))}
                  </div>
                </div>
              )
            })}
          </div>
        </section>

        <PreviewStrip
          nights={shown?.nights}
          floor={shown?.floor ?? null}
          span={span}
          status={previewStatus}
          message={previewError?.isValidation === true ? (Object.values(previewError.errors).flat()[0] ?? previewError.message) : null}
          modeNote={modeNote}
          notes={shown?.notes ?? []}
          manual={manual}
          onSpan={onSpan}
        />
      </div>

      {canManage && (
        <div className={`pricing-savebar mb-3${dirty ? ' is-dirty' : ''}`}>
          {error !== null && (
            <div className="notice notice--error" role="alert">
              {fieldErrors.length > 0 ? fieldErrors.join(' ') : error.message}
            </div>
          )}
          <div className="row wrap">
            <button type="button" className="btn btn--primary" disabled={!dirty || save.isPending} onClick={() => save.mutate()}>
              {save.isPending ? 'Saving…' : 'Save'}
            </button>
            {dirty && (
              <button type="button" className="btn btn--ghost" onClick={() => setDraft(initial)}>
                Discard changes
              </button>
            )}
            {dirty && (
              <span className="small muted">
                {leavingAutomatic ? 'Unsaved: saving turns Automatic off.' : 'Unsaved changes.'}
              </span>
            )}
          </div>
        </div>
      )}

      <NightsTable detail={detail} manual={manual} />

      {editing !== null && (
        <ManualPriceEditor
          key={nightKey(editing.target.listingId, editing.target.date)}
          target={editing.target}
          anchor={editing.anchor}
          onClose={() => setEditing(null)}
          onSubmit={(amount) => {
            manualPrices.change({ target: editing.target, amount })
            setEditing(null)
          }}
        />
      )}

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

/**
 * A night with its manual price changed as the person asked, before the
 * server has answered. A manual price is the night's price and automation
 * leaves the night alone, so nothing else needs working out; a removed one
 * has no price to show until the server says what the rules make it.
 */
function withManualPrice(nights: PricingNight[], { target, amount }: ManualPriceChange): PricingNight[] {
  return nights.map((night) => {
    if (night.listing_id !== target.listingId || night.date !== target.date) return night
    if (amount === null) return { ...night, override: null, pending: 'clear' }

    const price = moneyOf(amount, target.currency)

    return {
      ...night,
      override: price,
      current: price,
      final: price,
      adjustment_basis_points: 0,
      adjustment: moneyOf(0, target.currency),
      strategies: [],
      floor_applied: false,
      changes: false,
      pending: 'set',
    }
  })
}

function NightsTable({ detail, manual }: { detail: PricingPropertyDetail; manual: ManualPriceControls | undefined }) {
  const off = detail.settings.mode === 'off'

  return (
    <section className="card mb-3">
      <header className="card__header row row--between">
        <h2>
          Next 30 nights <NewBadge feature="manual-price-on-the-spot" />
        </h2>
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
              <NightRow key={night.date} night={night} off={off} manual={manual} />
            ))}
          </tbody>
        </table>
      </div>
    </section>
  )
}

function NightRow({ night, off, manual }: { night: PricingNight; off: boolean; manual: ManualPriceControls | undefined }) {
  const adjusted = !off && night.adjustment_basis_points !== 0
  const target = manual?.targetFor(night) ?? null
  const failure = manual?.failureFor(night.listing_id, night.date) ?? null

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
        {night.pending === 'clear' ? (
          <span className="faint small">Back to the rules…</span>
        ) : (
          <>
            <strong>{formatMoney(night.final)}</strong>
            {night.pending === 'set' && <div className="faint small">Saving…</div>}
            {night.changes && !off && <div className="faint small">now {formatMoney(night.current)}</div>}
          </>
        )}
      </td>
      <td>
        <span className="row wrap" style={{ gap: 4 }}>
          {target !== null && manual !== undefined ? (
            <ManualPriceButton
              target={target}
              open={manual.openKey === nightKey(target.listingId, target.date)}
              onOpen={manual.open}
            />
          ) : (
            night.override !== null && <Chip label="Manual price" colour="amber" />
          )}
          {!night.available && <Chip label="Booked or closed" colour="slate" />}
          {night.floor_applied && <Chip label="At floor" colour="rose" />}
          {night.held && <Chip label="Reverted" colour="sky" />}
        </span>
        {failure !== null && (
          <p className="manual-price-failure" role="alert">
            {failure.change.amount === null ? 'Not removed: ' : 'Not saved: '}
            {failure.message}
          </p>
        )}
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
