import { NavLink } from 'react-router-dom'
import { NewBadge } from '@/components/NewBadge'
import { useAuth } from '@/lib/auth'
import type { NewFeatureKey } from '@/lib/newFeatures'

const TABS: { to: string; label: string; end: boolean; permissions: string[]; isNew?: NewFeatureKey }[] = [
  { to: '/turnovers', label: 'Schedule', end: true, permissions: ['tasks.view'] },
  { to: '/turnovers/photo-checks', label: 'Photo checks', end: false, permissions: ['inspections.perform', 'inspections.manage'], isNew: 'photo-checks' },
  { to: '/turnovers/cleaners', label: 'Cleaners', end: false, permissions: ['users.view', 'tasks.assign'], isNew: 'cleaner-accounts' },
  { to: '/turnovers/checklists', label: 'Checklists', end: false, permissions: ['checklists.manage'] },
]

/**
 * The host's Turnovers sections. Each tab shows only to somebody who may use
 * it; a cleaner never sees this row at all (they land on their portal).
 */
export function TurnoversTabs() {
  const { canAny } = useAuth()
  const tabs = TABS.filter((tab) => canAny(tab.permissions))

  if (tabs.length < 2) return null

  return (
    <nav className="turnovers-tabs" aria-label="Turnovers sections">
      {tabs.map((tab) => (
        <NavLink
          key={tab.to}
          to={tab.to}
          end={tab.end}
          className={({ isActive }) => `turnovers-tabs__tab${isActive ? ' turnovers-tabs__tab--active' : ''}`}
        >
          {tab.label}
          {tab.isNew !== undefined && <NewBadge feature={tab.isNew} />}
        </NavLink>
      ))}
    </nav>
  )
}
