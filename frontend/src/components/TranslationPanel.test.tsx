import { describe, expect, it } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { TranslationPanel } from '@/components/TranslationPanel'
import type { TranslationSettings } from '@/api/types'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * Settings > Translation: which language the inbox reads guests in. It starts
 * as the account's own; changing it is an account setting; with no model it
 * says translation is unavailable rather than pretending.
 */
function settings(overrides: Partial<TranslationSettings> = {}): TranslationSettings {
  return {
    translate_into: 'en',
    account_language: 'en',
    account_language_name: 'English',
    target_language: 'en',
    target_language_name: 'English',
    available: true,
    provider: 'Claude',
    reason: null,
    languages: [
      { code: 'en', name: 'English' },
      { code: 'fr', name: 'French' },
      { code: 'pt', name: 'Portuguese' },
    ],
    ...overrides,
  }
}

function renderPanel(permissions: string[], current: TranslationSettings = settings()) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET translation': { body: { data: current } },
  })

  renderWithProviders(<TranslationPanel />)

  return server
}

describe('translation settings', () => {
  it('starts in the account’s language and saves another choice', async () => {
    const user = userEvent.setup()
    const server = renderPanel(['organization.view', 'organization.update'])
    server.on('PATCH translation', {
      body: { data: settings({ translate_into: 'fr', target_language: 'fr', target_language_name: 'French' }), message: 'Guest messages will be translated into French.' },
    })

    const select = await screen.findByRole('combobox', { name: 'Translate guest messages into' })
    expect(select).toHaveValue('en')
    expect(screen.getByRole('option', { name: 'English (the account’s language)' })).toBeInTheDocument()

    await user.selectOptions(select, 'fr')
    await user.click(screen.getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(server.callsTo('PATCH', 'translation')).toHaveLength(1))
    expect(server.callsTo('PATCH', 'translation')[0]?.body).toEqual({ translate_into: 'fr' })
    expect(await screen.findByText('Guest messages will be translated into French.')).toBeInTheDocument()
  })

  it('can be switched off', async () => {
    const user = userEvent.setup()
    const server = renderPanel(['organization.view', 'organization.update'])
    server.on('PATCH translation', { body: { data: settings({ translate_into: 'off', target_language: null }), message: 'Guest messages are shown as written.' } })

    await user.selectOptions(await screen.findByRole('combobox', { name: 'Translate guest messages into' }), 'off')
    await user.click(screen.getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(server.callsTo('PATCH', 'translation')[0]?.body).toEqual({ translate_into: 'off' }))
  })

  it('is read-only for somebody who only reads the inbox', async () => {
    renderPanel(['messages.view'])

    expect(await screen.findByRole('combobox', { name: 'Translate guest messages into' })).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Save' })).toBeNull()
  })

  it('says plainly when no model is there to translate', async () => {
    renderPanel(['organization.view'], settings({ available: false, reason: 'No Anthropic API key is configured.' }))

    expect(await screen.findByText('Translation unavailable.')).toBeInTheDocument()
    expect(screen.getByText(/No Anthropic API key is configured\./)).toBeInTheDocument()
  })
})
