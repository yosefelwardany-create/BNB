import { describe, expect, it } from 'vitest'
import { addMonths, calendarReach, clampDate, monthsInReach, monthWeeks, monthWindow } from './reach'
import { staySegments, type CalendarStay } from './stays'

/**
 * The calendar's reach and the month view's arithmetic: twelve months either
 * way, months cut at the edges, weeks from Sunday, and a stay broken into one
 * bar per week row with the name on the first.
 */
describe('the reach', () => {
  it('runs twelve months either way of today, keeping inside short months', () => {
    expect(calendarReach('2026-12-12')).toEqual({ today: '2026-12-12', earliest: '2025-12-12', latest: '2027-12-12' })
    expect(addMonths('2027-03-31', -1)).toBe('2027-02-28')
    expect(calendarReach('2028-02-29')).toEqual({ today: '2028-02-29', earliest: '2027-02-28', latest: '2029-02-28' })
  })

  it('lists 25 months and cuts the first and last at the edge of the reach', () => {
    const reach = calendarReach('2026-12-12')
    const months = monthsInReach(reach)

    expect(months).toHaveLength(25)
    expect(months[0]).toBe('2025-12-01')
    expect(months[24]).toBe('2027-12-01')
    expect(monthWindow('2025-12-01', reach)).toEqual({ from: '2025-12-12', to: '2026-01-01' })
    expect(monthWindow('2026-06-01', reach)).toEqual({ from: '2026-06-01', to: '2026-07-01' })
    expect(monthWindow('2027-12-01', reach)).toEqual({ from: '2027-12-01', to: '2027-12-13' })
  })

  it('brings any date back inside the reach', () => {
    const reach = calendarReach('2026-12-12')

    expect(clampDate('2024-01-01', reach)).toBe('2025-12-12')
    expect(clampDate('2030-01-01', reach)).toBe('2027-12-12')
    expect(clampDate('2026-07-04', reach)).toBe('2026-07-04')
  })
})

describe('a month as weeks', () => {
  it('starts each week on Sunday, with blanks for other months’ days', () => {
    const weeks = monthWeeks('2026-12-01')

    // 1 December 2026 is a Tuesday.
    expect(weeks[0]).toEqual([null, null, '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05'])
    expect(weeks).toHaveLength(5)
    expect(weeks[4]).toEqual(['2026-12-27', '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', null, null])
  })

  it('can start on Monday', () => {
    expect(monthWeeks('2026-12-01', 1)[0]).toEqual([null, '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06'])
  })
})

describe('a stay as bars', () => {
  function stay(id: string, checkIn: string, checkOut: string): CalendarStay {
    return {
      id,
      confirmation_code: `HB-${id}`,
      property_id: 'prp_1',
      listing_id: 'lst_1',
      unit_id: null,
      status: 'confirmed',
      guest_name: 'Marta Quill',
      check_in_date: checkIn,
      check_out_date: checkOut,
      nights: 0,
      guests: 2,
      balance_due: 0,
      currency: 'CAD',
    } as unknown as CalendarStay
  }

  it('breaks across week rows, rounded only where it really starts and ends, named on the first', () => {
    const segments = staySegments(monthWeeks('2026-12-01'), [stay('a', '2026-12-15', '2026-12-22')])

    expect(segments[2]).toEqual([
      expect.objectContaining({ start: 2, end: 6, startsHere: true, endsHere: false, labelled: true, lane: 0 }),
    ])
    expect(segments[3]).toEqual([
      expect.objectContaining({ start: 0, end: 1, startsHere: false, endsHere: true, labelled: false, lane: 0 }),
    ])
    expect(segments[1]).toEqual([])
  })

  it('names a stay carried over from last month on its first row in this one', () => {
    const segments = staySegments(monthWeeks('2027-01-01'), [stay('a', '2026-12-28', '2027-01-12')])

    expect(segments[0]).toEqual([expect.objectContaining({ start: 5, end: 6, startsHere: false, labelled: true })])
    expect(segments[1]).toEqual([expect.objectContaining({ start: 0, end: 6, labelled: false })])
  })

  it('stacks stays that share nights in lanes', () => {
    const segments = staySegments(monthWeeks('2026-12-01'), [
      stay('a', '2026-12-13', '2026-12-16'),
      stay('b', '2026-12-14', '2026-12-18'),
      stay('c', '2026-12-17', '2026-12-19'),
    ])

    expect(segments[2]!.map((segment) => [segment.stay.id, segment.lane])).toEqual([
      ['a', 0],
      ['b', 1],
      ['c', 0],
    ])
  })
})
