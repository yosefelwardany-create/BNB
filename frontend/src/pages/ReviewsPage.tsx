import { useEffect, useMemo, useState } from 'react'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { useSearchParams } from 'react-router-dom'
import { api, ApiError } from '@/api/client'
import type { Paginated } from '@/api/types'
import type {
  ChannelReview,
  ReplyMode,
  ReviewSettings,
  ReviewSettingsProperty,
  ReviewSummaryWithTrend,
} from '@/api/reviews'
import { REPLY_MODES } from '@/api/reviews'
import { Chip } from '@/components/Chip'
import { QueryState } from '@/components/QueryState'
import { formatNumber, formatPercent } from '@/lib/format'
import { formatDay, formatMoment } from '@/lib/datetime'
import { RecordDialog } from '@/components/RecordDialog'
import { useRecordDialog } from '@/lib/useRecordDialog'
import type { FieldSpec, RecordValues } from '@/components/RecordDialog'
import { useAuth } from '@/lib/auth'
import { usePropertyOptions } from '@/lib/options'
import { CountUp } from '@/components/CountUp'

const VIEWS = [
  { value: 'awaiting', label: 'Awaiting a reply' },
  { value: 'negative', label: 'Negative' },
  { value: 'all', label: 'All' },
  { value: 'hidden', label: 'Including hidden' },
]

function errorText(error: unknown): string {
  return error instanceof ApiError ? error.message : 'That action could not be completed.'
}

/**
 * Reviews.
 *
 * Ratings arrive on different scales — one channel rates out of five, another
 * out of ten — so the raw score is shown with its own scale beside the
 * normalised percentage rather than being silently rescaled into a single
 * number nobody can check.
 *
 * "Which properties" is kept for the account on the server: it decides what
 * is shown and added up here, which reviews are imported, and which the bot
 * may answer. A reply is posted to the channel the review is on where that
 * channel takes one, and the screen says where it went: Posting…, Posted,
 * Failed (with the channel's reason), or saved here only, in the channel's
 * name, where it does not.
 */
export function ReviewsPage() {
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const [searchParams] = useSearchParams()
  const focused = searchParams.get('review')

  const { options: properties } = usePropertyOptions()
  const reviewDialog = useRecordDialog<never>()

  const reviewFields: FieldSpec[] = useMemo(
    () => [
      { name: 'property_id', label: 'Property', type: 'select', options: properties, required: true },
      {
        name: 'direction',
        label: 'Who wrote it',
        type: 'select',
        options: [
          { value: 'guest_to_host', label: 'The guest, about us' },
          { value: 'host_to_guest', label: 'Us, about the guest' },
        ],
      },
      { name: 'rating', label: 'Rating', type: 'number', hint: 'Out of five unless the scale below says otherwise.' },
      { name: 'rating_scale', label: 'Out of', type: 'number', placeholder: '5' },
      { name: 'title', label: 'Title', type: 'text' },
      { name: 'public_comment', label: 'What they wrote', type: 'textarea', rows: 4 },
      { name: 'private_comment', label: 'Private feedback', type: 'textarea' },
      { name: 'submitted_at', label: 'Left on', type: 'date' },
    ],
    [properties],
  )

  const refreshReviews = () => {
    void queryClient.invalidateQueries({ queryKey: ['reviews'] })
    void queryClient.invalidateQueries({ queryKey: ['reviews-summary'] })
  }

  const createReview = useMutation({
    mutationFn: (values: RecordValues) => api.post('reviews', values),
    onSuccess: () => {
      reviewDialog.close()
      refreshReviews()
    },
  })

  const [view, setView] = useState('awaiting')
  const [page, setPage] = useState(1)

  const filters = {
    awaiting_response: view === 'awaiting' ? true : undefined,
    negative_only: view === 'negative' ? true : undefined,
    include_hidden: view === 'hidden' ? true : undefined,
  }

  const settings = useQuery({
    queryKey: ['review-settings'],
    queryFn: () => api.get<{ data: ReviewSettings }>('review-settings'),
  })

  const list = useQuery({
    queryKey: ['reviews', { view, page }],
    queryFn: () => api.get<Paginated<ChannelReview>>('reviews', { ...filters, page, per_page: 25 }),
    placeholderData: keepPreviousData,
  })

  const summary = useQuery({
    queryKey: ['reviews-summary'],
    queryFn: () =>
      api.get<{ data: ReviewSummaryWithTrend; meta: { note: string } }>('reviews/summary'),
  })

  const visibility = useMutation({
    mutationFn: ({ review, hide }: { review: ChannelReview; hide: boolean }) =>
      api.post(`reviews/${review.id}/${hide ? 'hide' : 'unhide'}`),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['reviews'] }),
  })

  const reviews = list.data?.data ?? []
  const meta = list.data?.meta
  const figures = summary.data?.data

  // From a notification: bring that review into view.
  useEffect(() => {
    if (focused === null || reviews.length === 0) return
    document.getElementById(`review-${focused}`)?.scrollIntoView?.({ block: 'center' })
  }, [focused, reviews.length])

  return (
    <>
      {reviewDialog.isOpen && (
        <RecordDialog
          title="Log a review"
          description="A review left somewhere this platform is not connected to. Recording it here keeps the property's rating and the response queue honest."
          fields={reviewFields}
          submitLabel="Log review"
          pending={createReview.isPending}
          error={createReview.error}
          onSubmit={(values) => createReview.mutate(values)}
          onClose={reviewDialog.close}
        />
      )}

      <div className="page-header">
        <div>
          <h1>Reviews</h1>
          <div className="page-header__subtitle">
            {figures
              ? `${formatNumber(figures.reviews)} review(s) · ${formatNumber(
                  figures.awaiting_response,
                )} awaiting a reply`
              : 'Loading…'}
          </div>
        </div>

        <div className="row">
          {can('reviews.respond') && (
            <button type="button" className="btn btn--primary btn--sm" onClick={reviewDialog.create}>
              <Plus size={15} aria-hidden /> Log a review
            </button>
          )}
          {VIEWS.map((option) => (
            <button
              key={option.value}
              type="button"
              className={view === option.value ? 'btn btn--sm' : 'btn btn--ghost btn--sm'}
              onClick={() => {
                setView(option.value)
                setPage(1)
              }}
            >
              {option.label}
            </button>
          ))}
        </div>
      </div>

      <QueryState isLoading={settings.isLoading} error={settings.error}>
        {settings.data !== undefined && (
          <PropertyChoice
            settings={settings.data.data}
            mayChoose={can('reviews.respond') || can('reviews.auto_reply')}
            onSaved={(next) => {
              queryClient.setQueryData(['review-settings'], { data: next })
              refreshReviews()
            }}
          />
        )}
      </QueryState>

      <QueryState isLoading={summary.isLoading} error={summary.error}>
        <div className="grid grid--stats mb-3">
          <div className="card card__body">
            <div className="stat__label">Average</div>
            <div className="stat__value">
              <CountUp
                value={
                  figures?.average_out_of_five === null || figures === undefined
                    ? '—'
                    : `${figures.average_out_of_five.toFixed(2)} / 5`
                }
              />
            </div>
            <div className="stat__meta">
              {figures ? `From ${formatNumber(figures.reviews)} review(s) in the chosen properties. ` : ''}
              {/* The caveat the server sends, shown rather than dropped: an
                  average across channels that rate out of 5 and out of 10
                  means nothing unless the reader knows it was normalised. */}
              {summary.data?.meta.note}
            </div>
          </div>

          <div className="card card__body">
            <div className="stat__label">Trend</div>
            <div className="stat__value">
              <CountUp value={trendValue(figures)} />
            </div>
            <div className="stat__meta">{trendText(figures)}</div>
          </div>

          <div className="card card__body">
            <div className="stat__label">Response rate</div>
            <div className="stat__value">
              <CountUp value={figures ? formatPercent(figures.response_rate) : '—'} />
            </div>
            <div className="stat__meta">
              {figures ? `${formatNumber(figures.responded)} answered` : ''}
            </div>
          </div>

          <div className="card card__body">
            <div className="stat__label">Negative</div>
            <div className="stat__value">
              <CountUp value={figures ? formatNumber(figures.negative) : '—'} />
            </div>
            <div className="stat__meta">Scored below the acceptable threshold</div>
          </div>
        </div>
      </QueryState>

      {visibility.error !== null && (
        <div className="notice notice--error" role="alert">
          {errorText(visibility.error)}
        </div>
      )}

      <QueryState
        isLoading={list.isLoading}
        error={list.error}
        isEmpty={reviews.length === 0}
        emptyTitle="Nothing here"
        emptyBody="No reviews match this view in the chosen properties."
      >
        <div className="stack">
          {reviews.map((review) => (
            <ReviewCard
              key={review.id}
              review={review}
              mayRespond={can('reviews.respond')}
              onChanged={refreshReviews}
              onVisibility={(hide) => visibility.mutate({ review, hide })}
              visibilityPending={visibility.isPending}
            />
          ))}
        </div>

        {meta !== undefined && meta.last_page > 1 && (
          <div className="row row--between mt-3">
            <span className="small faint">
              Page {meta.current_page} of {meta.last_page}
            </span>
            <div className="row">
              <button
                type="button"
                className="btn btn--ghost btn--sm"
                disabled={meta.current_page <= 1}
                onClick={() => setPage((current) => current - 1)}
              >
                Previous
              </button>
              <button
                type="button"
                className="btn btn--ghost btn--sm"
                disabled={meta.current_page >= meta.last_page}
                onClick={() => setPage((current) => current + 1)}
              >
                Next
              </button>
            </div>
          </div>
        )}
      </QueryState>
    </>
  )
}

function trendValue(figures: ReviewSummaryWithTrend | undefined): string {
  const change = figures?.trend?.change_out_of_five
  if (change === null || change === undefined) return '—'
  if (change === 0) return 'Level'

  return `${change > 0 ? '▲' : '▼'} ${Math.abs(change).toFixed(2)}`
}

function trendText(figures: ReviewSummaryWithTrend | undefined): string {
  const trend = figures?.trend
  if (trend === undefined) return ''
  if (trend.recent_out_of_five === null) return 'No reviews in the last 90 days.'
  if (trend.previous_out_of_five === null) {
    return `${trend.recent_out_of_five.toFixed(2)} / 5 over the last 90 days, with none in the 90 before to compare.`
  }

  return `${trend.recent_out_of_five.toFixed(2)} / 5 over the last 90 days, against ${trend.previous_out_of_five.toFixed(2)} in the 90 before.`
}

/**
 * "Which properties": what this screen shows and adds up, which reviews are
 * imported, and which the bot may answer — kept for the account. Each
 * property's reply mode sits beside it.
 */
function PropertyChoice({
  settings,
  mayChoose,
  onSaved,
}: {
  settings: ReviewSettings
  mayChoose: boolean
  onSaved: (settings: ReviewSettings) => void
}) {
  const selected = settings.properties.filter((property) => property.selected).map((property) => property.id)
  const everything = settings.property_ids === null

  const choose = useMutation({
    mutationFn: (propertyIds: string[]) =>
      api.put<{ data: ReviewSettings }>('review-settings/properties', { property_ids: propertyIds }),
    onSuccess: (answer) => onSaved(answer.data),
  })

  const mode = useMutation({
    mutationFn: ({ property, value }: { property: ReviewSettingsProperty; value: ReplyMode }) =>
      api.put<{ data: ReviewSettings }>(`review-settings/properties/${property.id}`, { mode: value }),
    onSuccess: (answer) => onSaved(answer.data),
  })

  const toggle = (property: ReviewSettingsProperty, on: boolean) => {
    const next = on ? [...selected, property.id] : selected.filter((id) => id !== property.id)
    // Every property chosen is the same as none chosen: every property,
    // including ones added later.
    choose.mutate(next.length === settings.properties.length ? [] : next)
  }

  const error = choose.error ?? mode.error

  return (
    <section className="card card__body mb-3" aria-labelledby="review-properties">
      <div className="row row--between">
        <h2 id="review-properties" className="strong">
          Which properties
        </h2>
        <span className="small faint">
          {everything
            ? 'Every property'
            : `${formatNumber(selected.length)} of ${formatNumber(settings.properties.length)}`}
          {choose.isPending && ' · Saving…'}
        </span>
      </div>
      <p className="small faint">
        What this screen shows and adds up, which reviews are brought in from the channels, and which
        the bot may answer. Kept for the whole account.
      </p>

      {!settings.ai_live && (
        <div className="notice notice--info small">
          No live AI is set up, so the bot writes a plain template and every draft waits for a person,
          whatever the mode.
        </div>
      )}

      {error !== null && (
        <div className="notice notice--error" role="alert">
          {errorText(error)}
        </div>
      )}

      <div className="table-wrap">
        <table className="data">
          <thead>
            <tr>
              <th scope="col">Property</th>
              <th scope="col">Bot replies</th>
              <th scope="col">Replies go to</th>
            </tr>
          </thead>
          <tbody>
            {settings.properties.map((property) => {
              const isLast = property.selected && selected.length === 1
              const current = REPLY_MODES.find((option) => option.value === property.reply_mode)

              return (
                <tr key={property.id}>
                  <td>
                    <label className="row">
                      <input
                        type="checkbox"
                        checked={property.selected}
                        disabled={!mayChoose || choose.isPending || isLast}
                        title={isLast ? 'At least one property stays chosen.' : undefined}
                        onChange={(event) => toggle(property, event.target.checked)}
                      />
                      <span>{property.name}</span>
                    </label>
                  </td>
                  <td>
                    {settings.can_choose_reply_mode ? (
                      <select
                        aria-label={`Bot replies for ${property.name}`}
                        value={property.reply_mode}
                        disabled={mode.isPending}
                        onChange={(event) =>
                          mode.mutate({ property, value: event.target.value as ReplyMode })
                        }
                      >
                        {REPLY_MODES.map((option) => (
                          <option key={option.value} value={option.value}>
                            {option.label}
                          </option>
                        ))}
                      </select>
                    ) : (
                      <span>{current?.label}</span>
                    )}
                    <div className="small faint">{current?.hint}</div>
                  </td>
                  <td className="small">
                    {property.channels.length === 0
                      ? 'No channel connected'
                      : property.channels
                          .map((channel) =>
                            channel.posts_replies
                              ? `${channel.name}: posted there`
                              : `${channel.name}: saved here only`,
                          )
                          .join(' · ')}
                  </td>
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>
    </section>
  )
}

/**
 * One review, its reply and where that reply went.
 */
function ReviewCard({
  review,
  mayRespond,
  onChanged,
  onVisibility,
  visibilityPending,
}: {
  review: ChannelReview
  mayRespond: boolean
  onChanged: () => void
  onVisibility: (hide: boolean) => void
  visibilityPending: boolean
}) {
  const [replying, setReplying] = useState(false)
  const [draft, setDraft] = useState('')
  const channel = review.channel_label

  const respond = useMutation({
    mutationFn: (response: string) =>
      api.post<{ data: ChannelReview }>(`reviews/${review.id}/response`, { response }),
    onSuccess: (answer) => {
      // Closed once it landed; a failure stays open to try again.
      if (answer.data.reply_status !== 'failed') {
        setReplying(false)
        setDraft('')
      }
      onChanged()
    },
  })

  const name = review.guest?.display_name ?? review.reviewer_name ?? 'Guest'
  const posting = respond.isPending || review.reply_status === 'posting'
  const draftWaiting = review.auto_reply?.is_open === true
  // Answered once on a channel: a posted reply is not replaced from here.
  const mayReply = mayRespond && !review.hidden_on_channel && !posting && review.reply_status !== 'posted'

  return (
    <article id={`review-${review.id}`} className="card card__body">
      <div className="row row--between">
        <div className="row">
          <span className="strong">{name}</span>
          <Chip label={channel ?? review.source} colour="slate" />
          {review.is_negative && <Chip label="Negative" colour="rose" />}
          {review.hidden_on_channel && (
            <Chip label={`Hidden on ${channel ?? 'the channel'} until you review the guest`} colour="amber" />
          )}
          {review.is_hidden_internally && (
            // Said exactly: hiding it here does nothing to the copy the
            // public can still read on the channel.
            <Chip label="Hidden here, still public there" colour="amber" />
          )}
        </div>

        <div className="row small faint">
          {review.score_label !== null && (
            <span className="strong">
              {review.score_label} / {review.rating_scale}
            </span>
          )}
          {review.rating_percent !== null && <span>({formatPercent(review.rating_percent)})</span>}
          <span>{formatDay(review.submitted_at)}</span>
        </div>
      </div>

      <div className="small faint">{review.property?.name ?? '—'}</div>

      {review.title !== null && <div className="strong mt-2">{review.title}</div>}

      {review.public_comment !== null && <p className="wrap">{review.public_comment}</p>}

      {review.private_comment !== null && (
        <div className="panel">
          <div className="small strong">Private to us</div>
          <p className="wrap small">{review.private_comment}</p>
        </div>
      )}

      {review.hidden_on_channel && (
        <p className="small faint">
          {channel ?? 'The channel'} shows this review once you have reviewed the guest there. It can be
          answered then.
        </p>
      )}

      {posting && (
        <div className="row mt-2" role="status">
          <Chip label="Posting…" colour="sky" />
        </div>
      )}

      {review.reply_status === 'failed' && !posting && (
        <div className="notice notice--error mt-2" role="alert">
          Failed ({review.reply_error ?? 'the channel did not accept the reply'})
        </div>
      )}

      {respond.error !== null && (
        <div className="notice notice--error mt-2" role="alert">
          {errorText(respond.error)}
        </div>
      )}

      {review.has_response && (
        <div className="panel">
          <div className="row row--between small">
            <span className="row">
              <span className="strong">Our reply</span>
              {review.reply_status === 'posted' && <Chip label="Posted" colour="emerald" />}
              {review.reply_status === 'posted' && channel !== null && (
                <span className="faint">
                  on {channel}
                  {review.reply_posted_at !== null && ` · ${formatMoment(review.reply_posted_at)}`}
                </span>
              )}
              {review.reply_note !== null && <Chip label={review.reply_note} colour="amber" />}
              {review.auto_reply?.was_autonomous === true && review.auto_reply.status === 'executed' && (
                <Chip label="Written and posted by the bot" colour="indigo" />
              )}
            </span>
            <span className="faint">
              {review.response_hours !== null && `after ${Math.round(review.response_hours)}h`}
            </span>
          </div>
          <p className="wrap small">{review.response}</p>
        </div>
      )}

      {draftWaiting && mayRespond && !review.hidden_on_channel && (
        <BotDraft review={review} onChanged={onChanged} />
      )}

      {review.auto_reply?.status === 'failed' &&
        review.auto_reply.outcome !== null &&
        !review.has_response && (
          <div className="notice notice--error mt-2">
            The bot&rsquo;s reply was not posted: {review.auto_reply.outcome}
          </div>
        )}

      {mayReply &&
        !draftWaiting &&
        (replying ? (
          <form
            className="mt-2"
            onSubmit={(event) => {
              event.preventDefault()
              if (draft.trim() !== '') respond.mutate(draft)
            }}
          >
            <textarea
              rows={3}
              value={draft}
              aria-label={`Reply to ${name}`}
              placeholder="Your public reply…"
              onChange={(event) => setDraft(event.target.value)}
            />

            <div className="row row--between mt-2">
              <span className="small faint">
                {/* Where it goes is said before the button, not after it. */}
                {review.posts_to_channel
                  ? `Posted on ${channel ?? 'the channel'} under your property’s name. It cannot be edited there afterwards.`
                  : (review.reply_note ?? 'Saved here.')}
              </span>

              <div className="row">
                <button
                  type="button"
                  className="btn btn--ghost btn--sm"
                  onClick={() => {
                    setReplying(false)
                    setDraft('')
                  }}
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  className="btn btn--sm"
                  disabled={respond.isPending || draft.trim() === ''}
                >
                  {respond.isPending ? 'Posting…' : review.posts_to_channel ? 'Post reply' : 'Save reply'}
                </button>
              </div>
            </div>
          </form>
        ) : (
          <div className="row mt-2">
            <button
              type="button"
              className="btn btn--sm"
              onClick={() => {
                setReplying(true)
                setDraft(review.has_response ? (review.response ?? '') : '')
              }}
            >
              {review.reply_status === 'failed' ? 'Try again' : review.has_response ? 'Edit reply' : 'Reply'}
            </button>

            {!review.has_response && (
              <button
                type="button"
                className="btn btn--ghost btn--sm"
                onClick={() => onVisibility(!review.is_hidden_internally)}
                disabled={visibilityPending}
              >
                {review.is_hidden_internally ? 'Unhide' : 'Hide from our lists'}
              </button>
            )}
          </div>
        ))}
    </article>
  )
}

/**
 * The bot's draft, waiting for a person: why it waited, the words, and the
 * decision. Approve posts exactly the text in the box.
 */
function BotDraft({ review, onChanged }: { review: ChannelReview; onChanged: () => void }) {
  const action = review.auto_reply
  const [text, setText] = useState(action?.reply ?? '')

  const approve = useMutation({
    mutationFn: () =>
      api.post<{ data: ChannelReview }>(`reviews/${review.id}/draft/approve`, { reply: text }),
    onSuccess: onChanged,
  })

  const reject = useMutation({
    mutationFn: () => api.post<{ data: ChannelReview }>(`reviews/${review.id}/draft/reject`, {}),
    onSuccess: onChanged,
  })

  if (action === null || action === undefined) return null

  const error = approve.error ?? reject.error

  return (
    <section className="panel mt-2" aria-label="Bot draft waiting for approval">
      <div className="row small">
        <span className="strong">The bot&rsquo;s draft is waiting for your approval</span>
        {action.expires_at !== null && <span className="faint">until {formatDay(action.expires_at)}</span>}
      </div>

      {action.reasons.length > 0 && (
        <ul className="small" aria-label="Why it waited">
          {action.reasons.map((reason) => (
            <li key={reason.code}>{reason.label}</li>
          ))}
        </ul>
      )}

      <textarea rows={4} value={text} aria-label="Bot draft" onChange={(event) => setText(event.target.value)} />

      {error !== null && (
        <div className="notice notice--error mt-2" role="alert">
          {errorText(error)}
        </div>
      )}

      <div className="row row--between mt-2">
        <span className="small faint">
          {review.posts_to_channel
            ? `Approving posts this text on ${review.channel_label ?? 'the channel'}, exactly as it is above.`
            : (review.reply_note ?? 'Approving saves this text here.')}
        </span>
        <div className="row">
          <button
            type="button"
            className="btn btn--ghost btn--sm"
            disabled={approve.isPending || reject.isPending}
            onClick={() => reject.mutate()}
          >
            Turn down
          </button>
          <button
            type="button"
            className="btn btn--sm"
            disabled={approve.isPending || reject.isPending || text.trim() === ''}
            onClick={() => approve.mutate()}
          >
            {approve.isPending ? 'Posting…' : 'Approve and post'}
          </button>
        </div>
      </div>
    </section>
  )
}
