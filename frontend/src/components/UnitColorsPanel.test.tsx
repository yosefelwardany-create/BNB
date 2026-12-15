import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { UnitColorsPanel } from '@/components/UnitColorsPanel'
import { UnitColorDot } from '@/components/UnitColorDot'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * Colours for properties and rooms: picked once, shown wherever the room is.
 */

const page = <T,>(data: T[]) => ({ data, meta: { total: data.length, current_page: 1, last_page: 1, per_page: 100 } })

function stub(colors = { properties: {}, listings: {} }) {
  return stubApi({
    'GET auth/me': { body: session({ permissions: ['properties.view', 'properties.update'] }) },
    'GET unit-colors': { body: { data: colors } },
    'PUT unit-colors': (call) => ({
      body: {
        data: {
          properties: { ...colors.properties, ...(call.body as { properties?: object }).properties },
          listings: { ...colors.listings, ...(call.body as { listings?: object }).listings },
        },
      },
    }),
    'GET properties': { body: page([{ id: 'p1', name: 'Casa Verde' }]) },
    'GET listings': {
      body: page([
        { id: 'l1', property_id: 'p1', name: 'Grey room' },
        { id: 'l2', property_id: 'p1', name: 'Green room' },
      ]),
    },
  })
}

describe('UnitColorsPanel', () => {
  it('saves a room colour the moment it is picked', async () => {
    const server = stub()
    renderWithProviders(
      <>
        <UnitColorsPanel canEdit onClose={() => {}} />
        <UnitColorDot propertyId="p1" listingId="l2" />
      </>,
    )

    const group = await screen.findByRole('group', { name: 'Colour for Green room' })
    await userEvent.click(within(group).getByRole('button', { name: 'Dark green' }))

    await waitFor(() => expect(server.callsTo('PUT', 'unit-colors')).toHaveLength(1))
    expect(server.callsTo('PUT', 'unit-colors')[0]?.body).toEqual({ listings: { l2: '#14532d' } })
    // The room's dot, elsewhere on the screen, shows it at once.
    expect(await screen.findByRole('img', { name: 'Dark green colour' })).toBeInTheDocument()
    expect(within(group).getByRole('button', { name: 'Dark green' })).toHaveAttribute('aria-pressed', 'true')
  })

  it('a room without a colour shows its property colour', async () => {
    stub({ properties: { p1: '#6b7280' }, listings: {} })
    renderWithProviders(<UnitColorDot propertyId="p1" listingId="l1" />)

    expect(await screen.findByRole('img', { name: 'Grey colour' })).toBeInTheDocument()
  })

  it('shows nothing for a room and property without colours', async () => {
    const server = stub()
    const { container } = renderWithProviders(<UnitColorDot propertyId="p1" listingId="l1" />)

    await waitFor(() => expect(server.callsTo('GET', 'unit-colors')).toHaveLength(1))
    expect(container.querySelector('.unit-color-dot')).toBeNull()
  })

  it('a colour can be cleared', async () => {
    const server = stub({ properties: {}, listings: { l1: '#6b7280' } })
    renderWithProviders(<UnitColorsPanel canEdit onClose={() => {}} />)

    const group = await screen.findByRole('group', { name: 'Colour for Grey room' })
    await userEvent.click(await within(group).findByRole('button', { name: 'Clear' }))

    await waitFor(() => expect(server.callsTo('PUT', 'unit-colors')[0]?.body).toEqual({ listings: { l1: null } }))
  })

  it('Escape closes it', async () => {
    stub()
    let closed = false
    renderWithProviders(<UnitColorsPanel canEdit onClose={() => (closed = true)} />)

    await screen.findByRole('dialog', { name: /room colours/i })
    await userEvent.keyboard('{Escape}')
    expect(closed).toBe(true)
  })
})
