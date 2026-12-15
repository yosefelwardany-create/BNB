import { describe, expect, it } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { ListingPhoto } from './ListingPhoto'

/**
 * A calendar row's photo: the picture, or the property's initials when there
 * is none or it fails, and a fresh address tried again rather than the
 * initials sticking for good.
 */
describe('ListingPhoto', () => {
  it('draws the initials with no address', () => {
    render(<ListingPhoto url={null} name="Harbour Loft" className="photo" fallbackClassName="initials" />)

    expect(screen.getByTestId('listing-photo-fallback')).toHaveTextContent('HL')
    expect(screen.getByTestId('listing-photo-fallback')).toHaveClass('initials')
  })

  it('falls back when the picture fails, and tries a new address again', () => {
    const { container, rerender } = render(
      <ListingPhoto url="https://images.example.com/old.jpg" name="Harbour Loft" className="photo" fallbackClassName="initials" />,
    )

    const image = container.querySelector('img')!
    expect(image).toHaveAttribute('referrerpolicy', 'no-referrer')
    fireEvent.error(image)
    expect(container.querySelector('img')).toBeNull()
    expect(screen.getByTestId('listing-photo-fallback')).toHaveTextContent('HL')

    // A renewed signed link, say: worth another try.
    rerender(<ListingPhoto url="https://images.example.com/new.jpg" name="Harbour Loft" className="photo" fallbackClassName="initials" />)
    expect(container.querySelector('img')).toHaveAttribute('src', 'https://images.example.com/new.jpg')
  })
})
