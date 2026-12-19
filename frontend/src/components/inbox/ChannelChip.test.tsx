import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { ChannelChip } from './ChannelChip'

describe('ChannelChip', () => {
  it('shows Airbnb as its mark in a circle, read out as Airbnb', () => {
    render(<ChannelChip channel="airbnb" />)

    const badge = screen.getByRole('img', { name: 'Airbnb' })
    expect(badge).toHaveClass('channel-badge', 'channel-badge--airbnb')
    expect(badge).toHaveAttribute('title', 'Airbnb')
    expect(badge).toHaveTextContent('')
    expect(badge.querySelector('svg path')).not.toBeNull()
  })

  it('names every other channel on a neutral chip', () => {
    render(<ChannelChip channel="booking.com" />)

    expect(screen.getByText('Booking.com')).toHaveClass('chip', 'chip--slate')
    expect(screen.queryByRole('img', { name: 'Airbnb' })).toBeNull()
  })
})
