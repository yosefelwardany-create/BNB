import { afterEach, describe, expect, it } from 'vitest'
import {
  DEFAULT_DISPLAY,
  formatClock,
  formatCompact,
  formatCountdown,
  formatDay,
  formatDayShort,
  formatMoment,
  fromZonedInput,
  setDisplayPreferences,
  toZonedInput,
  zoneLabel,
} from '@/lib/datetime'
import { formatDate, formatDateRange, formatDateTime } from '@/lib/format'

/**
 * One way of writing dates, chosen per person in Settings > Display.
 *
 * The failure these guard against is quiet: a check-in written on the wrong
 * day because a bare date was read as midnight UTC, or a guest's message
 * shown on the browser's clock instead of the property's.
 */
const AT = '2026-11-19T16:20:00Z'

/** Every kind of space ICU might use, flattened to the ordinary one. */
const spaces = (value: string) => value.replace(/[\u00a0\u202f\u2009]/g, ' ')

afterEach(() => setDisplayPreferences(DEFAULT_DISPLAY))

describe('the four date styles and two clocks', () => {
  it('writes what everybody saw before by default', () => {
    expect(formatMoment(AT, { timeZone: 'UTC' })).toBe('19 Nov 2026, 16:20')
  })

  it('writes it out in full, as Yasser asked', () => {
    setDisplayPreferences({ date_style: 'long', clock: '12h' })
    expect(spaces(formatMoment(AT, { timeZone: 'UTC' }))).toBe('Thursday, November 19, 2026, 4:20 PM')
  })

  it('writes day first or month first in numbers', () => {
    setDisplayPreferences({ date_style: 'dmy', clock: '24h' })
    expect(formatMoment(AT, { timeZone: 'UTC' })).toBe('19/11/2026, 16:20')
    setDisplayPreferences({ date_style: 'mdy', clock: '12h' })
    expect(spaces(formatMoment(AT, { timeZone: 'UTC' }))).toBe('11/19/2026, 4:20 PM')
  })

  it('carries the choice into the helpers every screen already calls', () => {
    setDisplayPreferences({ date_style: 'dmy', clock: '24h' })
    expect(formatDate('2026-11-19')).toBe('19/11/2026')
    expect(formatDateRange('2026-11-19', '2026-11-22')).toBe('19/11/2026 – 22/11/2026')
    expect(formatDateTime(AT)).toMatch(/^\d{2}\/\d{2}\/2026, \d{2}:\d{2}$/)
  })

  it('ignores a choice it does not know', () => {
    setDisplayPreferences({ date_style: 'klingon' as never, clock: '25h' as never })
    expect(formatMoment(AT, { timeZone: 'UTC' })).toBe('19 Nov 2026, 16:20')
  })
})

describe('whose clock', () => {
  it('reads a guest message on the property clock', () => {
    expect(formatClock(AT, { timeZone: 'America/Toronto' })).toBe('11:20')
    expect(formatClock(AT, { timeZone: 'Africa/Cairo' })).toBe('18:20')
  })

  it('never moves a bare calendar day, whatever the zone', () => {
    expect(formatDay('2026-11-01', { timeZone: 'America/Vancouver' })).toBe('1 Nov 2026')
    expect(formatDay('2026-11-01', { timeZone: 'Pacific/Auckland' })).toBe('1 Nov 2026')
  })

  it('names the zone it shows', () => {
    expect(zoneLabel('America/Toronto', new Date(AT))).toBe('Toronto time (EST)')
    expect(zoneLabel(undefined)).toMatch(/^your time \(/)
  })

  it('turns a picked wall-clock time into the right instant and back, across a clock change', () => {
    const instant = fromZonedInput('2026-11-01T09:00', 'America/Toronto')
    expect(instant.toISOString()).toBe('2026-11-01T14:00:00.000Z')
    expect(toZonedInput(instant, 'America/Toronto')).toBe('2026-11-01T09:00')
    expect(fromZonedInput('2026-10-31T09:00', 'America/Toronto').toISOString()).toBe('2026-10-31T13:00:00.000Z')
  })
})

describe('busy lists and countdowns', () => {
  it('shows only the time for today and drops the year for this year', () => {
    const now = new Date('2026-11-19T20:00:00Z')
    expect(formatCompact(AT, { timeZone: 'UTC', now })).toBe('16:20')
    expect(formatCompact('2026-03-02T10:00:00Z', { timeZone: 'UTC', now })).toBe('2 Mar')
    expect(formatCompact('2025-03-02T10:00:00Z', { timeZone: 'UTC', now })).toBe('2 Mar 2025')
  })

  it('counts down in days and hours, then hours and minutes', () => {
    const now = new Date('2026-11-18T12:00:00Z')
    expect(formatCountdown('2026-11-19T16:20:00Z', now)).toBe('in 1 day 4 h')
    expect(formatCountdown('2026-11-18T15:05:00Z', now)).toBe('in 3 h 5 min')
    expect(formatCountdown('2026-11-18T12:00:20Z', now)).toBe('now')
    expect(formatCountdown('2026-11-18T11:00:00Z', now)).toBe('1 h ago')
  })
})

describe('a place’s own day, without the year', () => {
  it('follows the person’s date style', () => {
    expect(formatDayShort(AT, { timeZone: 'UTC' })).toBe('19 Nov')

    setDisplayPreferences({ date_style: 'long', clock: '24h' })
    expect(formatDayShort(AT, { timeZone: 'UTC' })).toBe('Thursday, November 19')

    setDisplayPreferences({ date_style: 'mdy', clock: '24h' })
    expect(formatDayShort(AT, { timeZone: 'UTC' })).toBe('11/19')
  })

  it('is the day where the place is, not where the reader is', () => {
    // 16:20 in London is already the next day in Auckland.
    expect(formatDayShort(AT, { timeZone: 'Pacific/Auckland' })).toBe('20 Nov')
  })
})
