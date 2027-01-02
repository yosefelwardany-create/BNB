import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { homeAction, homeDay, homeEntry, homeReply, operatorEntry } from '@/test/homeFixtures'
import { openHome } from '@/test/homeServer'

/**
 * Earlier days on Home: each is one conversation, kept as it was. It can be
 * read and what is still open can be brought into today, and nothing else.
 */

const FRIDAY = '2027-01-01'

const friday = homeDay({
  date: FRIDAY,
  is_today: false,
  read_only: true,
  entries: [
    operatorEntry('Put review replies in draft mode', { id: 'f1', date: FRIDAY }),
    homeEntry({ id: 'f2', date: FRIDAY, body: 'Here is the preview.', action: homeAction(), can_carry: true }),
  ],
})

const routes = {
  'GET home/days': { body: { data: [{ date: FRIDAY, messages: 2, decisions: 1 }] } },
  [`GET home/days/${FRIDAY}`]: { body: { data: friday } },
}

afterEach(() => vi.unstubAllGlobals())

async function goToFriday() {
  const user = userEvent.setup()
  await user.click(screen.getByRole('button', { name: 'Earlier days' }))
  const sheet = await screen.findByRole('dialog', { name: 'Earlier days' })
  await user.click(await within(sheet).findByRole('button', { name: /Friday.*2 messages, 1 decision/ }))
  await screen.findByText('Here is the preview.')

  return user
}

describe('earlier days', () => {
  it('opens a day to read, with no box to write in and nothing to confirm', async () => {
    await openHome({ routes })
    await goToFriday()

    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Friday')
    expect(screen.getByText(/is an earlier day\. You can read it, not change it\./)).toHaveTextContent('Friday')
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Change 1 agent' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Cancel' })).not.toBeInTheDocument()
  })

  it('goes back to today, with the draft where it was', async () => {
    await openHome({ routes })
    const typing = userEvent.setup()
    await typing.type(screen.getByRole('textbox', { name: 'Message to Habitat' }), 'Half a thought')
    const user = await goToFriday()

    await user.click(screen.getByRole('button', { name: 'Back to today' }))

    expect(screen.getByRole('textbox', { name: 'Message to Habitat' })).toHaveValue('Half a thought')
  })

  it('brings something still open into today', async () => {
    const carried = homeEntry({ id: 't1', body: 'Still open from Friday.', carried_from: { entry_id: 'f2', date: FRIDAY } })
    const { api } = await openHome({ routes: { ...routes, 'POST home/carry': { body: homeReply([carried]) } } })
    const user = await goToFriday()

    await user.click(screen.getByRole('button', { name: 'Bring into today' }))

    await waitFor(() => expect(api.callsTo('POST', 'home/carry')[0]?.body).toEqual({ entry_id: 'f2' }))
  })

  it('links what was brought in back to the day it came from', async () => {
    const user = userEvent.setup()
    await openHome({
      routes,
      day: homeDay({ entries: [homeEntry({ id: 't1', body: 'Still open.', carried_from: { entry_id: 'f2', date: FRIDAY } })] }),
    })

    await user.click(screen.getByRole('button', { name: '1 Jan 2027' }))

    expect(await screen.findByText('Here is the preview.')).toBeInTheDocument()
  })

  it('says so when a day could not be loaded, or had nothing in it', async () => {
    const user = userEvent.setup()
    const { api } = await openHome({ routes: { ...routes, [`GET home/days/${FRIDAY}`]: { status: 404, body: { message: 'No.' } } } })
    await user.click(screen.getByRole('button', { name: 'Earlier days' }))
    await user.click(await screen.findByRole('button', { name: /Friday/ }))
    expect(await screen.findByText(/Nothing was said on Friday/)).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Back to today' }))
    api.on(`GET home/days/${FRIDAY}`, { status: 500, body: { message: 'No.' } })
    await user.click(screen.getByRole('button', { name: 'Earlier days' }))
    await user.click(await screen.findByRole('button', { name: /Friday/ }))
    expect(await screen.findByText(/That day could not be loaded/)).toBeInTheDocument()
  })

  it('hides what somebody may no longer see, in today as in any day', async () => {
    await openHome({
      day: homeDay({
        entries: [homeEntry({ body: null, hidden: 'This is about a property you can no longer see.' }), homeEntry({ id: 'ent_2', body: 'This one is fine.' })],
      }),
    })

    expect(screen.getByText('This is about a property you can no longer see.')).toBeInTheDocument()
    expect(screen.getByText('This one is fine.')).toBeInTheDocument()
  })
})
