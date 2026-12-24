import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { BrandLockup, BrandMark, BrandWordmark } from '@/components/BrandMark'
import { MARK_BODY } from '@/components/brandArt'

/**
 * The Habitat mark from the logo pack: a house that is also a robot, drawn in
 * parts so it can blink and signal, and the wordmark beside it.
 */

const BRAND_CSS = readFileSync(join(process.cwd(), 'src/styles/future/brand.css'), 'utf8')
const CALM_CSS = readFileSync(join(process.cwd(), 'src/styles/future/motion.css'), 'utf8')

describe('the brand mark', () => {
  it('is the logo pack’s symbol, in separate parts, hidden from screen readers', () => {
    const { container } = render(<BrandMark size={40} />)
    const mark = container.querySelector('.brand-mark')!

    expect(mark).toHaveAttribute('aria-hidden', 'true')
    for (const part of ['body', 'ears', 'antenna', 'eyes']) {
      expect(mark.querySelector(`.brand-mark__${part}`), part).not.toBeNull()
    }
    expect(mark.querySelector('svg')).toHaveAttribute('width', '40')
    // The very path from docs/brand/svg/habitat-symbol-dark-bg.svg.
    const pack = readFileSync(join(process.cwd(), '../docs/brand/svg/habitat-symbol-dark-bg.svg'), 'utf8')
    expect(pack).toContain(`d="${MARK_BODY}"`)
  })

  it('keeps the wordmark’s proportions at any height', () => {
    const { container } = render(<BrandWordmark height={67} />)

    expect(container.querySelector('svg')).toHaveAttribute('width', '290')
  })

  it('is read once, as "Habitat", when the mark and the name go together', () => {
    render(<BrandLockup />)

    expect(screen.getByText('Habitat')).toHaveClass('sr-only')
  })

  it('blinks and signals, and every loop comes to rest where it began', () => {
    // A system asking for less motion plays each animation once, instantly,
    // and leaves it on its last frame: that frame must be the resting one.
    expect(BRAND_CSS).toMatch(/@keyframes mark-blink \{\s*0%, 90%, 100% \{ transform: none; \}/)
    expect(BRAND_CSS).toMatch(/@keyframes mark-led \{\s*0%, 100% \{ opacity: 1; \}/)
    expect(BRAND_CSS).toMatch(/@keyframes mark-signal \{[^}]*\}\s*70%, 100% \{ transform: scale\(1\); opacity: 0; \}/)
  })

  it('holds still on Calm motion', () => {
    for (const part of ['.brand-mark__eyes', '.brand-mark__antenna', '.brand-mark::after', '.orbit__core', '.orbit__bot--live']) {
      expect(CALM_CSS).toContain(`:root[data-motion='calm'] ${part}`)
    }
  })
})
