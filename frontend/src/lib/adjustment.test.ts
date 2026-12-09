import { describe, expect, it } from 'vitest'
import type { BookedRate } from '@/api/types'
import { money } from '@/test/fixtures'
import { divide, formatAmount, nightsBetween, signedDifference, toMinor, workOutPrice } from '@/lib/adjustment'
import { formatMoney } from '@/lib/format'

/**
 * The price of a change, worked out as staff type, with the same arithmetic
 * as the server: cleaning, fees and taxes carried over, the nights re-priced.
 */
function booked(overrides: Partial<BookedRate> = {}): BookedRate {
  return {
    currency: 'EUR',
    exponent: 2,
    nights: 7,
    total: money(124000),
    accommodation: money(108500),
    cleaning: money(12000),
    other_fees: money(3500),
    taxes: money(0),
    extras: money(15500),
    nightly_rate: money(15500),
    basis: 'total_less_fees',
    formula: '(1,240.00 − 120.00 cleaning − 35.00 fees) ÷ 7 nights = 155.00',
    payout: null,
    payout_basis: null,
    ...overrides,
  }
}

describe('workOutPrice', () => {
  it('keeps the booked nightly rate when only the dates change', () => {
    const price = workOutPrice(booked(), { checkIn: '2027-03-01', checkOut: '2027-03-10', mode: 'kept_rate' })

    expect(price.ok).toBe(true)
    if (!price.ok) return
    expect(price.nights).toBe(9)
    expect(price.total.amount).toBe(155000)
    expect(price.difference.amount).toBe(31000)
    expect(price.nightlyRate.amount).toBe(15500)
    expect(price.formula).toBe('155.00 × 9 nights + 155.00 cleaning, fees and taxes = 1,550.00')
  })

  it('works the nightly rate out of a new total', () => {
    const price = workOutPrice(booked(), { checkIn: '2027-03-01', checkOut: '2027-03-06', mode: 'total', amount: '1000' })

    expect(price.ok && price.nightlyRate.amount).toBe(16900)
    expect(price.ok && price.difference.amount).toBe(-24000)
    expect(price.ok && price.formula).toBe('(1,000.00 − 155.00 cleaning, fees and taxes) ÷ 5 nights = 169.00')
  })

  it('works the total out of a new nightly rate', () => {
    const price = workOutPrice(booked(), { checkIn: '2027-03-01', checkOut: '2027-03-08', mode: 'nightly_rate', amount: '170.00' })

    expect(price.ok && price.total.amount).toBe(17000 * 7 + 15500)
    expect(price.ok && price.total.formatted).toBe('1345.00')
  })

  it('says why a change cannot be priced', () => {
    expect(workOutPrice(booked(), { checkIn: '2027-03-05', checkOut: '2027-03-05', mode: 'kept_rate' })).toEqual({
      ok: false,
      error: 'Check-out must be after check-in.',
    })
    expect(workOutPrice(booked(), { checkIn: '2027-03-01', checkOut: '2027-03-04', mode: 'total', amount: '100' })).toMatchObject({ ok: false })
    expect(workOutPrice(booked(), { checkIn: '2027-03-01', checkOut: '2027-03-04', mode: 'total', amount: 'lots' })).toMatchObject({ ok: false })
    expect(workOutPrice(booked({ nightly_rate: null }), { checkIn: '2027-03-01', checkOut: '2027-03-04', mode: 'kept_rate' })).toMatchObject({
      ok: false,
      error: 'This booking has no nightly rate to keep. Enter a new total or a nightly rate.',
    })
  })
})

describe('the arithmetic underneath', () => {
  it('counts calendar nights whatever the zone', () => {
    expect(nightsBetween('2027-03-27', '2027-03-29')).toBe(2)
    expect(nightsBetween('2027-03-01', 'soon')).toBeNull()
  })

  it('reads typed amounts into minor units, rounding half up', () => {
    expect(toMinor('640', 2)).toBe(64000)
    expect(toMinor('1,240.5', 2)).toBe(124050)
    expect(toMinor('10.005', 2)).toBe(1001)
    expect(toMinor('3333.5', 0)).toBe(3334)
    expect(toMinor('-5', 2)).toBeNull()
  })

  it('divides half away from zero and writes amounts as the server does', () => {
    expect(divide(100000, 3)).toBe(33333)
    expect(divide(100001, 2)).toBe(50001)
    expect(divide(-100001, 2)).toBe(-50001)
    expect(formatAmount(124000, 2)).toBe('1,240.00')
    expect(formatAmount(-4000, 2)).toBe('-40.00')
    expect(formatAmount(3333, 0)).toBe('3,333')
  })

  it('signs a difference', () => {
    expect(signedDifference(money(15000), formatMoney)).toBe('+€150.00')
    expect(signedDifference({ amount: -4000, currency: 'EUR', formatted: '-40.00' }, formatMoney)).toBe('−€40.00')
    expect(signedDifference(money(0), formatMoney)).toBe('No change')
  })
})
