import { useState } from 'react'
import { describe, expect, it, vi } from 'vitest'
import { act, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ToggleButtons, type ToggleOption } from '@/components/ToggleButtons'

/**
 * The toggle buttons that replace a dropdown wherever agents, or a setting for
 * them, are chosen: every option a button that says whether it is pressed,
 * one choice at a time unless several are allowed, and the whole row usable
 * from the keyboard.
 */
const ANSWERERS: ToggleOption<string>[] = [
  { value: '', label: "Account's choice (Echo)" },
  { value: 'echo', label: 'Echo' },
  { value: 'claude', label: 'Claude' },
  { value: 'bot', label: "The property's own bot", title: 'A bot of your own, on your own server' },
]

function One({
  start = '',
  options = ANSWERERS,
  disabled,
  busy,
  onChange = () => {},
}: {
  start?: string | null
  options?: ToggleOption<string>[]
  disabled?: boolean
  busy?: boolean
  onChange?: (value: string) => void
}) {
  const [value, setValue] = useState<string | null>(start)

  return (
    <>
      <span id="who-label">Who answers</span>
      <ToggleButtons
        labelledBy="who-label"
        value={value}
        options={options}
        disabled={disabled}
        busy={busy}
        onChange={(next) => {
          onChange(next)
          setValue(next)
        }}
      />
    </>
  )
}

function Several({ onChange }: { onChange: (value: number[]) => void }) {
  const [value, setValue] = useState<number[]>([3])

  return (
    <ToggleButtons<number>
      multiple
      label="Review on"
      value={value}
      options={[
        { value: 1, label: 'Mon' },
        { value: 2, label: 'Tue' },
        { value: 3, label: 'Wed' },
      ]}
      onChange={(next) => {
        onChange(next)
        setValue(next)
      }}
    />
  )
}

function group(name = 'Who answers') {
  return screen.getByRole('group', { name })
}

describe('ToggleButtons', () => {
  it('is a group of buttons named by its label, with the one in force pressed', () => {
    render(<One start="claude" />)

    expect(screen.queryByRole('combobox')).not.toBeInTheDocument()
    const buttons = within(group()).getAllByRole('button')
    expect(buttons.map((button) => button.textContent)).toEqual([
      "Account's choice (Echo)",
      'Echo',
      'Claude',
      "The property's own bot",
    ])
    for (const button of buttons) expect(button).toHaveAttribute('type', 'button')

    expect(within(group()).getAllByRole('button', { pressed: true })).toEqual([
      within(group()).getByRole('button', { name: 'Claude' }),
    ])
    expect(within(group()).getByRole('button', { name: 'Echo' })).toHaveAttribute('aria-pressed', 'false')
    expect(within(group()).getByRole('button', { name: "The property's own bot" })).toHaveAttribute(
      'title',
      'A bot of your own, on your own server',
    )
  })

  it('moves a single choice to the button pressed, and does nothing for the one already pressed', async () => {
    const onChange = vi.fn()
    render(<One onChange={onChange} />)

    await userEvent.click(within(group()).getByRole('button', { name: 'Echo' }))

    expect(onChange).toHaveBeenCalledWith('echo')
    expect(within(group()).getByRole('button', { name: 'Echo' })).toBePressed()
    expect(within(group()).getByRole('button', { name: "Account's choice (Echo)" })).not.toBePressed()
    expect(within(group()).getAllByRole('button', { pressed: true })).toHaveLength(1)

    await userEvent.click(within(group()).getByRole('button', { name: 'Echo' }))

    expect(onChange).toHaveBeenCalledTimes(1)
    expect(within(group()).getByRole('button', { name: 'Echo' })).toBePressed()
  })

  it('presses nothing until something is chosen', async () => {
    render(<One start={null} />)

    expect(within(group()).queryByRole('button', { pressed: true })).not.toBeInTheDocument()

    await userEvent.click(within(group()).getByRole('button', { name: 'Claude' }))

    expect(within(group()).getByRole('button', { pressed: true })).toHaveTextContent('Claude')
  })

  it('reaches every button with Tab, moves along with the arrow keys, Home and End, and presses with Space or Enter', async () => {
    const onChange = vi.fn()
    render(<One onChange={onChange} />)
    const [account, echo, claude, bot] = within(group()).getAllByRole('button') as [
      HTMLElement,
      HTMLElement,
      HTMLElement,
      HTMLElement,
    ]

    await userEvent.tab()
    expect(account).toHaveFocus()
    await userEvent.tab()
    expect(echo).toHaveFocus()

    await userEvent.keyboard('{ArrowRight}')
    expect(claude).toHaveFocus()
    await userEvent.keyboard('{ArrowDown}')
    expect(bot).toHaveFocus()
    // Round from the last to the first, and back.
    await userEvent.keyboard('{ArrowRight}')
    expect(account).toHaveFocus()
    await userEvent.keyboard('{ArrowLeft}')
    expect(bot).toHaveFocus()
    await userEvent.keyboard('{ArrowUp}')
    expect(claude).toHaveFocus()
    await userEvent.keyboard('{Home}')
    expect(account).toHaveFocus()
    await userEvent.keyboard('{End}')
    expect(bot).toHaveFocus()

    // Moving is not choosing.
    expect(onChange).not.toHaveBeenCalled()
    expect(account).toBePressed()

    await userEvent.keyboard(' ')
    expect(bot).toBePressed()
    await userEvent.keyboard('{ArrowLeft}{Enter}')
    expect(claude).toBePressed()
    expect(onChange.mock.calls).toEqual([['bot'], ['claude']])
  })

  it('skips a button that cannot be pressed when moving with the arrow keys', async () => {
    render(
      <One
        options={[
          { value: '', label: 'Off' },
          { value: 'draft', label: 'Draft', disabled: true },
          { value: 'automatic', label: 'Automatic' },
        ]}
      />,
    )

    act(() => within(group()).getByRole('button', { name: 'Off' }).focus())
    await userEvent.keyboard('{ArrowRight}')

    expect(within(group()).getByRole('button', { name: 'Automatic' })).toHaveFocus()
    expect(within(group()).getByRole('button', { name: 'Draft' })).toBeDisabled()
  })

  it('offers nothing to press while disabled, and still shows the choice in force', async () => {
    const onChange = vi.fn()
    render(<One start="echo" disabled onChange={onChange} />)

    for (const button of within(group()).getAllByRole('button')) expect(button).toBeDisabled()
    expect(within(group()).getByRole('button', { name: 'Echo' })).toBePressed()

    await userEvent.click(within(group()).getByRole('button', { name: 'Claude' }))

    expect(onChange).not.toHaveBeenCalled()
    expect(within(group()).getByRole('button', { name: 'Echo' })).toBePressed()
  })

  it('does nothing while a save is out, but keeps the keyboard where it was', async () => {
    const onChange = vi.fn()
    render(<One busy onChange={onChange} />)
    const claude = within(group()).getByRole('button', { name: 'Claude' })

    expect(group()).toHaveAttribute('aria-busy', 'true')
    expect(claude).toHaveAttribute('aria-disabled', 'true')
    expect(claude).toBeEnabled()

    act(() => claude.focus())
    await userEvent.keyboard('{Enter}')
    await userEvent.click(claude)

    expect(onChange).not.toHaveBeenCalled()
    expect(claude).not.toBePressed()
    expect(claude).toHaveFocus()
  })

  it('turns each on and off by itself where several may be chosen, in the order offered', async () => {
    const onChange = vi.fn()
    render(<Several onChange={onChange} />)
    const days = group('Review on')

    await userEvent.click(within(days).getByRole('button', { name: 'Mon' }))
    expect(onChange).toHaveBeenLastCalledWith([1, 3])
    expect(within(days).getByRole('button', { name: 'Mon' })).toBePressed()
    expect(within(days).getByRole('button', { name: 'Wed' })).toBePressed()
    expect(within(days).getByRole('button', { name: 'Tue' })).not.toBePressed()

    await userEvent.click(within(days).getByRole('button', { name: 'Wed' }))
    expect(onChange).toHaveBeenLastCalledWith([1])
    expect(within(days).getByRole('button', { name: 'Wed' })).not.toBePressed()
    expect(within(days).getByRole('button', { name: 'Mon' })).toBePressed()
  })
})
