import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { CurrenciesResponse } from '@/api/currencies'
import { SettingsPage } from '@/pages/SettingsPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * Settings > Currencies.
 *
 * The account's currencies, where its rates come from, and rates typed by
 * hand. A currency something uses cannot be removed, and the screen shows the
 * server's reason — which names what uses it — rather than a bare failure.
 */
function response(overrides: Partial<CurrenciesResponse['meta']['settings']> = {}): CurrenciesResponse {
  return {
    data: [
      { id: '01jcad0000000000000000000a', code: 'CAD', name: 'Canadian dollar', symbol: 'CA$', is_base: true, listings: 2, properties: 1 },
      { id: '01jusd0000000000000000000a', code: 'USD', name: 'US dollar', symbol: 'US$', is_base: false, listings: 1, properties: 0 },
    ],
    meta: {
      base_currency: 'CAD',
      settings: {
        rate_source: 'bank_of_canada',
        rate_source_label: 'Bank of Canada',
        is_live: true,
        last_attempted_at: '2026-12-08T22:17:04Z',
        last_fetched_at: '2026-12-08T22:17:04Z',
        last_error: null,
        last_error_at: null,
        ...overrides,
      },
      rate_sources: [
        { value: 'bank_of_canada', label: 'Bank of Canada', is_live: true },
        { value: 'ecb', label: 'European Central Bank (via Frankfurter)', is_live: true },
        { value: 'manual', label: 'Manual: rates typed by staff', is_live: false },
      ],
      rates: [
        {
          from: 'CAD',
          to: 'USD',
          known: true,
          rate: '0.7014590348',
          rate_date: '2026-12-08',
          source: 'bank_of_canada',
          source_label: 'Bank of Canada',
          manual: false,
          override_id: null,
        },
        {
          from: 'USD',
          to: 'CAD',
          known: true,
          rate: '1.4256',
          rate_date: '2026-12-08',
          source: 'bank_of_canada',
          source_label: 'Bank of Canada',
          manual: false,
          override_id: null,
        },
      ],
      overrides: [],
      catalogue: [
        { code: 'CAD', name: 'Canadian dollar' },
        { code: 'EUR', name: 'Euro' },
        { code: 'USD', name: 'US dollar' },
      ],
    },
  }
}

function renderCurrencies(permissions: string[] = ['organization.view', 'organization.update'], body = response()) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET auth/mfa': { body: { data: { enabled: false } } },
    'GET currencies': { body },
  })

  renderWithProviders(<SettingsPage initialTab="currencies" />)

  return server
}

describe('Settings > Currencies', () => {
  it('lists the account’s currencies and its rates with their source and date', async () => {
    renderCurrencies()

    const cad = (await screen.findByRole('button', { name: 'Remove CAD' })).closest('tr')!
    expect(cad).toHaveTextContent('Base currency')
    expect(cad).toHaveTextContent('2 listings, 1 property')

    const pair = screen.getByText('USD → CAD').closest('tr')!
    expect(pair).toHaveTextContent('1.4256')
    expect(pair).toHaveTextContent('8 Dec 2026')
    expect(pair).toHaveTextContent('Bank of Canada')

    expect(screen.getByTestId('rates-last-updated')).toHaveTextContent('8 Dec 2026')
  })

  it('refuses to remove a currency in use and shows why', async () => {
    const server = renderCurrencies()
    server.on('DELETE currencies/01jusd0000000000000000000a', {
      status: 409,
      body: { message: 'USD is in use, so it was not removed: 1 listing is priced in it (Harbour Loft).' },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Remove USD' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(
      'USD is in use, so it was not removed: 1 listing is priced in it (Harbour Loft).',
    )
    // Still listed.
    expect(screen.getByRole('button', { name: 'Remove USD' })).toBeInTheDocument()
  })

  it('adds a currency, suggesting its name and symbol', async () => {
    const server = renderCurrencies()
    const added = response()
    server.on('POST currencies', {
      status: 201,
      body: {
        message: 'EUR has been added.',
        data: [...added.data, { id: '01jeur0000000000000000000a', code: 'EUR', name: 'Euro', symbol: '€', is_base: false, listings: 0, properties: 0 }],
        meta: added.meta,
      },
    })

    await userEvent.type(await screen.findByLabelText('ISO code'), 'eur')
    expect(screen.getByLabelText('Name')).toHaveValue('Euro')
    expect(screen.getByLabelText('Symbol')).toHaveValue('€')

    await userEvent.click(screen.getByRole('button', { name: 'Add currency' }))

    expect(server.callsTo('POST', 'currencies')[0]?.body).toEqual({ code: 'EUR', name: 'Euro', symbol: '€' })
    expect(await screen.findByText('EUR has been added.')).toBeInTheDocument()
  })

  it('shows the last error and keeps showing the last good update', async () => {
    renderCurrencies(undefined, response({ last_error: 'The Bank of Canada answered 503 for USD.', last_error_at: '2026-12-09T10:17:02Z' }))

    expect(await screen.findByTestId('rates-last-error')).toHaveTextContent('The Bank of Canada answered 503 for USD.')
    expect(screen.getByTestId('rates-last-error')).toHaveTextContent('The rates already stored were kept.')
    expect(screen.getByTestId('rates-last-updated')).toHaveTextContent('8 Dec 2026')
  })

  it('fetches now, and sets and labels a manual rate', async () => {
    const server = renderCurrencies()
    server.on('POST currencies/fetch', { body: { message: '1 rate(s) recorded.', ...response() } })

    await userEvent.click(await screen.findByRole('button', { name: /Fetch now/ }))
    expect(server.callsTo('POST', 'currencies/fetch')).toHaveLength(1)
    expect(await screen.findByText('1 rate(s) recorded.')).toBeInTheDocument()

    const manual = response()
    manual.meta.rates[1] = { ...manual.meta.rates[1]!, rate: '1.3', rate_date: '2026-12-09', source: 'manual', source_label: 'Manual', manual: true, override_id: '01jovr0000000000000000000a' }
    manual.meta.overrides = [{ id: '01jovr0000000000000000000a', base_currency: 'USD', quote_currency: 'CAD', rate: '1.3', set_at: '2026-12-09T14:00:00Z', set_by: 'Ana Ferreira' }]
    server.on('PUT currencies/overrides', { body: { message: 'USD→CAD is now 1.3, set by hand, until you clear it.', ...manual } })

    await userEvent.selectOptions(screen.getByLabelText('From'), 'USD')
    await userEvent.selectOptions(screen.getByLabelText('To'), 'CAD')
    await userEvent.type(screen.getByLabelText('Rate'), '1.3')
    await userEvent.click(screen.getByRole('button', { name: 'Set manual rate' }))

    expect(server.callsTo('PUT', 'currencies/overrides')[0]?.body).toEqual({ base_currency: 'USD', quote_currency: 'CAD', rate: '1.3' })
    const pair = (await screen.findByRole('button', { name: 'Clear manual rate' })).closest('tr')!
    expect(within(pair).getByText('Manual')).toBeInTheDocument()
    expect(pair).toHaveTextContent('1.3000')
  })

  it('lets somebody who may only look see it without changing it', async () => {
    renderCurrencies(['organization.view'])

    expect(await screen.findByRole('cell', { name: 'Canadian dollar' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Remove USD' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Fetch now/ })).not.toBeInTheDocument()
    expect(screen.queryByLabelText('ISO code')).not.toBeInTheDocument()
  })

  it('is not offered without the account settings permission', async () => {
    renderCurrencies([])

    expect(await screen.findByRole('heading', { name: 'Settings' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Currencies' })).not.toBeInTheDocument()
  })
})
