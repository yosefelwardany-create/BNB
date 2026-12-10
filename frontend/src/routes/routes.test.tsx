import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { App } from '@/App'
import { lazyPage } from '@/routes/lazyPage'
import { RouteBoundary } from '@/routes/RouteBoundary'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * Screens downloaded per route.
 *
 * What matters is that splitting the bundle changed nothing a person can see
 * except speed: a screen still arrives at its address, the shell stays up
 * while it downloads, and a download that fails says so and can be retried
 * instead of leaving a blank page.
 */
describe('screens loaded per route', () => {
  it('draws a screen at its address once its code arrives, inside the shell', async () => {
    stubApi({
      'GET auth/me': { body: session({ permissions: ['guests.view'] }) },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
      'GET guests': { body: page([]) },
    })

    renderWithProviders(<App />, { route: '/guests' })

    // The shell is up first, whatever the screen is doing.
    expect(await screen.findByRole('link', { name: 'Guests' })).toBeInTheDocument()
    expect(await screen.findByRole('heading', { name: 'Guests' })).toBeInTheDocument()
  })

  it('shows the skeleton, not a blank page, while a screen downloads', async () => {
    let release: () => void = () => undefined
    const arrived = new Promise<void>((resolve) => {
      release = resolve
    })
    const Slow = lazyPage(async () => {
      await arrived
      return function SlowScreen() {
        return <h1>Arrived</h1>
      }
    })

    render(
      <MemoryRouter>
        <RouteBoundary>
          <Slow />
        </RouteBoundary>
      </MemoryRouter>,
    )

    expect(screen.getByText('Loading…')).toBeInTheDocument()

    release()

    expect(await screen.findByRole('heading', { name: 'Arrived' })).toBeInTheDocument()
    expect(screen.queryByText('Loading…')).not.toBeInTheDocument()
  })

  it('draws an already downloaded screen straight away, without the skeleton', async () => {
    const Ready = lazyPage(() =>
      Promise.resolve(function ReadyScreen() {
        return <h1>Ready</h1>
      }),
    )

    await Ready.preload()

    render(
      <MemoryRouter>
        <RouteBoundary>
          <Ready />
        </RouteBoundary>
      </MemoryRouter>,
    )

    // Synchronously: no fallback frame at all.
    expect(screen.getByRole('heading', { name: 'Ready' })).toBeInTheDocument()
    expect(screen.queryByText('Loading…')).not.toBeInTheDocument()
  })

  it('downloads a screen once however often it is preloaded', async () => {
    const load = vi.fn(() =>
      Promise.resolve(function Once() {
        return null
      }),
    )
    const Page = lazyPage(load)

    await Promise.all([Page.preload(), Page.preload(), Page.preload()])

    expect(load).toHaveBeenCalledTimes(1)
  })

  it('says a failed download plainly and asks again on "Try again"', async () => {
    // React reports the caught error to the console; that is expected here.
    vi.spyOn(console, 'error').mockImplementation(() => undefined)

    // Down until the person retries. React itself retries a failed render
    // once, so "the first attempt fails" would not be enough to see the error.
    let down = true
    let attempts = 0
    const Flaky = lazyPage(() => {
      attempts += 1

      return down
        ? Promise.reject(new TypeError('Failed to fetch dynamically imported module: /app/assets/Flaky.js'))
        : Promise.resolve(function FlakyScreen() {
            return <h1>Back again</h1>
          })
    })

    render(
      <MemoryRouter>
        <RouteBoundary>
          <Flaky />
        </RouteBoundary>
      </MemoryRouter>,
    )

    expect(await screen.findByText('This screen could not be downloaded')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Reload' })).toBeInTheDocument()
    const failures = attempts

    down = false
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByRole('heading', { name: 'Back again' })).toBeInTheDocument()
    // The failure was not remembered: the retry went back to the network.
    await waitFor(() => expect(attempts).toBe(failures + 1))
  })
})
