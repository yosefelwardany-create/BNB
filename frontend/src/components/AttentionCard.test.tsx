import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import { AttentionCard } from '@/components/AttentionCard'
import { formatWaiting } from '@/lib/datetime'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import type { AttentionItem } from '@/api/types'

/**
 * Stopped by bots: the dashboard's list of what needs a person now. The bot
 * handed it over, held its reply, could not send it, could not tell the room,
 * or a guest asked for money or complained and nobody has answered.
 */
function item(overrides: Partial<AttentionItem> = {}): AttentionItem {
  return {
    id: 'con_1',
    kind: 'held',
    label: 'Bot held its reply',
    reason: 'The guest asked about a refund.',
    guest: 'Rowan',
    property: 'Grey House',
    waiting_since: '2030-01-09T10:00:00+00:00',
    minutes_waiting: 190,
    ...overrides,
  }
}

function renderCard(items: AttentionItem[], attention = items.length) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view'] }) },
    'GET conversations/summary': { body: { data: { attention, longest_wait_minutes: null } } },
    'GET conversations/attention': { body: { data: items } },
  })
  renderWithProviders(<AttentionCard />)

  return server
}

describe('AttentionCard', () => {
  it('lists what waits on staff, longest first, each linking to its thread', async () => {
    renderCard([
      item(),
      item({ id: 'con_2', kind: 'money_claim', label: 'Money claim, unanswered', guest: 'Sam', reason: 'Mentions refund', minutes_waiting: 45 }),
    ])

    const list = await screen.findByRole('list')
    const rows = within(list).getAllByRole('listitem')
    expect(rows).toHaveLength(2)
    const [first, second] = rows as [HTMLElement, HTMLElement]
    expect(within(first).getByText('Rowan')).toBeInTheDocument()
    expect(within(first).getByText('Bot held its reply')).toBeInTheDocument()
    expect(within(first).getByText('Waiting 3h')).toBeInTheDocument()
    expect(within(first).getByRole('link')).toHaveAttribute('href', '/inbox?conversation=con_1')
    expect(within(second).getByText('Mentions refund')).toBeInTheDocument()
    expect(within(second).getByRole('link')).toHaveAttribute('href', '/inbox?conversation=con_2')

    expect(screen.getByLabelText('2 waiting')).toHaveTextContent('2')
    expect(screen.getByRole('link', { name: 'Needs help in the inbox' })).toHaveAttribute('href', '/inbox?filter=needs_help')
  })

  it('takes the count from the inbox summary, which is not capped at the rows shown', async () => {
    renderCard([item()], 31)

    expect(await screen.findByLabelText('31 waiting')).toBeInTheDocument()
  })

  it('says plainly when nothing is waiting', async () => {
    renderCard([])

    expect(await screen.findByText('Nothing is waiting on staff')).toBeInTheDocument()
    expect(screen.queryByRole('list')).not.toBeInTheDocument()
  })
})

describe('formatWaiting', () => {
  it('reads as minutes, hours or days', () => {
    expect(formatWaiting(12)).toBe('12m')
    expect(formatWaiting(150)).toBe('3h')
    expect(formatWaiting(60 * 24 * 4)).toBe('4d')
    expect(formatWaiting(null)).toBe('')
  })
})
