import { useId, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarCheck, DoorOpen, Sunrise, type LucideIcon } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import { NewBadge } from '@/components/NewBadge'
import type { ScheduledTemplate } from '@/api/scheduling'
import type { StayPreset } from '@/api/snippets'
import { usePropertyOptions } from '@/lib/options'
import { toast } from '@/lib/toast'

/** The scheduled templates list, read for its `meta.presets`; the same query the screen makes. */
interface TemplateList {
  data: ScheduledTemplate[]
  meta: { presets?: StayPreset[] }
}

const ICONS: Record<string, LucideIcon> = {
  before_arrival: CalendarCheck,
  morning_after_check_in: Sunrise,
  checkout_reminder: DoorOpen,
}

/**
 * Ready-made stay messages: the day before arrival, the morning after
 * check-in, the evening before check-out. Adding one makes an ordinary
 * scheduled template for the chosen property, switched off; a person reads
 * it and switches it on, after the preview, exactly as for one written by
 * hand. Nothing is sent from here.
 */
export function StayPresets() {
  const list = useQuery({
    queryKey: ['scheduled-templates'],
    queryFn: () => api.get<TemplateList>('scheduled-templates'),
  })
  const presets = list.data?.meta.presets ?? []

  if (presets.length === 0) return null

  return (
    <section className="stay-presets" aria-labelledby="stay-presets-title">
      <div className="stay-presets__intro">
        <h2 id="stay-presets-title">
          Ready-made stay messages <NewBadge feature="stay-presets" />
        </h2>
        <p className="small muted">
          Filled in for each booking with the unit&apos;s name, door code, Wi-Fi, parking and times. Added switched
          off: read it, then switch it on for the property when you are ready.
        </p>
      </div>
      <div className="stay-presets__grid">
        {presets.map((preset) => (
          <PresetCard key={preset.key} preset={preset} />
        ))}
      </div>
    </section>
  )
}

function PresetCard({ preset }: { preset: StayPreset }) {
  const queryClient = useQueryClient()
  const { options } = usePropertyOptions()
  const [propertyId, setPropertyId] = useState('')
  const selectId = useId()
  const Icon = ICONS[preset.key] ?? CalendarCheck
  const chosen = propertyId !== '' ? propertyId : options.length === 1 ? (options[0]?.value ?? '') : ''

  const add = useMutation({
    mutationFn: () =>
      api.post<{ data: ScheduledTemplate; message?: string }>('scheduled-templates/from-preset', {
        preset: preset.key,
        property_id: chosen,
      }),
    onSuccess: (result) => {
      void queryClient.invalidateQueries({ queryKey: ['scheduled-templates'] })
      toast(result.message ?? `"${preset.name}" was added, switched off.`)
    },
  })
  const error = add.error instanceof ApiError ? (add.error.fieldError('property_id') ?? add.error.message) : null

  return (
    <article className="stay-presets__card" aria-label={preset.name}>
      <header className="stay-presets__head">
        <span className="stay-presets__icon" aria-hidden>
          <Icon size={16} />
        </span>
        <div>
          <h3>{preset.name}</h3>
          <div className="small faint">{preset.timing_label}</div>
        </div>
      </header>
      <p className="small muted">{preset.description}</p>
      <pre className="stay-presets__body small">{preset.body}</pre>
      <div className="stay-presets__actions">
        <label className="sr-only" htmlFor={selectId}>
          Property for {preset.name}
        </label>
        <select id={selectId} value={chosen} onChange={(event) => setPropertyId(event.target.value)}>
          <option value="">Choose a property…</option>
          {options.map((option) => (
            <option key={option.value} value={option.value}>
              {option.label}
            </option>
          ))}
        </select>
        <button
          type="button"
          className="btn btn--sm"
          disabled={chosen === '' || add.isPending}
          onClick={() => add.mutate()}
        >
          {add.isPending ? 'Adding…' : 'Add, switched off'}
        </button>
      </div>
      {error !== null && (
        <p className="small stay-presets__error" role="alert">
          {error}
        </p>
      )}
    </article>
  )
}
