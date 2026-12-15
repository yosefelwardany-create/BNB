import { useEffect, useId, useRef } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Palette, X } from 'lucide-react'
import { listingOptionsQuery, propertyOptionsQuery } from '@/lib/options'
import { saveUnitColors, swatchName, UNIT_SWATCHES, unitColorsQuery, useUnitColors } from '@/api/unitColors'
import type { UnitColors } from '@/api/unitColors'
import { toast } from '@/lib/toast'

/**
 * Give each property and room a colour.
 *
 * Every choice is saved the moment it is made and shows at once wherever the
 * room appears (the inbox, the calendar, the lists), because a colour is only
 * useful once it is everywhere.
 */
export function UnitColorsPanel({ onClose, canEdit }: { onClose: () => void; canEdit: boolean }) {
  const id = useId()
  const dialog = useRef<HTMLDivElement>(null)
  const queryClient = useQueryClient()
  const colors = useUnitColors()
  const properties = useQuery(propertyOptionsQuery()).data?.data ?? []
  const listings = useQuery(listingOptionsQuery()).data?.data ?? []

  const save = useMutation({
    mutationFn: saveUnitColors,
    onMutate: async (changes) => {
      await queryClient.cancelQueries({ queryKey: unitColorsQuery().queryKey })
      const before = queryClient.getQueryData<{ data: UnitColors }>(unitColorsQuery().queryKey)
      const next: UnitColors = {
        properties: { ...(before?.data.properties ?? {}) },
        listings: { ...(before?.data.listings ?? {}) },
      }
      for (const [kind, map] of Object.entries(changes) as ['properties' | 'listings', Record<string, string | null>][]) {
        for (const [key, value] of Object.entries(map)) {
          if (value === null) delete next[kind][key]
          else next[kind][key] = value
        }
      }
      queryClient.setQueryData(unitColorsQuery().queryKey, { data: next })

      return { before }
    },
    onError: (_error, _changes, context) => {
      if (context?.before) queryClient.setQueryData(unitColorsQuery().queryKey, context.before)
      toast('The colour could not be saved.', { tone: 'error' })
    },
    onSuccess: (response) => {
      if (response && typeof response === 'object' && 'data' in response) {
        queryClient.setQueryData(unitColorsQuery().queryKey, response)
      }
    },
  })

  useEffect(() => {
    const before = document.activeElement as HTMLElement | null
    dialog.current?.focus()
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.stopPropagation()
        onClose()
      }
    }
    document.addEventListener('keydown', onKey)

    return () => {
      document.removeEventListener('keydown', onKey)
      before?.focus()
    }
  }, [onClose])

  const pick = (kind: 'properties' | 'listings', key: string, value: string | null) => {
    if (!canEdit) return
    save.mutate({ [kind]: { [key]: value } })
  }

  return createPortal(
    <div
      className="dialog-backdrop"
      role="presentation"
      onMouseDown={(event) => {
        if (event.target === event.currentTarget) onClose()
      }}
    >
      <div className="dialog unit-colors" role="dialog" aria-modal="true" aria-labelledby={`${id}-title`} tabIndex={-1} ref={dialog}>
        <header className="unit-colors__header">
          <Palette size={18} aria-hidden />
          <h2 id={`${id}-title`}>Property &amp; room colours</h2>
          <button type="button" className="icon-btn" aria-label="Close" onClick={onClose}>
            <X size={16} aria-hidden />
          </button>
        </header>
        <p className="unit-colors__lede">
          A colour marks the property or room in the inbox, the calendar and the lists. A room without one uses its
          property&apos;s.
        </p>

        <div className="unit-colors__body">
          {properties.length === 0 && <p className="text-muted">No properties yet.</p>}
          {properties.map((property) => {
            const rooms = listings.filter((listing) => listing.property_id === property.id)

            return (
              <section key={property.id} className="unit-colors__property" aria-label={property.name}>
                <ColorRow
                  label={property.name}
                  strong
                  value={colors.properties[property.id] ?? null}
                  disabled={!canEdit}
                  onPick={(value) => pick('properties', property.id, value)}
                />
                {rooms.length > 1 &&
                  rooms.map((room) => (
                    <ColorRow
                      key={room.id}
                      label={room.name}
                      value={colors.listings[room.id] ?? null}
                      inherited={colors.properties[property.id] ?? null}
                      disabled={!canEdit}
                      onPick={(value) => pick('listings', room.id, value)}
                    />
                  ))}
              </section>
            )
          })}
        </div>

        <footer className="unit-colors__footer">
          <button type="button" className="btn btn--primary" onClick={onClose}>
            Done
          </button>
        </footer>
      </div>
    </div>,
    document.body,
  )
}

function ColorRow({
  label,
  value,
  inherited = null,
  strong = false,
  disabled,
  onPick,
}: {
  label: string
  value: string | null
  inherited?: string | null
  strong?: boolean
  disabled: boolean
  onPick: (value: string | null) => void
}) {
  const shown = value ?? inherited

  return (
    <div className={`unit-colors__row${strong ? ' unit-colors__row--property' : ''}`}>
      <span className="unit-colors__name">
        <span
          className={`unit-color-dot${value === null && inherited !== null ? ' unit-color-dot--inherited' : ''}`}
          style={{ background: shown ?? 'transparent' }}
          aria-hidden
        />
        {label}
        <span className="text-muted unit-colors__current">
          {value ? (swatchName(value) ?? value) : inherited ? 'Same as property' : 'No colour'}
        </span>
      </span>
      <div className="unit-colors__swatches" role="group" aria-label={`Colour for ${label}`}>
        {UNIT_SWATCHES.map((swatch) => (
          <button
            key={swatch.value}
            type="button"
            className="unit-colors__swatch"
            style={{ background: swatch.value }}
            aria-label={swatch.name}
            aria-pressed={value === swatch.value}
            title={swatch.name}
            disabled={disabled}
            onClick={() => onPick(swatch.value)}
          />
        ))}
        <label className="unit-colors__custom" title="Another colour">
          <span className="sr-only">Another colour for {label}</span>
          <input
            type="color"
            value={value ?? '#6b7280'}
            disabled={disabled}
            onChange={(event) => onPick(event.target.value.toLowerCase())}
          />
        </label>
        {value !== null && (
          <button type="button" className="btn btn--sm btn--ghost" disabled={disabled} onClick={() => onPick(null)}>
            Clear
          </button>
        )}
      </div>
    </div>
  )
}
