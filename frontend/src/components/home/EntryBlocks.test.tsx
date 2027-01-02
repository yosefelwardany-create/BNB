import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { HomeBlock } from '@/api/home'
import { agentEntry, homeDay, homeEntry, ROOM_AGENTS } from '@/test/homeFixtures'
import { openHome } from '@/test/homeServer'

/** Evidence in the conversation: what the records say, and the way to them. */

const openWith = (...blocks: HomeBlock[]) => openHome({ day: homeDay({ entries: [homeEntry({ blocks })] }) })

afterEach(() => vi.unstubAllGlobals())

describe('evidence in an answer', () => {
  it('prints figures and tables in the reader’s own way, with the record behind each row', async () => {
    await openWith(
      { type: 'figures', items: [{ label: 'Ready', value: '11 of 12', hint: 'one before check-in', tone: 'good', href: '/turnovers' }] },
      {
        type: 'table',
        title: 'Revenue',
        columns: [
          { key: 'p', label: 'Property', type: 'text' },
          { key: 'o', label: 'Occupancy', type: 'percent' },
          { key: 'r', label: 'Revenue', type: 'money' },
        ],
        rows: [
          { p: 'Alfama Terrace', o: 82.5, r: { amount: 412300, currency: 'EUR', formatted: '4123.00' }, _href: '/reports' },
          { p: 'Baixa Loft', o: null, r: { amount: 372200, currency: 'EUR', formatted: '3722.00' } },
        ],
        totals: { r: { amount: 784500, currency: 'EUR', formatted: '7845.00' } },
        href: '/reports',
        exports: [],
      },
    )

    expect(screen.getByRole('link', { name: '11 of 12' })).toHaveAttribute('href', '/turnovers')
    const table = screen.getByRole('table', { name: 'Revenue' })
    expect(within(table).getByRole('link', { name: 'Alfama Terrace' })).toHaveAttribute('href', '/reports')
    expect(within(table).getByRole('row', { name: /Alfama Terrace/ })).toHaveTextContent('€4,123.00')
    expect(within(table).getByRole('row', { name: /^Total/ })).toHaveTextContent('€7,845.00')
  })

  it('draws a comparison and always has the numbers to read', async () => {
    const user = userEvent.setup()
    await openWith({
      type: 'chart',
      title: 'Occupancy by property',
      unit: 'percent',
      currency: null,
      series: ['December', 'November'],
      points: [
        { label: 'Alfama Terrace', values: [82, 74] },
        { label: 'Baixa Loft', values: [null, 71] },
      ],
    })

    await user.click(screen.getByText('Show the numbers'))
    const row = screen.getByRole('row', { name: /Baixa Loft/ })
    // Nothing known is not nought.
    expect(row).toHaveTextContent('No figure')
    expect(row).toHaveTextContent('71%')
  })

  it('says what was looked at and what is missing', async () => {
    await openWith({
      type: 'coverage',
      checked: [
        { id: 'prp_1', name: 'Alfama Terrace' },
        { id: 'prp_2', name: 'Baixa Loft' },
      ],
      missing: [{ name: 'Graça Studio', why: 'its calendar has not been read since yesterday' }],
      as_of: '2027-01-02T10:00:00+00:00',
    })

    expect(screen.getByText(/^Looked at 2 properties at 10:00/)).toHaveTextContent('Something is missing for 1')
    expect(screen.getByText(/its calendar has not been read since yesterday/)).toBeInTheDocument()
  })

  it('asks a follow-up from a button to the agent the button names, leaving the draft alone', async () => {
    const user = userEvent.setup()
    const record = { type: 'photo_check' as const, id: 'chk_1', label: 'Kitchen photo' }
    const { api } = await openWith({
      type: 'choices',
      prompt: 'Which one?',
      options: [{ kind: 'ask', label: 'The kitchen at Baixa Loft', message: 'The kitchen at Baixa Loft', mode: 'agent', property_ids: ['prp_2'], record }],
    })
    await user.type(screen.getByRole('textbox', { name: 'Message to Habitat' }), 'Something else')

    await user.click(screen.getByRole('button', { name: 'The kitchen at Baixa Loft' }))

    await waitFor(() =>
      expect(api.callsTo('POST', 'home/messages')[0]?.body).toMatchObject({
        body: 'The kitchen at Baixa Loft',
        mode: 'agent',
        property_ids: ['prp_2'],
        record,
      }),
    )
  })

  it('puts the photo sent in beside how it should look', async () => {
    const user = userEvent.setup()
    await openWith({
      type: 'photos',
      photo_check_id: 'chk_1',
      href: '/turnovers/photo-checks',
      items: [
        {
          title: 'Kitchen',
          status: 'review',
          status_label: 'Needs review',
          tone: 'warning',
          note: 'The counter is not clear.',
          submitted: { url: 'https://files.test/in.jpg', taken_at: '2027-01-02T11:20:00+00:00', taken_by: 'Rita' },
          reference: { url: 'https://files.test/ref.jpg', taken_at: null, taken_by: null },
        },
      ],
    })

    expect(screen.getByText('Needs review')).toBeInTheDocument()
    expect(screen.getByText(/^Sent in .*by Rita/)).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Compare larger' }))
    expect(within(await screen.findByRole('dialog', { name: 'Kitchen' })).getByText('As it should look')).toBeInTheDocument()
  })

  it('marks an answer no live model wrote, and one that is still being written', async () => {
    const [alex, bea] = ROOM_AGENTS
    await openHome({
      day: homeDay({
        entries: [
          agentEntry(alex!, 'Everything is ready.', { simulated: 'No live model is connected.' }),
          agentEntry(bea!, '', { body: null, status: 'pending' }),
        ],
      }),
    })

    const answers = screen.getAllByRole('article')
    expect(answers[0]).toHaveTextContent('Simulated: No live model is connected.')
    expect(answers[1]).toHaveAccessibleName(/^Bea at Baixa Loft/)
    expect(answers[1]!.querySelector('.home-entry__pending')).not.toBeNull()
  })
})
