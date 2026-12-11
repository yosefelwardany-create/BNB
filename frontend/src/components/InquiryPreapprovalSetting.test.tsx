import { describe, expect, it } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InquiryPreapprovalSetting } from '@/components/InquiryPreapprovalSetting'
import type { InquiryPreapprovalSetting as Setting } from '@/api/types'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * "Let the agent pre-approve inquiries": off until a person switches it on,
 * saved at once, with who and when; unavailable, and saying why, where the
 * property's inquiries come through Hostex.
 */
const OFF: Setting = { enabled: false, since: null, authorized_by: null, supported: true, unsupported_reason: null }

function renderSetting(setting: Setting = OFF, { maySend = true, agentEnabled = true } = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['properties.update', 'messages.send'] }) },
    'PATCH properties/prp_1/agent/inquiry-preapproval': {
      body: { data: { ...OFF, enabled: true, since: '2030-01-09T10:00:00+00:00', authorized_by: { id: 'usr_1', name: 'Ana Example' } } },
    },
  })
  renderWithProviders(
    <InquiryPreapprovalSetting
      propertyId="prp_1"
      agentName="Alex"
      agentEnabled={agentEnabled}
      setting={setting}
      mayConfigure
      maySend={maySend}
    />,
  )

  return server
}

async function open() {
  await userEvent.setup().click(screen.getByRole('button', { name: /Airbnb inquiries/ }))
}

describe('InquiryPreapprovalSetting', () => {
  it('is off by default and saves the moment it is switched on', async () => {
    const user = userEvent.setup()
    const server = renderSetting()
    await open()

    const toggle = screen.getByRole('switch', { name: 'Let the agent pre-approve inquiries' })
    expect(toggle).not.toBeChecked()

    await user.click(toggle)

    await waitFor(() =>
      expect(server.callsTo('PATCH', 'properties/prp_1/agent/inquiry-preapproval')[0]?.body).toEqual({ enabled: true }),
    )
  })

  it('says who switched it on and when', async () => {
    renderSetting({ ...OFF, enabled: true, since: '2030-01-09T10:00:00+00:00', authorized_by: { id: 'usr_1', name: 'Ana Example' } })
    await open()

    expect(screen.getByRole('switch', { name: 'Let the agent pre-approve inquiries' })).toBeChecked()
    expect(screen.getByText(/Switched on by Ana Example/)).toBeInTheDocument()
  })

  it('cannot be switched on where the channel cannot pre-approve, and says why', async () => {
    const reason = 'This property’s Airbnb inquiries come through Hostex, which cannot pre-approve from Habitat. Answer them on Airbnb.'
    renderSetting({ ...OFF, supported: false, unsupported_reason: reason })
    await open()

    expect(screen.getByRole('switch', { name: 'Let the agent pre-approve inquiries' })).toBeDisabled()
    expect(screen.getByText(reason)).toBeInTheDocument()
  })

  it('needs the agent on, and the right to message guests', async () => {
    renderSetting(OFF, { maySend: false, agentEnabled: false })
    await open()

    expect(screen.getByRole('switch', { name: 'Let the agent pre-approve inquiries' })).toBeDisabled()
    expect(screen.getByText('Turn the agent on first: switched off, it pre-approves nothing.')).toBeInTheDocument()
    expect(screen.getByText('Switching this on needs permission to message guests as well.')).toBeInTheDocument()
  })
})
