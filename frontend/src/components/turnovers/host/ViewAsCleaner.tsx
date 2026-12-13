import { useId } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useNavigate } from 'react-router-dom'
import { Eye } from 'lucide-react'
import { cleanerOptionsQuery } from '@/api/turnoverSchedule'
import { NewBadge } from '@/components/NewBadge'

/**
 * "View as cleaner": the cleaner portal exactly as one of your cleaners sees
 * it, or as a made-up sample cleaner. Read-only; the portal refuses every
 * change in preview.
 */
export function ViewAsCleaner() {
  const id = useId()
  const navigate = useNavigate()
  const cleaners = useQuery(cleanerOptionsQuery())
  const list = (cleaners.data?.data ?? []).filter((cleaner) => cleaner.active)

  return (
    <div className="th-viewas">
      <label className="th-viewas__label" htmlFor={id}>
        <Eye size={15} aria-hidden /> View as cleaner
        <NewBadge feature="view-as-cleaner" />
      </label>
      <select
        id={id}
        className="th-viewas__select"
        value=""
        onChange={(event) => {
          const chosen = event.target.value
          if (chosen !== '') void navigate(`/turnovers?view_as=${encodeURIComponent(chosen)}`)
        }}
      >
        <option value="">Choose a cleaner…</option>
        <option value="sample">Sample cleaner (made-up data)</option>
        {list.map((cleaner) => (
          <option key={cleaner.id} value={cleaner.id}>
            {cleaner.name}
          </option>
        ))}
      </select>
      {cleaners.isError && (
        <span className="small muted" role="status">
          Your cleaners could not be listed; the sample cleaner still works.
        </span>
      )}
    </div>
  )
}
