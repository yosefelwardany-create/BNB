import { expect, it } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { PropertyKnowledgeBase } from './PropertyKnowledgeBase'
import type { PropertyKnowledgeEntry } from '@/api/types'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { session } from '@/test/fixtures'

const cleaner: PropertyKnowledgeEntry = {
  id: 'kn_1',
  topic: 'Cleaner',
  content: 'Irish, 416 576 4750. Schedule 3 days before cleaning.',
  // Private, like everything written for the team. A guest asking about the
  // boiler must not be given a contractor's mobile number.
  guest_safe: false,
  source: 'agent',
  updated_by: 'Yosef E',
  updated_at: '2026-10-07T10:00:00Z',
}

it('shows what the agent saved, and lets a manager correct, add and delete entries', async () => {
  let entries: PropertyKnowledgeEntry[] = [cleaner]
  const api = stubApi({
    'GET auth/me': { body: session() },
    'GET properties/prp_1/agent/knowledge': () => ({ body: { data: entries } }),
    'PATCH properties/prp_1/agent/knowledge/kn_1': () => {
      entries = [{ ...cleaner, content: 'Maria, 416 000 1111', source: 'manual' }]
      return { body: { data: entries[0] } }
    },
    'POST properties/prp_1/agent/knowledge': () => {
      entries = [...entries, { ...cleaner, id: 'kn_2', topic: 'Spare key', content: 'Concierge' }]
      return { status: 201, body: { data: entries[1] } }
    },
    'DELETE properties/prp_1/agent/knowledge/kn_2': () => {
      entries = entries.filter((entry) => entry.id !== 'kn_2')
      return { body: { data: { deleted: true } } }
    },
  })
  const user = userEvent.setup()

  renderWithProviders(<PropertyKnowledgeBase propertyId="prp_1" mayEdit />)

  expect(await screen.findByText(cleaner.content)).toBeInTheDocument()
  expect(screen.getByText(/Saved by the agent for Yosef E/)).toBeInTheDocument()

  await user.click(screen.getByRole('button', { name: 'Edit Cleaner' }))
  const text = screen.getByLabelText('What to know')
  await user.clear(text)
  await user.type(text, 'Maria, 416 000 1111')
  await user.click(screen.getByRole('button', { name: 'Save' }))
  expect(await screen.findByText('Maria, 416 000 1111')).toBeInTheDocument()
  expect(api.callsTo('PATCH', 'properties/prp_1/agent/knowledge/kn_1')[0]?.body).toEqual({
    topic: 'Cleaner',
    content: 'Maria, 416 000 1111',
    // Sent on every save so an edit to the wording cannot quietly change who
    // may read the fact — and so leaving the tick alone means what it looks
    // like it means.
    guest_safe: false,
  })

  await user.click(screen.getByRole('button', { name: 'Add an entry' }))
  await user.type(screen.getByLabelText('Topic'), 'Spare key')
  await user.type(screen.getByLabelText('What to know'), 'Concierge')
  await user.click(screen.getByRole('button', { name: 'Save' }))
  expect(await screen.findByText('Spare key')).toBeInTheDocument()

  await user.click(screen.getByRole('button', { name: 'Delete Spare key' }))
  await waitFor(() => expect(screen.queryByText('Spare key')).not.toBeInTheDocument())
})

it('is read-only for somebody who may not edit the property', async () => {
  stubApi({
    'GET auth/me': { body: session() },
    'GET properties/prp_1/agent/knowledge': { body: { data: [cleaner] } },
  })

  renderWithProviders(<PropertyKnowledgeBase propertyId="prp_1" mayEdit={false} />)

  expect(await screen.findByText(cleaner.content)).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'Add an entry' })).not.toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'Edit Cleaner' })).not.toBeInTheDocument()
})

it('says where a shared entry came from, and offers each entry to other agents', async () => {
  stubApi({
    'GET auth/me': { body: session({ permissions: ['*'] }) },
    'GET properties/prp_1/agent/knowledge': {
      body: {
        data: [
          {
            ...cleaner,
            id: 'kn_3',
            topic: 'Recycling',
            content: 'Glass goes in the green bin by the door.',
            source: 'manual',
            shared_from: {
              property_id: 'prp_2',
              property_name: 'Baixa Loft',
              by: 'Ana Ferreira',
              at: '2026-12-10T09:00:00Z',
            },
          },
        ],
      },
    },
  })

  renderWithProviders(<PropertyKnowledgeBase propertyId="prp_1" mayEdit />)

  expect(await screen.findByText(/Shared from Baixa Loft by Ana Ferreira/)).toBeInTheDocument()
  expect(await screen.findByRole('button', { name: 'Share Recycling with other agents' })).toBeInTheDocument()
})

it('says while an entry is open, and sends "The agent may tell guests this" as switched', async () => {
  const api = stubApi({
    'GET auth/me': { body: session() },
    'GET properties/prp_1/agent/knowledge': { body: { data: [] } },
    'POST properties/prp_1/agent/knowledge': { status: 201, body: { data: { ...cleaner, id: 'kn_9', topic: 'Pool' } } },
  })
  const user = userEvent.setup()
  const editing: boolean[] = []

  renderWithProviders(
    <PropertyKnowledgeBase propertyId="prp_1" mayEdit onEditingChange={(open) => editing.push(open)} />,
  )

  await user.click(await screen.findByRole('button', { name: 'Add an entry' }))
  // The Agents page docks its floating save bar on this, so the bar is not
  // lying over the switch below and taking its clicks.
  expect(editing.at(-1)).toBe(true)

  await user.type(screen.getByLabelText('Topic'), 'Pool')
  await user.type(screen.getByLabelText('What to know'), 'Open 9 to 7.')
  const safe = screen.getByRole('switch', { name: 'The agent may tell guests this' })
  expect(safe).not.toBeChecked()
  await user.click(safe)
  expect(safe).toBeChecked()
  await user.click(screen.getByRole('button', { name: 'Save' }))

  await waitFor(() => expect(api.callsTo('POST', 'properties/prp_1/agent/knowledge')).toHaveLength(1))
  expect(api.callsTo('POST', 'properties/prp_1/agent/knowledge')[0]?.body).toEqual({
    topic: 'Pool',
    content: 'Open 9 to 7.',
    guest_safe: true,
  })
  await waitFor(() => expect(editing.at(-1)).toBe(false))
})
