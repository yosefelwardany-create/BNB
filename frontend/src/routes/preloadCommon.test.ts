import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api, storeAuth } from '@/api/client'
import { preloadCommonRoutes } from '@/routes/pages'

/**
 * The screens people open most are downloaded in the background, so the first
 * click on each does not wait. On a slow connection that download competes
 * with the data the person is waiting for, so it waits for the opening
 * screen's requests to be answered first.
 */
describe('downloading the common screens in the background', () => {
  let answer: ((response: Response) => void) | undefined

  beforeEach(() => {
    vi.useFakeTimers()
    storeAuth({ token: 'token', organizationId: 'org-1' })
    answer = undefined
    vi.stubGlobal(
      'fetch',
      vi.fn(
        () =>
          new Promise<Response>((resolve) => {
            answer = resolve
          }),
      ),
    )
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  it('waits until the opening screen has its data', async () => {
    const load = vi.fn()
    const reservations = api.get('reservations')

    preloadCommonRoutes(load)
    await vi.advanceTimersByTimeAsync(5000)
    expect(load).not.toHaveBeenCalled()

    answer?.(new Response(JSON.stringify({ data: [] }), { status: 200 }))
    await reservations
    await vi.advanceTimersByTimeAsync(1000)

    expect(load.mock.calls.map(([path]) => path as string)).toEqual(['/inbox', '/calendar', '/reservations', '/'])
  })

  it('does not wait for ever on a page that never goes quiet', async () => {
    const load = vi.fn()
    void api.get('conversations').catch(() => undefined)

    preloadCommonRoutes(load)
    await vi.advanceTimersByTimeAsync(16000)

    expect(load).toHaveBeenCalledTimes(4)
  })

  it('downloads each screen once, however the waits end', async () => {
    const load = vi.fn()
    const thread = api.get('conversations/1')

    preloadCommonRoutes(load)
    answer?.(new Response(JSON.stringify({ data: {} }), { status: 200 }))
    await thread
    await vi.advanceTimersByTimeAsync(20000)

    expect(load).toHaveBeenCalledTimes(4)
  })

  it('downloads nothing for somebody signed out', async () => {
    storeAuth(null)
    const load = vi.fn()

    preloadCommonRoutes(load)
    await vi.advanceTimersByTimeAsync(20000)

    expect(load).not.toHaveBeenCalled()
  })
})
