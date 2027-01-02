import { describe, expect, it } from 'vitest'
import { byWeight, headlineFor, inView, lightOf } from '@/components/home/people'
import { homeAgent, homeRoom, homeSays, ROOM_AGENTS, TO_HABITAT } from '@/test/homeFixtures'

const { brief } = homeRoom()
const quiet = (id: string) => homeAgent({ property_id: id, agent_name: id })
const urgent = (id: string) => homeAgent({ property_id: id, agent_name: id, says: homeSays({ level: 'urgent', text: 'A guest is waiting' }) })
const note = (id: string) => homeAgent({ property_id: id, agent_name: id, says: homeSays({ level: 'note', text: 'A review to answer' }) })

describe('how an agent is, from across the room', () => {
  it('is urgent before anything else, even switched off', () => {
    expect(lightOf(homeAgent({ state: 'paused', says: homeSays({ level: 'urgent' }) }))).toBe('urgent')
    expect(lightOf(homeAgent({ state: 'disconnected' }))).toBe('note')
    expect(lightOf(homeAgent({ state: 'paused' }))).toBe('off')
    expect(lightOf(homeAgent({ state: 'unknown' }))).toBe('unknown')
    expect(lightOf(homeAgent({ state: 'working', says: homeSays({ level: 'working' }) }))).toBe('good')
  })
})

describe('the headline', () => {
  it('counts who needs somebody, then what can wait, then says all is good', () => {
    expect(headlineFor(brief, [urgent('a'), urgent('b'), note('c')], TO_HABITAT)).toBe('2 agents need you now')
    expect(headlineFor(brief, [urgent('a')], TO_HABITAT)).toBe('1 agent needs you now')
    expect(headlineFor(brief, [note('a'), quiet('b')], TO_HABITAT)).toBe('Nothing urgent. 1 to look at')
    expect(headlineFor(brief, [quiet('a')], TO_HABITAT)).toBe('All good today')
  })

  it('never says all is good where something could not be read', () => {
    expect(headlineFor(brief, [quiet('a'), homeAgent({ property_id: 'b', state: 'unknown' })], TO_HABITAT)).toBe(brief.sentence)
  })

  it('names who is being spoken to', () => {
    expect(headlineFor(brief, ROOM_AGENTS, { mode: 'agent', property_ids: ['prp_1'], record: null })).toBe('Alex')
    expect(headlineFor(brief, ROOM_AGENTS, { mode: 'group', property_ids: ['prp_1', 'prp_2'], record: null })).toBe('Talking to 2 agents')
  })
})

describe('who is in view', () => {
  it('keeps whoever is spoken to and whoever needs somebody, in the order of the room', () => {
    const agents = [quiet('a'), quiet('b'), urgent('c'), quiet('d'), note('e'), quiet('f')]

    expect(inView(agents, 3, ['f']).map((agent) => agent.property_id)).toEqual(['c', 'e', 'f'])
    expect(byWeight(agents).map((agent) => agent.property_id)).toEqual(['c', 'e', 'a', 'b', 'd', 'f'])
  })
})
