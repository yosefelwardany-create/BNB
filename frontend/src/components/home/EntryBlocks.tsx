import { useState } from 'react'
import { ArrowUpRight, CircleAlert, Download, Info, TriangleAlert, CircleCheck } from 'lucide-react'
import { api } from '@/api/client'
import type { HomeBlock, HomeButton, HomeCellType, HomeMoney, HomePicture, HomeTone } from '@/api/home'
import { AgentDialog } from '@/components/AgentGroups'
import { Chip } from '@/components/Chip'
import { HomeChart } from '@/components/home/HomeChart'
import { HomeLink } from '@/components/home/HomeLink'
import { useHomeTools } from '@/components/home/HomeContext'
import { SettingControl } from '@/components/home/SettingControl'
import { CheckPhoto } from '@/components/photo-checks/CheckPhoto'
import { formatClock, formatCompact, formatDay, formatMoment } from '@/lib/datetime'
import { formatMoney, formatNumber, formatPercent } from '@/lib/format'
import { toast } from '@/lib/toast'

/** The evidence and controls under an answer, each drawn from records the server read. */
export function EntryBlocks({ blocks }: { blocks: HomeBlock[] }) {
  return blocks.map((block, index) => <Block key={`${block.type}-${index}`} block={block} />)
}

const TONE_CHIP: Record<HomeTone, string> = { neutral: 'slate', good: 'emerald', warning: 'amber', danger: 'rose' }

function Block({ block }: { block: HomeBlock }) {
  const { readOnly } = useHomeTools()

  switch (block.type) {
    case 'figures':
      return <Figures block={block} />
    case 'table':
      return <Table block={block} />
    case 'chart':
      return <HomeChart block={block} />
    case 'records':
      return <Records block={block} />
    case 'photos':
      return <Photos block={block} />
    case 'messages':
      return <Messages block={block} />
    case 'setting':
      return <SettingControl block={block} />
    case 'choices':
      return readOnly ? null : (
        <div className="home-choices" role="group" aria-label={block.prompt}>
          <p>{block.prompt}</p>
          <Buttons items={block.options} />
        </div>
      )
    case 'buttons':
      return <Buttons items={block.items} />
    case 'notice':
      return <Notice tone={block.tone} text={block.text} />
    case 'step':
      return (
        <div className="home-step">
          <p>{block.text}</p>
          <HomeLink href={block.href} className="btn btn--sm">
            {block.label}
            {block.external && <ArrowUpRight size={14} aria-hidden />}
            {block.external && <span className="sr-only"> (opens another site)</span>}
          </HomeLink>
        </div>
      )
    case 'coverage':
      return <Coverage block={block} />
  }
}

const NOTICE_ICON = { neutral: Info, good: CircleCheck, warning: TriangleAlert, danger: CircleAlert }

export function Notice({ tone, text }: { tone: HomeTone; text: string }) {
  const Icon = NOTICE_ICON[tone]

  return (
    <p className={`home-notice home-notice--${tone}`}>
      <Icon size={15} aria-hidden />
      <span>{text}</span>
    </p>
  )
}

/** Buttons that preview a change, ask something, or open a screen. */
export function Buttons({ items }: { items: HomeButton[] }) {
  const { press, readOnly, asking } = useHomeTools()
  const [busy, setBusy] = useState<number | null>(null)
  // An earlier day can be read, not acted on: only its links still lead somewhere.
  const shown = readOnly ? items.filter((item) => item.kind === 'link') : items

  if (shown.length === 0) return null

  return (
    <div className="home-buttons">
      {shown.map((item, index) =>
        item.kind === 'link' ? (
          <HomeLink key={`${item.label}-${index}`} href={item.href} className="btn btn--sm btn--ghost">
            {item.label}
          </HomeLink>
        ) : (
          <button
            key={`${item.label}-${index}`}
            type="button"
            className="btn btn--sm"
            disabled={busy !== null || (asking && item.kind === 'ask')}
            aria-busy={busy === index}
            onClick={() => {
              setBusy(index)
              void press(item).finally(() => setBusy(null))
            }}
          >
            {item.label}
          </button>
        ),
      )}
    </div>
  )
}

function Figures({ block }: { block: Extract<HomeBlock, { type: 'figures' }> }) {
  return (
    <dl className="home-figures">
      {block.items.map((item) => (
        <div key={item.label} className={`home-figure home-figure--${item.tone}`}>
          <dt>{item.label}</dt>
          <dd>
            {item.href === null ? item.value : <HomeLink href={item.href}>{item.value}</HomeLink>}
            {item.hint !== null && <span className="home-figure__hint">{item.hint}</span>}
          </dd>
        </div>
      ))}
    </dl>
  )
}

type Cell = string | number | HomeMoney | null | undefined

function printCell(value: Cell, type: HomeCellType, timeZone: string): string {
  if (value === null || value === undefined) return '—'
  if (typeof value === 'object') return formatMoney(value)
  if (type === 'date') return formatDay(String(value))
  if (type === 'datetime') return formatMoment(String(value), { timeZone })
  if (typeof value === 'number') return type === 'percent' ? formatPercent(value) : formatNumber(value)

  return value
}

const isFigure = (type: HomeCellType) => type === 'number' || type === 'percent' || type === 'money'

function Table({ block }: { block: Extract<HomeBlock, { type: 'table' }> }) {
  const { timezone } = useHomeTools()
  const [saving, setSaving] = useState<string | null>(null)
  const { columns, rows, totals, title, href, exports } = block

  const save = async (file: { path: string; filename: string }) => {
    setSaving(file.path)
    try {
      await api.download(file.path, file.filename, { accept: 'text/csv' })
    } catch {
      toast('The file could not be downloaded', { tone: 'error', body: 'Try again in a moment.' })
    } finally {
      setSaving(null)
    }
  }

  return (
    <div className="home-table">
      <div className="table-wrap" tabIndex={0} role="region" aria-label={title ?? 'Table'}>
        <table className="data">
          {title !== null && <caption>{title}</caption>}
          <thead>
            <tr>
              {columns.map((column) => (
                <th key={column.key} scope="col" className={isFigure(column.type) ? 'home-num' : undefined}>
                  {column.label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {rows.map((row, index) => (
              <tr key={index}>
                {columns.map((column, at) => {
                  const text = printCell(row[column.key], column.type, timezone)
                  const link = row._href

                  return (
                    <td key={column.key} className={isFigure(column.type) ? 'home-num' : undefined}>
                      {at === 0 && typeof link === 'string' ? <HomeLink href={link}>{text}</HomeLink> : text}
                    </td>
                  )
                })}
              </tr>
            ))}
          </tbody>
          {totals !== null && (
            <tfoot>
              <tr>
                {columns.map((column, at) => (
                  <td key={column.key} className={isFigure(column.type) ? 'home-num' : undefined}>
                    {at === 0 && totals[column.key] === undefined ? 'Total' : printCell(totals[column.key], column.type, timezone)}
                  </td>
                ))}
              </tr>
            </tfoot>
          )}
        </table>
      </div>
      {(href !== null || exports.length > 0) && (
        <div className="home-buttons">
          {href !== null && (
            <HomeLink href={href} className="btn btn--sm btn--ghost">
              Open the full screen
            </HomeLink>
          )}
          {exports.map((file) => (
            <button
              key={file.path}
              type="button"
              className="btn btn--sm btn--ghost"
              disabled={saving !== null}
              aria-busy={saving === file.path}
              onClick={() => void save(file)}
            >
              <Download size={14} aria-hidden /> {file.label}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}

function Records({ block }: { block: Extract<HomeBlock, { type: 'records' }> }) {
  return (
    <section className="home-records" aria-label={block.title ?? undefined}>
      {block.title !== null && <h3>{block.title}</h3>}
      {block.items.length === 0 ? (
        block.empty !== null && <p className="small muted">{block.empty}</p>
      ) : (
        <ul>
          {block.items.map((item, index) => (
            <li key={index} className={`home-record home-record--${item.tone}`}>
              <div className="home-record__text">
                <strong>{item.title}</strong>
                {item.subtitle !== null && <span>{item.subtitle}</span>}
                {item.meta !== null && <span className="small faint">{item.meta}</span>}
              </div>
              <Buttons items={item.buttons} />
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

/** The signed link changes on every answer; the photo behind it does not. */
function asPicture(picture: HomePicture | null) {
  if (picture === null) return null

  return { id: picture.url?.split('?')[0] ?? 'missing', url: picture.url, width: null, height: null }
}

function Photos({ block }: { block: Extract<HomeBlock, { type: 'photos' }> }) {
  const [comparing, setComparing] = useState<number | null>(null)
  const shown = comparing === null ? undefined : block.items[comparing]

  return (
    <div className="home-photos">
      <ul>
        {block.items.map((item, index) => (
          <li key={`${item.title}-${index}`} className="home-photo">
            <div className="home-photo__head">
              <strong>{item.title}</strong>
              <Chip label={item.status_label} colour={TONE_CHIP[item.tone]} />
              {item.submitted !== null && item.reference !== null && (
                <button type="button" className="btn btn--sm btn--ghost" onClick={() => setComparing(index)}>
                  Compare larger
                </button>
              )}
            </div>
            <Pair item={item} />
            {item.note !== null && <p className="small">{item.note}</p>}
          </li>
        ))}
      </ul>
      <HomeLink href={block.href} className="btn btn--sm">
        Open the photo check
      </HomeLink>

      {shown !== undefined && (
        <AgentDialog
          title={shown.title}
          description={shown.note ?? shown.status_label}
          className="home-compare"
          onClose={() => setComparing(null)}
        >
          <Pair item={shown} />
          <div className="row row--end">
            <button type="button" className="btn" data-autofocus onClick={() => setComparing(null)}>
              Close
            </button>
          </div>
        </AgentDialog>
      )}
    </div>
  )
}

function Pair({ item }: { item: Extract<HomeBlock, { type: 'photos' }>['items'][number] }) {
  const { timezone } = useHomeTools()
  const taken = item.submitted?.taken_at ?? null

  return (
    <div className="home-photo__pair">
      <figure>
        <CheckPhoto picture={asPicture(item.submitted)} alt={`${item.title}, sent in`} />
        <figcaption>
          {item.submitted === null ? 'Not sent in yet' : 'Sent in'}
          {taken !== null && ` ${formatCompact(taken, { timeZone: timezone })}`}
          {item.submitted?.taken_by != null && ` by ${item.submitted.taken_by}`}
        </figcaption>
      </figure>
      <figure>
        <CheckPhoto picture={asPicture(item.reference)} alt={`${item.title}, as it should look`} />
        <figcaption>As it should look</figcaption>
      </figure>
    </div>
  )
}

const FROM = { guest: 'Guest', staff: 'Staff', agent: 'Agent', note: 'Internal note' }

function Messages({ block }: { block: Extract<HomeBlock, { type: 'messages' }> }) {
  const { timezone } = useHomeTools()

  return (
    <section className="home-messages" aria-label={`Messages with ${block.guest}`}>
      <h3>{block.guest}</h3>
      <ol>
        {block.items.map((item) => (
          <li key={item.id} className={`home-message home-message--${item.from}`}>
            <span className="home-message__who">
              {item.author} <span className="faint">{FROM[item.from]}</span>
              <time dateTime={item.at}>{formatCompact(item.at, { timeZone: timezone })}</time>
            </span>
            <p>{item.body}</p>
          </li>
        ))}
      </ol>
      <HomeLink href={block.href} className="btn btn--sm btn--ghost">
        Open the conversation
      </HomeLink>
    </section>
  )
}

function Coverage({ block }: { block: Extract<HomeBlock, { type: 'coverage' }> }) {
  const { timezone } = useHomeTools()
  const count = block.checked.length

  return (
    <details className="home-coverage">
      <summary>
        Looked at {count} {count === 1 ? 'property' : 'properties'} at {formatClock(block.as_of, { timeZone: timezone })}
        {block.missing.length > 0 && `. Something is missing for ${block.missing.length}`}
      </summary>
      {count > 0 && <p>{block.checked.map((property) => property.name).join(', ')}</p>}
      {block.missing.length > 0 && (
        <ul>
          {block.missing.map((property) => (
            <li key={`${property.name}-${property.why}`}>
              <strong>{property.name}</strong>: {property.why}
            </li>
          ))}
        </ul>
      )}
    </details>
  )
}
