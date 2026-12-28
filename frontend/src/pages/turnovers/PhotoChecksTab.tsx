import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft } from 'lucide-react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { ApiError } from '@/api/client'
import { createStandard, photoChecksKey, placesQuery, type CheckSummary, type Place } from '@/api/photoChecks'
import { CheckDetail } from '@/components/photo-checks/CheckDetail'
import { DamageList } from '@/components/photo-checks/DamageList'
import { StandardDetail } from '@/components/photo-checks/StandardDetail'
import { CHECK_COLOUR } from '@/components/photo-checks/status'
import { QueryState } from '@/components/QueryState'
import { Segmented } from '@/components/Segmented'
import { formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'
import { TurnoversTabs } from '@/pages/turnovers/TurnoversTabs'

type View = 'apartments' | 'damage'

/**
 * Operations' view of every apartment without going there: whether its last
 * clean passed, how the last guest left it, and any damage found. What is
 * open lives in the address, so a notification opens the check itself.
 */
export function PhotoChecksTab() {
  const [params, setParams] = useSearchParams()
  const check = params.get('check')
  const standard = params.get('standard')
  const view: View = params.get('view') === 'damage' ? 'damage' : 'apartments'

  return (
    <>
      <TurnoversTabs />
      <div className="th-page">
        {check !== null || standard !== null ? (
          <>
            <Link className="small pc-back" to="/turnovers/photo-checks">
              <ArrowLeft size={14} aria-hidden /> All apartments
            </Link>
            {check !== null ? <CheckDetail key={check} id={check} /> : <StandardDetail key={standard} id={standard ?? ''} />}
          </>
        ) : (
          <>
            <div className="page-header th-page__header">
              <div>
                <h1>Photo checks</h1>
                <div className="page-header__subtitle">
                  Live photos from the supervisor app, compared with how each apartment should look.
                </div>
              </div>
            </div>
            <div className="pc-toolbar">
              <Segmented<View>
                label="What to show"
                value={view}
                options={[
                  { value: 'apartments', label: 'Apartments' },
                  { value: 'damage', label: 'Damage' },
                ]}
                onChange={(next) => setParams(next === 'damage' ? { view: 'damage' } : {}, { replace: true })}
              />
            </div>
            {view === 'damage' ? <DamageList /> : <Places />}
          </>
        )}
      </div>
    </>
  )
}

function Places() {
  const places = useQuery(placesQuery())
  const data = places.data?.data ?? []

  return (
    <QueryState isLoading={places.isLoading} error={places.error} isEmpty={data.length === 0} emptyTitle="No apartments yet" emptyBody="Add a property first.">
      {places.data?.meta.photos_notice != null && <p className="notice notice--warning small">{places.data.meta.photos_notice}</p>}
      <ul className="pc-places">
        {data.map((place) => (
          <PlaceCard key={place.key} place={place} mayManage={places.data?.meta.may_manage === true} />
        ))}
      </ul>
    </QueryState>
  )
}

function PlaceCard({ place, mayManage }: { place: Place; mayManage: boolean }) {
  const queryClient = useQueryClient()
  const navigate = useNavigate()
  const name = place.unit_name === null ? place.name : `${place.name}, ${place.unit_name}`
  const setUp = useMutation({
    mutationFn: () => createStandard(place),
    onSuccess: (result) => {
      void queryClient.invalidateQueries({ queryKey: photoChecksKey })
      void navigate(`/turnovers/photo-checks?standard=${result.data.id}`)
    },
    onError: (error) => toast('It was not set up', { tone: 'error', body: error instanceof ApiError ? error.message : undefined }),
  })
  const now = place.clean?.checks?.cleaning ?? null

  return (
    <li className="pc-place">
      <h2>{name}</h2>
      <dl className="pc-place__facts">
        {place.clean !== null && (
          <div>
            <dt>
              Next clean{place.clean.due_at !== null && `, due ${formatMoment(place.clean.due_at)}`}
            </dt>
            <dd>{now === null ? place.clean.status_label : <CheckLink check={now} />}</dd>
          </div>
        )}
        <div>
          <dt>Last clean checked</dt>
          <dd>{place.last_cleaning === null ? <span className="muted">Never</span> : <CheckLink check={place.last_cleaning} />}</dd>
        </div>
        <div>
          <dt>Last checkout checked</dt>
          <dd>{place.last_checkout === null ? <span className="muted">Never</span> : <CheckLink check={place.last_checkout} />}</dd>
        </div>
        {place.open_damage > 0 && (
          <div>
            <dt>Open damage</dt>
            <dd>
              <Link className="chip chip--orange" to="/turnovers/photo-checks?view=damage">
                {place.open_damage}
              </Link>
            </dd>
          </div>
        )}
      </dl>
      {place.standard === null ? (
        mayManage ? (
          <button type="button" className="btn btn--sm" disabled={setUp.isPending} onClick={() => setUp.mutate()}>
            Set up photo checks
          </button>
        ) : (
          <span className="small muted">Not set up</span>
        )
      ) : (
        <Link className="small" to={`/turnovers/photo-checks?standard=${place.standard.id}`}>
          {place.standard.is_active ? 'Check is on' : 'Check is off'} · {place.standard.ready_angles} of {place.standard.angles} angles ready
        </Link>
      )}
    </li>
  )
}

function CheckLink({ check }: { check: CheckSummary }) {
  return (
    <Link className={`chip chip--${CHECK_COLOUR[check.status]}`} to={`/turnovers/photo-checks?check=${check.id}`}>
      {check.status_label}
      {check.finished_at !== null && ` · ${formatMoment(check.finished_at)}`}
    </Link>
  )
}
