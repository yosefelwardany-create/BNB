import { useEffect, useId, useState, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CircleCheck, Clock, KeyRound, MapPin, Play, ThumbsUp, TriangleAlert, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import {
  cleanerTurnoverQuery,
  clientKey,
  deleteMedia,
  flagSupply,
  markCleanReady,
  PREVIEW_ONLY,
  transitionTurnover,
  uploadMedia,
  withdrawSupply,
  type AccessCodeShown,
  type CleanerChecklistItem,
  type CleanerMedia,
  type CleanerReadyResponse,
  type CleanerTurnoverDetail,
  type MediaStage,
  type PortalMeta,
  type ReportKind,
} from '@/api/cleaner'
import type { ReadyDraft } from '@/api/turnovers'
import { Chip } from '@/components/Chip'
import { QueryState } from '@/components/QueryState'
import { Segmented } from '@/components/Segmented'
import { ChecklistPanel } from '@/components/cleaner/ChecklistPanel'
import { DEFAULT_LIMITS, proofMet, type PickedMedia } from '@/components/cleaner/media'
import { MediaPicker } from '@/components/cleaner/MediaPicker'
import { MediaTile } from '@/components/cleaner/MediaTile'
import { ReportSheet } from '@/components/cleaner/ReportSheet'
import { SuppliesPanel } from '@/components/cleaner/SuppliesPanel'
import type { PortalChecklist } from '@/components/cleaner/usePortalChecklist'
import { MarkReadySheet } from '@/components/turnovers/MarkReadySheet'
import type { DraftUpdate } from '@/components/turnovers/draft'
import { formatClock, formatCountdown, formatDayShort, zoneLabel } from '@/lib/datetime'
import { useNow } from '@/lib/useNow'
import { toast } from '@/lib/toast'

/** The same key on every retry of one file. */
const keys = new WeakMap<File, string>()
function keyFor(file: File): string {
  let key = keys.get(file)
  if (key === undefined) {
    key = clientKey()
    keys.set(file, key)
  }
  return key
}

function messageOf(error: unknown, fallback: string): string {
  if (error instanceof ApiError) return error.status === 413 ? 'That file is too large to send.' : error.message
  return fallback
}

/** "1 h 12 min", "8 min". */
function elapsedWords(minutes: number): string {
  const whole = Math.max(0, Math.floor(minutes))
  const hours = Math.floor(whole / 60)
  const rest = whole % 60
  if (hours === 0) return `${rest} min`
  return rest === 0 ? `${hours} h` : `${hours} h ${rest} min`
}

const OFFLINE = 'Not sent: check the signal and try again.'

/**
 * One turnover, opened from its card: full screen on a phone.
 *
 * The way in, the times, the checklist room by room with its proof, the
 * cleaner's photos and videos, low supplies and reports, and one button that
 * moves the clean along: Accept, Start (the timer), Mark unit ready.
 *
 * In a preview nothing here changes anything: every button that would is off
 * and says why. In the sample day the checklist still ticks, on this screen
 * only.
 */
export function TurnoverSheet({
  id,
  viewAs,
  meta,
  checklist,
  draft,
  onDraftChange,
  onDraftDone,
  onClose,
}: {
  id: string
  viewAs: string | null
  meta: PortalMeta | undefined
  checklist: PortalChecklist
  draft: ReadyDraft
  onDraftChange: DraftUpdate
  onDraftDone: () => void
  onClose: () => void
}) {
  const titleId = useId()
  const queryClient = useQueryClient()
  const query = useQuery(cleanerTurnoverQuery(id, viewAs))
  const turnover = query.data?.data
  const portalMeta = query.data?.meta ?? meta
  const preview = viewAs !== null
  const sample = viewAs === 'sample'
  const [readyOpen, setReadyOpen] = useState(false)
  const [reporting, setReporting] = useState<ReportKind | null>(null)

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && !readyOpen && reporting === null) onClose()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose, readyOpen, reporting])

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['cleaner-turnover', id] })
    void queryClient.invalidateQueries({ queryKey: ['cleaner-turnovers'] })
  }

  const place =
    turnover === undefined ? 'Turnover' : turnover.unit === null ? turnover.property.name : `${turnover.property.name} · ${turnover.unit.name}`

  return createPortal(
    <>
      <div className="dialog-backdrop cleaner-sheet__backdrop" role="presentation" onClick={onClose}>
        <div
          className="dialog cleaner-sheet"
          role="dialog"
          aria-modal="true"
          aria-labelledby={titleId}
          onClick={(event) => event.stopPropagation()}
        >
          <header className="dialog__header cleaner-sheet__header">
            <div className="cleaner-sheet__heading">
              <h2 id={titleId}>{place}</h2>
              {turnover !== undefined && (
                <p className="small muted cleaner-sheet__sub">
                  {formatDayShort(turnover.date)} · {turnover.reference}{' '}
                  <Chip label={turnover.state_label} colour={turnover.state_colour} />
                </p>
              )}
            </div>
            <button type="button" className="btn btn--ghost cleaner-sheet__close" onClick={onClose} aria-label="Close">
              <X size={18} aria-hidden />
            </button>
          </header>

          <div className="dialog__body cleaner-sheet__body">
            <QueryState isLoading={query.isLoading} error={query.error}>
              {turnover !== undefined && (
                <Detail
                  turnover={turnover}
                  meta={portalMeta}
                  preview={preview}
                  sample={sample}
                  checklist={checklist}
                  onChanged={refresh}
                  onReport={setReporting}
                />
              )}
            </QueryState>
          </div>

          {turnover !== undefined && (
            <ActionBar
              turnover={turnover}
              preview={preview}
              sample={sample}
              remaining={turnover.checklist.sections.flatMap((section) => section.items).filter((item) => checklist.statusOf(turnover.id, item) === 'pending').length}
              onChanged={refresh}
              onMarkReady={() => setReadyOpen(true)}
            />
          )}
        </div>
      </div>

      {readyOpen && turnover !== undefined && (
        <MarkReadySheet<CleanerReadyResponse>
          turnover={turnover}
          task={{ id: turnover.id, reference: turnover.reference, checklist: turnover.checklist, checklist_items: [] }}
          draft={draft}
          onDraftChange={onDraftChange}
          photosNotice={portalMeta?.photos_notice ?? null}
          allowVideo
          limits={turnover.limits}
          proofOnFile={readyProof(turnover)}
          submit={async (current) => {
            // One file at a time, each kept once however often it is retried,
            // then the clean itself.
            for (const photo of current.photos) {
              await uploadMedia(turnover.id, {
                file: photo.file,
                stage: 'ready',
                durationSeconds: photo.duration ?? null,
                poster: photo.poster ?? null,
                clientKey: keyFor(photo.file),
              })
            }
            return markCleanReady(turnover.id, current.note)
          }}
          onClose={() => setReadyOpen(false)}
          onDone={(result) => {
            setReadyOpen(false)
            onDraftDone()
            toast(result.already_ready ? 'This unit was already marked ready' : 'Unit marked ready', {
              body: result.already_ready ? 'Nothing was sent twice.' : 'Your coordinator has been told in Habitat.',
            })
            refresh()
          }}
        />
      )}

      {reporting !== null && turnover !== undefined && (
        <ReportSheet
          turnoverId={turnover.id}
          initialKind={reporting}
          limits={turnover.limits}
          onClose={() => setReporting(null)}
          onDone={(result) => {
            setReporting(null)
            toast(result.already ? 'Already reported' : `${result.data.kind_label} reported`, {
              body: 'Your coordinator has been told in Habitat.',
            })
            refresh()
          }}
        />
      )}
    </>,
    document.body,
  )
}

/** Photos and videos of the finished unit already on the clean. */
function readyProof(turnover: CleanerTurnoverDetail): number {
  return turnover.media.filter(
    (media) => (media.stage === 'ready' || media.stage === 'after') && media.report_id === null && media.supply_flag_id === null,
  ).length
}

function Section({ title, icon, children }: { title: string; icon?: ReactNode; children: ReactNode }) {
  return (
    <section className="cleaner-section" aria-label={title}>
      <h3 className="cleaner-section__title">
        {icon}
        {title}
      </h3>
      {children}
    </section>
  )
}

function Detail({
  turnover,
  meta,
  preview,
  sample,
  checklist,
  onChanged,
  onReport,
}: {
  turnover: CleanerTurnoverDetail
  meta: PortalMeta | undefined
  preview: boolean
  sample: boolean
  checklist: PortalChecklist
  onChanged: () => void
  onReport: (kind: ReportKind) => void
}) {
  const now = useNow(30_000)
  const zone = turnover.timezone
  const clock = (at: string | null | undefined) => (at ? formatClock(at, { timeZone: zone }) : '—')
  const limits = turnover.limits ?? meta?.limits ?? DEFAULT_LIMITS
  const open = turnover.state !== 'cancelled' && turnover.ready === null && turnover.timer.completed_at === null
  const started = turnover.timer.started_at !== null && open
  const canAddMedia = !preview && open
  const [uploading, setUploading] = useState<string[]>([])
  const [mediaProblem, setMediaProblem] = useState<string | null>(null)
  const [supplyProblem, setSupplyProblem] = useState<string | null>(null)
  const [stage, setStage] = useState<MediaStage>(started ? 'after' : 'before')

  const tickReason = preview && !sample
    ? PREVIEW_ONLY
    : sample
      ? 'Sample day: ticks stay on this screen and are not saved.'
      : !open
        ? null
        : !started
          ? 'Tap Start before ticking the checklist: it starts the timer.'
          : null

  async function upload(item: CleanerChecklistItem | null, picked: PickedMedia, chosenStage: MediaStage = 'after', replaces: string | null = null) {
    const busyKey = item?.id ?? 'turnover'
    setUploading((current) => [...current, busyKey])
    if (item !== null) checklist.refuse(item.id, null)
    else setMediaProblem(null)

    try {
      await uploadMedia(turnover.id, {
        file: picked.file,
        stage: chosenStage,
        checklistItemId: item?.id ?? null,
        durationSeconds: picked.duration,
        poster: picked.poster,
        replaces,
        clientKey: keyFor(picked.file),
      })
      onChanged()
    } catch (error) {
      const message = messageOf(error, OFFLINE)
      if (item !== null) checklist.refuse(item.id, message)
      else setMediaProblem(message)
    } finally {
      setUploading((current) => {
        const index = current.indexOf(busyKey)
        return index === -1 ? current : [...current.slice(0, index), ...current.slice(index + 1)]
      })
    }
  }

  const remove = useMutation({
    mutationFn: (media: CleanerMedia) => deleteMedia(turnover.id, media.id),
    onSuccess: onChanged,
    onError: (error, media) => {
      const message = messageOf(error, OFFLINE)
      if (media.checklist_item_id !== null) checklist.refuse(media.checklist_item_id, message)
      else setMediaProblem(message)
    },
  })

  const supply = useMutation({
    mutationFn: ({ item, note }: { item: string; note: string | null }) => flagSupply(turnover.id, item, note),
    onMutate: () => setSupplyProblem(null),
    onSuccess: (result) => {
      toast(result.already ? 'Already flagged' : `${result.data.label}: flagged as low`, { body: 'Your coordinator has been told in Habitat.' })
      onChanged()
    },
    onError: (error) => setSupplyProblem(messageOf(error, OFFLINE)),
  })

  const unflag = useMutation({
    mutationFn: (flagId: string) => withdrawSupply(turnover.id, flagId),
    onMutate: () => setSupplyProblem(null),
    onSuccess: onChanged,
    onError: (error) => setSupplyProblem(messageOf(error, OFFLINE)),
  })

  const mine = turnover.media.filter((media) => media.mine && media.checklist_item_id === null && media.report_id === null && media.supply_flag_id === null)
  const arrival = turnover.next_check_in

  return (
    <div className="cleaner-detail">
      {turnover.issue !== null && (
        <p className="notice notice--warning small cleaner-detail__issue">
          <TriangleAlert size={14} aria-hidden /> Flagged: {turnover.issue.summary ?? 'an issue was reported'}
        </p>
      )}

      <Section title="Where" icon={<MapPin size={16} aria-hidden />}>
        <p className="cleaner-detail__address">{turnover.property.address ?? 'No address on file. Ask your coordinator.'}</p>
        {turnover.property.map_url !== null && (
          <a className="btn btn--secondary cleaner-detail__maps" href={turnover.property.map_url} target="_blank" rel="noopener noreferrer">
            <MapPin size={16} aria-hidden /> Open in Maps
          </a>
        )}
      </Section>

      <Section title="Getting in" icon={<KeyRound size={16} aria-hidden />}>
        {turnover.access.notes !== null && turnover.access.notes !== '' ? (
          <p className="cleaner-detail__access">{turnover.access.notes}</p>
        ) : (
          <p className="small muted">No access notes for this place.</p>
        )}
        {turnover.access.codes.map((code, index) => (
          <AccessCode key={`${code.label}-${index}`} code={code} zone={zone} />
        ))}
      </Section>

      <Section title="Times" icon={<Clock size={16} aria-hidden />}>
        <dl className="cleaner-times">
          <div>
            <dt>Checkout</dt>
            <dd>
              {clock(turnover.checkout?.at ?? turnover.window.from)}
              {turnover.checkout?.late === true && <span className="cleaner-badge">Late checkout</span>}
              {turnover.checkout !== null && turnover.checkout.guests !== null && (
                <span className="small muted">
                  {' '}
                  · {turnover.checkout.guest_first_name ?? 'Guest'}, {turnover.checkout.guests} {turnover.checkout.guests === 1 ? 'guest' : 'guests'}
                </span>
              )}
            </dd>
          </div>
          <div>
            <dt>Next check-in</dt>
            <dd>
              {arrival === null ? (
                'No arrival booked yet'
              ) : (
                <>
                  {arrival.same_day ? clock(arrival.at) : `${formatDayShort(arrival.date)} ${clock(arrival.at)}`}
                  {arrival.same_day && <span className="cleaner-badge cleaner-badge--amber">Same-day</span>}
                  {arrival.early && <span className="cleaner-badge">Early check-in</span>}
                  {arrival.at !== null && open && (
                    <span className="cleaner-countdown" aria-live="off">
                      {' '}
                      {formatCountdown(arrival.at, now)}
                    </span>
                  )}
                  <span className="small muted cleaner-times__guests">
                    {arrival.guest_first_name ?? 'Guest'}
                    {arrival.guests !== null && `, ${arrival.guests} ${arrival.guests === 1 ? 'guest' : 'guests'}`}
                    {arrival.nights !== null && ` · ${arrival.nights} ${arrival.nights === 1 ? 'night' : 'nights'}`}
                  </span>
                </>
              )}
            </dd>
          </div>
          {turnover.window.minutes !== null && (
            <div>
              <dt>Time to clean</dt>
              <dd>
                {elapsedWords(turnover.window.minutes)}
                {turnover.window.estimated_minutes !== null && <span className="small muted"> · usually {elapsedWords(turnover.window.estimated_minutes)}</span>}
                {turnover.window.tight && <span className="cleaner-badge cleaner-badge--rose">Tight</span>}
              </dd>
            </div>
          )}
        </dl>
        <p className="small muted">Times in {zoneLabel(zone, now)}.</p>
      </Section>

      {turnover.prep_notes.length > 0 && (
        <Section title="Prepare for the next guests">
          <ul className="cleaner-prep">
            {turnover.prep_notes.map((note, index) => (
              <li key={`${note.kind}-${index}`}>
                <strong>{note.label}:</strong> {note.text}
              </li>
            ))}
          </ul>
        </Section>
      )}

      {turnover.photo_check != null && turnover.photo_check.notes.length > 0 && (
        <Section title="To fix before this is done">
          <ul className="cleaner-reports">
            {turnover.photo_check.notes.map((note) => (
              <li key={note.photo_id} className="cleaner-reports__item">
                <strong>{note.room}</strong>
                <ul className="cleaner-fixes">
                  {note.fixes.map((fix) => (
                    <li key={fix}>{fix}</li>
                  ))}
                </ul>
                {note.photo_url !== null && (
                  <a className="small" href={note.photo_url} target="_blank" rel="noreferrer">
                    See the photo
                  </a>
                )}
              </li>
            ))}
          </ul>
        </Section>
      )}

      <Section title="Checklist">
        <ChecklistPanel
          sections={turnover.checklist.sections}
          statusOf={(item) => checklist.statusOf(turnover.id, item)}
          canTick={sample || (!preview && started)}
          tickReason={tickReason}
          canAddMedia={canAddMedia}
          limits={limits}
          busy={uploading}
          refusals={checklist.refusals}
          actions={{
            set: (item, status, note) => checklist.set(turnover.id, item, status, note ?? null, sample),
            upload: (item, picked) => void upload(item, picked, 'after'),
            remove: (media) => remove.mutate(media),
            replace: (media, picked) =>
              void upload(
                turnover.checklist.sections.flatMap((section) => section.items).find((item) => item.id === media.checklist_item_id) ?? null,
                picked,
                (media.stage as MediaStage) ?? 'after',
                media.id,
              ),
          }}
        />
      </Section>

      <Section title="Your photos and videos">
        {preview ? (
          <p className="cleaner-note small">{PREVIEW_ONLY}</p>
        ) : canAddMedia ? (
          <>
            <Segmented
              label="Which photos"
              value={stage === 'before' ? 'before' : 'after'}
              options={[
                { value: 'before', label: 'Before' },
                { value: 'after', label: 'After' },
              ]}
              onChange={(value) => setStage(value)}
            />
            <MediaPicker limits={limits} multiple disabled={uploading.includes('turnover')} onPicked={(picked) => picked.forEach((media) => void upload(null, media, stage))} />
            {uploading.includes('turnover') && (
              <p className="small muted" role="status">
                Uploading…
              </p>
            )}
          </>
        ) : null}
        {mediaProblem !== null && (
          <p className="cleaner-problems small" role="alert">
            {mediaProblem}
          </p>
        )}
        {mine.length > 0 ? (
          <ul className="cleaner-media-grid" aria-label="Your photos and videos">
            {mine.map((media) => (
              <MediaTile
                key={media.id}
                media={media}
                editable={canAddMedia && media.can_delete}
                limits={limits}
                onDelete={(each) => remove.mutate(each)}
                onReplace={(each, picked) => void upload(null, picked, (each.stage as MediaStage) ?? 'after', each.id)}
              />
            ))}
          </ul>
        ) : (
          <p className="small muted">None yet.</p>
        )}
      </Section>

      <Section title="Running low">
        <SuppliesPanel
          catalogue={meta?.supplies ?? []}
          flags={turnover.supply_flags}
          disabled={preview || turnover.state === 'cancelled'}
          disabledReason={preview ? PREVIEW_ONLY : null}
          pending={supply.isPending ? (supply.variables?.item ?? null) : null}
          onFlag={(item, note) => supply.mutate({ item, note })}
          onWithdraw={(flag) => unflag.mutate(flag.id)}
        />
        {supplyProblem !== null && (
          <p className="cleaner-problems small" role="alert">
            {supplyProblem}
          </p>
        )}
      </Section>

      <Section title="Report">
        <div className="cleaner-report-buttons">
          <button type="button" className="btn btn--secondary" disabled={preview || turnover.state === 'cancelled'} onClick={() => onReport('issue')}>
            Report an issue
          </button>
          <button type="button" className="btn btn--secondary" disabled={preview || turnover.state === 'cancelled'} onClick={() => onReport('damage')}>
            Report damage
          </button>
          <button type="button" className="btn btn--secondary" disabled={preview || turnover.state === 'cancelled'} onClick={() => onReport('left_behind')}>
            Left behind
          </button>
        </div>
        {preview && <p className="cleaner-note small">{PREVIEW_ONLY}</p>}
        {turnover.reports.length > 0 && (
          <ul className="cleaner-reports">
            {turnover.reports.map((report) => (
              <li key={report.id} className="cleaner-reports__item">
                <strong>{report.kind_label}</strong>
                {report.severity !== null && <span className="small muted"> · {report.severity}</span>}
                <p className="cleaner-reports__summary">{report.summary}</p>
                {report.media.length > 0 && <p className="small muted">{report.media.length} attached</p>}
              </li>
            ))}
          </ul>
        )}
      </Section>
    </div>
  )
}

function AccessCode({ code, zone }: { code: AccessCodeShown; zone: string }) {
  const [shown, setShown] = useState(false)

  return (
    <div className="cleaner-code">
      <span className="cleaner-code__label">{code.label}</span>
      {shown ? (
        <span className="cleaner-code__value" aria-label={`Code ${code.code.split('').join(' ')}`}>
          {code.code}
        </span>
      ) : (
        <button type="button" className="btn btn--secondary btn--sm cleaner-code__reveal" onClick={() => setShown(true)}>
          Tap to reveal the code
        </button>
      )}
      {code.valid_until !== null && <span className="small muted">Works until {formatClock(code.valid_until, { timeZone: zone })}</span>}
    </div>
  )
}

function ActionBar({
  turnover,
  preview,
  sample,
  remaining,
  onChanged,
  onMarkReady,
}: {
  turnover: CleanerTurnoverDetail
  preview: boolean
  sample: boolean
  remaining: number
  onChanged: () => void
  onMarkReady: () => void
}) {
  const now = useNow(30_000)
  const move = useMutation({
    mutationFn: (action: 'accept' | 'start') => transitionTurnover(turnover.id, action),
    onSuccess: (result, action) => {
      if (!result.already) toast(action === 'accept' ? 'Clean accepted' : 'Clean started: the timer is running')
      onChanged()
    },
  })

  const zone = turnover.timezone
  const { actions, ready, timer } = turnover
  const unproven = turnover.checklist.sections.flatMap((section) => section.items).filter((item) => item.proof !== null && !proofMet(item))
  const error = move.error !== null && !move.isPending ? messageOf(move.error, OFFLINE) : null

  if (ready !== null) {
    const words = [
      ready.photos > 0 ? `${ready.photos} ${ready.photos === 1 ? 'photo' : 'photos'}` : null,
      ready.videos > 0 ? `${ready.videos} ${ready.videos === 1 ? 'video' : 'videos'}` : null,
    ].filter(Boolean)

    return (
      <footer className="cleaner-actions cleaner-actions--done">
        <p className="cleaner-actions__done">
          <CircleCheck size={18} aria-hidden /> Unit ready at {formatClock(ready.at, { timeZone: zone })}
          {words.length > 0 && ` · ${words.join(', ')}`}
        </p>
      </footer>
    )
  }

  if (turnover.state === 'cancelled') {
    return (
      <footer className="cleaner-actions">
        <p className="small muted">This clean was cancelled. There is nothing to do.</p>
      </footer>
    )
  }

  const off = preview
  const reason = preview ? (sample ? 'Sample day: these buttons show the way, and change nothing.' : PREVIEW_ONLY) : null

  return (
    <footer className="cleaner-actions">
      {timer.started_at !== null && (
        <p className="cleaner-timer" aria-label="Time on this clean">
          <Clock size={15} aria-hidden /> Started {formatClock(timer.started_at, { timeZone: zone })} ·{' '}
          <strong>{elapsedWords((now.getTime() - Date.parse(timer.started_at)) / 60000)}</strong>
          {timer.estimated_minutes !== null && <span className="small muted"> of about {elapsedWords(timer.estimated_minutes)}</span>}
        </p>
      )}
      {reason !== null && <p className="cleaner-note small">{reason}</p>}
      {error !== null && (
        <p className="cleaner-problems small" role="alert">
          {error}
        </p>
      )}
      <div className="cleaner-actions__buttons">
        {actions.accept && (
          <button type="button" className="btn btn--primary btn--lg" disabled={off || move.isPending} onClick={() => move.mutate('accept')}>
            <ThumbsUp size={16} aria-hidden /> Accept
          </button>
        )}
        {actions.start && (
          <button
            type="button"
            className={`btn ${actions.accept ? 'btn--secondary' : 'btn--primary'} btn--lg`}
            disabled={off || move.isPending}
            onClick={() => move.mutate('start')}
          >
            <Play size={16} aria-hidden /> Start
          </button>
        )}
        {actions.mark_ready && (
          <button
            type="button"
            className="btn btn--primary btn--lg"
            disabled={off || remaining > 0}
            onClick={onMarkReady}
          >
            <CircleCheck size={16} aria-hidden /> Mark unit ready
          </button>
        )}
      </div>
      {actions.mark_ready && !off && remaining > 0 && (
        <p className="small muted">
          Finish the checklist first: {remaining} left{unproven.length > 0 && `, ${unproven.length} still needing proof`}.
        </p>
      )}
    </footer>
  )
}
