import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { HomeAction, HomeBlock } from '@/api/home'
import { homeAction, homeDay, homeEntry, homeReply, homeTarget } from '@/test/homeFixtures'
import { openHome } from '@/test/homeServer'

/**
 * Changing something from Home.
 *
 * A card shows what would change for each agent, and afterwards what did.
 * Nothing on it may ever look done before the server says it is.
 */

const BEA = homeTarget({ id: 'tgt_2', property_id: 'prp_2', property_name: 'Baixa Loft', agent_name: 'Bea', before: 'Automatic' })

const withAction = (action: HomeAction) => homeEntry({ id: 'ent_act', body: null, action })
const openWith = (action: HomeAction, routes: NonNullable<Parameters<typeof openHome>[0]>['routes'] = {}) =>
  openHome({ day: homeDay({ entries: [withAction(action)] }), routes })
const card = (title = 'Review replies: draft for approval') => screen.getByRole('region', { name: title })
const line = (place: string) => {
  const found = within(card()).getAllByRole('listitem').find((item) => item.textContent?.includes(place))
  if (found === undefined) throw new Error(`No line for ${place}`)
  return found
}

afterEach(() => vi.unstubAllGlobals())

describe('the change card', () => {
  it('shows each agent before and after, and changes nothing until it is confirmed', async () => {
    const user = userEvent.setup()
    const action = homeAction({ confirm_label: 'Change 2 agents', targets: [homeTarget(), BEA] })
    const { api } = await openWith(action, {
      'POST home/actions/act_1/confirm': {
        body: {
          data: withAction(
            homeAction({ status: 'succeeded', can_confirm: false, can_cancel: false, targets: [homeTarget({ status: 'succeeded' }), { ...BEA, status: 'succeeded' }] }),
          ),
        },
      },
    })

    expect(line('Alfama Terrace')).toHaveTextContent(/Off.*Draft for approval.*Will change/)
    expect(line('Baixa Loft')).toHaveTextContent(/Automatic.*Draft for approval.*Will change/)
    expect(within(card()).queryByText('Done')).not.toBeInTheDocument()

    await user.click(within(card()).getByRole('button', { name: 'Change 2 agents' }))

    await waitFor(() => expect(line('Alfama Terrace')).toHaveTextContent('Done'))
    expect(line('Baixa Loft')).toHaveTextContent('Done')
    expect(api.callsTo('POST', 'home/actions/act_1/confirm')).toHaveLength(1)
    expect(within(card()).queryByRole('button', { name: /Change/ })).not.toBeInTheDocument()
  })

  it('still shows a preview while the answer is on its way, and cannot be pressed twice', async () => {
    const user = userEvent.setup()
    const { api } = await openWith(homeAction(), { 'POST home/actions/act_1/confirm': () => new Promise(() => {}) })
    const confirm = within(card()).getByRole('button', { name: 'Change 1 agent' })

    await user.click(confirm)
    await user.click(confirm)

    expect(confirm).toBeDisabled()
    expect(line('Alfama Terrace')).toHaveTextContent('Will change')
    expect(api.callsTo('POST', 'home/actions/act_1/confirm')).toHaveLength(1)
  })

  it('does not claim anything when no answer comes back', async () => {
    const user = userEvent.setup()
    await openWith(homeAction(), { 'POST home/actions/act_1/confirm': () => Promise.reject(new TypeError('Failed to fetch')) })

    await user.click(within(card()).getByRole('button', { name: 'Change 1 agent' }))

    expect(await within(card()).findByRole('alert')).toHaveTextContent('No answer came back')
    expect(within(card()).queryByText('Done')).not.toBeInTheDocument()
  })

  it('shows a message to a guest word for word, and waits for the tick', async () => {
    const user = userEvent.setup()
    const message = homeAction({
      title: 'Message to Tom H.',
      tool: 'guest_message',
      consequence: 'guest_message',
      confirm_label: 'Send to guest',
      message_preview: { to: 'Tom H.', via: 'Airbnb', body: 'Hi Tom, yes: space 14 is yours.' },
      acknowledge: 'I have read this message and want it sent.',
      targets: [homeTarget({ record_label: 'Tom H.', before: null, after: null })],
    })
    const { api } = await openWith(message, { 'POST home/actions/act_1/confirm': { body: { data: withAction({ ...message, status: 'succeeded' }) } } })

    expect(within(card('Message to Tom H.')).getByText('Hi Tom, yes: space 14 is yours.')).toBeInTheDocument()
    expect(screen.getByText('Confirming sends this to the guest.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Send to guest' })).toBeDisabled()

    await user.click(screen.getByRole('checkbox', { name: 'I have read this message and want it sent.' }))
    await user.click(screen.getByRole('button', { name: 'Send to guest' }))

    await waitFor(() => expect(api.callsTo('POST', 'home/actions/act_1/confirm')[0]?.body).toEqual({ acknowledged: true }))
  })

  it('asks for the reason before it can be confirmed', async () => {
    const user = userEvent.setup()
    const { api } = await openWith(homeAction({ reason_prompt: 'Why is this refused?', confirm_label: 'Refuse' }), {
      'POST home/actions/act_1/confirm': { body: { data: withAction(homeAction({ status: 'succeeded' })) } },
    })

    expect(screen.getByRole('button', { name: 'Refuse' })).toBeDisabled()
    await user.type(screen.getByRole('textbox', { name: 'Why is this refused?' }), 'The dates are taken')
    await user.click(screen.getByRole('button', { name: 'Refuse' }))

    await waitFor(() => expect(api.callsTo('POST', 'home/actions/act_1/confirm')[0]?.body).toEqual({ reason: 'The dates are taken' }))
  })

  it('tells each agent’s result apart, and retries only what failed', async () => {
    const user = userEvent.setup()
    const partial = homeAction({
      status: 'partial',
      can_confirm: false,
      can_cancel: false,
      can_retry: true,
      targets: [homeTarget({ status: 'succeeded' }), { ...BEA, status: 'failed', reason: 'Airbnb did not answer.' }],
    })
    const { api } = await openWith(partial, {
      'POST home/actions/act_1/retry': {
        body: { data: withAction({ ...partial, status: 'succeeded', can_retry: false, targets: [partial.targets[0]!, { ...BEA, status: 'succeeded' }] }) },
      },
    })

    expect(within(card()).getByText('Partly done')).toBeInTheDocument()
    expect(line('Alfama Terrace')).toHaveTextContent('Done')
    expect(line('Baixa Loft')).toHaveTextContent(/Failed.*Airbnb did not answer\./)

    await user.click(within(card()).getByRole('button', { name: 'Retry the 1 that failed' }))
    await waitFor(() => expect(line('Baixa Loft')).toHaveTextContent('Done'))
    expect(api.callsTo('POST', 'home/actions/act_1/retry')).toHaveLength(1)
  })

  it('undoes through a preview of its own', async () => {
    const user = userEvent.setup()
    const undo = homeEntry({ id: 'ent_undo', body: null, action: homeAction({ id: 'act_2', title: 'Put review replies back', targets: [homeTarget({ before: 'Draft for approval', after: 'Off' })] }) })
    await openWith(homeAction({ status: 'succeeded', can_confirm: false, can_cancel: false, can_undo: true, targets: [homeTarget({ status: 'succeeded' })] }), {
      'POST home/actions/act_1/undo': { body: homeReply([undo]) },
    })

    await user.click(within(card()).getByRole('button', { name: 'Undo' }))

    expect(await screen.findByRole('region', { name: 'Put review replies back' })).toHaveTextContent('Will change')
    expect(line('Alfama Terrace')).toHaveTextContent('Done')
  })

  it('applies a decision elsewhere only after choosing where and seeing a preview', async () => {
    const user = userEvent.setup()
    const next = homeEntry({ id: 'ent_next', body: null, action: homeAction({ id: 'act_2', title: 'The same for 2 agents', targets: [BEA] }) })
    const { api } = await openWith(homeAction({ status: 'succeeded', can_confirm: false, can_cancel: false, can_apply_elsewhere: true, targets: [homeTarget({ status: 'succeeded' })] }), {
      'POST home/actions/act_1/elsewhere': { body: homeReply([next]) },
    })

    await user.click(within(card()).getByRole('button', { name: /Apply this decision elsewhere/ }))
    const sheet = await screen.findByRole('dialog', { name: 'Apply this decision elsewhere' })
    // Where it has already been applied is not offered.
    expect(within(sheet).queryByRole('button', { name: /^Alex/ })).not.toBeInTheDocument()
    await user.click(within(sheet).getByRole('button', { name: /^Bea, Baixa Loft/ }))
    await user.click(within(sheet).getByRole('button', { name: /^Cy, Graça Studio/ }))
    await user.click(within(sheet).getByRole('button', { name: 'Preview for 2 agents' }))

    expect(await screen.findByRole('region', { name: 'The same for 2 agents' })).toHaveTextContent('Will change')
    expect(api.callsTo('POST', 'home/actions/act_1/elsewhere')[0]?.body).toEqual({ property_ids: ['prp_2', 'prp_3'] })
  })

  it('offers nothing to press once a preview is too old', async () => {
    await openWith(homeAction({ status: 'expired', can_confirm: false, can_cancel: false }))

    expect(within(card()).getByText(/too old to confirm/)).toBeInTheDocument()
    expect(within(card()).queryByRole('button')).not.toBeInTheDocument()
  })
})

describe('a setting in the conversation', () => {
  const setting = (overrides: Partial<Extract<HomeBlock, { type: 'setting' }>> = {}): HomeBlock => ({
    type: 'setting',
    property_id: 'prp_1',
    property_name: 'Alfama Terrace',
    setting: 'automatic_guest_replies',
    label: 'Automatic replies',
    controls: 'Whether Alex answers guests without waiting for somebody.',
    value: true,
    value_label: 'On',
    options: [
      { value: true, label: 'On' },
      { value: false, label: 'Off' },
    ],
    editable: true,
    why_not: null,
    caveat: null,
    ...overrides,
  })
  const withSetting = (block: HomeBlock) => homeDay({ entries: [homeEntry({ id: 'ent_set', blocks: [block] })] })

  it('asks for a preview when switched, and moves only when the server says it has', async () => {
    const user = userEvent.setup()
    const { api, serve } = await openHome({
      day: withSetting(setting()),
      routes: { 'POST home/actions': { body: homeReply([withAction(homeAction({ title: 'Automatic replies: off' }))]) } },
    })
    const control = () => screen.getByRole('switch', { name: 'Automatic replies' })

    await user.click(control())

    expect(await screen.findByText('A preview is ready below. Nothing changes until you confirm it.')).toBeInTheDocument()
    expect(control()).toBeChecked()
    expect(api.callsTo('POST', 'home/actions')[0]?.body).toMatchObject({
      tool: 'agent_setting',
      arguments: { setting: 'automatic_guest_replies', value: false },
      property_ids: ['prp_1'],
    })

    await serve({ day: withSetting(setting({ value: false, value_label: 'Off' })) })
    await waitFor(() => expect(control()).not.toBeChecked())
    expect(screen.queryByText(/A preview is ready below/)).not.toBeInTheDocument()
  })

  it('stays where it is when the change is refused, and says why', async () => {
    const user = userEvent.setup()
    await openHome({
      day: withSetting(setting()),
      routes: { 'POST home/actions': { status: 403, body: { message: 'You may not change this.' } } },
    })

    await user.click(screen.getByRole('switch', { name: 'Automatic replies' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('You may not change this.')
    expect(screen.getByRole('switch', { name: 'Automatic replies' })).toBeChecked()
  })

  it('says when something else overrules it', async () => {
    await openHome({ day: withSetting(setting({ caveat: 'It is on, but this chat is paused until 18:00.' })) })

    expect(screen.getByText('It is on, but this chat is paused until 18:00.')).toBeInTheDocument()
  })
})
