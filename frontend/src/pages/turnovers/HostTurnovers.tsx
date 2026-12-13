import { TurnoversTabs } from '@/pages/turnovers/TurnoversTabs'
import { TodayTurnovers } from '@/pages/turnovers/TodayTurnovers'

/** The host's command view: schedule, filters and every turnover's state. */
export function HostTurnovers() {
  return (
    <>
      <TurnoversTabs />
      <TodayTurnovers />
    </>
  )
}
