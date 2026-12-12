import { CalendarDays, Rows3 } from 'lucide-react'
import { Segmented } from '@/components/Segmented'
import type { CalendarView } from './view'

/** "Timeline | Months": which of the calendar's two views is showing. */
export function ViewSwitch({ view, onChange }: { view: CalendarView; onChange: (view: CalendarView) => void }) {
  return (
    <Segmented<CalendarView>
      label="Calendar view"
      value={view}
      onChange={onChange}
      options={[
        { value: 'timeline', label: 'Timeline', icon: Rows3 },
        { value: 'months', label: 'Months', icon: CalendarDays },
      ]}
    />
  )
}
