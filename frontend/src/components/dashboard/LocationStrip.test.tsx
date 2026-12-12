import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, screen, within } from '@testing-library/react'
import type { DashboardLocation, DashboardLocations } from '@/api/dashboard'
import { LocationStrip } from '@/components/dashboard/LocationStrip'
import { DEFAULT_DISPLAY, setDisplayPreferences, type DisplayPreferences } from '@/lib/datetime'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedResponse } from '@/test/server'

/**
 * Where the properties are: each place's time now, moving on as the minute
 * turns, and its weather, which never holds the page up and, when it cannot
 * be had, is said to be unavailable rather than left blank.
 */
function place(overrides: Partial<DashboardLocation> = {}): DashboardLocation {
  return {
    key: 'lisbon|Europe/Lisbon',
    city: 'Lisbon',
    named_by: 'city',
    country_code: 'PT',
    timezone: 'Europe/Lisbon',
    properties: 2,
    located_by: 'properties',
    weather: {
      temperature_c: 18.4,
      weather_code: 2,
      is_day: true,
      condition: 'Partly cloudy',
      observed_at: '2030-03-10T09:45Z',
    },
    weather_status: 'ok',
    ...overrides,
  }
}

const PORTO = place({ key: 'porto|Europe/Lisbon', city: 'Porto', properties: 1, weather: null, weather_status: 'unavailable' })
const TOKYO = place({
  key: '|Asia/Tokyo',
  city: 'Tokyo',
  named_by: 'timezone',
  timezone: 'Asia/Tokyo',
  properties: 1,
  located_by: null,
  weather: null,
  weather_status: 'no_location',
})

function answer(data: Partial<DashboardLocations>): StubbedResponse {
  return {
    body: {
      data: { temperature_unit: 'c', temperature_unit_source: 'account', weather_minutes: 20, locations: [], more: 0, ...data },
      meta: { weather_source: { name: 'Open-Meteo', url: 'https://open-meteo.com/' } },
    },
  }
}

function renderStrip(
  locations: StubbedResponse,
  permissions: string[] = ['properties.view'],
  display: DisplayPreferences = DEFAULT_DISPLAY,
) {
  const base = session({ permissions })
  const server = stubApi({
    'GET auth/me': { body: { ...base, user: { ...base.user, display } } },
    'GET dashboard/locations': locations,
  })
  renderWithProviders(<LocationStrip />)

  return server
}

beforeEach(() => {
  vi.useFakeTimers({ shouldAdvanceTime: true })
  vi.setSystemTime(new Date('2030-03-10T09:59:30Z'))
})

afterEach(() => {
  vi.useRealTimers()
  setDisplayPreferences(DEFAULT_DISPLAY)
})

describe('the places strip', () => {
  it('tells each place’s local time and weather', async () => {
    renderStrip(answer({ locations: [place(), PORTO, TOKYO] }))

    const lisbon = (await screen.findByText('Lisbon')).closest('li') as HTMLElement
    expect(within(lisbon).getByLabelText('Local time 09:59, 10 Mar')).toHaveTextContent('09:59')
    expect(within(lisbon).getByText('18°C')).toBeInTheDocument()
    expect(within(lisbon).getByText('Partly cloudy')).toBeInTheDocument()

    // Its own clock, not the reader's: Tokyo is nine hours ahead.
    const tokyo = screen.getByText('Tokyo').closest('li') as HTMLElement
    expect(within(tokyo).getByLabelText('Local time 18:59, 10 Mar')).toBeInTheDocument()

    expect(screen.getByRole('link', { name: 'Open-Meteo' })).toHaveAttribute('href', 'https://open-meteo.com/')
  })

  it('says so when the weather cannot be had, and still tells the time', async () => {
    renderStrip(answer({ locations: [PORTO, TOKYO] }))

    const porto = (await screen.findByText('Porto')).closest('li') as HTMLElement
    expect(within(porto).getByText('Weather unavailable')).toBeInTheDocument()
    expect(within(porto).getByText('09:59')).toBeInTheDocument()

    const tokyo = screen.getByText('Tokyo').closest('li') as HTMLElement
    expect(within(tokyo).getByText('Time only: no location saved')).toBeInTheDocument()
  })

  it('writes temperatures in the unit the server settled on for this person', async () => {
    renderStrip(answer({ temperature_unit: 'f', locations: [place()] }))

    expect(await screen.findByText('65°F')).toBeInTheDocument()
  })

  it('moves the time on as each minute turns', async () => {
    renderStrip(answer({ locations: [place()] }))

    expect(await screen.findByText('09:59')).toBeInTheDocument()

    await act(async () => {
      await vi.advanceTimersByTimeAsync(31_000)
    })

    expect(screen.getByText('10:00')).toBeInTheDocument()
    expect(screen.queryByText('09:59')).not.toBeInTheDocument()
  })

  it('uses the person’s own clock', async () => {
    renderStrip(answer({ locations: [place()] }), ['properties.view'], { date_style: 'medium', clock: '12h' })

    expect((await screen.findByText(/9:59/)).textContent?.replace(/\s/g, ' ')).toBe('9:59 AM')
  })

  it('invites a city when no property has one', async () => {
    renderStrip(answer({ locations: [] }))

    expect(await screen.findByText(/Add a city to a property/)).toBeInTheDocument()
  })

  it('stays quiet about a failure, without holding anything up', async () => {
    renderStrip({ status: 503, body: { message: 'Unavailable' } })

    expect(await screen.findByText('Local times and weather could not be loaded just now.')).toBeInTheDocument()
  })

  it('is not drawn, nor asked for, for somebody who sees no property', async () => {
    const server = renderStrip(answer({ locations: [place()] }), ['messages.view'])

    await act(async () => {
      await vi.advanceTimersByTimeAsync(50)
    })

    expect(screen.queryByText('Lisbon')).not.toBeInTheDocument()
    expect(server.callsTo('GET', 'dashboard/locations')).toHaveLength(0)
  })
})
