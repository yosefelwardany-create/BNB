import { TodayTurnovers } from '@/pages/turnovers/TodayTurnovers'

/**
 * The cleaner's portal (built in round 9 by the cleaner-portal work).
 *
 * `viewAs` is set only for a host previewing a cleaner's view: a user id, or
 * `sample` for a made-up cleaner. Null for a cleaner looking at their own.
 */
export function CleanerPortal({ viewAs }: { viewAs: string | null }) {
  void viewAs
  return <TodayTurnovers />
}
