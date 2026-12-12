import { afterEach, describe, expect, it, vi } from 'vitest'
import { copyText } from '@/lib/clipboard'

/**
 * Copying a link for a guest: the Clipboard API where there is one, the old
 * selection copy where there is not, and an honest "no" when neither works.
 */
describe('copyText', () => {
  const original = Object.getOwnPropertyDescriptor(navigator, 'clipboard')

  afterEach(() => {
    if (original !== undefined) Object.defineProperty(navigator, 'clipboard', original)
    else Reflect.deleteProperty(navigator, 'clipboard')
    vi.restoreAllMocks()
  })

  function clipboard(writeText: ((text: string) => Promise<void>) | undefined) {
    Object.defineProperty(navigator, 'clipboard', {
      configurable: true,
      value: writeText === undefined ? undefined : { writeText },
    })
  }

  function execCommand(result: boolean) {
    const exec = vi.fn(() => result)
    Object.defineProperty(document, 'execCommand', { configurable: true, value: exec })
    return exec
  }

  it('uses the Clipboard API when the browser has it', async () => {
    const writeText = vi.fn(() => Promise.resolve())
    clipboard(writeText)
    const exec = execCommand(true)

    await expect(copyText('https://www.airbnb.com/rooms/12345678')).resolves.toBe(true)
    expect(writeText).toHaveBeenCalledWith('https://www.airbnb.com/rooms/12345678')
    expect(exec).not.toHaveBeenCalled()
  })

  it('falls back to a selection copy when the Clipboard API refuses', async () => {
    clipboard(() => Promise.reject(new Error('Not allowed')))
    const exec = execCommand(true)

    await expect(copyText('https://abnb.me/TestLink1')).resolves.toBe(true)
    expect(exec).toHaveBeenCalledWith('copy')
    // The helper box is gone again.
    expect(document.querySelector('textarea')).toBeNull()
  })

  it('falls back when there is no Clipboard API at all, and says when nothing worked', async () => {
    clipboard(undefined)
    execCommand(false)

    await expect(copyText('https://abnb.me/TestLink1')).resolves.toBe(false)
    await expect(copyText('')).resolves.toBe(false)
  })
})
