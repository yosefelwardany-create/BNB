import { describe, expect, it } from 'vitest'
import { auraOf } from '@/components/home/auraOf'

const sweep = (colours: string[]) => Object.values(auraOf(colours)) as string[]

/** The light round the edge: whose colours are in it, and that they blend. */
describe('the light round the edge', () => {
  it('is nothing while nobody is chosen, and one colour for one agent', () => {
    expect(new Set(sweep([]))).toEqual(new Set(['transparent']))
    expect(new Set(sweep(['#f4b928']))).toEqual(new Set(['#f4b928']))
  })

  it('goes from one agent’s colour to the other’s and back, blending on the way', () => {
    const points = sweep(['#f4b928', '#4c7dff'])

    expect([points[0], points[6], points[12]]).toEqual(['#f4b928', '#4c7dff', '#f4b928'])
    expect(points[3]).toBe('color-mix(in oklab, color-mix(in oklab, #f4b928, #4c7dff 50%), #fff 42%)')
    // Nowhere does one colour stand beside another without a step between.
    expect(points.filter((point) => point.startsWith('#'))).toHaveLength(3)
  })

  it('has every colour of a group in it', () => {
    const group = ['#f4b928', '#4c7dff', '#a06bff', '#ff7fb0', '#27b4e6']
    const points = sweep(group)

    for (const colour of group) expect(points.some((point) => point.includes(colour))).toBe(true)
    expect(points[12]).toBe(points[0])
  })
})
