import { afterEach, describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import type { HomeEntry } from '@/api/home'
import { Transcript } from '@/components/home/Transcript'
import { agentEntry, homeEntry, operatorEntry, ROOM_AGENTS } from '@/test/homeFixtures'

vi.mock('@/components/home/EntryView', () => ({ EntryView: ({ entry }: { entry: HomeEntry }) => <p>{entry.body}</p> }))

afterEach(() => vi.restoreAllMocks())

describe('answers to one question', () => {
  it('counts agents, not answers', () => {
    const [alex, bea] = ROOM_AGENTS
    if (alex === undefined || bea === undefined) throw new Error('two agents')
    const asked = operatorEntry('Pause her and show me the messages.', { id: 'a' })
    const { rerender } = render(
      <Transcript entries={[asked, agentEntry(alex, 'Paused.', { id: 'b', reply_to_id: 'a' }), agentEntry(alex, 'Messages.', { id: 'c', reply_to_id: 'a' })]} label="Today" />,
    )
    expect(screen.queryByText(/agents? answered/)).not.toBeInTheDocument()

    rerender(<Transcript entries={[asked, agentEntry(alex, 'Yes.', { id: 'b', reply_to_id: 'a' }), agentEntry(bea, 'No.', { id: 'c', reply_to_id: 'a' })]} label="Today" />)
    expect(screen.getByText('2 agents answered')).toBeInTheDocument()
  })
})

/** Where the conversation stands when something new is said. */
describe('following the conversation', () => {
  it('brings a new question into view, also from the middle of a long answer', () => {
    // Every turn is 500 high in a list 400 high: an answer never fits whole.
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
      const turn = this.closest('.home-turn')
      const list = this.closest('.home-transcript')
      const place = turn === null ? 0 : [...(list?.querySelectorAll('.home-turn') ?? [])].indexOf(turn) * 500 - (list?.scrollTop ?? 0)

      return { top: place, height: 500 } as DOMRect
    })
    const first = [operatorEntry('Who is waiting?', { id: 'a' }), homeEntry({ id: 'b', body: 'Long answer', reply_to_id: 'a' })]
    const { rerender } = render(<Transcript entries={first} label="Today" />)
    const list = screen.getByRole('region', { name: 'Today' })
    list.scrollTop = 300

    // The same conversation read again moves nothing under the reader.
    rerender(<Transcript entries={[...first]} label="Today" />)
    expect(list.scrollTop).toBe(300)

    rerender(<Transcript entries={[...first, operatorEntry('Turn on learning.', { id: 'c' })]} label="Today" />)
    expect(list.scrollTop).toBe(1000 - 16)

    // And its answer arrives under the question, which stays where it is.
    rerender(
      <Transcript
        entries={[...first, operatorEntry('Turn on learning.', { id: 'c' }), homeEntry({ id: 'd', body: 'Preview', reply_to_id: 'c' })]}
        label="Today"
      />,
    )
    expect(list.scrollTop).toBe(1000 - 16)
  })
})
