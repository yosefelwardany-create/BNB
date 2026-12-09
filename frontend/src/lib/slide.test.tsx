import { useState } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Segmented } from '@/components/Segmented'

/**
 * The highlight that glides between options, without an animation library.
 *
 * jsdom does no layout and has no Web Animations, so both are stood in for:
 * each option reports a position by its place in the row, and `animate` is a
 * spy. What is pinned is the hand-over — the new thumb starts where the old one
 * was — and that nothing moves for somebody who asked for less motion.
 */
function Harness() {
  const [value, setValue] = useState('day')

  return (
    <Segmented
      label="Range"
      value={value}
      onChange={setValue}
      options={[
        { value: 'day', label: 'Day' },
        { value: 'week', label: 'Week' },
        { value: 'month', label: 'Month' },
      ]}
    />
  )
}

function layOut(reducedMotion: boolean) {
  const animate = vi.fn()

  Object.defineProperty(HTMLElement.prototype, 'animate', { value: animate, configurable: true, writable: true })
  vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
    const option = this.closest('[data-value]')
    const index = ['day', 'week', 'month'].indexOf(option?.getAttribute('data-value') ?? '')

    return new DOMRect(index * 80, 0, 80, 30)
  })
  vi.stubGlobal('matchMedia', (query: string) => ({
    matches: reducedMotion && query.includes('reduce'),
    media: query,
    addEventListener: () => undefined,
    removeEventListener: () => undefined,
  }))

  return animate
}

afterEach(() => {
  delete (HTMLElement.prototype as { animate?: unknown }).animate
  vi.unstubAllGlobals()
})

describe('the sliding highlight', () => {
  it('starts the new thumb where the old one was and slides it home', async () => {
    const animate = layOut(false)
    render(<Harness />)

    await userEvent.click(screen.getByRole('radio', { name: 'Month' }))

    expect(animate).toHaveBeenCalledTimes(1)
    const [frames] = animate.mock.calls[0] as [Keyframe[]]
    // From "Day" (x 0) to "Month" (x 160): it begins 160px to the left.
    expect(frames[0]?.transform).toBe('translate(-160px, 0px) scale(1, 1)')
    expect(frames[1]?.transform).toBe('none')
  })

  it('does not move at all for somebody who asked for less motion', async () => {
    const animate = layOut(true)
    render(<Harness />)

    await userEvent.click(screen.getByRole('radio', { name: 'Week' }))

    expect(screen.getByRole('radio', { name: 'Week' })).toBeChecked()
    expect(animate).not.toHaveBeenCalled()
  })
})
