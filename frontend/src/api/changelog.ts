import { queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'

/**
 * "What's New": the public releases meant for the person signed in
 * (config/changelog.php on the server). Internal releases never reach here.
 */

export type ChangelogCategory = 'new' | 'improved' | 'fixed'

export interface ChangelogItem {
  category: ChangelogCategory
  title: string
  description: string
}

export interface ChangelogRelease {
  id: string
  /** YYYY-MM-DD. */
  date: string
  title: string
  items: ChangelogItem[]
}

export interface ChangelogState {
  /** Newest first. */
  releases: ChangelogRelease[]
  latest_id: string | null
  last_seen_id: string | null
  has_unseen: boolean
  /** Newest first: the releases newer than the one this person last put away. */
  unseen_releases: ChangelogRelease[]
}

export const changelogQuery = () =>
  queryOptions({
    queryKey: ['changelog'] as const,
    queryFn: () => api.get<ChangelogState>('changelog'),
    // It changes with a deploy, not while somebody works.
    staleTime: 30 * 60_000,
    retry: false,
  })

/** Put away everything up to `releaseId` (the newest meant for this person when omitted). */
export function markChangelogSeen(releaseId: string | null) {
  return api.post<ChangelogState & { ok: true; last_seen_changelog_id: string | null }>(
    'changelog/seen',
    releaseId === null ? {} : { release_id: releaseId },
  )
}
