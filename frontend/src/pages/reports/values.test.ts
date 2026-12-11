import { describe, expect, it } from 'vitest'
import type { ReportColumn } from '@/api/types'
import { bucketLabel, deltaOf, matchRows, niceScale } from '@/pages/reports/values'
import { money } from '@/test/fixtures'

const percent: ReportColumn = { key: 'occupancy_rate', label: 'Occupancy', type: 'percentage' }
const amount: ReportColumn = { key: 'processor_fees', label: 'Processor fees', type: 'money' }
const count: ReportColumn = { key: 'nights_sold', label: 'Nights sold', type: 'integer' }

describe('the change on the comparison period', () => {
  it('gives a rate’s change in points, and the relative change beside it', () => {
    const delta = deltaOf(60, 48, percent, 'up')

    expect(delta).toMatchObject({ absolute: '+12 pts', relative: '+25%', direction: 'up', tone: 'good' })
    expect(delta?.label).toBe('up 12 pts (25%) on the comparison period, an improvement')
  })

  it('marks a rise bad where more is worse, and says so in words as well as colour', () => {
    const delta = deltaOf(money(1500), money(1000), amount, 'down')

    expect(delta).toMatchObject({ absolute: '+€5.00', relative: '+50%', tone: 'bad' })
    expect(delta?.label).toContain('a deterioration')
  })

  it('uses a true minus sign for a fall, and stays neutral where neither way is better', () => {
    expect(deltaOf(9, 12, count, undefined)).toMatchObject({ absolute: '−3', relative: '−25%', direction: 'down', tone: 'neutral' })
  })

  it('says "new" rather than dividing by nothing, and "no change" when nothing changed', () => {
    expect(deltaOf(4, 0, count, 'up')).toMatchObject({ relative: 'new', tone: 'good' })
    expect(deltaOf(4, 4, count, 'up')).toMatchObject({ relative: 'no change', direction: 'flat', tone: 'neutral' })
  })

  it('has nothing to say when either side is missing', () => {
    expect(deltaOf(4, null, count, 'up')).toBeNull()
    expect(deltaOf('n/a', 3, count, 'up')).toBeNull()
  })
})

describe('matching rows across periods', () => {
  it('matches on the fields the report names, and on nothing for dated rows', () => {
    const rows = [{ property_id: 'prp_1', nights: 3 }, { property_id: 'prp_2', nights: 5 }]

    expect(matchRows(rows, ['property_id']).get(JSON.stringify(['prp_2']))).toEqual({ property_id: 'prp_2', nights: 5 })
    expect(matchRows(rows, []).size).toBe(0)
    expect(matchRows(null, ['property_id']).size).toBe(0)
  })
})

describe('chart scales and labels', () => {
  it('rounds the axis up to a clean top', () => {
    expect(niceScale(87)).toEqual([100, [0, 25, 50, 75, 100]])
    expect(niceScale(0)).toEqual([1, [0]])
  })

  it('steps counts by whole numbers', () => {
    expect(niceScale(1, true)).toEqual([1, [0, 1]])
    expect(niceScale(3, true)).toEqual([3, [0, 1, 2, 3]])
  })

  it('names days, weeks and months', () => {
    expect(bucketLabel('2026-12-03', '2026-12-03', 'day')).toBe('3 Dec')
    expect(bucketLabel('2026-12-03', '2026-12-09', 'week')).toBe('3 Dec – 9 Dec')
    expect(bucketLabel('2026-12-01', '2026-12-31', 'month')).toBe('December 2026')
    expect(bucketLabel('2026-12-01', '2026-12-31', 'month', true)).toBe('Dec')
  })
})
