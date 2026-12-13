import { render } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { useStickToBottom } from '@/lib/useStickToBottom'

/*
  The list holds itself at the latest message as things arrive. It must not
  move under somebody who is pressing a button or working in a card: moving
  the list between the press and the release sends the release somewhere
  else, and the browser then never fires the click (the learning card's
  "Save to knowledge base" did nothing and the thread jumped to the reply).
*/

function List() {
  const ref = useStickToBottom<HTMLDivElement>()
  return (
    <div ref={ref} data-testid="list">
      <div className="bubble">Hello</div>
      <section data-keep-scroll className="card">
        <button type="button" className="btn">
          Save to knowledge base
        </button>
      </section>
    </div>
  )
}

/** jsdom has no layout: give the list one, and count every scroll. */
function withLayout(list: HTMLElement) {
  const writes: number[] = []
  let top = 0
  Object.defineProperty(list, 'scrollHeight', { configurable: true, get: () => 1000 })
  Object.defineProperty(list, 'clientHeight', { configurable: true, get: () => 200 })
  Object.defineProperty(list, 'scrollTop', {
    configurable: true,
    get: () => top,
    set: (value: number) => {
      top = value
      writes.push(value)
    },
  })

  return writes
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

function setUp() {
  const { getByTestId, getByRole } = render(<List />)
  const list = getByTestId('list')
  const writes = withLayout(list)
  // At the end: the reader is on the latest.
  list.scrollTop = 800
  list.dispatchEvent(new Event('scroll'))
  writes.length = 0

  return { list, writes, button: getByRole('button') }
}

describe('useStickToBottom', () => {
  it('keeps a reader at the end as new messages arrive', async () => {
    const { list, writes } = setUp()

    const next = document.createElement('div')
    next.className = 'bubble'
    next.textContent = 'A new message'
    list.appendChild(next)
    await flush()

    expect(writes.length).toBeGreaterThan(0)
  })

  it('does not move when a pressed button grows its ripple', async () => {
    const { writes, button } = setUp()

    const ripple = document.createElement('span')
    ripple.className = 'ripple'
    button.appendChild(ripple)
    await flush()
    ripple.remove()
    await flush()

    expect(writes).toEqual([])
  })

  it('does not move for changes inside a card somebody is working in', async () => {
    const { list, writes } = setUp()

    const notice = document.createElement('div')
    notice.textContent = 'It could not be saved.'
    list.querySelector('[data-keep-scroll]')?.appendChild(notice)
    await flush()

    expect(writes).toEqual([])
  })

  it('holds still while a press is under way, and follows again after the release', async () => {
    const { list, writes, button } = setUp()

    button.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    const during = document.createElement('div')
    during.className = 'bubble'
    list.appendChild(during)
    await flush()
    expect(writes).toEqual([])

    button.dispatchEvent(new Event('pointerup', { bubbles: true }))
    const after = document.createElement('div')
    after.className = 'bubble'
    list.appendChild(after)
    await flush()
    expect(writes.length).toBeGreaterThan(0)
  })
})
